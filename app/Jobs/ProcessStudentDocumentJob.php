<?php

namespace App\Jobs;

use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\EmisReconciliationService;
use App\Services\FileCompressionService;
use App\Services\GeminiVerificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessStudentDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120; // 2 menit

    public function __construct(
        public string $documentId,
        public string $filePath,
        public string $mimeType,
        public string $originalName,
        public int $fileSize
    ) {
        $this->onQueue('emis');
    }

    public function handle(GeminiVerificationService $gemini): void
    {
        Log::info('[JOB] Memulai pemrosesan dokumen siswa', ['document_id' => $this->documentId]);

        $document = StudentDocument::findOrFail($this->documentId);
        $student = Student::findOrFail($document->student_id);
        $fullPath = Storage::disk('local')->path($this->filePath);

        if ($this->hasCompletedAiProcessing($document)) {
            $dispatched = false;
            if ($this->needsGoogleDriveDispatch($document)) {
                $dispatched = $this->dispatchGoogleDriveUploadIfNeeded($document);
            }

            if (is_file($fullPath)) {
                @unlink($fullPath);
            }

            Log::info('[JOB] Dokumen siswa sudah menyelesaikan fase AI sebelumnya; pemrosesan AI dilewati.', [
                'document_id' => $document->id,
                'student_id' => $student->id,
                'status' => $document->fresh()?->status,
                'gdrive_dispatched' => $dispatched,
            ]);

            return;
        }

        if (! file_exists($fullPath)) {
            Log::error('[JOB] File tidak ditemukan', ['path' => $fullPath]);
            $document->update([
                'status' => StudentDocument::STATUS_FAILED,
                'failure_stage' => StudentDocument::FAILURE_STAGE_AI,
                'failure_reason' => StudentDocument::FAILURE_REASON_AI_FAILED,
                'ai_verification_result' => ['error' => 'File tidak ditemukan'],
            ]);

            return;
        }

        // 1. Kompres file (jika ukuran melebihi 1MB)
        $compressionService = app(FileCompressionService::class);
        $fullPath = $compressionService->compressIfNeeded($fullPath, $this->mimeType, pathinfo($this->originalName, PATHINFO_EXTENSION));

        // Perbarui file size setelah kompresi
        $this->fileSize = filesize($fullPath);

        // 2. Salin file ke arsip lokal dengan ekstensi tervalidasi
        $extension = strtolower((string) pathinfo($this->originalName, PATHINFO_EXTENSION));
        if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            $extension = match ($this->mimeType) {
                'application/pdf' => 'pdf',
                'image/png' => 'png',
                default => 'jpg',
            };
        }
        $archivePath = 'archives/student_document/'.$document->id.'.'.$extension;
        Storage::disk('local')->put($archivePath, file_get_contents($fullPath));

        // 3. Verifikasi dengan Gemini AI (jangan hapus $fullPath sebelum AI berhasil agar retry job tetap berfungsi)
        $currentData = $student->only(['nik', 'nisn', 'name', 'birth_place', 'birth_date', 'mother_name', 'father_name', 'prev_school_name']);
        $aiResult = $gemini->verifyDocument($fullPath, $this->mimeType, $currentData);

        if (! is_array($aiResult) || $aiResult === []) {
            throw new \RuntimeException('Gagal memproses dokumen dengan AI Gemini. Hasil kosong atau terjadi error API.');
        }

        // 4. Terapkan pembaruan data siswa, antrean outbound EMIS, dan status dokumen secara atomik
        $transactionResult = DB::transaction(function () use ($document, $student, $aiResult): array {
            $lockedDocument = StudentDocument::query()
                ->whereKey($document->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->hasCompletedAiProcessing($lockedDocument)) {
                return [
                    'skipped' => true,
                    'verified' => (bool) $lockedDocument->is_verified_ai,
                    'fields_updated' => [],
                ];
            }

            $lockedStudent = Student::query()
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();

            $isVerified = false;
            $updates = [];
            $outboundChanges = [];

            // 4.1. Auto-fill data kosong dari hasil ekstraksi AI yang telah divalidasi tipe & keunikannya
            $fillableFields = ['nik', 'nisn', 'birth_place', 'birth_date', 'mother_name', 'father_name', 'prev_school_name'];
            foreach ($fillableFields as $field) {
                if (! empty($lockedStudent->$field)) {
                    continue;
                }

                $sanitizedValue = $this->sanitizeExtractedStudentField($field, $aiResult[$field] ?? null, (string) $lockedStudent->id);
                if ($sanitizedValue !== null) {
                    $updates[$field] = $sanitizedValue;
                    $outboundChanges[$field] = [
                        'old_value' => null,
                        'new_value' => $sanitizedValue,
                    ];
                }
            }

            // 4.2. Kunci otomatis jika match_score tinggi
            if (isset($aiResult['match_score']) && is_numeric($aiResult['match_score']) && (float) $aiResult['match_score'] >= 80) {
                $isVerified = true;
                $updates['is_verified_by_ai'] = true;
                $updates['is_locked'] = true;
            }

            if ($updates !== []) {
                $lockedStudent->update($updates);
            }

            if ($outboundChanges !== []) {
                app(EmisReconciliationService::class)->recordOutboundUpdateTask(
                    entityType: 'student',
                    entityId: (string) $lockedStudent->id,
                    sourceType: 'student_document_ai',
                    sourceId: (string) $lockedDocument->id,
                    changedFields: $outboundChanges,
                    actorId: null,
                );
            }

            $lockedDocument->update([
                'gdrive_file_id' => null, // Akan diisi oleh GDrive job
                'gdrive_view_url' => null,
                'file_size' => $this->fileSize,
                'is_verified_ai' => $isVerified,
                'ai_verification_result' => $aiResult,
                'status' => StudentDocument::STATUS_AI_COMPLETED, // AI selesai; menunggu konfirmasi dispatch GDrive
                'failure_stage' => null,
                'failure_reason' => null,
            ]);

            return [
                'skipped' => false,
                'verified' => $isVerified,
                'fields_updated' => array_keys($updates),
            ];
        });

        if (! $transactionResult['skipped']) {
            if ($transactionResult['verified']) {
                Log::info('[JOB] Identitas siswa dikunci karena verifikasi AI tinggi', ['student_id' => $student->id]);
            }

            if ($transactionResult['fields_updated'] !== []) {
                Log::info('[JOB] Data siswa berhasil dilengkapi oleh AI', [
                    'student_id' => $student->id,
                    'fields_updated' => $transactionResult['fields_updated'],
                ]);
            }
        }

        // 5. Dispatch background job untuk upload ke GDrive secara idempoten setelah transaksi DB commit.
        // Status baru berubah dari 'ai_completed' -> 'pending' setelah dispatch berhasil agar kegagalan dispatch dapat di-retry.
        $this->dispatchGoogleDriveUploadIfNeeded($document);

        // 6. Hapus file sementara hanya setelah seluruh pembaruan DB dan dispatch GDrive berhasil.
        // File arsip lokal (archives/student_document/{id}.{ext}) tetap dipertahankan untuk upload & retensi arsip.
        if (file_exists($fullPath)) {
            @unlink($fullPath);
        }

        Log::info('[JOB] Dokumen siswa berhasil diverifikasi AI secara lokal dan diteruskan ke GDrive job', [
            'student_id' => $student->id,
            'verified' => $transactionResult['verified'],
            'skipped' => $transactionResult['skipped'],
        ]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        $tempPath = Storage::disk('local')->path($this->filePath);
        if (is_file($tempPath)) {
            @unlink($tempPath);
        }

        $safeMessage = preg_replace('/key=[^&\s]+/i', 'key=[REDACTED]', $exception->getMessage()) ?? 'Pemrosesan dokumen gagal.';
        $safeMessage = mb_substr(trim($safeMessage), 0, 240);

        Log::error('[JOB] Proses dokumen siswa gagal', [
            'document_id' => $this->documentId,
            'exception_class' => $exception::class,
            'exception' => $safeMessage,
        ]);

        $document = StudentDocument::find($this->documentId);
        if ($document && ! $this->hasCompletedAiProcessing($document)) {
            $document->update([
                'status' => StudentDocument::STATUS_FAILED,
                'failure_stage' => StudentDocument::FAILURE_STAGE_AI,
                'failure_reason' => StudentDocument::FAILURE_REASON_AI_FAILED,
                'ai_verification_result' => ['error' => $safeMessage],
            ]);
        }
    }

    protected function dispatchUploadJob(string $documentId): void
    {
        UploadToGoogleDriveJob::dispatch('student_document', $documentId);
    }

    private function dispatchGoogleDriveUploadIfNeeded(StudentDocument $document): bool
    {
        $storeName = config('services.google_drive.lock_store');
        $lockStore = is_string($storeName) && $storeName !== '' ? Cache::store($storeName) : Cache::store();
        $lock = $lockStore->lock('student_document:gdrive_dispatch:'.$document->id, 30);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            Log::info('[JOB] Dispatch GDrive dokumen siswa sedang ditangani worker lain; dilewati.', [
                'document_id' => $document->id,
            ]);

            return false;
        }

        try {
            $freshDocument = StudentDocument::find($document->id);
            if (! $freshDocument || ! $this->needsGoogleDriveDispatch($freshDocument)) {
                return false;
            }

            // Klaim kondisional sebelum dispatch: hanya satu pemanggil yang boleh
            // mengirim job untuk dokumen ini. Jika dispatch gagal, klaim dibalik
            // agar dokumen tetap dapat diproses ulang (C.3).
            $claimed = StudentDocument::query()
                ->whereKey($freshDocument->id)
                ->where('status', StudentDocument::STATUS_AI_COMPLETED)
                ->whereNull('gdrive_file_id')
                ->update(['status' => StudentDocument::STATUS_PENDING]);

            if ($claimed === 0) {
                return false;
            }

            try {
                $this->dispatchUploadJob($freshDocument->id);
            } catch (\Throwable $e) {
                StudentDocument::query()
                    ->whereKey($freshDocument->id)
                    ->where('status', StudentDocument::STATUS_PENDING)
                    ->whereNull('gdrive_file_id')
                    ->update(['status' => StudentDocument::STATUS_AI_COMPLETED]);

                throw $e;
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    private function hasCompletedAiProcessing(StudentDocument $document): bool
    {
        if (
            in_array($document->status, [StudentDocument::STATUS_UPLOADING, StudentDocument::STATUS_UPLOADED], true)
            || filled($document->gdrive_file_id)
        ) {
            return true;
        }

        return in_array($document->status, [
            StudentDocument::STATUS_AI_COMPLETED,
            StudentDocument::STATUS_PENDING,
            StudentDocument::STATUS_COMPLETED,
            StudentDocument::STATUS_VERIFIED,
        ], true)
            && is_array($document->ai_verification_result)
            && ! array_key_exists('error', $document->ai_verification_result);
    }

    private function needsGoogleDriveDispatch(StudentDocument $document): bool
    {
        return $document->status === StudentDocument::STATUS_AI_COMPLETED
            && blank($document->gdrive_file_id);
    }

    private function sanitizeExtractedStudentField(string $field, mixed $rawValue, string $studentId): ?string
    {
        if (! is_scalar($rawValue)) {
            return null;
        }

        $value = trim((string) $rawValue);
        if ($value === '' || in_array(strtolower($value), ['unknown', '-', 'null', 'n/a'], true)) {
            return null;
        }

        return match ($field) {
            'nik' => (preg_match('/^\d{16}$/', $value) && ! Student::withTrashed()->where('nik', $value)->where('id', '!=', $studentId)->exists())
                ? $value
                : null,
            'nisn' => (preg_match('/^\d{10}$/', $value) && ! Student::withTrashed()->where('nisn', $value)->where('id', '!=', $studentId)->exists())
                ? $value
                : null,
            'birth_date' => $this->parseSafeDate($value),
            'birth_place' => mb_substr($value, 0, 100),
            'mother_name', 'father_name', 'prev_school_name' => mb_substr($value, 0, 255),
            default => null,
        };
    }

    private function parseSafeDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
