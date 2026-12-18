# WP0.5.14.3.4.3 — Final Code Review

**Tanggal audit:** 15 Desember 2026  
**Mode:** review only. Tidak ada perubahan kode, konfigurasi, migrasi, branch, PR, atau state GitHub.  
**Baseline:** `7b791ea79ace6cd95658b160642d41215fab4d90`  
**HEAD diperiksa:** `fcec932f8a994e1adc1213010f378ff176ad8063`

## A. Executive Summary

**Status: NOT READY.**

PR punya CI GitHub terbaru 4/4 hijau. Namun audit independen menemukan satu temuan **HIGH** yang melanggar version integrity: payload lama `UploadToGoogleDriveJob` tanpa `uploadVersion` dan `dispatchToken` masih diterima untuk `student_document`. Payload itu dapat bangun setelah re-upload, mengklaim submission terbaru, mengubah status menjadi `uploading`, lalu menulis hasil atau failure ke versi baru.

Temuan ini membantah klaim laporan sebelumnya bahwa job lama tidak dapat menulis state, metadata, atau failure fields versi baru. Karena kode sengaja mendukung payload tanpa snapshot dan regression test juga mengesahkan perilaku tersebut, masalah bukan hanya hipotesis statis.

Ditemukan juga dua temuan MEDIUM: expiry receipt tidak membuktikan job masih tidak ada di queue, dan raw exception logging pada dua jalur Google Drive melewati redactor. Validasi lokal penuh juga **tidak hijau** dalam lingkungan audit: Redis lokal menolak koneksi, sehingga suite MySQL+Redis dan script concurrency tidak dapat diverifikasi ulang.

## B. GitHub & PR State

| Item | Bukti |
|---|---|
| Repository | `adnrbaonks/Pintu-Madrasah` |
| PR | #15, `fix/wp0-5-14-3-4-remediation` → `main` |
| Base SHA | `da310109e5989a652d8365e670e67d1ea399a9ae` |
| HEAD | `fcec932f8a994e1adc1213010f378ff176ad8063` |
| PR state | OPEN, non-draft, mergeable `MERGEABLE`, merge state `CLEAN` |
| Review decision | kosong; approval belum ada |
| PR commits/files | 6 commits, 22 changed files menurut GitHub |
| Direct delta dari baseline | 2 commits, 14 paths, +1668/-149 (`3f0c105`, `fcec932`) |
| Review threads | 14 total; **0 unresolved**; 9 outdated |
| CI terbaru HEAD | run `48003619602`, 4/4 PASS: Validate & format, Build frontend assets, Tests SQLite, Tests MySQL 8 + Redis |

CI GitHub membuktikan workflow pada runner GitHub saat run tersebut. Tidak menghapus temuan correctness di bawah.

## C. Commit Delta

1. `3f0c105eb76b2abd9838c157202ef658175dce88` — version snapshot, archive version scope, dispatch receipt, recovery, retry, classification, redaction, tests.
2. `fcec932f8a994e1adc1213010f378ff176ad8063` — pembaruan laporan audit/CI.

Tidak ada diff whitespace (`git diff --check 7b791ea..HEAD` bersih). Working tree audit hanya memuat untracked yang dipertahankan: `ANALISIS-APLIKASI.md`, `TASK-BESOK.md`.

## D. Verification of Previous Findings

