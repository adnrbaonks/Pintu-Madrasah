<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverStuckStudentDocumentsCommand;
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
use Illuminate\Contracts\Bus\Dispatcher;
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
        $document = $this->createDocument(['upload_version' => 2]);
        $path = $this->archive($document);
        $v2Key = app(GoogleDriveService::class)->buildIdempotencyKey(self::DOC_TYPE, $document->id, 2);

        $history = [];
        $drive = $this->makeDriveService([
            $this->jsonFiles([]),
            $this->createdFile('file-v2'),
        ], $history);

        (new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id))->handle($drive);

        $document->refresh();

        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('file-v2', $document->gdrive_file_id);
        $this->assertStringContainsString($v2Key, (string) $history[0]['request']->getUri());
        $this->assertStringContainsString('pintu_doc_version', $this->requestBody($history, 1));
        $this->assertSame(1, $this->countPosts($history));
        $this->assertFileExists($path);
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

    public function test_c3_03_dispatch_failure_reverts_claim_without_counting_failure(): void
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
        $this->assertSame(0, (int) $document->recovery_attempts);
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

    public function test_c4_02_missing_archive_increments_only_recovery_attempts(): void
    {
        $document = $this->createDocument();

        $this->recovery(10);

        $document->refresh();

        $this->assertSame(0, (int) $document->upload_retries);
        $this->assertSame(1, (int) $document->recovery_attempts);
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
}
