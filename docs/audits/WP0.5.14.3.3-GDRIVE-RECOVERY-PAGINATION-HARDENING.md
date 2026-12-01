# WP0.5.14.3.3 — Google Drive Recovery Scheduler & Lookup Pagination Hardening

**Tanggal:** 1 Desember 2026  
**Repository:** `adnrbaonks/Pintu-Madrasah`  
**Branch:** `fix/wp0-5-14-3-3-gdrive-recovery-pagination`  
**Baseline kumulatif:** `62e48d367d84d404cad1add6dfd4fdaef9e2516e` (PR #13, di atas `main` `a4bc764488abfea2a9a491443b66569dbebcf876`)  
**PR terkait:** PR #13 (WP0.5.14.3.2.x) masih **OPEN** dan belum di-merge. Patch 3.3 di-stack di atas PR #13 karena bergantung pada perbaikan 3.2, 3.2.1, dan 3.2.2 yang belum berada di `main`.

---

## 1. Ringkasan

Audit menemukan dua kelemahan integritas yang saling berkaitan:

1. **Recovery starvation pada scheduler.** `documents:recover-stuck-gdrive` selalu mengambil batch pertama berdasarkan `updated_at` paling lama. Dokumen `ai_completed` yang tidak pernah berhasil dipulihkan (misalnya arsip lokal hilang) tetap berada di urutan terdepan dan dapat memenuhi setiap batch. Akibatnya dokumen sehat di belakangnya tidak pernah mendapat giliran, dan scheduler hanya mencatat statistik agregat tanpa informasi cooldown, worker sibuk, atau dokumen yang membutuhkan operator.
2. **Lookup Google Drive hanya membaca satu halaman.** `GoogleDriveService::lookupFileByIdempotencyKey()` memakai `pageSize=10` tanpa memproses `nextPageToken`. Jika file dengan idempotency key yang sama berada di halaman kedua atau lebih, hasilnya bisa salah menjadi `NOT_FOUND`, lalu memicu upload duplikat.

Patch ini memperbaiki keduanya secara *fail-closed*:

- Recovery memakai cursor berputar, batas percobaan, cooldown eksponensial, probe lock upload, dan observability terstruktur.
- Lookup membaca seluruh halaman sampai `nextPageToken` habis, dengan batas halaman terdokumentasi. `NOT_FOUND` hanya dikembalikan setelah semua halaman diperiksa. Batas halaman, token tidak valid, timeout, error API, atau metadata identitas yang tidak lengkap/berbeda selalu menghasilkan `LOOKUP_ERROR` dan **tidak pernah** memicu upload baru.

Tidak ada migrasi baru. Tidak ada perubahan kontrak publik `uploadFile()` maupun `findFileByIdempotencyKey()`.

---

## 2. Temuan Audit

### 2.1 Recovery scheduler

| Temuan | Dampak |
|---|---|
| Query `orderBy('updated_at')->limit($batchSize)` tanpa cursor | Dokumen gagal berulang di urutan terdepan selalu mengisi batch; dokumen sehat bisa kelaparan tanpa batas. |
| Tidak ada batas percobaan recovery | Dokumen tanpa arsip lokal dicoba kembali setiap 5 menit tanpa henti. |
| Tidak ada cooldown/backoff | Kegagalan berulang membebani queue dan log, serta memperbesar peluang benturan dengan worker lain. |
| Statistik hanya `found/dispatched/skipped/failed` | Operator tidak dapat membedakan worker sibuk, cooldown, arsip hilang, atau dokumen yang sudah melewati batas retry. |
| Log error per dokumen | Log dapat membengkak setiap siklus 5 menit dan tidak memberikan ringkasan operasional. |
| Tidak ada penanda dokumen exhausted | Dokumen yang tidak mungkin dipulihkan otomatis tidak terlihat sebagai kebutuhan tindakan operator. |

### 2.2 Google Drive lookup

| Temuan | Dampak |
|---|---|
| `pageSize=10` dan hanya satu panggilan `listFiles()` | Kandidat di halaman kedua dan seterusnya tidak pernah diperiksa. |
| `nextPageToken` tidak dibaca | Hasil halaman pertama yang kosong langsung dianggap `NOT_FOUND`. |
| `fields` tidak meminta `nextPageToken` | Bahkan jika pagination ditambahkan, respons nyata Google Drive tidak akan mengembalikan token. |
| Tidak ada batas halaman | Pagination tanpa batas berisiko loop panjang atau konsumsi kuota berlebihan. |
| Tidak ada penanganan token berulang/tidak valid | Respons anomali dapat membuat proses berhenti tanpa klasifikasi error yang eksplisit. |

---

## 3. Akar Masalah

### 3.1 Recovery

Scheduler memakai strategi *fixed head-of-line batch*: selalu mulai dari awal urutan `updated_at`. Tidak ada state progres antar-run, tidak ada pembatasan percobaan, dan tidak ada mekanisme cooldown. Kombinasinya membuat satu kelas dokumen yang tidak dapat dipulihkan menahan seluruh antrean.

### 3.2 Lookup

Lookup mengasumsikan seluruh kandidat muat dalam satu halaman. Google Drive API v3 membatasi `pageSize` dan mengembalikan `nextPageToken` bila masih ada hasil. Tanpa membaca token tersebut, sistem tidak memiliki bukti bahwa pencarian sudah lengkap, sehingga `NOT_FOUND` tidak valid secara epistemik.

---

## 4. Solusi Teknis

### 4.1 Recovery fairness dan observability

File: `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php`

- **Cursor berputar.** Cursor disimpan di cache dengan kunci `student_document:gdrive_recovery_cursor`, berisi `updated_at` dan `id` kandidat terakhir. Query memakai urutan `(updated_at, id)` dan hanya mengambil kandidat setelah cursor. Bila tidak ada kandidat setelah cursor, command melakukan satu putaran ke awal (`cursor_wrapped`).
- **Batas percobaan.** Kandidat dibatasi `upload_retries < recovery_max_attempts` (default 5, clamp 1–20). Kolom `upload_retries` sudah ada; tidak ada kolom atau tabel baru.
- **Cooldown eksponensial.** Kegagalan arsip hilang atau exception dispatch menaikkan `upload_retries` dan menyimpan cooldown di cache `student_document:gdrive_recovery_cooldown:{id}` dengan durasi `min(max_cooldown, base × 2^(attempts-1))`. Default base 300 detik, maksimum 3600 detik. Cooldown tidak mengubah `updated_at`, sehingga cursor tetap adil.
- **Probe lock.** Per-dokumen dispatch lock dan probe `UploadToGoogleDriveJob::lockKey()` tetap dipertahankan. Worker yang sibuk dilewati dengan aman (`busy`) dan cursor tetap maju.
- **Update kondisional.** Status hanya diubah dari `ai_completed` menjadi `pending` bila dokumen belum memiliki `gdrive_file_id`. Status `uploaded` tidak pernah ditulis oleh command ini; hanya worker upload yang boleh menulisnya setelah Google Drive mengonfirmasi keberhasilan.
- **Tanpa HTTP eksternal di dalam transaksi DB.** Dispatch queue dan operasi Google Drive tetap di luar transaksi; command hanya melakukan update kondisional setelah dispatch.
- **Tanpa Gemini dan tanpa hapus arsip.** Command tidak memanggil AI dan tidak menghapus arsip lokal.
- **Observability.** Satu ringkasan log per run dengan field: `found`, `dispatched`, `skipped`, `busy`, `cooldown`, `missing_archive`, `failed`, `needs_operator`, `exhausted`, `reasons`, `cursor_wrapped`, `stale_minutes`, `batch_size`, `max_attempts`. Dokumen yang mencapai batas retry dimasukkan ke `operator_document_ids` (maksimum 10 ID di log/output) dan dihitung sebagai `needs_operator` serta `exhausted`. Tidak ada credential, token, PII, atau isi dokumen.
- **Output command.** Ringkasan yang sama tersedia di stdout agar operator dapat membacanya dari scheduler/CI.

### 4.2 Pagination lookup Google Drive

File: `app/Services/GoogleDriveService.php`

- `lookupFileByIdempotencyKey()` sekarang melakukan loop halaman:
  - `fields` menyertakan `nextPageToken` agar token benar-benar dikirim Google Drive.
  - `pageToken` hanya dikirim bila tidak kosong.
  - Setiap halaman divalidasi object/array/file entry seperti sebelumnya.
  - Verifikasi idempotency key tetap memakai `hash_equals()`.
  - `classifyMetadataIntegrity()` tetap menjadi satu-satunya penentu `FOUND`; metadata yang hilang/kosong atau berbeda selalu `LOOKUP_ERROR` non-transient.
  - `FOUND` dikembalikan segera setelah identitas terbukti, tanpa perlu membaca halaman berikutnya.
  - `NOT_FOUND` hanya dikembalikan bila halaman terakhir tidak memiliki `nextPageToken`.
- **Batas halaman:** `lookup_max_pages` default 20, clamp 1–100. `lookup_page_size` default 100, clamp 1–1000.
- **Fail-closed:**
  - `nextPageToken` non-string atau token berulang → `LOOKUP_ERROR` / `pagination_token_invalid` (non-transient).
  - Batas halaman tercapai saat masih ada `nextPageToken` → `LOOKUP_ERROR` / `pagination_limit_exceeded` (transient).
  - Error API pada halaman mana pun → `LOOKUP_ERROR` dengan reason HTTP/network yang sudah ada (`http_429`, `http_500`, `timeout`, dan seterusnya).
- **Batas waktu total internal:** setiap lookup memiliki deadline monotonic total. Jalur rekonsiliasi memakai `requestTimeout` yang sudah ada; jalur pre-upload memakai `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` (default 60 detik, clamp efektif 0,05–300 detik). Setiap halaman dibatasi sisa deadline. Bila sisa waktu `< 0,05` detik, lookup berhenti dengan `LOOKUP_ERROR` / `lookup_deadline_exceeded` (transient) dan tidak pernah melanjutkan ke upload. Dengan demikian lookup tidak dapat berjalan `20 × 120` detik.
- **Shared Drive dan lintas folder:** `supportsAllDrives`, `includeItemsFromAllDrives`, `corpora=drive`, dan `driveId` tetap dipertahankan. Tidak ada filter `in parents`.
- **Kontrak publik:** signature `uploadFile()` dan `findFileByIdempotencyKey()` tidak berubah. `uploadFileIdempotent()` dan `reconcileAfterUploadFailure()` tetap memakai tri-state lookup dan tidak melakukan upload saat `LOOKUP_ERROR`.

### 4.3 Matriks keputusan lookup

| Kondisi | Hasil |
|---|---|
| Idempotency key dan metadata identitas (`pintu_doc_type`, `pintu_doc_id`) lengkap serta cocok | `FOUND` |
| Idempotency key cocok, metadata identitas tersedia tetapi berbeda | `LOOKUP_ERROR` / `metadata_conflict` |
| Idempotency key cocok, metadata identitas hilang atau kosong | `LOOKUP_ERROR` / `metadata_incomplete` |
| Semua halaman berhasil diperiksa dan tidak ada kandidat | `NOT_FOUND` |
| Google Drive API error, timeout, respons invalid, token pagination tidak valid, atau batas halaman tercapai | `LOOKUP_ERROR` |

File legacy tanpa metadata identitas lengkap **tidak boleh** dianggap valid secara otomatis. File tersebut memerlukan investigasi atau rekonsiliasi metadata terpisah. Patch ini tidak melakukan migrasi metadata otomatis.

### 4.4 Tindak lanjut review Qodo (PR #14)

1. **Re-upload mereset `upload_retries`.** `StudentDocumentController::upload()` kini menyertakan `upload_retries => 0` ketika sebuah submission baru mengembalikan dokumen ke status `processing`. Tanpa ini, dokumen yang pernah mencapai batas retry akan langsung dikecualikan dari recovery pada submission berikutnya. Regresi: `test_recovery_11_reupload_resets_retry_counter_for_new_submission`.
2. **ID dokumen exhausted tetap terlihat pada run berikutnya.** Command mengisi `operator_document_ids` dari query exhausted (maksimal 10, terurut `updated_at`, `id`), bukan hanya dari dokumen yang baru mencapai batas pada run tersebut. `needs_operator` adalah total exhausted; `newly_exhausted` adalah yang baru mencapai batas pada run ini. Regresi: `test_recovery_09_retry_exhausted_document_is_identifiable...` memeriksa run kedua tetap menampilkan ID.
3. **Lookup pre-upload memiliki total budget.** `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` (default 60) membatasi seluruh pagination sebelum upload, sehingga worst-case pre-upload lookup tidak lagi `lookup_max_pages × http_timeout`. Regresi: `test_pagination_11_total_lookup_budget_prevents_unbounded_pre_upload_lookup` (1 GET, 0 POST, `lookup_deadline_exceeded`).

---

## 5. Keputusan Desain

1. **Tanpa migrasi baru.** `upload_retries` sudah tersedia dan bersifat durable. Cursor dan cooldown memakai cache karena hanya merupakan state operasional yang dapat dipulihkan; kehilangan cache tidak boleh menyebabkan duplikasi karena lock per-dokumen, update kondisional, dan status dokumen tetap menjadi pengaman utama.
2. **Cursor, bukan offset.** Cursor `(updated_at, id)` stabil terhadap penyisipan/penghapusan dan tidak memerlukan perhitungan offset yang mahal.
3. **Cooldown di cache, retry count di database.** `upload_retries` tetap menjadi sumber kebenaran untuk batas percobaan. Cooldown cache hanya mengatur ritme percobaan; jika cache hilang, percobaan berikutnya tetap dibatasi oleh `upload_retries`.
4. **`DB::table()->increment()` untuk retry count.** Eloquent `increment()` memperbarui `updated_at`; itu akan merusak fairness cursor dan membuat dokumen yang gagal terlihat "baru". Query builder dipakai agar `updated_at` tidak berubah.
5. **Batas halaman eksplisit.** Pagination tanpa batas tidak dapat diterima untuk scheduler/queue. Default 20 halaman × 100 file = 2.000 kandidat; batas ini cukup untuk ruang Drive madrasah dan tetap fail-closed bila terlampaui.
6. **`FOUND` lebih awal.** Begitu identitas dokumen terbukti pada halaman mana pun, tidak perlu membaca halaman berikutnya. Ini mengurangi kuota dan latency tanpa mengorbankan integritas.
7. **Total lookup budget, bukan hanya per-request.** `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` membatasi seluruh pagination pre-upload. Ini menutup celah lock TTL: worst-case `lookup 60s + upload 120s + reconcile 15s = 195s`, masih di bawah job timeout `210s` dan lock TTL `240s`.
8. **Tidak ada perubahan pada mekanisme lock/fencing.** Distributed lock, fencing token, conditional commit, dan proteksi status `uploaded` tetap seperti WP0.5.14.3.2.2.

---

## 6. Konfigurasi Baru

Tambahkan hanya bila nilai default perlu diubah:

```env
# Batas percobaan recovery otomatis per dokumen (1–20)
GOOGLE_DRIVE_RECOVERY_MAX_ATTEMPTS=5

# Cooldown awal dan maksimum setelah kegagalan recovery (detik)
GOOGLE_DRIVE_RECOVERY_COOLDOWN_SECONDS=300
GOOGLE_DRIVE_RECOVERY_MAX_COOLDOWN_SECONDS=3600

# Pagination lookup idempotency Google Drive
GOOGLE_DRIVE_LOOKUP_PAGE_SIZE=100
GOOGLE_DRIVE_LOOKUP_MAX_PAGES=20
# Total budget seluruh pagination lookup sebelum upload (detik, 0,05–300)
GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS=60
```

Nilai default sudah aman untuk produksi. `GOOGLE_DRIVE_LOCK_STORE=redis` tetap wajib agar cursor dan cooldown memakai cache Redis yang konsisten lintas worker.

---

## 7. Pengujian

### 7.1 Suite baru

File: `tests/Feature/Wp051433GdriveRecoveryPaginationTest.php`

**Hasil aktual:** `22 tests, 22 passed, 0 failed, 0 skipped, 106 assertions` (SQLite, ±4,8 detik).

#### Recovery (11 skenario)

| # | Skenario | Bukti utama |
|---|---|---|
| 1 | Arsip hilang tidak mendominasi batch berikutnya | Cursor maju; batch berikutnya mendispatch dokumen valid. |
| 2 | Kegagalan berulang masuk cooldown | `cooldown=1`; `upload_retries` tidak bertambah selama cooldown. |
| 3 | Dokumen valid mendapat giliran setelah dokumen gagal | Dokumen valid terdispatch pada run berikutnya. |
| 4 | Worker sibuk dilewati dengan aman | `busy=1`; tidak ada dispatch; status tidak berubah. |
| 5 | Gemini tidak dijalankan ulang | Hanya `UploadToGoogleDriveJob`; tidak ada `ProcessStudentDocumentJob`; hasil verifikasi tidak berubah. |
| 6 | Dokumen `uploaded` tidak diproses ulang | Tidak ada dispatch. |
| 7 | Worker basi tidak dapat menimpa `uploaded` | Commit/failed worker basi ditolak; status tetap `uploaded`. |
| 8 | Satu dokumen gagal tidak menghentikan batch | Dokumen valid berikutnya tetap terdispatch. |
| 9 | Dokumen exhausted dapat diidentifikasi operator | `upload_retries` mencapai batas; `needs_operator=1`; ID muncul di output; run berikutnya `exhausted=1`, tanpa queue. |
| 10 | Invokasi command berulang idempoten | Hanya satu job yang dipush. |
| 11 | Re-upload mereset counter retry | `upload_retries` kembali `0`, status `processing`, job AI dipush. |

#### Pagination (11 skenario)

| # | Skenario | Bukti utama |
|---|---|---|
| 1 | File ditemukan di halaman 1 | 1 GET, 0 POST. |
| 2 | File ditemukan di halaman 2 | 2 GET, 0 POST, token `[null, page-2]`. |
| 3 | File ditemukan di halaman terakhir (3) | 3 GET, 0 POST. |
| 4 | Tidak ditemukan setelah semua halaman, lalu upload | 2 GET, 1 POST. |
| 5 | Error HTTP 500 pada halaman 2 | `http_500` transient, 0 POST. |
| 6 | Token pagination berulang | `pagination_token_invalid` non-transient, 0 POST. |
| 7 | Batas halaman tercapai | `pagination_limit_exceeded` transient, tepat 2 GET, 0 POST. |
| 8 | Metadata conflict di halaman 2 | `metadata_conflict` non-transient, 0 POST. |
| 9 | Tidak ada upload sebelum lookup selesai | File di halaman 2; 2 GET, 0 POST. |
| 10 | Pagination Shared Drive | `corpora=drive`, `driveId`, `fields` memuat `nextPageToken`, request kedua memakai `pageToken=page-2`; 2 GET, 0 POST. |
| 11 | Total budget lookup pre-upload | Clock dimajukan melewati budget; `lookup_deadline_exceeded`, 1 GET, 0 POST. |

### 7.2 Regression suite Google Drive

- `Wp051433GdriveRecoveryPaginationTest` + `Wp051432GdriveIntegrityTimeoutTest` + `Wp051431GdriveLookupHardeningTest` + `Wp05143GdriveConcurrencyRecoveryTest` + `Wp05142GdriveDispatchRetryTest` + `Wp05141CorrectivePatchTest` + `GoogleDriveUploadTest`: **87 tests, 87 passed, 0 failed, 0 skipped, 633 assertions** (±52,0 detik).

### 7.3 Full suite

| Environment | Tests | Passed | Failed | Skipped | Assertions |
|---|---:|---:|---:|---:|---:|
| SQLite | 315 | 314 | 0 | 1 (opt-in benchmark) | 3.003 |
| MySQL 8 + Redis 7 (`phpredis`, `QUEUE_CONNECTION=sync`) | 315 | 314 | 0 | 1 (opt-in benchmark) | 3.003 |
| Redis Queue & Outbox (`QUEUE_CONNECTION=redis`) | 5 | 5 | 0 | 0 | 100 |

### 7.4 Gate lain

| Gate | Hasil |
|---|---|
| Laravel Pint `--test app config database routes tests bootstrap/app.php` | PASS |
| `php artisan schedule:list` | PASS (`documents:recover-stuck-gdrive` setiap 5 menit) |
| `php artisan l5-swagger:generate` | PASS |
| `npm run build` | PASS |
| `php artisan migrate:fresh --seed` MySQL 8 | PASS (tanpa migrasi baru) |
| `php artisan config:show services.google_drive` | PASS (semua key baru terdaftar dengan default benar) |
| `php -l` file PHP yang berubah | PASS |
| `git diff --check` | PASS |

---

## 8. Deployment

1. Deploy kode ke server dengan `GOOGLE_DRIVE_LOCK_STORE=redis` dan cache Redis aktif.
2. Tidak perlu menjalankan migrasi baru.
3. Pastikan scheduler berjalan (`php artisan schedule:work` atau cron `schedule:run`) dan worker queue Redis aktif.
4. Nilai default baru tidak perlu diset eksplisit. Jika ingin menyesuaikan, gunakan variabel pada Bagian 6.
5. Pantau log ringkasan `documents:recover-stuck-gdrive`:
   - `needs_operator > 0` berarti ada dokumen yang melewati batas retry dan memerlukan tindakan manual.
   - `missing_archive > 0` berarti arsip lokal tidak ditemukan; jangan menghapus data, lakukan investigasi storage.
   - `pagination_limit_exceeded` pada log lookup berarti kandidat melebihi batas halaman; jangan menaikkan batas tanpa audit volume.
6. Jalankan `php artisan documents:recover-stuck-gdrive --batch=10` secara manual setelah deploy untuk verifikasi awal.
7. Budget lookup default `60s` menghasilkan worst-case `60 + 120 + 15 = 195s`, masih di bawah job timeout `210s` dan lock TTL `240s`. Jika `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` dinaikkan, pastikan `GOOGLE_DRIVE_LOCK_TTL` dan job timeout tetap memiliki margin minimal 30–60 detik.

---

## 9. Rollback

1. Kembalikan commit 3.3 ke commit sebelumnya pada branch/PR.
2. Tidak ada migrasi yang perlu di-rollback.
3. Hapus key cache opsional bila ingin membersihkan state:
   - `student_document:gdrive_recovery_cursor`
   - `student_document:gdrive_recovery_cooldown:*`
4. Cooldown yang tersisa hanya memengaruhi ritme recovery; tidak mengubah status dokumen dan tidak menyebabkan upload duplikat.
5. `upload_retries` yang sudah bertambah tetap aman; nilai tersebut juga digunakan oleh mekanisme retry upload yang sudah ada.

---

## 10. Risiko Tersisa

1. **Kehilangan cache cursor/cooldown.** Cursor kembali ke awal dan cooldown hilang. Ini tidak menyebabkan duplikasi karena lock per-dokumen, update kondisional, dan status `uploaded` tetap menjadi pengaman, tetapi fairness sementara dapat menurun.
2. **Batas halaman.** Jika suatu idempotency key benar-benar memiliki lebih dari `20 × 100` kandidat, lookup akan fail-closed dengan `pagination_limit_exceeded` dan tidak mengunggah. Operator harus menaikkan batas setelah audit atau membersihkan duplikat metadata.
3. **Eventual consistency Google Drive.** File yang baru dibuat tetapi belum terindeks dapat tetap tidak terlihat pada seluruh halaman. Rekonsiliasi 3.2 tetap menangani kasus ini dengan deadline dan retry; jaminan tetap **effectively-once**, bukan *exactly-once* absolut.
4. **Total lookup budget 60 detik.** Jika Google Drive sangat lambat atau respons per halaman besar, lookup akan fail-closed dengan `lookup_deadline_exceeded` sebelum upload. Operator dapat menaikkan `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` (maksimum efektif 300) setelah mengevaluasi margin lock TTL.
5. **Worker basi yang outlive lock.** Fencing token mencegah penimpaan status `uploaded`, tetapi secara teoretis worker yang benar-benar macet setelah lock kedaluwarsa masih dapat menyelesaikan upload remote. TTL lock 3.2.2 dan heartbeat sebelum operasi blocking memperkecil jendela ini; heartbeat tidak berjalan selama HTTP blocking.
6. **Dokumen exhausted memerlukan tindakan operator.** Patch ini tidak memperbaiki arsip yang hilang atau metadata legacy secara otomatis; patch hanya menghentikan percobaan tak terbatas dan menandainya secara terstruktur.
7. **Ketergantungan pada cache store yang konsisten.** Jika `GOOGLE_DRIVE_LOCK_STORE` tidak diarahkan ke Redis di produksi, cursor/cooldown dapat berbeda antar worker. Dokumentasi dan deployment mewajibkan Redis.

---

## 11. Kompatibilitas dan Keamanan

- Tidak ada perubahan pada kontrak publik `GoogleDriveService::uploadFile()`.
- `findFileByIdempotencyKey()` tetap mengembalikan array saat `FOUND`, `null` saat `NOT_FOUND`, dan melempar `GoogleDriveLookupException` saat `LOOKUP_ERROR`.
- Tri-state lookup, Shared Drive, pencarian lintas folder, `appProperties` idempotency, distributed lock, fencing token, retry/recovery, outbox, EMIS, dan proteksi status `uploaded` tidak diubah.
- Log tidak memuat credential, token, PII, atau isi dokumen. Hanya ID dokumen internal, statistik agregat, reason, dan prefix idempotency key yang sudah dipakai pada patch sebelumnya.
- Tidak ada endpoint, UI, atau dashboard baru.
- Tidak ada tabel/kolom baru dan tidak ada migrasi.
