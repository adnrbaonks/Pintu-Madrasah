# WP0.5.14 — Final Technical Audit Report (PINTU MADRASAH)

**Tanggal Audit:** 29 November 2026  
**Paket Pekerjaan:** WP0.5.14 — Final Technical Audit (Pra-WP0.6 Stabilization Gate)  
**Target Sistem:** PINTU MADRASAH (`Laravel 12 / PHP 8.4 / Inertia React / SQLite & MySQL 8 / Redis 7`)  
**Status Akhir:** **SELESAI — GO / LAYAK LANJUT KE WP0.6 (Hybrid Architecture Foundation)**

---

## 1. Ringkasan Eksekutif

Audit teknis menyeluruh (**WP0.5.14**) dilaksanakan terhadap basis kode **PINTU MADRASAH** setelah penggabungan paket tata kelola data, token integrasi ber-ability granular, dan konkurensi/retensi sesi impor EMIS GTK (`WP0.5.10` s.d. `WP0.5.13.2`). Tujuan audit ini adalah memverifikasi secara langsung melalui pembacaan kode sumber dan pengujian aktual bahwa fondasi inti PINTU benar-benar aman, konsisten, dan stabil sebelum pengembangan **WP0.6 — Hybrid Architecture Foundation** dimulai.

### Hasil Utama Audit
1. **Invarian Arsitektur Inti Terbukti Kuat:**
   - PINTU MADRASAH terkunci sebagai **Single Source of Truth (SSOT)** produksi untuk data master Siswa, GTK, dan Akademik (`PINTU_LIFECYCLE_MODE=production` sebagai default *fail-closed*).
   - Rekonsiliasi EMIS (`EmisReconciliationService`) bersifat murni non-destruktif; alur persetujuan berjenjang perubahan data GTK (*Pengajuan Mandiri → Verifikasi Kaur TU → Persetujuan Kepala Madrasah*) memisahkan Admin Teknis dari pejabat penyetuju secara ketat dan mewajibkan dokumen pendukung pada atribut identitas berisiko tinggi.
   - Mekanisme sesi impor bertahap EMIS GTK (`EmisImportSessionService`), *transactional outbox* ber-lease token (`OutboxService`), dan proteksi SSRF + *cURL IP pinning* (`WebhookUrlGuard`) berjalan sesuai spesifikasi di SQLite maupun MySQL 8 + Redis 7.
2. **Temuan Audit Teridentifikasi (Total 21 Temuan):**
   - **`CRITICAL` (2 temuan terbukti):** Eskalasi hak istimewa & penghapusan 25 permission tak terdaftar katalog pada `RoleController::update()` (`AUD-CRIT-01`), serta pemberian akses publik tanpa syarat (`type = 'anyone', role = 'reader'`) pada Google Drive untuk seluruh unggahan termasuk *dump* backup database penuh harian dan dokumen identitas privat (`AUD-CRIT-02`).
   - **`HIGH` (10 temuan terbukti):** Celah penerbitan `IntegrationToken` tanpa permission `sync_emis` & eksposur PII mentah di `EmisGtkController`, respons `updateTaskStatus` tanpa sanitasi PII & penonaktifan verifikasi TLS pada scraper EMIS GTK, penimpaan status staging `committed` oleh job pull/scraper & *double JSON encoding* `raw_data`, *fallback* autentikasi *plaintext* API key yang masih aktif di `ApiKeyService`, celah otorisasi permission granular pada rute tulis/ekspor web & ketiadaan kunci `AcademicYear::is_locked` pada Leger Nilai, kebocoran lintas permission & *oracle* enumerasi NIK di `/api/search`, kebocoran kunci rahasia `Setting::SECRET_KEYS` di `PrintController` & API key Gemini di URL query string, *fatal error* 500 pada `StudentController::generateNism()`, `retry_after = 90` detik pada konfigurasi queue yang lebih pendek dari `$timeout` job (`1200` detik), serta korupsi file `.sql` akibat penggabungan `stderr` `mysqldump` di `RunBackup`.
   - **`MEDIUM` (5 temuan: 4 diperbaiki langsung + 1 konfigurasi lingkungan server):** Validasi skalar/format/keunikan payload `StaffChangeRequest`, routing `PromotionController` & `StudentMutationObserver` ke `OutboxService` + penonaktifan *cohort* lama + kelengkapan `WebhookPublisher::PII_KEYS`, penggantian 33 pemanggilan `env()` langsung di `app/` ke `config()`, sanitasi log/error EMIS & perbaikan key pembatalan sinkronisasi, serta pengerasan variabel cookie sesi produksi di `.env` server.
   - **`LOW` (4 temuan rekomendasi):** Dicatat sebagai rekomendasi peningkatan bertahap dan operasional.
3. **Stabilisasi & Verifikasi:**
   - Seluruh **2 temuan `CRITICAL`**, **10 temuan `HIGH`**, dan **4 temuan `MEDIUM` kode aplikasi** telah diperbaiki secara terkontrol tanpa mengubah kontrak API `/api/v1`, model SSOT, ataupun skema tabel secara destruktif.
   - Ditambahkan suite regresi khusus `tests/Feature/Wp0514FinalTechnicalAuditTest.php` (**15 test, 110 assertion**) yang memverifikasi penutupan setiap temuan.
   - Seluruh gerbang verifikasi lulus: **SQLite** (`227 passed, 6 skipped, 0 failed`), **MySQL 8 + Redis 7 (`phpredis`)** (`232 passed, 1 skipped, 0 failed, 2.385 assertion`), **`RedisQueueOutboxIntegrationTest`** (`5/5 passed, 100 assertion`), **`migrate:fresh --seed`**, **Laravel Pint**, **OpenAPI `l5-swagger:generate`**, **`config:cache`**, dan **`npm run build`**.

---

## 2. Commit & Branch yang Diaudit

| Parameter | Nilai |
|---|---|
| Repository | `pintu-madrasah` (`adnrbaonks/pintu-madrasah`) |
| Base Branch yang Diaudit | `main` |
| Base Commit `HEAD` Pra-Audit | `3ef106b279246851fb2fd2a44bfc29e4cd048fd4` (`WP0.5.13.2: harden EMIS import concurrency and retention (#6)`) |
| Riwayat Paket Sebelumnya | `80ceb34` & `e57f62b` (WP0.5.10), `938b21d` (WP0.5.11), `a51a485` (WP0.5.12), `1b1307c` (WP0.5.13), `e12aec3` (WP0.5.13.1), `3ef106b` (WP0.5.13.2) |
| Branch Stabilisasi Audit | `wp0.5.14-final-technical-audit` |
| File Lokal Tidak Dilacak (Dipertahankan Utuh) | `ANALISIS-APLIKASI.md`, `TASK-BESOK.md` |

---

## 3. Cakupan Audit

Audit mencakup delapan domain wajib sesuai kerangka WP0.5.14:

- **Area A — Arsitektur & Konsistensi Sistem:** Struktur `Controllers`, `Services`, `Models`, `Jobs`, `Observers`, `Console Commands`, penggunaan `DB::transaction`, relasi & foreign key, penanganan exception, konsistensi route/permission/migrasi/config (termasuk kepatuhan terhadap `php artisan config:cache`).
- **Area B — Data Ownership & Tata Kelola EMIS:** Matriks `config/data_ownership.php`, `DataOwnershipService`, penguncian SSOT produksi, pemisahan *initial import* vs rekonsiliasi non-destruktif (`EmisReconciliationService`), workflow perubahan GTK 3 tahap (`StaffChangeRequestService`), pemisahan Admin Teknis dari pejabat penyetuju, kewajiban dokumen `verified`, prosedur *Break-Glass* (`break_glass_emis_import`), pencatatan `EmisUpdateTask`, pelestarian baris staging `committed`, dan audit seluruh jalur mutasi alternatif (controller, job scraper/pull/commit, observer, AI OCR).
- **Area C — EMIS Import Concurrency & Retention:** Verifikasi implementasi WP0.5.13.1 & WP0.5.13.2 pada `EmisImportSessionService`, `CleanupEmisImportSessionsCommand`, kanonisasi SHA-256 `payload_hash`, idempotensi retry vs `409 Conflict`, row locking lintas SQLite/MySQL 8, lease & heartbeat finalisasi ber-batch, pemulihan lease basi, retensi terpisah payload gagal vs metadata terminal, `clear_staging` terkoordinasi lock, dan redaksi PII pada kegagalan.
- **Area D — API Gateway & Webhook:** `CheckApiKey`, `ApiKeyService`, `CheckApiScope`, `IdempotencyKey`, `AuthenticateIntegrationToken`, `EnsureEmisAbility`, seluruh resource & controller `/api/v1`, `OutboxService`, `WebhookPublisher`, `DispatchWebhookJob`, `WebhookUrlGuard` (SSRF + DNS + cURL IP pinning), HMAC v1/v2, enkripsi secret, backoff & dead-letter.
- **Area E — RBAC & Keamanan Aplikasi:** Konsistensi 7 role dan 56 permission pada `RolesAndPermissionsSeeder`, matriks `RoleController`, middleware rute web & API, pencegahan privilege escalation dan IDOR, validasi input & proteksi SQL/CSV injection, keamanan upload dokumen & integrasi Google Drive (`ArchiveService`, `GoogleDriveService`, `StudentDocumentController`), kebocoran secret/PII ke Inertia/log, serta rate limiting endpoint publik & QR (`/v/{token}`).
- **Area F — Database & Integritas Data:** Konsistensi 57 migrasi dari database kosong, UUID/FK/unique constraint/index, ketahanan terhadap *soft-deleted* records pada pencetakan & rombel, atomisitas mutasi multi-tabel (promosi, kelulusan, persetujuan GTK, finalisasi PKKM, pengesahan notulen rapat).
- **Area G — Queue, Scheduler, Backup, & Kesiapan Operasional:** Keselarasan `retry_after` vs `$timeout` seluruh job, penjadwalan `routes/console.php`, keamanan & keutuhan `RunBackup` (`mysqldump` & SQLite `VACUUM INTO`), keidempotenan enkripsi secret `Setting` & `WebhookSubscription` terhadap rotasi `APP_KEY`, kompatibilitas `config:cache`, dan prasyarat server produksi.
- **Area H — Pengujian & CI/CD:** Penambahan regression tests atas seluruh perbaikan, eksekusi penuh pada SQLite, MySQL 8, dan Redis 7 (`phpredis`), uji konkurensi multi-proses, migrasi bersih, Pint, Swagger/OpenAPI, dan build aset Vite.

