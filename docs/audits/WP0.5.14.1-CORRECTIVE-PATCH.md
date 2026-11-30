# WP0.5.14.1 — Post-Audit Corrective Patch Report (PINTU MADRASAH)

**Tanggal:** 30 November 2026  
**Paket Pekerjaan:** WP0.5.14.1 — Post-Audit Corrective Patch (*Job Retry Integrity & Backup Implementation Alignment*)  
**Target Sistem:** PINTU MADRASAH (`Laravel 13 / PHP 8.4 / SQLite & MySQL 8 / Redis 7`)  
**Status Akhir:** **SELESAI — TERVERIFIKASI DI SQLITE, MYSQL 8, & REDIS 7 (`phpredis`)**

---

## 1. Ringkasan Pekerjaan

Paket korektif terkontrol **WP0.5.14.1** dilaksanakan sebagai tindak lanjut langsung atas dua temuan review terhadap commit **WP0.5.14** (`52ffcc4`):

1. **Temuan A — Integritas Retry `ProcessStudentDocumentJob`:** Memastikan pembaruan data master `Student`, pencatatan `EmisUpdateTask` outbound, dan pembaruan status `StudentDocument` berjalan atomik di dalam satu transaksi database (`DB::transaction()` + `lockForUpdate()`), dilindungi *idempotency guard* saat dijalankan ulang setelah sukses, serta deduplikasi `EmisReconciliationService::recordOutboundUpdateTask()` per sumber perubahan (`entity_type`, `entity_id`, `source_type`, `source_id`).
2. **Temuan B — Penyelarasan Implementasi `RunBackup.php` & Dokumentasi Audit:** Memigrasikan eksekusi `mysqldump` pada `app/Console/Commands/RunBackup.php` dari `exec()` ke `Symfony\Component\Process\Process` (tanpa shell `/bin/sh -c`, menggunakan `--defaults-extra-file` bermode `0600`, `--single-transaction --quick --routines --triggers`, timeout `600` detik, pemisahan bersih `stderr`, penghapusan artefak/config sementara pada sukses maupun gagal, dan redaksi password DB pada log/output error) serta menyelaraskan catatan koreksi secara transparan pada `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`.

Seluruh perubahan dilakukan secara minimal tanpa mengubah kontrak API `/api/v1`, skema database, tata kelola SSOT PINTU, maupun alur persetujuan GTK.

---

## 2. Commit Basis

| Parameter | Nilai |
|---|---|
| Base Branch | `main` |
| Base Commit `HEAD` | `52ffcc4` (`WP0.5.14: final technical audit and security/governance hardening (#8)`) |
| Working Branch | `fix/wp0-5-14-1-corrective-patch` |
| File Lokal Untracked (Dipertahankan Utuh) | `ANALISIS-APLIKASI.md`, `TASK-BESOK.md` |

---

## 3. Temuan yang Diverifikasi

Kedua temuan diverifikasi langsung terhadap kode sumber pada `HEAD` (`52ffcc4`):

1. **Temuan A — Terbukti di `app/Jobs/ProcessStudentDocumentJob.php:107-131` & `app/Services/EmisReconciliationService.php:489-530`:**
   - `$student->update($updates)`, `recordOutboundUpdateTask()`, dan `$document->update([...])` dieksekusi terpisah di luar `DB::transaction()`.
   - Jika `recordOutboundUpdateTask()` gagal setelah `$student->update($updates)` tersimpan, percobaan retry berikutnya melihat field siswa sudah tidak kosong (`if (! empty($student->$field)) continue;`), sehingga `$outboundChanges` kosong dan `EmisUpdateTask` tidak pernah dibuat.
   - Selain itu, bila job dijalankan ulang setelah sukses (ketika file sementara sudah di-`@unlink` pada baris 138), pengecekan `! file_exists($fullPath)` pada baris 44 akan menimpa status dokumen yang sudah sukses menjadi `'failed'` dengan error `'File tidak ditemukan'`.
   - `EmisReconciliationService::recordOutboundUpdateTask()` juga belum memiliki proteksi idempotensi ketika dipanggil ulang dengan `(entity_type, entity_id, source_type, source_id)` yang sama.
