# Backlog Pintu Madrasah — per 18 Des 2026 (rekonsiliasi dengan `PINTU-ROADMAP.md` v1.0 & `IMPLEMENTATION-PLAN.md`)

## ✅ Selesai (Sprint 5 + WP0.5–WP17 + WP0.5.10–WP0.5.14.3.4 Final Technical Audit & Corrective Patches)
- **WP0.5.14.3.4 — Google Drive Re-upload Integrity & Recovery Concurrency Hardening (MERGED 18 Des 2026, squash `028e14bbf268b00023f842e6411a0d5a4261e8bb`, PR #15; `docs/audits/WP0.5.14.3.4-REMEDIATION-REPORT.md` §F.5–F.7, `docs/audits/WP0.5.14.3.4.3-FINAL-CODE-REVIEW.md`, `docs/audits/WP0.5.14.3.4.5-FINAL-INDEPENDENT-REVIEW.md`, `Wp051434GdriveRemediationTest`, `Wp0514345AuditVerificationTest`):** Re-upload kini menaikkan `upload_version` dan memakai idempotency key berversi (`:v{n}`) sehingga file Drive versi lama tidak lagi dianggap sebagai hasil upload baru; pointer versi lama disimpan (`previous_gdrive_file_id`/`previous_gdrive_view_url`/`superseded_at`) tanpa menghapus file Drive. Arsip lokal version-scoped (`archives/student_document/{id}/v{n}.{ext}`) tanpa fallback lintas versi. Job AI & job Drive membawa snapshot versi + dispatch token (`gdrive_dispatch_token`/`gdrive_dispatched_at`, migrasi aditif `2026_12_08_000001_*`) dan fail closed untuk payload legacy tanpa identitas. Kegagalan upload diklasifikasikan (`failure_stage`/`failure_reason`) dan hanya `drive`+`drive_transient` yang dipulihkan otomatis; kegagalan permanen/validasi/AI/arsip hilang tampil sebagai `needs_operator`. Scheduler recovery melakukan klaim kondisional (CAS) sebelum dispatch, mengembalikan klaim bila dispatch gagal, reaper `pending` berbasis receipt dengan floor cutoff turunan queue + queue-presence guard (driver database), dan counter terpisah `recovery_attempts` (dispatch diklaim) vs `pre_dispatch_failures` (migrasi aditif `2026_12_17_000001_*`). Retry manual dirutekan per tahap kegagalan. Redaksi log terpusat (`SensitiveDataRedactor`). Bukti konkurensi lintas-proses nyata (2 proses artisan, MySQL 8 + Redis) dijalankan di CI (`tests/Concurrency/redis_recovery_concurrency.php`, step "Cross-process recovery concurrency"). Remediasi .4.2 menutup temuan C.1–C.13 (lihat `docs/audits/WP0.5.14.3.4-REMEDIATION-REPORT.md` §F.5–F.7) → audit independen .4.3 menemukan 5 temuan (VI-01 HIGH, RC-01/SEC-01 MEDIUM, RC-02/CONC-01 LOW) → seluruhnya diremediasi di .4.4 → review independen .4.5 memutuskan READY FOR FINAL APPROVAL → gate pre-merge lulus → di-merge atas persetujuan eksplisit pemilik repository. CI 4/4 PASS pada head PR dan pada `main` pasca-merge (run `50237042460`). **Catatan deploy:** migrasi aditif `2026_12_03_000001_*`, `2026_12_08_000001_*`, dan `2026_12_17_000001_*` **belum dijalankan di produksi** — wajib melalui pipeline deploy normal (`php artisan migrate`) pada rilis berikutnya.
- **WP0.5.14.3.3 — Recovery Scheduler & Lookup Pagination Hardening (`docs/audits/WP0.5.14.3.3-GDRIVE-RECOVERY-PAGINATION-HARDENING.md`, `Wp051433GdriveRecoveryPaginationTest`):** `documents:recover-stuck-gdrive` kini memakai cursor berputar `(updated_at, id)`, batas percobaan `GOOGLE_DRIVE_RECOVERY_MAX_ATTEMPTS` (default 5), cooldown eksponensial `GOOGLE_DRIVE_RECOVERY_COOLDOWN_SECONDS`/`GOOGLE_DRIVE_RECOVERY_MAX_COOLDOWN_SECONDS`, probe upload lock, update kondisional, serta ringkasan observability (`found`, `dispatched`, `skipped`, `busy`, `cooldown`, `missing_archive`, `failed`, `needs_operator`, `exhausted`, `reasons`, `cursor_wrapped`) sehingga dokumen gagal berulang tidak lagi menahan batch dan dokumen exhausted dapat diidentifikasi operator; `GoogleDriveService::lookupFileByIdempotencyKey()` kini membaca seluruh halaman `nextPageToken` dengan batas `GOOGLE_DRIVE_LOOKUP_PAGE_SIZE` (100) dan `GOOGLE_DRIVE_LOOKUP_MAX_PAGES` (20) serta total budget `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` (60 detik), sehingga `NOT_FOUND` hanya setelah semua halaman diperiksa, sementara token tidak valid/berulang (`pagination_token_invalid`), batas halaman (`pagination_limit_exceeded`), deadline lookup/rekonsiliasi (`lookup_deadline_exceeded`), error API, dan metadata tidak lengkap/berbeda selalu `LOOKUP_ERROR` tanpa upload baru; re-upload submission baru mereset `upload_retries` ke `0`, ID dokumen exhausted tetap tersedia lintas run, tidak ada migrasi baru, dan kontrak publik tetap dipertahankan
- **WP0.5.14.3.2.2 — Lock TTL / Job Timeout Alignment (`docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`, `Wp051432GdriveIntegrityTimeoutTest`):** `UploadToGoogleDriveJob::resolveLockTtl()` kini menegakkan `max(configured_ttl, http_timeout + reconcile_max_total_seconds + 60, job_timeout + 30)` sehingga Redis distributed lock selalu lebih panjang daripada `UploadToGoogleDriveJob::$timeout` (default `210`s) dengan margin `30`s, tetap menghormati `GOOGLE_DRIVE_LOCK_TTL` yang lebih besar, dan tidak pernah lebih pendek dari kebutuhan HTTP upload + rekonsiliasi; fencing token, ownership validation, conditional commit, serta heartbeat lease tetap dipertahankan, dengan batasan terdokumentasi bahwa heartbeat tidak berjalan selama HTTP request blocking
- **WP0.5.14.3.2.1 — Missing Metadata Integrity Hardening (`docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`, `Wp051432GdriveIntegrityTimeoutTest`):** `GoogleDriveService::classifyMetadataIntegrity()` mewajibkan `pintu_doc_type` dan `pintu_doc_id` selalu tersedia dan tidak kosong pada kandidat dengan `pintu_idempotency_key` yang cocok, sehingga metadata identitas hilang/kosong menghasilkan `LOOKUP_ERROR` (`reason: metadata_incomplete`, `transient: false`) dan metadata berbeda menghasilkan `LOOKUP_ERROR` (`reason: metadata_conflict`) — tidak pernah `FOUND`/`NOT_FOUND` dan tidak pernah memicu upload baru (`0` HTTP POST); file legacy tanpa metadata identitas lengkap tidak dianggap valid otomatis dan memerlukan rekonsiliasi terpisah
- **WP0.5.14.3.2 — Corrective Patch: Google Drive Metadata Conflict & Reconciliation Timeout Hardening (`docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`, `Wp051432GdriveIntegrityTimeoutTest`):** Penanganan konflik metadata `pintu_doc_type`/`pintu_doc_id` pada `GoogleDriveService::lookupFileByIdempotencyKey()` sebagai *integrity error* `LOOKUP_ERROR` (`reason: metadata_conflict`, `transient: false`) yang langsung menghentikan proses tanpa jatuh ke `NOT_FOUND` maupun memicu upload baru, serta penegakan *hard wall-clock deadline* berbasis monotonic clock (`hrtime`) pada `reconcileAfterUploadFailure()` dengan per-request Guzzle `timeout`/`connect_timeout` clamping (`withScopedHttpTimeout`) agar HTTP lookup tidak pernah melampaui `reconcile_max_total_seconds` dan selaras dengan job timeout (`210`s) serta lock TTL (`240`s)
- **WP0.5.14.3.1 — Corrective Patch: Google Drive Idempotency Lookup & Reconciliation Hardening (`docs/audits/WP0.5.14.3.1-GDRIVE-LOOKUP-HARDENING.md`, `Wp051431GdriveLookupHardeningTest`):** Pemisahan eksplisit status lookup Google Drive (`FOUND`, `NOT_FOUND`, `LOOKUP_ERROR` via `GoogleDriveLookupResult` & `GoogleDriveLookupException`) secara *fail-closed* agar timeout/401/403/429/5xx/invalid response tidak pernah memicu upload baru, pencarian lintas folder berbasis `appProperties.pintu_idempotency_key` tanpa filter `in parents` dengan dukungan Shared Drive & verifikasi identitas anti-mismatch, serta rekonsiliasi berbatas ber-exponential backoff pasca-timeout untuk menangani *eventual consistency* Google Drive
- **WP0.5.14.3 — Corrective Patch: Google Drive Upload Concurrency & Recovery Hardening (`docs/audits/WP0.5.14.3-CORRECTIVE-PATCH.md`, `Wp05143GdriveConcurrencyRecoveryTest`):** Penguatan distributed lock + fencing token + heartbeat perpanjangan lease (termasuk Lua atomic compare-and-expire pada Redis) yang disinkronkan dengan timeout HTTP Guzzle (`120`s) dan job timeout (`210`s < lock TTL `240`s), kebijakan retry tahan lock contention (`$tries = 0`, `$maxExceptions = 3`, `retryUntil` 30 menit), pola idempotensi Google Drive *effectively-once* berbasis `appProperties` (`pintu_idempotency_key`) + rekonsiliasi pasca-timeout, serta command scheduler otomatis `documents:recover-stuck-gdrive` (setiap 5 menit) untuk memulihkan dokumen tertahan `ai_completed` secara idempoten
- **WP0.5.14.2 — Corrective Patch: Google Drive Dispatch Retry Integrity (`docs/audits/WP0.5.14.2-CORRECTIVE-PATCH.md`, `Wp05142GdriveDispatchRetryTest`):** Pemisahan state persisten fase AI (`ai_completed`) vs fase dispatch/upload Google Drive (`pending`/`uploading`/`uploaded`) pada `StudentDocument` & `ProcessStudentDocumentJob` disertai lock dispatch idempoten + conditional update, perlindungan penuh status `uploading`/`uploaded` dari redelivery/callback `failed()`, serta lock & pengecekan `isAlreadyUploaded()` pada `UploadToGoogleDriveJob` untuk mencegah upload duplikat
- **WP0.5.14.1 — Post-Audit Corrective Patch (`docs/audits/WP0.5.14.1-CORRECTIVE-PATCH.md`, `Wp05141CorrectivePatchTest`):** Penutupan dua temuan review pasca-WP0.5.14: (1) atomisitas transaksi DB (`DB::transaction()` + `lockForUpdate()`), *idempotency guard* dokumen terproses, dan deduplikasi `EmisReconciliationService::recordOutboundUpdateTask()` per `(entity_type, entity_id, source_type, source_id)` pada `ProcessStudentDocumentJob` agar retry tidak pernah menghilangkan maupun menggandakan outbound EMIS task; (2) penyelarasan implementasi aktual `RunBackup.php` untuk `mysqldump` memakai `Symfony\Component\Process\Process` (`--defaults-extra-file` bermode `0600`, `--single-transaction --quick --routines --triggers`, timeout `600`s, pemisahan `stderr`, redaksi password DB pada log/console) serta sinkronisasi catatan koreksi pada `docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`
- **WP0.5.14 — Final Technical Audit (`docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md`, `Wp0514FinalTechnicalAuditTest`):** Audit teknis menyeluruh pra-WP0.6 atas arsitektur, Data Ownership/EMIS SSOT, konkurensi & retensi sesi import EMIS GTK, API Gateway `/api/v1` & Webhook Outbox v2, RBAC 7 role/56 permission, integritas database SQLite & MySQL 8, serta operasional queue/backup/rotasi secret; penutupan 2 temuan `CRITICAL`, 10 `HIGH`, dan 4 `MEDIUM` (termasuk penguncian permission tata kelola/break-glass di `RoleController`, penghapusan sharing publik `anyone` Google Drive pada backup & dokumen privat, penghapusan fallback plaintext API key, penegakan permission granular rute tulis web, isolasi permission & anti-oracle NIK di `/api/search`, perbaikan backup `mysqldump`/`VACUUM INTO`, kenaikan `retry_after` queue ke `1300` detik, migrasi 33 pemanggilan `env()` ke `config()`, dan suite regresi 15 skenario)
- **WP0.5.11–WP0.5.13.2 — Scoped Integration Tokens, Paged EMIS GTK Import Concurrency, & Retention (`IntegrationToken`, `EnsureEmisAbility`, `EmisImportSessionService`, `CleanupEmisImportSessionsCommand`):** Token integrasi ber-ability granular & *deny-by-default*, sesi import EMIS GTK bertahap dengan `payload_hash` SHA-256 idempoten, deteksi konflik `409`, `lockForUpdate` lintas SQLite/MySQL 8, finalisasi ber-batch dengan lease heartbeat & pemulihan lease basi, sanitasi PII terpusat (`EmisPiiSanitizer`), serta pembersihan terjadwal payload gagal & metadata sesi terminal
- **WP0.5.10 — Data Ownership Enforcement (`config/data_ownership.php`, `DataOwnershipService`, `EmisController`, `EmisReconciliationService`):** Kunci mutasi EMIS di mode produksi (`PINTU_LIFECYCLE_MODE=production` memblokir `POST /api/emis*/commit`, `CommitEmisStagingJob`, `CommitEmisGtkStagingJob`, & `commitEmisDetail`), prosedur *Break-Glass Migration* ber-permission khusus (`break_glass_emis_import`), penutupan bypass edit langsung GTK pada `PUT /gtk/{staff}` (`change_policy === 'direct' && !approval_required`), isolasi tegas domain `/api/emis/*` (`student`) vs `/api/emis-gtk/*` (`staff`) beserta masking snapshot PII, kewajiban `StudentDocument` berstatus `verified`, serta pelestarian baris staging `committed` dan snapshot rekonsiliasi
- **Data Ownership SSOT & Tata Kelola EMIS (`config/data_ownership.php`, `EmisReconciliationService`):** PINTU MADRASAH sebagai Single Source of Truth (SSOT) untuk master data Siswa, GTK, dan Akademik saat produksi; pemisahan tegas Import Awal (`emis_import_batches` anti-overwrite produksi), Rekonsiliasi Non-Destruktif (`emis_reconciliation_items` dengan klasifikasi `same`, `different`, `pintu_only`, `emis_only`, `needs_review`), dan Antrean Pembaruan Outbound EMIS (`emis_update_tasks`)
- **API Gateway v1 & Transactional Outbox Webhook v2:** Key SHA-256 `pm_live_` tanpa fallback global key maupun fallback plaintext, scopes `students:identifiers` / `students:pii` / `staff:pii`, allowlist nested Resource, `Idempotency-Key`, Swagger, `lease_token` fencing, enkripsi secret webhook, kewajiban `ApiClient` aktif ber-scope PII untuk `include_pii=true`, proteksi SSRF outbound `WebhookUrlGuard` dengan verifikasi transport cURL *fail-closed* & IP pinning `CURLOPT_RESOLVE`, sanitasi PII rekursif, retry dead-letter `max_attempts` via `--retry-failed`, dan pengujian paralel multi-proses Redis queue worker
- **Layanan Mandiri GTK & Workflow Persetujuan 2 Tingkat:** Pengajuan mandiri GTK (dengan kewajiban dokumen pendukung pada perubahan identitas berisiko tinggi) → Verifikasi Kaur TU → Persetujuan Kepala Madrasah (dengan `lockForUpdate` anti-race-condition, pemisahan Admin Teknis dari pejabat penyetuju, penerapan langsung ke Master PINTU, pencatatan `EmisUpdateTask` outbound, & notifikasi `DB::afterCommit`)
- **RBAC Spatie Terpadu & Integritas Modul Tata Kelola:** 7 role resmi, 56 permission granular, penyaringan arsip digital berbasis SQL pra-limit (`ArchiveService::applyViewableScope()`), penguncian transaksi atomik pada finalisasi PKKM (`PkkmController::finalize()`) dan pengesahan/revisi notulen rapat (`MeetingController::approveMinutes()` & `reviseMinutes()`)
- BK, PPDB publik, ekspor RDM (CSV), backup otomatis + rotasi `APP_KEY` idempoten, folder Drive
- QR verifikasi publik (`/verify/{token}`)

## 🗺️ Kecocokan dengan Roadmap (`PINTU-ROADMAP.md` v1.0, 19 Nov 2026)

Roadmap mendokumentasikan gelombang produk (Gelombang 1–3) dan modul target. Seri WP0.5–WP0.5.14.3.4 pada backlog ini adalah seri eksekusi operasional (bukti: riwayat merge PR #1–#15), sedangkan `IMPLEMENTATION-PLAN.md` memakai penomoran WP0–WP9 untuk gelombang yang sama. Penomoran WP0.11/WP0.12/WP0.13 adalah modul produk yang hanya direncanakan di backlog ini (ruang lingkup WP0.12 diformalkan di PR #7). Acuan gelombang roadmap adalah `PINTU-ROADMAP.md` + `IMPLEMENTATION-PLAN.md`; backlog ini adalah pelacak operasional.

### Gelombang 1 — fondasi dan integrasi inti (roadmap §32)
Status: **selesai berdasarkan bukti yang tersedia.**
- Verifikasi ulang temuan audit + perbaikan kritis/keamanan → WP0.5.14 Final Technical Audit (PR #8: 2 CRITICAL, 10 HIGH, 4 MEDIUM ditutup).
- MySQL 8 + Redis stabil → matriks CI "Tests (MySQL 8 + Redis)" hijau di `main` (run `50237042460`).
- RBAC terpadu → Spatie 7 role/56 permission (lihat entri Selesai di atas).
- Master data + aturan data owner → WP0.5.10 (Data Ownership SSOT) + WP0.5.11–WP0.5.13.2 (EMIS GTK).
- API v1, standar response/idempotency, hash API key (SHA-256 `pm_live_`, tanpa fallback plaintext) → entri API Gateway v1.
- Endpoint EMIS diamankan → token ber-scope, `EnsureEmisAbility`, mode lifecycle produksi.
- Layanan mandiri GTK + workflow Kaur TU → Kepala Madrasah → controller `StaffSelf`/`StaffChangeRequest`/`StaffVerification`/`StaffApproval`.
- Event staff + webhook andal → entri Transactional Outbox v2.
- Dokumentasi OpenAPI → l5-swagger + step CI "Validate OpenAPI generation".
- Struktur organisasi/unit kerja → `OrganizationController` tersedia; kelengkapan per sub-modul (masa berlaku, riwayat pergantian pejabat) belum diaudit — perlu verifikasi sebelum ditandai selesai penuh.

### Gelombang 2 — administrasi paperless (roadmap §33)
Status: **modul tersedia di repository; backlog belum melacak kelengkapan per sub-modul.**
Bukti (controller/route): Archive + ArchiveCategory (arsip kelembagaan/GTK/siswa/program), Program + Pkkm (program kerja & PKKM), Meeting + Announcement + Calendar (rapat/notulen/pengumuman/kalender), Statistik + Print + FormCetak (pelaporan & cetak), Leger (leger: index/export/grade/formula).
Catatan: kriteria selesai roadmap (pengingat dokumen/tenggat, riwayat akses, retensi) belum diaudit — diperlukan audit kelengkapan Gelombang 2 sebelum dinyatakan tuntas.

### Gelombang 3 — ekosistem terpadu (roadmap §34)
Status: **belum dikerjakan/ditahan.** Integrasi PTSP, SIPSMAD, E-Surat, RDM, E-Learning, Sarpras, dan SSO belum masuk backlog. Item kerabat: "WhatsApp Gateway (setelah PTSP/webhook matang)" (Ditahan) dan "Agregasi SIMPEG otomatis untuk TPG" (Tier rendah).

### Keputusan yang masih memerlukan konfirmasi pemilik (roadmap §X)
Sepuluh butir roadmap §X (kewenangan field GTK, field yang boleh diajukan pegawai, delegasi persetujuan, struktur jabatan/approver resmi, command tulis aplikasi satelit, field PII yang boleh dibaca, retensi arsip/log, kebijakan SSO, dukungan API resmi RDM/EMIS/E-Learning, RPO/RTO) belum tercatat di backlog ini dan tidak boleh diputuskan diam-diam oleh agent — menunggu konfirmasi pemilik.

## 🔴 Tier menengah (belum dikerjakan)
- [x] QR biodata (8e87678)
- [ ] Tempel QR di kartu ujian (sisa QR biodata)
- [ ] Bulk print biodata 1 bundel/kelas
- [ ] Paket ujian: label bangku, daftar hadir pengawas, berita acara
- [ ] Simpan persisten denah tempat duduk + cetak resmi — halaman `SeatLayout.tsx` sudah ada; verifikasi persistensi penyimpanan + cetak resmi
- [ ] Cetak lembar disposisi surat
- [ ] Throttle kuota Gemini + tombol manual override
- [x] Edit terkontrol data GTK & Siswa — DONE (PINTU sebagai SSOT produksi + Layanan Mandiri GTK + Persetujuan 2 Tingkat + Rekonsiliasi & Antrean Pembaruan Outbound EMIS)
- [ ] SKL + transkrip massal kelas 9
- [ ] Cetak leger wali kelas (PDF) — modul leger sudah tersedia (`LegerController`: index/export/grade/formula); verifikasi cakupan format cetak PDF wali kelas

## 🟡 Tier rendah (belum dikerjakan)
- [ ] Yatim/piatu + ekonomi ortu di demografi
- [ ] Nomor register/buku agenda mutasi cetak
- [ ] Smart Importer Excel EMIS (.xlsx cadangan)
- [ ] Preview in-app + secure proxy dokumen Drive
- [ ] Agregasi SIMPEG otomatis untuk TPG
- [ ] 1-click copy NISN + sync balik status PPDB→EMIS

## 🗺️ Roadmap Pengembangan Berikutnya

### WP0.12 — Scheduling Management (Manajemen Jadwal Pelajaran)
**Status:** Planned / Belum dikembangkan  
**Posisi roadmap:** Setelah WP0.11 Examination Management dan sebelum WP0.13 Alumni Management.  
**Menu:** Master Data → Jadwal Pelajaran.

**Tujuan:** Menyediakan pengelolaan jadwal pelajaran terpusat dengan menggunakan data master PINTU MADRASAH sebagai referensi utama.

**Ruang lingkup:**
- Pengaturan periode jadwal berdasarkan tahun ajaran dan semester.
- Penyusunan jadwal per rombongan belajar, hari, jam pelajaran, mata pelajaran, guru pengampu, dan ruang kelas.
- Pengaturan jam pelajaran, waktu istirahat, serta hari efektif.
- Tampilan jadwal berdasarkan rombel dan guru.
- Cetak dan ekspor jadwal.
- Status draft dan dipublikasikan, termasuk kontrol perubahan setelah jadwal diterbitkan.
- Riwayat perubahan jadwal dan pencatatan pengguna yang melakukan perubahan.

**Validasi wajib:**
- Guru tidak boleh dijadwalkan mengajar pada lebih dari satu rombel dalam waktu yang sama.
- Rombel tidak boleh memiliki lebih dari satu mata pelajaran pada waktu yang sama.
- Ruangan tidak boleh digunakan oleh lebih dari satu rombel pada waktu yang sama.
- Validasi rentang jam, hari, periode, dan data referensi harus dilakukan di sisi server.
- Deteksi bentrok harus memperhitungkan interval waktu yang saling tumpang tindih, bukan hanya kesamaan jam mulai.

**Integrasi dan kepemilikan data:**
- Guru pengampu mengambil referensi dari Master GTK.
- Mata pelajaran mengambil referensi dari Master Mata Pelajaran.
- Kelas dan rombel mengambil referensi dari modul Kelas dan Rombel.
- Periode mengambil referensi dari Tahun Ajaran dan semester.
- E-Learning dapat mengonsumsi jadwal melalui kontrak integrasi/API; PINTU tidak mengambil alih transaksi pembelajaran E-Learning.

**Catatan implementasi untuk agent:**
1. Sebelum membuat fitur, audit repository untuk memastikan tidak ada modul, tabel, route, atau komponen jadwal yang sudah tersedia.
2. Reuse relasi dan data master yang sudah ada; jangan membuat duplikasi data GTK, mata pelajaran, kelas, rombel, atau tahun ajaran.
3. Rancang skema agar jadwal dapat dikelola per periode dan perubahan jadwal yang sudah dipublikasikan tetap memiliki jejak audit.
4. Terapkan RBAC/permission sesuai peran pengelola jadwal dan audit seluruh perubahan penting.
5. Tambahkan feature tests untuk validasi bentrok guru, rombel, dan ruang, termasuk kasus jadwal yang saling bersinggungan.
6. Jangan mengimplementasikan guru piket sebagai bagian WP0.12 tanpa persetujuan dan penetapan ruang lingkup tersendiri.
7. Jangan membuat integrasi langsung yang melewati kontrak API atau mengambil alih kepemilikan transaksi E-Learning.

### Saran operasional lain (belum masuk urutan WP)
- [ ] Inventaris aset sarana (akreditasi)
- [ ] Presensi internal sementara (sambil menunggu SIPSMAD+RFID)

## ⏸️ Ditahan
- [ ] Perubahan UI premium menyeluruh (tunggu arahan desain)
- [ ] WhatsApp Gateway (setelah PTSP/webhook matang)


### WP0.6 — Hybrid Architecture Foundation (Prioritas arsitektur berikutnya)
**Status:** Proposed / Menunggu audit implementasi aktual; belum menjadi izin untuk langsung mengubah kode.  
**Tujuan:** Memastikan PINTU siap menjadi pusat master data dan integration hub bagi aplikasi satelit melalui kontrak API, webhook/event, antrean, serta mekanisme observability dan pemulihan yang konsisten.

**Prinsip arsitektur:**
- PINTU tetap menjadi pemilik *master data* yang telah ditetapkan; aplikasi satelit tetap menjadi pemilik data transaksi masing-masing.
- Integrasi antarsistem menggunakan kontrak API dan event/webhook yang terdokumentasi; hindari akses langsung ke database aplikasi lain.
- Pertahankan pola transactional outbox, idempotensi, retry yang terkendali, serta audit trail.
- Integrasi harus *fail-safe*: kegagalan sistem satelit tidak boleh merusak transaksi inti PINTU atau menyebabkan kehilangan event.
- SSO terpusat dan integrasi lintas aplikasi mengikuti keputusan arsitektur serta keputusan pemilik yang sudah/akan disahkan; agent tidak boleh menetapkan kebijakan yang masih menunggu konfirmasi.

**Tahapan kerja wajib:**
1. Audit repository pada branch `main` untuk memetakan API Gateway, Webhook Outbox, queue/worker, scheduler, integrasi Google Drive, mekanisme retry/recovery, logging, RBAC, dan audit trail yang sudah tersedia.
2. Buat matriks kondisi aktual: tersedia dan teruji, tersedia tetapi belum lengkap, belum tersedia, serta risiko/ketergantungan.
3. Hindari membuat ulang komponen yang sudah ada. Identifikasi gap berdasarkan bukti kode, route, migration, konfigurasi, dan test.
4. Susun spesifikasi teknis dan acceptance criteria untuk gap yang ditemukan; minta persetujuan sebelum implementasi yang mengubah perilaku atau kontrak integrasi.
5. Integrasikan hasil audit dan keputusan ke dokumentasi arsitektur serta backlog.

### WP0.6.1 — Integration Monitoring & Recovery Center
**Status:** Proposed / Prioritas fitur setelah audit WP0.6; belum masuk tahap implementasi.  
**Tujuan:** Menyediakan pemantauan terpusat atas kesehatan integrasi PINTU dan aplikasi satelit, serta sarana pemulihan operasional yang aman dan dapat diaudit.

**Ruang lingkup kandidat (ditetapkan final setelah audit):**
- **Integration Health:** status konektivitas/health check PINTU, PTSP, SIPSMAD, E-Surat, Google Drive, dan layanan terintegrasi lain yang benar-benar telah dikonfigurasi.
- **Webhook/Event Monitoring:** status event terkirim, tertunda, gagal, retry, waktu proses, endpoint tujuan, serta riwayat delivery.
- **Queue & Outbox Monitoring:** jumlah job/event pending, diproses, selesai, gagal, umur antrean tertua, percobaan, dan ringkasan backlog.
- **Recovery Center:** detail error yang telah disanitasi, riwayat percobaan, identitas event/job, tautan ke sumber transaksi bila aman, dan aksi retry terkontrol untuk item yang memenuhi syarat.
- **Audit & Access Control:** seluruh tindakan operator (terutama retry/replay) wajib memakai permission khusus dan tercatat dalam audit log.

**Batasan keselamatan:**
- Tidak menyediakan *mass retry/replay* tanpa batas, tanpa konfirmasi, atau tanpa pembatasan batch.
- Retry harus menghormati idempotency key, status terminal/permanen, backoff, batas percobaan, dan mekanisme lock/fencing yang sudah ada.
- Jangan menampilkan secret, token, kredensial, payload sensitif, atau PII secara berlebihan; gunakan redaksi dan prinsip least privilege.
- Health check tidak boleh mengubah data atau memicu transaksi pada sistem tujuan.
- Jangan mengklaim aplikasi satelit sehat hanya karena URL dapat dijangkau; definisikan health check sesuai kontrak tiap integrasi.

**Acceptance criteria awal:**
1. Status dan metrik hanya bersumber dari komponen/telemetri yang benar-benar tersedia; data yang belum diinstrumentasi ditandai belum tersedia, bukan diasumsikan sehat.
2. Operator dapat menelusuri event/job dari status hingga riwayat percobaan dan alasan kegagalan tanpa membuka secret atau data yang tidak berwenang.
3. Retry individual/batch terbatas hanya tersedia bagi role dengan permission eksplisit, dengan validasi eligibility, batas batch, konfirmasi, dan audit log.
4. Retry tidak menggandakan efek transaksi; idempotensi dan proteksi konkurensi yang ada tetap berlaku.
5. Kegagalan monitoring atau dashboard tidak menghambat pemrosesan transaksi utama dan worker.
6. Test mencakup status pending/sukses/gagal, retry yang eligible dan tidak eligible, otorisasi, redaksi data, audit trail, serta konkurensi/idempotensi.

**Catatan untuk coding agent:**
- Mulai dari audit dan laporan gap, bukan langsung membuat dashboard atau migration.
- Periksa implementasi API Gateway, Webhook Outbox v2, queue, scheduler, serta hardening Google Drive WP0.5.14.3.x dan WP0.5.14.3.4; reuse mekanisme yang sudah ada.
- Jangan menambahkan tabel/migration sebelum kebutuhan penyimpanan metrik dan retensi dibuktikan.
- Pisahkan observability dari kontrol operasional: monitoring bersifat read-only; aksi recovery berada di permission dan service layer tersendiri.
- Jangan mengubah kontrak API/webhook, kebijakan retensi, SSO, atau kewenangan aplikasi satelit tanpa keputusan pemilik.
