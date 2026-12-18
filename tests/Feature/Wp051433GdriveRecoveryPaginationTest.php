<?php

namespace Tests\Feature;

use App\Exceptions\GoogleDriveLookupException;
use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\GoogleDriveService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Throwable;

class Wp051433GdriveRecoveryPaginationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DOC_TYPE = 'student_document';

    private const DOC_ID = '11111111-1111-4111-8111-111111111111';

    private const IDEMPOTENCY_KEY = 'pagination-idempotency-key';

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
        config()->set('services.google_drive.lookup_page_size', 2);
        config()->set('services.google_drive.lookup_max_pages', 5);
        config()->set('services.google_drive.lookup_max_total_seconds', 60);

        Cache::flush();
        Storage::fake('local');
        Queue::fake();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Recovery scheduler: fairness, bounded retry, cooldown, observability
    // ─────────────────────────────────────────────────────────────────────

    private function createRecoveryDocument(array $overrides = [], ?\DateTimeInterface $updatedAt = null): StudentDocument
    {
        $student = Student::factory()->create();

        $document = StudentDocument::create(array_merge([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'ai_verification_result' => ['match_score' => 95],
            'upload_retries' => 0,
        ], $overrides));

        $effectiveUpdatedAt = $updatedAt ?? now()->subMinutes(10);
        DB::table('student_documents')->where('id', $document->id)->update(['updated_at' => $effectiveUpdatedAt]);

        return $document->fresh();
    }

    private function putLocalArchive(StudentDocument $document): string
    {
        $path = 'archives/student_document/'.$document->id.'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 wp051433 recovery pagination content');

        return $path;
    }

    private function runRecovery(int $batch = 50, int $minutes = 5): string
    {
        Artisan::call('documents:recover-stuck-gdrive', [
            '--minutes' => $minutes,
            '--batch' => $batch,
        ]);

        return Artisan::output();
    }

    public function test_recovery_01_missing_archive_does_not_monopolise_the_next_batch(): void
    {
        $missing = $this->createRecoveryDocument([], now()->subMinutes(30));
        $valid = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($valid);

        $first = $this->runRecovery(1);

        $this->assertStringContainsString('found=1', $first);
        $this->assertStringContainsString('missing_archive=1', $first);
        // C.4 + RC-02: kegagalan pra-dispatch menaikkan pre_dispatch_failures,
        // bukan recovery_attempts (hanya untuk dispatch yang diklaim).
        $this->assertSame(1, $missing->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $missing->fresh()->recovery_attempts);
        $this->assertSame(0, $missing->fresh()->upload_retries);
        Queue::assertNothingPushed();

        $second = $this->runRecovery(1);

        $this->assertStringContainsString('dispatched=1', $second);
        $this->assertSame(StudentDocument::STATUS_PENDING, $valid->fresh()->status);
        $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $missing->fresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_recovery_02_repeated_failures_enter_exponential_cooldown_and_are_skipped(): void
    {
        $document = $this->createRecoveryDocument([], now()->subMinutes(20));

        $this->runRecovery(1);

        $this->assertSame(1, $document->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $document->fresh()->recovery_attempts);
        $this->assertSame(0, $document->fresh()->upload_retries);
        $this->assertTrue(Cache::has('student_document:gdrive_recovery_cooldown:'.$document->id));

        $second = $this->runRecovery(1);

        $this->assertStringContainsString('cooldown=1', $second);
        $this->assertSame(1, $document->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $document->fresh()->recovery_attempts);
        Queue::assertNothingPushed();
    }

    public function test_recovery_03_valid_document_gets_a_turn_after_a_failed_document(): void
    {
        $failed = $this->createRecoveryDocument([], now()->subMinutes(30));
        $valid = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($valid);

        $this->runRecovery(1);
        $this->assertSame(1, $failed->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $failed->fresh()->recovery_attempts);
        Queue::assertNothingPushed();

        $this->runRecovery(1);
        $this->assertSame(StudentDocument::STATUS_PENDING, $valid->fresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_recovery_04_busy_worker_is_skipped_without_duplicate_dispatch(): void
    {
        $document = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($document);

        $workerLock = Cache::lock(UploadToGoogleDriveJob::lockKey('student_document', $document->id), 30);
        $this->assertTrue($workerLock->get());

        try {
            $output = $this->runRecovery(1);

            $this->assertStringContainsString('busy=1', $output);
            $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $document->fresh()->status);
            Queue::assertNothingPushed();
        } finally {
            $workerLock->release();
        }
    }

    public function test_recovery_05_does_not_rerun_gemini_and_keeps_verification_result(): void
    {
        $document = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($document);
        $originalVerification = $document->ai_verification_result;

        $this->runRecovery(1);

        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
        Queue::assertNotPushed(ProcessStudentDocumentJob::class);
        $this->assertSame($originalVerification, $document->fresh()->ai_verification_result);
    }

    public function test_recovery_06_uploaded_document_is_never_reprocessed(): void
    {
        $document = $this->createRecoveryDocument([
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'already-uploaded-file',
            'gdrive_view_url' => 'https://drive.test/already-uploaded-file',
        ], now()->subMinutes(20));

        $output = $this->runRecovery(1);

        $this->assertStringContainsString('found=0', $output);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->fresh()->status);
        $this->assertSame('already-uploaded-file', $document->fresh()->gdrive_file_id);
        Queue::assertNothingPushed();
    }

    public function test_recovery_07_stale_worker_cannot_overwrite_uploaded_document(): void
    {
        $document = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($document);

        $documentId = $document->id;
        $drive = new class($documentId) extends GoogleDriveService
        {
            public function __construct(private string $documentId) {}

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
                StudentDocument::whereKey($this->documentId)->update([
                    'status' => StudentDocument::STATUS_UPLOADED,
                    'gdrive_file_id' => 'fresh-worker-file',
                    'gdrive_view_url' => 'https://drive.test/fresh-worker-file',
                ]);

                return [
                    'gdrive_file_id' => 'stale-worker-file',
                    'gdrive_view_url' => 'https://drive.test/stale-worker-file',
                ];
            }
        };

        $job = new UploadToGoogleDriveJob('student_document', $document->id);
        $job->handle($drive);

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('fresh-worker-file', $document->gdrive_file_id);

        $job->failed(new RuntimeException('stale worker failure'));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('fresh-worker-file', $document->gdrive_file_id);
    }

    public function test_recovery_08_one_document_exception_does_not_stop_the_whole_batch(): void
    {
        $missing = $this->createRecoveryDocument([], now()->subMinutes(30));
        $valid = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($valid);

        $output = $this->runRecovery(2);

        $this->assertStringContainsString('failed=1', $output);
        $this->assertStringContainsString('dispatched=1', $output);
        $this->assertSame(1, $missing->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $missing->fresh()->recovery_attempts);
        $this->assertSame(StudentDocument::STATUS_PENDING, $valid->fresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_recovery_09_retry_exhausted_document_is_identifiable_by_operator(): void
    {
        $document = $this->createRecoveryDocument([
            'pre_dispatch_failures' => 4,
        ], now()->subMinutes(20));

        $first = $this->runRecovery(1);

        $this->assertStringContainsString('needs_operator=1', $first);
        $this->assertStringContainsString($document->id, $first);
        // RC-02: exhausted pra-dispatch tetap terdeteksi operator, tanpa
        // menyentuh recovery_attempts (counter dispatch yang diklaim).
        $this->assertSame(5, $document->fresh()->pre_dispatch_failures);
        $this->assertSame(0, $document->fresh()->recovery_attempts);
        Queue::assertNothingPushed();

        $second = $this->runRecovery(1);

        $this->assertStringContainsString('found=0', $second);
        $this->assertStringContainsString('needs_operator=1', $second);
        $this->assertStringContainsString('exhausted=1', $second);
        $this->assertStringContainsString($document->id, $second);
        Queue::assertNothingPushed();
    }

    public function test_recovery_10_concurrent_command_invocations_remain_idempotent(): void
    {
        $document = $this->createRecoveryDocument([], now()->subMinutes(20));
        $this->putLocalArchive($document);

        $this->runRecovery(1);
        $this->runRecovery(1);

        $this->assertSame(StudentDocument::STATUS_PENDING, $document->fresh()->status);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_recovery_11_reupload_resets_retry_counter_for_new_submission(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('edit_students', 'web'));

        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_AI_COMPLETED,
            'gdrive_file_id' => 'legacy-file-id',
            'ai_verification_result' => ['match_score' => 90],
            'upload_retries' => 5,
        ]);

        $response = $this->actingAs($user)->post('/students/'.$student->id.'/documents', [
            'document_type' => 'akta_kelahiran',
            'file' => UploadedFile::fake()->create('akta.pdf', 100, 'application/pdf'),
        ]);

        $response->assertOk();

        $document->refresh();
        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(0, (int) $document->recovery_attempts);
        $this->assertSame(2, (int) $document->upload_version);
        $this->assertSame('legacy-file-id', $document->previous_gdrive_file_id);
        $this->assertNotNull($document->superseded_at);
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertNull($document->gdrive_file_id);
        Queue::assertPushed(ProcessStudentDocumentJob::class, 1);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Google Drive lookup pagination
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  array<int, Psr7Response|Throwable|callable>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function makeDriveService(array $responses, array &$history, ?string $sharedDriveId = null): GoogleDriveService
    {
        config()->set('services.google_drive.service_account_json', null);
        config()->set('services.google_drive.client_id', null);
        config()->set('services.google_drive.client_secret', null);
        config()->set('services.google_drive.refresh_token', null);
        config()->set('services.google_drive.folder_id', 'active-folder-2026');
        config()->set('services.google_drive.shared_drive_id', $sharedDriveId);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $service = new class('active-folder-2026') extends GoogleDriveService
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
                return 'ARSIP_DIGITAL_MADRASAH/SISWA/2026-2027/VII-A/TEST';
            }
        };

        $service->setHttpClient($guzzle);

        return $service;
    }

    /**
     * @param  array<int, Psr7Response|Throwable|callable>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function makeClockDriveService(array $responses, array &$history, float &$clockNow): GoogleDriveService
    {
        config()->set('services.google_drive.service_account_json', null);
        config()->set('services.google_drive.client_id', null);
        config()->set('services.google_drive.client_secret', null);
        config()->set('services.google_drive.refresh_token', null);
        config()->set('services.google_drive.folder_id', 'active-folder-2026');
        config()->set('services.google_drive.shared_drive_id', null);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $service = new class('active-folder-2026', $clockNow) extends GoogleDriveService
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
                return 'ARSIP_DIGITAL_MADRASAH/SISWA/2026-2027/VII-A/TEST';
            }

            protected function monotonicNowSeconds(): float
            {
                return $this->clockRef;
            }
        };

        $service->setHttpClient($guzzle);

        return $service;
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     */
    private function jsonFilesResponse(array $files, ?string $nextPageToken = null, int $status = 200): Psr7Response
    {
        $body = ['kind' => 'drive#fileList', 'files' => $files];
        if ($nextPageToken !== null) {
            $body['nextPageToken'] = $nextPageToken;
        }

        return new Psr7Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    private function jsonErrorResponse(int $status, string $message): Psr7Response
    {
        return new Psr7Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode([
                'error' => [
                    'code' => $status,
                    'message' => $message,
                ],
            ], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, string>
     */
    private function driveFile(string $id, string $key = self::IDEMPOTENCY_KEY, string $docType = self::DOC_TYPE, string $docId = self::DOC_ID): array
    {
        return [
            'id' => $id,
            'name' => $id.'.pdf',
            'webViewLink' => 'https://drive.test/'.$id,
            'appProperties' => [
                'pintu_idempotency_key' => $key,
                'pintu_doc_type' => $docType,
                'pintu_doc_id' => $docId,
            ],
        ];
    }

    /**
     * @return array{pintu_doc_type: string, pintu_doc_id: string}
     */
    private function expectedMetadata(): array
    {
        return [
            'pintu_doc_type' => self::DOC_TYPE,
            'pintu_doc_id' => self::DOC_ID,
        ];
    }

    private function uploadTestFilePath(): string
    {
        $path = 'pagination-test.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 pagination upload test');

        return Storage::disk('local')->path($path);
    }

    /**
     * @param  array<int, array<string, mixed>>  $history
     */
    private function countUploadRequests(array $history): int
    {
        $count = 0;
        foreach ($history as $entry) {
            /** @var RequestInterface $request */
            $request = $entry['request'];
            if (strtoupper($request->getMethod()) === 'POST' && str_contains((string) $request->getUri()->getPath(), '/files')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array<string, mixed>>  $history
     */
    private function countLookupRequests(array $history): int
    {
        $count = 0;
        foreach ($history as $entry) {
            /** @var RequestInterface $request */
            $request = $entry['request'];
            if (strtoupper($request->getMethod()) === 'GET' && str_contains((string) $request->getUri()->getPath(), '/files')) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array<string, mixed>>  $history
     * @return array<int, ?string>
     */
    private function lookupPageTokens(array $history): array
    {
        $tokens = [];
        foreach ($history as $entry) {
            /** @var RequestInterface $request */
            $request = $entry['request'];
            if (strtoupper($request->getMethod()) !== 'GET') {
                continue;
            }

            parse_str($request->getUri()->getQuery(), $query);
            $tokens[] = isset($query['pageToken']) && is_string($query['pageToken']) ? $query['pageToken'] : null;
        }

        return $tokens;
    }

    private function assertFoundWithoutUpload(string $expectedFileId, int $expectedLookups): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([$this->driveFile($expectedFileId)], 'page-2'),
            $this->jsonFilesResponse([$this->driveFile($expectedFileId)], null),
        ], $history);

        $result = $service->uploadFileIdempotent(
            $this->uploadTestFilePath(),
            'application/pdf',
            'test.pdf',
            'active-folder-2026',
            self::IDEMPOTENCY_KEY,
            $this->expectedMetadata()
        );

        $this->assertIsArray($result);
        $this->assertSame($expectedFileId, $result['gdrive_file_id']);
        $this->assertSame($expectedLookups, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_01_finds_file_on_the_first_page_without_upload(): void
    {
        $this->assertFoundWithoutUpload('file-page-1', 1);
    }

    public function test_pagination_02_finds_file_on_the_second_page_after_checking_the_first_page(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([$this->driveFile('file-other', 'another-key')], 'page-2'),
            $this->jsonFilesResponse([$this->driveFile('file-page-2')], null),
        ], $history);

        $result = $service->uploadFileIdempotent(
            $this->uploadTestFilePath(),
            'application/pdf',
            'test.pdf',
            'active-folder-2026',
            self::IDEMPOTENCY_KEY,
            $this->expectedMetadata()
        );

        $this->assertIsArray($result);
        $this->assertSame('file-page-2', $result['gdrive_file_id']);
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
        $this->assertSame([null, 'page-2'], $this->lookupPageTokens($history));
    }

    public function test_pagination_03_finds_file_on_the_last_page_after_checking_all_pages(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonFilesResponse([], 'page-3'),
            $this->jsonFilesResponse([$this->driveFile('file-page-3')], null),
        ], $history);

        $result = $service->uploadFileIdempotent(
            $this->uploadTestFilePath(),
            'application/pdf',
            'test.pdf',
            'active-folder-2026',
            self::IDEMPOTENCY_KEY,
            $this->expectedMetadata()
        );

        $this->assertIsArray($result);
        $this->assertSame('file-page-3', $result['gdrive_file_id']);
        $this->assertSame(3, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
        $this->assertSame([null, 'page-2', 'page-3'], $this->lookupPageTokens($history));
    }

    public function test_pagination_04_not_found_only_after_all_pages_and_then_upload_still_works(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonFilesResponse([], null),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'new-upload-file',
                'webViewLink' => 'https://drive.test/new-upload-file',
            ], JSON_THROW_ON_ERROR)),
        ], $history);

        $result = $service->uploadFileIdempotent(
            $this->uploadTestFilePath(),
            'application/pdf',
            'test.pdf',
            'active-folder-2026',
            self::IDEMPOTENCY_KEY,
            $this->expectedMetadata()
        );

        $this->assertIsArray($result);
        $this->assertSame('new-upload-file', $result['gdrive_file_id']);
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history));
    }

    public function test_pagination_05_error_on_second_page_is_lookup_error_and_blocks_upload(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonErrorResponse(500, 'internal error'),
        ], $history);

        try {
            $service->uploadFileIdempotent(
                $this->uploadTestFilePath(),
                'application/pdf',
                'test.pdf',
                'active-folder-2026',
                self::IDEMPOTENCY_KEY,
                $this->expectedMetadata()
            );
            $this->fail('Expected GoogleDriveLookupException for page-2 API error.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('http_500', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_06_invalid_pagination_token_is_lookup_error_and_blocks_upload(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonFilesResponse([], 'page-2'),
        ], $history);

        try {
            $service->uploadFileIdempotent(
                $this->uploadTestFilePath(),
                'application/pdf',
                'test.pdf',
                'active-folder-2026',
                self::IDEMPOTENCY_KEY,
                $this->expectedMetadata()
            );
            $this->fail('Expected GoogleDriveLookupException for repeated pagination token.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('pagination_token_invalid', $e->reason());
            $this->assertFalse($e->isTransient());
        }

        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_07_max_page_limit_is_lookup_error_and_blocks_upload(): void
    {
        config()->set('services.google_drive.lookup_max_pages', 2);

        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonFilesResponse([], 'page-3'),
        ], $history);

        try {
            $service->uploadFileIdempotent(
                $this->uploadTestFilePath(),
                'application/pdf',
                'test.pdf',
                'active-folder-2026',
                self::IDEMPOTENCY_KEY,
                $this->expectedMetadata()
            );
            $this->fail('Expected GoogleDriveLookupException when max lookup pages are reached.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('pagination_limit_exceeded', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_08_metadata_conflict_on_later_page_is_not_not_found_and_blocks_upload(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([$this->driveFile('file-other', 'another-key')], 'page-2'),
            $this->jsonFilesResponse([$this->driveFile('file-conflict', self::IDEMPOTENCY_KEY, 'wrong_type')], null),
        ], $history);

        try {
            $service->uploadFileIdempotent(
                $this->uploadTestFilePath(),
                'application/pdf',
                'test.pdf',
                'active-folder-2026',
                self::IDEMPOTENCY_KEY,
                $this->expectedMetadata()
            );
            $this->fail('Expected GoogleDriveLookupException for metadata conflict on page 2.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('metadata_conflict', $e->reason());
            $this->assertFalse($e->isTransient());
        }

        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_09_no_upload_happens_before_the_complete_lookup_finishes(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([$this->driveFile('file-other', 'another-key')], 'page-2'),
            $this->jsonFilesResponse([$this->driveFile('file-page-2')], null),
        ], $history);

        $result = $service->uploadFileIdempotent(
            $this->uploadTestFilePath(),
            'application/pdf',
            'test.pdf',
            'active-folder-2026',
            self::IDEMPOTENCY_KEY,
            $this->expectedMetadata()
        );

        $this->assertIsArray($result);
        $this->assertSame('file-page-2', $result['gdrive_file_id']);
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_pagination_10_shared_drive_pagination_preserves_corpora_and_drive_id(): void
    {
        $history = [];
        $service = $this->makeDriveService([
            $this->jsonFilesResponse([], 'page-2'),
            $this->jsonFilesResponse([$this->driveFile('file-shared-drive')], null),
        ], $history, 'shared-drive-123');

        $result = $service->lookupFileByIdempotencyKey(
            self::IDEMPOTENCY_KEY,
            'active-folder-2026',
            $this->expectedMetadata()
        );

        $this->assertTrue($result->isFound());
        $this->assertSame('file-shared-drive', $result->gdriveFileId);
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        parse_str($history[0]['request']->getUri()->getQuery(), $firstQuery);
        parse_str($history[1]['request']->getUri()->getQuery(), $secondQuery);

        $this->assertSame('drive', $firstQuery['corpora']);
        $this->assertSame('shared-drive-123', $firstQuery['driveId']);
        $this->assertStringContainsString('nextPageToken', $firstQuery['fields']);
        $this->assertArrayNotHasKey('pageToken', $firstQuery);
        $this->assertSame('page-2', $secondQuery['pageToken']);
        $this->assertSame('shared-drive-123', $secondQuery['driveId']);
    }

    public function test_pagination_11_total_lookup_budget_prevents_unbounded_pre_upload_lookup(): void
    {
        config()->set('services.google_drive.lookup_max_total_seconds', 1);

        $history = [];
        $clockNow = 0.0;
        $service = $this->makeClockDriveService([
            function ($request) use (&$clockNow) {
                $clockNow += 2.0;

                return $this->jsonFilesResponse([], 'page-2');
            },
            $this->jsonFilesResponse([$this->driveFile('late-file')]),
        ], $history, $clockNow);

        $result = $service->lookupFileByIdempotencyKey(
            self::IDEMPOTENCY_KEY,
            'active-folder-2026',
            $this->expectedMetadata()
        );

        $this->assertTrue($result->isError());
        $this->assertSame('lookup_deadline_exceeded', $result->errorReason);
        $this->assertTrue($result->transient);
        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }
}