2. **Temuan B — Terbukti di `app/Console/Commands/RunBackup.php:142-160` vs `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md:186,229`:**
   - Laporan audit WP0.5.14 menyatakan `RunBackup.php` menggunakan `Symfony\Component\Process\Process` dengan `--triggers` dan pemisahan `stderr`, sedangkan kode aktual pada `52ffcc4` masih memanggil `exec()` dengan `2>&1` tanpa `--triggers`, tanpa timeout eksplisit, dan tanpa redaksi defensif apabila password DB muncul di pesan error diagnostik.

---

## 4. Analisis Akar Masalah

1. **Temuan A:** Pemisahan operasi tulis DB (`Student`, `EmisUpdateTask`, `StudentDocument`) tanpa batas transaksi atomik dan tanpa pengecekan status idempoten pada dokumen menyebabkan kegagalan parsial (*partial commit*) dapat meninggalkan master data PINTU berubah tanpa antrean rekonsiliasi EMIS, sementara *at-least-once queue delivery* berisiko merusak status dokumen yang telah selesai diproses.
2. **Temuan B:** Perubahan `RunBackup.php` pada WP0.5.14 telah memindahkan kredensial ke `--defaults-extra-file` bermode `0600` dan `--result-file`, tetapi masih mempertahankan `exec()` melalui shell dan belum diselaraskan dengan deskripsi implementasi `Symfony\Component\Process\Process` pada laporan audit.

---

## 5. Perbaikan yang Diterapkan

### 5.1 Temuan A (`ProcessStudentDocumentJob` & `EmisReconciliationService`)
- **Transaksi Atomik & Row Locking (`ProcessStudentDocumentJob::handle`):** Membungkus pembacaan ulang `StudentDocument` dan `Student` (`lockForUpdate()`), perhitungan `$updates` & `$outboundChanges`, pembaruan `$lockedStudent`, pencatatan `EmisReconciliationService::recordOutboundUpdateTask()`, dan pembaruan `$lockedDocument` dalam satu `DB::transaction()`. Panggilan HTTP eksternal Gemini tetap berada di luar transaksi DB agar tidak menahan lock database.
- **Konsistensi Outbox & GDrive Dispatch:** Karena `StudentObserver` mencatat `OutboxEvent` dengan `DB::afterCommit`, rollback transaksi pada kegagalan otomatis membatalkan *outbox event* sekaligus mencegah `UploadToGoogleDriveJob` ter-dispatch.
- **Idempotency Guard Dokumen:** Menambahkan helper `isAlreadyProcessed(StudentDocument $document)` sebelum menyentuh file/AI dan sekali lagi di dalam `lockForUpdate()`, sehingga eksekusi ulang setelah sukses tidak memanggil Gemini, tidak merusak status dokumen menjadi `'failed'`, tidak mengubah data siswa, dan tidak membuat duplikat job/task. Method `failed()` juga dijaga agar tidak menimpa status dokumen yang sudah terproses.
- **Deduplikasi Outbound Task per Sumber (`EmisReconciliationService::recordOutboundUpdateTask`):** Ketika `$sourceId !== null`, service memeriksa keberadaan `EmisUpdateTask` dengan kombinasi `(entity_type, entity_id, source_type, source_id)` sebelum membuat baris baru, mengembalikan task eksisting jika sudah ada.

### 5.2 Temuan B (`RunBackup` & Dokumentasi Audit WP0.5.14)
- **Migrasi ke `Symfony\Component\Process\Process` (`Pilihan 1`):** `RunBackup::dumpMysql()` kini mengeksekusi `mysqldump` melalui `Symfony\Component\Process\Process` (eksekusi langsung tanpa shell `/bin/sh -c`) dengan timeout `600` detik dan argumen array eksplisit: `--defaults-extra-file=...`, `--single-transaction`, `--quick`, `--routines`, `--triggers`, `--result-file=...`, serta nama database.
- **Keamanan Kredensial & Pemisahan `stderr`:** File `--defaults-extra-file` tetap dibuat dengan permission `0600`, membersihkan karakter newline pada parameter INI, selalu dihapus pada blok `finally` (baik saat sukses, gagal, maupun file kosong), mengambil diagnostik dari `getErrorOutput()` secara terpisah dari file `.sql`, serta meredaksi password DB (`[REDACTED]`) sebelum mencatat ke `Log::error` maupun output console.
- **Validasi Artefak Backup:** Menolak hasil jika `! $process->isSuccessful()`, file tidak tercipta, atau ukuran file `0` byte, sekaligus menghapus berkas parsial/kosong agar tidak meninggalkan artefak backup menyesatkan.
- **Sinkronisasi Dokumentasi Historis:** Memperbarui `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` dengan catatan koreksi transparan yang membedakan kondisi aktual pada commit `52ffcc4` dan tindak lanjut **WP0.5.14.1**.

