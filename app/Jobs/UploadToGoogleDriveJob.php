<?php

namespace App\Jobs;

use App\Models\PpdbDocument;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentMutation;
use App\Services\GoogleDriveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UploadToGoogleDriveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = [30, 60, 120]; // Wait time before retrying

    protected $type;

    protected $modelId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $type, string $modelId)
    {
        $this->type = $type;
        $this->modelId = $modelId;
    }

    /**
     * Execute the job.
     */
    public function handle(GoogleDriveService $driveService): void
    {
        $lock = Cache::lock("gdrive_upload:{$this->type}:{$this->modelId}", 300);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            Log::info("UploadToGoogleDriveJob: Upload sedang berjalan di worker lain. Type: {$this->type}, ID: {$this->modelId}");
            if ($this->job !== null) {
                $this->release(30);
            }

            return;
        }

        try {
            $claim = DB::transaction(function (): array {
                $model = $this->getLockedModel();
                if (! $model) {
                    return ['state' => 'missing', 'model' => null];
                }

                if ($this->isAlreadyUploaded($model)) {
                    return ['state' => 'already_uploaded', 'model' => $model];
                }

                $this->updateStatus($model, 'uploading');
                $this->incrementRetries($model);

                return ['state' => 'claimed', 'model' => $model->fresh()];
            });

            if ($claim['state'] === 'missing') {
                Log::warning("UploadToGoogleDriveJob: Model not found. Type: {$this->type}, ID: {$this->modelId}");

                return;
            }

            if ($claim['state'] === 'already_uploaded') {
                Log::info("UploadToGoogleDriveJob: Already uploaded, skipping duplicate upload. Type: {$this->type}, ID: {$this->modelId}");

                return;
            }

            $model = $claim['model'];
            $localPath = $this->getLocalPath($model);

            if (! $localPath || ! Storage::disk('local')->exists($localPath)) {
                Log::error("UploadToGoogleDriveJob: Local file not found. Path: {$localPath}");
                $this->updateStatus($model, 'failed');

                return;
            }

            $absolutePath = Storage::disk('local')->path($localPath);
            $fileName = basename($localPath);
            $mimeType = mime_content_type($absolutePath);

            try {
                $folderId = $driveService->ensureFolderPath(
                    $driveService->resolveArchivePath($this->type, $model)
                );
                $driveFile = $driveService->uploadFile($absolutePath, $mimeType, $fileName, $folderId);

                if ($driveFile && isset($driveFile['gdrive_file_id'])) {
                    $this->updateSuccess($model, $driveFile['gdrive_file_id'], $driveFile['gdrive_view_url']);
                } else {
                    throw new \Exception('Google Drive upload failed, invalid response.');
                }
            } catch (Throwable $e) {
                Log::error('UploadToGoogleDriveJob: Upload failed - '.$e->getMessage());
                throw $e; // This will trigger the retry mechanism
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(Throwable $exception): void
    {
        $model = $this->getModel();
        if ($model && ! $this->isAlreadyUploaded($model)) {
            $this->updateStatus($model, 'failed');
            Log::error("UploadToGoogleDriveJob: Job failed completely after retries. Type: {$this->type}, ID: {$this->modelId}. Error: ".$exception->getMessage());
        }
    }

    protected function getModel()
    {
        return match ($this->type) {
            'ppdb' => PpdbDocument::find($this->modelId),
            'mutation' => StudentMutation::find($this->modelId),
            'student_document' => StudentDocument::find($this->modelId),
            'staff_document' => StaffDocument::find($this->modelId),
            'photo' => Student::find($this->modelId),
            default => null,
        };
    }

    protected function getLockedModel(): ?Model
    {
        $query = match ($this->type) {
            'ppdb' => PpdbDocument::query(),
            'mutation' => StudentMutation::query(),
            'student_document' => StudentDocument::query(),
            'staff_document' => StaffDocument::query(),
            'photo' => Student::query(),
            default => null,
        };

        return $query?->whereKey($this->modelId)->lockForUpdate()->first();
    }

    protected function isAlreadyUploaded(Model $model): bool
    {
        return match ($this->type) {
            'ppdb', 'student_document', 'staff_document' => $model->status === 'uploaded' && filled($model->gdrive_file_id),
            'mutation' => $model->document_status === 'uploaded' && filled($model->gdrive_file_id),
            'photo' => $model->photo_upload_status === 'uploaded' && filled($model->gdrive_photo_id),
            default => false,
        };
    }

    protected function getLocalPath($model): ?string
    {
        return match ($this->type) {
            'ppdb' => $model->file_path,
            'mutation' => $model->document_path,
            'student_document' => $this->findStudentDocumentPath($model),
            'staff_document' => $model->file_path,
            'photo' => $model->profile_photo,
            default => null,
        };
    }

    /**
     * Cari berkas arsip dokumen siswa dengan ekstensi aslinya.
     *
     * ProcessStudentDocumentJob menyimpan berkas sebagai
     * archives/student_document/{id}.{ext}; ekstensi tidak selalu pdf.
     */
    protected function findStudentDocumentPath(StudentDocument $model): ?string
    {
        return collect(Storage::disk('local')->files('archives/student_document'))
            ->first(fn (string $path) => str_starts_with(basename($path), $model->id.'.'));
    }

    protected function updateStatus($model, string $status): void
    {
        match ($this->type) {
            'ppdb', 'student_document', 'staff_document' => $model->update(['status' => $status]),
            'mutation' => $model->update(['document_status' => $status]),
            'photo' => $model->update(['photo_upload_status' => $status]),
        };
    }

    protected function incrementRetries($model): void
    {
        match ($this->type) {
            'ppdb', 'student_document', 'staff_document', 'mutation' => $model->increment('upload_retries'),
            'photo' => $model->increment('photo_upload_retries'),
        };
    }

    protected function updateSuccess($model, string $fileId, string $viewUrl): void
    {
        match ($this->type) {
            'ppdb', 'student_document', 'staff_document' => $model->update([
                'gdrive_file_id' => $fileId,
                'gdrive_view_url' => $viewUrl,
                'status' => 'uploaded',
            ]),
            'mutation' => $model->update([
                'gdrive_file_id' => $fileId,
                'gdrive_view_url' => $viewUrl,
                'document_status' => 'uploaded',
            ]),
            'photo' => $model->update([
                'gdrive_photo_id' => $fileId,
                'gdrive_photo_url' => $viewUrl,
                'photo_upload_status' => 'uploaded',
            ]),
        };
    }
}
