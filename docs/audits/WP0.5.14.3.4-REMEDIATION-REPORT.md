# WP0.5.14.3.4 — Google Drive Re-upload Integrity & Recovery Concurrency Hardening

**Repository:** `adnrbaonks/Pintu-Madrasah`
**Tanggal:** 3 Desember 2026
**Branch:** `fix/wp0-5-14-3-4-remediation` (stacked di atas head PR #14)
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
| `origin/main` | `a4bc764488abfea2a9a491443b66569dbebcf876` |
| PR #13 | **OPEN**, head `62e48d367d84d404cad1add6dfd4fdaef9e2516e` |
| PR #14 | OPEN, head `b7f5d8fee7bb7bde13db4585343c3d0614f927a6` |
| Branch remediasi | `fix/wp0-5-14-3-4-remediation` (dari `b7f5d8f`) |
| PR #13 merged? | **Belum** |

Karena PR #13 belum merged, branch remediasi dibuat **stacked di atas PR #14** tanpa rebase, sesuai instruksi §2 dan keputusan maintainer. PR #13 tetap menjadi prasyarat merge; setelah #13 merged, branch ini harus di-rebase ke `main` agar commit #13 hilang dari diff.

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
| Full PHPUnit SQLite | **346 test, 345 pass, 0 fail, 1 skip, 3.125 assertions** (±201 s) |
| Full PHPUnit MySQL 8 + Redis 7 (`phpredis`, `QUEUE_CONNECTION=sync`) | **346 test, 345 pass, 0 fail, 1 skip, 3.125 assertions** (±295 s) |
| Redis Queue & Outbox (`QUEUE_CONNECTION=redis`) | **5 test, 5 pass, 100 assertions** (±43 s) |
| Pint `--test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | **PASS** (recovery tiap 5 menit) |
| `migrate:fresh --seed` MySQL 8 | **PASS** |
| `php artisan config:show services.google_drive` | **PASS** (recovery/lookup/lock keys terbaca) |

Skip pada full suite adalah `EmisReconciliationBenchmarkTest` yang opt-in via `EMIS_BENCH_SIZES` — bukan kegagalan.

### F.2 CI

Belum tersedia saat laporan ini ditulis; CI akan berjalan setelah branch di-push dan PR dibuka. Hasil CI aktual dicantumkan pada deskripsi PR, bukan diklaim di sini.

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

1. **Ketergantungan stack.** PR ini stacked di atas PR #14/#13. Wajib rebase setelah #13 merged; jangan merge sebelum #13.
2. **Foto siswa memiliki pola yang sama.** `photo` memakai ID baris Student sebagai idempotency key; re-upload foto dapat menunjuk file lama. Di luar scope WP ini; perlu follow-up.
3. **Tidak ada unique constraint `(student_id, document_type)`.** Dua request upload pertama yang benar-benar bersamaan dapat membuat dua baris. Belum diperbaiki karena memerlukan deduplikasi data lama.
4. **Dispatch gagal pada re-upload.** Versi sudah naik dan `gdrive_file_id` sudah dikosongkan; `previous_gdrive_file_id` menyimpan versi lama dan status menjadi `failed/dispatch`. Operator harus mengunggah ulang. Tidak ada kehilangan file, tetapi tautan aktif sementara kosong.
5. **Duplicate queue saat worker mati.** Reaper `pending` dapat mengirim job ulang setiap 5 menit selama worker tidak berjalan. Job idempoten (lock + `isAlreadyUploaded`), tetapi antrean dapat menumpuk.
6. **CAS presisi detik.** Pada MySQL `updated_at` presisi 1 detik; dua klaim pada detik yang sama dapat lolos CAS. Lock dispatch non-blocking adalah pengaman utama.
7. **Klaim `pending` tanpa `ai_verification_result`.** Dokumen pending yang tidak memiliki array hasil AI akan dilewati recovery (tidak dihitung operator). Tidak terjadi pada alur normal karena pending selalu berasal dari `ai_completed`.
8. **Riwayat DB satu level.** DB hanya menyimpan pointer versi sebelumnya; versi lebih lama ada di Drive dan dapat diaudit melalui metadata. Jika audit DB multi-level diperlukan, tabel riwayat terpisah harus ditambahkan.
9. **Uji konkurensi bukan proses paralel nyata.** CAS dan lock diuji pada level database/unit; tidak ada dua proses PHP terpisah. Dijelaskan agar tidak menyesatkan.

---

## H. Final Recommendation

**READY FOR FINAL REVIEW** untuk PR remediasi ini, dengan dua prasyarat:

1. PR #13 harus ditinjau dan di-merge terlebih dahulu.
2. Setelah #13 merged, branch ini di-rebase ke `main`, lalu CI dijalankan ulang dan hasilnya dilampirkan.

Tidak ada temuan HIGH/MEDIUM dari audit yang tersisa tanpa perbaikan atau dokumentasi. C.1–C.8 berstatus FIXED dengan regression test; C.9–C.10 REVIEWED/FIXED. PR ini **belum** dinyatakan siap merge selama PR #13 masih terbuka.
