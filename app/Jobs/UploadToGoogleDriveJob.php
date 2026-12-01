<?php

namespace App\Jobs;

use App\Models\PpdbDocument;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentMutation;
use App\Services\GoogleDriveService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Lock;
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
use Illuminate\Support\Str;
use Throwable;

class UploadToGoogleDriveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Gunakan jendela retryUntil() + maxExceptions agar lock contention ($this->release)
     * tidak menghabiskan kuota retry kegagalan upload nyata.
     */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /**
     * Batas waktu eksekusi job. Lock TTL minimum dihitung dari timeout ini
     * ditambah safety margin agar lock tidak kedaluwarsa sebelum job selesai.
     */
    public int $timeout = 210;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120];

    protected string $type;

    protected string $modelId;

    private ?string $activeLeaseToken = null;

    /**
     * Create a new job instance.
     */
    public function __construct(string $type, string $modelId)
    {
        $this->type = $type;
        $this->modelId = $modelId;
    }

    /**
     * Batas waktu retry job agar lock contention tidak pernah berulang tanpa batas.
     */
    public function retryUntil(): DateTimeInterface
    {
        $minutes = max(5, (int) config('services.google_drive.retry_until_minutes', 30));

        return now()->addMinutes($minutes);
    }

    public static function lockKey(string $type, string $modelId): string
    {
        return "gdrive_upload:{$type}:{$modelId}";
    }

    public static function fenceKey(string $type, string $modelId): string
    {
        return "gdrive_upload:fence:{$type}:{$modelId}";
    }

    /**
     * Execute the job.
     */
    public function handle(GoogleDriveService $driveService): void
    {
        $lockTtl = $this->resolveLockTtl();
        $leaseToken = (string) Str::uuid();
        $lock = $this->acquireUploadLock($lockTtl, $leaseToken);

        if ($lock === null) {
            Log::info("UploadToGoogleDriveJob: Upload sedang berjalan di worker lain; dijadwalkan ulang tanpa menghitung kegagalan. Type: {$this->type}, ID: {$this->modelId}");
            if ($this->job !== null) {
                $this->release(30);
            }

            return;
        }

        $this->activeLeaseToken = $leaseToken;
        $this->recordFenceToken($leaseToken, $lockTtl);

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
                $this->markFailedIfStillOwned($leaseToken);

                return;
            }

            $absolutePath = Storage::disk('local')->path($localPath);
            $fileName = basename($localPath);
            $mimeType = mime_content_type($absolutePath) ?: 'application/octet-stream';
            $idempotencyKey = $driveService->buildIdempotencyKey($this->type, $this->modelId);

            try {
                if (! $this->refreshLeaseIfOwned($leaseToken, $lockTtl)) {
                    Log::warning("UploadToGoogleDriveJob: Lease kedaluwarsa sebelum menyiapkan folder; worker lama berhenti. Type: {$this->type}, ID: {$this->modelId}");

                    return;
                }

                $folderId = $driveService->ensureFolderPath(
                    $driveService->resolveArchivePath($this->type, $model)
                );

                if (! $this->refreshLeaseIfOwned($leaseToken, $lockTtl)) {
                    Log::warning("UploadToGoogleDriveJob: Lease kedaluwarsa sebelum upload; worker lama berhenti. Type: {$this->type}, ID: {$this->modelId}");

                    return;
                }

                $driveFile = $driveService->uploadFileIdempotent(
                    $absolutePath,
                    $mimeType,
                    $fileName,
                    $folderId,
                    $idempotencyKey,
                    [
                        'pintu_doc_type' => $this->type,
                        'pintu_doc_id' => $this->modelId,
                    ]
                );

                if (! is_array($driveFile) || ! isset($driveFile['gdrive_file_id'])) {
                    throw new \RuntimeException('Google Drive upload failed, invalid response.');
                }

                $committed = $this->commitSuccessIfStillOwned(
                    $leaseToken,
                    (string) $driveFile['gdrive_file_id'],
                    (string) ($driveFile['gdrive_view_url'] ?? '')
                );

                if (! $committed) {
                    Log::warning("UploadToGoogleDriveJob: Commit hasil upload ditolak karena lease diambil alih atau dokumen sudah berstatus uploaded. Type: {$this->type}, ID: {$this->modelId}", [
                        'stale_file_id' => $driveFile['gdrive_file_id'],
                    ]);
                }
            } catch (Throwable $e) {
                Log::error('UploadToGoogleDriveJob: Upload failed - '.$e->getMessage(), [
                    'type' => $this->type,
                    'model_id' => $this->modelId,
                ]);
                throw $e;
            }
        } finally {
            $this->releaseLockAndFenceIfOwned($lock, $leaseToken);
        }
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $model = $this->getLockedModel();
            if (! $model || $this->isAlreadyUploaded($model)) {
                return;
            }

            if ($this->hasActiveForeignLease()) {
                Log::warning("UploadToGoogleDriveJob: Callback failed() dilewati karena worker lain masih memegang lease aktif. Type: {$this->type}, ID: {$this->modelId}", [
                    'error' => $exception->getMessage(),
                ]);

                return;
            }

            $this->updateStatus($model, 'failed');
            Log::error("UploadToGoogleDriveJob: Job failed completely after retries. Type: {$this->type}, ID: {$this->modelId}. Error: ".$exception->getMessage());
        });
    }

    protected function resolveLockTtl(): int
    {
        $httpTimeout = max(15, (int) config('services.google_drive.http_timeout', 120));
        $reconcileMaxSeconds = max(1, min(30, (int) config('services.google_drive.reconcile_max_total_seconds', 15)));
        $configuredTtl = max(1, (int) config('services.google_drive.lock_ttl', 240));
        $jobTimeout = max(1, (int) $this->timeout);

        return max(
            $configuredTtl,
            $httpTimeout + $reconcileMaxSeconds + 60,
            $jobTimeout + 30,
        );
    }

    protected function lockRepository()
    {
        $store = config('services.google_drive.lock_store');

        return is_string($store) && $store !== '' ? Cache::store($store) : Cache::store();
    }

    protected function acquireUploadLock(int $lockTtl, string $ownerToken): ?Lock
    {
        $lock = $this->lockRepository()->lock(self::lockKey($this->type, $this->modelId), $lockTtl, $ownerToken);

        try {
            $lock->block(5);

            return $lock;
        } catch (LockTimeoutException) {
            return null;
        }
    }

    protected function recordFenceToken(string $leaseToken, int $lockTtl): void
    {
        $this->lockRepository()->put(
            self::fenceKey($this->type, $this->modelId),
            $leaseToken,
            $lockTtl + 300
        );
    }

    protected function isStillLockOwner(string $leaseToken): bool
    {
        $current = $this->lockRepository()->get(self::fenceKey($this->type, $this->modelId));

        return is_string($current) && hash_equals($current, $leaseToken);
    }

    /**
     * Perpanjang TTL lock utama (atomic compare-and-expire pada Redis) dan fence token
     * secara aman selama fencing token masih milik worker ini.
     */
    protected function refreshLeaseIfOwned(string $leaseToken, int $lockTtl): bool
    {
        if (! $this->isStillLockOwner($leaseToken)) {
            return false;
        }

        $repository = $this->lockRepository();
        $store = $repository->getStore();

        if ($store instanceof RedisStore) {
            $prefixedLockKey = $store->getPrefix().self::lockKey($this->type, $this->modelId);
            $extended = (int) $store->lockConnection()->eval(
                'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("expire", KEYS[1], ARGV[2]) else return 0 end',
                1,
                $prefixedLockKey,
                $leaseToken,
                $lockTtl
            );

            if ($extended === 0) {
                return false;
            }
        }

        $this->recordFenceToken($leaseToken, $lockTtl);

        return true;
    }

    protected function hasActiveForeignLease(): bool
    {
        $currentFence = $this->lockRepository()->get(self::fenceKey($this->type, $this->modelId));
        if (! is_string($currentFence) || $currentFence === '') {
            return false;
        }

        if ($this->activeLeaseToken !== null && hash_equals($currentFence, $this->activeLeaseToken)) {
            return false;
        }

        // Periksa secara non-blocking apakah lock utama masih dipegang worker lain.
        $probe = $this->lockRepository()->lock(self::lockKey($this->type, $this->modelId), 5);
        if ($probe->get()) {
            $probe->release();

            return false;
        }

        return true;
    }

    protected function commitSuccessIfStillOwned(string $leaseToken, string $fileId, string $viewUrl): bool
    {
        return DB::transaction(function () use ($leaseToken, $fileId, $viewUrl): bool {
            $lockedModel = $this->getLockedModel();
            if (! $lockedModel || $this->isAlreadyUploaded($lockedModel)) {
                return false;
            }

            if (! $this->isStillLockOwner($leaseToken)) {
                return false;
            }

            $this->updateSuccess($lockedModel, $fileId, $viewUrl);

            return true;
        });
    }

    protected function markFailedIfStillOwned(string $leaseToken): void
    {
        DB::transaction(function () use ($leaseToken): void {
            $lockedModel = $this->getLockedModel();
            if (! $lockedModel || $this->isAlreadyUploaded($lockedModel)) {
                return;
            }

            if (! $this->isStillLockOwner($leaseToken)) {
                return;
            }

            $this->updateStatus($lockedModel, 'failed');
        });
    }

    protected function releaseLockAndFenceIfOwned(Lock $lock, string $leaseToken): void
    {
        if ($this->isStillLockOwner($leaseToken)) {
            $this->lockRepository()->forget(self::fenceKey($this->type, $this->modelId));
        }

        $lock->release();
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
