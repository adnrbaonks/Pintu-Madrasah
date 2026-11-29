<?php

namespace App\Console\Commands;

use App\Services\GoogleDriveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class RunBackup extends Command
{
    protected $signature = 'backup:run {--keep=7 : Jumlah file backup lokal yang dipertahankan}';

    protected $description = 'Dump database harian (00.00 WIB via scheduler) + upload ke Google Drive bila terkonfigurasi.';

    public function handle(GoogleDriveService $drive): int
    {
        $disk = Storage::disk('local');
        $dir = 'backups';
        if (! $disk->exists($dir)) {
            $disk->makeDirectory($dir);
        }

        $stamp = now()->format('Ymd-His');
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");

        try {
            if ($driver === 'sqlite') {
                $target = "{$dir}/backup-{$stamp}.sqlite";
                $this->dumpSqlite($connection, $disk->path($target));
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $target = "{$dir}/backup-{$stamp}.sql";
                $this->dumpMysql($connection, $disk->path($target));
            } else {
                $this->error("Driver {$driver} belum didukung backup otomatis.");

                return self::FAILURE;
            }
        } catch (Throwable $e) {
            Log::error('[BACKUP] Pembuatan dump database gagal', [
                'driver' => $driver,
                'error' => $e->getMessage(),
            ]);
            $this->error('Backup gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Backup tersimpan: {$target} (".number_format($disk->size($target) / 1024, 1).' KB)');

        // Retensi lokal (hanya menyentuh file backup valid di direktori backups)
        $files = collect($disk->files($dir))->sort()->values();
        $keep = max(1, (int) $this->option('keep'));
        if ($files->count() > $keep) {
            foreach ($files->take($files->count() - $keep) as $old) {
                $disk->delete($old);
                $this->line("Hapus backup lama: {$old}");
            }
        }

        // Upload ke Drive privat (best-effort)
        try {
            $abs = $disk->path($target);
            $result = $drive->uploadFile($abs, mime_content_type($abs) ?: 'application/octet-stream', 'BACKUP_'.basename($target));
            if ($result) {
                $this->info('Backup terupload ke Google Drive: '.$result['gdrive_file_id']);
            } else {
                $this->warn('Upload Drive dilewati (folder/key belum dikonfigurasi). File lokal tetap aman.');
            }
        } catch (Throwable $e) {
            Log::warning('[BACKUP] Upload Drive gagal', ['error' => $e->getMessage()]);
            $this->warn('Upload Drive gagal, file lokal tetap aman: '.$e->getMessage());
        }

        Log::info('[BACKUP] Selesai', ['file' => $target]);

        return self::SUCCESS;
    }

    private function dumpSqlite(string $connection, string $targetPath): void
    {
        $source = (string) config("database.connections.{$connection}.database");
        if ($source === '' || $source === ':memory:' || ! is_file($source)) {
            throw new RuntimeException("File database SQLite sumber tidak ditemukan: {$source}");
        }

        if (file_exists($targetPath)) {
            @unlink($targetPath);
        }

        try {
            $pdo = new \PDO('sqlite:'.$source, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            $quotedTarget = $pdo->quote($targetPath);
            $pdo->exec("VACUUM INTO {$quotedTarget}");
            unset($pdo);
        } catch (Throwable $e) {
            if (file_exists($targetPath)) {
                @unlink($targetPath);
            }

            throw new RuntimeException('VACUUM INTO SQLite gagal: '.$e->getMessage(), 0, $e);
        }

        if (! file_exists($targetPath) || filesize($targetPath) === 0) {
            @unlink($targetPath);
            throw new RuntimeException('Hasil backup SQLite kosong.');
        }
    }

    private function dumpMysql(string $connection, string $targetPath): void
    {
        $c = config("database.connections.{$connection}");
        $defaultsFile = tempnam(sys_get_temp_dir(), 'pintu_mycnf_');
        if ($defaultsFile === false) {
            throw new RuntimeException('Gagal membuat file konfigurasi sementara mysqldump.');
        }

        @chmod($defaultsFile, 0600);

        try {
            $escapedPassword = str_replace(['\\', '"'], ['\\\\', '\\"'], (string) ($c['password'] ?? ''));
            $cnfLines = [
                '[client]',
                'host='.(string) ($c['host'] ?? '127.0.0.1'),
                'port='.(string) ($c['port'] ?? '3306'),
                'user='.(string) ($c['username'] ?? ''),
                'password="'.$escapedPassword.'"',
            ];

            if (! empty($c['unix_socket'])) {
                $cnfLines[] = 'socket='.(string) $c['unix_socket'];
            }

            file_put_contents($defaultsFile, implode("\n", $cnfLines)."\n");

            $cmd = sprintf(
                'mysqldump --defaults-extra-file=%s --single-transaction --quick --routines --result-file=%s %s 2>&1',
                escapeshellarg($defaultsFile),
                escapeshellarg($targetPath),
                escapeshellarg((string) ($c['database'] ?? ''))
            );

            $out = [];
            $code = 0;
            exec($cmd, $out, $code);

            if ($code !== 0 || ! file_exists($targetPath) || filesize($targetPath) === 0) {
                if (file_exists($targetPath)) {
                    @unlink($targetPath);
                }

                $stderrSummary = trim(implode("\n", array_slice($out, 0, 5)));
                throw new RuntimeException('mysqldump gagal (exit '.$code.')'.($stderrSummary !== '' ? ': '.$stderrSummary : ''));
            }
        } finally {
            if (file_exists($defaultsFile)) {
                @unlink($defaultsFile);
            }
        }
    }
}