---

## 6. File yang Diubah

### Kode Produksi (3 file)
- `app/Jobs/ProcessStudentDocumentJob.php`
- `app/Services/EmisReconciliationService.php`
- `app/Console/Commands/RunBackup.php`

### Pengujian & Dokumentasi (4 file)
- `tests/Feature/Wp05141CorrectivePatchTest.php` *(baru — 8 skenario regresi)*
- `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` *(sinkronisasi catatan koreksi WP0.5.14.1)*
- `docs/audits/WP0.5.14.1-CORRECTIVE-PATCH.md` *(baru — laporan ini)*
- `BACKLOG.md` *(penambahan status WP0.5.14.1)*

---

## 7. Test yang Ditambahkan

Suite `tests/Feature/Wp05141CorrectivePatchTest.php` menambahkan **8 regression tests**:
1. `test_document_job_updates_student_and_records_outbound_task_atomically`: Memverifikasi pembaruan siswa, kunci verifikasi AI, status dokumen, `UploadToGoogleDriveJob`, dan 1 `EmisUpdateTask` terbentuk konsisten.
2. `test_document_job_rolls_back_student_update_and_outbox_when_outbound_task_fails_and_recovers_on_retry`: Mereproduksi langsung bug sebelumnya dengan memicu exception pada pembuatan `EmisUpdateTask` di percobaan pertama, membuktikan rollback penuh (`Student`, `StudentDocument`, `OutboxEvent`, `EmisUpdateTask`, file temp utuh, GDrive tidak ter-dispatch), lalu membuktikan retry ke-2 memulihkan data siswa dan menciptakan `EmisUpdateTask` secara konsisten.
3. `test_document_job_rerun_after_success_is_idempotent_and_preserves_document_and_single_task`: Membuktikan eksekusi ulang job setelah sukses tidak memanggil Gemini ulang, tidak menimpa status dokumen menjadi `'failed'`, tidak menduplikasi `EmisUpdateTask`, dan tidak mendispatch `UploadToGoogleDriveJob` ulang.
4. `test_record_outbound_update_task_is_idempotent_for_same_source_id`: Membuktikan panggilan ulang `EmisReconciliationService::recordOutboundUpdateTask()` dengan `source_id` sama mengembalikan task eksisting tanpa duplikasi.
5. `test_document_job_creates_no_outbound_task_when_no_relevant_master_fields_changed`: Membuktikan tidak ada `EmisUpdateTask` ketika seluruh atribut master siswa sudah terisi.
6. `test_mysql_backup_uses_symfony_process_separates_stderr_cleans_temp_cnf_and_validates_output`: Menjalankan `backup:run` dengan stub executable via `Symfony\Component\Process\Process` nyata, membuktikan argumen `--single-transaction --quick --routines --triggers`, permission `0600`, tanpa password di argv, pemisahan `stderr` dari isi `.sql`, dan pembersihan file `--defaults-extra-file`.
7. `test_mysql_backup_failure_rejects_partial_file_cleans_temp_cnf_and_redacts_password_from_logs`: Membuktikan exit code non-zero gagal, file parsial dihapus, file config sementara dihapus, dan password DB ter-redaksi (`[REDACTED]`) pada log maupun output console.
8. `test_mysql_backup_rejects_empty_dump_file_and_cleans_up_artifacts`: Membuktikan file dump `0` byte ditolak sebagai kegagalan, artefak kosong dihapus, dan file config sementara dibersihkan.

---

## 8. Perintah Pengujian yang Dijalankan

1. `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Wp05141CorrectivePatchTest.php tests/Feature/Wp0514FinalTechnicalAuditTest.php`
2. `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/DataOwnershipAndEmisReconciliationTest.php tests/Feature/WebhookOutboxAndReliabilityTest.php tests/Feature/StaffChangeRequestWorkflowTest.php`
3. `./vendor/bin/pint --test app config database routes tests bootstrap/app.php`
4. `php -d memory_limit=1G vendor/bin/phpunit --no-progress` *(Full Suite SQLite)*
5. `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=pintu_test DB_USERNAME=root DB_PASSWORD=3108 REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PORT=6379 QUEUE_CONNECTION=sync php -d memory_limit=1G vendor/bin/phpunit --no-progress` *(Full Suite MySQL 8 + Redis 7)*
6. `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=pintu_test DB_USERNAME=root DB_PASSWORD=3108 QUEUE_CONNECTION=redis REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PORT=6379 php -d memory_limit=1G vendor/bin/phpunit tests/Feature/RedisQueueOutboxIntegrationTest.php`

