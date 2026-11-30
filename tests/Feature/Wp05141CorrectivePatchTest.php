<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\EmisUpdateTask;
use App\Models\OutboxEvent;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Services\EmisReconciliationService;
use App\Services\GeminiVerificationService;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class Wp05141CorrectivePatchTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGeminiSuccessPayload(array $overrides = []): array
    {
        return [
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'text' => json_encode(array_merge([
                            'is_readable' => true,
                            'document_type_detected' => 'kartu_keluarga',
                            'nik' => '3201888877776666',
                            'mother_name' => 'Aminah Rahmawati',
                            'match_score' => 91,
                        ], $overrides)),
                    ]],
                ],
            ]],
        ];
    }

    public function test_document_job_updates_student_and_records_outbound_task_atomically(): void
    {
        Queue::fake();
        Storage::fake('local');
        Setting::set('gemini_api_key', 'AIzaSyWp05141AtomicKey');

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
            'is_verified_by_ai' => false,
            'is_locked' => false,
        ]);
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => 'processing',
        ]);

        $tempPath = 'temp_docs/wp05141-atomic.jpg';
        Storage::disk('local')->put($tempPath, 'fake-image-content');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiSuccessPayload(), 200),
        ]);

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 18);
        $job->handle(new GeminiVerificationService);

        $freshStudent = $student->fresh();
        $freshDocument = $document->fresh();

        $this->assertSame('3201888877776666', $freshStudent->nik);
        $this->assertSame('Aminah Rahmawati', $freshStudent->mother_name);
        $this->assertTrue((bool) $freshStudent->is_verified_by_ai);
        $this->assertTrue((bool) $freshStudent->is_locked);
        $this->assertSame('pending', $freshDocument->status);
        $this->assertTrue((bool) $freshDocument->is_verified_ai);
        $this->assertFalse(Storage::disk('local')->exists($tempPath));

        $tasks = EmisUpdateTask::query()
            ->where('entity_type', 'student')
            ->where('entity_id', $student->id)
            ->where('source_type', 'student_document_ai')
            ->where('source_id', $document->id)
            ->get();

        $this->assertCount(1, $tasks);
        $this->assertSame('3201888877776666', $tasks->first()->changed_fields['nik']['new_value']);
        $this->assertSame('Aminah Rahmawati', $tasks->first()->changed_fields['mother_name']['new_value']);

        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_document_job_rolls_back_student_update_and_outbox_when_outbound_task_fails_and_recovers_on_retry(): void
    {
        Queue::fake();
        Storage::fake('local');
        Setting::set('gemini_api_key', 'AIzaSyWp05141RetryKey');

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
            'status' => 'processing',
        ]);

        $tempPath = 'temp_docs/wp05141-retry-rollback.jpg';
        Storage::disk('local')->put($tempPath, 'fake-image-content');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->fakeGeminiSuccessPayload(), 200)
                ->push($this->fakeGeminiSuccessPayload(), 200),
        ]);

        $shouldFailTaskInsert = true;
        EmisUpdateTask::creating(function () use (&$shouldFailTaskInsert): void {
            if ($shouldFailTaskInsert) {
                throw new RuntimeException('Simulated emis_update_tasks insert failure');
            }
        });

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 18);

        try {
            $job->handle(new GeminiVerificationService);
            $this->fail('Expected RuntimeException when EmisUpdateTask creation fails.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated emis_update_tasks insert failure', $e->getMessage());
        }

        // Verifikasi rollback atomik penuh: data siswa, status dokumen, outbox, dan GDrive job tidak setengah tersimpan
        $this->assertNull($student->fresh()->nik);
        $this->assertNull($student->fresh()->mother_name);
        $this->assertFalse((bool) $student->fresh()->is_locked);
        $this->assertSame('processing', $document->fresh()->status);
        $this->assertSame(0, EmisUpdateTask::where('entity_id', $student->id)->count());
        $this->assertSame(0, OutboxEvent::where('aggregate_id', $student->id)->count());
        $this->assertTrue(Storage::disk('local')->exists($tempPath));
        Queue::assertNotPushed(UploadToGoogleDriveJob::class);

        // Percobaan retry setelah gangguan DB pulih -> data siswa & outbound task keduanya tercipta konsisten
        $shouldFailTaskInsert = false;
        $job->handle(new GeminiVerificationService);

        $this->assertSame('3201888877776666', $student->fresh()->nik);
        $this->assertSame('Aminah Rahmawati', $student->fresh()->mother_name);
        $this->assertSame('pending', $document->fresh()->status);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->where('source_id', $document->id)->count());
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_document_job_rerun_after_success_is_idempotent_and_preserves_document_and_single_task(): void
    {
        Queue::fake();
        Storage::fake('local');
        Setting::set('gemini_api_key', 'AIzaSyWp05141IdempotentKey');

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
        ]);
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => 'processing',
        ]);

        $tempPath = 'temp_docs/wp05141-idempotent.jpg';
        Storage::disk('local')->put($tempPath, 'fake-image-content');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiSuccessPayload(), 200),
        ]);

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 18);
        $job->handle(new GeminiVerificationService);

        $this->assertSame('pending', $document->fresh()->status);
        $this->assertFalse(Storage::disk('local')->exists($tempPath));
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->where('source_id', $document->id)->count());

        // Jalankan ulang job setelah sukses (meski file temp sudah terhapus) -> tidak merusak status & tidak duplikat task
        $job->handle(new GeminiVerificationService);

        $this->assertSame('pending', $document->fresh()->status);
        $this->assertArrayNotHasKey('error', $document->fresh()->ai_verification_result ?? []);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->where('source_id', $document->id)->count());
        Http::assertSentCount(1);
        Queue::assertPushed(UploadToGoogleDriveJob::class, 1);
    }

    public function test_record_outbound_update_task_is_idempotent_for_same_source_id(): void
    {
        $student = Student::factory()->create();
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => 'processing',
        ]);

        $service = app(EmisReconciliationService::class);
        $changes = [
            'nik' => ['old_value' => null, 'new_value' => '3201999988887777'],
        ];

        $first = $service->recordOutboundUpdateTask(
            entityType: 'student',
            entityId: (string) $student->id,
            sourceType: 'student_document_ai',
            sourceId: (string) $document->id,
            changedFields: $changes,
        );

        $second = $service->recordOutboundUpdateTask(
            entityType: 'student',
            entityId: (string) $student->id,
            sourceType: 'student_document_ai',
            sourceId: (string) $document->id,
            changedFields: $changes,
        );

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second?->id);
        $this->assertSame(1, EmisUpdateTask::where('entity_id', $student->id)->where('source_id', $document->id)->count());
    }

    public function test_document_job_creates_no_outbound_task_when_no_relevant_master_fields_changed(): void
    {
        Queue::fake();
        Storage::fake('local');
        Setting::set('gemini_api_key', 'AIzaSyWp05141NoChangeKey');

        $student = Student::factory()->create([
            'nik' => '3201111122223333',
            'nisn' => '0011223344',
            'birth_place' => 'Sumedang',
            'birth_date' => '2012-05-10',
            'mother_name' => 'Ibu Sudah Ada',
            'father_name' => 'Ayah Sudah Ada',
            'prev_school_name' => 'MI Negeri 1',
        ]);
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => 'processing',
        ]);

        $tempPath = 'temp_docs/wp05141-nochange.jpg';
        Storage::disk('local')->put($tempPath, 'fake-image-content');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiSuccessPayload([
                'nik' => '3201999900001111',
                'mother_name' => 'Nama Lain',
            ]), 200),
        ]);

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 18);
        $job->handle(new GeminiVerificationService);

        $this->assertSame('3201111122223333', $student->fresh()->nik);
        $this->assertSame('Ibu Sudah Ada', $student->fresh()->mother_name);
        $this->assertSame('pending', $document->fresh()->status);
        $this->assertSame(0, EmisUpdateTask::where('entity_id', $student->id)->count());
    }

    public function test_mysql_backup_uses_symfony_process_separates_stderr_cleans_temp_cnf_and_validates_output(): void
    {
        Storage::fake('local');
        $this->app->instance(GoogleDriveService::class, new class extends GoogleDriveService
        {
            public function __construct() {}

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                return null;
            }
        });

        $traceFile = tempnam(sys_get_temp_dir(), 'pintu_mysqldump_trace_');
        $stubScript = $this->createFakeMysqldumpBinary('success', $traceFile);

        $originalDefault = config('database.default');
        $originalConn = config('database.connections.mysql_backup_test');
        $originalBinary = config('database.backup.mysqldump_binary');

        config()->set('database.default', 'mysql_backup_test');
        config()->set('database.connections.mysql_backup_test', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'pintu_madrasah_test',
            'username' => 'pintu_user',
            'password' => 'SuperSecretDbPass!987',
        ]);
        config()->set('database.backup.mysqldump_binary', $stubScript);

        try {
            $exitCode = Artisan::call('backup:run', ['--keep' => 5]);
            $this->assertSame(0, $exitCode);

            $files = Storage::disk('local')->files('backups');
            $this->assertCount(1, $files);
            $this->assertStringEndsWith('.sql', $files[0]);

            $sqlContent = Storage::disk('local')->get($files[0]);
            $this->assertStringContainsString('CREATE TABLE `students`', $sqlContent);
            // Pastikan warning stderr TIDAK bocor ke dalam file SQL
            $this->assertStringNotContainsString('STDERR_WARNING_SHOULD_NOT_BE_IN_SQL', $sqlContent);

            $trace = json_decode((string) file_get_contents($traceFile), true);
            $this->assertIsArray($trace);
            $this->assertContains('--single-transaction', $trace['argv']);
            $this->assertContains('--quick', $trace['argv']);
            $this->assertContains('--routines', $trace['argv']);
            $this->assertContains('--triggers', $trace['argv']);
            $this->assertSame('0600', $trace['defaults_file_perms']);
            $this->assertStringNotContainsString('SuperSecretDbPass!987', implode(' ', $trace['argv']));
            $this->assertFalse(file_exists($trace['defaults_file']), 'File konfigurasi sementara mysqldump harus dihapus setelah sukses.');
        } finally {
            config()->set('database.default', $originalDefault);
            config()->set('database.connections.mysql_backup_test', $originalConn);
            config()->set('database.backup.mysqldump_binary', $originalBinary);
            @unlink($stubScript);
            @unlink($traceFile);
        }
    }

    public function test_mysql_backup_failure_rejects_partial_file_cleans_temp_cnf_and_redacts_password_from_logs(): void
    {
        Storage::fake('local');
        Log::spy();

        $this->app->instance(GoogleDriveService::class, new class extends GoogleDriveService
        {
            public function __construct() {}

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                return null;
            }
        });

        $secretPassword = 'UltraSecretBackupPass#2026';
        $traceFile = tempnam(sys_get_temp_dir(), 'pintu_mysqldump_fail_trace_');
        $stubScript = $this->createFakeMysqldumpBinary('fail_with_password', $traceFile, $secretPassword);

        $originalDefault = config('database.default');
        $originalConn = config('database.connections.mysql_backup_test');
        $originalBinary = config('database.backup.mysqldump_binary');

        config()->set('database.default', 'mysql_backup_test');
        config()->set('database.connections.mysql_backup_test', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'pintu_madrasah_test',
            'username' => 'pintu_user',
            'password' => $secretPassword,
        ]);
        config()->set('database.backup.mysqldump_binary', $stubScript);

        try {
            $exitCode = Artisan::call('backup:run', ['--keep' => 5]);
            $consoleOutput = Artisan::output();

            $this->assertSame(1, $exitCode);
            $this->assertSame([], Storage::disk('local')->files('backups'));
            $this->assertStringNotContainsString($secretPassword, $consoleOutput);
            $this->assertStringContainsString('[REDACTED]', $consoleOutput);

            Log::shouldHaveReceived('error')
                ->once()
                ->withArgs(function (string $message, array $context) use ($secretPassword): bool {
                    return str_contains($message, 'Pembuatan dump database gagal')
                        && ! str_contains((string) ($context['error'] ?? ''), $secretPassword)
                        && str_contains((string) ($context['error'] ?? ''), '[REDACTED]');
                });

            $trace = json_decode((string) file_get_contents($traceFile), true);
            $this->assertIsArray($trace);
            $this->assertFalse(file_exists($trace['defaults_file']), 'File konfigurasi sementara mysqldump harus dihapus saat proses gagal.');
        } finally {
            config()->set('database.default', $originalDefault);
            config()->set('database.connections.mysql_backup_test', $originalConn);
            config()->set('database.backup.mysqldump_binary', $originalBinary);
            @unlink($stubScript);
            @unlink($traceFile);
        }
    }

    public function test_mysql_backup_rejects_empty_dump_file_and_cleans_up_artifacts(): void
    {
        Storage::fake('local');
        $this->app->instance(GoogleDriveService::class, new class extends GoogleDriveService
        {
            public function __construct() {}

            public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
            {
                return null;
            }
        });

        $traceFile = tempnam(sys_get_temp_dir(), 'pintu_mysqldump_empty_trace_');
        $stubScript = $this->createFakeMysqldumpBinary('empty_file', $traceFile);

        $originalDefault = config('database.default');
        $originalConn = config('database.connections.mysql_backup_test');
        $originalBinary = config('database.backup.mysqldump_binary');

        config()->set('database.default', 'mysql_backup_test');
        config()->set('database.connections.mysql_backup_test', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'pintu_madrasah_test',
            'username' => 'pintu_user',
            'password' => 'EmptyCheckPass',
        ]);
        config()->set('database.backup.mysqldump_binary', $stubScript);

        try {
            $exitCode = Artisan::call('backup:run', ['--keep' => 5]);
            $this->assertSame(1, $exitCode);
            $this->assertSame([], Storage::disk('local')->files('backups'));
            $this->assertStringContainsString('kosong', strtolower(Artisan::output()));

            $trace = json_decode((string) file_get_contents($traceFile), true);
            $this->assertIsArray($trace);
            $this->assertFalse(file_exists($trace['defaults_file']), 'File konfigurasi sementara harus dihapus saat hasil dump kosong.');
        } finally {
            config()->set('database.default', $originalDefault);
            config()->set('database.connections.mysql_backup_test', $originalConn);
            config()->set('database.backup.mysqldump_binary', $originalBinary);
            @unlink($stubScript);
            @unlink($traceFile);
        }
    }

    private function createFakeMysqldumpBinary(string $mode, string $traceFile, string $secretToLeak = ''): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pintu_fake_mysqldump_');
        $phpBinary = PHP_BINARY;

        $script = <<<PHP
