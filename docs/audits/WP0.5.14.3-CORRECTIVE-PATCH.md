# WP0.5.14.3 — Corrective Patch: Google Drive Upload Concurrency & Recovery Hardening

- **Tanggal:** 30 November 2026
- **Branch:** `fix/wp0-5-14-3-gdrive-concurrency-recovery`
- **Basis Commit:** `37f73b0de0ba0b3957dfde41a8ca25678e1de556` (WP0.5.14.2 / PR #10)
- **Terkait PR:** PR #9 (WP0.5.14.1, OPEN), PR #10 (WP0.5.14.2, OPEN)
- **Lingkup:** Penguatan konkurensi distributed lock, fencing lease, kebijakan retry lock contention, idempotensi upload Google Drive (*effectively-once*), dan mekanisme pemulihan otomatis (*automatic recovery*) untuk dokumen siswa yang tertahan pada status `ai_completed` tanpa perubahan skema database.

---

## 1. Ringkasan Masalah

Pada audit terhadap implementasi WP0.5.14.2 (`37f73b0`), ditemukan empat celah reliabilitas pada jalur upload Google Drive dan pemulihan dokumen siswa:

1. **Lock Kedaluwarsa & Ketiadaan Fencing (Temuan A):** `UploadToGoogleDriveJob` belum menetapkan `$timeout` eksplisit dan `GoogleDriveService` belum menetapkan timeout HTTP Guzzle. Jika upload melampaui TTL lock (`300` detik), worker baru dapat mengambil lock dan menyelesaikan upload, lalu worker lama yang baru selesai menimpa `gdrive_file_id` dan `gdrive_view_url` hasil worker baru tanpa pengecekan kepemilikan lease.
2. **Lock Contention Menghabiskan Kuota Retry (Temuan B):** Dengan `$tries = 3` dan `$this->release(30)` saat lock sibuk, tiga kali lock contention beruntun (90 detik) menghabiskan seluruh percobaan Laravel Queue, melempar `MaxAttemptsExceededException`, memicu `failed()`, dan menandai dokumen sebagai `'failed'` padahal worker pertama masih aktif mengunggah.
3. **Duplikasi File Google Drive Saat Respons HTTP Timeout (Temuan C):** Apabila Google Drive berhasil menyimpan file tetapi koneksi HTTP mengalami timeout sebelum worker menerima `gdrive_file_id`, retry job mengunggah file yang sama untuk kedua kalinya karena tidak ada metadata idempotensi yang diperiksa sebelum upload ulang.
4. **Ketiadaan Pemulihan Otomatis untuk Dokumen Tertahan `ai_completed` (Temuan D):** Dokumen yang telah menyelesaikan fase AI (`status = 'ai_completed'`) tetapi gagal pada tahap dispatch awal dan kehabisan retry `ProcessStudentDocumentJob` tidak memiliki proses scheduler periodik untuk menjadwalkan ulang `UploadToGoogleDriveJob` secara aman dan idempoten.

---

## 2. Akar Masalah yang Terbukti

| Temuan | Lokasi Kode (WP0.5.14.2) | Akar Masalah |
|---|---|---|
| **A — Lock Kedaluwarsa & Ketiadaan Fencing** | `app/Jobs/UploadToGoogleDriveJob.php:50-123`, `app/Services/GoogleDriveService.php:20-89` | `Google_Client` memakai Guzzle default tanpa `connect_timeout`/`timeout`, `UploadToGoogleDriveJob` tidak memiliki `$timeout` yang disinkronkan dengan `lock_ttl`, tidak ada mekanisme heartbeat perpanjangan lock, dan `updateSuccess()` menulis ke DB tanpa memverifikasi fencing token maupun kondisi `isAlreadyUploaded()` di dalam lock baris DB. |
| **B — Retry Habis karena Lock Contention** | `app/Jobs/UploadToGoogleDriveJob.php:28,56-58,126-133` | `$tries = 3` menghitung setiap `$this->release(30)` sebagai satu attempt penuh. Selain itu, `failed()` tidak memeriksa apakah ada worker lain yang masih memegang lease aktif. |
| **C — Duplikasi File Google Drive Pasca-Timeout** | `app/Services/GoogleDriveService.php:55-89`, `app/Jobs/UploadToGoogleDriveJob.php:110` | `uploadFile()` langsung memanggil `files->create()` tanpa menyematkan `appProperties` unik per entitas dan tanpa mencari file eksisting sebelum maupun setelah error timeout. |
| **D — Tidak Ada Automatic Recovery `ai_completed`** | `routes/console.php` | Belum terdapat perintah Artisan terjadwal yang memindai dokumen `ai_completed` tanpa `gdrive_file_id` melampaui ambang waktu aman lalu mendispatch `UploadToGoogleDriveJob` secara terkoordinasi dengan lock. |

---

## 3. Arsitektur Lock & Concurrency

1. **Sinkronisasi Timeout HTTP, Job Timeout, dan Lock TTL (`config/services.php`):**
   - `GOOGLE_DRIVE_HTTP_CONNECT_TIMEOUT` = `15` detik
   - `GOOGLE_DRIVE_HTTP_TIMEOUT` = `120` detik (diterapkan langsung ke `GuzzleHttp\Client` pada `Google_Client::setHttpClient()`)
   - `UploadToGoogleDriveJob::$timeout` = `210` detik (`> http_timeout`, `< lock_ttl`)
   - `GOOGLE_DRIVE_LOCK_TTL` = `240` detik (dijaga secara dinamis minimal `max(configured_ttl, http_timeout + reconcile_max_total_seconds + 60, job_timeout + 30)` di `resolveLockTtl()`; lihat addendum WP0.5.14.3.2.2)
   - `GOOGLE_DRIVE_LOCK_STORE` = opsional (disarankan `redis` pada produksi multi-worker agar seluruh worker berbagi lock terdistribusi yang sama; default mengikuti `CACHE_STORE`).
2. **Fencing Token & Heartbeat Perpanjangan Lock (`UploadToGoogleDriveJob`):**
   - Setiap eksekusi yang berhasil memperoleh lock `gdrive_upload:{type}:{modelId}` membuat UUID `$leaseToken` sebagai owner lock sekaligus menulis fencing token ke `gdrive_upload:fence:{type}:{modelId}` (TTL `lock_ttl + 300`).
   - Sebelum setiap tahap eksternal (`ensureFolderPath` dan `uploadFileIdempotent`), worker memanggil `refreshLeaseIfOwned($leaseToken, $lockTtl)`:
     - Memverifikasi kesesuaian fencing token secara *constant-time* (`hash_equals`).
     - Pada `RedisStore`, menjalankan skrip Lua *atomic compare-and-expire* (`if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("expire", KEYS[1], ARGV[2]) else return 0 end`) untuk memperpanjang TTL lock utama hanya jika lock masih dimiliki worker yang sama.
     - Jika kepemilikan sudah berpindah, worker lama langsung berhenti tanpa memodifikasi database.
3. **Commit DB Kondisional & Terkunci (`commitSuccessIfStillOwned` & `failed`):**
   - Penulisan `gdrive_file_id`, `gdrive_view_url`, dan status `'uploaded'` dibungkus `DB::transaction()` + `lockForUpdate()`, memverifikasi `! $this->isAlreadyUploaded($lockedModel)` **dan** `$this->isStillLockOwner($leaseToken)`. Worker lama yang menyelesaikan HTTP setelah lock kedaluwarsa tidak dapat menimpa hasil worker baru.
   - `failed()` dibungkus `DB::transaction()` + `lockForUpdate()`, menolak mengubah status ke `'failed'` jika dokumen sudah `'uploaded'` atau terdapat worker lain yang masih memegang lease aktif (`hasActiveForeignLease()`).
4. **Kebijakan Retry Tahan Lock Contention:**
   - `public int $tries = 0;`
   - `public int $maxExceptions = 3;`
   - `public array $backoff = [30, 60, 120];`
   - `public function retryUntil(): DateTimeInterface` (default `30` menit via `GOOGLE_DRIVE_RETRY_UNTIL_MINUTES`).
   - Lock contention (`$this->release(30)`) tidak mengonsumsi `$maxExceptions`, namun tetap dibatasi jendela waktu `retryUntil()` agar tidak pernah retry tanpa batas dan tetap terpantau pada `failed_jobs` & log bila worker macet melampaui 30 menit.

---

## 4. Strategi Idempotensi Google Drive (*Effectively-Once*)

Google Drive API v3 tidak menyediakan jaminan *exactly-once* sisi server pada endpoint upload multipart. Oleh karena itu, WP0.5.14.3 menerapkan pola **effectively-once** berbasis identitas entitas yang stabil (bukan nama file):

1. **Kunci Idempotensi Stabil:**
   - `GoogleDriveService::buildIdempotencyKey($type, $modelId)` menghasilkan `hash('sha256', "pintu:{$type}:{$modelId}")` (64 karakter hex, aman dari benturan nama file maupun karakter khusus query Drive API, dan selalu di bawah batas 124 byte `appProperties` Google Drive).
2. **Metadata Privat Aplikasi (`appProperties`):**
   - Setiap upload menyematkan `pintu_idempotency_key`, `pintu_doc_type`, dan `pintu_doc_id` ke properti `appProperties` file Google Drive (privat untuk aplikasi dan dapat di-query secara presisi).
3. **Alur `uploadFileIdempotent()`:**
   - **Pra-Upload Lookup:** Memanggil `findFileByIdempotencyKey($idempotencyKey, $folderId)` dengan filter `appProperties has { key='pintu_idempotency_key' and value='...' } and trashed=false` (dan `'folderId' in parents` bila tersedia). Jika ditemukan, langsung mengembalikan `gdrive_file_id` & `gdrive_view_url` eksisting tanpa membuat file duplikat.
   - **Upload dengan `appProperties`:** Mengunggah file privat (tanpa permission publik `anyone`).
   - **Rekonsiliasi Pasca-Timeout:** Jika `files->create()` melempar exception (mis. `cURL error 28: Operation timed out` setelah server Google Drive menyimpan file), service melakukan satu kali rekonsiliasi `findFileByIdempotencyKey()`. Bila jaringan masih terputus dan exception diteruskan ke retry job berikutnya, langkah **Pra-Upload Lookup** pada retry akan menemukan file yang sudah tersimpan di Google Drive dan merekonsiliasinya tanpa membuat duplikat.
4. **Kompatibilitas Penuh:** Signature `GoogleDriveService::uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array` dipertahankan 100% identik sehingga seluruh caller dan test existing (`GoogleDriveUploadTest`) tetap kompatibel.

---

## 5. Strategi Recovery Scheduler

- **Command:** `php artisan documents:recover-stuck-gdrive {--minutes=} {--batch=}` (`app/Console/Commands/RecoverStuckStudentDocumentsCommand.php`)
- **Jadwal (`routes/console.php`):** `Schedule::command('documents:recover-stuck-gdrive')->everyFiveMinutes()->withoutOverlapping(10);`
- **Kriteria Kandidat:**
  - `status = 'ai_completed'`
  - `gdrive_file_id IS NULL`
  - `updated_at <= now()->subMinutes($staleMinutes)` (default `5` menit, konfigurasi `GOOGLE_DRIVE_RECOVERY_STALE_MINUTES`)
  - `ai_verification_result` berupa array valid tanpa kunci `'error'`
  - Dibatasi FIFO maksimal `$batchSize` per siklus (default `50`, konfigurasi `GOOGLE_DRIVE_RECOVERY_BATCH_SIZE`)
- **Keamanan & Idempotensi:**
  - Mengambil lock non-blocking per dokumen `student_document:gdrive_dispatch:{id}` (berbagi `lock_store` yang sama dengan `ProcessStudentDocumentJob`).
  - Memeriksa lock upload aktif `gdrive_upload:student_document:{id}` secara non-blocking agar tidak menjadwalkan dokumen yang sedang diunggah worker.
  - Memverifikasi ulang keberadaan berkas arsip lokal `archives/student_document/{id}.*` sebelum dispatch.
  - Melakukan dispatch `UploadToGoogleDriveJob` lalu conditional atomic update `WHERE id = ? AND status = 'ai_completed' AND gdrive_file_id IS NULL -> status = 'pending'`.
  - Mencatat statistik lengkap (`found`, `dispatched`, `skipped`, `failed`, `stale_minutes`, `batch_size`) ke log aplikasi dan output console.

---

## 6. State Transition Dokumen (`student_documents.status`)

Tidak ada perubahan skema database (kolom `status` tetap `string` tanpa migrasi destruktif).

| Status | Makna Operasional | Transisi Valid Berikutnya | Perlindungan |
|---|---|---|---|
| `processing` | Dokumen baru diunggah; menunggu/sedang diproses AI Gemini | `ai_completed`, `failed` | Dapat ditandai `failed` jika file temp hilang atau AI gagal permanen. |
| `ai_completed` | Fase AI selesai atomik (termasuk update `Student` & `EmisUpdateTask`); belum terkonfirmasi masuk antrean upload GDrive | `pending`, `uploading` | Tidak diproses AI ulang; tidak ditimpa `failed` oleh `ProcessStudentDocumentJob::failed()`; dipulihkan otomatis oleh scheduler jika tertahan > `recovery_stale_minutes`. |
| `pending` | `UploadToGoogleDriveJob` telah dijadwalkan menunggu worker | `uploading`, `failed` | Tidak diproses AI ulang; tidak dipulihkan ulang oleh scheduler `ai_completed`. |
| `uploading` | Worker Google Drive memegang distributed lock & sedang mengunggah | `uploaded`, `failed` | Dilindungi lock + fencing token; tidak ditimpa `failed` selama worker lain memegang lease aktif. |
| `uploaded` | Google Drive telah mengonfirmasi `gdrive_file_id` tersimpan | *(terminal upload)* → `completed` / `verified` (domain) | **Terkunci mutlak** dari overwrite `gdrive_file_id`, upload ulang, dispatch scheduler, maupun perubahan status ke `failed` oleh worker lama/retry. |
| `completed` / `verified` | Status verifikasi/penyelesaian domain lanjutan | — | Diperlakukan selesai AI oleh `ProcessStudentDocumentJob`; tidak dijadwalkan ulang oleh recovery. |
| `failed` | Kegagalan nyata (AI gagal permanen, berkas arsip hilang, atau upload gagal melampaui `maxExceptions`/`retryUntil`) | Retry manual operator (`ArchiveController`) | Hanya ditulis bila belum `uploaded` dan tidak ada lease aktif worker lain. |

---

## 7. Perubahan Kode

1. `config/services.php` — Penambahan konfigurasi `services.google_drive.*` (`http_connect_timeout`, `http_timeout`, `lock_ttl`, `lock_store`, `retry_until_minutes`, `recovery_stale_minutes`, `recovery_batch_size`).
2. `app/Services/GoogleDriveService.php` — Konfigurasi timeout HTTP Guzzle pada `Google_Client`, penambahan `buildIdempotencyKey()`, `findFileByIdempotencyKey()`, dan `uploadFileIdempotent()` dengan metadata `appProperties` & rekonsiliasi pasca-timeout.
3. `app/Jobs/UploadToGoogleDriveJob.php` — Migrasi retry policy ke `$tries = 0`, `$maxExceptions = 3`, `$timeout = 210`, `retryUntil()`; fencing token & heartbeat perpanjangan lock (termasuk Lua atomic compare-and-expire untuk `RedisStore`); commit DB terkunci dengan pengecekan ownership + `isAlreadyUploaded()`; perlindungan `failed()` terhadap lease aktif worker lain; pemakaian `uploadFileIdempotent()`.
4. `app/Jobs/ProcessStudentDocumentJob.php` — Penyelarasan `dispatchGoogleDriveUploadIfNeeded()` agar memakai `config('services.google_drive.lock_store')` yang sama dengan `UploadToGoogleDriveJob` dan recovery command.
5. `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php` — Command baru `documents:recover-stuck-gdrive` untuk pemulihan otomatis dokumen `ai_completed`.
6. `routes/console.php` — Penjadwalan `documents:recover-stuck-gdrive` setiap 5 menit (`withoutOverlapping(10)`).
7. `tests/Feature/Wp05143GdriveConcurrencyRecoveryTest.php` — 8 test regresi menyeluruh (mencakup seluruh 12 skenario wajib + pengujian Redis lock nyata).
8. `docs/audits/WP0.5.14.3-CORRECTIVE-PATCH.md` & `BACKLOG.md` — Dokumentasi dan sinkronisasi status.

---

## 8. Regression Tests (`tests/Feature/Wp05143GdriveConcurrencyRecoveryTest.php`)

1. `test_concurrent_workers_do_not_produce_duplicate_upload_and_second_worker_releases` — Membuktikan worker kedua saat lock aktif di-release (`release(30)`) tanpa upload dan tidak mengunggah duplikat setelah worker pertama selesai.
2. `test_expired_lock_old_worker_cannot_overwrite_new_worker_result_or_mark_failed` — Simulasi lock kedaluwarsa saat worker 1 masih berjalan, worker 2 mengambil alih dan menulis `fresh-worker-2-file`, lalu worker 1 mencoba commit `stale-worker-1-file` & `failed()`; keduanya ditolak sehingga hasil worker 2 tetap utuh.
3. `test_lock_contention_does_not_exhaust_retry_budget_or_mark_document_failed` — Membuktikan `$tries = 0`, `$maxExceptions = 3`, `retryUntil()`, 5x lock contention beruntun tidak menghabiskan retry dan `failed()` saat lease asing aktif tidak menandai dokumen `'failed'`.
4. `test_upload_succeeds_remotely_but_response_times_out_and_retry_reconciles_without_duplicate` — Simulasi file berhasil tersimpan di Google Drive dengan `appProperties`, lalu HTTP melempar timeout `cURL error 28`; retry berikutnya menemukan file eksisting via idempotency key dengan total `remoteCreateCalls === 1`.
5. `test_scheduler_recovers_stuck_ai_completed_skips_uploaded_and_is_idempotent` — Membuktikan recovery memulihkan dokumen `ai_completed` stale, melewati dokumen baru & dokumen `uploaded`, dan aman dijalankan 2x tanpa dispatch duplikat.
6. `test_genuinely_failed_document_is_recorded_as_failed` — Membuktikan kegagalan nyata tetap menandai status `'failed'`.
7. `test_recovery_preserves_student_emis_update_task_and_outbox_integrity` — Membuktikan skenario penuh `ProcessStudentDocumentJob` gagal dispatch → tertahan `ai_completed` → dipulihkan scheduler tanpa menggandakan/merusak `Student`, `EmisUpdateTask`, maupun `OutboxEvent`.
8. `test_redis_distributed_lock_and_safe_lease_extension_when_redis_available` — Pengujian integrasi nyata terhadap `Cache::store('redis')` + `phpredis` untuk memastikan Lua compare-and-expire dan pembersihan fencing key berjalan pada Redis 7 sungguhan.

*Catatan keterbatasan simulasi:* Lingkungan PHPUnit berjalan dalam proses tunggal; kondisi race interleaved (dua worker tumpang tindih & lock kedaluwarsa di tengah HTTP) disimulasikan secara deterministik melalui callback di dalam fase upload + pengujian lock terdistribusi langsung terhadap Redis 7 (`phpredis`).

---

## 9. Hasil Pengujian Aktual (Lokal)

| Pengujian | Perintah / Lingkungan | Hasil |
|---|---|---|
| Suite Terarah WP0.5.14.3 + WP0.5.14.2 + WP0.5.14.1 + GDrive + Ownership + Webhook | `vendor/bin/phpunit tests/Feature/Wp05143... Wp05142... Wp05141... GoogleDriveUploadTest DataOwnershipAndEmisReconciliationTest WebhookOutboxAndReliabilityTest` (dengan Redis 7 aktif) | **52/52 passed**, 742 assertions (`44.6s`) |
| Laravel Pint | `./vendor/bin/pint --dirty --format agent` | **PASSED** (0 pelanggaran setelah format) |
| Pemeriksaan Scheduler | `php artisan schedule:list` | **PASSED** (`documents:recover-stuck-gdrive` terdaftar `*/5 * * * *`) |
| Migrasi Bersih & Seed MySQL 8 | `DB_CONNECTION=mysql ... php artisan migrate:fresh --force --seed` | **PASSED** (57 migrasi + 3 seeder, tanpa migrasi baru) |
| Full Suite SQLite | `php -d memory_limit=1G vendor/bin/phpunit` | **255 tests, 254 passed, 1 skipped (benchmark opt-in), 0 failed, 2.567 assertions** (`205.2s`) |
| Full Suite MySQL 8 + Redis 7 (`phpredis`) | `DB_CONNECTION=mysql ... REDIS_CLIENT=phpredis php -d memory_limit=1G vendor/bin/phpunit` | **255 tests, 254 passed, 1 skipped (benchmark opt-in), 0 failed, 2.567 assertions** (`271.8s`) |
| Redis Queue & Outbox Integration | `QUEUE_CONNECTION=redis REDIS_CLIENT=phpredis vendor/bin/phpunit tests/Feature/RedisQueueOutboxIntegrationTest.php` | **5/5 passed**, 100 assertions (`48.2s`) |

*Hasil GitHub Actions CI akan dicatat setelah PR dibuka dan seluruh 4 check selesai.*

---

## 10. Risiko yang Masih Tersisa

1. **Konsistensi Eventual Indeks Pencarian Google Drive API:** Pada beban tinggi di sisi server Google Drive, indeks `files.list` atas `appProperties` dapat memiliki latensi propagasi singkat (umumnya sub-detik hingga beberapa detik). Backoff retry `[30, 60, 120]` detik memberikan jeda yang memadai sebelum pencarian ulang dijalankan.
2. **Perubahan Folder Arsip Antar-Tahun Ajaran Saat Retry:** Jika retry terjadi tepat melewati pergantian tahun ajaran aktif sehingga `resolveArchivePath()` menghasilkan `folderId` berbeda, pencarian dengan filter `'{$folderId}' in parents` dapat tidak melihat file di folder tahun lama. Untuk saat ini risiko sangat kecil (hanya terjadi di malam pergantian tahun ajaran); jika diperlukan di masa depan, pencarian fallback dapat mengabaikan filter `parents` karena `pintu_idempotency_key` sudah unik secara global per entitas.
3. **Ketiadaan Worker Terpisah untuk `UploadToGoogleDriveJob`:** Job saat ini berjalan pada queue default. Pada volume unggahan dokumen tinggi, disarankan memisahkan worker atau mengatur alokasi supervisor agar tidak mengganggu job default lain.

---

## 11. Checklist Operasional Produksi

- [ ] Setel `CACHE_STORE=redis` dan/atau `GOOGLE_DRIVE_LOCK_STORE=redis` pada `.env` produksi ketika menjalankan lebih dari satu queue worker.
- [ ] Pastikan `QUEUE_CONNECTION=redis` (atau `database`) dengan `REDIS_QUEUE_RETRY_AFTER=1300` (`> 1200` detik) dan `GOOGLE_DRIVE_HTTP_TIMEOUT=120`, `GOOGLE_DRIVE_LOCK_TTL=240`.
- [ ] Pastikan cron server menjalankan `* * * * * php artisan schedule:run >> /dev/null 2>&1` sehingga `documents:recover-stuck-gdrive` berjalan setiap 5 menit.
- [ ] Pantau log `[RECOVERY]`, `UploadToGoogleDriveJob`, dan tabel `failed_jobs` untuk mendeteksi dokumen yang berkas arsip lokalnya hilang atau gagal permanen melampaui jendela `retryUntil` (30 menit).
- [ ] Jalankan `php artisan config:cache` ulang setelah memperbarui `.env` produksi.
