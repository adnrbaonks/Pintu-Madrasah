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
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;
use Throwable;

class Wp051432GdriveIntegrityTimeoutTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.google_drive.folder_id', 'active-folder-2026');
        config()->set('services.google_drive.shared_drive_id', null);
        config()->set('services.google_drive.lock_store', null);
        config()->set('services.google_drive.http_connect_timeout', 15);
        config()->set('services.google_drive.http_timeout', 120);
        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);
        config()->set('services.google_drive.reconcile_max_total_seconds', 15);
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
        Storage::disk('local')->put($path, '%PDF-1.4 wp051432 integrity timeout content');

        return $path;
    }

    /**
     * @param  array<int, Psr7Response|Throwable|callable>  $responses
     * @param  array<int, array<string, mixed>>  $history
     */
    private function makeClockControlledDriveService(
        array $responses,
        array &$history,
        float &$clockNow,
        ?string $folderId = 'active-folder-2026'
    ): GoogleDriveService {
        config()->set('services.google_drive.service_account_json', null);
        config()->set('services.google_drive.client_id', null);
        config()->set('services.google_drive.client_secret', null);
        config()->set('services.google_drive.refresh_token', null);
        config()->set('services.google_drive.folder_id', $folderId);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient([
            'handler' => $stack,
            'connect_timeout' => (int) config('services.google_drive.http_connect_timeout', 15),
            'timeout' => (int) config('services.google_drive.http_timeout', 120),
        ]);

        $service = new class($folderId, $clockNow) extends GoogleDriveService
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

            protected function sleepMilliseconds(int $milliseconds): void
            {
                $this->clockRef += ($milliseconds / 1000);
            }

            public function currentClientTimeoutConfig(): array
            {
                $client = $this->client->getHttpClient();
                $config = method_exists($client, 'getConfig') ? (array) $client->getConfig() : [];

                return [
                    'timeout' => $config['timeout'] ?? null,
                    'connect_timeout' => $config['connect_timeout'] ?? null,
                ];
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

    /**
     * @param  array<int, array<string, mixed>>  $history
     */
    private function countUploadRequests(array $history): int
    {
        $count = 0;
        foreach ($history as $entry) {
            /** @var RequestInterface $req */
            $req = $entry['request'];
            if (strtoupper($req->getMethod()) === 'POST' && str_contains($req->getUri()->getPath(), '/files')) {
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
            /** @var RequestInterface $req */
            $req = $entry['request'];
            if (strtoupper($req->getMethod()) === 'GET' && str_contains($req->getUri()->getPath(), '/files')) {
                $count++;
            }
        }

        return $count;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // SCOPE A — METADATA CONFLICT INTEGRITY (A1 – A5)
    // ──────────────────────────────────────────────────────────────────────────

    public function test_a1_matching_metadata_returns_found_without_creating_new_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'gdrive-a1-match',
                    'name' => $document->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/gdrive-a1-match/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $document->id,
                    ],
                ],
            ]),
        ], $history, $clock);

        $lookup = $drive->lookupFileByIdempotencyKey($key, 'active-folder-2026', [
            'pintu_doc_type' => 'student_document',
            'pintu_doc_id' => $document->id,
        ]);

        $this->assertSame(GoogleDriveLookupResult::STATUS_FOUND, $lookup->status);
        $this->assertTrue($lookup->isFound());
        $this->assertSame('gdrive-a1-match', $lookup->gdriveFileId);

        // Jalankan job penuh dengan response lookup serupa: tidak boleh ada POST upload baru.
        $jobHistory = [];
        $jobDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'gdrive-a1-match',
                    'name' => $document->id.'.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/gdrive-a1-match/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => $document->id,
                    ],
                ],
            ]),
        ], $jobHistory, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($jobDrive);

        $this->assertSame(1, $this->countLookupRequests($jobHistory));
        $this->assertSame(0, $this->countUploadRequests($jobHistory));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('gdrive-a1-match', $document->gdrive_file_id);
    }

    public function test_a2_document_type_conflict_returns_lookup_error_and_blocks_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'gdrive-conflict-type',
                    'name' => 'other-type.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/gdrive-conflict-type/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'staff_document',
                        'pintu_doc_id' => $document->id,
                    ],
                ],
            ]),
            // Response kedua sengaja sukses POST untuk membuktikan fail-closed benar-benar mencegah upload.
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-a2',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-a2/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Konflik pintu_doc_type wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('metadata_conflict', $e->reason());
            $this->assertFalse($e->isTransient());
            $this->assertStringContainsString('pintu_doc_type', $e->getMessage());
        }

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_a3_document_id_conflict_returns_lookup_error_and_blocks_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([
                [
                    'id' => 'gdrive-conflict-id',
                    'name' => 'other-doc-id.pdf',
                    'webViewLink' => 'https://drive.google.com/file/d/gdrive-conflict-id/view',
                    'appProperties' => [
                        GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                        'pintu_doc_type' => 'student_document',
                        'pintu_doc_id' => 'different-document-uuid',
                    ],
                ],
            ]),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-a3',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-a3/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Konflik pintu_doc_id wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('metadata_conflict', $e->reason());
            $this->assertFalse($e->isTransient());
            $this->assertStringContainsString('pintu_doc_id', $e->getMessage());
        }

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_a4_not_found_allows_single_upload_with_idempotency_metadata(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([]),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'gdrive-a4-created',
                'webViewLink' => 'https://drive.google.com/file/d/gdrive-a4-created/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('gdrive-a4-created', $document->gdrive_file_id);
    }

    public function test_a5_lookup_api_error_is_never_treated_as_not_found_and_blocks_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonErrorResponse(500, 'Internal Backend Error'),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-a5',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-a5/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Lookup API 500 wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('http_500', $e->reason());
            $this->assertSame(500, $e->httpStatus());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));
    }

    // ──────────────────────────────────────────────────────────────────────────
    // SCOPE B — RECONCILIATION HARD WALL-CLOCK TIMEOUT (B1 – B5)
    // ──────────────────────────────────────────────────────────────────────────

    public function test_b1_reconciliation_lookup_completes_normally_before_deadline(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.reconcile_max_total_seconds', 10);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 200);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $clock = 2000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            // 1. Pre-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2. Upload: timeout
            new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3. Post-timeout reconciliation attempt 1: FOUND dalam batas deadline
            function (RequestInterface $request, array $options) use (&$clock, $key, $document) {
                $clock += 0.4;

                return $this->jsonFilesResponse([
                    [
                        'id' => 'gdrive-b1-reconciled',
                        'name' => $document->id.'.pdf',
                        'webViewLink' => 'https://drive.google.com/file/d/gdrive-b1-reconciled/view',
                        'appProperties' => [
                            GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                            'pintu_doc_type' => 'student_document',
                            'pintu_doc_id' => $document->id,
                        ],
                    ],
                ]);
            },
        ], $history, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertSame(1, $this->countUploadRequests($history));
        $this->assertSame(2, $this->countLookupRequests($history));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('gdrive-b1-reconciled', $document->gdrive_file_id);
    }

    public function test_b2_reconciliation_request_timeout_and_connect_timeout_are_clamped_to_remaining_deadline(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.http_timeout', 120);
        config()->set('services.google_drive.http_connect_timeout', 15);
        config()->set('services.google_drive.reconcile_max_total_seconds', 6);
        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 500);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = (new GoogleDriveService)->buildIdempotencyKey('student_document', $document->id);

        $clock = 3000.0;
        $history = [];
        $observedReconcileTimeouts = [];

        $drive = $this->makeClockControlledDriveService([
            // 1. Pre-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2. Upload: timeout
            new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3. Reconcile attempt 1 (after 0.5s delay => remaining ~5.5s, consumes 3.0s)
            function (RequestInterface $request, array $options) use (&$clock, &$observedReconcileTimeouts) {
                $observedReconcileTimeouts[] = [
                    'timeout' => $options['timeout'] ?? null,
                    'connect_timeout' => $options['connect_timeout'] ?? null,
                ];
                $clock += 3.0;

                return $this->jsonFilesResponse([]);
            },
            // 4. Reconcile attempt 2 (after 1.0s delay => remaining ~1.5s, FOUND)
            function (RequestInterface $request, array $options) use (&$clock, &$observedReconcileTimeouts, $key, $document) {
                $observedReconcileTimeouts[] = [
                    'timeout' => $options['timeout'] ?? null,
                    'connect_timeout' => $options['connect_timeout'] ?? null,
                ];
                $clock += 0.3;

                return $this->jsonFilesResponse([
                    [
                        'id' => 'gdrive-b2-reconciled',
                        'name' => $document->id.'.pdf',
                        'webViewLink' => 'https://drive.google.com/file/d/gdrive-b2-reconciled/view',
                        'appProperties' => [
                            GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
                            'pintu_doc_type' => 'student_document',
                            'pintu_doc_id' => $document->id,
                        ],
                    ],
                ]);
            },
        ], $history, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);

        $this->assertCount(2, $observedReconcileTimeouts);

        // Attempt 1: deadline 6.0s - 0.5s delay = 5.5s (jauh lebih kecil dari default 120s dan connect_timeout 15s)
        $this->assertLessThanOrEqual(5.5, (float) $observedReconcileTimeouts[0]['timeout']);
        $this->assertGreaterThan(0.0, (float) $observedReconcileTimeouts[0]['timeout']);
        $this->assertLessThanOrEqual((float) $observedReconcileTimeouts[0]['timeout'], (float) $observedReconcileTimeouts[0]['connect_timeout']);

        // Attempt 2: sisa 5.5s - 3.0s - 1.0s delay = 1.5s
        $this->assertLessThanOrEqual(1.5, (float) $observedReconcileTimeouts[1]['timeout']);
        $this->assertGreaterThan(0.0, (float) $observedReconcileTimeouts[1]['timeout']);
        $this->assertLessThanOrEqual((float) $observedReconcileTimeouts[1]['timeout'], (float) $observedReconcileTimeouts[1]['connect_timeout']);

        // Pastikan konfigurasi HTTP client utama dipulihkan kembali ke 120s / 15s setelah rekonsiliasi.
        $restored = $drive->currentClientTimeoutConfig();
        $this->assertSame(120, $restored['timeout']);
        $this->assertSame(15, $restored['connect_timeout']);
    }

    public function test_b3_stalled_reconciliation_request_is_cut_off_at_deadline_without_reupload(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.http_timeout', 120);
        config()->set('services.google_drive.http_connect_timeout', 15);
        config()->set('services.google_drive.reconcile_max_total_seconds', 4);
        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 4000.0;
        $history = [];
        $capturedTimeout = null;

        $drive = $this->makeClockControlledDriveService([
            // 1. Pre-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2. Upload: timeout
            new ConnectException('cURL error 28: Operation timed out after 120000 milliseconds', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3. Reconcile attempt 1 tertahan selama sisa deadline lalu diputus Guzzle/cURL
            function (RequestInterface $request, array $options) use (&$clock, &$capturedTimeout) {
                $capturedTimeout = (float) ($options['timeout'] ?? 0);
                $clock += $capturedTimeout + 0.1;

                return Create::rejectionFor(new ConnectException(
                    sprintf('cURL error 28: Operation timed out after %d milliseconds', (int) round($capturedTimeout * 1000)),
                    $request
                ));
            },
            // 4. Response cadangan yang TIDAK BOLEH pernah dipanggil setelah deadline habis
            $this->jsonFilesResponse([]),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Request rekonsiliasi yang melewati deadline wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('reconciliation_inconclusive', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        $this->assertNotNull($capturedTimeout);
        $this->assertLessThanOrEqual(4.0, $capturedTimeout);
        // Hanya 1 lookup pra-upload + 1 lookup rekonsiliasi (berhenti karena deadline habis); 0 upload ulang!
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history));

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_b4_expired_deadline_prevents_additional_reconciliation_attempts(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.reconcile_max_total_seconds', 3);
        config()->set('services.google_drive.reconcile_max_attempts', 4);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 500);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 5000.0;
        $history = [];
        $reconcileCalls = 0;

        $drive = $this->makeClockControlledDriveService([
            // 1. Pre-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2. Upload: timeout
            new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3. Reconcile attempt 1 menghabiskan sisa waktu (0.5s delay + 2.6s request > 3.0s deadline)
            function () use (&$clock, &$reconcileCalls) {
                $reconcileCalls++;
                $clock += 2.6;

                return $this->jsonFilesResponse([]);
            },
            // 4. Tidak boleh dipanggil karena deadline sudah terlampaui
            function () use (&$reconcileCalls) {
                $reconcileCalls++;

                return $this->jsonFilesResponse([]);
            },
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Deadline rekonsiliasi habis wajib melempar GoogleDriveLookupException transient.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('reconciliation_inconclusive', $e->reason());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(1, $reconcileCalls, 'Tidak boleh ada percobaan rekonsiliasi tambahan setelah deadline habis.');
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history));
    }

    public function test_b5_reconciliation_api_error_remains_distinguished_from_timeout_and_not_found(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.reconcile_max_total_seconds', 10);
        config()->set('services.google_drive.reconcile_max_attempts', 2);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 6000.0;
        $history = [];

        $drive = $this->makeClockControlledDriveService([
            // 1. Pre-upload lookup: NOT_FOUND
            $this->jsonFilesResponse([]),
            // 2. Upload: timeout
            new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3. Reconcile attempt 1 & 2: HTTP 500 API error
            $this->jsonErrorResponse(500, 'Drive Backend Unavailable'),
            $this->jsonErrorResponse(500, 'Drive Backend Unavailable'),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('HTTP 500 saat rekonsiliasi wajib melempar GoogleDriveLookupException dengan reason http_500.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('http_500', $e->reason());
            $this->assertSame(500, $e->httpStatus());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(3, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history));
    }

    // ──────────────────────────────────────────────────────────────────────────
    // SCOPE C — IDENTITY METADATA COMPLETENESS (A – J)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, string|int>  $appProperties
     * @return array<string, mixed>
     */
    private function identityCandidate(string $fileId, string $key, array $appProperties): array
    {
        return [
            'id' => $fileId,
            'name' => 'identity-document.pdf',
            'webViewLink' => 'https://drive.google.com/file/d/'.$fileId.'/view',
            'appProperties' => array_merge([
                GoogleDriveService::IDEMPOTENCY_PROPERTY_KEY => $key,
            ], $appProperties),
        ];
    }

    private function studentDocumentIdempotencyKey(StudentDocument $document): string
    {
        return (new GoogleDriveService)->buildIdempotencyKey('student_document', (string) $document->id);
    }

    /**
     * @param  callable(StudentDocument): array<string, string|int>  $appProperties
     */
    private function assertInvalidIdentityMetadataScenario(
        callable $appProperties,
        string $expectedReason,
        string $expectedField
    ): void {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = $this->studentDocumentIdempotencyKey($document);
        $expectedMetadata = [
            'pintu_doc_type' => 'student_document',
            'pintu_doc_id' => $document->id,
        ];
        $candidate = $this->identityCandidate('gdrive-invalid-identity', $key, $appProperties($document));

        $clock = 1000.0;

        // 1) Lookup langsung wajib LOOKUP_ERROR (bukan FOUND/NOT_FOUND) tanpa HTTP POST.
        $lookupHistory = [];
        $lookupDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([$candidate]),
        ], $lookupHistory, $clock);

        $lookup = $lookupDrive->lookupFileByIdempotencyKey($key, 'active-folder-2026', $expectedMetadata);

        $this->assertSame(GoogleDriveLookupResult::STATUS_LOOKUP_ERROR, $lookup->status);
        $this->assertSame($expectedReason, $lookup->errorReason);
        $this->assertFalse($lookup->transient);
        $this->assertNull($lookup->gdriveFileId);
        $this->assertSame(1, $this->countLookupRequests($lookupHistory));
        $this->assertSame(0, $this->countUploadRequests($lookupHistory));

        // 2) Alur job penuh wajib fail-closed dan tidak pernah mengirim HTTP POST upload.
        $jobHistory = [];
        $jobDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([$candidate]),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-invalid-identity',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-invalid-identity/view',
            ], JSON_THROW_ON_ERROR)),
        ], $jobHistory, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($jobDrive);
            $this->fail('Metadata identitas tidak valid wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame($expectedReason, $e->reason());
            $this->assertFalse($e->isTransient());
            $this->assertStringContainsString($expectedField, $e->getMessage());
        }

        $this->assertSame(1, $this->countLookupRequests($jobHistory));
        $this->assertSame(0, $this->countUploadRequests($jobHistory));

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_identity_a_complete_metadata_match_returns_found_without_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = $this->studentDocumentIdempotencyKey($document);
        $expectedMetadata = [
            'pintu_doc_type' => 'student_document',
            'pintu_doc_id' => $document->id,
        ];
        $candidate = $this->identityCandidate('gdrive-identity-complete', $key, $expectedMetadata);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([$candidate]),
        ], $history, $clock);

        $lookup = $drive->lookupFileByIdempotencyKey($key, 'active-folder-2026', $expectedMetadata);

        $this->assertSame(GoogleDriveLookupResult::STATUS_FOUND, $lookup->status);
        $this->assertSame('gdrive-identity-complete', $lookup->gdriveFileId);
        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        $jobHistory = [];
        $jobDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([$candidate]),
        ], $jobHistory, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($jobDrive);

        $this->assertSame(1, $this->countLookupRequests($jobHistory));
        $this->assertSame(0, $this->countUploadRequests($jobHistory));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('gdrive-identity-complete', $document->gdrive_file_id);
    }

    public function test_identity_b_missing_document_type_returns_metadata_incomplete_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (StudentDocument $document): array => [
                'pintu_doc_id' => $document->id,
            ],
            'metadata_incomplete',
            'pintu_doc_type'
        );
    }

    public function test_identity_c_missing_document_id_returns_metadata_incomplete_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (): array => [
                'pintu_doc_type' => 'student_document',
            ],
            'metadata_incomplete',
            'pintu_doc_id'
        );
    }

    public function test_identity_d_empty_document_type_returns_metadata_incomplete_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (StudentDocument $document): array => [
                'pintu_doc_type' => '',
                'pintu_doc_id' => $document->id,
            ],
            'metadata_incomplete',
            'pintu_doc_type'
        );
    }

    public function test_identity_e_empty_document_id_returns_metadata_incomplete_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (): array => [
                'pintu_doc_type' => 'student_document',
                'pintu_doc_id' => '',
            ],
            'metadata_incomplete',
            'pintu_doc_id'
        );
    }

    public function test_identity_f_different_document_type_returns_metadata_conflict_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (StudentDocument $document): array => [
                'pintu_doc_type' => 'staff_document',
                'pintu_doc_id' => $document->id,
            ],
            'metadata_conflict',
            'pintu_doc_type'
        );
    }

    public function test_identity_g_different_document_id_returns_metadata_conflict_without_upload(): void
    {
        $this->assertInvalidIdentityMetadataScenario(
            fn (): array => [
                'pintu_doc_type' => 'student_document',
                'pintu_doc_id' => 'different-document-id',
            ],
            'metadata_conflict',
            'pintu_doc_id'
        );
    }

    public function test_identity_h_truly_missing_candidate_returns_not_found_and_allows_single_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = $this->studentDocumentIdempotencyKey($document);
        $expectedMetadata = [
            'pintu_doc_type' => 'student_document',
            'pintu_doc_id' => $document->id,
        ];

        $clock = 1000.0;
        $lookupHistory = [];
        $lookupDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([]),
        ], $lookupHistory, $clock);

        $lookup = $lookupDrive->lookupFileByIdempotencyKey($key, 'active-folder-2026', $expectedMetadata);

        $this->assertSame(GoogleDriveLookupResult::STATUS_NOT_FOUND, $lookup->status);
        $this->assertTrue($lookup->isNotFound());
        $this->assertSame(0, $this->countUploadRequests($lookupHistory));

        $jobHistory = [];
        $jobDrive = $this->makeClockControlledDriveService([
            $this->jsonFilesResponse([]),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'gdrive-identity-created',
                'webViewLink' => 'https://drive.google.com/file/d/gdrive-identity-created/view',
            ], JSON_THROW_ON_ERROR)),
        ], $jobHistory, $clock);

        (new UploadToGoogleDriveJob('student_document', $document->id))->handle($jobDrive);

        $this->assertSame(1, $this->countLookupRequests($jobHistory));
        $this->assertSame(1, $this->countUploadRequests($jobHistory));

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('gdrive-identity-created', $document->gdrive_file_id);
    }

    public function test_identity_i_lookup_api_error_remains_lookup_error_and_blocks_upload(): void
    {
        Storage::fake('local');

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            $this->jsonErrorResponse(503, 'Service Unavailable'),
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-identity-error',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-identity-error/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Lookup API error wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('http_503', $e->reason());
            $this->assertSame(503, $e->httpStatus());
            $this->assertTrue($e->isTransient());
        }

        $this->assertSame(1, $this->countLookupRequests($history));
        $this->assertSame(0, $this->countUploadRequests($history));

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    public function test_identity_j_reconciliation_with_incomplete_metadata_blocks_second_upload(): void
    {
        Storage::fake('local');

        config()->set('services.google_drive.reconcile_max_attempts', 3);
        config()->set('services.google_drive.reconcile_max_total_seconds', 15);
        config()->set('services.google_drive.reconcile_initial_delay_ms', 0);

        $document = $this->createStudentDocument();
        $this->putLocalArchive($document);
        $key = $this->studentDocumentIdempotencyKey($document);

        $incompleteCandidate = $this->identityCandidate('gdrive-reconcile-incomplete', $key, [
            'pintu_doc_type' => 'student_document',
            // pintu_doc_id sengaja tidak ada: metadata identitas tidak lengkap.
        ]);

        $clock = 1000.0;
        $history = [];
        $drive = $this->makeClockControlledDriveService([
            // 1) Pre-upload lookup: benar-benar belum ada.
            $this->jsonFilesResponse([]),
            // 2) Upload ambigu: timeout sebelum respons diterima.
            new ConnectException('cURL error 28: Operation timed out', new Psr7Request('POST', 'https://www.googleapis.com/upload/drive/v3/files')),
            // 3) Rekonsiliasi menemukan idempotency key cocok tetapi metadata identitas tidak lengkap.
            $this->jsonFilesResponse([$incompleteCandidate]),
            // 4) Response cadangan: TIDAK BOLEH dipakai untuk upload kedua.
            new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'should-never-upload-identity-j',
                'webViewLink' => 'https://drive.google.com/file/d/should-never-upload-identity-j/view',
            ], JSON_THROW_ON_ERROR)),
        ], $history, $clock);

        try {
            (new UploadToGoogleDriveJob('student_document', $document->id))->handle($drive);
            $this->fail('Rekonsiliasi dengan metadata identitas tidak lengkap wajib melempar GoogleDriveLookupException.');
        } catch (GoogleDriveLookupException $e) {
            $this->assertSame('metadata_incomplete', $e->reason());
            $this->assertFalse($e->isTransient());
            $this->assertStringContainsString('pintu_doc_id', $e->getMessage());
        }

        // 1 lookup pra-upload + 1 lookup rekonsiliasi; hanya 1 POST upload (percobaan ambigu pertama).
        $this->assertSame(2, $this->countLookupRequests($history));
        $this->assertSame(1, $this->countUploadRequests($history), 'Tidak boleh ada upload kedua setelah metadata identitas tidak lengkap.');

        $document->refresh();
        $this->assertNull($document->gdrive_file_id);
        $this->assertNotSame(StudentDocument::STATUS_UPLOADED, $document->status);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // SCOPE C — LOCK TTL / JOB TIMEOUT ALIGNMENT (C1 – C8)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Jalankan resolveLockTtl() dengan konfigurasi terisolasi dan pulihkan
     * konfigurasi semula agar tidak memengaruhi test lain.
     */
    private function resolveLockTtlForTest(
        int $jobTimeout,
        int $httpTimeout,
        int $reconcileMaxSeconds,
        int $configuredTtl
    ): int {
        $originalConfig = [
            'services.google_drive.http_timeout' => config('services.google_drive.http_timeout'),
            'services.google_drive.reconcile_max_total_seconds' => config('services.google_drive.reconcile_max_total_seconds'),
            'services.google_drive.lock_ttl' => config('services.google_drive.lock_ttl'),
        ];

        config()->set('services.google_drive.http_timeout', $httpTimeout);
        config()->set('services.google_drive.reconcile_max_total_seconds', $reconcileMaxSeconds);
        config()->set('services.google_drive.lock_ttl', $configuredTtl);

        try {
            $job = new class('student_document', '1') extends UploadToGoogleDriveJob
            {
                public function exposeResolveLockTtl(): int
                {
                    return $this->resolveLockTtl();
                }
            };
            $job->timeout = $jobTimeout;

            return $job->exposeResolveLockTtl();
        } finally {
            config()->set($originalConfig);
        }
    }

    private function assertResolvedLockTtl(
        int $expected,
        int $jobTimeout,
        int $httpTimeout,
        int $reconcileMaxSeconds,
        int $configuredTtl
    ): void {
        $lockTtl = $this->resolveLockTtlForTest($jobTimeout, $httpTimeout, $reconcileMaxSeconds, $configuredTtl);

        $effectiveJobTimeout = max(1, $jobTimeout);
        $effectiveHttpTimeout = max(15, $httpTimeout);
        $effectiveReconcileMaxSeconds = max(1, min(30, $reconcileMaxSeconds));
        $effectiveConfiguredTtl = max(1, $configuredTtl);

        $this->assertSame($expected, $lockTtl);
        $this->assertGreaterThanOrEqual($effectiveJobTimeout + 30, $lockTtl);
        $this->assertGreaterThanOrEqual(
            $effectiveHttpTimeout + $effectiveReconcileMaxSeconds + 60,
            $lockTtl
        );
        $this->assertGreaterThanOrEqual($effectiveConfiguredTtl, $lockTtl);
    }

    public function test_lock_ttl_c1_default_configuration_is_at_least_240_seconds(): void
    {
        $this->assertSame(210, (new UploadToGoogleDriveJob('student_document', '1'))->timeout);
        $this->assertResolvedLockTtl(240, 210, 120, 15, 240);
    }

    public function test_lock_ttl_c2_honors_larger_configured_ttl(): void
    {
        $this->assertResolvedLockTtl(500, 210, 120, 15, 500);
    }

    public function test_lock_ttl_c3_uses_http_and_reconciliation_floor_when_configured_is_smaller(): void
    {
        $this->assertResolvedLockTtl(260, 150, 180, 20, 50);
    }

    public function test_lock_ttl_c4_uses_job_timeout_floor_when_configured_and_http_are_lower(): void
    {
        $this->assertResolvedLockTtl(240, 210, 120, 15, 100);
    }

    public function test_lock_ttl_c5_tracks_raised_job_timeout(): void
    {
        $this->assertResolvedLockTtl(330, 300, 120, 15, 240);
    }

    public function test_lock_ttl_c6_honors_configured_ttl_above_all_floors(): void
    {
        $this->assertResolvedLockTtl(500, 300, 180, 30, 500);
    }

    public function test_lock_ttl_c7_applies_minimums_for_invalid_low_configuration(): void
    {
        $this->assertResolvedLockTtl(76, 0, 0, 0, 0);
    }

    public function test_lock_ttl_c8_clamps_reconciliation_duration_to_upper_bound(): void
    {
        $this->assertResolvedLockTtl(210, 1, 120, 999, 1);
    }
}
