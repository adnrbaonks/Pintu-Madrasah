# WP0.5.14.3 — Final Technical Review (PR #13 & PR #14)

**Repository:** `adnrbaonks/Pintu-Madrasah`
**Tanggal review:** 3 Desember 2026
**Mode:** REVIEW ONLY — tidak ada perubahan kode, commit, push, merge, auto-merge, atau perubahan state PR.
**Cakupan:** PR #13 (WP0.5.14.3.2 Integrity & Reconciliation Timeout) dan PR #14 (WP0.5.14.3.3 Recovery Scheduler & Lookup Pagination).

---

## A. Executive Summary

| PR | Isi | Verdict |
|---|---|---|
| #13 | Metadata conflict fail-closed, rekonsiliasi pasca-timeout, lock TTL selaras job timeout | **APPROVE** |
| #14 | Recovery cursor/cooldown/retry, observability, lookup pagination | **REQUEST CHANGES** |

Kedua PR tidak menambah migrasi dan tidak mengubah signature publik `GoogleDriveService::uploadFile()`. Keduanya lolos CI 4/4 pada SHA yang direview. Lapisan keamanan inti (fail-closed lookup, `hash_equals`, fencing token, conditional commit, proteksi `uploaded`) terbukti ada di kode, bukan hanya di deskripsi PR.

Namun review menemukan **satu isu integritas data HIGH pada jalur re-upload** yang justru disentuh PR #14: dokumen yang di-upload ulang tetap menunjuk ke file Google Drive **versi lama**, karena idempotency key diturunkan dari ID baris dokumen yang dipakai ulang. Isu ini pre-existing, bukan regresi yang diperkenalkan PR #14, tetapi PR #14 menambah test yang memberi kesan jalur re-upload sudah aman, sehingga perlu dikoreksi sebelum dianggap selesai.

Temuan lain: scheduler recovery **tidak pernah melihat dokumen berstatus `failed`** (hanya `ai_completed`), sehingga bounded retry/cooldown tidak mencakup mode kegagalan upload yang paling umum. Ini membatasi efektivitas tujuan WP, meski bukan regresi.

Tidak ada temuan CRITICAL. Tidak ada credential/token/PII/isi dokumen di log.

---

## B. GitHub State (diverifikasi live, 3 Des 2026)

| Item | Nilai |
|---|---|
| `origin/main` | `a4bc764488abfea2a9a491443b66569dbebcf876` |
| PR #13 head | `62e48d367d84d404cad1add6dfd4fdaef9e2516e` |
| PR #13 state | OPEN, `CLEAN`, `MERGEABLE`, `reviewDecision` kosong, `autoMergeRequest: null` |
| PR #13 commits | 3 (`b0d42c4`, `45ea74e`, `62e48d3`) |
| PR #13 CI | run `46569577747` — 4/4 PASS |
| PR #14 head | `b7f5d8fee7bb7bde13db4585343c3d0614f927a6` |
| PR #14 state | OPEN, `CLEAN`, `MERGEABLE`, `reviewDecision` kosong, `autoMergeRequest: null` |
| PR #14 commits | 5 (`b0d42c4`, `45ea74e`, `62e48d3`, `dfc3b4a`, `b7f5d8f`) |
| PR #14 CI | run `46680657480` — 4/4 PASS |
| PR #14 review threads | 3 komentar Qodo (2026-12-01), ketiganya `isResolved: true` |

**Stack terverifikasi:** `main` adalah ancestor PR #13, dan PR #13 adalah ancestor PR #14. PR #14 memuat 3 commit PR #13. Artinya PR #14 **wajib** menunggu PR #13 merge, lalu di-rebase/retarget agar diff-nya hanya berisi WP0.5.14.3.3.

**Diff bersih:**

- PR #13 vs `main`: 7 file, +1383 / −33. Tanpa migrasi.
- PR #14 vs PR #13: 11 file, +1488 / −104. Tanpa migrasi.

---

## C. Findings

### C.1 HIGH — Re-upload dokumen tetap menunjuk file Drive versi lama

