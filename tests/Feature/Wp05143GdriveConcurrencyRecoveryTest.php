<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\EmisUpdateTask;
use App\Models\OutboxEvent;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\GeminiVerificationService;
use App\Services\GoogleDriveService;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class Wp05143GdriveConcurrencyRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function createStudentDocument(array $overrides = []): StudentDocument
    {
        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
        ]);

        return StudentDocument::create(array_merge([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_PENDING,
            'ai_verification_result' => ['match_score' => 92],
        ], $overrides));
    }

    private function putLocalArchive(StudentDocument $document, string $ext = 'pdf'): string
    {
        $path = 'archives/student_document/'.$document->id.'.'.$ext;
        Storage::disk('local')->put($path, '%PDF-1.4 wp05143 test content');

        return $path;
    }

    public function test_concurrent_workers_do_not_produce_duplicate_upload_and_second_worker_releases(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.lock_store', null);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $releasedDelays = [];
        $worker2JobContract = Mockery::mock(QueueJobContract::class);
        $worker2JobContract->shouldReceive('release')
            ->once()
            ->with(30)
            ->andReturnUsing(function (int $delay) use (&$releasedDelays): void {
                $releasedDelays[] = $delay;
            });

        $drive = new class extends GoogleDriveService
        {
            public int $uploadCount = 0;

            public ?\Closure $duringUpload = null;

            public function __construct() {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-1';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                $this->uploadCount++;

                if ($this->duringUpload !== null) {
                    ($this->duringUpload)();
                }

                return [
                    'gdrive_file_id' => 'drive-concurrent-'.$this->uploadCount,
                    'gdrive_view_url' => 'https://drive.test/drive-concurrent-'.$this->uploadCount,
                ];
            }
        };

        // Saat Worker 1 sedang berada di tengah upload (memegang lock), Worker 2 mencoba berjalan.
        $drive->duringUpload = function () use ($document, $drive, $worker2JobContract): void {
            $worker2 = new UploadToGoogleDriveJob('student_document', $document->id);
            $worker2->setJob($worker2JobContract);
            $worker2->handle($drive);
        };

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertSame([30], $releasedDelays);
        $this->assertSame(1, $drive->uploadCount);

        // Setelah Worker 1 selesai, eksekusi ulang Worker 2 (hasil release) tetap tidak mengunggah duplikat.
        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $document->refresh();
        $this->assertSame(1, $drive->uploadCount);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('drive-concurrent-1', $document->gdrive_file_id);
    }

    public function test_expired_lock_old_worker_cannot_overwrite_new_worker_result_or_mark_failed(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.lock_store', null);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $lockKey = UploadToGoogleDriveJob::lockKey('student_document', $document->id);

        $drive = new class($lockKey, $document->id) extends GoogleDriveService
        {
            public int $callNumber = 0;

            public function __construct(
                private string $lockKey,
                private string $docId
            ) {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-1';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                $this->callNumber++;

                if ($this->callNumber === 1) {
                    // Simulasikan lock Worker 1 kedaluwarsa saat HTTP upload masih berjalan
                    Cache::lock($this->lockKey)->forceRelease();

                    // Worker 2 mengambil lock baru, menyelesaikan upload, dan menulis hasil ke DB
                    $worker2 = new UploadToGoogleDriveJob('student_document', $this->docId);
                    $worker2->handle($this);

                    // Worker 1 akhirnya menerima respons lama setelah Worker 2 selesai
                    return [
                        'gdrive_file_id' => 'stale-worker-1-file',
                        'gdrive_view_url' => 'https://drive.test/stale-worker-1-file',
                    ];
                }

                return [
                    'gdrive_file_id' => 'fresh-worker-2-file',
                    'gdrive_view_url' => 'https://drive.test/fresh-worker-2-file',
                ];
            }
        };

        $worker1 = new UploadToGoogleDriveJob('student_document', $document->id);
        $worker1->handle($drive);

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('fresh-worker-2-file', $document->gdrive_file_id);
        $this->assertSame('https://drive.test/fresh-worker-2-file', $document->gdrive_view_url);

        // Bahkan jika Worker 1 mengalami kegagalan dan memicu failed(), status 'uploaded' tetap terlindungi
        $worker1->failed(new RuntimeException('Worker 1 stale failure'));
        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('fresh-worker-2-file', $document->gdrive_file_id);
    }

    public function test_lock_contention_does_not_exhaust_retry_budget_or_mark_document_failed(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.lock_store', null);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $job = new UploadToGoogleDriveJob('student_document', $document->id);

        // Pastikan konfigurasi retry memakai retryUntil + maxExceptions (tries = 0)
        $this->assertSame(0, $job->tries);
        $this->assertSame(3, $job->maxExceptions);
        $this->assertGreaterThan(now()->timestamp, $job->retryUntil()->getTimestamp());

        // Simulasikan Worker 1 memegang lock + fence token aktif
        $lockKey = UploadToGoogleDriveJob::lockKey('student_document', $document->id);
        $fenceKey = UploadToGoogleDriveJob::fenceKey('student_document', $document->id);
        $holderLock = Cache::lock($lockKey, 240, 'worker-1-owner');
        $this->assertTrue($holderLock->get());
        Cache::put($fenceKey, 'worker-1-owner', 540);

        $releaseCount = 0;
        $queueJob = Mockery::mock(QueueJobContract::class);
        $queueJob->shouldReceive('release')
            ->times(5)
            ->with(30)
            ->andReturnUsing(function () use (&$releaseCount): void {
                $releaseCount++;
            });

        $drive = new class extends GoogleDriveService
        {
            public int $uploadCount = 0;

            public function __construct() {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-1';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                $this->uploadCount++;

                return [
                    'gdrive_file_id' => 'after-contention-file',
                    'gdrive_view_url' => 'https://drive.test/after-contention-file',
                ];
            }
        };

        // 5 kali lock contention beruntun (melebihi maxExceptions=3) tidak gagal dan tidak memicu upload
        for ($i = 0; $i < 5; $i++) {
            $contender = new UploadToGoogleDriveJob('student_document', $document->id);
            $contender->setJob($queueJob);
            $contender->handle($drive);
        }

        $this->assertSame(5, $releaseCount);
        $this->assertSame(0, $drive->uploadCount);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->refresh()->status);

        // Jika callback failed() terpanggil saat worker lain masih memegang lease aktif, status tidak ditimpa 'failed'
        $contenderFailed = new UploadToGoogleDriveJob('student_document', $document->id);
        $contenderFailed->failed(new RuntimeException('MaxAttemptsExceeded during foreign lock'));
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->refresh()->status);

        // Setelah Worker 1 melepas lock, job berikutnya langsung berhasil mengunggah
        $holderLock->release();
        Cache::forget($fenceKey);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
        $document->refresh();
        $this->assertSame(1, $drive->uploadCount);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('after-contention-file', $document->gdrive_file_id);
    }

    public function test_upload_succeeds_remotely_but_response_times_out_and_retry_reconciles_without_duplicate(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.lock_store', null);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        // Simulasi Google Drive remote storage yang menyimpan file beserta appProperties idempotency key,
        // tetapi mengalami HTTP timeout pada percobaan pertama tepat setelah file tersimpan di Google Drive.
        $drive = new class extends GoogleDriveService
        {
            /** @var array<string, array{gdrive_file_id: string, gdrive_view_url: string, metadata: array<string, string>}> */
            public array $remoteFilesByKey = [];

            public int $remoteCreateCalls = 0;

            public int $reconcileLookupCalls = 0;

            private bool $timedOutOnce = false;

            public function __construct() {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-1';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function findFileByIdempotencyKey(string $idempotencyKey, ?string $folderId = null): ?array
            {
                $this->reconcileLookupCalls++;

                return isset($this->remoteFilesByKey[$idempotencyKey])
                    ? [
                        'gdrive_file_id' => $this->remoteFilesByKey[$idempotencyKey]['gdrive_file_id'],
                        'gdrive_view_url' => $this->remoteFilesByKey[$idempotencyKey]['gdrive_view_url'],
                    ]
                    : null;
            }

            public function uploadFileIdempotent(
                string $filePath,
                string $mimeType,
                string $originalName,
                ?string $folderId,
                string $idempotencyKey,
                array $metadata = []
            ): ?array {
                $existing = $this->findFileByIdempotencyKey($idempotencyKey, $folderId);
                if ($existing !== null) {
                    return $existing;
                }

                $this->remoteCreateCalls++;
                $fileId = 'remote-file-'.$this->remoteCreateCalls;
                $this->remoteFilesByKey[$idempotencyKey] = [
                    'gdrive_file_id' => $fileId,
                    'gdrive_view_url' => 'https://drive.test/'.$fileId,
                    'metadata' => $metadata,
                ];

                if (! $this->timedOutOnce) {
                    $this->timedOutOnce = true;
                    // Simulasikan HTTP timeout sebelum respons diterima worker (dan rekonsiliasi segera juga gagal karena jaringan putus)
                    throw new RuntimeException('cURL error 28: Operation timed out after 120001 milliseconds');
                }

                return [
                    'gdrive_file_id' => $fileId,
                    'gdrive_view_url' => 'https://drive.test/'.$fileId,
                ];
            }
        };

        // Percobaan 1: file tersimpan di Google Drive, tetapi respons HTTP timeout
        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Percobaan pertama seharusnya melempar timeout exception.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('Operation timed out', $e->getMessage());
        }

        $this->assertSame(1, $drive->remoteCreateCalls);
        $this->assertSame(StudentDocument::STATUS_UPLOADING, $document->refresh()->status);
        $this->assertNull($document->gdrive_file_id);

        // Percobaan 2 (Retry): menemukan file eksisting via idempotency key tanpa membuat file baru di Google Drive
        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $document->refresh();
        $this->assertSame(1, $drive->remoteCreateCalls, 'Tidak boleh ada create file kedua di Google Drive.');
        $this->assertCount(1, $drive->remoteFilesByKey);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('remote-file-1', $document->gdrive_file_id);
        $this->assertSame('https://drive.test/remote-file-1', $document->gdrive_view_url);
    }

    public function test_scheduler_recovers_stuck_ai_completed_skips_uploaded_and_is_idempotent(): void
    {
        Storage::fake('local');
        Queue::fake();
        config()->set('services.google_drive.lock_store', null);

        // 1. Dokumen ai_completed yang tertahan > 5 menit (harus dipulihkan)
        $stuckDoc = $this->createStudentDocument([
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'gdrive_file_id' => null,
        ]);
        $this->putLocalArchive($stuckDoc);
        StudentDocument::whereKey($stuckDoc->id)->update(['updated_at' => now()->subMinutes(10)]);

        // 2. Dokumen ai_completed baru saja selesai (1 menit lalu -> belum stale, harus dilewati)
        $freshDoc = $this->createStudentDocument([
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'gdrive_file_id' => null,
        ]);
        $this->putLocalArchive($freshDoc);

        // 3. Dokumen sudah uploaded (tidak boleh dijadwalkan ulang)
        $uploadedDoc = $this->createStudentDocument([
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'existing-file-id',
        ]);
        $this->putLocalArchive($uploadedDoc);
        StudentDocument::whereKey($uploadedDoc->id)->update(['updated_at' => now()->subMinutes(30)]);

        // Jalankan scheduler pertama kali
        $exitCode1 = Artisan::call('documents:recover-stuck-gdrive', ['--minutes' => 5, '--batch' => 50]);
        $this->assertSame(0, $exitCode1);

        $this->assertSame(StudentDocument::STATUS_PENDING, $stuckDoc->refresh()->status);
        $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $freshDoc->refresh()->status);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $uploadedDoc->refresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);

        // Jalankan scheduler kedua kali — idempoten, tidak boleh ada dispatch duplikat
        $exitCode2 = Artisan::call('documents:recover-stuck-gdrive', ['--minutes' => 5, '--batch' => 50]);
        $this->assertSame(0, $exitCode2);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_genuinely_failed_document_is_recorded_as_failed(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.lock_store', null);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $failingDrive = new class extends GoogleDriveService
        {
            public function __construct() {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-1';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                return null;
            }
        };

        $job = new UploadToGoogleDriveJob('student_document', $document->id);
        try {
            $job->handle($failingDrive);
            $this->fail('Upload gagal seharusnya melempar exception.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('invalid response', $e->getMessage());
        }

        $job->failed(new RuntimeException('Permanent Google Drive 403 error'));

        $this->assertSame(StudentDocument::STATUS_FAILED, $document->refresh()->status);
    }

    public function test_recovery_preserves_student_emis_update_task_and_outbox_integrity(): void
    {
        Storage::fake('local');
        Queue::fake();
        config()->set('services.google_drive.lock_store', null);

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
        ]);

        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);

        Storage::disk('local')->put('temp/kk-recovery.pdf', '%PDF-1.4 recovery integrity');

        $gemini = Mockery::mock(GeminiVerificationService::class);
        $gemini->shouldReceive('verifyDocument')
            ->once()
            ->andReturn([
                'nik' => '3211098877665544',
                'mother_name' => 'Siti Aminah',
                'match_score' => 95,
            ]);

        // Simulasikan dispatch awal gagal saat ProcessStudentDocumentJob selesai AI -> tertahan di ai_completed
        $processJob = new class($document->id, 'temp/kk-recovery.pdf', 'application/pdf', 'kk-recovery.pdf', 26) extends ProcessStudentDocumentJob
        {
            protected function dispatchUploadJob(string $documentId): void
            {
                throw new RuntimeException('Queue broker momentarily unavailable');
            }
        };

        try {
            $processJob->handle($gemini);
            $this->fail('Dispatch gagal seharusnya melempar exception.');
        } catch (RuntimeException) {
            // diharapkan
        }

        $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $document->refresh()->status);
        $studentCountBefore = Student::count();
        $studentNikBefore = $student->refresh()->nik;
        $emisTaskCountBefore = EmisUpdateTask::where('source_type', 'student_document_ai')->where('source_id', $document->id)->count();
        $outboxCountBefore = OutboxEvent::count();

        $this->assertSame('3211098877665544', $studentNikBefore);
        $this->assertSame(1, $emisTaskCountBefore);

        // Jalankan recovery scheduler
        StudentDocument::whereKey($document->id)->update(['updated_at' => now()->subMinutes(10)]);
        Artisan::call('documents:recover-stuck-gdrive', ['--minutes' => 5]);

        // Pastikan recovery tidak merusak/menggandakan Student, EmisUpdateTask, maupun OutboxEvent
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->refresh()->status);
        $this->assertSame($studentCountBefore, Student::count());
        $this->assertSame($studentNikBefore, $student->refresh()->nik);
        $this->assertSame('Siti Aminah', $student->mother_name);
        $this->assertSame($emisTaskCountBefore, EmisUpdateTask::where('source_type', 'student_document_ai')->where('source_id', $document->id)->count());
        $this->assertSame($outboxCountBefore, OutboxEvent::count());
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_redis_distributed_lock_and_safe_lease_extension_when_redis_available(): void
    {
        if (! extension_loaded('redis')) {
            $this->markTestSkipped('Ekstensi phpredis tidak terpasang di lingkungan ini.');
        }

        config()->set('database.redis.client', 'phpredis');
        config()->set('services.google_drive.lock_store', 'redis');

        try {
            $redisStore = Cache::store('redis');
            $probe = $redisStore->lock('wp05143:redis:probe:'.uniqid(), 5);
            if (! $probe->get()) {
                $this->markTestSkipped('Redis lock probe gagal.');
            }
            $probe->release();
        } catch (Throwable $e) {
            $this->markTestSkipped('Server Redis tidak aktif: '.$e->getMessage());
        }

        Storage::fake('local');
        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $drive = new class extends GoogleDriveService
        {
            public int $uploadCount = 0;

            public function __construct() {}

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-redis';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/REDIS';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                $this->uploadCount++;

                return [
                    'gdrive_file_id' => 'redis-file-1',
                    'gdrive_view_url' => 'https://drive.test/redis-file-1',
                ];
            }
        };

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $document->refresh();
        $this->assertSame(1, $drive->uploadCount);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('redis-file-1', $document->gdrive_file_id);
        $this->assertNull(Cache::store('redis')->get(UploadToGoogleDriveJob::fenceKey('student_document', $document->id)));
    }
}
