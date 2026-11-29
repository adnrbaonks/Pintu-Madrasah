<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Letter;
use App\Models\Staff;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Global search API for Command Palette (Ctrl+K).
 */
class SearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $q = trim((string) $request->get('q', ''));
        $user = $request->user();

        if (mb_strlen($q) < 2 || ! $user) {
            return response()->json(['results' => []]);
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
        $like = "%{$escaped}%";
        $results = [];

        // ── Siswa ──────────────────────────────────────────────────────
        if ($user->can('view_students')) {
            Student::where('status', 'active')
                ->where(fn ($query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("nisn LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("nis_local LIKE ? ESCAPE '!'", [$like])
                )
                ->select('id', 'name', 'nisn', 'status')
                ->limit(6)
                ->get()
                ->each(function ($s) use (&$results) {
                    $results[] = [
                        'type' => 'siswa',
                        'label' => $s->name,
                        'subtitle' => 'NISN: '.($s->nisn ?? '—'),
                        'href' => "/students/{$s->id}",
                        'icon' => 'student',
                    ];
                });
        }

        // ── GTK ────────────────────────────────────────────────────────
        if ($user->can('view_staff')) {
            Staff::where('is_active', true)
                ->where(fn ($query) => $query->whereRaw("full_name_with_titles LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("nip LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("nuptk LIKE ? ESCAPE '!'", [$like])
                )
                ->select('id', 'full_name_with_titles', 'nip', 'employment_status')
                ->limit(4)
                ->get()
                ->each(function ($g) use (&$results) {
                    $results[] = [
                        'type' => 'gtk',
                        'label' => $g->full_name_with_titles,
                        'subtitle' => strtoupper($g->employment_status ?? 'GTK').($g->nip ? ' | NIP: '.$g->nip : ''),
                        'href' => '/gtk?search='.urlencode((string) ($g->nip ?? $g->full_name_with_titles)),
                        'icon' => 'gtk',
                    ];
                });
        }

        // ── Surat ──────────────────────────────────────────────────────
        if ($user->can('view_letters')) {
            Letter::where(fn ($query) => $query->whereRaw("subject LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("number LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("from_to LIKE ? ESCAPE '!'", [$like])
            )
                ->select('id', 'type', 'number', 'subject', 'letter_date')
                ->limit(3)
                ->get()
                ->each(function ($l) use (&$results) {
                    $results[] = [
                        'type' => 'surat',
                        'label' => $l->subject,
                        'subtitle' => 'Surat '.ucfirst($l->type).' | '.$l->number,
                        'href' => "/persuratan/{$l->id}",
                        'icon' => 'letter',
                    ];
                });
        }

        // ── Menu / Halaman (Static) ─────────────────────────────────────
        $menuItems = [
            ['label' => 'Dashboard', 'href' => '/', 'keywords' => 'dashboard beranda home', 'permission' => null],
            ['label' => 'Master Data Siswa', 'href' => '/students', 'keywords' => 'siswa murid data', 'permission' => 'view_students'],
            ['label' => 'PPDB - Pendaftaran Baru', 'href' => '/ppdb/registrations', 'keywords' => 'ppdb pendaftaran daftar baru', 'permission' => 'view_ppdb'],
            ['label' => 'Penempatan Rombel', 'href' => '/rombel', 'keywords' => 'rombel kelas penempatan', 'permission' => 'view_rombels'],
            ['label' => 'Master Data GTK', 'href' => '/gtk', 'keywords' => 'gtk guru tenaga kependidikan', 'permission' => 'view_staff'],
            ['label' => 'Sync EMIS GTK', 'href' => '/emis/gtk', 'keywords' => 'emis gtk sync sinkronisasi', 'permission' => 'view_emis'],
            ['label' => 'Sync EMIS Siswa', 'href' => '/emis/siswa', 'keywords' => 'emis siswa sync', 'permission' => 'view_emis'],
            ['label' => 'Leger Nilai', 'href' => '/kelas/leger', 'keywords' => 'leger nilai rapor rekap', 'permission' => 'view_grades'],
            ['label' => 'Persuratan', 'href' => '/persuratan', 'keywords' => 'surat persuratan agenda', 'permission' => 'view_letters'],
            ['label' => 'Statistik Demografi', 'href' => '/statistik/demografi', 'keywords' => 'statistik demografi data', 'permission' => 'view_statistics'],
            ['label' => 'Validasi TPG', 'href' => '/gtk/tpg', 'keywords' => 'tpg sertifikasi tunjangan', 'permission' => 'view_staff'],
            ['label' => 'Kenaikan Kelas', 'href' => '/siswa/kenaikan-kelas', 'keywords' => 'promosi naik kelas', 'permission' => 'manage_promotions'],
            ['label' => 'Mutasi Siswa', 'href' => '/siswa/mutasi', 'keywords' => 'mutasi pindah siswa', 'permission' => 'view_mutations'],
            ['label' => 'BK & Kedisiplinan', 'href' => '/bk', 'keywords' => 'bk kedisiplinan pelanggaran karakter', 'permission' => 'view_bk'],
            ['label' => 'API Clients', 'href' => '/api-clients', 'keywords' => 'api key sipsmad gateway', 'permission' => 'manage_api_clients'],
            ['label' => 'Webhooks', 'href' => '/webhooks', 'keywords' => 'webhook event langganan', 'permission' => 'manage_webhooks'],
            ['label' => 'Cetak Biodata', 'href' => '/cetak-format', 'keywords' => 'cetak print biodata', 'permission' => 'print_documents'],
            ['label' => 'Manajemen Pengguna', 'href' => '/users', 'keywords' => 'users pengguna admin', 'permission' => 'manage_users'],
            ['label' => 'Pengaturan Madrasah', 'href' => '/pengaturan', 'keywords' => 'pengaturan setting konfigurasi', 'permission' => 'manage_settings'],
            ['label' => 'Profil Saya', 'href' => '/profile', 'keywords' => 'profil akun password', 'permission' => null],
            ['label' => 'Audit Log', 'href' => '/audit-logs', 'keywords' => 'audit log aktivitas', 'permission' => 'view_audit_logs'],
        ];

        $qLower = mb_strtolower($q);
        foreach ($menuItems as $item) {
            if ($item['permission'] !== null && ! $user->can($item['permission'])) {
                continue;
            }

            if (str_contains(mb_strtolower($item['label']), $qLower) || str_contains($item['keywords'], $qLower)) {
                $results[] = [
                    'type' => 'menu',
                    'label' => $item['label'],
                    'subtitle' => $item['href'],
                    'href' => $item['href'],
                    'icon' => 'menu',
                ];
            }
        }

        return response()->json(['results' => array_slice($results, 0, 15)]);
    }
}
