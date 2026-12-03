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

### F.5 Integrasi Berurutan & Rebase (3 Desember 2026)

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

## G. Remaining Risks

1. ~~Ketergantungan stack.~~ **SELESAI** — PR #13 (`f834eb9`) dan PR #14 (`da31010`) sudah merged; PR #15 sudah rebase langsung di atas `main`, sehingga tidak ada lagi commit PR #13/#14 di diff-nya.
2. **Foto siswa memiliki pola yang sama.** `photo` memakai ID baris Student sebagai idempotency key; re-upload foto dapat menunjuk file lama. Di luar scope WP ini; perlu follow-up.
3. **Tidak ada unique constraint `(student_id, document_type)`.** Dua request upload pertama yang benar-benar bersamaan dapat membuat dua baris. Belum diperbaiki karena memerlukan deduplikasi data lama.
4. **Dispatch gagal pada re-upload.** Versi sudah naik dan `gdrive_file_id` sudah dikosongkan; `previous_gdrive_file_id` menyimpan versi lama dan status menjadi `failed/dispatch`. Operator harus mengunggah ulang. Tidak ada kehilangan file, tetapi tautan aktif sementara kosong.
5. **Duplicate queue saat worker mati.** Reaper `pending` dapat mengirim job ulang setiap 5 menit selama worker tidak berjalan. Job idempoten (lock + `isAlreadyUploaded`), tetapi antrean dapat menumpuk.
6. **CAS presisi detik.** Pada MySQL `updated_at` presisi 1 detik; dua klaim pada detik yang sama dapat lolos CAS. Lock dispatch non-blocking adalah pengaman utama.
7. **Klaim `pending` tanpa `ai_verification_result`.** Dokumen pending yang tidak memiliki array hasil AI akan dilewati recovery (tidak dihitung operator). Tidak terjadi pada alur normal karena pending selalu berasal dari `ai_completed`.
8. **Riwayat DB satu level.** DB hanya menyimpan pointer versi sebelumnya; versi lebih lama ada di Drive dan dapat diaudit melalui metadata. Jika audit DB multi-level diperlukan, tabel riwayat terpisah harus ditambahkan.
9. **Uji konkurensi bukan proses paralel nyata.** CAS dan lock diuji pada level database/unit; tidak ada dua proses PHP terpisah. Dijelaskan agar tidak menyesatkan.
10. **Lock `array` tidak setara Redis.** Pada job SQLite, lock hanya berlaku dalam satu proses. Ini memadai untuk test logika, tetapi bukan bukti distributed locking; bukti tersebut hanya ada pada job MySQL 8 + Redis.
11. **Dokumentasi `.env.example`.** Developer yang menjalankan lebih dari satu worker lokal harus mengganti `GOOGLE_DRIVE_LOCK_STORE` ke `redis`/`database`; nilai default pada contoh tetap `redis` agar deployment tidak salah.

---

## H. Final Recommendation

**SIAP UNTUK FINAL APPROVAL (belum di-merge).** PR #13 dan PR #14 sudah masuk `main` (`f834eb9`, `da31010`); PR #15 sudah di-rebase ke `main` dan head `6020c8b` lolos seluruh empat job CI pada run `47040025584` dengan `mergeStateStatus: CLEAN`.

Status:

1. ✅ PR #13 merged (squash `f834eb9`), CI 4/4 PASS.
2. ✅ PR #14 rebase ke `main` lalu merged (squash `da31010`), CI 4/4 PASS.
3. ✅ PR #15 rebase ke `main` (head `6020c8b`), CI 4/4 PASS.
4. ⏸️ PR #15 **tidak di-merge** dan tidak diaktifkan auto-merge; menunggu persetujuan eksplisit pemilik repository.

Tidak ada temuan HIGH/MEDIUM dari audit yang tersisa tanpa perbaikan atau dokumentasi. C.1–C.8 berstatus FIXED dengan regression test; C.9–C.10 REVIEWED/FIXED.