*(Catatan: Tidak ada perubahan file frontend maupun migrasi skema database, sehingga `npm run build` dan pemeriksaan migrasi skema tidak mengalami perubahan; CI GitHub Actions tetap menjalankan build frontend dan seluruh gerbang verifikasi pada PR.)*

---

## 9. Hasil Aktual Setiap Test

| Gerbang Pengujian | Hasil Aktual |
|---|---|
| `Wp05141CorrectivePatchTest` + `Wp0514FinalTechnicalAuditTest` | **LULUS** (`23 tests, 23 passed, 180 assertions, 8.6s`) |
| `DataOwnershipAndEmisReconciliationTest` + `WebhookOutboxAndReliabilityTest` + `StaffChangeRequestWorkflowTest` | **LULUS** (`38 tests, 38 passed, 682 assertions, 13.0s`) |
| Laravel Pint (`--test`) | **LULUS** (`{"tool":"pint","result":"passed"}`) |
| Full Suite SQLite | **LULUS** (`241 tests, 235 passed, 6 skipped, 0 failed, 2.355 assertions, 163.7s`) |
| Full Suite MySQL 8 + Redis 7 (`phpredis`) | **LULUS** (`241 tests, 240 passed, 1 skipped, 0 failed, 2.455 assertions, 371.2s`) |
| `RedisQueueOutboxIntegrationTest` (`QUEUE_CONNECTION=redis`, `phpredis`) | **LULUS** (`5 tests, 5 passed, 0 failed, 100 assertions, 54.7s`) |

*(Catatan: 1 test skipped pada MySQL 8 adalah benchmark skala sintetis opt-in `EmisReconciliationBenchmarkTest`; 6 test skipped pada SQLite terdiri dari 1 benchmark opt-in + 5 test khusus integrasi Redis.)*

---

## 10. Risiko yang Masih Tersisa

1. **Uji `mysqldump` terhadap Binary Server Produksi:** Lingkungan pengembangan lokal tidak memiliki biner `mysqldump` terpasang di host, sehingga pengujian otomatis memakai stub executable melalui `Symfony\Component\Process\Process` nyata. Verifikasi langsung terhadap biner `mysqldump` / MariaDB client di server produksi tetap perlu dijalankan sekali oleh administrator server saat deployment.
2. **Konfigurasi Lingkungan & ACL Historis Google Drive:** Seluruh tindakan operasional server dari Bagian 10 `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` (`.env` produksi, pencabutan sharing publik lama Google Drive, `secrets:encrypt-plaintext`, `api-keys:hash-existing --nullify-plaintext`, worker queue `timeout=1200` / `retry_after=1300`, dan cron scheduler) tetap wajib dijalankan pada server produksi.

---

## 11. Catatan Operasional Server

1. Pastikan biner `mysqldump` tersedia di `PATH` pada server produksi (atau tentukan path penuh via `database.backup.mysqldump_binary` bila ditempatkan di lokasi non-standar) dan lakukan uji kering satu kali:
   ```bash
   php artisan backup:run --keep=7
   ```
   Verifikasi bahwa file `.sql` yang dihasilkan dapat dibaca utuh tanpa warning pada baris pertama dan tidak ada file `pintu_mycnf_*` tertinggal di direktori temporary OS.
2. Pastikan seluruh checklist Bagian 10 `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` telah diterapkan sebelum go-live produksi.

---

## 12. Status Kesiapan untuk Melanjutkan WP0.6

> **KEPUTUSAN: WP0.5.14.1 LAYAK DITUTUP & AMAN MELANJUTKAN KE WP0.6 — HYBRID ARCHITECTURE FOUNDATION (SETELAH PR DI-REVIEW & DI-MERGE KE `main`).**

Kedua temuan pasca-audit WP0.5.14 telah diperbaiki dengan bukti regresi terverifikasi di SQLite, MySQL 8, dan Redis 7 (`phpredis`) tanpa regresi terhadap fondasi SSOT, EMIS reconciliation, Outbox Webhook, maupun RBAC.
