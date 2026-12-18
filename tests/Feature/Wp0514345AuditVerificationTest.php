<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverStuckStudentDocumentsCommand;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * WP0.5.14.3.4.5 — verifikasi independen temuan RC-01 dan RC-02 (plus
 * pembuktian roundtrip payload legacy VI-01). File ini dibuat sebagai artefak
 * audit, lalu di-commit ke branch PR #15 (d9ea049) sebagai regression test
 * permanen atas persetujuan eksplisit pemilik repository.
 *
 * Berbeda dengan suite remediasi, tes RC-01 di sini SENGAJA tidak memakai
 * Queue::fake() pada jalur dispatch awal: job harus benar-benar masuk ke
 * tabel `jobs` melalui Laravel Database Queue agar struktur payload asli
 * teruji terhadap queue-presence guard.
 */
class Wp0514345AuditVerificationTest extends TestCase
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
        config()->set('services.google_drive.retry_until_minutes', 30);
        config()->set('queue.connections.database.retry_after', 1300);

        Cache::flush();
        Storage::fake('local');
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
            'pre_dispatch_failures' => 0,
            'upload_version' => 1,
        ], $overrides));

        $effectiveUpdatedAt = $updatedAt ?? now()->subMinutes(10);
        DB::table('student_documents')->where('id', $document->id)->update(['updated_at' => $effectiveUpdatedAt]);

        return $document->fresh();
    }

    private function archiveScoped(StudentDocument $document, int $version, string $extension = 'pdf'): void
    {
        $path = StudentDocument::archivePathForVersion((string) $document->id, $version, $extension);
        Storage::disk('local')->put($path, '%PDF-1.4 audit verification');
    }

    private function recovery(int $batch = 50, int $minutes = 5): string
    {
        Artisan::call('documents:recover-stuck-gdrive', [
            '--minutes' => $minutes,
            '--batch' => $batch,
        ]);

        return Artisan::output();
    }

    private function callPrivate(object $object, string $method, array $arguments = []): mixed
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($object, $arguments);
    }

    // ── RC-01: payload Laravel Database Queue asli ─────────────────────

    public function test_rc01_real_laravel_database_dispatch_payload_is_detected_by_guard(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument();
        $this->archiveScoped($document, 1);

        // Dispatch nyata melalui Laravel Database Queue — bukan payload buatan.
        UploadToGoogleDriveJob::dispatch(self::DOC_TYPE, (string) $document->id, 1, 'real-token-1');

        $this->assertSame(1, DB::table('jobs')->count());

        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertStringContainsString('UploadToGoogleDriveJob', $payload);
        $this->assertStringContainsString((string) $document->id, $payload);

        $output = $this->recovery();

        $this->assertStringContainsString('queued_present=1', $output);
        $this->assertStringContainsString('dispatched=0', $output);

        // Receipt tidak boleh berputar karena job asli masih menunggu worker.
        $this->assertNull($document->fresh()->gdrive_dispatch_token);
    }

    public function test_rc01_guard_ignores_job_of_other_document(): void
    {
        config()->set('queue.default', 'database');

        $documentA = $this->createDocument();
        $documentB = $this->createDocument();
        $this->archiveScoped($documentA, 1);
        $this->archiveScoped($documentB, 1);

        // Hanya dokumen B yang punya job di queue. Receipt ditulis lebih dulu
        // meniru ProcessStudentDocumentJob yang merotasi token sebelum dispatch.
        DB::table('student_documents')->where('id', $documentB->id)->update([
            'gdrive_dispatch_token' => 'token-b',
            'gdrive_dispatched_at' => now(),
        ]);
        UploadToGoogleDriveJob::dispatch(self::DOC_TYPE, (string) $documentB->id, 1, 'token-b');
        $this->assertSame(1, DB::table('jobs')->count());

        $output = $this->recovery();

        // A di-dispatch ulang (1), B dilewati karena job-nya masih ada.
        $this->assertStringContainsString('dispatched=1', $output);
        $this->assertStringContainsString('queued_present=1', $output);

        $jobsForA = DB::table('jobs')
            ->where('payload', 'like', '%UploadToGoogleDriveJob%')
            ->where('payload', 'like', '%'.$documentA->id.'%')
            ->count();
        $this->assertSame(1, $jobsForA);

        $freshB = $documentB->fresh();
        $this->assertSame('token-b', $freshB->gdrive_dispatch_token);
    }

    public function test_rc01_guard_detects_job_after_release_backoff(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument();
        $this->archiveScoped($document, 1);

        UploadToGoogleDriveJob::dispatch(self::DOC_TYPE, (string) $document->id, 1, 'real-token-1');

        // Simulasi worker mengambil job lalu release dengan backoff: baris tetap
        // ada di tabel jobs dengan available_at mundur.
        DB::table('jobs')->update([
            'attempts' => 1,
            'reserved_at' => null,
            'available_at' => time() + 1300,
        ]);

        $output = $this->recovery();

        $this->assertStringContainsString('queued_present=1', $output);
        $this->assertStringContainsString('dispatched=0', $output);
    }

    public function test_rc01_guard_is_inert_on_non_database_driver(): void
    {
        config()->set('queue.default', 'sync');

        $document = $this->createDocument();
        $this->archiveScoped($document, 1);

        // Baris jobs "sisa" tidak boleh dianggap bukti presence pada driver non-database.
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => UploadToGoogleDriveJob::class,
                'data' => ['command' => 'x-'.$document->id],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        Queue::fake();

        $output = $this->recovery();

        $this->assertStringContainsString('queued_present=0', $output);
        $this->assertStringContainsString('dispatched=1', $output);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_rc01_processed_job_is_removed_and_no_longer_blocks_recovery(): void
    {
        config()->set('queue.default', 'database');

        $document = $this->createDocument();
        $this->archiveScoped($document, 1);

        UploadToGoogleDriveJob::dispatch(self::DOC_TYPE, (string) $document->id, 1, 'real-token-1');

        // Worker selesai memproses: baris jobs dihapus (perilaku Laravel).
        DB::table('jobs')->delete();

        Queue::fake();

        $output = $this->recovery();

        $this->assertStringContainsString('queued_present=0', $output);
        $this->assertStringContainsString('dispatched=1', $output);
    }

    // ── RC-02: atomicity counter terhadap perubahan upload_version ─────

    public function test_rc02_claim_fails_after_version_change_between_read_and_claim(): void
    {
        $document = $this->createDocument();
        $this->archiveScoped($document, 1);

        // Scheduler membaca kandidat versi 1.
        $candidate = StudentDocument::query()->whereKey($document->id)->first();

        // Pengguna re-upload di antara pembacaan dan klaim: versi 2, status
        // processing, updated_at berubah.
        DB::table('student_documents')->where('id', $document->id)->update([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
            'updated_at' => now(),
        ]);

        $command = new RecoverStuckStudentDocumentsCommand;
        $claimed = $this->callPrivate($command, 'claimForDispatch', [
            $candidate,
            5,
            false,
            'recovery-token-x',
        ]);

        $this->assertSame(0, $claimed);

        $fresh = $document->fresh();
        $this->assertSame(2, $fresh->currentUploadVersion());
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $fresh->status);
        $this->assertNull($fresh->gdrive_dispatch_token);
        $this->assertSame(0, (int) $fresh->recovery_attempts);
        $this->assertSame(0, (int) $fresh->pre_dispatch_failures);
    }

    public function test_rc02_stale_missing_archive_observation_increments_counter_of_newer_version_with_bounded_impact(): void
    {
        // Observasi v1 tanpa arsip (scheduler membaca lebih dulu).
        $document = $this->createDocument();

        $output = $this->recovery();
        $this->assertStringContainsString('missing_archive=1', $output);
        $this->assertSame(1, (int) $document->fresh()->pre_dispatch_failures);

        // Pengguna re-upload SEBELUM scheduler lama mencatat kegagalan:
        // v2 + arsip tersedia.
        DB::table('student_documents')->where('id', $document->id)->update([
            'upload_version' => 2,
            'updated_at' => now(),
        ]);
        $this->archiveScoped($document, 2);

        // Simulasi scheduler lama yang pemeriksaan arsipnya terjadi sebelum
        // re-upload: increment tetap mengenai baris dokumen (counter bersifat
        // per-dokumen, bukan per-versi).
        $command = new RecoverStuckStudentDocumentsCommand;
        $attempts = $this->callPrivate($command, 'recordPreDispatchFailure', [$document->fresh()]);

        $this->assertSame(2, $attempts);

        // Dampak terbatas: dokumen v2 yang sehat tetap dapat dipulihkan pada
        // siklus berikutnya karena arsip tersedia dan budget belum habis.
        Cache::forget('student_document:gdrive_recovery_cooldown:'.$document->id);
        DB::table('student_documents')->where('id', $document->id)->update(['updated_at' => now()->subMinutes(10)]);

        Queue::fake();

        $second = $this->recovery();

        $this->assertStringContainsString('dispatched=1', $second);
        $fresh = $document->fresh();
        $this->assertSame(2, $fresh->currentUploadVersion());
        $this->assertSame(StudentDocument::STATUS_PENDING, $fresh->status);
        $this->assertNotNull($fresh->gdrive_dispatch_token);
    }

    // ── VI-01: roundtrip payload legacy terserialized ──────────────────

    public function test_vi01_serialized_legacy_payload_boundary_via_reflection(): void
    {
        $job = new UploadToGoogleDriveJob(self::DOC_TYPE, '00000000-0000-0000-0000-000000000000');

        // Roundtrip serialize/unserialize mensimulasikan payload lama yang
        // masih tertinggal di queue pra-remediasi.
        /** @var UploadToGoogleDriveJob $restored */
        $restored = unserialize(serialize($job));
        $this->assertInstanceOf(UploadToGoogleDriveJob::class, $restored);

        $untouchedV1 = $this->createDocument();
        $newerV2 = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
            'gdrive_dispatch_token' => 'v2-receipt',
            'gdrive_dispatched_at' => now(),
        ]);
        $rotatedV1 = $this->createDocument([
            'status' => StudentDocument::STATUS_PENDING,
            'gdrive_dispatch_token' => 'recovery-token',
            'gdrive_dispatched_at' => now(),
        ]);

        $this->assertFalse($this->callPrivate($restored, 'isUnidentifiedDispatch', [$untouchedV1->fresh()]));
        $this->assertTrue($this->callPrivate($restored, 'isUnidentifiedDispatch', [$newerV2->fresh()]));
        $this->assertTrue($this->callPrivate($restored, 'isUnidentifiedDispatch', [$rotatedV1->fresh()]));

        // Payload dengan versi tapi tanpa token tetap tanpa identitas penuh.
        $versionOnly = new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $untouchedV1->id, 1, null);
        $this->assertTrue($this->callPrivate($versionOnly, 'isUnidentifiedDispatch', [$untouchedV1->fresh()]));
    }

    public function test_vi01_serialized_legacy_payload_handle_is_fail_closed_on_newer_version(): void
    {
        $document = $this->createDocument([
            'upload_version' => 2,
            'status' => StudentDocument::STATUS_PROCESSING,
            'gdrive_dispatch_token' => 'v2-receipt',
            'gdrive_dispatched_at' => now(),
        ], now());

        $legacy = new UploadToGoogleDriveJob(self::DOC_TYPE, (string) $document->id);
        /** @var UploadToGoogleDriveJob $restored */
        $restored = unserialize(serialize($legacy));

        $drive = Mockery::mock(GoogleDriveService::class);
        $drive->shouldNotReceive('uploadFileIdempotent');
        $drive->shouldNotReceive('findFileByIdempotencyKey');

        $restored->handle($drive);

        $fresh = $document->fresh();
        $this->assertSame(StudentDocument::STATUS_PROCESSING, $fresh->status);
        $this->assertSame(0, (int) $fresh->upload_retries);
        $this->assertNull($fresh->gdrive_file_id);

        Mockery::close();
    }
}