---

## 4. Metodologi Audit

1. **Pra-Audit & Pemetaan Inventaris:** Memeriksa status Git, diff `BACKLOG.md` lokal, riwayat commit WP0.5.10–WP0.5.13.2, alur CI `.github/workflows/ci.yml`, seluruh rute (`routes/web.php`, `routes/api.php`, `routes/console.php`), serta daftar lengkap 56 permission di `RolesAndPermissionsSeeder.php`.
2. **Inspeksi Kode Statis Menyeluruh (Line-by-Line):** Membaca langsung kode sumber seluruh middleware, service inti, job antrean, command artisan, observer, model, file konfigurasi, dan controller modul bisnis tanpa mengandalkan klaim dokumentasi.
3. **Klasifikasi Bukti & Risiko (Tahap 1):** Memisahkan secara tegas antara **bug terbukti** (dapat direproduksi langsung melalui jalur kode/test otomatis) dan **potensi risiko operasional/arsitektur**, lalu menetapkan tingkat keparahan (`CRITICAL`, `HIGH`, `MEDIUM`, `LOW`).
4. **Perbaikan Terkontrol & Uji Regresi (Tahap 2):** Menerapkan perbaikan minimal yang tepat sasaran tanpa merusak kontrak API/SSOT, menulis pengujian regresi otomatis di `Wp0514FinalTechnicalAuditTest.php`, dan memverifikasi ulang pada SQLite + MySQL 8 + Redis 7 (`phpredis`).

---

## 5. Daftar Temuan Berdasarkan Severity

### 5.1 Ringkasan Jumlah Temuan

| Severity | Jumlah Temuan | Kategori Bukti | Status Akhir |
|---|---:|---|---|
| **CRITICAL** | **2** | 2 Bug Terbukti | **2 Diperbaiki & Terverifikasi** |
| **HIGH** | **10** | 10 Bug Terbukti | **10 Diperbaiki & Terverifikasi** |
| **MEDIUM** | **5** | 4 Bug Terbukti + 1 Konfigurasi Operasional | **4 Diperbaiki di Kode + 1 Checklist Server** |
| **LOW** | **4** | 4 Rekomendasi Peningkatan / Operasional | **Dicatat sebagai Rekomendasi** |
| **Total** | **21** | **16 Bug Terbukti, 5 Risiko Operasional/Desain** | **16/16 Bug Terbukti Ditutup** |

---

### 5.2 Temuan `CRITICAL`

#### `AUD-CRIT-01` — Privilege Escalation Tata Kelola/Break-Glass & Penghapusan Massal 25 Permission pada `RoleController::update()`
- **Status Bukti:** **Bug Terbukti** (Direproduksi & diuji pada `Wp0514FinalTechnicalAuditTest::test_role_controller_blocks_governance_privilege_escalation_and_preserves_catalog`)
- **Lokasi Awal:** `app/Http/Controllers/RoleController.php` (baris 63–125, 160–170) & `database/seeders/RolesAndPermissionsSeeder.php` (baris 179)
- **Penjelasan Masalah:**
  1. `RolesAndPermissionsSeeder` secara sengaja mengecualikan tiga permission tata kelola/darurat dari `admin` teknis: `verify_staff_changes` (khusus Kaur TU), `approve_staff_changes` (khusus Kepala Madrasah), dan `break_glass_emis_import` (khusus Kepala Madrasah). Namun `RoleController::update()` hanya memvalidasi `permissions.* => exists:permissions,name` tanpa memblokir ketiga permission tersebut. Akibatnya, `admin` teknis dapat menyuntikkan `break_glass_emis_import` atau `approve_staff_changes` ke role lain (mis. `operator` atau `pegawai`) lalu membuat/mengubah akun ke role tersebut untuk mengambil alih wewenang persetujuan substantif GTK atau mengeksekusi *Break-Glass EMIS Overwrite*.
  2. `RolesAndPermissionsSeeder` mendefinisikan **56 permission**, sedangkan `RoleController::permissionCatalog()` hanya memuat **31 permission**. Ketika matriks role disimpan melalui UI, `$role->syncPermissions($newPermissions)` menghapus paksa **25 permission aktif** yang tidak ada di katalog (termasuk `verify_staff_changes`, `approve_staff_changes`, `view_student_documents`, `manage_archives`, `delete_archives`, `manage_organization`, `view_meetings`, `approve_meeting_minutes`, `view_programs`, `approve_programs`, `view_pkkm`, `finalize_pkkm`, dan `manage_announcements`).
- **Dampak:** Runtuhnya pemisahan wewenang Admin Teknis vs Pejabat Penyetuju, potensi *overwrite* produksi via *break-glass* tanpa otorisasi Kepala Madrasah, serta lumpuhnya fitur modul tata kelola setelah penyimpanan matriks role.
- **Perbaikan yang Diterapkan:** Menambahkan konstanta `PROTECTED_GOVERNANCE_PERMISSIONS`, menolak (`422`) setiap upaya menambah atau mencopot ketiga permission terproteksi melalui matriks umum, melestarikan otomatis permission terproteksi bawaan milik role target saat sinkronisasi, dan melengkapi `permissionCatalog()` mencakup seluruh 53 permission operasional yang dapat dikelola.

#### `AUD-CRIT-02` — Eksposur Publik (`type = 'anyone', role = 'reader'`) atas Backup Database Penuh & Dokumen Identitas di Google Drive
- **Status Bukti:** **Bug Terbukti** (Direproduksi & diuji pada `Wp0514FinalTechnicalAuditTest::test_google_drive_service_uses_config_and_never_grants_public_anyone_permission`)
- **Lokasi Awal:** `app/Services/GoogleDriveService.php` (baris 73–76) & `app/Console/Commands/RunBackup.php` (baris 56)
- **Penjelasan Masalah:** `GoogleDriveService::uploadFile()` memanggil `$this->driveService->permissions->create($uploadedFile->id, new Drive\Permission(['type' => 'anyone', 'role' => 'reader']))` tanpa syarat untuk **setiap** berkas yang diunggah. Fungsi ini dipakai oleh `RunBackup` untuk mengunggah *dump* database harian penuh (`BACKUP_backup-*.sql` / `.sqlite` yang berisi seluruh PII siswa/GTK, hash password, kunci API, dan pengaturan terenkripsi) serta oleh job dokumen identitas siswa/GTK/PPDB/mutasi. Selain itu konstruktor `GoogleDriveService` memanggil `env()` langsung sehingga gagal membaca kredensial saat `config:cache` aktif.
- **Dampak:** Kebocoran data pribadi masif dan *dump* basis data penuh kepada siapa pun tanpa autentikasi apabila ID/tautan berkas Drive bocor atau terindeks.
- **Perbaikan yang Diterapkan:** Menghapus pembuatan permission publik `anyone` dari `GoogleDriveService::uploadFile()` sehingga seluruh berkas mewarisi ACL privat folder Google Drive institusi secara *fail-closed*, serta memindahkan seluruh konfigurasi kredensial Drive ke `config('services.google_drive.*')`.

---