| Area/claim sebelumnya | Code status | Test status | CI status | Bukti / catatan |
|---|---|---|---|---|
| AI job snapshot dan commit guard | FIXED | TESTED | CI VERIFIED | `ProcessStudentDocumentJob.php:147-236,282-317`; stale AI test tersedia. Archive dibuat sebelum final commit guard, tetapi scoped dan tidak mengubah active version. |
| Scoped archive, fail-closed v2+ | FIXED | TESTED | CI VERIFIED | `StudentDocument.php:101-140`; exact `v{version}` match; v2+ tanpa fallback. |
| Drive snapshot/token guard | **NOT VERIFIED / REGRESSED** | TEST GAP | CI passed but insufficient | Lihat **VI-01**. Guard aman hanya bila payload membawa snapshot/token. |
| Receipt + stale reaper | PARTIAL | TESTED for current/stale rows | CI VERIFIED | `RecoverStuck...`; tidak menguji delayed valid queue job melewati receipt expiry. Lihat **RC-01**. |
| Recovery dispatch failure bounded | FIXED | TESTED | CI VERIFIED | `RecoverStuck...:190-218` revert token-scoped lalu increment setelah claimed dispatch failure. |
| Manual retry per stage | FIXED | TESTED | CI VERIFIED | `ArchiveController.php:530-651`; CAS version/status/updated_at, Drive requires archive before claim. |
| Google error classification | FIXED | TESTED | CI VERIFIED | 401 permanent; 403 rate/quota transient; permission/config permanent; 429/5xx transient. |
| Central redaction | PARTIAL | TEST GAP | CI passed but insufficient | Main new paths redact, tetapi legacy service paths log raw message. Lihat **SEC-01**. |
| Exhausted scope | FIXED | TESTED | CI VERIFIED | Candidate/operator scopes exclude active and permanent failure paths. |
| Cross-process recovery claim | TESTED once, not CI VERIFIED | manual script only | NOT CI VERIFIED | Script uses independent processes/shared MySQL+Redis, but not CI and rerun blocked locally. |

`FIXED`, `TESTED`, dan `CI VERIFIED` sengaja dipisah: CI pass tidak prove scenario yang tidak dicakup test.

## E. New Findings

### VI-01 — Legacy Drive payload can mutate newer submission

- **Severity:** HIGH
- **File/line:** `app/Jobs/UploadToGoogleDriveJob.php:135-150,261-284,423-439`
- **Reproduction:**
  1. Sebelum deploy remediation, queue menerima `UploadToGoogleDriveJob('student_document', $id)` tanpa argumen versi/token.
  2. User re-upload dokumen. Controller menaikkan `upload_version`, reset state ke `processing`, dan menghapus receipt (`StudentDocumentController.php:75-94`).
  3. Payload lama diproses sesudah re-upload.
  4. `isDispatchSnapshotCurrent()` hanya membandingkan versi/token bila keduanya non-null. Untuk payload lama, fungsi mengembalikan `true` pada submission terbaru.
  5. Job mengklaim model terbaru, mengubahnya menjadi `uploading`, memakai archive version aktif, lalu dapat commit `gdrive_file_id`, `gdrive_view_url`, status, atau failure versi baru.
  6. Bila callback `failed()` terjadi sebelum legacy job memperoleh claim, `claimedVersion === null` dan `uploadVersion === null`; guard di line 270 tidak menolak callback dan `markFailure()` dapat menandai state terbaru failed.
- **Dampak:** Job dari submission lama dapat mengubah submission baru. Integritas version isolation, status, metadata Drive, dan failure information tidak terjamin saat upgrade dengan old queued jobs.
- **Bukti:** `isDispatchSnapshotCurrent()` (`:429-438`) permits null snapshots. Test `Wp051434GdriveRemediationTest::test_c1_06_job_uses_persisted_version_and_version_metadata` line 414 sengaja menjalankan job student-document tanpa snapshot pada `upload_version=2` dan mengharapkan success. Test `test_c2_07`/`c2_08` lines 638/652 juga membolehkan `failed()` tanpa snapshot. Laporan remediasi line 328 mengklaim kebalikan: “Job usang tidak menulis ... failure fields.”
- **Recommendation:** Untuk `student_document`, require `uploadVersion` dan `dispatchToken` non-null sebelum claim. Payload legacy harus fail closed: paling aman log/mark operator action tanpa menulis document; bila compatibility wajib, izinkan hanya version 1 dengan policy deploy/migration yang eksplisit dan bounded. `failed()` harus return bila tidak ada claim terikat atau snapshot/token valid. Tambahkan regression test serialized legacy payload: old job after v2 re-upload cannot alter state/success/failure.