#!{$phpBinary}
<?php
\$argvList = array_slice(\$argv, 1);
\$defaultsFile = null;
\$resultFile = null;
foreach (\$argvList as \$arg) {
    if (str_starts_with(\$arg, '--defaults-extra-file=')) {
        \$defaultsFile = substr(\$arg, strlen('--defaults-extra-file='));
    }
    if (str_starts_with(\$arg, '--result-file=')) {
        \$resultFile = substr(\$arg, strlen('--result-file='));
    }
}
\$perms = (\$defaultsFile && file_exists(\$defaultsFile)) ? sprintf('%04o', fileperms(\$defaultsFile) & 0777) : null;
file_put_contents({$this->exportPhpString($traceFile)}, json_encode([
    'argv' => \$argvList,
    'defaults_file' => \$defaultsFile,
    'defaults_file_perms' => \$perms,
]));
\$mode = {$this->exportPhpString($mode)};
if (\$mode === 'success') {
    fwrite(STDERR, "STDERR_WARNING_SHOULD_NOT_BE_IN_SQL\\n");
    if (\$resultFile) {
        file_put_contents(\$resultFile, "-- MySQL dump\\nCREATE TABLE `students` (`id` char(36) NOT NULL);\\n");
    }
    exit(0);
}
if (\$mode === 'empty_file') {
    if (\$resultFile) {
        file_put_contents(\$resultFile, '');
    }
    exit(0);
}
if (\$mode === 'fail_with_password') {
    if (\$resultFile) {
        file_put_contents(\$resultFile, "-- partial corrupted dump\\n");
    }
    fwrite(STDERR, "mysqldump: Got error: 1045: Access denied using password " . {$this->exportPhpString($secretToLeak)} . "\\n");
    exit(2);
}
exit(1);
PHP;

        file_put_contents($path, $script);
        chmod($path, 0755);

        return $path;
    }

    private function exportPhpString(string $value): string
    {
        return var_export($value, true);
    }
}