**Lokasi:**
`app/Http/Controllers/StudentDocumentController.php::upload()` (baris 50–62),
`app/Jobs/ProcessStudentDocumentJob.php::buildIdempotencyKey()`,
`app/Services/GoogleDriveService.php::uploadFileIdempotent()` (baris 398–407).

**Root cause:**
Idempotency key = `hash('sha256', "pintu:student_document:{rowId}")`, sedangkan re-upload memakai `StudentDocument::updateOrCreate(['student_id', 'document_type'], ...)` sehingga **baris dan ID dokumen tetap sama**. Key karenanya identik antar-submission.

Saat submission baru diproses:

1. Controller mengosongkan `gdrive_file_id`, `gdrive_view_url`, `ai_verification_result`, dan `upload_retries = 0`.
2. AI dijalankan ulang terhadap file baru, arsip lokal `archives/student_document/{id}.{ext}` ditimpa versi baru.
3. `uploadFileIdempotent()` melakukan pre-upload lookup dengan key yang sama.
4. File Drive **lama** ditemukan; `pintu_doc_id`/`pintu_doc_type` cocok karena ID baris tidak berubah.
5. Lookup mengembalikan `FOUND`, lalu `uploadFileIdempotent()` **mengembalikan file lama tanpa upload**.
6. Job menulis `gdrive_file_id` file lama dan menandai `uploaded`.

**Skenario pemicu:** siswa mengganti kartu keluarga/ijazah dengan versi perbaikan. Madrasah melihat status "terverifikasi" dan `file_size` baru, tetapi tautan Drive tetap dokumen lama.

**Dampak:** kehilangan versi dokumen baru secara senyap; ketidaksesuaian antara arsip lokal, hasil verifikasi AI, dan dokumen resmi di Drive. Untuk dokumen administrasi ini berpotensi menjadi temuan kepatuhan.

**Catatan penting:** perilaku ini **sudah ada di `main`** dan tidak diperkenalkan oleh PR #13/#14. Namun PR #14 (a) mengubah jalur ini dengan `upload_retries => 0` sehingga dokumen yang sebelumnya exhausted kembali masuk jalur re-upload, dan (b) menambah test `recovery_11` yang hanya memverifikasi counter/status, bukan penggantian konten. Test tersebut menutupi masalah, bukan membuktikannya.

**Rekomendasi (pekerjaan terpisah, bukan bagian review ini):**
- Turunkan idempotency key dari **identitas submission/versi**, bukan hanya ID baris (mis. `hash("pintu:student_document:{id}:{contentHash}")` atau kolom `submission_id`), sehingga re-upload menghasilkan file baru di Drive; atau
- Jika replacement memang tidak didukung, tolak re-upload untuk dokumen berstatus `uploaded` dan arahkan operator menghapus/merevisi via alur khusus.
- Tambahkan regression test: upload → re-upload dengan konten berbeda → pastikan `gdrive_file_id` berubah dan file lama tidak dipakai.

---

### C.2 MEDIUM — Recovery tidak pernah melihat dokumen berstatus `failed`

**Lokasi:** `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php` (query kandidat: `status = ai_completed`), `app/Jobs/UploadToGoogleDriveJob.php::failed()` (set status `failed`).

**Root cause:** `failed()` menulis status `failed`, sedangkan scheduler hanya memindai `ai_completed`. Setelah job benar-benar gagal (melewati `maxExceptions`/`retryUntil`), dokumen keluar dari cakupan recovery selamanya.

**Dampak:** bounded retry + cooldown hanya berlaku untuk kegagalan pra-dispatch (arsip hilang, exception dispatch). Kegagalan upload yang sebenarnya — mode kegagalan dominan — tidak pernah dihitung `upload_retries` oleh command dan tidak pernah muncul di `needs_operator`. Operator hanya melihat `failed` bila memantau status dokumen langsung.

**Rekomendasi:** sertakan dokumen `failed` (dengan `gdrive_file_id` null dan `upload_retries` < batas) sebagai kandidat recovery, **atau** minimal hitung dan laporkan `failed_orphans` + ID-nya pada ringkasan log.