### RC-01 — Receipt expiry can duplicate still-queued Drive job

- **Severity:** MEDIUM
- **File/line:** `config/services.php:68`; `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php:155-195`; `app/Jobs/UploadToGoogleDriveJob.php:33-45` (retry horizon)
- **Reproduction:** Queue worker berhenti, backlog/delay exceeds 60 minutes, atau valid job tetap `pending` lebih lama dari receipt cutoff. `gdrive_dispatched_at` hanya ditulis ketika initial dispatch/claim; tidak diperbarui pada queue delay/reservation/release. Scheduler menganggap receipt stale, rotates token, dan pushes job kedua sementara job pertama masih tersimpan di backend queue.
- **Dampak:** Token fencing biasanya mencegah old job commit database setelah recovery menang, tetapi tidak membuktikan job lama sudah tidak ada. Duplicate queue work dan possible duplicate external upload/reconciliation remain. Ini gagal memenuhi requirement bahwa scheduler tidak menduplikasi job yang masih aktif/valid di queue.
- **Bukti:** Default pending reap 60 minutes. `retry_after` database/Redis 1300s, job timeout 210s, retry horizon max 30m. Tidak ada durable queue-ack/heartbeat. Test hanya checks valid receipt now vs artificially stale receipt; tidak mensimulasikan delayed queued job over cutoff.
- **Recommendation:** Define receipt lifetime from worst supported queue delay/retry horizon plus operational outage policy; preferably persist reservation/heartbeat/outbox acknowledgment, not only initial dispatch time. Add integration test where initial payload remains queued beyond threshold and prove reaper does not duplicate it or old job cannot call external Drive.

### SEC-01 — Two Drive exception paths bypass credential redaction

- **Severity:** MEDIUM
- **File/line:** `app/Services/GoogleDriveService.php:909-911,981-983`
- **Reproduction:** Google client throws exception containing `Authorization`, Bearer/access token, query API key, or nested credential context during legacy `uploadFile()` or `findOrCreateFolder()`.
- **Dampak:** Raw exception message enters application logs. Access/refresh tokens or secrets may leak to log readers, aggregators, backups, or support export.
- **Bukti:** Both paths call `$e->getMessage()` directly. `SensitiveDataRedactor.php:22-61` exists and newer paths use it, but these two do not. Remediation report line 334 claims centralized redaction applies to Drive service paths.
- **Recommendation:** Replace both raw messages with `SensitiveDataRedactor::redactThrowable($e)` while retaining exception class, operation name, and safe Drive IDs for diagnostics. Add tests covering query token, Authorization/Bearer, and previous exception chain in both paths.

### RC-02 — Recovery counter records failures before atomic dispatch claim

- **Severity:** LOW
- **File/line:** `app/Console/Commands/RecoverStuckStudentDocumentsCommand.php:155-168,223-232`
- **Reproduction:** Eligible candidate has missing active archive, or unexpected exception occurs before `claimForDispatch()`. Command calls `recordRecoveryFailure()` without claim.
- **Dampak:** `recovery_attempts` can exhaust despite no actual dispatch claim. This conflicts with requested rule “counter only increments for attempts actually claimed.” It can move a document to operator attention early.
- **Bukti:** Archive-missing branch calls `recordRecoveryFailure($fresh)` before line 181 claim. Broad catch calls it for `$candidate`. Migration comment calls it pre-dispatch recovery failures, so behavior appears intentional but documentation/criterion must state it.
- **Recommendation:** Either separate `pre_dispatch_failures` from claimed dispatch attempts, or document explicitly that `recovery_attempts` is an operator intervention budget rather than dispatch-claim count; test chosen policy.

### CONC-01 — Cross-process evidence is one manual observation, not CI coverage

