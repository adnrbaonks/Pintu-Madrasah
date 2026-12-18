# WP0.5.14.3.4 — Google Drive Re-upload Integrity & Recovery Concurrency Hardening

**Repository:** `adnrbaonks/Pintu-Madrasah`
**Tanggal:** 3 Desember 2026
**Branch:** `fix/wp0-5-14-3-4-remediation` (rebase langsung di atas `main` setelah PR #13 & PR #14 di-merge)
**Acuan audit:** `docs/audits/WP0.5.14.3-FINAL-REVIEW.md`

---

## A. Executive Summary

Remediasi menutup seluruh temuan audit PR #14 (C.1–C.8) dan mendokumentasikan C.9–C.10.

Perubahan utama:

1. **C.1 (HIGH)** — Dokumen kini memiliki `upload_version`. Re-upload menaikkan versi dan menghasilkan idempotency key baru (`...:v{n}`), sehingga file Drive versi lama tidak lagi dianggap sebagai hasil upload yang sama. Versi 1 tetap memakai key legacy agar file existing tidak yatim. File Drive lama **tidak dihapus**; pointer-nya disimpan di `previous_gdrive_file_id`/`previous_gdrive_view_url` + `superseded_at`.
2. **C.2 (MEDIUM)** — Kegagalan kini diklasifikasikan (`failure_stage`, `failure_reason`). Recovery hanya mengambil `failed` dengan stage `drive` dan reason `drive_transient`; kegagalan permanen, validasi, AI, dan arsip hilang tidak diproses berulang tetapi muncul sebagai `needs_operator`.
3. **C.3 (MEDIUM)** — Scheduler melakukan klaim kondisional (compare-and-set) **sebelum** dispatch. Dispatch gagal mengembalikan state klaim tanpa menaikkan counter; `pending` basi di-reap untuk memulihkan klaim yang tertinggal.
4. **C.4 (LOW)** — `upload_retries` tetap berarti percobaan upload (claim job); counter baru `recovery_attempts` hanya mencatat kegagalan pra-dispatch. Exhaustion mempertimbangkan keduanya.
5. **C.5 (LOW)** — Reason spesifik (`http_500`, `http_429`, `network_error`) tetap dipertahankan; `reconciliation_inconclusive` hanya dipakai bila hasil benar-benar tidak konklusif. Keputusan didokumentasikan dan diuji.
6. **C.6** — Ditambahkan uji CAS dua dispatcher, uji klaim gagal, dispatch failure, claim expiry, dan dua kandidat paralel. Keterbatasan uji paralel nyata didokumentasikan.
7. **C.7** — Pagination diuji 11 halaman, cap 20 halaman, dan deadline di tengah pagination.
8. **C.8** — `GOOGLE_DRIVE_LOCK_STORE` dan `GOOGLE_DRIVE_LOCK_TTL` ditambahkan ke `.env.example` dan `.env.staging.example` dengan komentar.
9. **C.9–C.10** — Prosedur legacy metadata didokumentasikan; pesan exception diredaksi sebelum masuk log/exception message.

Tidak ada data lama yang dihapus. Tidak ada perubahan signature publik yang breaking (parameter `$version` pada `buildIdempotencyKey()` bersifat opsional). Tidak ada upload ke Google Drive produksi dalam pengujian.

---

## B. GitHub State

| Item | Nilai |
|---|---|
| `origin/main` (final) | `da310109e5989a652d8365e670e67d1ea399a9ae` |
| PR #13 | **MERGED** — squash commit `f834eb99b327c5e74fee1493205196bd39a5118e` (2026-12-03T04:57:49Z) |
| PR #14 | **MERGED** — squash commit `da310109e5989a652d8365e670e67d1ea399a9ae` (2026-12-03T05:03:36Z) |
| PR #15 | OPEN (DRAFT), base `main`, head hasil rebase `6020c8bfad3ab08870a33f544cae568d0898fd5e` |
| Branch remediasi | `fix/wp0-5-14-3-4-remediation`, 3 commit di atas `main` |

Integrasi dilakukan berurutan: PR #13 di-squash ke `main`, PR #14 di-rebase ke `main` baru (hanya 2 commit PR #14 yang diputar ulang, 3 commit PR #13 tidak terduplikasi) lalu di-squash, dan PR #15 di-rebase dengan `rebase --onto origin/main b7f5d8f` sehingga hanya 3 commit remediation yang tersisa. Diff PR #15 terhadap `main` kini berisi 16 file (+2038/−74) tanpa duplikasi perubahan PR #13/#14.

---

## C. Findings Resolution Matrix

| Audit ID | Severity | Status | Bukti |
|---|---|---|---|
| C.1 | HIGH | **FIXED** | `StudentDocument::currentUploadVersion()`, `GoogleDriveService::buildIdempotencyKey(..., $version)`, `StudentDocumentController::upload()` (transaksi + version bump), migration `2026_12_03_000001_*`. Test: `test_c1_01`–`test_c1_10` (`Wp051434GdriveRemediationTest`). |
| C.2 | MEDIUM | **FIXED** | `failure_stage`/`failure_reason`, `StudentDocument::isRecoverableUploadFailure()`, `UploadToGoogleDriveJob::classifyFailure()/markFailure()`, `RecoverStuckStudentDocumentsCommand::fetchCandidates()`. Test: `test_c2_01`–`test_c2_09`. |
| C.3 | MEDIUM | **FIXED** | `claimForDispatch()` (CAS), `revertClaim()`, pending reaper, dispatch lock dipertahankan. Test: `test_c3_01`–`test_c3_05`. |
| C.4 | LOW | **FIXED** | `recovery_attempts` terpisah; `recordRecoveryFailure()` menaikkan counter ini, `upload_retries` tetap di job. Test: `test_c4_01`, `test_c4_02`, plus `test_recovery_01/02/03/08/09` yang diperbarui. |
| C.5 | LOW | **FIXED** | Reason spesifik dipertahankan; hanya hasil tanpa error definitif yang menjadi `reconciliation_inconclusive`. Test: `test_c5_01`, `test_c5_02`, dan `test_b5` lama. |
| C.6 | LOW | **FIXED (dengan batasan)** | `test_c3_01` membuktikan CAS; uji proses paralel nyata tidak dilakukan (lihat §G). |
| C.7 | LOW | **FIXED** | `test_c7_01` (halaman 11), `test_c7_02` (cap 20), `test_c7_03` (deadline mid-pagination). |
| C.8 | LOW | **FIXED** | `.env.example` & `.env.staging.example` memuat `GOOGLE_DRIVE_LOCK_STORE=redis` dan `GOOGLE_DRIVE_LOCK_TTL=240` + komentar. |
| C.9 | INFO | **REVIEWED** | Fail-closed dipertahankan. Prosedur operator ada di §D.6. |
| C.10 | INFO | **FIXED** | `GoogleDriveService::redactSensitive()` dan `UploadToGoogleDriveJob::sanitizeMessage()`; dipakai pada log lookup/upload/reconciliation/failed. |

---

## D. Design Decisions

### D.1 Identitas versi dokumen

Kolom `upload_version` (default 1) menjadi identitas submission. Re-upload sah menaikkan versi di dalam transaksi dengan `lockForUpdate()` pada baris `(student_id, document_type)`.

- Upload pertama: versi 1.
- Re-upload: versi 2, 3, dst.
- Retry manual (`ArchiveController::retry`) **tidak** menaikkan versi.
- Validasi gagal dan RBAC gagal terjadi sebelum perubahan DB sehingga versi aktif tidak berubah.

### D.2 Idempotency key

```
versi 1  -> sha256("pintu:{type}:{id}")        (legacy, kompatibel)
versi >1 -> sha256("pintu:{type}:{id}:v{n}")
```

Alasan: file Drive yang sudah ada sebelum patch tidak boleh menjadi yatim. Retry pada versi yang sama memakai key yang sama sehingga tetap idempoten. Versi berbeda tidak dapat saling cocok.

Metadata Drive menambahkan `pintu_doc_version` hanya untuk versi > 1, dan verifikasi versi hanya dilakukan bila caller memintanya. Ini menghindari pemecahan kompatibilitas file legacy versi 1 yang tidak memiliki properti versi.

### D.3 Riwayat dan retensi

- File Drive lama **tidak pernah dihapus** oleh aplikasi.
- DB menyimpan pointer ke versi sebelumnya (`previous_gdrive_file_id`, `previous_gdrive_view_url`, `superseded_at`).
- Versi yang lebih lama tetap dapat diaudit melalui pencarian Drive berdasarkan `appProperties.pintu_doc_id` + `pintu_doc_version`.
- Kebijakan retensi: penghapusan versi lama hanya boleh dilakukan manual oleh operator dengan kebijakan madrasah; tidak ada auto-delete.

### D.4 Klasifikasi kegagalan (C.2)

| Stage | Reason | Recovery otomatis? |
|---|---|---|
| `drive` | `drive_transient` | Ya (dengan batas + cooldown) |
| `drive` | `drive_permanent` | Tidak, `needs_operator` |
| `archive` | `local_file_missing` | Tidak, `needs_operator` |
| `ai` | `ai_processing_failed` | Tidak (tidak pernah menjalankan ulang Gemini) |
| `dispatch` | `queue_unavailable` | Tidak otomatis pada dokumen yang belum melewati AI; terlihat operator |
| `validation` | mis. `invalid_document_type` | Tidak |

`UploadToGoogleDriveJob::failed()` mengklasifikasikan exception: `GoogleDriveLookupException` transien → `drive_transient`; non-transien (metadata conflict, 401/403, invalid response) → `drive_permanent`; exception lain memakai heuristik pesan dan default aman `drive_permanent`.

### D.5 Atomic claim (C.3)

Urutan baru:

1. Kandidat dibaca (status + `updated_at`).
2. Lock dispatch diambil (non-blocking).
3. Arsip diperiksa.
4. **CAS claim**: `UPDATE ... WHERE id AND status = observed_status AND updated_at = observed_updated_at AND gdrive_file_id IS NULL AND attempts < max`.
5. Hanya pemenang klaim yang melakukan `dispatch()`.
6. Dispatch gagal → `revertClaim()` mengembalikan status/failure fields sebelumnya, tanpa menaikkan counter; cooldown singkat dipasang.
7. `pending` yang lebih tua dari `stale_minutes` di-reap untuk memulihkan klaim yang tertinggal.

Catatan: presisi `updated_at` MySQL default 1 detik dapat membuat dua klaim pada detik yang sama bernilai sama; lock dispatch `student_document:gdrive_dispatch:{id}` adalah pengaman utama untuk kasus tersebut.

### D.6 Legacy metadata (C.9)

File lama tanpa `pintu_doc_type`/`pintu_doc_id` tetap menghasilkan `LOOKUP_ERROR` (`metadata_incomplete`, non-transient) dan tidak pernah dianggap `NOT_FOUND`. Prosedur operator:

1. Cari file di Drive dengan `appProperties has { key='pintu_idempotency_key' and value='<key>' }`.
2. Verifikasi manual pemilik dokumen.
3. Lengkapi `pintu_doc_type` dan `pintu_doc_id` melalui Drive API/UI.
4. Jalankan ulang lookup; jika metadata sudah lengkap, alur normal melanjutkan.

Tidak ada migrasi metadata massal otomatis.

### D.7 Retry counter (C.4)

- `upload_retries` — jumlah percobaan upload aktual (dinaikkan saat job claim, termasuk yang berhasil; perilaku lama dipertahankan dan diuji).
- `recovery_attempts` — jumlah kegagalan pra-dispatch (arsip hilang/exception scheduler).
- Exhaustion: `upload_retries >= max` **atau** `recovery_attempts >= max`.
- Dispatch failure tidak menaikkan keduanya.
- Re-upload mereset keduanya ke 0.

---

## E. Database Changes

Migration: `database/migrations/2026_12_03_000001_add_upload_versioning_and_failure_tracking_to_student_documents_table.php`

| Kolom | Tipe | Default | Fungsi |
|---|---|---|---|
| `upload_version` | unsigned int | 1 | Identitas versi submission |
| `recovery_attempts` | unsigned int | 0 | Counter kegagalan pra-dispatch |
| `previous_gdrive_file_id` | string null | null | Pointer file Drive sebelumnya |
| `previous_gdrive_view_url` | text null | null | URL file sebelumnya |
| `superseded_at` | timestamp null | null | Waktu versi lama digantikan |
| `failure_stage` | string(32) null | null | Klasifikasi stage |
| `failure_reason` | string(64) null | null | Klasifikasi reason |

Index baru: `student_documents_status_failure_stage_index`.

**Backward compatibility:** seluruh kolom nullable/default sehingga baris lama otomatis menjadi versi 1 dengan `recovery_attempts = 0`. Tidak ada data yang diubah atau dihapus.

**Rollback:** `down()` menghapus index lalu kolom. Data dokumen dan file Drive tidak tersentuh. Kehilangan data hanya terbatas pada metadata baru (versi/failure), yang memang konsekuensi rollback.

**Tidak ditambahkan:** unique index `(student_id, document_type)`. Data lama berpotensi duplikat dan penambahan unique index memerlukan deduplikasi terpisah. Risiko dicatat di §G.

---

## F. Test Results

### F.1 Dijalankan aktual (lokal, berurutan)

| Gate | Hasil |
|---|---|
| `Wp051434GdriveRemediationTest` (baru) | **31 test, 31 pass, 116 assertions** (±7,4 s) |
| 8 suite Google Drive (`Wp051434` + 7 suite sebelumnya) | **118 test, 118 pass, 755 assertions** (±58 s) |
| Full PHPUnit SQLite (lock store `array`, Redis tidak tersedia) | **346 test, 339 pass, 0 fail, 7 skip, 3.021 assertions** (±197 s) |
| Full PHPUnit MySQL 8 + Redis 7 (`phpredis`, `QUEUE_CONNECTION=sync`, lock store `redis`) | **346 test, 345 pass, 0 fail, 1 skip, 3.125 assertions** (±295 s) |
| Redis Queue & Outbox (`QUEUE_CONNECTION=redis`) | **5 test, 5 pass, 100 assertions** (±43 s) |
| Pint `--test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | **PASS** (recovery tiap 5 menit) |
| `migrate:fresh --seed` MySQL 8 | **PASS** |
| `php artisan config:show services.google_drive` | **PASS** (recovery/lookup/lock keys terbaca) |

Skip pada full suite adalah `EmisReconciliationBenchmarkTest` yang opt-in via `EMIS_BENCH_SIZES` — bukan kegagalan.

### F.2 CI

| Run | Job | Hasil |
|---|---|---|
| `47031621882` | Validate & format | PASS |
| `47031621882` | Build frontend assets | PASS |
| `47031621882` | Tests (MySQL 8 + Redis) | PASS |
| `47031621882` | Tests (SQLite) | **FAIL** — 14 test `RedisException: Connection refused` (root cause di F.4) |
| `47034985477` | Validate & format | **PASS** |
| `47034985477` | Build frontend assets | **PASS** |
| `47034985477` | Tests (SQLite) | **PASS** — 339 passed, 7 skipped, 3.021 assertions (110 s) |
| `47034985477` | Tests (MySQL 8 + Redis) | **PASS** — 345 passed, 1 skipped, 3.125 assertions (152 s) |

| `47040025584` (head `6020c8b`, base `main`) | Validate & format | **PASS** |
| `47040025584` | Build frontend assets | **PASS** |
| `47040025584` | Tests (SQLite) | **PASS** |
| `47040025584` | Tests (MySQL 8 + Redis) | **PASS** |

Run `47034985477` adalah run pertama setelah perbaikan konfigurasi lock store. Run `47040025584` adalah run pada head hasil rebase di atas `main` — seluruh empat job PASS, `mergeStateStatus: CLEAN`. Skip pada job SQLite adalah test yang memang membutuhkan Redis dan self-skip bila layanan tidak tersedia; test yang sama dijalankan pada job MySQL 8 + Redis (hanya benchmark opt-in yang tetap skip).

### F.6 Integrasi Berurutan & Rebase (3 Desember 2026)

| Langkah | Hasil |
|---|---|
| Merge PR #13 ke `main` | Squash `f834eb9`; CI 4/4 PASS sebelum merge |
| Rebase PR #14 ke `main` baru | `git rebase --onto origin/main 62e48d3` — hanya 2 commit PR #14; tanpa konflik |
| Verifikasi diff PR #14 | 11 file, +1488/−104 — identik dengan diff asli PR #14 vs PR #13 (tidak ada duplikasi PR #13) |
| Test lokal PR #14 pasca-rebase | 7 suite Google Drive: 87/87 PASS, 633 assertions; Pint PASS |
| CI PR #14 (run `47039186912`) | 4/4 PASS |
| Merge PR #14 ke `main` | Squash `da31010` |
| Rebase PR #15 ke `main` | `git rebase --onto origin/main b7f5d8f` — 3 commit remediation; tanpa konflik |
| Verifikasi diff PR #15 | 16 file, +2038/−74; hanya perubahan remediation + dokumen audit + konfigurasi CI |
| Test lokal PR #15 pasca-rebase | 8 suite Google Drive 118/118 PASS; SQLite 346/339 pass/7 skip; MySQL+Redis 346/345 pass/1 skip; outbox 5/5; Pint PASS; `schedule:list` PASS; `migrate:fresh --seed` PASS; `npm run build` PASS |
| CI PR #15 (run `47040025584`) | 4/4 PASS, `mergeStateStatus: CLEAN` |

Tidak ada force push ke `main`. Rebase hanya dilakukan pada branch PR (#14 dan #15) dengan `--force-with-lease`.

### F.4 CI Configuration Remediation (WP0.5.14.3.4.1)

#### Root cause

CI run `47031621882` pada PR #15 gagal di job **Tests (SQLite)**: 14 test gagal dengan `RedisException: Connection refused`.

Urutan penyebabnya:

1. Workflow menyalin `.env.example` menjadi `.env` (`.github/workflows/ci.yml`, langkah `Prepare application`).
2. `.env.example` memuat `GOOGLE_DRIVE_LOCK_STORE=redis` (ditambahkan pada remediasi C.8).
3. `phpunit.xml` hanya menetapkan `CACHE_STORE=array`; `GOOGLE_DRIVE_LOCK_STORE` tidak ditetapkan, sehingga test mewarisi nilai `redis` dari `.env`.
4. Job SQLite tidak menyediakan service Redis. Test yang tidak meng-override `services.google_drive.lock_store` (mis. `GoogleDriveUploadTest`, `Wp05141CorrectivePatchTest`) lalu mencoba membuka koneksi Redis dan gagal.

Job MySQL 8 + Redis tidak terkena karena Redis tersedia, dan itu sebabnya job tersebut PASS.

#### File konfigurasi yang berubah

| File | Perubahan |
|---|---|
| `phpunit.xml` | Tambah `<env name="GOOGLE_DRIVE_LOCK_STORE" value="array"/>` — default seluruh test suite |
| `.github/workflows/ci.yml` | Job `tests-sqlite`: `GOOGLE_DRIVE_LOCK_STORE: array`; job `tests-mysql`: `GOOGLE_DRIVE_LOCK_STORE: redis` |
| `.env.example` | Komentar diperjelas: `redis` untuk staging/produksi multi-worker, `array` hanya untuk test/single-process lokal; tidak ada fallback otomatis |

Tidak ada perubahan pada `config/services.php`, `config/cache.php`, kode aplikasi, atau migration.

#### Mengapa konfigurasi ini benar

- `array` adalah store cache in-process Laravel. Pada satu proses test, lock tetap bekerja (mutual exclusion antar-pemanggilan dalam proses) dan tidak memerlukan layanan eksternal.
- `phpunit.xml` adalah konfigurasi test, bukan konfigurasi produksi. Nilai di sana tidak memengaruhi staging/produksi.
- Job MySQL 8 + Redis menetapkan `GOOGLE_DRIVE_LOCK_STORE: redis` secara eksplisit, sehingga `UploadToGoogleDriveJob` dan test Redis (`test_redis_distributed_lock_and_safe_lease_extension_when_redis_available`) tetap diuji dengan Redis sungguhan, termasuk Lua compare-and-expire untuk perpanjangan lease.
- Test yang membutuhkan Redis juga meng-override `services.google_drive.lock_store` sendiri dan melakukan probe; bila Redis tidak ada, test tersebut skip secara eksplisit (bukan gagal dan bukan dihapus).
- Tidak ada fallback diam-diam dari Redis ke `array`: `config/services.php` tetap `env('GOOGLE_DRIVE_LOCK_STORE')`, dan bila kosong aplikasi memakai default cache store — sama seperti perilaku sebelum remediasi.

#### Perbedaan konfigurasi SQLite vs MySQL + Redis

| Aspek | Tests (SQLite) | Tests (MySQL 8 + Redis) |
|---|---|---|
| Database | SQLite `:memory:` | MySQL 8 |
| `CACHE_STORE` | `array` (phpunit.xml) | `array` (workflow) |
| `GOOGLE_DRIVE_LOCK_STORE` | `array` (workflow + phpunit.xml) | `redis` (workflow, menang atas default test) |
| Redis | Tidak diperlukan; test Redis self-skip | Wajib; lock/fence/lease diuji nyata |
| Tujuan | Logika aplikasi, recovery, pagination, versioning | Distributed locking, queue/outbox, kesetaraan MySQL |

#### Lock Safety Assessment

Perubahan ini **tidak mengurangi keamanan produksi**:

1. **Produksi/staging tidak berubah.** `.env.staging.example` tetap `GOOGLE_DRIVE_LOCK_STORE=redis`; `.env.example` juga tetap `redis` agar deployment baru tidak jatuh ke `array` tanpa sadar.
2. **Tidak ada fallback otomatis.** Bila `GOOGLE_DRIVE_LOCK_STORE` kosong, aplikasi memakai default cache store (perilaku lama), bukan `array` paksa.
3. **Distributed lock tetap teruji.** Job MySQL 8 + Redis menjalankan seluruh suite dengan `lock_store=redis`, termasuk `UploadToGoogleDriveJob` (lock + fencing token + conditional commit), `ProcessStudentDocumentJob` (dispatch lock), dan `RecoverStuckStudentDocumentsCommand` (dispatch lock + cursor).
4. **Atomic claim tetap teruji.** CAS `claimForDispatch()` berjalan di database nyata (MySQL) pada job tersebut.
5. **`array` hanya untuk test/single-process.** Dokumentasi di `.env.example` menyatakan `array` tidak boleh dipakai pada deployment nyata. Lock `array` tidak menjamin mutual exclusion lintas proses, sehingga tidak digunakan pada job yang menguji distributed concurrency.
6. **Test tidak dihapus/dilonggarkan.** Tidak ada test yang di-skip karena perubahan ini; skip yang tersisa adalah test yang memang self-skip ketika Redis tidak tersedia, dan test tersebut berjalan pada job MySQL + Redis.



### F.3 Catatan metodologi

Seluruh suite dijalankan berurutan pada database uji yang sama. Tidak ada proses uji yang dijalankan paralel, menghindari kontaminasi database yang pernah terjadi pada sesi review sebelumnya.

Beberapa ekspektasi di `Wp051433GdriveRecoveryPaginationTest` diperbarui, bukan dilonggarkan:

| Test | Perubahan | Alasan |
|---|---|---|
| `recovery_01` | `upload_retries` → `recovery_attempts`; tambah assertion `upload_retries = 0` | C.4: kegagalan pra-dispatch tidak lagi dihitung sebagai percobaan upload |
| `recovery_02` | idem, termasuk assertion setelah cooldown | idem |
| `recovery_03` | `upload_retries` → `recovery_attempts` | idem |
| `recovery_08` | `upload_retries` → `recovery_attempts` | idem |
| `recovery_09` | fixture memakai `recovery_attempts = 4` dan mengharapkan 5 setelah siklus | exhaustion kini mempertimbangkan kedua counter |
| `recovery_11` (re-upload) | tambah assertion `recovery_attempts = 0`, `upload_version = 2`, `previous_gdrive_file_id`, `superseded_at` | C.1 versioning |

Assertion perilaku lama (fairness batch, cooldown, `busy`, `missing_archive`, `needs_operator`) tetap dipertahankan. Tidak ada test yang dihapus atau di-skip.

---

## F.5 — Final Correctness & Recovery Remediation (WP0.5.14.3.4.2)

### Baseline dan final HEAD

| Item | Nilai |
|---|---|
| Branch | `fix/wp0-5-14-3-4-remediation` |
| Baseline HEAD | `7b791ea79ace6cd95658b160642d41215fab4d90` |
| Base PR | `main` (`da310109e5989a652d8365e670e67d1ea399a9ae`) |
| PR | #15, OPEN, non-draft, belum di-merge |
| Review threads awal | 14 unresolved (qodo-code-review), 0 outdated |
| CI baseline | run `47041363985`, 4/4 SUCCESS |
| Final code HEAD | `3f0c105eb76b2abd9838c157202ef658175dce88` |

### Temuan dan root cause yang diperbaiki

| ID | Temuan | Root cause | Status |
|---|---|---|---|
| C.1 | Job AI lama dapat memproses submission baru | Job tidak membawa snapshot `upload_version`; pengecekan hanya status di awal | FIXED |
| C.2 | Upload/recovery dapat memilih arsip versi lama | Arsip disimpan `{id}.{ext}`; pencarian memakai prefix id | FIXED |
| C.3 | Job Drive lama dapat menimpa hasil versi baru | Commit hanya memeriksa lease, bukan versi/token/status | FIXED |
| C.4 | Retry manual tidak mengikuti tahap kegagalan | Semua tipe langsung dispatch upload Drive | FIXED |
| C.5 | Counter tidak direset atomik | Reset dilakukan tanpa klaim state/versi | FIXED |
| C.6 | Outage dispatch queue tidak pernah exhausted | Catch dispatch hanya revert klaim, tanpa mencatat percobaan | FIXED |
| C.7 | Reaper menganggap semua `pending` abandoned | Tidak ada bukti dispatch/usia receipt | FIXED |
| C.8 | Metrik exhausted menghitung dokumen aktif | Query hanya melihat counter tanpa scope status | FIXED |
| C.9 | 403 rate limit diklasifikasi permanen | Klasifikasi substring, digit tanpa batas kata | FIXED |
| C.10 | Kegagalan nyata ditimpa `dispatch/queue_unavailable` | Catch controller menulis tanpa syarat | FIXED |
| C.11 | Helper model tanpa type hint | Parameter `$model` untyped | FIXED |
| C.12 | Redaksi kredensial terduplikasi | Dua implementasi regex terpisah | FIXED |
| C.13 | Komentar inline seharusnya PHPDoc | Dokumentasi claim/revert inline | FIXED |

### Perubahan kode utama

1. **Version snapshot dan guard job AI** — `ProcessStudentDocumentJob` menerima `?int $uploadVersion`; job legacy tanpa snapshot hanya boleh menyentuh versi 1. Setiap penulisan status/kegagalan memakai transaksi + `lockForUpdate()` dan membandingkan versi. Job usang menghapus hanya file sementara miliknya dan tidak memanggil AI, tidak mengubah data siswa, tidak mengubah status, dan tidak mendispatch Drive.
2. **Arsip version-scoped** — `StudentDocument::archivePathForVersion()` dan `findArchivePath()` memakai `archives/student_document/{id}/v{n}.{ext}`. Versi > 1 tidak pernah fallback ke file versi lain; versi 1 boleh memakai path legacy hanya bila tepat satu kandidat. `ArchiveController::show()` meresolusi arsip siswa melalui helper yang sama.
3. **Guard versi + token pada job Drive** — `UploadToGoogleDriveJob` menerima snapshot versi dan token dispatch. Claim mencatat `claimedVersion`/`claimedDispatchToken`; commit sukses, penandaan gagal, `failed()`, dan pencarian arsip memverifikasi versi, token, dan status `uploading`. Job usang tidak menulis status, file Drive, metadata, atau field kegagalan.
4. **Receipt dispatch** — migrasi aditif baru `2026_12_08_000001_add_dispatch_receipt_to_student_documents_table.php` menambahkan `gdrive_dispatch_token` dan `gdrive_dispatched_at`. Process job dan recovery merotasi token secara atomik sebelum dispatch; kegagalan dispatch me-revert klaim dan mengosongkan receipt.
5. **Recovery berbasis bukti** — `pending` hanya di-reap bila receipt tidak ada/lebih tua dari `recovery_pending_reap_minutes` (default 60). `uploading` hanya dianggap stale setelah `recovery_uploading_stale_minutes` (default 15) dan lock upload bebas. Dispatch gagal setelah klaim menaikkan `recovery_attempts` (C.6).
6. **Metrik exhausted akurat** — hanya status yang benar-benar dapat dipulihkan (`ai_completed`, `failed/drive/transient`, `pending` dengan receipt stale) yang dihitung exhausted. Dokumen `processing`/`uploading` aktif, `uploaded`, dan kegagalan permanen dipisahkan sebagai kebutuhan operator.
7. **Retry manual per tahap** — `ArchiveController::retryStudentDocument()` merutekan kegagalan AI/dispatch tanpa hasil AI ke job AI (menyalin arsip versi aktif ke temp), kegagalan Drive/reconciliation ke job upload versi yang sama, dan menolak retry Drive-only bila arsip aktif hilang/validasi gagal. Reset counter hanya terjadi di klaim atomik yang menyertakan versi + state.
8. **Klasifikasi Google struktural** — `GoogleDriveService::classifyDriveException()` menjadi `public static`, membaca `getCode()` + `getErrors()[].reason`/body Guzzle. 403 `rateLimitExceeded`/`userRateLimitExceeded`/`quotaExceeded` transien; permission/invalid credentials/config permanen; reason tak dikenal konservatif permanen. Job Drive mendelegasikan klasifikasi untuk exception Google/Guzzle.
9. **Redaksi terpusat** — `App\Support\SensitiveDataRedactor` menangani query key/token, JSON secret, header Authorization, Bearer, dan rantai previous exception. Dipakai oleh service Drive, kedua job, controller upload/retry, dan log recovery.
10. **Type & PHPDoc** — helper model memakai `Illuminate\Database\Eloquent\Model`; komentar klaim/revert dipindah ke PHPDoc.

### Regression test baru

Ditambahkan ke `tests/Feature/Wp051434GdriveRemediationTest.php`:

| Test | Skenario |
|---|---|
| `test_c1_11_stale_ai_job_cannot_modify_newer_version` | Job AI v1 setelah re-upload v2 tidak memanggil AI/mengubah state |
| `test_c1_12_stale_drive_job_cannot_commit_success_over_newer_version` | Upload lama selesai di Drive tetapi commit ditolak |
| `test_c1_13_stale_drive_failed_callback_cannot_mark_newer_version_failed` | `failed()` lama tidak menandai versi baru gagal |
| `test_c2_10_pdf_to_jpg_switch_uses_active_version_archive` | PDF v1 → JPG v2 memakai arsip v2 |
| `test_c2_11_missing_active_version_archive_never_falls_back_to_old_version` | Arsip v2 hilang = gagal eksplisit, tanpa fallback |
| `test_c7_04_pending_with_valid_receipt_is_not_reaped_but_stale_receipt_is` | Queue lambat tidak diduplikasi; receipt stale di-reap |
| `test_c8_01_exhausted_metric_excludes_active_and_non_recoverable_documents` | Metrik exhausted hanya untuk dokumen eligible |
| `test_c9_01_403_rate_limit_is_transient_and_permission_denied_is_permanent` | Klasifikasi 403/401/429 struktural |
| `test_c10_01_sync_ai_failure_is_preserved_by_dispatch_catch` | Kegagalan AI sync tidak ditimpa dispatch/queue_unavailable |
| `test_c4_01_manual_retry_routes_ai_failure_to_ai_job_and_resets_counters` | Retry AI + reset atomik |
| `test_c4_02_manual_retry_routes_drive_failure_to_upload_job_same_version` | Retry Drive versi sama + token baru |
| `test_c4_03_manual_retry_without_active_archive_blocks_drive_only_dispatch` | Tanpa arsip aktif tidak ada Drive-only job |

Ekspektasi lama yang berubah (bukan dilonggarkan): `c3_03` kini mengharapkan `recovery_attempts = 1` sesuai C.6; assertion arsip hasil Process job memakai path version-scoped.

### Hasil pengujian

| Gate | Hasil |
|---|---|
| SQLite tanpa Redis (`GOOGLE_DRIVE_LOCK_STORE=array`) | **359 tests, 358 passed, 1 skipped, 3.191 assertions** |
| MySQL 8 + Redis (`GOOGLE_DRIVE_LOCK_STORE=redis`) | **359 tests, 358 passed, 1 skipped, 3.191 assertions** |
| Suite Google Drive + regression baru | PASS |
| Konkurensi lintas-proses nyata (MySQL 8 + Redis) | **PASS** — dua proses `artisan documents:recover-stuck-gdrive` paralel menghasilkan tepat 1 job; `tests/Concurrency/redis_recovery_concurrency.php` |
| `vendor/bin/pint --test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | PASS — 4 jadwal, termasuk `documents:recover-stuck-gdrive` tiap 5 menit |
| `npm run build` | PASS |
| CI 4/4 | **PASS** — run [`48002916239`](https://github.com/adnrbaonks/Pintu-Madrasah/actions/runs/48002916239): Validate & format, Build frontend assets, Tests SQLite, Tests MySQL 8 + Redis |

Skip pada SQLite adalah test yang memang self-skip karena Redis tidak tersedia dan satu benchmark opt-in; pada MySQL + Redis seluruh test Redis berjalan.

### Lock Safety Assessment

- Distributed lock tetap `redis` pada MySQL job; tidak ada downgrade ke `array` untuk test distributed.
- `array` hanya dipakai pada suite SQLite single-process.
- Job Drive memverifikasi lease + fence + versi + token + status sebelum setiap commit; lease saja tidak cukup.
- Recovery memakai lock dispatch non-blocking + CAS state/`updated_at` + rotasi receipt; dua scheduler paralel terbukti hanya menghasilkan satu dispatch.

### Status review thread

14 thread qodo-code-review awal; seluruh area sudah ditangani di kode dan regression test. Balasan teknis + referensi test/commit akan dipasang setelah CI run final; thread hanya di-resolve bila bukti CI/test tersedia.

### Residual risk

1. **Unique constraint `(student_id, document_type)` belum ditambahkan.** Dua upload pertama yang benar-benar bersamaan masih dapat membuat dua baris. Diperlukan audit duplikat/soft-delete dan migrasi backfill terpisah.
2. **Idempotency foto siswa** memakai ID Student; risiko file lama pada re-upload foto masih ada dan berada di luar scope ini.
3. **Riwayat versi DB satu level.** Hanya pointer versi sebelumnya; audit multi-level memerlukan tabel riwayat terpisah.
4. **Presisi `updated_at` MySQL** dapat mempersempit CAS pada detik yang sama; lock dispatch + receipt tetap menjadi pengaman utama.
5. **Perubahan skema aditif** (`gdrive_dispatch_token`, `gdrive_dispatched_at`) harus dijalankan melalui migrasi normal; belum menyentuh produksi.

### Keputusan akhir §F.5

**READY FOR FINAL APPROVAL** — seluruh temuan C.1–C.13 FIXED dengan regression test, SQLite dan MySQL+Redis PASS, konkurensi lintas-proses PASS, Pint/schedule/build PASS. PR #15 tetap OPEN dan belum di-merge; merge memerlukan persetujuan eksplisit pemilik repository.

---

## F.7 — Critical Findings Remediation (WP0.5.14.3.4.4)

Remediasi atas lima temuan audit independen `docs/audits/WP0.5.14.3.4.3-FINAL-CODE-REVIEW.md` (VI-01, RC-01, SEC-01, RC-02, CONC-01).

### Keputusan desain yang perlu diketahui reviewer

1. **VI-01 — fail closed dengan satu allowance legacy terbatas.** Payload `UploadToGoogleDriveJob` tanpa `upload_version`+`dispatch_token` untuk `student_document` kini ditolak (state `unidentified`) pada klaim maupun `failed()`. Satu-satunya pengecualian: payload tanpa identitas HANYA boleh memproses dokumen versi 1 yang belum pernah memiliki receipt (`gdrive_dispatch_token === null`) — itu satu-satunya submission yang mungkin menjadi asal payload pra-remediasi yang masih tertinggal di queue. Re-upload menaikkan versi dan recovery merotasi token, sehingga payload lama otomatis ditolak pada submission baru. Type non-student (photo/ppdb/mutation/staff_document) tidak memakai skema versi dan tidak terpengaruh gate ini.
2. **RC-02 — counter terpisah, bukan eskalasi status.** Opsi "mark failed permanen saat arsip hilang" ditolak karena satu insiden storage sesaat (mis. mount hilang sementara) dapat menandai massal dokumen yang sebenarnya sehat sebagai gagal permanen. Sebagai gantinya ditambahkan kolom aditif `pre_dispatch_failures` (migrasi `2026_12_17_000001`): kegagalan pra-dispatch (arsip hilang, exception sebelum klaim) menambah counter ini; `recovery_attempts` tetap hanya untuk dispatch yang benar-benar diklaim. Budget operator (exhausted/needs_operator) kini memperhitungkan kedua counter, sehingga perilaku eskalasi lama tetap ada tanpa mencampur semantik.
3. **RC-01 — dua lapis perlindungan.** (a) Floor cutoff receipt diturunkan dari mekanisme queue: `retry_after` + `retry_until_minutes` + total backoff job + margin 300 detik; nilai konfigurasi tetap menjadi batas bawah. (b) Queue-presence guard: pada driver `database`, kandidat yang payload job upload-nya masih terlihat di tabel `jobs` dilewati (`queued_present`). Keterbatasan yang jujur: guard (b) hanya efektif untuk driver database; pada driver lain (redis/sqs/sync) perlindungan tersisa adalah fencing token + idempotensi upload, sehingga duplicate dispatch maksimum bersifat eksternal-call, bukan korupsi data.
4. **CONC-01 — skrip diperkuat, bukan dihapus.** Guard database khusus (nama wajib memuat "concurrency", koneksi aktif diverifikasi), preflight Redis, cleanup ter-scope ke marker `concurrency_probe`, repetition loop (`PINTU_CONCURRENCY_RUNS`, default 3), dan keterbatasan "tidak ada barrier atomik" didokumentasikan di header skrip. CI menjalankan skrip pada database disposable `pintu_concurrency` di job MySQL 8 + Redis.

### Perubahan kode

| Temuan | File | Perubahan |
|---|---|---|
| VI-01 | `app/Jobs/UploadToGoogleDriveJob.php` | `isUnidentifiedDispatch()`/`hasDispatchIdentity()`/`isLegacyPayloadAllowed()`; klaim mengembalikan state `unidentified`; gate `failed()` untuk payload tanpa identitas |
| RC-01 | `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php` | `pendingReapCutoff()` (floor turunan queue), `hasQueuedDispatchJob()`, stat `queued_present` |
| RC-02 | migrasi `2026_12_17_000001_...`, `app/Models/StudentDocument.php`, command | kolom `pre_dispatch_failures`, `recordPreDispatchFailure()`, scope exhausted/operator/candidate/claim mencakup counter baru |
| SEC-01 | `app/Services/GoogleDriveService.php` | `uploadFile` + `findOrCreateFolder` kini log lewat `SensitiveDataRedactor::redactThrowable()` |
| CONC-01 | `tests/Concurrency/redis_recovery_concurrency.php`, `.github/workflows/ci.yml` | guard/preflight/repetition/cleanup ter-scope; step CI "Cross-process recovery concurrency" |

### Regression test baru & disesuaikan

Baru: `test_vi01_legacy_payload_without_identity_is_fail_closed_on_newer_version`, `test_vi01_legacy_failed_callback_cannot_mark_newer_version_failed`, `test_vi01_legacy_payload_is_rejected_when_receipt_already_rotated`, `test_vi01_legacy_payload_still_processes_untouched_v1_document`, `test_vi01_version_only_payload_without_token_is_fail_closed`, `test_sec01_upload_file_exception_logs_are_redacted`, `test_sec01_find_or_create_folder_exception_logs_are_redacted`, `test_rc01_pending_with_stale_receipt_but_queued_job_is_not_duplicated`, `test_rc01_stale_receipt_without_queued_job_is_still_reaped`, `test_rc01_stale_uploading_with_queued_retry_job_is_not_duplicated`.

Disesuaikan (semantik diperbarui, cakupan dipertahankan): `test_c1_06` (dispatch dengan versi+token, sesuai produksi), `test_c1_12`/`test_c1_13`/`test_c2_10`/`test_c2_11` (setup receipt), `test_c4_02` → `test_c4_02_missing_archive_increments_only_pre_dispatch_failures`, `Wp051433` test_recovery_01/02/03/08/09 (counter pra-dispatch), duplicate-delivery test di `Wp05142` (memakai job yang benar-benar di-queue). Tidak ada test yang dihapus atau dinonaktifkan.

### Hasil pengujian (lokal)

| Gate | Hasil |
|---|---|
| Suite Google Drive terkait (Wp051434+Wp051433+Wp05143+Wp05142, SQLite/array) | **90 tests, 89 passed, 1 skipped, 441 assertions — PASS** |
| Full suite SQLite (`GOOGLE_DRIVE_LOCK_STORE=array`) | **PASS** — 369 tests, 362 passed, 7 skipped, 3.126 assertions |
| Full suite MySQL 8 + Redis (`GOOGLE_DRIVE_LOCK_STORE=redis`) | **PASS** — 369 tests, 368 passed, 1 skipped, 3.230 assertions |
| Skrip konkurensi lintas-proses (MySQL 8 + Redis, 3 run) | **PASS** — setiap run: tepat 1 dispatch, status `pending`, receipt terisi, versi 1; worker kalah `busy=1` (lock) |
| `vendor/bin/pint --test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | **PASS** — 4 jadwal termasuk recovery tiap 5 menit |
| `npm run build` | **PASS** |
| CI 4/4 + concurrency step | **PASS** — run [`50222873989`](https://github.com/adnrbaonks/Pintu-Madrasah/actions/runs/50222873989) pada head `a1dcfe4`: Validate & format (35s), Build frontend assets (14s), Tests SQLite (2m39s), Tests MySQL 8 + Redis (4m18s). Step baru "Cross-process recovery concurrency (MySQL 8 + Redis)" berjalan pada database disposable `pintu_concurrency` dan menghasilkan `PASS: 3 run — dua scheduler paralel hanya menghasilkan satu dispatch pada setiap run.` (setiap run: satu worker `dispatched=1`, worker lain `busy=1`, `jobs_dispatched=1`). |

### Catatan flakiness (transparansi)

Dua test timing-sensitive pernah gagal dengan signature yang sama (`expected 1, got 0`) HANYA ketika tiga proses pengujian berlomba merebut CPU secara bersamaan (full suite MySQL+Redis + full suite SQLite testdox + skrip konkurensi berjalan paralel di mesin yang sama): `Wp051431GdriveLookupHardeningTest::test_14_and_15_...` dan `Wp05143GdriveConcurrencyRecoveryTest::test_lock_contention_does_not_exhaust_retry_budget_or_mark_document_failed`. Bukti:

1. Kedua test LULUS pada seluruh run bersih: full suite SQLite solo (362 passed), full suite MySQL 8 + Redis (368 passed), dan run terisolasi masing-masing dengan Redis aktif (11 dan 12 assertions).
2. Kegagalan hanya teramati di bawah beban 3-proses; loop tunggu lock `block(5)` bersifat timing-sensitive terhadap starvasi CPU.
3. Flake ini pre-existing: signature kegagalan yang sama juga muncul pada run audit WP0.5.14.3.4.3 (sebelum kode remediasi ini ada).
4. Gate VI-01 diverifikasi tidak mengubah jalur kedua test tersebut (dokumen uji v1 tanpa receipt → `isLegacyPayloadAllowed()` true → perilaku identik dengan pra-remediasi).

Kedua test tidak diubah/dinonaktifkan. CI menjalankan setiap job di kontainer terisolasi sehingga kondisi 3-proses-satu-mesin tidak terjadi di CI. Jika flake ini ingin ditangani secara struktural (mis. retry-on-flake atau barrier eksplisit di test), itu pekerjaan terpisah di luar scope WP0.5.14.3.4.4.

## G. Remaining Risks

1. ~~Ketergantungan stack.~~ **SELESAI** — PR #13 (`f834eb9`) dan PR #14 (`da31010`) sudah merged; PR #15 sudah rebase langsung di atas `main`, sehingga tidak ada lagi commit PR #13/#14 di diff-nya.
2. **Foto siswa memiliki pola yang sama.** `photo` memakai ID baris Student sebagai idempotency key; re-upload foto dapat menunjuk file lama. Di luar scope WP ini; perlu follow-up.
3. **Tidak ada unique constraint `(student_id, document_type)`.** Dua request upload pertama yang benar-benar bersamaan dapat membuat dua baris. Belum diperbaiki karena memerlukan deduplikasi data lama.
4. **Dispatch gagal pada re-upload.** Versi sudah naik dan `gdrive_file_id` sudah dikosongkan; `previous_gdrive_file_id` menyimpan versi lama dan status menjadi `failed/dispatch`. Operator harus mengunggah ulang. Tidak ada kehilangan file, tetapi tautan aktif sementara kosong.
5. ~~Duplicate queue saat worker mati.~~ **SELESAI (C.7)** — `pending` dengan receipt valid tidak di-reap; hanya receipt yang lebih tua dari `recovery_pending_reap_minutes` atau hilang yang dianggap abandoned. `uploading` aktif juga tidak di-clone.
6. **CAS presisi detik.** Pada MySQL `updated_at` presisi 1 detik; dua klaim pada detik yang sama dapat lolos CAS. Lock dispatch non-blocking adalah pengaman utama.
7. **Klaim `pending` tanpa `ai_verification_result`.** Dokumen pending yang tidak memiliki array hasil AI akan dilewati recovery (tidak dihitung operator). Tidak terjadi pada alur normal karena pending selalu berasal dari `ai_completed`.
8. **Riwayat DB satu level.** DB hanya menyimpan pointer versi sebelumnya; versi lebih lama ada di Drive dan dapat diaudit melalui metadata. Jika audit DB multi-level diperlukan, tabel riwayat terpisah harus ditambahkan.
9. ~~Uji konkurensi bukan proses paralel nyata.~~ **SELESAI** — `tests/Concurrency/redis_recovery_concurrency.php` menjalankan dua proses `artisan documents:recover-stuck-gdrive` paralel pada MySQL 8 + Redis; hasil: tepat satu job, status `pending`, receipt terisi.
10. **Lock `array` tidak setara Redis.** Pada job SQLite, lock hanya berlaku dalam satu proses. Ini memadai untuk test logika, tetapi bukan bukti distributed locking; bukti tersebut hanya ada pada job MySQL 8 + Redis.
11. **Dokumentasi `.env.example`.** Developer yang menjalankan lebih dari satu worker lokal harus mengganti `GOOGLE_DRIVE_LOCK_STORE` ke `redis`/`database`; nilai default pada contoh tetap `redis` agar deployment tidak salah.

---

## H. Final Recommendation

**READY FOR FINAL APPROVAL (belum di-merge).** PR #13 dan PR #14 sudah masuk `main` (`f834eb9`, `da31010`). PR #15 memuat remediasi final WP0.5.14.3.4.2 pada branch `fix/wp0-5-14-3-4-remediation` dengan baseline `7b791ea`; hasil gate lokal: SQLite 358/359 pass (1 opt-in skip), MySQL 8 + Redis 358/359 pass (1 opt-in skip), konkurensi lintas-proses PASS, Pint PASS, schedule PASS, build PASS.

Status:

1. ✅ PR #13 merged (squash `f834eb9`), CI 4/4 PASS.
2. ✅ PR #14 rebase ke `main` lalu merged (squash `da31010`), CI 4/4 PASS.
3. ✅ PR #15 memuat remediasi final C.1–C.13 (head `3f0c105`); CI 4/4 PASS pada run `48002916239`.
4. ⏸️ PR #15 **tidak di-merge** dan tidak diaktifkan auto-merge; menunggu persetujuan eksplisit pemilik repository.

Tidak ada temuan HIGH/MEDIUM dari audit yang tersisa tanpa perbaikan atau dokumentasi. C.1–C.13 berstatus FIXED dengan regression test; risiko residual didokumentasikan pada §F.5 dan §G.
