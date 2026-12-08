<?php

/**
 * Bukti konkurensi lintas-proses untuk recovery GDrive (MySQL 8 + Redis).
 *
 * Skrip ini sengaja tidak memakai transaksi PHPUnit karena dua proses artisan
 * terpisah harus melihat baris yang sama. Jalankan manual dengan env MySQL +
 * Redis:
 *
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 \
 *   DB_DATABASE=pintu_concurrency DB_USERNAME=root DB_PASSWORD=3108 \
 *   REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PORT=6379 \
 *   GOOGLE_DRIVE_LOCK_STORE=redis QUEUE_CONNECTION=database \
 *   php tests/Concurrency/redis_recovery_concurrency.php
 */

use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$basePath = dirname(__DIR__, 2);

DB::table('jobs')->delete();
DB::table('student_documents')->delete();

$student = Student::factory()->create();

$document = StudentDocument::create([
    'student_id' => $student->id,
    'document_type' => 'akta_kelahiran',
    'status' => StudentDocument::STATUS_AI_COMPLETED,
    'ai_verification_result' => ['match_score' => 95],
    'upload_version' => 1,
    'upload_retries' => 0,
    'recovery_attempts' => 0,
]);

DB::table('student_documents')->where('id', $document->id)->update([
    'updated_at' => now()->subMinutes(10),
]);

$archivePath = StudentDocument::archivePathForVersion((string) $document->id, 1, 'pdf');
Storage::disk('local')->put($archivePath, '%PDF-1.4 cross-process concurrency');

if (! Storage::disk('local')->exists($archivePath)) {
    fwrite(STDERR, "Gagal menulis arsip uji.\n");
    exit(1);
}

$command = [
    PHP_BINARY,
    $basePath.'/artisan',
    'documents:recover-stuck-gdrive',
    '--minutes=10',
    '--batch=5',
];

$environment = array_merge(getenv(), [
    'APP_ENV' => 'local',
    'DB_CONNECTION' => getenv('DB_CONNECTION') ?: 'mysql',
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_DATABASE' => getenv('DB_DATABASE') ?: 'pintu_concurrency',
    'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
    'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '3108',
    'REDIS_CLIENT' => getenv('REDIS_CLIENT') ?: 'phpredis',
    'REDIS_HOST' => getenv('REDIS_HOST') ?: '127.0.0.1',
    'REDIS_PORT' => getenv('REDIS_PORT') ?: '6379',
    'GOOGLE_DRIVE_LOCK_STORE' => 'redis',
    'QUEUE_CONNECTION' => 'database',
    'CACHE_STORE' => 'array',
    'GOOGLE_DRIVE_RECOVERY_PENDING_REAP_MINUTES' => '60',
]);

$processes = [
    new Process($command, $basePath, $environment),
    new Process($command, $basePath, $environment),
];

foreach ($processes as $process) {
    $process->start();
}

foreach ($processes as $index => $process) {
    $process->wait();
    fwrite(STDOUT, "worker-{$index} exit={$process->getExitCode()}\n");
    fwrite(STDOUT, $process->getOutput());
    fwrite(STDERR, $process->getErrorOutput());
}

$jobs = DB::table('jobs')->where('payload', 'like', '%'.$document->id.'%')->count();
$fresh = StudentDocument::query()->whereKey($document->id)->firstOrFail();

$result = [
    'jobs_dispatched' => $jobs,
    'status' => $fresh->status,
    'has_receipt' => filled($fresh->gdrive_dispatch_token) && $fresh->gdrive_dispatched_at !== null,
    'version' => $fresh->currentUploadVersion(),
];

fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT)."\n");

$ok = $jobs === 1
    && $fresh->status === StudentDocument::STATUS_PENDING
    && $result['has_receipt'] === true
    && $result['version'] === 1;

if (! $ok) {
    fwrite(STDERR, "FAIL: dua scheduler menghasilkan dispatch ganda atau state tidak valid.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: dua scheduler paralel hanya menghasilkan satu dispatch.\n");
exit(0);
