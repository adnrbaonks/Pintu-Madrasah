<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessStudentDocumentJob;
use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudentDocumentController extends Controller
{
    /**
     * Upload a new document for a student.
     */
    public function upload(Request $request, Student $student)
    {
        abort_unless($request->user()?->can('edit_students'), 403);

        try {
            $request->validate([
                'document_type' => 'required|in:akta_kelahiran,kartu_keluarga,ijazah_sd,foto,lainnya',
                'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120', // Max 5MB
            ]);
        } catch (ValidationException $e) {
            \Log::warning('[UPLOAD] Validasi dokumen siswa gagal', [
                'student_id' => $student->id,
                'fields' => array_keys($e->errors()),
            ]);
            throw $e;
        }

        $file = $request->file('file');

        // Simpan file sementara di storage lokal (private)
        // Proses upload ke GDrive & verifikasi AI akan dilakukan oleh Queue Worker
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType();
        $fileSize = $file->getSize();

        $safeExtension = strtolower((string) ($file->extension() ?: 'bin'));
        if (! in_array($safeExtension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            $safeExtension = 'bin';
        }
        $filename = Str::random(40).'.'.$safeExtension;
        $path = $file->storeAs('temp_docs', $filename);

        // 1. Buat atau update record di database dengan status 'processing'.
        //    Re-upload yang sah menaikkan upload_version sehingga idempotency key
        //    Google Drive berbeda dari versi sebelumnya. File Drive lama tidak
        //    dihapus; pointer-nya disimpan untuk audit.
        $document = DB::transaction(function () use ($student, $request) {
            $existing = StudentDocument::query()
                ->where('student_id', $student->id)
                ->where('document_type', $request->input('document_type'))
                ->lockForUpdate()
                ->first();

            if (! $existing) {
                return StudentDocument::create([
                    'student_id' => $student->id,
                    'document_type' => $request->input('document_type'),
                    'status' => StudentDocument::STATUS_PROCESSING,
                    'upload_version' => 1,
                    'upload_retries' => 0,
                    'recovery_attempts' => 0,
                ]);
            }

            $previousFileId = $existing->gdrive_file_id;
            $nextVersion = $existing->currentUploadVersion() + 1;

            $existing->forceFill([
                'status' => StudentDocument::STATUS_PROCESSING,
                'gdrive_file_id' => null,
                'gdrive_view_url' => null,
                'ai_verification_result' => null,
                'is_verified_ai' => false,
                'upload_retries' => 0,
                'recovery_attempts' => 0,
                'upload_version' => $nextVersion,
                'failure_stage' => null,
                'failure_reason' => null,
                'previous_gdrive_file_id' => $previousFileId ?: $existing->previous_gdrive_file_id,
                'previous_gdrive_view_url' => $previousFileId ? $existing->gdrive_view_url : $existing->previous_gdrive_view_url,
                'superseded_at' => $previousFileId ? now() : $existing->superseded_at,
            ])->save();

            return $existing;
        });

        // Dispatch background job
        try {
            ProcessStudentDocumentJob::dispatch(
                $document->id, // Pass document ID instead of just student ID
                $path,
                $mimeType,
                $originalName,
                $fileSize
            );
        } catch (\Throwable $e) {
            $document->update([
                'status' => StudentDocument::STATUS_FAILED,
                'failure_stage' => StudentDocument::FAILURE_STAGE_DISPATCH,
                'failure_reason' => StudentDocument::FAILURE_REASON_QUEUE_UNAVAILABLE,
            ]);

            Storage::disk('local')->delete($path);

            Log::error('[UPLOAD] Gagal mengirim job pemrosesan dokumen siswa ke queue', [
                'document_id' => $document->id,
                'exception_class' => $e::class,
                'exception' => mb_substr(preg_replace('/([?&](?:key|access_token|refresh_token|client_secret)=)[^&\s]+/i', '$1[REDACTED]', $e->getMessage()) ?? '', 0, 240),
            ]);

            throw $e;
        }

        return response()->json([
            'message' => 'Dokumen berhasil diunggah dan sedang diproses.',
            'document_id' => $document->id,
        ]);
    }
}