---

### C.3 MEDIUM — Dispatch sebelum klaim kondisional dapat menggandakan job

**Lokasi:** `RecoverStuckStudentDocumentsCommand::handle()` — `UploadToGoogleDriveJob::dispatch(...)` dipanggil **sebelum** `update ... where status = ai_completed and gdrive_file_id is null`.

**Root cause:** dua proses command (mis. `--batch` manual bersamaan, atau dua host dengan cache non-shared) dapat membaca kursor yang sama dan sama-sama men-dispatch. Hanya satu update yang berhasil, tetapi dua job sudah masuk queue.

**Dampak:** bukan duplikasi file (job punya lock + `isAlreadyUploaded` + fence), tetapi pemborosan queue, latensi, dan potensi dua upload paralel pada jendela balapan. `withoutOverlapping(10)` di scheduler memitigasi hanya bila cache store bersifat shared/atomik.

**Rekomendasi:** klaim kondisional lebih dulu, dispatch hanya jika `update` mengembalikan >0; atau dispatch di dalam `afterCommit` dengan pengecekan ulang.

---

### C.4 LOW — Semantik `upload_retries` tercampur

**Lokasi:** `UploadToGoogleDriveJob::handle()` baris 117 (`incrementRetries` pada setiap claim, termasuk yang akhirnya sukses) vs `RecoverStuckStudentDocumentsCommand::recordRecoveryFailure()` (increment saat arsip hilang/exception).

**Dampak:** `recovery_max_attempts` tidak benar-benar berarti "kegagalan recovery"; counter juga naik untuk percobaan upload yang berhasil. Saat ini tidak berbahaya karena dokumen sukses menjadi `uploaded` dan keluar dari query, tetapi membingungkan saat audit dan dapat memicu exhausted prematur bila status berubah-ubah.

**Rekomendasi:** dokumentasikan sebagai "attempt counter" atau pisahkan counter kegagalan recovery.

---

### C.5 LOW — `reconciliation_inconclusive` tidak selalu menjadi reason akhir

**Lokasi:** `GoogleDriveService::reconcileAfterUploadFailure()` baris 553–556.

**Perilaku:** bila hasil terakhir adalah error transien selain timeout (`http_500`, `http_429`, `network_error`), exception tersebut yang dilempar, bukan `reconciliation_inconclusive`. Keduanya transien dan tetap di-retry queue, jadi aman secara perilaku, tetapi menyimpang dari narasi dokumen bahwa hasil akhir rekonsiliasi selalu `reconciliation_inconclusive`.

**Rekomendasi:** perjelas dokumentasi atau normalisasi reason.

---

### C.6 LOW — Test concurrency tidak benar-benar paralel

**Lokasi:** `tests/Feature/Wp051433GdriveRecoveryPaginationTest.php::test_recovery_10_*`.

**Perilaku:** invokasi command dijalankan berurutan, bukan dua proses bersamaan. Klaim "idempoten saat dijalankan bersamaan" belum dibuktikan; yang dibuktikan adalah idempotensi sekuensial. Demikian pula wrap-around kursor hanya teruji secara implisit, dan tidak ada test restart cache/Redis di tengah recovery.

---

### C.7 LOW — Pagination belum diuji melampaui 10 halaman

Batas `lookup_max_pages` diuji dengan nilai kecil (fail-closed benar), tetapi tidak ada skenario 10+ halaman/1.000+ kandidat, halaman terakhir kosong dengan token valid, maupun 401/403 pada halaman kedua.

---

### C.8 LOW — `GOOGLE_DRIVE_LOCK_STORE` tidak ada di `.env.example`

`.env.example` menambahkan 6 key recovery/lookup, tetapi tidak `GOOGLE_DRIVE_LOCK_STORE`. Default-nya adalah cache default; bila cache default bukan Redis/database yang shared, lock dan cursor tidak atomik lintas worker. `docs/DEPLOYMENT.md` sudah menyebutkannya, tetapi contoh env sebaiknya eksplisit.

