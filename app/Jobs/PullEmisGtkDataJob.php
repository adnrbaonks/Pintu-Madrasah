<?php

namespace App\Jobs;

use App\Models\EmisGtkStaging;
use App\Services\EmisImportSessionService;
use App\Services\EmisService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PullEmisGtkDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;

    public int $tries = 3;

    public function handle(EmisService $emisService): void
    {
        Log::info('[EMIS GTK] Memulai penarikan data GTK dari EMIS...');

        Cache::put('emis_gtk:pull:progress', ['progress' => 0, 'status' => 'Mulai menarik data...'], now()->addHours(2));

        try {
            $page = 1;
            $perPage = 50;
            $totalFetched = 0;
            $lockSeconds = max(60, (int) config('data_ownership.emis_import.staging_lock_seconds', 600));
            $waitSeconds = max(1, (int) config('data_ownership.emis_import.staging_lock_wait_seconds', 10));

            do {
                if (Cache::pull('emis_gtk:sync:cancel')) {
                    Cache::put('emis_gtk:pull:progress', [
                        'progress' => 100,
                        'status' => 'Penarikan data GTK dibatalkan oleh operator.',
                    ], now()->addMinutes(30));

                    return;
                }

                $response = $emisService->fetchGtkList($page, $perPage);
                $results = $response['results'];
                $lastPage = $response['last_page'];
                $total = $response['total'];

                Cache::lock(EmisImportSessionService::STAGING_MUTATION_LOCK_KEY, $lockSeconds)
                    ->block($waitSeconds, function () use ($emisService, $results, &$totalFetched): void {
                        foreach ($results as $gtkData) {
                            $parsed = $emisService->parseEmisGtkRaw($gtkData);
                            $uuid = $parsed['emis_gtk_id'] ?? null;

                            if (filled($uuid)) {
                                $isCommitted = EmisGtkStaging::query()
                                    ->where('emis_gtk_id', $uuid)
                                    ->where('status', 'committed')
                                    ->exists();

                                if ($isCommitted) {
                                    continue;
                                }

                                $existing = EmisGtkStaging::query()
                                    ->where('emis_gtk_id', $uuid)
                                    ->where('status', '!=', 'committed')
                                    ->first();

                                if ($existing !== null) {
                                    $existing->update($parsed + ['status' => 'pending']);
                                } else {
                                    EmisGtkStaging::create($parsed + ['status' => 'pending']);
                                }
                            } else {
                                EmisGtkStaging::create($parsed + ['status' => 'pending']);
                            }

                            $totalFetched++;
                        }
                    });

                $progress = $total > 0 ? min(100, round(($totalFetched / $total) * 100)) : 100;
                Cache::put('emis_gtk:pull:progress', [
                    'progress' => $progress,
                    'status' => "Menarik data halaman $page dari $lastPage...",
                ], now()->addHours(2));

                $page++;
            } while ($page <= $lastPage);

            Cache::put('emis_gtk:pull:progress', [
                'progress' => 100,
                'status' => "Selesai! $totalFetched data GTK berhasil ditarik ke staging.",
            ], now()->addHours(2));

            Log::info("[EMIS GTK] Penarikan selesai. Total: $totalFetched");

        } catch (LockTimeoutException) {
            Log::warning('[EMIS GTK] Lock mutasi staging sedang sibuk; menunda ulang PullEmisGtkDataJob.');
            Cache::put('emis_gtk:pull:progress', [
                'progress' => 0,
                'status' => 'Menunggu sinkronisasi GTK lain selesai...',
            ], now()->addMinutes(30));
            $this->release(30);

            return;
        } catch (\Throwable $e) {
            $safeReason = app(EmisImportSessionService::class)->sanitizeFailureReason($e);
            Log::error('[EMIS GTK] Error PullEmisGtkDataJob', [
                'exception' => $e::class,
                'reason' => $safeReason,
            ]);
            Cache::put('emis_gtk:pull:progress', [
                'progress' => 100,
                'status' => 'Gagal: '.$safeReason,
                'error' => true,
            ], now()->addHours(2));
        }
    }
}
