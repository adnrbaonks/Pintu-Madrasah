<?php

namespace App\Http\Controllers;

use App\Jobs\RunEmisGtkSyncJob;
use App\Models\EmisGtkStaging;
use App\Models\IntegrationToken;
use App\Models\Setting;
use App\Services\EmisPiiSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class EmisGtkController extends Controller
{
    private const SYNC_CACHE_KEY = 'emis_gtk_sync_status';

    /**
     * Halaman integrasi EMIS GTK.
     */
    public function index(Request $request, EmisPiiSanitizer $pii): Response
    {
        $lastSync = Setting::get('emis_gtk_last_sync');
        $stagings = EmisGtkStaging::orderBy('full_name_with_titles')
            ->paginate(100)
            ->through(function (EmisGtkStaging $row) use ($pii): array {
                $payload = collect($row->toArray())->except(['raw_data'])->all();

                return $pii->sanitize($payload, EmisPiiSanitizer::LEVEL_OPERATOR);
            });
        $hasSsoToken = filled(Setting::get('emis_sso_token'));

        $summary = [
            'total' => EmisGtkStaging::count(),
            'pending' => EmisGtkStaging::where('status', 'pending')->count(),
            'sertifikasi' => EmisGtkStaging::where('is_sertifikasi', true)->count(),
            'aktif' => EmisGtkStaging::where('k_aktif', true)->count(),
            'last_sync' => $lastSync,
            'has_sso' => $hasSsoToken,
        ];

        $tokens = $request->user()?->can('sync_emis')
            ? IntegrationToken::where('purpose', IntegrationToken::PURPOSE_EMIS_GTK)
                ->orderByDesc('created_at')
                ->get()
                ->append('masked_token')
            : [];

        return Inertia::render('Emis/Gtk', [
            'stagings' => $stagings,
            'summary' => $summary,
            'integrationTokens' => $tokens,
            'canSyncEmis' => (bool) $request->user()?->can('sync_emis'),
        ]);
    }

    /**
     * Mulai sinkronisasi EMIS GTK secara otomatis via SSO token.
     * Dijadikan background job agar tidak timeout.
     */
    public function sync(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('sync_emis'), 403, 'Anda tidak memiliki izin menjalankan sinkronisasi EMIS.');

        // Cek apakah sudah ada sync berjalan
        if (Cache::has(self::SYNC_CACHE_KEY.'.running')) {
            return response()->json([
                'success' => false,
                'message' => 'Sinkronisasi sedang berjalan. Harap tunggu...',
            ], 409);
        }

        Cache::put(self::SYNC_CACHE_KEY.'.running', true, 300); // 5 menit timeout
        Cache::put(self::SYNC_CACHE_KEY.'.started_at', now()->toDateTimeString(), 300);
        Cache::put(self::SYNC_CACHE_KEY.'.progress', 'Memulai koneksi ke EMIS GTK...', 300);

        // Dispatch ke background queue
        RunEmisGtkSyncJob::dispatch();

        return response()->json([
            'success' => true,
            'message' => 'Sinkronisasi dimulai di background. Pantau statusnya di bawah.',
        ]);
    }

    /**
     * Polling status sync (SSE-like via JSON polling dari frontend).
     */
    public function syncStatus(): JsonResponse
    {
        return response()->json([
            'running' => Cache::has(self::SYNC_CACHE_KEY.'.running'),
            'started_at' => Cache::get(self::SYNC_CACHE_KEY.'.started_at'),
            'progress' => Cache::get(self::SYNC_CACHE_KEY.'.progress', '—'),
            'result' => Cache::get(self::SYNC_CACHE_KEY.'.result'),
        ]);
    }
}