### 5.3 Temuan `HIGH`

#### `AUD-HIGH-01` — Penerbitan `IntegrationToken` & Pemicu Sync EMIS GTK Tanpa Permission `sync_emis` + Eksposur PII Mentah di `EmisGtkController`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_web_emis_token_and_gtk_sync_require_sync_emis_permission_and_sanitize_pii`)
- **Lokasi Awal:** `routes/web.php` (baris 380–390), `app/Http/Controllers/IntegrationTokenController.php` (baris 17–52), `app/Http/Controllers/EmisGtkController.php` (baris 23–75)
- **Penjelasan Masalah:** Rute `POST /emis/tokens`, `POST /emis/tokens/{integrationToken}/revoke`, dan `POST /emis/gtk/sync` berada di grup `role_or_permission:admin|kepala_madrasah|kaur_tu|staf|operator` tanpa middleware `permission:sync_emis`. Pengguna `staf`/`kaur_tu`/`kepala_madrasah` (yang hanya memiliki `view_emis`) dapat menerbitkan `IntegrationToken` dengan ability penuh (`reconcile:run`, `staging:write`, `sync:trigger`, `credentials:update`) untuk mem-bypass pembatasan sesi pada `/api/emis*`, mencabut token operator, atau memicu `RunEmisGtkSyncJob`. Selain itu `EmisGtkController::index()` mengirimkan koleksi `EmisGtkStaging` mentah (NIK/NIP/NUPTK utuh + `raw_data`) dan daftar `integrationTokens` ke pengguna non-`sync_emis`.
- **Dampak:** Eskalasi hak integrasi EMIS oleh pengguna *read-only* dan kebocoran PII penuh GTK di props Inertia.
- **Perbaikan yang Diterapkan:** Memasang middleware `permission:sync_emis` pada rute token & sync GTK, menambahkan `abort_unless($request->user()?->can('sync_emis'), 403)` di `IntegrationTokenController` & `EmisGtkController::sync()`, menyembunyikan `integrationTokens` bagi pengguna tanpa `sync_emis`, serta menyanitasi `stagings` dengan `EmisPiiSanitizer::LEVEL_OPERATOR` (dan menghapus `raw_data`).

#### `AUD-HIGH-02` — Respons `EmisController::updateTaskStatus()` Tanpa Sanitasi PII & Verifikasi TLS Dinonaktifkan di `EmisGtkScraperService`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_emis_update_task_status_response_is_sanitized_for_operator_and_integration_levels`)
- **Lokasi Awal:** `app/Http/Controllers/Api/EmisController.php` (baris 729–733) & `app/Services/EmisGtkScraperService.php` (baris 41)
- **Penjelasan Masalah:**
  1. `PATCH /api/emis/update-tasks/{task}` mengembalikan `'data' => $updated` mentah tanpa melewati `$this->pii->sanitize(...)`, sehingga `changed_fields` berisi nilai lama/baru NIK, tanggal lahir, atau nama ibu kandung utuh bahkan untuk pemanggil berlevel token integrasi.
  2. `EmisGtkScraperService::__construct()` menyetel `'verify' => false` pada klien Guzzle saat menukar cookie `emisSSO` menjadi `sessionid` ke `https://emisgtk.kemenag.go.id`.
- **Dampak:** Kebocoran PII pada respons mutasi task EMIS dan kerentanan *Man-in-the-Middle* (MitM) atas token SSO EMIS GTK.
- **Perbaikan yang Diterapkan:** Menyanitasi respons `updateTaskStatus` melalui `$this->pii->sanitize($updated->toArray(), $this->piiLevel($request))` dan mengaktifkan verifikasi sertifikat TLS (`ca-certificates.crt` sistem atau `true`) pada `EmisGtkScraperService`.

#### `AUD-HIGH-03` — Penimpaan Baris Staging `committed` / Mutasi `completed`, Ketiadaan Staging Lock pada Scraper/Pull, & Double JSON Encoding `raw_data`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_pull_and_scraper_jobs_preserve_committed_staging_and_completed_mutations`)
- **Lokasi Awal:** `app/Services/EmisGtkScraperService.php` (baris 168), `app/Jobs/PullEmisGtkDataJob.php` (baris 41–44), `app/Services/EmisService.php` (baris 534), `app/Jobs/PullEmisStudentDataJob.php` (baris 97–108), `app/Jobs/PullEmisMutationDataJob.php` (baris 62–77)
- **Penjelasan Masalah:**
  1. `EmisGtkScraperService`, `PullEmisGtkDataJob`, dan `PullEmisStudentDataJob` melakukan `updateOrCreate` yang mereset `status` baris staging `committed` kembali menjadi `pending` (merusak jejak histori impor awal P2.7) serta memodifikasi `emis_gtk_stagings` tanpa memegang lock eksklusif `EmisImportSessionService::STAGING_MUTATION_LOCK_KEY`.
  2. `EmisService::parseEmisGtkRaw()` membungkus `raw_data` dengan `json_encode($emisData)` padahal model `EmisGtkStaging` mendeklarasikan cast `'raw_data' => 'array'`, menghasilkan *double JSON encoding*.
  3. `PullEmisMutationDataJob` menimpa record `StudentMutation` lokal yang sudah berstatus `completed`.
- **Dampak:** Hilangnya integritas jejak audit staging `committed`, potensi *race condition* dengan finalisasi sesi impor GTK, kerusakan struktur `raw_data`, dan tertimpanya status mutasi siswa yang sudah selesai diproses.
- **Perbaikan yang Diterapkan:** Melindungi baris `EmisGtkStaging` & `EmisStaging` berstatus `committed` serta `StudentMutation` berstatus `completed` dari penimpaan, mengoordinasikan penulisan `EmisGtkScraperService` & `PullEmisGtkDataJob` di bawah `STAGING_MUTATION_LOCK_KEY`, menghormati sinyal batal `emis:sync:cancel`, dan mengembalikan array murni pada `parseEmisGtkRaw()`.

#### `AUD-HIGH-04` — Fallback Autentikasi Plaintext API Key Masih Aktif di `ApiKeyService::findMatchingClient()`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_api_key_service_rejects_plaintext_fallback_without_sha256_hash`)
- **Lokasi Awal:** `app/Services/ApiKeyService.php` (baris 157–164)
- **Penjelasan Masalah:** Setelah verifikasi `key_hash` SHA-256 tidak menemukan kecocokan, `findMatchingClient()` masih mengeksekusi *fallback* `ApiClient::whereNotNull('api_key')->where('api_key', $providedKey)->first()`.
- **Dampak:** Membuka jalur *bypass* autentikasi tanpa `key_hash` SHA-256 dan perbandingan non-konstan di database apabila terdapat baris legacy yang belum dibersihkan.
- **Perbaikan yang Diterapkan:** Menghapus penuh blok *dual-read plaintext fallback* sehingga autentikasi `/api/v1` murni memverifikasi SHA-256 `key_hash` dengan `hash_equals()`.

#### `AUD-HIGH-05` — Celah Permission Granular pada Rute Tulis/Ekspor Web, Kunci `AcademicYear::is_locked` pada Leger Nilai, Formula CSV, & Rate Limit `/v/{token}`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_granular_web_write_and_export_permissions_are_enforced`, `test_csv_export_neutralizes_formula_injection_while_preserving_dash_placeholder`, `test_locked_academic_year_blocks_grade_and_formula_mutations`)
- **Lokasi Awal:** `routes/web.php`, `StudentController.php` (baris 387–400), `StudentDocumentController.php`, `LegerController.php`, `RombelController.php`
- **Penjelasan Masalah:**
  1. Sejumlah endpoint mutasi/ekspor web hanya dilindungi grup role kasar tanpa permission granular Spatie: `export-students*` (`export_students` — memungkinkan `guru` mengunduh CSV berisi NIK 16 digit seluruh siswa), `students/generate-nism` & upload dokumen siswa (`edit_students`), `siswa/mutasi*` (`manage_mutations` / `sync_emis`), `siswa/penempatan/assign` (`manage_placements`), `siswa/kenaikan-kelas/promote|graduate` (`manage_promotions`), aksi tulis `/ppdb/*` (`manage_ppdb`), aksi tulis `/persuratan/*` (`manage_letters`), aksi tulis `/master/academic-years*` (`manage_academic_years`), dan aksi tulis `/rombel*` (`manage_rombels`).
  2. `LegerController::upsertGrade()` dan `updateFormula()` tidak memeriksa `AcademicYear::is_locked`, sehingga nilai dan bobot rumus pada tahun ajaran yang sudah dikunci tetap dapat diubah.
  3. `StudentController::exportData()` menulis nilai teks ke CSV tanpa menetralkan awalan formula spreadsheet (`=`, `+`, `-`, `@`, `\t`, `\r`).
  4. Endpoint verifikasi publik `/v/{token}` dan `/v/{token}/qr` belum dipasangi pembatas laju (*rate limiter*).
