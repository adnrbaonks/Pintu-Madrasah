<?php

/**
 * Bukti konkurensi lintas-proses untuk recovery GDrive (MySQL 8 + Redis).
 *
 * Skrip ini sengaja tidak memakai transaksi PHPUnit karena dua proses artisan
 * terpisah harus melihat baris yang sama.
 *
 * Keamanan eksekusi (WP0.5.14.3.4.4 / CONC-01):
 * 1. Skrip HANYA boleh dijalankan pada database khusus konkurensi. Nama
 *    database wajib diset lewat DB_DATABASE dan memuat kata "concurrency"
 *    (case-insensitive). Nama database aplikasi/test/produksi ditolak.
 * 2. Cleanup destructive (baris jobs) hanya dilakukan untuk payload milik
 *    dokumen probe yang dibuat skrip ini; baris lain tidak disentuh.
 * 3. Preflight Redis dilakukan sebelum apa pun; gagal konek = gagal cepat.
 * 4. Pengulangan (default 3, atur PINTU_CONCURRENCY_RUNS) untuk stabilitas.
 *
 * Keterbatasan yang disengaja dan harus dilaporkan:
 * - Tidak ada barrier atomik antara kedua proses (tidak ada koordinasi
 *    start-baris bareng); kedua proses start berurutan dalam milidetik. Race
 *    yang diuji adalah dua scheduler nyata yang boots hampir bersamaan pada
 *    database + Redis yang sama — bukan barrier presisi tingkat mikrodetik.
 * - Skrip membuktikan "tepat satu dispatch" untuk konfigurasi yang diuji,
 *    bukan bukti formal mutual-exclusion di semua kondisi jaringan.
 *
 * Cara menjalankan:
 *
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 \
 *   DB_DATABASE=pintu_concurrency DB_USERNAME=root DB_PASSWORD=... \
 *   REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PORT=6379 \
 *   GOOGLE_DRIVE_LOCK_STORE=redis QUEUE_CONNECTION=database \
 *   php tests/Concurrency/redis_recovery_concurrency.php
 */

use App\Models\Student;
use App\Models\StudentDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$basePath = dirname(__DIR__, 2);

// ── Guard 1: database khusus konkurensi ─────────────────────────────────
$database = (string) (getenv('DB_DATABASE') ?: '');
$connected = (string) (DB::getPdo()->query('select database()')->fetchColumn() ?: '');

$forbidden = ['', 'pintu_test', 'pintu_madrasah', 'mysql', 'main', 'master', 'production', 'prod', 'forge', 'homestead', 'valet'];

if ($database === '' || ! preg_match('/concurrency/i', $database) || in_array(strtolower($database), $forbidden, true)) {
    fwrite(STDERR, "REFUSED: skrip ini destructive terhadap tabel jobs; jalankan hanya pada database khusus konkurensi.\n");
    fwrite(STDERR, "Set DB_DATABASE ke nama yang memuat kata 'concurrency' (mis. pintu_concurrency). Current: '{$database}'.\n");
    exit(2);
}

if ($connected !== $database) {
    fwrite(STDERR, "REFUSED: koneksi aktif '{$connected}' tidak sama dengan DB_DATABASE '{$database}'.\n");
    exit(2);
}

// ── Guard 2: preflight Redis ────────────────────────────────────────────
try {
    Redis::connection()->ping();
} catch (Throwable $e) {
    fwrite(STDERR, 'REFUSED: Redis tidak dapat dijangkau (host='.(getenv('REDIS_HOST') ?: '127.0.0.1').', port='.(getenv('REDIS_PORT') ?: '6379').'): '.$e->getMessage()."\n");
    exit(2);
}

if ((getenv('GOOGLE_DRIVE_LOCK_STORE') ?: 'redis') !== 'redis') {
    fwrite(STDERR, "REFUSED: GOOGLE_DRIVE_LOCK_STORE wajib 'redis' untuk bukti distributed lock lintas proses.\n");
    exit(2);
}

$runs = max(1, (int) (getenv('PINTU_CONCURRENCY_RUNS') ?: 3));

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
    'DB_DATABASE' => $database,
    'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
    'DB_PASSWORD' => getenv('DB_PASSWORD') ?: '',
    'REDIS_CLIENT' => getenv('REDIS_CLIENT') ?: 'phpredis',
    'REDIS_HOST' => getenv('REDIS_HOST') ?: '127.0.0.1',
    'REDIS_PORT' => getenv('REDIS_PORT') ?: '6379',
    'GOOGLE_DRIVE_LOCK_STORE' => 'redis',
    'QUEUE_CONNECTION' => 'database',
    'CACHE_STORE' => 'array',
    'GOOGLE_DRIVE_RECOVERY_PENDING_REAP_MINUTES' => '60',
]);

$failures = 0;
$createdStudentIds = [];

try {
    for ($run = 1; $run <= $runs; $run++) {
        fwrite(STDOUT, "=== Run {$run}/{$runs} ===\n");

        $student = Student::factory()->create();
        $createdStudentIds[] = $student->id;

        $document = StudentDocument::create([
            'student_id' => $student->id,
            // Marker probe: cleanup ter-scope, tidak menghapus data lain.
            'document_type' => 'concurrency_probe',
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

        // Mulai bersih: hapus hanya payload milik dokumen probe ini.
        DB::table('jobs')->where('payload', 'like', '%'.$document->id.'%')->delete();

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

            if ($process->getExitCode() !== 0) {
                $failures++;
                fwrite(STDERR, "FAIL: scheduler keluar dengan kode != 0 pada run {$run}.\n");
            }
        }

        $jobs = DB::table('jobs')->where('payload', 'like', '%'.$document->id.'%')->count();
        $fresh = StudentDocument::query()->whereKey($document->id)->firstOrFail();

        $result = [
            'run' => $run,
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
            $failures++;
            fwrite(STDERR, "FAIL (run {$run}): dua scheduler menghasilkan dispatch ganda atau state tidak valid.\n");
        }

        // Cleanup ter-scope untuk run ini.
        DB::table('jobs')->where('payload', 'like', '%'.$document->id.'%')->delete();
        DB::table('student_documents')->where('id', $document->id)->delete();
        Storage::disk('local')->delete($archivePath);
    }
} finally {
    // Cleanup probe yang mungkin tertinggal (best effort).
    DB::table('student_documents')->whereIn('document_type', ['concurrency_probe'])->get()->each(function ($row) {
        DB::table('jobs')->where('payload', 'like', '%'.$row->id.'%')->delete();
        $archivePath = StudentDocument::archivePathForVersion((string) $row->id, (int) ($row->upload_version ?: 1), 'pdf');
        Storage::disk('local')->delete($archivePath);
    });

    DB::table('student_documents')->where('document_type', 'concurrency_probe')->delete();

    if ($createdStudentIds !== []) {
        DB::table('students')->whereIn('id', $createdStudentIds)->delete();
    }
}

if ($failures > 0) {
    fwrite(STDERR, "FAIL: {$failures} kegagalan dari {$runs} run.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: {$runs} run — dua scheduler paralel hanya menghasilkan satu dispatch pada setiap run.\n");
exit(0);