- **Severity:** LOW
- **File/line:** `tests/Concurrency/redis_recovery_concurrency.php:58-121`; `.github/workflows/ci.yml:142-151`
- **Reproduction/limitation:** Script starts two independent Symfony processes with shared configured MySQL/Redis and checks exactly one database queue row. It has no start barrier, repetition, or CI invocation.
- **Dampak:** Stronger than single-process CAS, but does not establish stable distributed behavior across repeated tight races.
- **Bukti:** CI runs `php artisan test` and a Redis queue integration test; it does not run `tests/Concurrency/redis_recovery_concurrency.php`.
- **Recommendation:** Add controlled barrier/repeated runs in isolated disposable MySQL/Redis test DB and execute in CI. Keep destructive `delete()` script out of shared databases.

## F. Version Integrity Review

**Status: NOT SAFE FOR FINAL APPROVAL due VI-01.**

Good controls verified:

- New AI dispatch includes version snapshot. AI commit locks document/student and compares version before mutation.
- AI `failed()` limits legacy null snapshot to version 1 and rejects stale current version.
- Scoped archive is `archives/student_document/{id}/v{n}.{ext}`. Resolution exact-matches version; active v2+ never falls back; v1 legacy fallback requires exactly one candidate.
- New Drive dispatch from AI, recovery, and manual retry carries version/token.
- New Drive claimed success/failure operations check claimed version, token, status `uploading`, and fence ownership.
- Re-upload keeps prior Drive pointer and does not delete old Drive object.

Unmet condition: old Drive payload/callback has no equivalent fail-closed rule. Therefore scenario “v1 Drive job finishes/fails after v2” is tested only for snapshot-carrying jobs, not legacy serialized jobs.

Archive matrix:

| Scenario | Result |
|---|---|
| v1 PDF then v2 JPG | FIXED/TESTED: scoped v2 path selected |
| v1 JPG then v2 PDF | Code supports identically; no explicit regression test found |
| active v2 archive missing, v1 remains | FIXED/TESTED: null resolution, no fallback |
| legacy v1 archive | Compatibility path exists only with exactly one candidate; ambiguity fail-closed |
| old archive deletion | No automatic deletion found |

## G. Recovery & Concurrency Review

**Status: READY FOR FURTHER REMEDIATION.**

- Claim writes pending, token, timestamp before dispatch. Revert predicate is token-scoped.
- Candidate filtering excludes permanent Drive, AI, validation, uploaded, and active normal states from automatic recovery.
- `uploading` stale default 15 minutes exceeds job timeout 210 seconds. Queue `retry_after` 1300 seconds exceeds job timeout.
- Shared Redis lock plus DB CAS is correct shape. `updated_at->toDateTimeString()` CAS remains precision-bounded on MySQL and is an accepted residual risk, not sole safety mechanism.
- **RC-01** prevents claim that current receipt design fully proves no duplicate queued job.
- **RC-02** means counter semantics differ from requested claim-only semantics.

Cross-process script is real independent-process code: same configured MySQL, `GOOGLE_DRIVE_LOCK_STORE=redis`, and database queue. It is not PHPUnit/CI. Audit rerun failed because Redis at `127.0.0.1:6379` returned `Connection refused`; no distributed PASS claim made from this audit.

## H. Database & Migration Review

**Status: READY FOR FURTHER REMEDIATION, no destructive migration found.**

- `2026_12_03_000001...`: additive non-null `upload_version default 1` and `recovery_attempts default 0`; nullable failure/audit pointers; index `(status, failure_stage)`.
- `2026_12_08_000001...`: additive nullable token/timestamp; index `(status, gdrive_dispatched_at)`.
- Both are MySQL 8-compatible table alterations and retain legacy rows. `down()` removes added columns; rollback after data use intentionally loses new tracking fields, so production rollback needs normal migration policy.
- Existing schema only indexes `(student_id, document_type)`; it has no unique constraint and no soft-delete column on `student_documents`.

### DB-01 — Concurrent first upload duplicate rows