- **Dampak:** Pelanggaran prinsip *least privilege* lintas staf/guru/operator/kepala madrasah, risiko modifikasi nilai historis yang sudah dikunci, CSV *formula injection*, dan potensi *brute-force* token verifikasi publik.
- **Perbaikan yang Diterapkan:** Menegakkan seluruh permission granular sesuai `RolesAndPermissionsSeeder`, memblokir perubahan nilai/rumus pada `AcademicYear` terkunci (`422` / redirect error), menetralkan karakter pemicu formula CSV, memvalidasi `exists:...` pada `RombelController`, serta memasang `throttle:60,1` pada `/v/{token}*`.

#### `AUD-HIGH-06` — Kebocoran Lintas Permission, Oracle Enumerasi NIK 16 Digit, & Wildcard SQL pada `/api/search`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_global_search_enforces_entity_permissions_and_blocks_nik_oracle_enumeration`)
- **Lokasi Awal:** `app/Http/Controllers/Api/SearchController.php` (baris 28–121)
- **Penjelasan Masalah:** Endpoint pencarian global Command Palette (`GET /api/search`) tidak memeriksa permission `view_students`, `view_staff`, atau `view_letters` (sehingga akun `guru` atau `pegawai` dapat membaca perihal, nomor, dan tujuan surat masuk/keluar), mengizinkan pencarian `nik LIKE "%{$q}%"` pada `Student` dan `Staff` (memungkinkan rekonstruksi NIK 16 digit secara bertahap), tidak meng-escape wildcard `%`/`_`, dan menampilkan tautan menu administrasi kepada semua role.
- **Dampak:** Kebocoran informasi persuratan kepada role yang tidak berwenang dan enumerasi atribut identitas sensitif (`nik`).
- **Perbaikan yang Diterapkan:** Memeriksa `view_students`, `view_staff`, dan `view_letters` sebelum kueri masing-masing domain, menghapus pencocokan `nik LIKE`, meng-escape wildcard SQL secara portabel lintas SQLite & MySQL 8 dengan ANSI SQL `ESCAPE '!'`, serta memfilter `menuItems` berdasarkan permission pengguna.

#### `AUD-HIGH-07` — Kebocoran `Setting::SECRET_KEYS` di `PrintController`, API Key Gemini di Query URL, & Bug `@unlink`/Validasi pada `ProcessStudentDocumentJob`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_print_controller_strips_secret_keys_and_handles_soft_deleted_students`, `test_gemini_services_send_api_key_in_header_not_query_url`, `test_process_student_document_job_retains_file_on_retry_validates_ai_fields_and_records_emis_task`)
- **Lokasi Awal:** `app/Http/Controllers/PrintController.php` (baris 57, 70, 104, 108, 143, 153), `app/Services/GeminiVerificationService.php` (baris 44), `app/Services/GeminiPpdbService.php` (baris 59), `app/Jobs/ProcessStudentDocumentJob.php` (baris 41–96, 130), `app/Http/Controllers/PpdbController.php` (baris 527–539)
- **Penjelasan Masalah:**
  1. `PrintController` mengirimkan `Setting::all()->pluck('value', 'key')` (termasuk `gemini_api_key`, `api_key`, `emis_sso_token`, `telegram_bot_token`, `rdm_api_key`) ke props Inertia halaman cetak dan mengakses `$c->student->name` tanpa filter siswa aktif (memicu 500 error bila ada siswa *soft-deleted* di rombel).
  2. `GeminiVerificationService` dan `GeminiPpdbService` menempelkan `?key={$this->apiKey}` pada URL endpoint Google API sehingga kunci API ikut tercetak ke log dan pesan exception saat request gagal.
  3. `ProcessStudentDocumentJob` (`$tries = 3`) menghapus berkas lokal (`@unlink`) sebelum melempar exception kegagalan ekstraksi AI sehingga retry ke-2 dan ke-3 selalu gagal karena file hilang, serta memperbarui kolom `Student` tanpa validasi format/keunikan dan tanpa mencatat `EmisUpdateTask`.
- **Dampak:** Eksposur kunci rahasia sistem ke klien web/log, kegagalan permanen mekanisme retry dokumen AI, dan potensi penulisan data tidak valid atau tidak terlacak ke antrean sinkronisasi EMIS.
- **Perbaikan yang Diterapkan:** Mengecualikan `Setting::SECRET_KEYS` dan menambahkan `whereHas('student')` pada `PrintController`, memindahkan API key Gemini ke header `x-goog-api-key` + redaksi pesan error, mempertahankan file sementara hingga job selesai atau `failed()`, memvalidasi hasil ekstraksi AI di `ProcessStudentDocumentJob` & `PpdbController::scanDocument`, serta mencatat `EmisUpdateTask` untuk atribut SSOT siswa yang diisi.
- **Tindak Lanjut WP0.5.14.1:** Pada review pasca-merge `52ffcc4`, teridentifikasi bahwa `$student->update()`, `recordOutboundUpdateTask()`, dan `$document->update()` pada `ProcessStudentDocumentJob` masih berjalan di luar transaksi DB tunggal sehingga kegagalan insert `EmisUpdateTask` diikuti retry dapat melewatkan pembuatan outbound task. Celah tersebut telah ditutup pada **WP0.5.14.1** melalui `DB::transaction()` + `lockForUpdate()`, *idempotency guard* dokumen terproses, dan deduplikasi `recordOutboundUpdateTask()` per `(entity_type, entity_id, source_type, source_id)` (lihat `docs/audits/WP0.5.14.1-CORRECTIVE-PATCH.md`).

#### `AUD-HIGH-08` — Fatal Error 500 (`$this->fresh()`) & Bug Kueri/Locking pada `StudentController::generateNism()`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_generate_nism_assigns_sequential_numbers_without_controller_fresh_crash`)
- **Lokasi Awal:** `app/Http/Controllers/StudentController.php` (baris 981–1027)
- **Penjelasan Masalah:** Baris 1020 memanggil `$this->fresh()` pada instance `StudentController` (menyebabkan `Error: Call to undefined method App\Http\Controllers\StudentController::fresh()` setiap kali NISM digenerate), baris 981–983 menggunakan `where('status', 'active')->whereNull('nis_local')->orWhere('nis_local', '')` tanpa pengelompokan kurung (ikut menarik siswa non-aktif/lulus), dan baris 1005 memanggil `$student->lockForUpdate()` pada model yang sudah dimuat tanpa mengeksekusi `SELECT ... FOR UPDATE`.
- **Dampak:** Fitur generate NISM gagal total dengan HTTP 500 dan berisiko memberikan nomor ganda pada eksekusi bersamaan maupun mengubah data siswa non-aktif.
- **Perbaikan yang Diterapkan:** Mengelompokkan klausa `where(fn ($q) => $q->whereNull('nis_local')->orWhere('nis_local', ''))`, mengakuisisi lock baris sesungguhnya melalui `Student::whereKey($studentId)->lockForUpdate()->first()` + pengecekan keunikan `Student::withTrashed()`, dan menghapus pemanggilan `$this->fresh()`.

