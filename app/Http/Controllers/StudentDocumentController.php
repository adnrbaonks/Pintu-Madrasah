<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessStudentDocumentJob;
use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Http\Request;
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

        // 1. Buat atau update record di database dengan status 'processing'
        $document = StudentDocument::updateOrCreate(
            [
                'student_id' => $student->id,
                'document_type' => $request->input('document_type'),
            ],
            [
                'status' => 'processing',
                'gdrive_file_id' => null,
                'gdrive_view_url' => null,
                'ai_verification_result' => null,
                'is_verified_ai' => false,
                'upload_retries' => 0,
            ]
        );

        // Dispatch background job
        ProcessStudentDocumentJob::dispatch(
            $document->id, // Pass document ID instead of just student ID
            $path,
            $mimeType,
            $originalName,
            $fileSize
        );

        return response()->json([
            'message' => 'Dokumen berhasil diunggah dan sedang diproses.',
            'document_id' => $document->id,
        ]);
    }
}
