<?php

namespace Tests\Feature;

use App\Exceptions\GoogleDriveLookupException;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\GoogleDriveService;
use App\Support\GoogleDriveLookupResult;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;
use Throwable;

class Wp051431GdriveLookupHardeningTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.google_drive.folder_id', 'active-folder-2026');
        config()->set('services.google_drive.shared_drive_id', null);
        config()->set('services.google_drive.lock_store', null);
        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);
        config()->set('services.google_drive.reconcile_max_total_seconds', 10);
    }

    private function createStudentDocument(array $overrides = []): StudentDocument
    {
        $student = Student::factory()->create();

        return StudentDocument::create(array_merge([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_PENDING,
            'ai_verification_result' => ['match_score' => 95],
        ], $overrides));
    }

    private function putLocalArchive(StudentDocument $document, string $ext = 'pdf'): string
    {
        $path = 'archives/student_document/'.$document->id.'.'.$ext;
        Storage::disk('local')->put($path, '%PDF-1.4 wp051431 lookup hardening content');

        return $path;
    }

    /**
     * Buat GoogleDriveService nyata dengan Guzzle MockHandler yang merepresentasikan
     * respons HTTP Google Drive API v3 secara realistis serta merekam riwayat request.
     *
     * @param  array<int, Psr7Response|Throwable>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function makeHttpMockedDriveService(array $responses, array &$history, ?string $folderId = 'active-folder-2026'): GoogleDriveService
    {
        config()->set('services.google_drive.service_account_json', null);
        config()->set('services.google_drive.client_id', null);
        config()->set('services.google_drive.client_secret', null);
        config()->set('services.google_drive.refresh_token', null);
        config()->set('services.google_drive.folder_id', $folderId);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $service = new class($folderId) extends GoogleDriveService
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
     * @param  array<int, array<string, mixed>>  $files
     */
    private function jsonFilesResponse(array $files, int $status = 200): Psr7Response
    {
        return new Psr7Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode(['kind' => 'drive#fileList', 'files' => $files], JSON_THROW_ON_ERROR)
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

    private function timeoutException(string $url = 'https://www.googleapis.com/drive/v3/files'): ConnectException
    {
        return new ConnectException(
            'cURL error 28: Operation timed out after 120001 milliseconds',
            new Psr7Request('GET', $url)
        );
    }

    /**
     * Hitung jumlah request HTTP upload (POST ke /upload/drive/v3/files atau /drive/v3/files).
     *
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
     * Hitung jumlah request HTTP lookup (GET ke /drive/v3/files).
     *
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

    public function test_1_lookup_finds_existing_file_by_idempotency_key(): void
    {
        $history = [];
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', 'doc-101');

        $drive = $this->makeHttpMockedDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'gdrive-existing-101',
                    'name' => 'doc-101.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/gdrive-existing-101/view',
                    'parents' => ['active-folder-2026'],
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => 'doc-101',
                    ],
                ],
            ]),
        ], $history);

        $result = $drive->lookupFileByIdempotencyKey($key, 'active-folder-2026', [
            'pintu_doc_type' => 'student_document',
            'pintu_doc_id' => 'doc-101',
        ]);

        $this->assertSame(GoogleDriveLookupResult::STATUS_FOUND, $result->status);
        $this->assertTrue($result->isFound());
        $this->assertSame('gdrive-existing-101', $result->gdriveFileId);
        $this->assertSame('https://drive.google.com/file/d/gdrive-existing-101/view', $result->gdriveViewUrl);
        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    public function test_2_lookup_returns_explicit_not_found_when_drive_reports_no_matching_file(): void
    {
        $history = [];
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', 'doc-202');

        $drive = $this->makeHttpMockedDriveService([
            $this->jsonFilesResponse([]),
        ], $history);

        $result = $drive->lookupFileByIdempotencyKey($key);

        $this->assertSame(GoogleDriveLookupResult::STATUS_NOT_FOUND, $result->status);
        $this->assertTrue($result->isNotFound());
        $this->assertNull($result->toFileArray());
        $this->assertSame(1, $this->countLookupRequests($history));
    }

    public function test_3_to_8_lookup_errors_are_fail_closed_and_never_trigger_new_upload(): void
    {
        Storage::fake('local');

        $scenarios = [
            'timeout' => [
                'response' => $this->timeoutException(),
                'expected_reason' => 'timeout',
                'expected_status' => null,
                'expected_transient' => true,
            ],
            'http_401' => [
                'response' => $this->jsonErrorResponse(401, 'Invalid Credentials'),
                'expected_reason' => 'http_401',
                'expected_status' => 401,
                'expected_transient' => false,
            ],
            'http_403' => [
                'response' => $this->jsonErrorResponse(403, 'Insufficient File Permissions'),
                'expected_reason' => 'http_403',
                'expected_status' => 403,
                'expected_transient' => false,
            ],
            'http_429' => [
                'response' => $this->jsonErrorResponse(429, 'Rate Limit Exceeded'),
                'expected_reason' => 'http_429',
                'expected_status' => 429,
                'expected_transient' => true,
            ],
            'http_500' => [
                'response' => $this->jsonErrorResponse(500, 'Backend Error'),
                'expected_reason' => 'http_500',
                'expected_status' => 500,
                'expected_transient' => true,
            ],
        ];

        foreach ($scenarios as $name => $scenario) {
            $document = $this->createStudentDocument();
            $this->putLocalArchive($document);

            $history = [];
            // Beri response kedua sukses POST untuk membuktikan bahwa jika sistem fail-open, upload akan tereksekusi.
            $drive = $this->makeHttpMockedDriveService([
                $scenario['response'],
                new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'id' => 'should-never-be-created-'.$name,
                    'webViewLink' => 'https://drive.google.com/file/d/should-never/view',
                ], JSON_THROW_ON_ERROR)),
            ], $history);

            try {
                (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
                $this->fail("Skenario {$name} wajib melempar GoogleDriveLookupException.");
            } catch (GoogleDriveLookupException $e) {
                $this->assertSame($scenario['expected_reason'], $e->reason(), "Reason tidak cocok untuk skenario {$name}");
                $this->assertSame($scenario['expected_status'], $e->httpStatus(), "HTTP status tidak cocok untuk skenario {$name}");
                $this->assertSame($scenario['expected_transient'], $e->isTransient(), "Transient flag tidak cocok untuk skenario {$name}");
            }

            $this->assertSame(1, $this->countLookupRequests($history), "Harus tepat 1 lookup untuk skenario {$name}");
            $this->assertSame(0, $this->countUploadRequests($history), "TIDAK BOLEH ada upload baru saat LOOKUP_ERROR ({$name})");

            $document->refresh();
            $this->assertNull($document->gdrive_file_id);
            $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
        }
    }

    public function test_9_and_10_file_in_old_folder_is_reconciled_across_folder_changes_and_key_is_stable(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        // 10. Perubahan folder aktif tidak mengubah idempotency key
        config()->set('services.google_drive.folder_id', 'folder-ta-2025-2026');
        $keyOldFolder = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        config()->set('services.google_drive.folder_id', 'folder-ta-2026-2027');
        $keyNewFolder = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $this->assertSame($keyOldFolder, $keyNewFolder);

        // 9. File lama berada di folder tahun ajaran sebelumnya ('folder-ta-2025-2026'), sementara folder aktif sekarang 'folder-ta-2026-2027'.
        // Sertakan pula file lain dengan key berbeda pada hasil pertama untuk memastikan tidak salah rekonsiliasi file milik dokumen lain.
        $history = [];
        $drive = $this->makeHttpMockedDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'other-document-file',
                    'name' => 'other.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/other-document-file/view',
                    'parents' => ['folder-ta-2026-2027'],
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => hash('sha256', 'pintu:student_document:other-doc'),
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => 'other-doc',
                    ],
                ],
                [
                    'id' => 'old-folder-archived-file',
                    'name' => $document->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/old-folder-archived-file/view',
                    'parents' => ['folder-ta-2025-2026'],
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $keyNewFolder,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $document->id,
                    ],
                ],
            ]),
        ], $history, 'folder-ta-2026-2027');

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        // Pastikan query Drive API tidak lagi membatasi "'folder-ta-2026-2027' in parents"
        /** @var RequestInterface $lookupRequest */
        $lookupRequest = $history[0]['request'];
        parse_str($lookupRequest->getUri()->getQuery(), $queryParams);
        $this->assertArrayHasKey('q', $queryParams);
        $this->assertStringContainsString("key='pintu_idempotency_key'", $queryParams['q']);
        $this->assertStringNotContainsString('in parents', $queryParams['q']);
        $this->assertSame('true', $queryParams['supportsAllDrives'] ?? null);
        $this->assertSame('true', $queryParams['includeItemsFromAllDrives'] ?? null);

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('old-folder-archived-file', $document->gdrive_file_id);
        $this->assertSame('https://drive.google.com/file/d/old-folder-archived-file/view', $document->gdrive_view_url);
    }

    public function test_11_upload_timeout_followed_by_successful_reconciliation_does_not_create_duplicate(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $history = [];
        $drive = $this->makeHttpMockedDriveService([
            // 1) Pra-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2) Upload POST mengalami HTTP timeout (file sudah tersimpan di server Google Drive)
            $this->timeoutException('https://www.googleapis.com/upload/drive/v3/files'),
            // 3) Rekonsiliasi pasca-timeout: FOUND!
            $this->jsonFilesResponse([
                [
                    'id' => 'reconciled-after-timeout-1',
                    'name' => $document->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/reconciled-after-timeout-1/view',
                    'parents' => ['active-folder-2026'],
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $document->id,
                    ],
                ],
            ]),
        ], $history);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertSame(1, $this->countUploadRequests($history));
        $this->assertSame(2, $this->countLookupRequests($history));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('reconciled-after-timeout-1', $document->gdrive_file_id);
    }

    public function test_12_and_13_upload_timeout_with_eventual_consistency_does_not_immediately_reupload_and_eventually_reconciles(): void
    {
        Storage::fake('local');
        config()->set('services.google_drive.reconcile_max_attempts', 3);

        // Bagian A: Rekonsiliasi dalam percobaan yang sama berhasil pada attempt ke-3 setelah 2x NOT_FOUND (eventual consistency).
        $docInAttempt = $this->createStudentDocument();
        $this->putLocalArchive($docInAttempt);
        $keyA = (new GoogleDriveService)->buildIdempotencyKey('student_document', $docInAttempt->id);

        $historyA = [];
        $driveA = $this->makeHttpMockedDriveService([
            // Pra-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // Upload POST timeout
            $this->timeoutException('https://www.googleapis.com/upload/drive/v3/files'),
            // Rekonsiliasi attempt 1: NOT_FOUND (belum terindeks)
            $this->jsonFilesResponse([]),
            // Rekonsiliasi attempt 2: NOT_FOUND (belum terindeks)
            $this->jsonFilesResponse([]),
            // Rekonsiliasi attempt 3: FOUND!
            $this->jsonFilesResponse([
                [
                    'id' => 'eventual-consistency-attempt-3',
                    'name' => $docInAttempt->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/eventual-consistency-attempt-3/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $keyA,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $docInAttempt->id,
                    ],
                ],
            ]),
        ], $historyA);

        (new UploadToGoogleDriveJob('student_document', $docInAttempt->id))->handle($driveA);

        $this->assertSame(1, $this->countUploadRequests($historyA), 'Tidak boleh ada upload ulang meski 2 lookup pertama NOT_FOUND.');
        $this->assertSame(4, $this->countLookupRequests($historyA), '1 pra-upload lookup + 3 rekonsiliasi lookup.');
        $this->assertSame('eventual-consistency-attempt-3', $docInAttempt->refresh()->gdrive_file_id);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $docInAttempt->status);

        // Bagian B: Seluruh 3 rekonsiliasi masih NOT_FOUND -> TIDAK mengunggah ulang, melainkan melempar exception untuk queue retry,
        // lalu pada retry job berikutnya pra-upload lookup menemukan file yang sudah terindeks!
        $docDeferred = $this->createStudentDocument();
        $this->putLocalArchive($docDeferred);
        $keyB = (new GoogleDriveService)->buildIdempotencyKey('student_document', $docDeferred->id);

        $historyB = [];
        $driveB = $this->makeHttpMockedDriveService([
            // Job attempt 1: pra-upload NOT_FOUND -> upload timeout -> 3x rekonsiliasi NOT_FOUND
            $this->jsonFilesResponse([]),
            $this->timeoutException('https://www.googleapis.com/upload/drive/v3/files'),
            $this->jsonFilesResponse([]),
            $this->jsonFilesResponse([]),
            $this->jsonFilesResponse([]),
            // Job attempt 2 (setelah backoff queue): pra-upload lookup akhirnya FOUND!
            $this->jsonFilesResponse([
                [
                    'id' => 'eventual-consistency-retry-job',
                    'name' => $docDeferred->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/eventual-consistency-retry-job/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $keyB,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $docDeferred->id,
                    ],
                ],
            ]),
        ], $historyB);

        try {
            (new UploadToGoogleDriveJob('student_document', $docDeferred->id))->handle($driveB);
            $this->fail('Seharusnya melempar GoogleDriveLookupException ketika rekonsiliasi belum konklusif.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('reconciliation_inconclusive', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        // Pastikan hanya 1x POST upload yang pernah dilakukan, tidak langsung upload ulang
        $this->assertSame(1, $this->countUploadRequests($historyB));
        $this->assertNull($docDeferred->refresh()->gdrive_file_id);

        // Retry job berikutnya langsung merekonsiliasi via pra-upload lookup tanpa upload baru
        (new UploadToGoogleDriveJob('student_document', $docDeferred->id))->handle($driveB);

        $this->assertSame(1, $this->countUploadRequests($historyB));
        $docDeferred->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $docDeferred->status);
        $this->assertSame('eventual-consistency-retry-job', $docDeferred->gdrive_file_id);
    }

    public function test_14_and_15_two_workers_do_not_duplicate_and_reconciliation_cannot_overwrite_uploaded_status(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        // Uji juga apakah Redis tersedia; gunakan Redis store bila tersedia agar lock & fencing teruji nyata
        $usedRedis = false;
        if (extension_loaded('redis')) {
            try {
                Redis::connection()->ping();
                config()->set('services.google_drive.lock_store', 'redis');
                $usedRedis = true;
            } catch (Throwable) {
                config()->set('services.google_drive.lock_store', null);
            }
        }

        $lockKey = UploadToGoogleDriveJob::lockKey('student_document', $document->id);
        $fenceKey = UploadToGoogleDriveJob::fenceKey('student_document', $document->id);
        $store = $usedRedis ? Cache::store('redis') : Cache::store();
        $store->lock($lockKey)->forceRelease();
        $store->forget($fenceKey);

        $releasedDelays = [];
        $worker2Contract = Mockery::mock(QueueJobContract::class);
        $worker2Contract->shouldReceive('release')
            ->once()
            ->with(30)
            ->andReturnUsing(function (int $delay) use (&$releasedDelays): void {
                $releasedDelays[] = $delay;
            });

        $history = [];
        $drive = $this->makeHttpMockedDriveService([
            // Worker 1 pra-upload: NOT_FOUND
            $this->jsonFilesResponse([]),
            // Worker 1 upload: sukses
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'canonical-worker-1-file',
                'webViewLink' => 'https://drive.google.com/file/d/canonical-worker-1-file/view',
                'appProperties' => [
                    GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                ],
            ], JSON_THROW_ON_ERROR)),
        ], $history);

        // 14. Worker 1 memegang lock; Worker 2 yang mencoba bersamaan langsung di-release(30) tanpa upload
        $lock = $store->lock($lockKey, 120, 'worker-1-holder');
        $this->assertTrue($lock->get());
        $store->put($fenceKey, 'worker-1-holder', 300);

        $worker2 = new UploadToGoogleDriveJob('student_document', $document->id);
        $worker2->setJob($worker2Contract);
        $worker2->handle($drive);

        $this->assertSame([30], $releasedDelays);
        $this->assertSame(0, $this->countUploadRequests($history));

        $lock->release();
        $store->forget($fenceKey);

        // Worker 1 selesai mengunggah dan menulis canonical-worker-1-file
        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
        $this->assertSame(1, $this->countUploadRequests($history));
        $this->assertSame('canonical-worker-1-file', $document->refresh()->gdrive_file_id);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);

        // 15. Worker lama / hasil rekonsiliasi terlambat TIDAK boleh menimpa status 'uploaded' atau gdrive_file_id
        $historyLate = [];
        $lateDrive = $this->makeHttpMockedDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'stale-reconciled-file',
                    'name' => $document->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/stale-reconciled-file/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                    ],
                ],
            ]),
        ], $historyLate);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($lateDrive);

        $this->assertSame(0, $this->countLookupRequests($historyLate), 'Dokumen sudah uploaded, tidak perlu lookup atau upload ulang.');
        $this->assertSame(0, $this->countUploadRequests($historyLate));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('canonical-worker-1-file', $document->gdrive_file_id);
    }

    public function test_16_repeated_lookup_errors_respect_bounded_retry_policy_and_mark_failed_without_uploading(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $job = new UploadToGoogleDriveJob('student_document', $document->id);
        $this->assertSame(0, $job->tries);
        $this->assertSame(3, $job->maxExceptions);
        $this->assertSame([30, 60, 120], $job->backoff);
        $this->assertGreaterThan(now()->timestamp, $job->retryUntil()->getTimestamp());

        $history = [];
        $drive = $this->makeHttpMockedDriveService([
            $this->jsonErrorResponse(503, 'Service Unavailable #1'),
            $this->jsonErrorResponse(503, 'Service Unavailable #2'),
            $this->jsonErrorResponse(503, 'Service Unavailable #3'),
        ], $history);

        $lastException = null;
        for ($attempt = 1; $attempt <= $job->maxExceptions; $attempt++) {
            try {
                $attemptJob = new UploadToGoogleDriveJob('student_document', $document->id);
                $attemptJob->handle($drive);
                $this->fail("Attempt {$attempt} harus melempar GoogleDriveLookupException.");
            } catch (GoogleDriveLookupException $e) {
                $lastException = $e;
                $this->assertSame(503, $e->httpStatus());
            }
        }

        $this->assertInstanceOf(GoogleDriveLookupException::class, $lastException);
        $this->assertSame(3, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history), '3x error lookup berturut-turut tidak boleh memicu 1 pun upload.');

        // Setelah maxExceptions=3 tercapai, queue worker memanggil failed()
        $job->failed($lastException);

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_FAILED, $document->status);
        $this->assertNull($document->gdrive_file_id);
        $this->assertSame(3, $document->upload_retries);
    }

    public function test_invalid_lookup_response_missing_app_properties_fails_closed_without_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $history = [];
        $drive = $this->makeHttpMockedDriveService([
            // Respons tidak memiliki appProperties yang diminta fields -> tidak dapat dipercaya -> LOOKUP_ERROR
            $this->jsonFilesResponse([
                [
                    'id' => 'file-without-app-properties',
                    'name' => 'unknown.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/file-without-app-properties/view',
                ],
            ]),
        ], $history);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Respons tanpa appProperties wajib dianggap LOOKUP_ERROR (fail-closed).');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('invalid_response', $e->reason());
        }

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
        $this->assertNull($document->refresh()->gdrive_file_id);
    }

    public function test_find_file_by_idempotency_key_throws_exception_instead_of_returning_null_on_error(): void
    {
        $history = [];
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', 'doc-fail-closed');

        $drive = $this->makeHttpMockedDriveService([
            $this->jsonErrorResponse(429, 'Too Many Requests'),
        ], $history);

        $this->expectException(GoogleDriveLookupException::class);
        $drive->findFileByIdempotencyKey($key);
    }
}