#### `AUD-HIGH-09` — Konfigurasi Queue `retry_after = 90` Lebih Pendek dari `$timeout` Job (`120`–`1200` Detik)
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_queue_retry_after_exceeds_longest_emis_job_timeout`)
- **Lokasi Awal:** `config/queue.php` (baris 48 dan 76)
- **Penjelasan Masalah:** Koneksi antrean `database` dan `redis` memiliki nilai default `retry_after = 90` detik, sedangkan job latar belakang memiliki `$timeout` jauh lebih besar (`ProcessStudentDocumentJob = 120`, `RunEmisGtkSyncJob = 300`, `PullEmisGtkDataJob / PullEmisMutationDataJob / CommitEmisStagingJob / CommitEmisGtkStagingJob = 600`, dan `PullEmisStudentDataJob = 1200`).
- **Dampak:** Broker antrean melepas kembali job yang masih aktif berjalan setelah detik ke-90 ke worker kedua, memicu eksekusi duplikat konkuren dan potensi korupsi progres sinkronisasi.
- **Perbaikan yang Diterapkan:** Menaikkan default `DB_QUEUE_RETRY_AFTER` dan `REDIS_QUEUE_RETRY_AFTER` di `config/queue.php` menjadi `1300` detik (`> 1200` detik `$timeout` maksimum).

#### `AUD-HIGH-10` — Korupsi Output SQL Dump `mysqldump`, Eksposur Password CLI, & Penanganan Backup SQLite pada `RunBackup`
- **Status Bukti:** **Bug Terbukti** (`Wp0514FinalTechnicalAuditTest::test_sqlite_backup_creates_clean_consistent_copy_via_vacuum_into`)
- **Lokasi Awal:** `app/Console/Commands/RunBackup.php` (baris 28–35, 72–88)
- **Penjelasan Masalah:**
  1. Perintah `mysqldump ... -p'...' ... > target.sql 2>&1` menggabungkan `stderr` (`mysqldump: [Warning] Using a password on the command line interface can be insecure.`) langsung ke baris pertama file `.sql` (merusak sintaks SQL saat *restore*), mengekspos password database di daftar proses OS (`ps aux`), dan tidak menghapus file `.sql` gagal/parsial sehingga ikut menggeser kuota retensi `--keep=7`.
  2. Backup SQLite menyalin berkas mentah dengan `file_get_contents()` ke memori PHP yang berisiko OOM dan tidak konsisten saat mode WAL aktif.
- **Dampak:** Cadangan database produksi berisiko gagal dipulihkan (*corrupted dump*) ketika terjadi insiden.
- **Perbaikan yang Diterapkan (WP0.5.14 & Koreksi WP0.5.14.1):**
  - *Implementasi pada commit WP0.5.14 (`52ffcc4`):* Memperbaiki `RunBackup` dengan `--defaults-extra-file` sementara bermode `0600` (tanpa argumen `-p` di CLI), `--single-transaction --quick --routines --result-file`, pembersihan file parsial saat gagal, dan koneksi PDO terisolasi `VACUUM INTO` untuk SQLite — namun pada commit `52ffcc4` eksekusi `mysqldump` masih menggunakan `exec()` (belum `Symfony\Component\Process\Process` dan belum menyertakan `--triggers` sebagaimana tertulis pada draf laporan awal).
  - *Penyelarasan aktual pada tindak lanjut WP0.5.14.1:* Eksekusi `mysqldump` dimigrasikan secara nyata ke `Symfony\Component\Process\Process` (tanpa shell `/bin/sh -c`, timeout `600` detik, argumen `--single-transaction --quick --routines --triggers --result-file=...`), pemisahan bersih `stderr` via `getErrorOutput()`, redaksi password DB pada log/output kegagalan, serta pengujian regresi penuh pada `Wp05141CorrectivePatchTest` (lihat `docs/audits/WP0.5.14.1-CORRECTIVE-PATCH.md`).

---

### 5.4 Temuan `MEDIUM`

| ID | Lokasi | Jenis | Ringkasan Masalah & Dampak | Tindakan |
|---|---|---|---|---|
| `AUD-MED-01` | `app/Services/StaffChangeRequestService.php` | Bug Terbukti | Payload `changes` pada pengajuan perubahan GTK belum memvalidasi tipe skalar (array bersarang memicu `Array to string conversion`), format tanggal (`birth_date`, `civil_rank_tmt`), tahun lulus, email, maupun keunikan `nik`/`nip`/`nuptk`, sehingga baru meledak menjadi HTTP 500 saat Kepala Madrasah menyetujui (`apply()`). | **Diperbaiki & Diuji** (`test_staff_change_request_validates_scalar_format_and_unique_identity_before_apply`) |
| `AUD-MED-02` | `PromotionController.php`, `StudentMutationObserver.php`, `WebhookPublisher.php` | Bug Terbukti | Kenaikan kelas, kelulusan, dan perubahan status mutasi memanggil `Webhook::fire()` langsung di luar transaksi DB (mem-bypass `OutboxService`); `graduate()` tidak menonaktifkan `StudentAcademicCohort` lama & tidak mencatat `EmisUpdateTask`; `WebhookPublisher::PII_KEYS` belum mencakup `kip_number`, `emis_gtk_id`, `father_nik/phone`, `mother_nik/phone`, `guardian_nik/phone`. | **Diperbaiki & Diuji** (`test_student_graduation_deactivates_cohorts_records_outbox_and_emis_task_and_redacts_extended_pii`) |
| `AUD-MED-03` | 16 file di `app/` & `config/app.php`, `config/services.php` | Bug Terbukti | Terdapat 33 pemanggilan `env()` langsung di luar direktori `config/` yang mengembalikan `null` saat `php artisan config:cache` diaktifkan di server produksi. | **Diperbaiki & Diverifikasi** (`0` pemanggilan `env()` tersisa di `app/`; `config:cache` lulus) |
| `AUD-MED-04` | `EmisService.php`, `EmisController.php`, `CommitEmis*Job.php` | Bug Terbukti | `EmisService` mencatat raw HTTP body ke log saat gagal, `CommitEmis*Job` menyimpan pesan exception mentah tanpa redaksi SQL/PII, `EmisController::cancelSync()` menghapus key salah (`emis:sync:progress` alih-alih `emis:pull:progress`), dan `gtkStagingList` belum memeriksa `emis_gtk_id` untuk penanda `in_main`. | **Diperbaiki & Diuji** |
| `AUD-MED-05` | `.env.example` / `config/session.php` | Potensi Risiko Operasional | `SESSION_ENCRYPT` secara default bernilai `false` dan `SESSION_SECURE_COOKIE` bergantung pada variabel lingkungan produksi HTTPS. Tidak aman dipaksa `true` pada lingkungan HTTP lokal/test. | **Didokumentasikan pada Checklist Server Produksi (Bagian 10)** |

---

### 5.5 Temuan `LOW` (Dicatat sebagai Rekomendasi)

1. **`AUD-LOW-01` — Penyimpanan Lampiran Legacy Modul Persuratan (`app/Http/Controllers/LetterController.php:108,187`):** Lampiran `Letter` masih disimpan pada disk `public` (`letters/attachments`) dengan nama acak; untuk dokumen surat yang bersifat rahasia disarankan mengarsipkannya melalui modul Arsip Digital (`ArchiveService` ber-disk privat `local` + signed URL) atau memigrasikan lampiran persuratan ke disk privat pada iterasi fitur persuratan berikutnya.
2. **`AUD-LOW-02` — Granularitas Permission Master Mata Pelajaran & Kelas (`SubjectController`, `SchoolClassController`):** Saat ini `RolesAndPermissionsSeeder` menyediakan `manage_academic_years` dan `manage_rombels`, namun belum memisahkan `manage_subjects` dan `manage_classes`. Disarankan menambahkan kedua permission tersebut secara terencana ketika menyusun modul kurikulum/jadwal pelajaran (WP0.12).
3. **`AUD-LOW-03` — Konstanta Kriptografi Klien Frontend EMIS (`app/Services/EmisService.php:20-22`):** `CRYPTO_KEY` dan `CRYPTO_IV` publik bawaan aplikasi web EMIS Kemenag tertanam sebagai konstanta kelas; ke depan dapat dipindahkan ke `config('services.emis.*')` agar mudah diperbarui bila portal EMIS Kemenag mengganti parameter transportnya.
4. **`AUD-LOW-04` — Paket Opsional Fallback Font Vite (`fontaine`):** Build Vite menampilkan pemberitahuan opsional untuk paket `fontaine` pada `@tailwindcss/vite` / plugin font; tidak memengaruhi fungsi maupun bundle produksi namun dapat diatur eksplisit bila diperlukan.

---

## 6. Perbaikan yang Diterapkan

Seluruh perbaikan pada Tahap 2 dilaksanakan dengan prinsip **bedah minimal terkontrol**:
1. **RBAC & Pemisahan Wewenang (`RoleController`, `routes/web.php`, `IntegrationTokenController`, `EmisGtkController`, `StudentDocumentController`, `LegerController`, `RombelController`):**
   - Memproteksi `verify_staff_changes`, `approve_staff_changes`, dan `break_glass_emis_import` dari eskalasi maupun penghapusan tak sengaja, serta melengkapi katalog matriks role menjadi 53 permission operasional.
   - Menegakkan middleware `sync_emis`, `edit_students`, `export_students`, `manage_mutations`, `manage_placements`, `manage_promotions`, `manage_ppdb`, `manage_letters`, `manage_academic_years`, dan `manage_rombels` pada rute web, serta `throttle:60,1` pada `/v/{token}*`.
   - Menolak mutasi nilai dan formula leger ketika `AcademicYear::is_locked === true`.
2. **Keamanan Data, Kredensial, & Penyimpanan Cloud (`GoogleDriveService`, `ApiKeyService`, `SearchController`, `PrintController`, `Gemini*Service`, `EmisPiiSanitizer`):**
   - Menghapus pembagian publik `type = 'anyone'` pada unggahan Google Drive.
   - Menghapus *dual-read plaintext fallback* di `ApiKeyService`.
   - Mengamankan `/api/search` dengan pemeriksaan permission per entitas, penghapusan *oracle* `nik LIKE`, dan ANSI SQL `ESCAPE '!'` lintas SQLite/MySQL 8.
   - Mengecualikan `Setting::SECRET_KEYS` dari `PrintController`, memindahkan API key Gemini dari URL ke header `x-goog-api-key`, menyanitasi respons `EmisController::updateTaskStatus()` & halaman `EmisGtkController::index()`, serta menetralkan formula CSV pada ekspor siswa.
3. **Tata Kelola EMIS, Akademik, & Outbox (`EmisGtkScraperService`, `EmisService`, `PullEmis*Job`, `CommitEmis*Job`, `ProcessStudentDocumentJob`, `PromotionController`, `StudentMutationObserver`, `WebhookPublisher`, `StaffChangeRequestService`, `StudentController`):**
   - Melindungi baris staging `committed` dan mutasi `completed` dari penimpaan oleh job pull/scraper, mengaktifkan verifikasi TLS scraper GTK, mengunci penulisan staging dengan `STAGING_MUTATION_LOCK_KEY`, dan menghapus *double JSON encoding* `raw_data`.
   - Memperbaiki *fatal error* `$this->fresh()` dan row locking pada `StudentController::generateNism()`.
   - Memvalidasi tipe skalar, format tanggal/angka/email, dan keunikan identitas pada `StaffChangeRequestService` baik saat pengajuan maupun di bawah lock `apply()`.
   - Merutekan event promosi, kelulusan, dan mutasi siswa ke `OutboxService::record()` di dalam transaksi DB, menonaktifkan *cohort* lama saat promosi/kelulusan, mencatat `EmisUpdateTask` saat kelulusan & ekstraksi AI dokumen siswa, serta melengkapi `WebhookPublisher::PII_KEYS`.
4. **Kesiapan Operasional Produksi (`RunBackup`, `config/queue.php`, `config/app.php`, `config/services.php`, dan 16 file `app/`):**
   - Memperbaiki `RunBackup` dengan `--defaults-extra-file` (`0600`) & `--result-file` untuk MySQL dan koneksi PDO terisolasi `VACUUM INTO` untuk SQLite (kemudian diselaraskan ke `Symfony\Component\Process\Process` + `--triggers` + redaksi password pada tindak lanjut **WP0.5.14.1**).
   - Menaikkan `retry_after` queue database & Redis dari `90` menjadi `1300` detik.
   - Mengganti seluruh 33 pemanggilan `env()` di `app/` menjadi pembacaan `config()`.

---

## 7. File yang Diubah

### Kode Produksi & Konfigurasi (40 file)
- `app/Console/Commands/RunBackup.php`
- `app/Http/Controllers/Api/EmisController.php`
- `app/Http/Controllers/Api/SearchController.php`
- `app/Http/Controllers/AuthController.php`
- `app/Http/Controllers/BkController.php`
- `app/Http/Controllers/EmisGtkController.php`
- `app/Http/Controllers/FormCetakController.php`
- `app/Http/Controllers/IntegrationTokenController.php`
- `app/Http/Controllers/LegerController.php`
- `app/Http/Controllers/PpdbController.php`
- `app/Http/Controllers/PrintController.php`
- `app/Http/Controllers/PromotionController.php`
- `app/Http/Controllers/RoleController.php`
- `app/Http/Controllers/RombelController.php`
- `app/Http/Controllers/SettingController.php`
- `app/Http/Controllers/StaffController.php`
- `app/Http/Controllers/StaffSelfController.php`
- `app/Http/Controllers/StudentController.php`
- `app/Http/Controllers/StudentDocumentController.php`
- `app/Http/Middleware/HandleInertiaRequests.php`
- `app/Jobs/CommitEmisGtkStagingJob.php`
- `app/Jobs/CommitEmisStagingJob.php`
- `app/Jobs/ProcessStudentDocumentJob.php`
- `app/Jobs/PullEmisGtkDataJob.php`
- `app/Jobs/PullEmisMutationDataJob.php`
- `app/Jobs/PullEmisStudentDataJob.php`
- `app/Observers/StudentMutationObserver.php`
- `app/Services/ApiKeyService.php`
- `app/Services/EmisGtkScraperService.php`
- `app/Services/EmisImportSessionService.php`
- `app/Services/EmisService.php`
- `app/Services/GeminiPpdbService.php`
- `app/Services/GeminiVerificationService.php`
- `app/Services/GoogleDriveService.php`
- `app/Services/StaffChangeRequestService.php`
- `app/Services/WebhookPublisher.php`
- `config/app.php`
- `config/queue.php`
- `config/services.php`
- `routes/web.php`

### Pengujian & Dokumentasi (3 file)
- `tests/Feature/Wp0514FinalTechnicalAuditTest.php` *(baru — 15 test regresi)*
- `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` *(baru — laporan audit teknis final)*
- `BACKLOG.md` *(diperbarui status WP0.5.14 dengan mempertahankan seluruh isi roadmap WP0.12)*

---

## 8. Perintah Pengujian dan Hasil Aktualnya

Seluruh perintah di bawah ini telah dijalankan secara nyata pada lingkungan lokal sebelum pembuatan Pull Request:

| Gerbang Verifikasi | Perintah Eksekusi | Hasil Aktual |
|---|---|---|
| **Format & Kualitas Kode (Laravel Pint)** | `./vendor/bin/pint --test app config database routes tests bootstrap/app.php` | **LULUS** (`{"tool":"pint","result":"passed"}`) |
| **Generasi Kontrak OpenAPI / Swagger** | `php artisan l5-swagger:generate` | **LULUS** (`Regenerating docs default`) |
| **Verifikasi Cache Konfigurasi Produksi** | `php artisan config:cache && php artisan route:list --except-vendor && php artisan config:clear` | **LULUS** (`Configuration cached successfully`, `0` pemanggilan `env()` di `app/`) |
| **Build Aset Frontend (Vite Production)** | `npm run build` | **LULUS** (`3464 modules transformed`, selesai dalam `21.31s`) |
| **Migrasi & Seeding Database Bersih (MySQL 8)** | `DB_CONNECTION=mysql ... DB_DATABASE=pintu_test php artisan migrate:fresh --seed` | **LULUS** (57 migrasi + `RolesAndPermissionsSeeder`, `SubjectSeeder`, `OrganizationSeeder` sukses tanpa error) |
| **Suite Regresi Baru WP0.5.14** | `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Wp0514FinalTechnicalAuditTest.php` | **LULUS** (`15 tests, 15 passed, 110 assertions, 0 failed`) |
| **Full Suite SQLite** | `php -d memory_limit=1G vendor/bin/phpunit --no-progress` | **LULUS** (`233 tests, 227 passed, 6 skipped, 0 failed, 2.285 assertions`, `310.6s`) |
| **Full Suite MySQL 8 + Redis 7 (`phpredis`)** | `DB_CONNECTION=mysql ... REDIS_CLIENT=phpredis QUEUE_CONNECTION=sync php -d memory_limit=1G vendor/bin/phpunit --no-progress` | **LULUS** (`233 tests, 232 passed, 1 skipped, 0 failed, 2.385 assertions`, `408.5s`) |
| **EMIS Import Concurrency & Retention Suite** | `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/EmisImportConcurrencyAndRetentionTest.php` (SQLite & MySQL 8) | **LULUS** (SQLite: `9/9 passed, 163 assertions, 41.5s`; MySQL 8: `9/9 passed, 163 assertions, 88.2s`) |
| **Redis Queue & Outbox Multi-Worker Integration** | `DB_CONNECTION=mysql ... QUEUE_CONNECTION=redis REDIS_CLIENT=phpredis php -d memory_limit=1G vendor/bin/phpunit tests/Feature/RedisQueueOutboxIntegrationTest.php` | **LULUS** (`5 tests, 5 passed, 0 failed, 100 assertions`, `59.6s`) |

*(Catatan: 1 test yang di-skip pada MySQL 8 adalah `EmisReconciliationBenchmarkTest` skala sintetis 10.000–25.000 baris yang bersifat opt-in via `RUN_EMIS_SCALE_BENCHMARK=1`; pada SQLite terdapat tambahan 5 test khusus `RedisQueueOutboxIntegrationTest` yang memang hanya berjalan saat `REDIS_CLIENT=phpredis` + koneksi Redis aktif.)*

---

## 9. Risiko yang Masih Tersisa

Tidak ada temuan `CRITICAL` atau `HIGH` yang tersisa di basis kode. Risiko residual yang perlu dikelola secara disiplin adalah:
1. **Ketergantungan Konfigurasi Lingkungan Server Produksi (`AUD-MED-05`):** Keamanan cookie sesi (`SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`), penegakan `PINTU_LIFECYCLE_MODE=production`, dan isolasi kredensial folder Google Drive bergantung pada ketepatan variabel `.env` dan izin akun layanan di server produksi.
2. **Audit ACL Historis Folder/File Google Drive:** Berkas lama yang pernah diunggah ke Google Drive sebelum perbaikan `AUD-CRIT-02` mungkin masih memiliki izin `anyone` di sisi Google Drive. Admin server perlu mencabut izin publik pada folder/file backup lama di Google Drive.
3. **Lampiran Legacy Persuratan (`AUD-LOW-01`):** Lampiran pada modul `Letter` yang diunggah langsung masih berada di disk `public`; dokumen sensitif disarankan ditempatkan pada modul Arsip Digital privat.
4. **Perubahan Kontrak Eksternal Portal EMIS Kemenag:** Mengingat integrasi EMIS GTK juga memiliki jalur *scraper* HTML selain sesi impor bertahap ekstensi pendamping, perubahan struktur DOM pada portal `emisgtk.kemenag.go.id` dapat memengaruhi scraper langsung namun tidak mengganggu jalur utama **Paged EMIS GTK Import Session API** (`/api/emis-gtk/import-sessions`).

---

## 10. Tindakan Operasional yang Harus Dilakukan di Server

Sebelum dan saat men-deploy rilis pasca-WP0.5.14 ke server produksi, administrator server wajib memastikan daftar periksa berikut:

1. **Variabel Lingkungan `.env` Produksi Wajib:**
   ```dotenv
   APP_ENV=production
   APP_DEBUG=false
   PINTU_LIFECYCLE_MODE=production
   PINTU_EMIS_BREAK_GLASS_ENABLED=false

   SESSION_DRIVER=redis
   SESSION_ENCRYPT=true
   SESSION_SECURE_COOKIE=true
   SESSION_HTTP_ONLY=true
   SESSION_SAME_SITE=lax

   QUEUE_CONNECTION=redis
   REDIS_CLIENT=phpredis
   DB_QUEUE_RETRY_AFTER=1300
   REDIS_QUEUE_RETRY_AFTER=1300
   ```
2. **Audit & Pencabutan Sharing Publik Lama di Google Drive:**
   - Periksa folder `GOOGLE_DRIVE_FOLDER_ID` di Google Drive institusi.
   - Pastikan folder utama dan seluruh file `BACKUP_backup-*` terdahulu **tidak** memiliki izin *Anyone with the link* (`anyone`). Batasi hanya ke Service Account PINTU dan akun administrator resmi madrasah.
3. **Migrasi Satu Kali Secret & Hash API Key Legacy (Idempoten):**
   ```bash
   php artisan secrets:encrypt-plaintext
   php artisan api-keys:hash-existing --nullify-plaintext
   ```
   *(Kedua perintah bersifat idempoten dan wajib dipastikan bersih karena fallback plaintext API key kini telah dipensiunkan penuh.)*
4. **Konfigurasi Supervisor Worker Queue:**
   - Jalankan worker Redis dengan batas waktu selaras `retry_after = 1300`:
     ```bash
     php artisan queue:work redis --sleep=3 --tries=3 --timeout=1200 --max-time=3600
     ```
5. **Konfigurasi Cron Scheduler Laravel (Wajib Aktif Setiap Menit):**
   ```cron
   * * * * * cd /path/to/pintu-madrasah && php artisan schedule:run >> /dev/null 2>&1
   ```
   Memastikan eksekusi otomatis `outbox:process --limit=100` (tiap menit), `emis:cleanup-import-sessions` (harian `01:30`), `backup:run --keep=7` (harian `02:00`), dan `pintu:reminders` (harian `07:00`).
6. **Optimasi Cache Produksi:**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

---

## 11. Kesimpulan Kesiapan Menuju WP0.6 — Hybrid Architecture Foundation

Berdasarkan verifikasi menyeluruh atas kode sumber, skema database, kebijakan Data Ownership & EMIS SSOT, keamanan API Gateway `/api/v1` & Transactional Outbox Webhook v2, matriks RBAC 7 role / 56 permission, serta kelulusan penuh seluruh pengujian otomatis pada **SQLite** dan **MySQL 8 + Redis 7 (`phpredis`)**:

> **KEPUTUSAN AUDIT: LAYAK LANJUT (GO) KE WP0.6 — HYBRID ARCHITECTURE FOUNDATION.**

Fondasi monorepo inti **PINTU MADRASAH** kini stabil, terkunci sebagai SSOT produksi yang tahan terhadap *overwrite* tidak sah maupun eskalasi hak istimewa, memiliki kontrak integrasi `/api/v1` dan *outbox* webhook yang andal untuk dikonsumsi aplikasi satelit, serta siap memasuki tahap **WP0.6 — Hybrid Architecture Foundation** setelah Pull Request WP0.5.14 ditinjau dan digabungkan ke `main`.

---

## 12. Addendum Pasca-Audit — WP0.5.14.3.2 (Google Drive Metadata Conflict & Reconciliation Timeout Hardening)

*Baseline:* `a4bc764488abfea2a9a491443b66569dbebcf876` (pasca-merge PR #12 rangkaian WP0.5.14.1–WP0.5.14.3.1).

1. **Integritas Metadata Conflict (`metadata_conflict` — Fail-Closed Non-Transient):**
   - Pada `GoogleDriveService::lookupFileByIdempotencyKey()`, kandidat file yang memiliki `appProperties.pintu_idempotency_key` sama tetapi `pintu_doc_type` atau `pintu_doc_id` berbeda **tidak lagi dilewati (`continue`)** menuju `NOT_FOUND`.
   - Kondisi tersebut kini dicatat sebagai `Log::error` (tanpa credential, token, atau PII) dan mengembalikan `GoogleDriveLookupResult::error(reason: 'metadata_conflict', transient: false)`.
   - Baik `uploadFileIdempotent()` maupun `reconcileAfterUploadFailure()` langsung melempar `GoogleDriveLookupException` (`reason = 'metadata_conflict'`, `transient = false`) tanpa memanggil `files->create()`, sehingga tidak ada upload baru (`0` HTTP POST) yang dapat terjadi saat terjadi konflik identitas.
2. **Tri-State Lookup (`FOUND` / `NOT_FOUND` / `LOOKUP_ERROR`):**
   - **`FOUND`**: kandidat memiliki `pintu_idempotency_key`, `pintu_doc_type`, dan `pintu_doc_id` yang seluruhnya cocok; file dikembalikan dan upload baru tidak dijalankan.
   - **`NOT_FOUND`**: panggilan API berhasil, respons valid, dan benar-benar tidak ada kandidat dengan `pintu_idempotency_key` tersebut; hanya status ini yang mengizinkan upload baru.
   - **`LOOKUP_ERROR`**: mencakup kegagalan jaringan/timeout/HTTP 401/403/429/5xx, respons tidak valid, maupun konflik integritas (`metadata_conflict`); selalu bersifat *fail-closed* dan tidak pernah diperlakukan sebagai `NOT_FOUND`.
3. **Hard Wall-Clock Deadline Berbasis Monotonic Clock pada Rekonsiliasi:**
   - `GoogleDriveService::reconcileAfterUploadFailure()` menggunakan jam monotonik (`hrtime(true) / 1_000_000_000`) untuk menghitung deadline `deadline = start + reconcile_max_total_seconds`.
   - Sebelum setiap HTTP lookup, sisa waktu (`remaining = deadline - now`) dihitung. Jika sisa waktu `< 0.05` detik atau jeda backoff melebihi deadline, rekonsiliasi berhenti tanpa memulai percobaan baru.
   - Setiap request `files->listFiles()` dijalankan melalui `withScopedHttpTimeout()` yang mengklon sementara Guzzle client (mempertahankan `HandlerStack` & konfigurasi asli) dengan `timeout = min(http_timeout, remaining)` dan `connect_timeout = min(http_connect_timeout, timeout)`, lalu memulihkan client asli pada blok `finally`.
   - Jika deadline habis tanpa konfirmasi `FOUND`, dilempar `GoogleDriveLookupException` (`reason = 'reconciliation_inconclusive'`, `transient = true`) agar retry/recovery queue yang ada menanganinya tanpa upload ulang langsung.
4. **Keseimbangan Request Timeout, Job Timeout, dan Lock TTL:**
   - Default produksi: `GOOGLE_DRIVE_HTTP_CONNECT_TIMEOUT=15`, `GOOGLE_DRIVE_HTTP_TIMEOUT=120`, `GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS=15`, `UploadToGoogleDriveJob::$timeout = 210` detik, `GOOGLE_DRIVE_LOCK_TTL=240` detik (`resolveLockTtl()` menegakkan batas bawah `max($configuredTtl, $httpTimeout + $reconcileMaxSeconds + 60, $jobTimeout + 30)`).
   - Dengan demikian satu siklus upload + rekonsiliasi maksimal `120 + 15 = 135` detik, tetap di bawah job timeout `210` detik dan lock TTL `240` detik (ditambah heartbeat lease `refreshLeaseIfOwned()` + fencing token).
5. **Konfigurasi Produksi Wajib & Catatan Effectively-Once:**
   - Wajib menyetel `GOOGLE_DRIVE_LOCK_STORE=redis`, `GOOGLE_DRIVE_HTTP_CONNECT_TIMEOUT=15`, `GOOGLE_DRIVE_HTTP_TIMEOUT=120`, `GOOGLE_DRIVE_RECONCILE_MAX_ATTEMPTS=3`, `GOOGLE_DRIVE_RECONCILE_INITIAL_DELAY_MS=500`, `GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS=15`, `GOOGLE_DRIVE_LOCK_TTL=240`, `GOOGLE_DRIVE_RETRY_UNTIL_MINUTES=30`, serta `GOOGLE_DRIVE_SHARED_DRIVE_ID` bila memakai Shared Drive.
   - Mekanisme ini memberikan jaminan **effectively-once** (bukan *exactly-once* absolut). File arsip lama yang diunggah sebelum penerapan metadata identitas `appProperties` (`pintu_idempotency_key`, `pintu_doc_type`, `pintu_doc_id`) tidak dapat dibuktikan valid oleh lookup dan **tidak boleh otomatis dianggap sebagai file yang valid**; file legacy tersebut memerlukan investigasi atau rekonsiliasi metadata terpisah.
   - Regresi dibuktikan oleh `tests/Feature/Wp051432GdriveIntegrityTimeoutTest.php` (28 skenario: A1–A5, B1–B5, A–J identitas metadata, dan C1–C8 lock TTL).
6. **Addendum WP0.5.14.3.2.1 — Missing Metadata Integrity Hardening:**
   - `GoogleDriveService::classifyMetadataIntegrity()` mewajibkan `pintu_doc_type` dan `pintu_doc_id` selalu tersedia dan tidak kosong pada setiap kandidat dengan `pintu_idempotency_key` yang cocok. Metadata yang hilang/kosong **bukan** kecocokan implisit dan tidak pernah menghasilkan `FOUND`.
   - Reason dibedakan secara eksplisit: `metadata_incomplete` untuk metadata identitas hilang/kosong, dan `metadata_conflict` untuk metadata tersedia tetapi berbeda. Keduanya merupakan `LOOKUP_ERROR` dengan `transient = false`.
   - `detectMetadataConflicts()` dan `matchesExpectedMetadata()` didelegasikan ke klasifikasi yang sama agar tidak ada jalur yang fail-open.

   | Kondisi kandidat (idempotency key cocok) | Hasil |
   |---|---|
   | `pintu_doc_type` dan `pintu_doc_id` lengkap serta sama dengan metadata yang diharapkan | `FOUND` |
   | `pintu_doc_type` atau `pintu_doc_id` tersedia tetapi berbeda | `LOOKUP_ERROR` / `metadata_conflict` |
   | `pintu_doc_type` atau `pintu_doc_id` hilang atau kosong | `LOOKUP_ERROR` / `metadata_incomplete` |
   | Pencarian berhasil dan tidak ada kandidat dengan idempotency key tersebut | `NOT_FOUND` |
   | Google Drive API error (timeout/jaringan/401/403/429/5xx/respons invalid) | `LOOKUP_ERROR` |

   - Semua kasus `metadata_conflict` dan `metadata_incomplete` menghentikan proses sebelum `files->create()`, sehingga jumlah HTTP POST upload = `0` (dan pada rekonsiliasi tidak ada upload kedua).
   - File legacy tanpa metadata identitas lengkap tidak dianggap valid secara otomatis dan harus melalui investigasi/rekonsiliasi metadata terpisah.

7. **Addendum WP0.5.14.3.2.2 — Lock TTL / Job Timeout Alignment:**
   - `UploadToGoogleDriveJob::resolveLockTtl()` menghitung TTL minimum dari tiga batas:
     `max(max(1, $configuredTtl), max(15, $httpTimeout) + max(1, min(30, $reconcileMaxSeconds)) + 60, max(1, $jobTimeout) + 30)`.
   - Batas pertama menghormati `GOOGLE_DRIVE_LOCK_TTL` yang lebih besar. Batas kedua menjamin lock bertahan melewati satu siklus HTTP upload + rekonsiliasi beserta margin `60` detik. Batas ketiga menjamin lock selalu lebih panjang daripada `UploadToGoogleDriveJob::$timeout` dengan margin `30` detik, termasuk bila job timeout dinaikkan.
   - Contoh default: `http_timeout = 120`, `reconcile_max_total_seconds = 15`, `job_timeout = 210`, `configured_ttl = 240` menghasilkan `max(240, 195, 240) = 240` detik. Jika job timeout dinaikkan menjadi `300`, hasilnya `330` detik. Jika `configured_ttl = 500`, nilai tersebut tetap dihormati.
   - Distributed lock, fencing token, pemeriksaan kepemilikan sebelum commit, dan pelepasan lock kondisional tetap menjadi mekanisme utama perlindungan worker. TTL yang lebih panjang mencegah lock kedaluwarsa terlalu cepat; fencing tetap mencegah worker basi menimpa hasil worker baru.
   - Heartbeat `refreshLeaseIfOwned()` dijalankan sebelum `ensureFolderPath()` dan sebelum `uploadFileIdempotent()`, tetapi **tidak** dapat berjalan selama HTTP request blocking di dalam upload maupun rekonsiliasi. Karena itu formula TTL harus mencakup worst-case HTTP + rekonsiliasi + margin. Operator juga wajib memastikan timeout worker queue `>= UploadToGoogleDriveJob::$timeout`.
   - Regresi dibuktikan oleh 8 skenario `C1–C8` pada `tests/Feature/Wp051432GdriveIntegrityTimeoutTest.php` (default, configured TTL lebih besar, batas HTTP + rekonsiliasi, batas job timeout, job timeout dinaikkan, configured TTL dominan, konfigurasi tidak valid/terlalu rendah, dan clamp rekonsiliasi maksimum).

8. **Addendum WP0.5.14.3.3 — Recovery Scheduler & Lookup Pagination Hardening:**
   - **Recovery fairness:** `documents:recover-stuck-gdrive` kini memakai cursor berputar `(updated_at, id)` yang disimpan di cache, batas percobaan `GOOGLE_DRIVE_RECOVERY_MAX_ATTEMPTS` (default 5, clamp 1–20), dan cooldown eksponensial `GOOGLE_DRIVE_RECOVERY_COOLDOWN_SECONDS` / `GOOGLE_DRIVE_RECOVERY_MAX_COOLDOWN_SECONDS` (default 300s / 3600s). Dokumen yang gagal berulang tidak lagi menahan batch berikutnya, sementara `upload_retries` tetap menjadi sumber kebenaran durable. Tidak ada migrasi baru.
   - **Observability:** satu ringkasan log per run memuat `found`, `dispatched`, `skipped`, `busy`, `cooldown`, `missing_archive`, `failed`, `needs_operator`, `newly_exhausted`, `exhausted`, `reasons`, dan `cursor_wrapped`. `operator_document_ids` (maksimum 10 ID) diisi dari seluruh dokumen exhausted, termasuk yang sudah mencapai batas pada run sebelumnya, tanpa credential, token, PII, atau isi dokumen. Re-upload submission baru juga mereset `upload_retries` ke `0` saat status kembali `processing`.
   - **Lookup pagination:** `lookupFileByIdempotencyKey()` membaca seluruh halaman hingga `nextPageToken` habis. `NOT_FOUND` hanya dikembalikan setelah halaman terakhir diperiksa. `FOUND` tetap mensyaratkan `pintu_idempotency_key`, `pintu_doc_type`, dan `pintu_doc_id` lengkap serta cocok.
   - **Batas dan fail-closed:** `GOOGLE_DRIVE_LOOKUP_PAGE_SIZE` default 100 dan `GOOGLE_DRIVE_LOOKUP_MAX_PAGES` default 20 (clamp 1–100). Setiap lookup juga memiliki total budget `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` (default 60, clamp efektif 0,05–300), sehingga pre-upload lookup tidak dapat berjalan hingga `20 × 120` detik. Token tidak valid/berulang menghasilkan `LOOKUP_ERROR` / `pagination_token_invalid` (non-transient); batas halaman tercapai menghasilkan `LOOKUP_ERROR` / `pagination_limit_exceeded` (transient); deadline lookup/rekonsiliasi habis menghasilkan `LOOKUP_ERROR` / `lookup_deadline_exceeded` (transient). Semua kasus tersebut tidak pernah melakukan upload baru.
   - **Regresi:** 22 skenario pada `tests/Feature/Wp051433GdriveRecoveryPaginationTest.php` (11 recovery + 11 pagination) dan seluruh suite Google Drive sebelumnya tetap hijau. Detail lengkap ada di `docs/audits/WP0.5.14.3.3-GDRIVE-RECOVERY-PAGINATION-HARDENING.md`.
