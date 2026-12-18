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
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class Wp05142GdriveDispatchRetryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_retry_recovers_gdrive_dispatch_without_repeating_ai_or_duplicating_outbound_task(): void
    {
        Storage::fake('local');
        Queue::fake();

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
            'is_verified_by_ai' => false,
            'is_locked' => false,
        ]);

        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);

        $tempPath = 'temp_docs/wp05142-dispatch-retry.jpg';
        Storage::disk('local')->put($tempPath, $this->pngBytes());

        $aiCalls = 0;
        $gemini = $this->fakeGemini(function () use (&$aiCalls): array {
            $aiCalls++;

            return [
                'match_score' => 91,
                'nik' => '3201010101017777',
                'mother_name' => 'Siti Marwah',
                'notes' => 'Data cocok.',
            ];
        });

        // Percobaan 1: AI + transaksi DB berhasil, namun dispatch ke queue GDrive gagal
        $failingDispatchJob = new class($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 68) extends ProcessStudentDocumentJob
        {
            protected function dispatchUploadJob(string $documentId): void
            {
                throw new RuntimeException('Simulasi broker queue Redis sedang tidak tersedia.');
            }
        };

        try {
            $failingDispatchJob->handle($gemini);
            $this->fail('Kegagalan dispatch GDrive seharusnya melempar exception agar job di-retry.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('broker queue', $e->getMessage());
        }

        // State persisten setelah percobaan 1: fase AI selesai (ai_completed), data siswa & outbound task tersimpan,
        // tetapi GDrive belum ter-dispatch dan arsip lokal utuh.
        $document->refresh();
        $student->refresh();

        $this->assertSame(1, $aiCalls);
        $this->assertSame(StudentDocument::STATUS_AI_COMPLETED, $document->status);
        $this->assertSame('3201010101017777', $student->nik);
        $this->assertSame('Siti Marwah', $student->mother_name);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->count());
        $this->assertTrue(Storage::disk('local')->exists(StudentDocument::archivePathForVersion((string) $document->id, 1, 'jpg')));
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);

        // Percobaan 2 (retry): tidak mengulangi AI, langsung memulihkan dispatch GDrive
        $retryJob = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 68);
        $retryJob->handle($gemini);

        $document->refresh();

        $this->assertSame(1, $aiCalls, 'Retry setelah fase AI selesai tidak boleh memanggil Gemini AI ulang.');
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->status);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->count());
        $this->assertTrue(Storage::disk('local')->exists(StudentDocument::archivePathForVersion((string) $document->id, 1, 'jpg')));
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_retry_when_document_is_uploading_does_not_corrupt_status_or_redispatch(): void
    {
        Storage::fake('local');
        Queue::fake();

        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_UPLOADING,
            'is_verified_ai' => true,
            'ai_verification_result' => ['match_score' => 94, 'notes' => 'Terverifikasi.'],
            'upload_retries' => 1,
        ]);

        $aiCalls = 0;
        $gemini = $this->fakeGemini(function () use (&$aiCalls): array {
            $aiCalls++;

            return ['match_score' => 50];
        });

        // File sementara sudah terhapus; redelivery ProcessStudentDocumentJob tidak boleh menimpa status jadi failed
        $job = new ProcessStudentDocumentJob($document->id, 'temp_docs/already-deleted.jpg', 'image/jpeg', 'akta.jpg', 68);
        $job->handle($gemini);
        $job->failed(new RuntimeException('Simulasi redelivery timeout.'));

        $document->refresh();

        $this->assertSame(0, $aiCalls);
        $this->assertSame(StudentDocument::STATUS_UPLOADING, $document->status);
        $this->assertSame(94, $document->ai_verification_result['match_score'] ?? null);
        $this->assertArrayNotHasKey('error', $document->ai_verification_result ?? []);
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);
    }

    public function test_retry_when_document_is_uploaded_does_not_change_status_or_repeat_upload(): void
    {
        Storage::fake('local');
        Queue::fake();

        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'ijazah_sd',
            'status' => StudentDocument::STATUS_UPLOADED,
            'gdrive_file_id' => 'drv-final-99',
            'gdrive_view_url' => 'https://drive.test/drv-final-99',
            'is_verified_ai' => true,
            'ai_verification_result' => ['match_score' => 96, 'notes' => 'Cocok.'],
            'upload_retries' => 1,
        ]);

        $aiCalls = 0;
        $gemini = $this->fakeGemini(function () use (&$aiCalls): array {
            $aiCalls++;

            return ['match_score' => 10];
        });

        $job = new ProcessStudentDocumentJob($document->id, 'temp_docs/missing.jpg', 'image/jpeg', 'ijazah.jpg', 68);
        $job->handle($gemini);
        $job->failed(new RuntimeException('Redelivery tidak boleh merusak status uploaded.'));

        $document->refresh();

        $this->assertSame(0, $aiCalls);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('drv-final-99', $document->gdrive_file_id);
        $this->assertSame('https://drive.test/drv-final-99', $document->gdrive_view_url);
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);
    }

    public function test_duplicate_job_deliveries_do_not_produce_duplicate_google_drive_uploads(): void
    {
        Storage::fake('local');
        Queue::fake();

        $student = Student::factory()->create(['nik' => null]);
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);

        $tempPath = 'temp_docs/wp05142-duplicate.jpg';
        Storage::disk('local')->put($tempPath, $this->pngBytes());

        $gemini = $this->fakeGemini(fn (): array => [
            'match_score' => 90,
            'nik' => '3201010101018888',
        ]);

        // Dua pengiriman ProcessStudentDocumentJob hanya menjadwalkan 1 UploadToGoogleDriveJob
        (new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 68))->handle($gemini);
        (new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 68))->handle($gemini);

        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);

        // Dua pengiriman UploadToGoogleDriveJob untuk dokumen yang sama hanya mengunggah 1 kali ke Google Drive.
        // Jalankan job yang benar-benar ter-dispatch (membawa snapshot versi + receipt produksi).
        $drive = $this->fakeDrive();
        $queuedJob = Queue::pushed(UploadToGoogleDriveJob::class)->first();
        $this->assertNotNull($queuedJob);
        $queuedJob->handle($drive);
        $queuedJob->handle($drive);

        $document->refresh();

        $this->assertCount(1, $drive->uploads);
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('file-1', $document->gdrive_file_id);
        $this->assertSame(1, $document->upload_retries);
        $this->assertTrue(Storage::disk('local')->exists(StudentDocument::archivePathForVersion((string) $document->id, 1, 'jpg')));
    }

    public function test_google_drive_upload_failure_still_supports_retry_and_succeeds_on_subsequent_attempt(): void
    {
        Storage::fake('local');

        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'akta_kelahiran',
            'status' => StudentDocument::STATUS_PENDING,
        ]);

        $archivePath = 'archives/student_document/'.$document->id.'.png';
        Storage::disk('local')->put($archivePath, $this->pngBytes());

        $drive = $this->fakeDrive(failFirstAttempts: 1);
        $job = new UploadToGoogleDriveJob('student_document', $document->id);

        // Percobaan 1 gagal sementara -> melempar exception untuk retry queue
        try {
            $job->handle($drive);
            $this->fail('Kegagalan upload GDrive harus melempar exception agar retry berjalan.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Simulasi timeout Google Drive', $e->getMessage());
        }

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADING, $document->status);
        $this->assertNull($document->gdrive_file_id);
        $this->assertSame(1, $document->upload_retries);
        $this->assertTrue(Storage::disk('local')->exists($archivePath));

        // Percobaan 2 (retry) berhasil mengunggah
        $job->handle($drive);

        $document->refresh();
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->status);
        $this->assertSame('file-2', $document->gdrive_file_id);
        $this->assertSame('https://drive.test/file-2', $document->gdrive_view_url);
        $this->assertSame(2, $document->upload_retries);
        $this->assertTrue(Storage::disk('local')->exists($archivePath));

        // Jika job duplikat memanggil failed() setelah dokumen sudah uploaded, status tidak rusak
        $job->failed(new RuntimeException('Late failure callback'));
        $this->assertSame(StudentDocument::STATUS_UPLOADED, $document->refresh()->status);
    }

    public function test_wp05141_rollback_integrity_of_student_outbound_task_and_outbox_remains_intact(): void
    {
        Storage::fake('local');
        Queue::fake();

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
            'is_verified_by_ai' => false,
            'is_locked' => false,
        ]);

        OutboxEvent::query()->delete();

        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => StudentDocument::STATUS_PROCESSING,
        ]);

        $tempPath = 'temp_docs/wp05142-rollback.jpg';
        Storage::disk('local')->put($tempPath, $this->pngBytes());

        $gemini = $this->fakeGemini(fn (): array => [
            'match_score' => 93,
            'nik' => '3201010101016666',
            'mother_name' => 'Rukmini',
        ]);

        $shouldFailOnce = true;
        EmisUpdateTask::creating(function () use (&$shouldFailOnce): void {
            if ($shouldFailOnce) {
                $shouldFailOnce = false;
                throw new RuntimeException('Simulasi kegagalan insert EmisUpdateTask.');
            }
        });

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 68);

        try {
            $job->handle($gemini);
            $this->fail('Kegagalan insert EmisUpdateTask seharusnya melempar exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('EmisUpdateTask', $e->getMessage());
        }

        $student->refresh();
        $document->refresh();

        $this->assertNull($student->nik);
        $this->assertNull($student->mother_name);
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $document->status);
        $this->assertSame(0, EmisUpdateTask::where('entity_id', $student->id)->count());
        $this->assertSame(0, OutboxEvent::where('aggregate_id', $student->id)->count());
        $this->assertTrue(Storage::disk('local')->exists($tempPath));
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);

        // Retry berhasil memulihkan Student, EmisUpdateTask, OutboxEvent, dan dispatch GDrive
        $job->handle($gemini);

        $student->refresh();
        $document->refresh();

        $this->assertSame('3201010101016666', $student->nik);
        $this->assertSame('Rukmini', $student->mother_name);
        $this->assertSame(StudentDocument::STATUS_PENDING, $document->status);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->count());
        $this->assertGreaterThanOrEqual(1, OutboxEvent::where('aggregate_id', $student->id)->count());
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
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

    private function fakeDrive(int $failFirstAttempts = 0): GoogleDriveService
    {
        return new class($failFirstAttempts) extends GoogleDriveService
        {
            /** @var array<int, array<string, mixed>> */
            public array $uploads = [];

            private int $attempts = 0;

            public function __construct(private int $failFirstAttempts = 0) {}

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
                $this->attempts++;
                $this->uploads[] = compact('filePath', 'mimeType', 'originalName', 'folderId');

                if ($this->attempts <= $this->failFirstAttempts) {
                    throw new RuntimeException('Simulasi timeout Google Drive API.');
                }

                return [
                    'gdrive_file_id' => 'file-'.$this->attempts,
                    'gdrive_view_url' => 'https://drive.test/file-'.$this->attempts,
                ];
            }
        };
    }

    private function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII='
        );
    }
}