---

### C.9 INFORMATIONAL — Metadata legacy kini fail-closed permanen

`classifyMetadataIntegrity()` selalu mewajibkan `pintu_doc_type` dan `pintu_doc_id` (bahkan pada `findFileByIdempotencyKey()` tanpa expected metadata). File lama tanpa metadata identitas akan menghasilkan `metadata_incomplete` non-transient dan memblokir upload. Ini sesuai kebijakan fail-closed dan sudah didokumentasikan, tetapi butuh prosedur rekonsiliasi metadata sebelum rollout pada data lama.

### C.10 INFORMATIONAL — Exception message masuk log

`classifyDriveException()` mencatat `$e->getMessage()` mentah. Tidak ditemukan credential/token, tetapi message HTTP dapat memuat URL/parameter. Risiko rendah; pertimbangkan redaksi bila log diekspor ke pihak ketiga.

---

## D. Test Coverage

### D.1 Yang benar-benar dijalankan pada review ini (lokal, SQLite, berurutan)

| Suite / Gate | Hasil |
|---|---|
| 7 suite Google Drive (`Wp051433`, `Wp051432`, `Wp051431`, `Wp05143`, `Wp05142`, `Wp05141`, `GoogleDriveUploadTest`) | **87 test, 87 pass, 0 fail, 0 skip, 633 assertion** (±53 s) |
| `Wp05143GdriveConcurrencyRecoveryTest` terisolasi (Redis aktif) | **8 pass, 56 assertion** (±32 s) |
| Full PHPUnit SQLite | **315 test, 314 pass, 0 fail, 1 skip, 3.003 assertion** (±250 s) |
| Laravel Pint `--test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | **PASS** (recovery tiap 5 menit, `withoutOverlapping`) |

Skip pada full suite adalah `EmisReconciliationBenchmarkTest` yang opt-in via `EMIS_BENCH_SIZES` — bukan kegagalan.

**Catatan metodologi:** satu run terisolasi `Wp05143` sempat gagal karena dijalankan **bersamaan** dengan full suite pada database uji yang sama. Setelah dijalankan berurutan, hasilnya 8/8 PASS. Kegagalan tersebut adalah kontaminasi database antar-proses, bukan cacat kode. Semua angka di atas berasal dari run berurutan.

### D.2 Yang tidak dijalankan ulang pada review ini

MySQL 8 full suite, Redis Queue/Outbox (`QUEUE_CONNECTION=redis`), `migrate:fresh --seed`, `npm run build`, dan `l5-swagger:generate` **tidak dijalankan ulang**. Sebagai gantinya, bukti CI kedua PR dipakai: PR #13 run `46569577747` dan PR #14 run `46680657480`, keduanya 4/4 PASS (termasuk job MySQL 8 + Redis dan build frontend).

### D.3 Kesenjangan cakupan test

| Area | Gap |
|---|---|
| Recovery | tidak ada proses command paralel nyata; tidak ada restart cache/Redis; wrap-around kursor tidak eksplisit; dokumen `failed` tidak diuji (memang tidak didukung); re-upload dokumen yang sudah `uploaded` tidak diuji |
| Re-upload | tidak ada test penggantian konten/`gdrive_file_id` (lihat C.1) |
| Pagination | tidak ada >10 halaman, halaman terakhir kosong, 401/403 halaman kedua, deadline tepat di batas |
| PR #13 | tidak ada assertion bahwa konfigurasi timeout client dipulihkan pada jalur exception (hanya jalur sukses) |

---

## E. Merge Recommendation

### PR #13 — **APPROVE**

- Metadata conflict/incomplete terbukti `LOOKUP_ERROR` non-transient dan tidak pernah `NOT_FOUND`.
- Rekonsiliasi memakai deadline monotonic, clamp timeout per attempt, dan tidak pernah upload ulang dalam pemanggilan yang sama.
- `withScopedHttpTimeout()` memulihkan client di `finally`.
- Lock TTL formula `max(240, 120+15+60, 210+30) = 240` konsisten dengan job timeout.
- Tidak ada migrasi, tidak ada perubahan signature publik.
- Temuan hanya LOW/INFORMATIONAL (C.5, C.9, C.10).

### PR #14 — **REQUEST CHANGES**

Bukan karena regresi, tetapi karena:

1. **C.1 HIGH** — jalur re-upload yang disentuh PR ini tetap menyimpan versi lama sebagai dokumen resmi, dan test baru tidak mendeteksinya. Minimal: dokumentasikan batasan ini secara eksplisit di audit + `BACKLOG.md`, dan buka item follow-up dengan test yang mengunci perilaku; idealnya perbaiki idempotency key per submission.
2. **C.2 MEDIUM** — nyatakan bahwa recovery hanya mencakup `ai_completed`, atau tambahkan pelaporan dokumen `failed`.
3. **C.3 MEDIUM** — klaim dulu, baru dispatch.

**Ketergantungan:** PR #14 **tidak boleh** digabung sebelum PR #13. Setelah #13 merge, rebase #14 ke `main` agar 3 commit milik #13 hilang dari diff dan `mergeStateStatus` mencerminkan perubahan sebenarnya.

---

## F. Deployment Readiness

### Staging

1. Tidak ada migrasi; cukup deploy kode.
2. Set env: `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `GOOGLE_DRIVE_LOCK_STORE=redis`, `GOOGLE_DRIVE_LOCK_TTL=240`, serta 6 key recovery/lookup baru.
3. Pastikan worker `--queue=default,emis` berjalan dan `schedule:run` aktif tiap menit.
4. Jalankan `php artisan documents:recover-stuck-gdrive --batch=10` manual dan periksa ringkasan log.
5. Uji satu re-upload dokumen **yang belum pernah** di-upload, dan (setelah C.1 diperbaiki) satu re-upload dokumen yang sudah ada.

