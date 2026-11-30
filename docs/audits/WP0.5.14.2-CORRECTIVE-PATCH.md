# WP0.5.14.2 — Post-Audit Corrective Patch Report: Google Drive Dispatch Retry Integrity

**Tanggal:** 30 November 2026  
**Paket Pekerjaan:** WP0.5.14.2 — Corrective Patch (*Google Drive Dispatch Retry Integrity*)  
**Target Sistem:** PINTU MADRASAH (`Laravel 13 / PHP 8.4 / SQLite & MySQL 8 / Redis 7`)  
**Basis Branch & Commit:** `fix/wp0-5-14-1-corrective-patch` (`9e83b30e2b57d0ee8997758f6fe1cdd20c7e9ce7`, PR #9 OPEN)  
**Branch Kerja:** `fix/wp0-5-14-2-gdrive-dispatch-retry`  
**Status Akhir:** **SELESAI — TERVERIFIKASI DI SQLITE, MYSQL 8, & REDIS 7 (`phpredis`)**

---

## 1. Akar Masalah

Audit terhadap `app/Jobs/ProcessStudentDocumentJob.php` dan `app/Jobs/UploadToGoogleDriveJob.php` pada commit `9e83b30` membuktikan tiga celah integritas retry:

1. **Kehilangan Dispatch Google Drive Saat Retry `ProcessStudentDocumentJob`:**
   - Transaksi database di `ProcessStudentDocumentJob::handle()` langsung menyetel `StudentDocument.status = 'pending'` sebelum `UploadToGoogleDriveJob::dispatch('student_document', $document->id)` dijalankan setelah commit.
   - Jika `UploadToGoogleDriveJob::dispatch()` gagal (mis. gangguan sementara broker Redis/queue), `ProcessStudentDocumentJob` di-retry. Pada percobaan berikutnya, `isAlreadyProcessed()` menganggap `status === 'pending'` sebagai selesai dan langsung `return`, sehingga `UploadToGoogleDriveJob` tidak pernah dijadwalkan lagi.
2. **Kerusakan Status `uploading` dan `uploaded` Saat Redelivery `ProcessStudentDocumentJob`:**
   - `isAlreadyProcessed()` sebelumnya hanya mencantumkan `['pending', 'completed']` dan belum mencakup `'uploading'`, `'uploaded'`, maupun `'verified'`.
   - Akibatnya, pengiriman ulang (*redelivery*) `ProcessStudentDocumentJob` ketika dokumen sudah berada di status `'uploading'` atau `'uploaded'` dan berkas sementara `temp_docs/...` sudah dihapus akan masuk ke cabang `! file_exists($fullPath)` lalu menimpa `status` dokumen menjadi `'failed'` beserta `ai_verification_result = ['error' => 'File tidak ditemukan']`.
3. **Ketiadaan Idempotensi Upload Ganda pada `UploadToGoogleDriveJob`:**
   - `UploadToGoogleDriveJob::handle()` belum memakai lock per `(type, modelId)` dan belum memeriksa apakah model sudah berstatus `'uploaded'` dengan `gdrive_file_id` terisi sebelum mengunggah ulang ke Google Drive; `failed()` juga belum melindungi dokumen yang sudah `'uploaded'` dari callback kegagalan duplikat.

---

## 2. Bukti Reproduksi

Reproduksi nyata disimulasikan melalui `tests/Feature/Wp05142GdriveDispatchRetryTest.php`:
- Melempar `RuntimeException` pada `dispatchUploadJob()` setelah transaksi AI commit membuktikan kondisi pasca-kegagalan di mana data `Student` dan `EmisUpdateTask` sudah tersimpan tetapi `UploadToGoogleDriveJob` belum pernah masuk antrean; retry pada versi lama langsung keluar tanpa menjadwalkan upload.
- Menjalankan ulang `ProcessStudentDocumentJob::handle()` dan `failed()` terhadap `StudentDocument` berstatus `'uploading'` / `'uploaded'` dengan file temp tidak ada membuktikan kerentanan penimpaan status menjadi `'failed'` pada versi lama.
- Menjalankan dua kali `UploadToGoogleDriveJob::handle()` untuk dokumen yang sama membuktikan panggilan ganda ke `GoogleDriveService::uploadFile()` pada versi lama.

---

## 3. Solusi yang Diterapkan

Solusi dirancang tanpa perubahan skema database (kolom `student_documents.status` bertipe `string`), mempertahankan seluruh kontrak API `/api/v1`, UI Inertia `Students/Show.tsx`, SSOT PINTU, dan atomisitas transaksi WP0.5.14.1:

1. **Pemisahan Eksplisit State Fase AI vs Fase Dispatch/Upload (`app/Models/StudentDocument.php` & `app/Jobs/ProcessStudentDocumentJob.php`):**
   - Menambahkan konstanta state pada `StudentDocument`: `STATUS_PROCESSING` (`processing`), `STATUS_AI_COMPLETED` (`ai_completed`), `STATUS_PENDING` (`pending`), `STATUS_UPLOADING` (`uploading`), `STATUS_UPLOADED` (`uploaded`), `STATUS_FAILED` (`failed`), `STATUS_COMPLETED` (`completed`), `STATUS_VERIFIED` (`verified`).
   - Di dalam `DB::transaction()` (bersama auto-fill `Student` dan `EmisReconciliationService::recordOutboundUpdateTask()`), status dokumen disetel ke `ai_completed` (bukan langsung `pending`).
   - Memisahkan pemeriksaan menjadi `hasCompletedAiProcessing()` (mencakup `ai_completed`, `pending`, `uploading`, `uploaded`, `completed`, `verified`, atau `gdrive_file_id` terisi) dan `needsGoogleDriveDispatch()` (`status === 'ai_completed' && blank(gdrive_file_id)`).
2. **Mekanisme Dispatch Persisten & Idempoten (`dispatchGoogleDriveUploadIfNeeded`):**
   - Mengambil `Cache::lock("student_document:gdrive_dispatch:{$document->id}", 30)` lalu membaca ulang status terbaru dari database.
   - Hanya mengeksekusi `UploadToGoogleDriveJob::dispatch('student_document', $document->id)` ketika status masih `ai_completed`.
   - Setelah dispatch berhasil, melakukan pembaruan kondisional atomik `WHERE id = ? AND status = 'ai_completed' -> status = 'pending'`, sehingga aman pada driver `sync` maupun worker async cepat (tidak pernah menimpa `uploading`/`uploaded` kembali ke `pending`).
   - Jika dispatch gagal, status tetap `ai_completed` di database; retry `ProcessStudentDocumentJob` berikutnya melewati Gemini AI, tidak menyentuh `Student` maupun `EmisUpdateTask`, dan langsung menjadwalkan ulang `UploadToGoogleDriveJob`.
   - `ProcessStudentDocumentJob::failed()` hanya menulis `status = 'failed'` bila `! hasCompletedAiProcessing($document)`, sehingga status `ai_completed`, `uploading`, dan `uploaded` tidak pernah rusak.
   - File arsip lokal `archives/student_document/{id}.{ext}` tetap dipertahankan utuh; hanya file sementara `temp_docs/...` yang dibersihkan setelah dispatch berhasil.
3. **Idempotensi & Concurrency Guard pada `UploadToGoogleDriveJob` (`app/Jobs/UploadToGoogleDriveJob.php`):**
   - Mengunci eksekusi per target via `Cache::lock("gdrive_upload:{$this->type}:{$this->modelId}", 300)` (melepaskan kembali ke queue via `$this->release(30)` jika lock sedang dipegang worker lain).
   - Memeriksa `isAlreadyUploaded($model)` di dalam `DB::transaction()` + `lockForUpdate()` sebelum transisi ke `'uploading'` dan `incrementRetries()`, sehingga pengiriman ganda tidak menghasilkan upload duplikat ke Google Drive.
   - `UploadToGoogleDriveJob::failed()` hanya menandai `'failed'` bila `! isAlreadyUploaded($model)`.

---

## 4. Perubahan State dan Alur Retry

```text
[Upload Controller]
       │
       ▼
  processing ──(AI / DB gagal)──▶ rollback DB + retry (max 3x) ──(exhausted)──▶ failed
       │
       │ (AI valid + DB::transaction commit: Student + EmisUpdateTask + StudentDocument)
       ▼
  ai_completed ──(GDrive dispatch gagal)──▶ status tetap ai_completed; retry ProcessStudentDocumentJob
       │                                     melewati AI & mencoba dispatch ulang
       │ (dispatch berhasil + conditional update WHERE status = 'ai_completed')
       ▼
    pending ──(UploadToGoogleDriveJob claim + lockForUpdate)──▶ uploading
                                                                     │
                             ┌───(GDrive API gagal sementara)────────┤ (retry max 3x, backoff 30/60/120s)
                             │                                       │
                             ▼ (exhausted)                           ▼ (sukses)
                           failed                                 uploaded (terminal; idempoten)
```

---

## 5. File yang Diubah

### Kode Produksi (3 file)
- `app/Models/StudentDocument.php`
- `app/Jobs/ProcessStudentDocumentJob.php`
- `app/Jobs/UploadToGoogleDriveJob.php`

### Pengujian & Dokumentasi (3 file)
- `tests/Feature/Wp05142GdriveDispatchRetryTest.php` *(baru — 6 skenario regresi)*
- `docs/audits/WP0.5.14.2-CORRECTIVE-PATCH.md` *(baru — laporan ini)*
- `BACKLOG.md`

---

## 6. Regression Tests (`tests/Feature/Wp05142GdriveDispatchRetryTest.php`)

1. `test_retry_recovers_gdrive_dispatch_without_repeating_ai_or_duplicating_outbound_task`
2. `test_retry_when_document_is_uploading_does_not_corrupt_status_or_redispatch`
3. `test_retry_when_document_is_uploaded_does_not_change_status_or_repeat_upload`
4. `test_duplicate_job_deliveries_do_not_produce_duplicate_google_drive_uploads`
5. `test_google_drive_upload_failure_still_supports_retry_and_succeeds_on_subsequent_attempt`
6. `test_wp05141_rollback_integrity_of_student_outbound_task_and_outbox_remains_intact`

---

## 7. Hasil Pengujian Lokal

| Pengujian | Hasil Aktual |
|---|---|
| `Wp05142GdriveDispatchRetryTest` + `Wp05141CorrectivePatchTest` + `GoogleDriveUploadTest` + `DataOwnershipAndEmisReconciliationTest` + `WebhookOutboxAndReliabilityTest` | **LULUS** (`44 tests, 44 passed, 686 assertions, 13.3s`) |
| Laravel Pint (`--dirty --format agent`) | **LULUS** (`{"tool":"pint","result":"passed"}`) |
| Full Suite SQLite (`php -d memory_limit=1G vendor/bin/phpunit --no-progress`) | **LULUS** (`247 tests, 246 passed, 1 skipped, 0 failed, 2.511 assertions, 184.1s`) |
| Full Suite MySQL 8 + Redis 7 (`phpredis`, `QUEUE_CONNECTION=sync`) | **LULUS** (`247 tests, 246 passed, 1 skipped, 0 failed, 2.511 assertions, 309.2s`) |

*(1 test skipped adalah benchmark skala sintetis opt-in `EmisReconciliationBenchmarkTest`.)*

---

## 8. Risiko yang Masih Tersisa

1. **Exhausted Retry Dispatch Saat Broker Down Berkepanjangan:** Jika broker queue tidak tersedia melampaui 3 percobaan `ProcessStudentDocumentJob`, dokumen aman bertahan di status `ai_completed` (hasil AI, data siswa, `EmisUpdateTask`, dan arsip lokal utuh tidak tertimpa `failed`). Pemulihan otomatis pasca-downtime panjang dapat dilakukan melalui retry manual di menu Arsip atau penambahan sweep scheduler berkala di paket operasional mendatang jika diperlukan.
2. **Prasyarat Operasional Produksi:** Seluruh checklist operasional server dari WP0.5.14 (`docs/audits/WP0.5.14-FINAL-TECHNICAL-AUDIT.md` Bagian 10) dan WP0.5.14.1 (`docs/audits/WP0.5.14.1-CORRECTIVE-PATCH.md` Bagian 11) tetap perlu dijalankan administrator server.
