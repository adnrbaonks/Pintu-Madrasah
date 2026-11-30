<?php

namespace App\Console\Commands;

use App\Services\GoogleDriveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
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
            $rawPassword = (string) config("database.connections.{$connection}.password", '');
            $safeError = $this->redactSecret($e->getMessage(), $rawPassword);

            Log::error('[BACKUP] Pembuatan dump database gagal', [
                'driver' => $driver,
                'error' => $safeError,
            ]);
            $this->error('Backup gagal: '.$safeError);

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
        $c = config("database.connections.{$connection}", []);
        $rawPassword = (string) ($c['password'] ?? '');
        $defaultsFile = tempnam(sys_get_temp_dir(), 'pintu_mycnf_');
        if ($defaultsFile === false) {
            throw new RuntimeException('Gagal membuat file konfigurasi sementara mysqldump.');
        }

        @chmod($defaultsFile, 0600);

        try {
            $sanitizedPassword = str_replace(["\r", "\n"], '', $rawPassword);
            $escapedPassword = str_replace(['\\', '"'], ['\\\\', '\\"'], $sanitizedPassword);
            $cnfLines = [
                '[client]',
                'host='.str_replace(["\r", "\n"], '', (string) ($c['host'] ?? '127.0.0.1')),
                'port='.str_replace(["\r", "\n"], '', (string) ($c['port'] ?? '3306')),
                'user='.str_replace(["\r", "\n"], '', (string) ($c['username'] ?? '')),
                'password="'.$escapedPassword.'"',
            ];

            if (! empty($c['unix_socket'])) {
                $cnfLines[] = 'socket='.str_replace(["\r", "\n"], '', (string) $c['unix_socket']);
            }

            if (file_put_contents($defaultsFile, implode("\n", $cnfLines)."\n") === false) {
                throw new RuntimeException('Gagal menulis file konfigurasi sementara mysqldump.');
            }

            $binary = (string) config('database.backup.mysqldump_binary', 'mysqldump');
            $command = [
                $binary,
                '--defaults-extra-file='.$defaultsFile,
                '--single-transaction',
                '--quick',
                '--routines',
                '--triggers',
                '--result-file='.$targetPath,
                (string) ($c['database'] ?? ''),
            ];

            $process = $this->createMysqlDumpProcess($command);
            $process->run();

            if (! $process->isSuccessful() || ! file_exists($targetPath) || filesize($targetPath) === 0) {
                if (file_exists($targetPath)) {
                    @unlink($targetPath);
                }

                $diagnostic = trim($process->getErrorOutput());
                if ($diagnostic === '') {
                    $diagnostic = trim($process->getOutput());
                }

                $diagnosticLines = $diagnostic !== ''
                    ? array_slice(preg_split('/\r\n|\r|\n/', $diagnostic) ?: [], 0, 5)
                    : [];
                $stderrSummary = $this->redactSecret(trim(implode("\n", $diagnosticLines)), $rawPassword);

                if ($process->isSuccessful()) {
                    throw new RuntimeException('Hasil backup MySQL kosong.');
                }

                $exitCode = $process->getExitCode() ?? 1;
                throw new RuntimeException('mysqldump gagal (exit '.$exitCode.')'.($stderrSummary !== '' ? ': '.$stderrSummary : ''));
            }
        } catch (Throwable $e) {
            if (file_exists($targetPath)) {
                @unlink($targetPath);
            }

            if ($e instanceof RuntimeException) {
                throw $e;
            }

            throw new RuntimeException(
                'Eksekusi mysqldump gagal: '.$this->redactSecret($e->getMessage(), $rawPassword),
                0,
                $e
            );
        } finally {
            if (file_exists($defaultsFile)) {
                @unlink($defaultsFile);
            }
        }
    }

    /**
     * @param  array<int, string>  $command
     */
    protected function createMysqlDumpProcess(array $command): Process
    {
        $process = new Process($command);
        $process->setTimeout(600);

        return $process;
    }

    private function redactSecret(string $message, string $secret): string
    {
        if ($secret === '') {
            return $message;
        }

        return str_replace($secret, '[REDACTED]', $message);
    }
}