### Production

- Monitoring wajib: `needs_operator`, `newly_exhausted`, `missing_archive`, `failed`, `pagination_limit_exceeded`, `lookup_deadline_exceeded`, `reconciliation_inconclusive`.
- Alert bila `needs_operator` bertambah atau `pagination_limit_exceeded` muncul (indikasi volume/metadata tidak normal).
- Jangan menaikkan `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` tanpa menaikkan job timeout dan lock TTL dengan margin ≥ 30–60 detik.
- Kombinasi default sudah aman: `60 + 120 + 15 = 195s < 210s (job) < 240s (lock) < 1300s (retry_after)`.

### Rollback

- Revert commit; tidak ada rollback skema.
- Key cache (`gdrive_recovery_cursor`, cooldown, fence) boleh dibiarkan; TTL 30 hari dan tidak memengaruhi kode lama.
- Job yang sudah di-queue tetap kompatibel (payload tidak berubah).
- Tidak ada file Drive yang dihapus oleh patch ini, sehingga rollback tidak meninggalkan data yatim baru.

---

## Ringkasan Temuan

| ID | Severity | Ringkas | Status |
|---|---|---|---|
| C.1 | HIGH | Re-upload menyimpan file Drive lama | Perlu keputusan/follow-up |
| C.2 | MEDIUM | Dokumen `failed` tak pernah di-recover | Perlu diperbaiki/didokumentasikan |
| C.3 | MEDIUM | Dispatch sebelum klaim kondisional | Perlu diperbaiki |
| C.4 | LOW | Semantik `upload_retries` tercampur | Dokumentasi |
| C.5 | LOW | Reason akhir rekonsiliasi tidak selalu `inconclusive` | Dokumentasi |
| C.6 | LOW | Test concurrency tidak paralel | Test gap |
| C.7 | LOW | Pagination >10 halaman tidak diuji | Test gap |
| C.8 | LOW | `GOOGLE_DRIVE_LOCK_STORE` tidak di `.env.example` | Dokumentasi |
| C.9 | INFO | Metadata legacy fail-closed permanen | Operasional |
| C.10 | INFO | Exception message di log | Hardening |