- **Severity:** INFO / DEFERRED
- **File/line:** `database/migrations/2026_09_03_000004_create_supporting_tables.php:12-28`; `StudentDocumentController.php:57-73`
- **Scenario:** Two first uploads observe no row; `lockForUpdate()` cannot lock absence without unique constraint; both create.
- **Impact:** duplicate active document rows and ambiguous future update/retry selection.
- **Decision:** Do not add constraint in this audit. Existing data, business rule, and future soft-delete requirements need audit/backfill first. Prior report already declares accepted/deferred risk.

## I. Security Review

Authorization checks remain present for upload/retry/archive flows. Local storage paths are generated/randomized or model-derived. Archive resolver uses exact version regex and avoids prefix-first selection. No SSRF introduced by remediation found.

`SensitiveDataRedactor` retains useful diagnostics: it preserves field labels/context, limits messages, and walks five previous exceptions. Its coverage is incomplete under **SEC-01**. Redaction should be universal at log boundary, not assumed from selected callers.

## J. Test & CI Evidence

### Current local audit runs

| Command | Actual result |
|---|---|
| `GOOGLE_DRIVE_LOCK_STORE=array php ... phpunit Wp051434... Wp05142...` | **PASS** — 50 tests, 238 assertions, 29.7s |
| `vendor/bin/pint --test app config database routes tests bootstrap/app.php` | **PASS** |
| `php artisan schedule:list` | **PASS** — 4 schedules; recovery every 5 min |
| `npm run build` | **PASS** — Vite built 3464 modules; optional `fontaine` warning only |
| SQLite full suite | **FAIL** — 359 tests: 351 passed, 1 failed, 7 skipped, 3085 assertions. Failing `Wp05143GdriveConcurrencyRecoveryTest::test_lock_contention_does_not_exhaust_retry_budget_or_mark_document_failed`, assertion expected 1 got 0. Needs independent root-cause reproduction; this audit does not dismiss it as flaky. |
| MySQL+Redis full suite | **NOT VERIFIED / environment failure** — Redis `Connection refused`: 338 passed, 3 failures, 11 errors, 7 skipped. Failures are contaminated by unavailable Redis, not evidence code behavior passed. |
| `tests/Concurrency/redis_recovery_concurrency.php` | **NOT VERIFIED / environment failure** — both independent workers exited 1 with Redis `Connection refused`; zero jobs dispatched. |

No source change was made by audit. Build did not leave tracked diff. Local untracked project files preserved.

### GitHub CI

Run `48003619602` on exact HEAD `fcec932`: **4/4 PASS**. Workflow MySQL job has Redis service and sets `GOOGLE_DRIVE_LOCK_STORE=redis`, but `QUEUE_CONNECTION=sync`; it does not run manual cross-process script.

## K. Residual Risks

1. **HIGH unresolved:** legacy Drive job payload version/token absence (VI-01).
2. Receipt fixed expiry vs delayed queue ambiguity (RC-01).
3. Recovery attempt semantic mismatch (RC-02).
4. Raw Google exception logging bypass (SEC-01).
5. No unique `(student_id, document_type)` constraint; deferred pending data/business/soft-delete audit.
6. One-level prior Drive pointer only; no full DB version history.
7. MySQL `updated_at` precision constrains CAS; lock is main mitigation.
8. Cross-process proof is manual one-run design and current rerun was blocked by local Redis availability.
9. Latest GitHub CI green, but current local full SQLite run has one real failing assertion requiring investigation.

## L. Final Recommendation

**NOT READY.**

Do not merge PR #15 until at minimum:

1. Fix **VI-01** and add old serialized payload success/failure regression tests.
2. Fix or explicitly redesign **RC-01** receipt/queue liveness model and test delayed queue behavior.
3. Route all Drive exception logs through `SensitiveDataRedactor`.
4. Investigate and stabilize/reconcile current SQLite full-suite failure.
5. Re-run full SQLite, MySQL 8 + Redis, and cross-process script with reachable Redis; capture actual successful output.

No merge, auto-merge, push, force-push, production migration, or code change was performed in this audit.

---

## M. Addendum — WP0.5.14.3.4.4 Remediation Verification

