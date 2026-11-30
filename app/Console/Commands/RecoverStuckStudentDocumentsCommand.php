<?php

namespace App\Console\Commands;

use App\Jobs\UploadToGoogleDriveJob;
use App\Models\StudentDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RecoverStuckStudentDocumentsCommand extends Command
{
    protected $signature = 'documents:recover-stuck-gdrive
        {--minutes= : Batas minimum menit dokumen tertahan pada status ai_completed}
        {--batch= : Jumlah maksimum dokumen yang diproses dalam satu siklus}';

    protected $description = 'Pulihkan dokumen siswa yang tertahan pada status ai_completed tanpa gdrive_file_id dengan menjadwalkan ulang UploadToGoogleDriveJob secara idempoten.';

    public function handle(): int
    {
        $minutesOption = $this->option('minutes');
        $staleMinutes = ($minutesOption !== null && $minutesOption !== '')
            ? max(0, (int) $minutesOption)
            : max(1, (int) config('services.google_drive.recovery_stale_minutes', 5));

        $batchOption = $this->option('batch');
        $batchSize = ($batchOption !== null && $batchOption !== '')
            ? max(1, (int) $batchOption)
            : max(1, (int) config('services.google_drive.recovery_batch_size', 50));

        $cutoff = now()->subMinutes($staleMinutes);

        $candidates = StudentDocument::query()
            ->where('status', StudentDocument::STATUS_AI_COMPLETED)
            ->whereNull('gdrive_file_id')
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('updated_at')
            ->limit($batchSize)
            ->get();

        $stats = [
            'found' => $candidates->count(),
            'dispatched' => 0,
            'skipped' => 0,
            'failed' => 0,
            'stale_minutes' => $staleMinutes,
            'batch_size' => $batchSize,
        ];

        $lockStore = $this->lockRepository();

        foreach ($candidates as $candidate) {
            $dispatchLock = $lockStore->lock('student_document:gdrive_dispatch:'.$candidate->id, 30);

            if (! $dispatchLock->get()) {
                $stats['skipped']++;

                continue;
            }

            try {
                // Pastikan tidak sedang di-upload worker lain saat ini
                $uploadProbe = $lockStore->lock(UploadToGoogleDriveJob::lockKey('student_document', $candidate->id), 5);
                if (! $uploadProbe->get()) {
                    $stats['skipped']++;

                    continue;
                }
                $uploadProbe->release();

                $fresh = StudentDocument::find($candidate->id);
                if (! $fresh || ! $this->isEligibleForRecovery($fresh)) {
                    $stats['skipped']++;

                    continue;
                }

                $archivePath = $this->findStudentDocumentArchivePath($fresh);
                if ($archivePath === null) {
                    $stats['failed']++;
                    Log::error('[RECOVERY] Berkas arsip lokal tidak ditemukan untuk dokumen ai_completed; tidak dapat dijadwalkan ulang.', [
                        'document_id' => $fresh->id,
                        'student_id' => $fresh->student_id,
                    ]);

                    continue;
                }

                UploadToGoogleDriveJob::dispatch('student_document', $fresh->id);

                $updated = StudentDocument::query()
                    ->whereKey($fresh->id)
                    ->where('status', StudentDocument::STATUS_AI_COMPLETED)
                    ->whereNull('gdrive_file_id')
                    ->update(['status' => StudentDocument::STATUS_PENDING]);

                if ($updated > 0) {
                    $stats['dispatched']++;
                } else {
                    $stats['skipped']++;
                }
            } catch (Throwable $e) {
                $stats['failed']++;
                Log::error('[RECOVERY] Gagal menjadwalkan ulang upload Google Drive untuk dokumen ai_completed.', [
                    'document_id' => $candidate->id,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                $dispatchLock->release();
            }
        }

        Log::info('[RECOVERY] Siklus pemulihan dokumen ai_completed selesai.', $stats);

        $this->info(sprintf(
            'Pemulihan dokumen ai_completed selesai — found=%d, dispatched=%d, skipped=%d, failed=%d',
            $stats['found'],
            $stats['dispatched'],
            $stats['skipped'],
            $stats['failed']
        ));

        return self::SUCCESS;
    }

    private function lockRepository()
    {
        $store = config('services.google_drive.lock_store');

        return is_string($store) && $store !== '' ? Cache::store($store) : Cache::store();
    }

    private function isEligibleForRecovery(StudentDocument $document): bool
    {
        if ($document->status !== StudentDocument::STATUS_AI_COMPLETED || filled($document->gdrive_file_id)) {
            return false;
        }

        return is_array($document->ai_verification_result)
            && ! array_key_exists('error', $document->ai_verification_result);
    }

    private function findStudentDocumentArchivePath(StudentDocument $document): ?string
    {
        return collect(Storage::disk('local')->files('archives/student_document'))
            ->first(fn (string $path) => str_starts_with(basename($path), $document->id.'.'));
    }
}
