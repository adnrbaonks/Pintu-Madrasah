<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverStuckStudentDocumentsCommand;
use App\Exceptions\GoogleDriveLookupException;
use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\GeminiVerificationService;
use App\Services\GoogleDriveService;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class Wp051434GdriveRemediationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DOC_TYPE = 'student_document';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.google_drive.folder_id', 'active-folder-2026');
        config()->set('services.google_drive.shared_drive_id', null);
        config()->set('services.google_drive.lock_store', null);
        config()->set('services.google_drive.recovery_stale_minutes', 5);
        config()->set('services.google_drive.recovery_batch_size', 50);
        config()->set('services.google_drive.recovery_max_attempts', 5);
        config()->set('services.google_drive.recovery_cooldown_seconds', 300);
        config()->set('services.google_drive.recovery_max_cooldown_seconds', 3600);
        config()->set('services.google_drive.http_connect_timeout', 15);
        config()->set('services.google_drive.http_timeout', 120);
        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);
        config()->set('services.google_drive.reconcile_max_total_seconds', 15);
        config()->set('services.google_drive.lookup_page_size', 100);
        config()->set('services.google_drive.lookup_max_pages', 20);
        config()->set('services.google_drive.lookup_max_total_seconds', 60);

        Cache::flush();
        Storage::fake('local');
        Queue::fake();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function createDocument(array $overrides = [], ?\DateTimeInterface $updatedAt = null): StudentDocument
    {
        $student = Student::factory()->create();

        $document = StudentDocument::create(array_merge([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'ai_verification_result' => ['match_score' => 95],
            'upload_retries' => 0,
            'recovery_attempts' => 0,
            'upload_version' => 1,
        ], $overrides));

        $effectiveUpdatedAt = $updatedAt ?? now()->subMinutes(10);
        DB::table('student_documents')->where('id', $document->id)->update(['updated_at' => $effectiveUpdatedAt]);

        return $document->fresh();
    }

    private function archive(StudentDocument $document, string $content = '%PDF-1.4 remediation test'): string
    {
        $path = 'archives/student_document/'.$document->id.'.pdf';
        Storage::disk('local')->put($path, $content);

        return Storage::disk('local')->path($path);
    }

    private function archiveScoped(StudentDocument $document, int $version, string $extension, string $content = '%PDF-1.4 remediation test'): string
    {
        $path = StudentDocument::archivePathForVersion((string) $document->id, $version, $extension);
        Storage::disk('local')->put($path, $content);

        return Storage::disk('local')->path($path);
    }

    private function recovery(int $batch = 50, int $minutes = 5): string
    {
        Artisan::call('documents:recover-stuck-gdrive', [
            '--minutes' => $minutes,
            '--batch' => $batch,
        ]);

        return Artisan::output();
    }

    private function actingEditor(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('edit_students', 'web'));

        return $user;
    }

    private function makeDriveService(array $responses, array &$history, ?float &$clock = null): GoogleDriveService
    {
        config()->set('services.google_drive.service_account_json', null);
        config()->set('services.google_drive.client_id', null);
        config()->set('services.google_drive.client_secret', null);
        config()->set('services.google_drive.refresh_token', null);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        if ($clock !== null) {
            $service = new class('folder-1', $clock) extends GoogleDriveService
            {
                private float $clockRef;

                public function __construct(private ?string $forcedFolderId, float &$clockRef)
                {
                    $this->clockRef = &$clockRef;
                    parent::__construct();
                }

                public function ensureFolderPath(string $path): ?string
                {
                    return $this->forcedFolderId;
                }

                public function resolveArchivePath(string $type, object $model): string
                {
                    return 'ARSIP/TEST';
                }

                protected function monotonicNowSeconds(): float
                {
                    return $this->clockRef;
                }
            };
        } else {
            $service = new class('folder-1') extends GoogleDriveService
            {
                public function __construct(private ?string $forcedFolderId)
                {
                    parent::__construct();
                }

                public function ensureFolderPath(string $path): ?string
                {
                    return $this->forcedFolderId;
                }

                public function resolveArchivePath(string $type, object $model): string
                {
                    return 'ARSIP/TEST';
                }
            };
        }

        $service->setHttpClient($guzzle);

        return $service;
    }

    private function jsonFiles(array $files, ?string $nextPageToken = null, int $status = 200): Psr7Response
    {
        $body = ['kind' => 'drive#fileList', 'files' => $files];
        if ($nextPageToken !== null) {
            $body['nextPageToken'] = $nextPageToken;
        }

        return new Psr7Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function jsonError(int $status, string $message = 'error'): Psr7Response
    {
        return new Psr7Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode(['error' => ['code' => $status, 'message' => $message]], JSON_THROW_ON_ERROR)
        );
    }

    private function driveFile(string $id, string $key, string $docId, ?int $version = null): array
    {
        $props = [
            'pintu_idempotency_key' => $key,
            'pintu_doc_type' => self::DOC_TYPE,
            'pintu_doc_id' => $docId,
        ];
        if ($version !== null) {
            $props['pintu_doc_version'] = (string) $version;
        }

        return [
            'id' => $id,
            'name' => $id.'.pdf',
            'webViewLink' => 'https://drive.test/'.$id,
            'appProperties' => $props,
        ];
    }

    private function createdFile(string $id): Psr7Response
    {
        return new Psr7Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode(['id' => $id, 'webViewLink' => 'https://drive.test/'.$id], JSON_THROW_ON_ERROR)
        );
    }

    private function countPosts(array $history): int
    {
        return count(array_filter($history, function (array $entry) {
            /** @var RequestInterface $request */
            $request = $entry['request'];

            return strtoupper($request->getMethod()) === 'POST'
                && str_contains((string) $request->getUri()->getPath(), '/files');
        }));
    }

    private function countGets(array $history): int
    {
        return count(array_filter($history, function (array $entry) {
            /** @var RequestInterface $request */
            $request = $entry['request'];

            return strtoupper($request->getMethod()) === 'GET'
                && str_contains((string) $request->getUri()->getPath(), '/files');
        }));
    }

    private function requestBody(array $history, int $index = 0): string
    {
        /** @var RequestInterface $request */
        $request = $history[$index]['request'];

        return (string) $request->getBody();
    }

    private function uploadPath(): string
    {
        Storage::disk('local')->put('remediation-upload.pdf', '%PDF-1.4 versioned upload');

        return Storage::disk('local')->path('remediation-upload.pdf');
    }

    private function metadataFor(StudentDocument $document, ?int $version = null): array
    {
        $metadata = [
            'pintu_doc_type' => self::DOC_TYPE,
            'pintu_doc_id' => (string) $document->id,
        ];
        if ($version !== null && $version > 1) {
            $metadata[GoogleDriveService::VERSION_PROPERTY_KEY] = (string) $version;
        }

        return $metadata;
    }

    // ── C.1: re-upload version integrity ────────────────────────────────

    public function test_c1_01_first_upload_creates_version_one(): void
    {
        $user = $this->actingEditor();
        $student = Student::factory()->create();

        $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('akta.pdf', 100, 'application/pdf'),
        ])->assertOk();

        $document = StudentDocument::query()->where('student_id', $student->id)->firstOrFail();

        $this->assertSame(1, (int) $document->upload_version);
        $this->assertNull($document->previous_gdrive_file_id);
        $this->assertNull($document->superseded_at);
        Queue::assertPushed(ProcessStudentDocumentJob::class, 1);
    }

    public function test_c1_02_reupload_increments_version_and_records_previous_file(): void
    {
        $user = $this->actingEditor();
        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'file-v1',
            'gdrive_view_url' => 'https://drive.test/file-v1',
            'upload_version' => 1,
            'ai_verification_result' => ['match_score' => 90],
            'upload_retries' => 4,
        ]);

        $legacyKey = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('akta-baru.pdf', 100, 'application/pdf'),
        ])->assertOk();

        $document->refresh();

        $this->assertSame(2, (int) $document->upload_version);
        $this->assertSame('file-v1', $document->previous_gdrive_file_id);
        $this->assertSame('https://drive.test/file-v1', $document->previous_gdrive_view_url);
        $this->assertNotNull($document->superseded_at);
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame($legacyKey, $v2Key, 'Idempotency key versi 2 harus berbeda dari versi 1.');
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(0, (int) $document->recovery_attempts);
    }

    public function test_c1_03_version_two_lookup_ignores_version_one_file_and_uploads_new_file(): void
    {
        $document = $this->createDocument(['upload_version' => 2]);
        $v1Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([$this->driveFile('file-v1', $v1Key, (string) $document->id, 1)]),
            $this->createdFile('file-v2'),
        ], $history);

        $result = $drive->uploadFileIdempotent(
            $this->uploadPath(),
            'application/pdf',
            'akta.pdf',
            'folder-1',
            $v2Key,
            $this->metadataFor($document, 2)
        );

        $this->assertSame('file-v2', $result['gdrive_file_id']);
        $this->assertSame(1, $this->countPosts($history));
        $this->assertSame(1, $this->countGets($history));
        $this->assertStringContainsString($v2Key, (string) $history[0]['request']->getUri());
    }

    public function test_c1_04_retry_same_version_remains_idempotent(): void
    {
        $document = $this->createDocument(['upload_version' => 2]);
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([$this->driveFile('file-v2', $v2Key, (string) $document->id, 2)]),
            $this->jsonFiles([$this->driveFile('file-v2', $v2Key, (string) $document->id, 2)]),
        ], $history);

        $first = $drive->uploadFileIdempotent($this->uploadPath(), 'application/pdf', 'a.pdf', 'folder-1', $v2Key, $this->metadataFor($document, 2));
        $second = $drive->uploadFileIdempotent($this->uploadPath(), 'application/pdf', 'a.pdf', 'folder-1', $v2Key, $this->metadataFor($document, 2));

        $this->assertSame('file-v2', $first['gdrive_file_id']);
        $this->assertSame('file-v2', $second['gdrive_file_id']);
        $this->assertSame(0, $this->countPosts($history));
        $this->assertSame(2, $this->countGets($history));
    }

    public function test_c1_05_timeout_after_version_two_upload_reconciles_without_duplicate(): void
    {
        $document = $this->createDocument(['upload_version' => 2]);
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([]),
            $this->jsonError(500, 'backend timeout'),
            $this->jsonFiles([$this->driveFile('file-v2', $v2Key, (string) $document->id, 2)]),
        ], $history);

        $result = $drive->uploadFileIdempotent($this->uploadPath(), 'application/pdf', 'a.pdf', 'folder-1', $v2Key, $this->metadataFor($document, 2));

        $this->assertSame('file-v2', $result['gdrive_file_id']);
        $this->assertSame(1, $this->countPosts($history), 'Timeout setelah upload tidak boleh membuat file kedua.');
        $this->assertSame(2, $this->countGets($history));
    }

    public function test_c1_06_job_uses_persisted_version_and_version_metadata(): void
    {
        $document = $this->createDocument([
            'upload_version' => 2,
            'gdrive_dispatch_token' => 'receipt-v2',
            'gdrive_dispatched_at' => now(),
        ]);
        $path = $this->archiveScoped($document, 2, 'pdf');
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([]),
            $this->createdFile('file-v2'),
        ], $history);

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 2, 'receipt-v2'))->handle($drive);

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('file-v2', $document->gdrive_file_id);
        $this->assertStringContainsString($v2Key, (string) $history[0]['request']->getUri());
        $this->assertStringContainsString('pintu_doc_version', $this->requestBody($history, 1));
        $this->assertSame(1, $this->countPosts($history));
        $this->assertFileExists($path);
    }

    // ── Fail-closed legacy payload (WP0.5.14.3.4.4 / VI-01) ─────────────

    public function test_vi01_legacy_payload_without_identity_is_fail_closed_on_newer_version(): void
    {
        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);
        $this->archiveScoped($document, 2, 'pdf');

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertCount(0, $drive->uploads, 'Payload legacy tanpa snapshot tidak boleh mengunggah submission baru.');
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertNull($document->gdrive_file_id);
        $this->assertNull($document->failure_stage);
    }

    public function test_vi01_legacy_failed_callback_cannot_mark_newer_version_failed(): void
    {
        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))
            ->failed(new RuntimeException('legacy worker failed'));

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertNull($document->failure_stage);
        $this->assertNull($document->failure_reason);
    }

    public function test_vi01_legacy_payload_is_rejected_when_receipt_already_rotated(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'recovery-token',
            'gdrive_dispatched_at' => now(),
        ]);
        $this->archiveScoped($document, 1, 'pdf');

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertCount(0, $drive->uploads);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->status);
        $this->assertSame('recovery-token', $document->gdrive_dispatch_token);
    }

    public function test_vi01_legacy_payload_still_processes_untouched_v1_document(): void
    {
        $document = $this->createDocument(['status' => StudentDocument::STATUS_PENDING]);
        $this->archive($document);

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertCount(1, $drive->uploads, 'Kompatibilitas v1 tanpa receipt tetap berjalan.');
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_vi01_version_only_payload_without_token_is_fail_closed(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'current-token',
            'gdrive_dispatched_at' => now(),
        ]);
        $this->archiveScoped($document, 1, 'pdf');

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 1))->handle($drive);

        $document->refresh();

        $this->assertCount(0, $drive->uploads);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->status);
        $this->assertSame('current-token', $document->gdrive_dispatch_token);
    }

    // ── Redaksi log Drive (WP0.5.14.3.4.4 / SEC-01) ─────────────────────

    private function serviceWithInjectedDrive(\Google_Service_Drive $driveApi): GoogleDriveService
    {
        $service = new class extends GoogleDriveService
        {
            public function __construct() {}

            public function injectDrive(\Google_Service_Drive $driveApi): void
            {
                $this->folderId = 'folder-1';
                $this->service = $driveApi;
            }
        };

        $service->injectDrive($driveApi);

        return $service;
    }

    public function test_sec01_upload_file_exception_logs_are_redacted(): void
    {
        $files = Mockery::mock(\Google_Service_Drive_Files::class);
        $files->shouldReceive('create')->andThrow(
            new GoogleServiceException(
                'upload rejected Bearer ya29.SECRET-TOKEN-XYZ for https://www.googleapis.com/upload?key=AIzaSySECRET-KEY-123',
                400
            )
        );

        $driveApi = Mockery::mock(\Google_Service_Drive::class);
        $driveApi->files = $files;

        $service = $this->serviceWithInjectedDrive($driveApi);

        Log::spy();

        $this->assertNull($service->uploadFile($this->uploadPath(), 'application/pdf', 'kk.pdf'));

        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            $encoded = json_encode($context);

            return $message === '[GDRIVE] Error uploading file'
                && str_contains($encoded, '[REDACTED]')
                && ! str_contains($encoded, 'ya29.SECRET-TOKEN-XYZ')
                && ! str_contains($encoded, 'AIzaSySECRET-KEY-123');
        });
    }

    public function test_sec01_find_or_create_folder_exception_logs_are_redacted(): void
    {
        $files = Mockery::mock(\Google_Service_Drive_Files::class);
        $files->shouldReceive('listFiles')->andThrow(
            new GoogleServiceException(
                'list failed with refresh_token=SECRET-REFRESH-456 and Authorization: Bearer ya29.SECRET-TOKEN-ABC',
                401
            )
        );

        $driveApi = Mockery::mock(\Google_Service_Drive::class);
        $driveApi->files = $files;

        $service = $this->serviceWithInjectedDrive($driveApi);

        Log::spy();

        $method = new \ReflectionMethod(GoogleDriveService::class, 'findOrCreateFolder');
        $result = $method->invoke($service, 'SISWA', 'parent-1');

        $this->assertNull($result);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $encoded = json_encode($context);

            return $message === '[GDRIVE] Gagal siapkan folder'
                && str_contains($encoded, '[REDACTED]')
                && ! str_contains($encoded, 'SECRET-REFRESH-456')
                && ! str_contains($encoded, 'ya29.SECRET-TOKEN-ABC');
        });
    }

    // ── Queue-presence guard (WP0.5.14.3.4.4 / RC-01) ───────────────────

    private function insertQueuedUploadJob(string $documentId): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => UploadToGoogleDriveJob::class,
                'data' => ['command' => 'serialized-student_document-'.$documentId],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);
    }

    public function test_rc01_pending_with_stale_receipt_but_queued_job_is_not_duplicated(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'old-receipt',
            'gdrive_dispatched_at' => now()->subHours(3),
        ], now()->subMinutes(30));
        $this->archiveScoped($document, 1, 'pdf');

        $this->insertQueuedUploadJob((string) $document->id);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=0', $output);
        $this->assertStringContainsString('queued_present=1', $output);
        Queue::assertNothingPushed();
        $this->assertSame('old-receipt', $document->fresh()->gdrive_dispatch_token);
    }

    public function test_rc01_stale_receipt_without_queued_job_is_still_reaped(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'old-receipt',
            'gdrive_dispatched_at' => now()->subHours(3),
        ], now()->subMinutes(30));
        $this->archiveScoped($document, 1, 'pdf');

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=1', $output);
        $this->assertStringContainsString('queued_present=0', $output);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_rc01_stale_uploading_with_queued_retry_job_is_not_duplicated(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_UPLOADING,
            'gdrive_dispatch_token' => 'old-receipt',
            'gdrive_dispatched_at' => now()->subHours(3),
        ], now()->subMinutes(30));
        $this->archiveScoped($document, 1, 'pdf');

        $this->insertQueuedUploadJob((string) $document->id);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=0', $output);
        $this->assertStringContainsString('queued_present=1', $output);
        Queue::assertNothingPushed();
        $this->assertSame(StudentDocument::STATUS_UPLOADING, $document->fresh()->status);
    }

    public function test_c1_07_recovery_never_reuploads_superseded_or_uploaded_version(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'file-v2',
            'upload_version' => 2,
            'previous_gdrive_file_id' => 'file-v1',
            'superseded_at' => now()->subDay(),
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->fresh()->status);
        $this->assertSame('file-v2', $document->fresh()->gdrive_file_id);
        Queue::assertNothingPushed();
    }

    public function test_c1_08_second_reupload_moves_pointer_and_keeps_supersede_timestamp(): void
    {
        $user = $this->actingEditor();
        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'file-v2',
            'gdrive_view_url' => 'https://drive.test/file-v2',
            'upload_version' => 2,
            'previous_gdrive_file_id' => 'file-v1',
            'previous_gdrive_view_url' => 'https://drive.test/file-v1',
            'superseded_at' => now()->subDay(),
            'ai_verification_result' => ['match_score' => 90],
        ]);

        $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('akta-v3.pdf', 100, 'application/pdf'),
        ])->assertOk();

        $document->refresh();

        $this->assertSame(3, (int) $document->upload_version);
        $this->assertSame('file-v2', $document->previous_gdrive_file_id);
        $this->assertSame('https://drive.test/file-v2', $document->previous_gdrive_view_url);
        $this->assertTrue($document->superseded_at->greaterThan(now()->subMinute()));
    }

    public function test_c1_09_unauthorized_user_cannot_reupload(): void
    {
        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'file-v1',
            'upload_version' => 1,
        ]);
        $user = User::factory()->guru()->create();

        $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('akta.pdf', 100, 'application/pdf'),
        ])->assertForbidden();

        $document->refresh();

        $this->assertSame(1, (int) $document->upload_version);
        $this->assertSame('file-v1', $document->gdrive_file_id);
        Queue::assertNothingPushed();
    }

    public function test_c1_10_validation_failure_does_not_change_active_version(): void
    {
        $user = $this->actingEditor();
        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'file-v1',
            'upload_version' => 1,
        ]);

        $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('catatan.txt', 100, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $document->refresh();

        $this->assertSame(1, (int) $document->upload_version);
        $this->assertSame('file-v1', $document->gdrive_file_id);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        Queue::assertNothingPushed();
    }

    // ── C.2: recovery untuk status failed ───────────────────────────────

    public function test_c2_01_transient_drive_failure_is_recovered(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT,
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=1', $output);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertNull($document->fresh()->failure_stage);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
        Queue::assertNotPushed(ProcessStudentDocumentJob::class);
    }

    public function test_c2_02_permanent_drive_failure_is_not_recovered(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_PERMANENT,
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        $this->assertStringContainsString('needs_operator=1', $output);
        $this->assertStringContainsString($document->id, $output);
        Queue::assertNothingPushed();
    }

    public function test_c2_03_validation_failure_is_not_recovered(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_VALIDATION,
            'failure_reason' => 'invalid_document_type',
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        $this->assertStringContainsString('needs_operator=1', $output);
        Queue::assertNothingPushed();
    }

    public function test_c2_04_ai_failure_is_not_recovered_and_never_reruns_gemini(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_AI,
            'failure_reason' => StudentDocument::FAILURE_REASON_AI_FAILED,
            'ai_verification_result' => ['error' => 'AI gagal'],
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        Queue::assertNothingPushed();
    }

    public function test_c2_05_busy_failed_document_is_skipped(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT,
        ]);
        $this->archive($document);

        $lock = Cache::lock(UploadToGoogleDriveJob::lockKey(self::DOC_TYPE, $document->id), 30);
        $this->assertTrue($lock->get());

        try {
            $output = $this->recovery(10);

            $this->assertStringContainsString('busy=1', $output);
            $this->assertSame(StudentDocument::STATUS_FAILED, $document->fresh()->status);
            Queue::assertNothingPushed();
        } finally {
            $lock->release();
        }
    }

    public function test_c2_06_exhausted_failed_document_is_not_fetched_again(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT,
            'recovery_attempts' => 5,
        ]);
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        $this->assertStringContainsString('needs_operator=1', $output);
        $this->assertStringContainsString('exhausted=1', $output);
        Queue::assertNothingPushed();
    }

    public function test_c2_07_job_failed_marks_transient_drive_classification(): void
    {
        $document = $this->createDocument();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))
            ->failed(new GoogleDriveLookupException('timeout', reason: 'timeout', transient: true));

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertSame(StudentDocument::FAILURE_STAGE_DRIVE, $document->failure_stage);
        $this->assertSame(StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT, $document->failure_reason);
    }

    public function test_c2_08_job_failed_marks_permanent_metadata_conflict(): void
    {
        $document = $this->createDocument();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))
            ->failed(new GoogleDriveLookupException('metadata conflict', reason: 'metadata_conflict', transient: false));

        $document->refresh();

        $this->assertSame(StudentDocument::FAILURE_REASON_DRIVE_PERMANENT, $document->failure_reason);
        $this->recovery(10);
        Queue::assertNothingPushed();
    }

    public function test_c2_09_missing_archive_marks_permanent_archive_failure_and_is_not_recovered(): void
    {
        $document = $this->createDocument();

        $history = [];
        $drive = $this->makeDriveService([], $history);

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertSame(StudentDocument::FAILURE_STAGE_ARCHIVE, $document->failure_stage);
        $this->assertSame(StudentDocument::FAILURE_REASON_LOCAL_FILE_MISSING, $document->failure_reason);

        $this->recovery(10);
        Queue::assertNothingPushed();
    }

    // ── C.3: atomic claim sebelum dispatch ──────────────────────────────

    public function test_c3_01_compare_and_set_claim_only_first_dispatcher_wins(): void
    {
        $document = $this->createDocument();
        $command = new RecoverStuckStudentDocumentsCommand;

        $method = new \ReflectionMethod($command, 'claimForDispatch');
        $method->setAccessible(true);

        $first = $method->invoke($command, $document, 5);
        // Objek lama masih membawa status/updated_at sebelum klaim; CAS harus gagal.
        $second = $method->invoke($command, $document, 5);

        $this->assertSame(1, $first);
        $this->assertSame(0, $second);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->fresh()->status);
    }

    public function test_c3_02_ineligible_document_cannot_be_claimed(): void
    {
        $document = $this->createDocument(['status' => StudentDocument::STATUS_PROCESSING]);
        $command = new RecoverStuckStudentDocumentsCommand;

        $method = new \ReflectionMethod($command, 'claimForDispatch');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($command, $document, 5));
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->fresh()->status);
    }

    public function test_c3_03_dispatch_failure_reverts_claim_and_records_recovery_attempt(): void
    {
        $document = $this->createDocument();
        $this->archive($document);

        $this->mock(Dispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
        });

        $output = $this->recovery(10);

        $document->refresh();

        $this->assertStringContainsString('dispatch_failed=1', $output);
        $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $document->status);
        $this->assertNull($document->failure_stage);
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(1, (int) $document->recovery_attempts);
    }

    public function test_c3_04_stale_pending_claim_is_reaped(): void
    {
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
        ], now()->subMinutes(30));
        $this->archive($document);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=1', $output);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_c3_05_different_candidates_dispatch_independently(): void
    {
        $first = $this->createDocument([], now()->subMinutes(30));
        $second = $this->createDocument([], now()->subMinutes(20));
        $this->archive($first);
        $this->archive($second);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=2', $output);
        $this->assertSame(StudentDocument::STATUS_PENDING, $first->fresh()->status);
        $this->assertSame(StudentDocument::STATUS_PENDING, $second->fresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 2);
    }

    // ── C.4: pemisahan counter ──────────────────────────────────────────

    public function test_c4_01_successful_claim_counts_as_upload_attempt_not_recovery_failure(): void
    {
        $document = $this->createDocument();
        $this->archive($document);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([]),
            $this->createdFile('file-1'),
        ], $history);

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertSame(1, (int) $document->upload_retries);
        $this->assertSame(0, (int) $document->recovery_attempts);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_c4_02_missing_archive_increments_only_pre_dispatch_failures(): void
    {
        $document = $this->createDocument();

        $this->recovery(10);

        $document->refresh();

        // RC-02: arsip hilang = kegagalan pra-dispatch; recovery_attempts hanya
        // untuk dispatch yang benar-benar diklaim.
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(1, (int) $document->pre_dispatch_failures);
        $this->assertSame(0, (int) $document->recovery_attempts);
    }

    // ── C.5: konsistensi reason ─────────────────────────────────────────

    public function test_c5_01_non_timeout_transient_reconciliation_keeps_specific_reason(): void
    {
        config()->set('services.google_drive.reconcile_max_attempts', 1);
        $document = $this->createDocument();
        $key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([]),
            $this->jsonError(500),
            $this->jsonError(500),
        ], $history);

        try {
            $drive->uploadFileIdempotent($this->uploadPath(), 'application/pdf', 'a.pdf', 'folder-1', $key, $this->metadataFor($document));
            $this->fail('HTTP 500 saat upload/rekonsiliasi harus melempar exception.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('http_500', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(1, $this->countPosts($history));
    }

    public function test_c5_02_lookup_error_is_never_reported_as_not_found(): void
    {
        $document = $this->createDocument();
        $key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);

        $history = [];
        $drive = $this->makeDriveService([$this->jsonError(503)], $history);

        $result = $drive->lookupFileByIdempotencyKey($key, 'folder-1', $this->metadataFor($document));

        $this->assertTrue($result->isError());
        $this->assertSame('http_503', $result->errorReason);

        $this->expectException(GoogleDriveLookupException::class);

        $drive->findFileByIdempotencyKey($key);
    }

    // ── C.7: pagination > 10 halaman ────────────────────────────────────

    public function test_c7_01_finds_file_on_eleventh_page(): void
    {
        config()->set('services.google_drive.lookup_max_pages', 20);
        $document = $this->createDocument();
        $key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);

        $responses = [];
        for ($page = 1; $page <= 10; $page++) {
            $responses[] = $this->jsonFiles([], 'page-'.($page + 1));
        }
        $responses[] = $this->jsonFiles([$this->driveFile('file-11', $key, (string) $document->id)]);

        $history = [];
        $drive = $this->makeDriveService($responses, $history);

        $result = $drive->lookupFileByIdempotencyKey($key, 'folder-1', $this->metadataFor($document));

        $this->assertTrue($result->isFound());
        $this->assertSame('file-11', $result->gdriveFileId);
        $this->assertSame(11, $this->countGets($history));
    }

    public function test_c7_02_twenty_page_cap_is_fail_closed_before_upload(): void
    {
        config()->set('services.google_drive.lookup_max_pages', 20);
        $document = $this->createDocument();
        $key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);

        $responses = [];
        for ($page = 1; $page <= 20; $page++) {
            $responses[] = $this->jsonFiles([], 'page-'.($page + 1));
        }

        $history = [];
        $drive = $this->makeDriveService($responses, $history);

        $result = $drive->lookupFileByIdempotencyKey($key, 'folder-1', $this->metadataFor($document));

        $this->assertTrue($result->isError());
        $this->assertSame('pagination_limit_exceeded', $result->errorReason);
        $this->assertSame(20, $this->countGets($history));
    }

    public function test_c7_03_deadline_exhausted_mid_pagination_is_fail_closed(): void
    {
        config()->set('services.google_drive.lookup_max_total_seconds', 1.0);
        $document = $this->createDocument();
        $key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 1);
        $clock = 100.0;

        $responses = [
            function () use (&$clock) {
                $clock += 5.0;

                return $this->jsonFiles([], 'page-2');
            },
        ];

        $history = [];
        $drive = $this->makeDriveService($responses, $history, $clock);

        $result = $drive->lookupFileByIdempotencyKey($key, 'folder-1', $this->metadataFor($document));

        $this->assertTrue($result->isError());
        $this->assertSame('lookup_deadline_exceeded', $result->errorReason);
        $this->assertSame(1, $this->countGets($history));
    }

    // ── Final correctness regressions (WP0.5.14.3.4.2) ─────────────────

    public function test_c1_11_stale_ai_job_cannot_modify_newer_version(): void
    {
        Storage::fake('local');
        Queue::fake();

        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
            'ai_verification_result' => null,
        ]);
        $this->archiveScoped($document, 2, 'pdf');

        $tempPath = 'temp_docs/stale-ai-v1.pdf';
        Storage::disk('local')->put($tempPath, '%PDF-1.4 stale job');

        $aiCalls = 0;
        $gemini = $this->fakeGemini(function () use (&$aiCalls): array {
            $aiCalls++;

            return ['match_score' => 99];
        });

        (new ProcessStudentDocumentJob($document->id, $tempPath, 'application/pdf', 'stale.pdf', 20, 1))->handle($gemini);

        $document->refresh();

        $this->assertSame(0, $aiCalls, 'Job versi lama tidak boleh memanggil AI untuk submission baru.');
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertNull($document->ai_verification_result);
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
        Queue::assertNothingPushed();
    }

    public function test_c1_12_stale_drive_job_cannot_commit_success_over_newer_version(): void
    {
        Storage::fake('local');

        $document = $this->createDocument([
            'upload_version' => 1,
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'stale-receipt-1',
            'gdrive_dispatched_at' => now(),
        ]);
        $this->archiveScoped($document, 1, 'pdf');

        $drive = $this->recordingDrive(function () use ($document): void {
            StudentDocument::query()->whereKey($document->id)->update([
                'upload_version' => 2,
                'status' => StudentDocument::STATUS_PROCESSING,
                'gdrive_file_id' => null,
                'gdrive_view_url' => null,
                'ai_verification_result' => ['match_score' => 91],
            ]);
        });

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 1, 'stale-receipt-1'))->handle($drive);

        $document->refresh();

        $this->assertCount(1, $drive->uploads, 'Upload lama boleh selesai di Drive tetapi tidak boleh commit.');
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertNull($document->gdrive_file_id);
        $this->assertNull($document->failure_stage);
    }

    public function test_c1_13_stale_drive_failed_callback_cannot_mark_newer_version_failed(): void
    {
        Storage::fake('local');

        $document = $this->createDocument([
            'upload_version' => 1,
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'stale-receipt-1',
            'gdrive_dispatched_at' => now(),
        ]);
        $this->archiveScoped($document, 1, 'pdf');

        $drive = $this->recordingDrive(function () use ($document): void {
            StudentDocument::query()->whereKey($document->id)->update([
                'upload_version' => 2,
                'status' => StudentDocument::STATUS_PROCESSING,
                'ai_verification_result' => ['match_score' => 88],
            ]);

            throw new RuntimeException('Permanent Google Drive 403 error');
        });

        $job = new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 1, 'stale-receipt-1');

        try {
            $job->handle($drive);
        } catch (RuntimeException) {
            // expected
        }

        $job->failed(new RuntimeException('Permanent Google Drive 403 error'));

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertNull($document->failure_stage);
        $this->assertNull($document->gdrive_file_id);
    }

    public function test_c2_10_pdf_to_jpg_switch_uses_active_version_archive(): void
    {
        Storage::fake('local');

        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'receipt-v2',
            'gdrive_dispatched_at' => now(),
        ]);

        Storage::disk('local')->put('archives/student_document/'.$document->id.'.pdf', '%PDF-1.4 versi lama');
        $this->archiveScoped($document, 2, 'jpg', 'JPEG-BYTES-VERSI-2');

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 2, 'receipt-v2'))->handle($drive);

        $document->refresh();

        $this->assertCount(1, $drive->uploads);
        $this->assertStringEndsWith('/v2.jpg', $drive->uploads[0]['filePath']);
        $this->assertSame('v2.jpg', $drive->uploads[0]['originalName']);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_c2_11_missing_active_version_archive_never_falls_back_to_old_version(): void
    {
        Storage::fake('local');

        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'receipt-v2',
            'gdrive_dispatched_at' => now(),
        ]);

        Storage::disk('local')->put('archives/student_document/'.$document->id.'.pdf', '%PDF-1.4 versi lama');

        $drive = $this->recordingDrive();

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id, 2, 'receipt-v2'))->handle($drive);

        $document->refresh();

        $this->assertCount(0, $drive->uploads);
        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertSame(StudentDocument::FAILURE_STAGE_ARCHIVE, $document->failure_stage);
        $this->assertSame(StudentDocument::FAILURE_REASON_LOCAL_FILE_MISSING, $document->failure_reason);
    }

    public function test_c7_04_pending_with_valid_receipt_is_not_reaped_but_stale_receipt_is(): void
    {
        Storage::fake('local');
        Queue::fake();
        Cache::flush();

        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
        ], now()->subMinutes(30));
        $this->archiveScoped($document, 1, 'pdf');

        DB::table('student_documents')->where('id', $document->id)->update([
            'gdrive_dispatch_token' => 'valid-receipt',
            'gdrive_dispatched_at' => now(),
        ]);

        $output = $this->recovery(10);

        $this->assertStringContainsString('found=0', $output);
        Queue::assertNothingPushed();

        DB::table('student_documents')->where('id', $document->id)->update([
            'gdrive_dispatched_at' => now()->subHours(2),
            'updated_at' => now()->subMinutes(10),
        ]);

        $output = $this->recovery(10);

        $this->assertStringContainsString('dispatched=1', $output);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_c8_01_exhausted_metric_excludes_active_and_non_recoverable_documents(): void
    {
        Storage::fake('local');
        Queue::fake();
        Cache::flush();

        $activeUpload = $this->createDocument([
            'status' => StudentDocument::STATUS_UPLOADING,
            'upload_retries' => 5,
            'recovery_attempts' => 5,
        ]);
        $this->archiveScoped($activeUpload, 1, 'pdf');

        $processing = $this->createDocument([
            'status' => StudentDocument::STATUS_PROCESSING,
            'upload_retries' => 5,
            'recovery_attempts' => 5,
        ]);

        $exhausted = $this->createDocument([
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'upload_retries' => 0,
            'recovery_attempts' => 5,
        ], now()->subMinutes(30));

        $output = $this->recovery(10);

        $this->assertStringContainsString('exhausted=1', $output);
        $this->assertStringContainsString('needs_operator=1', $output);
        $this->assertStringContainsString((string) $exhausted->id, $output);
        $this->assertStringNotContainsString((string) $activeUpload->id, $output);
        $this->assertStringNotContainsString((string) $processing->id, $output);
        Queue::assertNothingPushed();
    }

    public function test_c9_01_403_rate_limit_is_transient_and_permission_denied_is_permanent(): void
    {
        $rateLimit = GoogleDriveService::classifyDriveException(
            new GoogleServiceException('rate', 403, null, [['reason' => 'rateLimitExceeded']])
        );
        $userRateLimit = GoogleDriveService::classifyDriveException(
            new GoogleServiceException('user rate', 403, null, [['reason' => 'userRateLimitExceeded']])
        );
        $permission = GoogleDriveService::classifyDriveException(
            new GoogleServiceException('forbidden', 403, null, [['reason' => 'permissionDenied']])
        );
        $unauthorized = GoogleDriveService::classifyDriveException(
            new GoogleServiceException('unauthorized', 401)
        );
        $tooMany = GoogleDriveService::classifyDriveException(
            new GoogleServiceException('too many', 429)
        );

        $this->assertTrue($rateLimit['transient']);
        $this->assertSame('http_403_rate_limit', $rateLimit['reason']);
        $this->assertTrue($userRateLimit['transient']);
        $this->assertFalse($permission['transient']);
        $this->assertSame('http_403', $permission['reason']);
        $this->assertFalse($unauthorized['transient']);
        $this->assertTrue($tooMany['transient']);
    }

    public function test_c10_01_sync_ai_failure_is_preserved_by_dispatch_catch(): void
    {
        Storage::fake('local');

        $user = $this->actingEditor();
        $student = Student::factory()->create();

        $this->mock(Dispatcher::class, function ($mock) use ($student): void {
            $mock->shouldReceive('dispatch')->andReturnUsing(function () use ($student): void {
                $document = StudentDocument::query()->where('student_id', $student->id)->firstOrFail();
                $document->update([
                    'status' => StudentDocument::STATUS_FAILED,
                    'failure_stage' => StudentDocument::FAILURE_STAGE_AI,
                    'failure_reason' => StudentDocument::FAILURE_REASON_AI_FAILED,
                    'ai_verification_result' => ['error' => 'AI gagal nyata'],
                ]);

                throw new RuntimeException('sync queue failure');
            });
        });

        try {
            $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
                'document_type' => 'akta_kelahiran',
                'file' => UploadedFile::fake()->create('akta.pdf', 100, 'application/pdf'),
            ]);
        } catch (\Throwable) {
            // Exception dispatch diteruskan controller; state yang diuji ada di DB.
        }

        $document = StudentDocument::query()->where('student_id', $student->id)->firstOrFail();

        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertSame(StudentDocument::FAILURE_STAGE_AI, $document->failure_stage);
        $this->assertSame(StudentDocument::FAILURE_REASON_AI_FAILED, $document->failure_reason);
        $this->assertNotSame(StudentDocument::FAILURE_REASON_QUEUE_UNAVAILABLE, $document->failure_reason);
        $this->assertCount(1, Storage::disk('local')->files('temp_docs'), 'File sementara yang masih diperlukan tidak boleh dihapus.');
    }

    public function test_c4_01_manual_retry_routes_ai_failure_to_ai_job_and_resets_counters(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->actingEditor();
        $document = $this->createDocument([
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_AI,
            'failure_reason' => StudentDocument::FAILURE_REASON_AI_FAILED,
            'ai_verification_result' => ['error' => 'AI gagal'],
            'upload_retries' => 2,
            'recovery_attempts' => 3,
        ]);
        $this->archiveScoped($document, 1, 'pdf');

        $this->actingAs($user)
            ->post('/documents/student_document/'.$document->id.'/retry')
            ->assertRedirect();

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertSame(1, $document->currentUploadVersion());
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(0, (int) $document->recovery_attempts);
        $this->assertNull($document->failure_stage);
        Queue::assertPushed(ProcessStudentDocumentJob::class, 1);
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);
        $this->assertCount(1, Storage::disk('local')->files('temp_docs'));
    }

    public function test_c4_02_manual_retry_routes_drive_failure_to_upload_job_same_version(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->actingEditor();
        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT,
            'upload_retries' => 2,
            'recovery_attempts' => 3,
        ]);
        $this->archiveScoped($document, 2, 'pdf');

        $this->actingAs($user)
            ->post('/documents/student_document/'.$document->id.'/retry')
            ->assertRedirect();

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_PENDING, $document->status);
        $this->assertSame(2, $document->currentUploadVersion());
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(0, (int) $document->recovery_attempts);
        $this->assertNull($document->failure_stage);
        $this->assertNotNull($document->gdrive_dispatch_token);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
        Queue::assertNotPushed(ProcessStudentDocumentJob::class);
    }

    public function test_c4_03_manual_retry_without_active_archive_blocks_drive_only_dispatch(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = $this->actingEditor();
        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_FAILED,
            'failure_stage' => StudentDocument::FAILURE_STAGE_DRIVE,
            'failure_reason' => StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT,
        ]);

        Storage::disk('local')->put('archives/student_document/'.$document->id.'.pdf', '%PDF-1.4 versi lama');

        $this->actingAs($user)
            ->post('/documents/student_document/'.$document->id.'/retry')
            ->assertRedirect()
            ->assertSessionHas('error');

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertSame(2, $document->currentUploadVersion());
        Queue::assertNothingPushed();
    }

    public function test_c2_12_archive_show_resolves_version_scoped_student_archive(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('view_student_documents', 'web'));

        $document = $this->createDocument(['upload_version' => 2]);
        $this->archiveScoped($document, 2, 'pdf', '%PDF-1.4 versi dua');

        $this->actingAs($user)
            ->get('/archives/student_document/'.$document->id.'.pdf')
            ->assertOk();
    }

    private function fakeGemini(callable $callback): GeminiVerificationService
    {
        return new class($callback) extends GeminiVerificationService
        {
            /** @var callable */
            private $callback;

            public function __construct(callable $callback)
            {
                $this->callback = $callback;
            }

            public function verifyDocument(string $filePath, string $mimeType, array $currentData): ?array
            {
                return ($this->callback)($filePath, $mimeType, $currentData);
            }
        };
    }

    private function recordingDrive(?callable $onUpload = null): GoogleDriveService
    {
        return new class($onUpload) extends GoogleDriveService
        {
            /** @var array<int, array<string, mixed>> */
            public array $uploads = [];

            /** @var callable|null */
            private $onUpload;

            public function __construct(?callable $onUpload = null)
            {
                $this->onUpload = $onUpload;
            }

            public function ensureFolderPath(string $path): ?string
            {
                return 'folder-id';
            }

            public function resolveArchivePath(string $type, object $model): string
            {
                return 'ARSIP/TEST';
            }

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                $this->uploads[] = compact('filePath', 'mimeType', 'originalName', 'folderId');

                if ($this->onUpload !== null) {
                    ($this->onUpload)($filePath, $mimeType, $originalName);
                }

                return [
                    'gdrive_file_id' => 'file-final',
                    'gdrive_view_url' => 'https://drive.test/file-final',
                ];
            }
        };
    }
}