Lima temuan (§E) telah diremediasi pada branch `fix/wp0-5-14-3-4-remediation` setelah audit ini diterbitkan. Ringkasan status per temuan:

| ID | Status | Bukti |
|---|---|---|
| VI-01 | FIXED + TESTED | Gate fail-closed `isUnidentifiedDispatch()`/`isLegacyPayloadAllowed()` di klaim & `failed()`; allowance legacy terbatas hanya v1 tanpa receipt; 5 regression test `test_vi01_*` |
| RC-01 | FIXED + TESTED (database driver) | Floor cutoff turunan queue (`pendingReapCutoff()`) + queue-presence guard (`hasQueuedDispatchJob()`, stat `queued_present`); 3 regression test `test_rc01_*`; keterbatasan non-database driver terdokumentasi |
| SEC-01 | FIXED + TESTED | `uploadFile` & `findOrCreateFolder` log via `SensitiveDataRedactor::redactThrowable()`; 2 regression test `test_sec01_*` |
| RC-02 | FIXED + TESTED | Counter terpisah `pre_dispatch_failures` (migrasi `2026_12_17_000001`); `recordPreDispatchFailure()` untuk missing-archive & outer catch; exhausted/operator/candidate/claim mencakup kedua counter; test Wp051433/c4_02 disesuaikan |
| CONC-01 | FIXED + TESTED (skrip + CI) | Guard DB khusus + preflight Redis + repetition (`PINTU_CONCURRENCY_RUNS`) + cleanup ter-scope; step CI "Cross-process recovery concurrency" pada database disposable |

Verifikasi lokal pasca-remediasi:

| Gate | Hasil |
|---|---|
| Suite Google Drive terkait (Wp051434+Wp051433+Wp05143+Wp05142, array) | **PASS** — 90 tests, 89 passed, 1 skipped, 441 assertions |
| Full suite SQLite (`GOOGLE_DRIVE_LOCK_STORE=array`) | **PASS** — 369 tests, 362 passed, 7 skipped, 3.126 assertions (189,6s); `test_lock_contention_...` yang sebelumnya gagal kini lulus |
| Skrip konkurensi lintas-proses (MySQL 8 + Redis via docker, 3 run) | **PASS** — setiap run tepat 1 dispatch, status `pending`, receipt terisi, versi 1; worker kalah `busy=1` |
| Full suite MySQL 8 + Redis (`GOOGLE_DRIVE_LOCK_STORE=redis`) | **PASS** — 369 tests, 368 passed, 1 skipped, 3.230 assertions |
| `pint --test` (full scope) | **PASS** |
| `schedule:list` / `npm run build` | **PASS** |
| CI GitHub (head remediasi) | **PASS 4/4** — run [`50222873989`](https://github.com/adnrbaonks/Pintu-Madrasah/actions/runs/50222873989) pada head `a1dcfe4`: Validate & format, Build frontend assets, Tests SQLite, Tests MySQL 8 + Redis (termasuk step "Cross-process recovery concurrency": `PASS: 3 run`) |

Catatan flakiness: dua test timing-sensitive (`Wp051431::test_14_and_15_...`, `Wp05143::test_lock_contention_...`) pernah gagal hanya ketika tiga proses pengujian berlomba CPU di mesin yang sama; keduanya lulus di seluruh run bersih (SQLite solo, MySQL+Redis, run terisolasi) dan flake-nya pre-existing (signature sama muncul pada run audit pra-remediasi). Detail di §F.7 laporan remediasi. Test tidak diubah/dinonaktifkan.

Rekomendasi §L (NOT READY) dinyatakan oleh auditor independen pada head `fcec932` dan tetap berlaku untuk head tersebut. Kelima temuan telah diremediasi pada head `a1dcfe4` dengan CI 4/4 PASS (run `50222873989`, termasuk step konkurensi lintas-proses pada MySQL 8 + Redis); evaluasi merge readiness head ini merupakan pekerjaan laporan WP berikutnya.
