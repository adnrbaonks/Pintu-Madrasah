# WP0.5.14.3.1 — Corrective Patch: Google Drive Idempotency Lookup & Reconciliation Hardening

**Tanggal:** 30 November 2026  
**Repository:** `https://github.com/adnrbaonks/Pintu-Madrasah`  
**Dasar Commit:** `feca8dd69a82c2a1c921244c84423569df9f9311` (`fix/wp0-5-14-3-gdrive-concurrency-recovery`, PR #11)  
**Branch:** `fix/wp0-5-14-3-1-gdrive-lookup-hardening`  
**Prinsip Utama:** *Kegagalan pencarian bukan bukti bahwa file tidak ada. Sistem hanya boleh mengunggah file baru jika pemeriksaan idempotensi berhasil dan mengembalikan `NOT_FOUND` yang dapat dipercaya.*

---

## 1. Akar Masalah yang Ditemukan Pasca-Review PR #11

Audit lanjutan atas implementasi idempotensi Google Drive pada WP0.5.14.3 (`app/Services/GoogleDriveService.php`) mengidentifikasi empat celah keandalan:

| ID Temuan | Lokasi Awal | Masalah |
| --- | --- | --- |
| **A — Fail-Open pada Lookup** | `GoogleDriveService::findFileByIdempotencyKey()` | Menangkap `Throwable`, mencatat warning, lalu mengembalikan `null`. Nilai `null` menjadi ambigu antara *"file benar-benar belum ada"* dan *"Google Drive API gagal (timeout/401/403/429/5xx/invalid response)"*. Akibatnya `uploadFileIdempotent()` tetap melakukan upload baru ketika lookup gagal (*fail-open*). |
| **B — Pencarian Terbatas Folder Aktif** | `GoogleDriveService::findFileByIdempotencyKey()` | Menyertakan filter `'<folderId>' in parents`. Ketika tahun ajaran berganti, folder arsip berubah, file dipindahkan admin, atau `GOOGLE_DRIVE_FOLDER_ID` diperbarui, file eksisting di folder lama tidak ditemukan sehingga memicu upload duplikat. |
| **C — Eventual Consistency Pasca-Timeout** | `GoogleDriveService::uploadFileIdempotent()` | Hanya melakukan 1 kali lookup instan tepat setelah `files->create()` timeout. Karena indeks pencarian `appProperties` Google Drive bersifat *eventual consistent*, lookup pertama sesaat setelah timeout dapat mengembalikan hasil kosong walau file sudah tersimpan. |
| **D — Validasi Identitas & Integritas Respons** | `GoogleDriveService::findFileByIdempotencyKey()` | Tidak memverifikasi secara defensif bahwa setiap kandidat hasil `listFiles()` membawa `appProperties.pintu_idempotency_key` (serta `pintu_doc_type` / `pintu_doc_id`) yang cocok dengan dokumen target, dan tidak membedakan respons malformed/tanpa `appProperties` dari `NOT_FOUND`. |

---

## 2. Pemisahan Eksplisit `FOUND`, `NOT_FOUND`, dan `LOOKUP_ERROR`

Diperkenalkan dua kelas ringan tanpa perubahan skema database:

1. **`App\Support\GoogleDriveLookupResult`** (immutable value object):
   - **`FOUND` (`STATUS_FOUND`):** Pencarian Google Drive berhasil, file valid memiliki `id` non-kosong, dan `appProperties.pintu_idempotency_key` (serta `pintu_doc_type`/`pintu_doc_id` bila tersedia) cocok exact-match dengan `hash_equals()`. Mengembalikan `gdrive_file_id` dan `gdrive_view_url`; upload baru dilewati.
   - **`NOT_FOUND` (`STATUS_NOT_FOUND`):** Pencarian Google Drive berhasil dan API mengembalikan daftar file kosong yang valid (`files: []`). Hanya pada kondisi ini upload baru diizinkan.
   - **`LOOKUP_ERROR` (`STATUS_LOOKUP_ERROR`):** Mencakup timeout (`ConnectException`, `cURL error 28`, HTTP `408`), gangguan jaringan, HTTP `401` (auth invalid), HTTP `403` (permission ditolak), HTTP `429` (rate limit), HTTP `5xx` (server error), respons API tidak valid (non-`FileList`, `getId()` kosong, atau `appProperties` hilang), maupun service Drive yang belum terinisialisasi.
2. **`App\Exceptions\GoogleDriveLookupException`:**
   - Membawa metadata terstruktur: `reason()` (`timeout`, `http_401`, `http_403`, `http_429`, `http_500`, `invalid_response`, `reconciliation_inconclusive`, dll.), `httpStatus()`, dan `isTransient()`.
   - `GoogleDriveService::findFileByIdempotencyKey()` mempertahankan signature `?array` untuk kompatibilitas penuh dengan pemanggil dan test existing, tetapi **selalu melempar `GoogleDriveLookupException`** pada `LOOKUP_ERROR` (tidak pernah lagi mengembalikan `null` saat error).

---

## 3. Strategi Fail-Closed

- Pada `GoogleDriveService::uploadFileIdempotent()`:
  1. Memanggil `lookupFileByIdempotencyKey($idempotencyKey, $folderId, $metadata)`.
  2. Jika `FOUND` → langsung mengembalikan file eksisting tanpa memanggil `files->create()`.
  3. Jika `LOOKUP_ERROR` → **langsung melempar `GoogleDriveLookupException`** tanpa pernah memanggil `files->create()`.
  4. Hanya jika `NOT_FOUND` yang terverifikasi barulah `files->create()` dijalankan dengan `appProperties` (`pintu_idempotency_key`, `pintu_doc_type`, `pintu_doc_id`).
- Signature publik `GoogleDriveService::uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array` dipertahankan 100% identik.

---

## 4. Pencarian Lintas Folder (Cross-Folder Scope-Safe Lookup)

- Filter `'<folderId>' in parents` dihapus dari query idempotency lookup. Query kini murni berbasis identitas dokumen:
  ```text
  appProperties has { key='pintu_idempotency_key' and value='<sha256>' } and trashed=false
  ```
- `buildIdempotencyKey($type, $modelId)` tetap `hash('sha256', "pintu:{$type}:{$modelId}")` — sepenuhnya independen dari nama file, tahun ajaran, maupun folder aktif.
- **Batas Keamanan & Shared Drive:**
  - Aplikasi memakai scope OAuth/Service Account `Google_Service_Drive::DRIVE_FILE`, sehingga pencarian hanya menjangkau file yang dibuat/dikelola aplikasi atau dibagikan secara eksplisit ke service account (tidak membuka akses ke seluruh Drive pribadi pengguna).
  - `appProperties` bersifat privat per aplikasi di Google Drive API.
  - Parameter `supportsAllDrives=true` dan `includeItemsFromAllDrives=true` diaktifkan secara default (dengan dukungan opsional `GOOGLE_DRIVE_SHARED_DRIVE_ID` untuk membatasi `corpora=drive` & `driveId` pada Shared Drive tertentu).
  - Setiap kandidat hasil `listFiles()` diverifikasi ulang memakai `hash_equals()` terhadap `pintu_idempotency_key`, `pintu_doc_type`, dan `pintu_doc_id` sehingga file milik dokumen lain tidak pernah salah direkonsiliasi.

---

## 5. Penanganan Eventual Consistency & Strategi Retry

- Ketika `files->create()` melempar error:
  - **Error permanen** (`400`, `401`, `403`, `404`): langsung diteruskan tanpa retry rekonsiliasi.
  - **Error ambigu/sementara** (timeout, network drop, `408`, `429`, `5xx`): memanggil `reconcileAfterUploadFailure()`:
    1. Melakukan hingga `GOOGLE_DRIVE_RECONCILE_MAX_ATTEMPTS` percobaan (default `3`, batas aman `1..5`).
    2. Menggunakan *exponential backoff* (`initial_delay_ms * 2^(attempt-1)`, default `500ms -> 1000ms -> 2000ms`) dengan batas waktu total `GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS` (default `15` detik, jauh di bawah `timeout = 210`s dan `lock_ttl = 240`s).
    3. Jika `FOUND` → langsung mengembalikan file eksisting.
    4. Jika `LOOKUP_ERROR` permanen (`401`/`403`) → segera berhenti dan melempar `GoogleDriveLookupException`.
    5. Jika tetap `NOT_FOUND` atau error sementara hingga batas tercapai → **TIDAK mengunggah ulang** di dalam eksekusi yang sama, melainkan melempar `GoogleDriveLookupException` (`reconciliation_inconclusive`) agar Laravel Queue menjadwalkan retry dengan backoff `[30, 60, 120]` detik (`$tries = 0`, `$maxExceptions = 3`, `retryUntil = 30 menit`). Pada retry berikutnya, pra-upload lookup akan menemukan file yang sudah selesai terindeks.
- Mekanisme ini mempertahankan pola **effectively-once** yang dapat diaudit (tidak mengklaim *exactly-once delivery*).

---

## 6. Integritas Concurrency, Fencing Token, & Status `uploaded`

- Seluruh mekanisme WP0.5.14.3 pada `UploadToGoogleDriveJob` dipertahankan penuh:
  - Distributed lock (`gdrive_upload:{type}:{modelId}`) + fencing token (`gdrive_upload:fence:{type}:{modelId}`) + heartbeat `refreshLeaseIfOwned()` (termasuk Lua atomic compare-and-expire pada `RedisStore`).
  - Commit DB terkunci melalui `commitSuccessIfStillOwned()` dengan `lockForUpdate()` yang menolak penimpaan apabila status dokumen sudah `uploaded` atau lease telah berpindah.
  - Callback `failed()` tetap memeriksa `isAlreadyUploaded()` dan `hasActiveForeignLease()`, dan hanya menandai `'failed'` setelah batas retry terbatas (`$maxExceptions = 3` / `retryUntil`) terlampaui.

---

## 7. Regression Test (`tests/Feature/Wp051431GdriveLookupHardeningTest.php`)

Seluruh pengujian menjalankan `GoogleDriveService` dan `Google_Service_Drive` asli dengan `GuzzleHttp\Handler\MockHandler` + `Middleware::history()` untuk memverifikasi request HTTP Google Drive API v3 secara realistis (termasuk verifikasi aktual bahwa jumlah `POST /upload/drive/v3/files` adalah `0` pada seluruh kondisi `LOOKUP_ERROR`):

1. `FOUND` berdasarkan `pintu_idempotency_key`.
2. `NOT_FOUND` eksplisit saat Drive mengembalikan `files: []`.
3. `LOOKUP_ERROR` pada timeout (`cURL error 28` / `ConnectException`) — fail-closed, 0 upload.
4. `LOOKUP_ERROR` pada HTTP `401` — fail-closed, 0 upload.
5. `LOOKUP_ERROR` pada HTTP `403` — fail-closed, 0 upload.
6. `LOOKUP_ERROR` pada HTTP `429` — fail-closed, 0 upload.
7. `LOOKUP_ERROR` pada HTTP `500` — fail-closed, 0 upload.
8. `LOOKUP_ERROR` pada respons tidak valid (tanpa `appProperties`) — fail-closed, 0 upload.
9. File di folder tahun ajaran lama (`folder-ta-2025-2026`) tetap ditemukan lintas folder saat folder aktif berubah (`folder-ta-2026-2027`), query tidak memakai `in parents`, dan file milik dokumen lain diabaikan.
10. Perubahan `GOOGLE_DRIVE_FOLDER_ID` tidak mengubah `buildIdempotencyKey()`.
11. Upload timeout diikuti lookup berhasil langsung merekonsiliasi tanpa membuat file kedua.
12. Upload timeout diikuti 2x/3x `NOT_FOUND` (eventual consistency) tidak langsung mengunggah ulang; terekonsiliasi pada percobaan backoff berikutnya atau pada retry job berikutnya.
13. Dua worker bersamaan (termasuk dengan Redis lock/fencing nyata) tidak menyebabkan duplikasi.
14. Hasil rekonsiliasi terlambat tidak menimpa status `uploaded` maupun `gdrive_file_id` kanonik.
15. Error lookup berulang (`503` x3) menghormati batas `$maxExceptions = 3` dan memanggil `failed()` tanpa pernah melakukan upload.

---

## 8. Risiko yang Masih Tersisa

1. **Jeda Eventual Consistency Ekstrem (> total jendela retry ~3,5 menit):** Jika Google Drive mengalami gangguan indeksasi `appProperties` lebih lama dari seluruh jendela backoff `[30, 60, 120]` detik + rekonsiliasi internal, job akan masuk status `failed` dan memerlukan retry manual/operasional setelah layanan Google Drive pulih (lebih aman dibanding membuat duplikat).
2. **Perubahan Kredensial/Project OAuth Google Cloud:** Karena `appProperties` bersifat privat per aplikasi Google Cloud/Service Account, mengganti akun proyek OAuth/Service Account yang sama sekali berbeda akan membuat `appProperties` lama tidak terlihat oleh aplikasi baru (perlu migrasi terencana bila mengganti project Google Cloud).
3. **File Legacy Pra-WP0.5.14.3:** File yang diunggah sebelum WP0.5.14.3 belum memiliki `appProperties.pintu_idempotency_key`, namun seluruh file tersebut sudah memiliki `gdrive_file_id` di DB sehingga dilewati oleh `isAlreadyUploaded()`.

---

## 9. Checklist Konfigurasi Produksi

Pastikan variabel lingkungan berikut telah diatur pada server produksi:

```env
GOOGLE_DRIVE_FOLDER_ID=<folder_root_madrasah>
# Opsional bila menggunakan Google Shared Drive:
# GOOGLE_DRIVE_SHARED_DRIVE_ID=<shared_drive_id>
GOOGLE_DRIVE_PUBLIC_SHARING=false
GOOGLE_DRIVE_HTTP_CONNECT_TIMEOUT=15
GOOGLE_DRIVE_HTTP_TIMEOUT=120
GOOGLE_DRIVE_LOCK_TTL=240
GOOGLE_DRIVE_LOCK_STORE=redis
GOOGLE_DRIVE_RETRY_UNTIL_MINUTES=30
GOOGLE_DRIVE_RECOVERY_STALE_MINUTES=5
GOOGLE_DRIVE_RECOVERY_BATCH_SIZE=50
GOOGLE_DRIVE_RECONCILE_MAX_ATTEMPTS=3
GOOGLE_DRIVE_RECONCILE_INITIAL_DELAY_MS=500
GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS=15
```

---

## 10. Pembaruan WP0.5.14.3.2 (Metadata Conflict & Hard Wall-Clock Timeout)

- **Metadata Conflict (`metadata_conflict`, non-transient):** Kandidat yang memiliki `pintu_idempotency_key` cocok tetapi `pintu_doc_type` atau `pintu_doc_id` berbeda kini tidak lagi dilewati (`continue`) menuju `NOT_FOUND`, melainkan langsung mengembalikan `LOOKUP_ERROR` (`reason = 'metadata_conflict'`, `transient = false`) dan menghentikan upload (`0` HTTP POST).
- **Hard Wall-Clock Deadline:** `reconcileAfterUploadFailure()` memakai monotonic clock (`hrtime`) dan membatasi `timeout` serta `connect_timeout` tiap HTTP lookup Guzzle melalui `withScopedHttpTimeout()` agar tidak pernah melebihi sisa waktu menuju deadline `GOOGLE_DRIVE_RECONCILE_MAX_TOTAL_SECONDS`.
- **Sinkronisasi Lock TTL:** `UploadToGoogleDriveJob::resolveLockTtl()` menjaga batas bawah `max($configuredTtl, $httpTimeout + $reconcileMaxSeconds + 60, $jobTimeout + 30)` (default `240`s).
- **Verifikasi:** `tests/Feature/Wp051432GdriveIntegrityTimeoutTest.php` (28 skenario: A1–A5, B1–B5, A–J identitas metadata, C1–C8 lock TTL).

## 11. Pembaruan WP0.5.14.3.2.1 (Missing Metadata Integrity Hardening)

- **Metadata Wajib Lengkap (`metadata_incomplete`, non-transient):** `GoogleDriveService::classifyMetadataIntegrity()` mewajibkan `pintu_doc_type` dan `pintu_doc_id` tersedia dan tidak kosong pada setiap kandidat dengan `pintu_idempotency_key` yang cocok. Metadata yang hilang/kosong **bukan** kecocokan implisit dan tidak pernah menghasilkan `FOUND`.
- **Reason Eksplisit:** `metadata_incomplete` untuk field identitas hilang/kosong; `metadata_conflict` untuk field tersedia tetapi berbeda. Keduanya `LOOKUP_ERROR` dengan `transient = false` dan menghentikan proses sebelum `files->create()`.
- **Kontrak Tetap:** `uploadFile()`, `findFileByIdempotencyKey()`, tri-state lookup, Shared Drive, pencarian lintas folder, `appProperties` idempotency, retry/recovery, fencing token, distributed lock, dan proteksi status `uploaded` dipertahankan.

| Kondisi kandidat (idempotency key cocok) | Hasil |
|---|---|
| `pintu_doc_type` dan `pintu_doc_id` lengkap serta sama dengan metadata yang diharapkan | `FOUND` |
| `pintu_doc_type` atau `pintu_doc_id` tersedia tetapi berbeda | `LOOKUP_ERROR` / `metadata_conflict` |
| `pintu_doc_type` atau `pintu_doc_id` hilang atau kosong | `LOOKUP_ERROR` / `metadata_incomplete` |
| Pencarian berhasil dan tidak ada kandidat dengan idempotency key tersebut | `NOT_FOUND` |
| Google Drive API error (timeout/jaringan/401/403/429/5xx/respons invalid) | `LOOKUP_ERROR` |

File legacy yang tidak memiliki metadata identitas lengkap tidak boleh otomatis dianggap valid; file tersebut memerlukan investigasi atau rekonsiliasi metadata terpisah.

## 12. Pembaruan WP0.5.14.3.2.2 (Lock TTL / Job Timeout Alignment)

- **Formula Final Lock TTL:** `resolveLockTtl()` sekarang memakai `max(max(1, $configuredTtl), max(15, $httpTimeout) + max(1, min(30, $reconcileMaxSeconds)) + 60, max(1, $jobTimeout) + 30)`.
- **Tiga Batas:** `GOOGLE_DRIVE_LOCK_TTL` yang lebih besar tetap dihormati; lock harus melewati HTTP timeout + rekonsiliasi + margin `60`s; dan lock harus selalu lebih panjang daripada `UploadToGoogleDriveJob::$timeout` + margin `30`s.
- **Contoh:** default `120 + 15 + 60 = 195`, `210 + 30 = 240`, dan configured `240` menghasilkan TTL `240`s. Job timeout `300` menghasilkan TTL `330`s; configured `500` tetap menghasilkan `500`s.
- **Heartbeat:** `refreshLeaseIfOwned()` hanya dipanggil sebelum `ensureFolderPath()` dan sebelum `uploadFileIdempotent()`. Tidak ada heartbeat selama HTTP upload/rekonsiliasi yang blocking, sehingga formula TTL harus menutup worst-case tersebut. Distributed lock dan fencing token tetap menjadi mekanisme utama; TTL yang lebih panjang bukan pengganti fencing.
- **Verifikasi:** 8 skenario `C1–C8` pada `tests/Feature/Wp051432GdriveIntegrityTimeoutTest.php`.

## 13. Pembaruan WP0.5.14.3.3 (Recovery Fairness & Lookup Pagination)

- **Recovery fairness:** command scheduler memakai cursor berputar `(updated_at, id)`, batas percobaan `GOOGLE_DRIVE_RECOVERY_MAX_ATTEMPTS` (default 5), dan cooldown eksponensial `GOOGLE_DRIVE_RECOVERY_COOLDOWN_SECONDS` (default 300s) hingga `GOOGLE_DRIVE_RECOVERY_MAX_COOLDOWN_SECONDS` (default 3600s). Dokumen gagal berulang tidak lagi menahan batch berikutnya; `upload_retries` tetap durable dan tidak ada migrasi baru.
- **Observability:** ringkasan per run mencakup `found`, `dispatched`, `skipped`, `busy`, `cooldown`, `missing_archive`, `failed`, `needs_operator`, `newly_exhausted`, `exhausted`, `reasons`, dan `cursor_wrapped`, serta maksimal 10 ID dokumen exhausted (termasuk dari run sebelumnya) yang memerlukan operator. Re-upload submission baru mereset `upload_retries` ke `0`.
- **Pagination lookup:** `lookupFileByIdempotencyKey()` membaca semua halaman hingga `nextPageToken` habis. `NOT_FOUND` hanya setelah halaman terakhir. `pagination_token_invalid` (non-transient), `pagination_limit_exceeded` (transient), `lookup_deadline_exceeded` (transient), error API, dan metadata tidak lengkap/berbeda selalu `LOOKUP_ERROR` dan tidak pernah memicu upload baru.
- **Konfigurasi:** `GOOGLE_DRIVE_LOOKUP_PAGE_SIZE` default 100, `GOOGLE_DRIVE_LOOKUP_MAX_PAGES` default 20, dan total budget `GOOGLE_DRIVE_LOOKUP_MAX_TOTAL_SECONDS` default 60 detik. Shared Drive (`corpora=drive`, `driveId`), pencarian lintas folder, `appProperties`, `hash_equals()`, tri-state lookup, serta kontrak publik tetap dipertahankan.
- **Verifikasi:** 22 skenario pada `tests/Feature/Wp051433GdriveRecoveryPaginationTest.php` (11 recovery + 11 pagination); detail di `docs/audits/WP0.5.14.3.3-GDRIVE-RECOVERY-PAGINATION-HARDENING.md`.
