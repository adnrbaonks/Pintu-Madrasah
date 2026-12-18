<?php

namespace App\Jobs;

use App\Exceptions\GoogleDriveLookupException;
use App\Models\PpdbDocument;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentMutation;
use App\Services\GoogleDriveService;
use App\Support\SensitiveDataRedactor;
use DateTimeInterface;
use Google\Service\Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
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

    /** Versi submission yang diharapkan saat job di-dispatch (snapshot). */
    protected ?int $uploadVersion = null;

    /** Token bukti dispatch yang diharapkan saat job di-dispatch (snapshot). */
    protected ?string $dispatchToken = null;

    /** Versi yang benar-benar diklaim oleh worker ini. */
    private ?int $claimedVersion = null;

    /** Token dispatch yang terlihat saat worker ini melakukan claim. */
    private ?string $claimedDispatchToken = null;

    /**
     * Create a new job instance.
     */
    public function __construct(string $type, string $modelId, ?int $uploadVersion = null, ?string $dispatchToken = null)
    {
        $this->type = $type;
        $this->modelId = $modelId;
        $this->uploadVersion = $uploadVersion;
        $this->dispatchToken = $dispatchToken;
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

                // Fail closed (WP0.5.14.3.4.4 / VI-01): payload student_document
                // tanpa snapshot versi+token di luar kompatibilitas legacy v1
                // tidak boleh mengklaim submission terbaru.
                if ($this->isUnidentifiedDispatch($model)) {
                    return ['state' => 'unidentified', 'model' => $model];
                }

                if (! $this->isDispatchSnapshotCurrent($model)) {
                    return ['state' => 'stale', 'model' => $model];
                }

                $this->claimedVersion = $this->type === 'student_document' && $model instanceof StudentDocument
                    ? $model->currentUploadVersion()
                    : null;
                $this->claimedDispatchToken = $this->type === 'student_document' && $model instanceof StudentDocument
                    ? $model->gdrive_dispatch_token
                    : null;

                $this->updateStatus($model, 'uploading');
                $this->incrementRetries($model);
                $this->clearFailureFields($model);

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

            if ($claim['state'] === 'unidentified') {
                Log::warning("UploadToGoogleDriveJob: Payload tanpa snapshot versi/token ditolak (fail closed); dispatch ulang dengan upload_version + dispatch_token yang valid. Type: {$this->type}, ID: {$this->modelId}");

                return;
            }

            if ($claim['state'] === 'stale') {
                Log::warning("UploadToGoogleDriveJob: Job usang (versi/token dispatch sudah berubah); tidak ada perubahan status. Type: {$this->type}, ID: {$this->modelId}");

                return;
            }

            $model = $claim['model'];
            $localPath = $this->getLocalPath($model);

            if (! $localPath || ! Storage::disk('local')->exists($localPath)) {
                Log::error("UploadToGoogleDriveJob: Local file not found. Path: {$localPath}");
                $this->markFailedIfStillOwned(
                    $leaseToken,
                    StudentDocument::FAILURE_STAGE_ARCHIVE,
                    StudentDocument::FAILURE_REASON_LOCAL_FILE_MISSING
                );

                return;
            }

            $absolutePath = Storage::disk('local')->path($localPath);
            $fileName = basename($localPath);
            $mimeType = mime_content_type($absolutePath) ?: 'application/octet-stream';
            $version = $this->type === 'student_document' && $model instanceof StudentDocument
                ? ($this->claimedVersion ?? $model->currentUploadVersion())
                : null;
            $idempotencyKey = $driveService->buildIdempotencyKey($this->type, $this->modelId, $version);
            $metadata = [
                'pintu_doc_type' => $this->type,
                'pintu_doc_id' => $this->modelId,
            ];
            if ($version !== null && $version > 1) {
                $metadata[GoogleDriveService::VERSION_PROPERTY_KEY] = (string) $version;
            }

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
                    $metadata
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
                Log::error('UploadToGoogleDriveJob: Upload failed - '.SensitiveDataRedactor::redactThrowable($e), [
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

            if ($this->type === 'student_document') {
                if ($this->claimedVersion !== null && ! $this->isClaimStillCurrent($model)) {
                    Log::warning("UploadToGoogleDriveJob: Callback failed() usang; versi/token dokumen sudah berubah. Type: {$this->type}, ID: {$this->modelId}");

                    return;
                }

                // Job dengan snapshot versi tetapi tidak pernah memegang claim
                // tidak boleh menandai kegagalan milik submission lain.
                if ($this->claimedVersion === null && $this->uploadVersion !== null) {
                    return;
                }

                // Fail closed (VI-01): callback payload lama tanpa identitas
                // hanya boleh menandai kegagalan dokumen v1 tanpa receipt;
                // submission baru tidak boleh diubah oleh job lama.
                if ($this->claimedVersion === null
                    && ! $this->isLegacyPayloadAllowed($model)) {
                    Log::warning("UploadToGoogleDriveJob: Callback failed() payload lama tanpa snapshot versi/token ditolak (fail closed). Type: {$this->type}, ID: {$this->modelId}");

                    return;
                }
            }

            if ($this->hasActiveForeignLease()) {
                Log::warning("UploadToGoogleDriveJob: Callback failed() dilewati karena worker lain masih memegang lease aktif. Type: {$this->type}, ID: {$this->modelId}", [
                    'error' => SensitiveDataRedactor::redactThrowable($exception),
                ]);

                return;
            }

            [$stage, $reason] = $this->classifyFailure($exception);
            $this->markFailure($model, $stage, $reason);

            Log::error(
                "UploadToGoogleDriveJob: Job failed completely after retries. Type: {$this->type}, ID: {$this->modelId}, stage: {$stage}, reason: {$reason}. Error: ".SensitiveDataRedactor::redactThrowable($exception)
            );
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

            if (! $this->isClaimStillCurrent($lockedModel)) {
                return false;
            }

            $this->updateSuccess($lockedModel, $fileId, $viewUrl);

            return true;
        });
    }

    /**
     * Payload membawa identitas dispatch lengkap untuk student_document:
     * snapshot versi + token receipt. Produksi selalu mengirim keduanya.
     */
    private function hasDispatchIdentity(): bool
    {
        return $this->uploadVersion !== null && $this->dispatchToken !== null;
    }

    /**
     * Kompatibilitas terbatas untuk payload yang sudah berada di queue sebelum
     * skema versi/receipt ada (WP0.5.14.3.4.4 / VI-01). Payload tanpa identitas
     * hanya boleh memproses submission versi 1 yang belum memiliki receipt:
     * itu satu-satunya submission yang mungkin menjadi asal payload lama.
     * Re-upload menaikkan versi, recovery merotasi token, sehingga payload
     * lama otomatis ditolak pada submission baru atau yang sudah diklaim ulang.
     */
    private function isLegacyPayloadAllowed(StudentDocument $model): bool
    {
        return $this->uploadVersion === null
            && $this->dispatchToken === null
            && $model->currentUploadVersion() === 1
            && $model->gdrive_dispatch_token === null;
    }

    private function isUnidentifiedDispatch(Model $model): bool
    {
        return $this->type === 'student_document'
            && $model instanceof StudentDocument
            && ! $this->hasDispatchIdentity()
            && ! $this->isLegacyPayloadAllowed($model);
    }

    /**
     * Pastikan snapshot dispatch (versi + token) masih menunjuk submission yang
     * sama. Dipakai sebelum claim dan sebelum setiap commit kegagalan/sukses.
     */
    private function isDispatchSnapshotCurrent(Model $model): bool
    {
        if ($this->type !== 'student_document' || ! $model instanceof StudentDocument) {
            return true;
        }

        if ($this->uploadVersion !== null && $model->currentUploadVersion() !== $this->uploadVersion) {
            return false;
        }

        if ($this->dispatchToken !== null
            && ! hash_equals($this->dispatchToken, (string) ($model->gdrive_dispatch_token ?? ''))) {
            return false;
        }

        return true;
    }

    /**
     * Verifikasi bahwa worker ini masih berhak menulis hasil untuk claim-nya:
     * versi dan token dispatch tidak berubah, dan status masih `uploading`.
     */
    private function isClaimStillCurrent(Model $model, bool $requireUploading = true): bool
    {
        if ($this->type !== 'student_document' || ! $model instanceof StudentDocument) {
            return true;
        }

        if ($this->claimedVersion === null || $model->currentUploadVersion() !== $this->claimedVersion) {
            return false;
        }

        $currentToken = (string) ($model->gdrive_dispatch_token ?? '');

        if ($this->claimedDispatchToken !== null) {
            if (! hash_equals($this->claimedDispatchToken, $currentToken)) {
                return false;
            }
        } elseif ($currentToken !== '') {
            // Token dirotasi oleh re-upload/recovery setelah claim ini.
            return false;
        }

        return ! $requireUploading || $model->status === StudentDocument::STATUS_UPLOADING;
    }

    protected function markFailedIfStillOwned(string $leaseToken, ?string $stage = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($leaseToken, $stage, $reason): void {
            $lockedModel = $this->getLockedModel();
            if (! $lockedModel || $this->isAlreadyUploaded($lockedModel)) {
                return;
            }

            if (! $this->isStillLockOwner($leaseToken)) {
                return;
            }

            if (! $this->isClaimStillCurrent($lockedModel)) {
                return;
            }

            if ($stage !== null && $reason !== null) {
                $this->markFailure($lockedModel, $stage, $reason);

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

    protected function getModel(): ?Model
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

    protected function getLocalPath(Model $model): ?string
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
     * Resolusi arsip dokumen siswa untuk versi yang diklaim job ini.
     *
     * Model memilih arsip version-scoped; fallback legacy hanya untuk versi 1
     * dan hanya bila tepat satu kandidat ada. Versi lain tidak pernah memakai
     * file milik versi yang berbeda.
     */
    protected function findStudentDocumentPath(StudentDocument $model): ?string
    {
        return $model->findArchivePath($this->claimedVersion);
    }

    protected function updateStatus(Model $model, string $status): void
    {
        match ($this->type) {
            'ppdb', 'student_document', 'staff_document' => $model->update(['status' => $status]),
            'mutation' => $model->update(['document_status' => $status]),
            'photo' => $model->update(['photo_upload_status' => $status]),
        };
    }

    protected function incrementRetries(Model $model): void
    {
        match ($this->type) {
            'ppdb', 'student_document', 'staff_document', 'mutation' => $model->increment('upload_retries'),
            'photo' => $model->increment('photo_upload_retries'),
        };
    }

    protected function updateSuccess(Model $model, string $fileId, string $viewUrl): void
    {
        match ($this->type) {
            'ppdb', 'staff_document' => $model->update([
                'gdrive_file_id' => $fileId,
                'gdrive_view_url' => $viewUrl,
                'status' => 'uploaded',
            ]),
            'student_document' => $model->update([
                'gdrive_file_id' => $fileId,
                'gdrive_view_url' => $viewUrl,
                'status' => 'uploaded',
                'failure_stage' => null,
                'failure_reason' => null,
                'gdrive_dispatch_token' => null,
                'gdrive_dispatched_at' => null,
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

    /**
     * Bersihkan klasifikasi kegagalan saat percobaan baru dimulai.
     */
    protected function clearFailureFields(Model $model): void
    {
        if ($this->type !== 'student_document') {
            return;
        }

        $model->update(['failure_stage' => null, 'failure_reason' => null]);
    }

    protected function markFailure(Model $model, string $stage, string $reason): void
    {
        if ($this->type !== 'student_document') {
            $this->updateStatus($model, 'failed');

            return;
        }

        $model->update([
            'status' => 'failed',
            'failure_stage' => mb_substr($stage, 0, 32),
            'failure_reason' => mb_substr($reason, 0, 64),
        ]);
    }

    /**
     * Klasifikasikan kegagalan akhir menjadi stage/reason yang dapat dipakai
     * recovery. Hanya `drive` + `drive_transient` yang dipulihkan otomatis.
     *
     * @return array{0: string, 1: string}
     */
    protected function classifyFailure(Throwable $exception): array
    {
        if (
            $exception instanceof GoogleDriveLookupException
            || $exception instanceof Exception
            || $exception instanceof RequestException
            || $exception instanceof ConnectException
        ) {
            $classified = GoogleDriveService::classifyDriveException($exception);

            return [
                StudentDocument::FAILURE_STAGE_DRIVE,
                $classified['transient']
                    ? StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT
                    : StudentDocument::FAILURE_REASON_DRIVE_PERMANENT,
            ];
        }

        $message = strtolower($exception->getMessage());

        if (preg_match('/\brate\s*limit\b|\bquota\s+exceeded\b/i', $message) === 1) {
            return [StudentDocument::FAILURE_STAGE_DRIVE, StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT];
        }

        if (
            str_contains($message, 'invalid response')
            || str_contains($message, 'metadata')
            || str_contains($message, 'unauthorized')
            || str_contains($message, 'forbidden')
            || str_contains($message, 'permission denied')
            || str_contains($message, 'invalid credentials')
            || preg_match('/\b(?:401|403)\b/', $message) === 1
        ) {
            return [StudentDocument::FAILURE_STAGE_DRIVE, StudentDocument::FAILURE_REASON_DRIVE_PERMANENT];
        }

        if (
            str_contains($message, 'timeout')
            || str_contains($message, 'timed out')
            || str_contains($message, 'connection')
            || str_contains($message, 'network')
            || str_contains($message, 'temporarily')
            || preg_match('/\b(?:429|500|502|503|504)\b/', $message) === 1
        ) {
            return [StudentDocument::FAILURE_STAGE_DRIVE, StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT];
        }

        return [StudentDocument::FAILURE_STAGE_DRIVE, StudentDocument::FAILURE_REASON_DRIVE_PERMANENT];
    }
}
