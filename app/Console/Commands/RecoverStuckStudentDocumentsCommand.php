<?php

namespace App\Console\Commands;

use App\Jobs\UploadToGoogleDriveJob;
use App\Models\StudentDocument;
use App\Support\SensitiveDataRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RecoverStuckStudentDocumentsCommand extends Command
{
    private const CURSOR_CACHE_KEY = 'student_document:gdrive_recovery_cursor';

    private const CURSOR_TTL_DAYS = 30;

    protected $signature = 'documents:recover-stuck-gdrive
        {--minutes= : Batas minimum menit dokumen tertahan sebelum dianggap layak dipulihkan}
        {--batch= : Jumlah maksimum dokumen yang diproses dalam satu siklus}';

    protected $description = 'Pulihkan dokumen siswa yang tertahan pada status ai_completed/failed-drive/pending tanpa gdrive_file_id dengan menjadwalkan ulang UploadToGoogleDriveJob secara idempoten dan aman terhadap konkurensi.';

    public function handle(): int
    {
        $minutesOption = $this->option('minutes');
        $staleMinutes = ($minutesOption !== null && $minutesOption !== '')
            ? max(0, (int) $minutesOption)
            : max(1, (int) config('services.google_drive.recovery_stale_minutes', 5));

        $batchOption = $this->option('batch');
        $batchSize = ($batchOption !== null && $batchOption !== '')
            ? max(1, (int) $batchOption)
            : max(1, (int) config('services.google_drive.recovery_batch_size', 50));

        $maxAttempts = max(1, min(20, (int) config('services.google_drive.recovery_max_attempts', 5)));
        $cutoff = now()->subMinutes($staleMinutes);
        $pendingReapCutoff = $this->pendingReapCutoff();
        $uploadingCutoff = now()->subMinutes(max(1, (int) config('services.google_drive.recovery_uploading_stale_minutes', 15)));
        $cache = $this->lockRepository();

        $cursor = $this->readCursor($cache);
        $wrapped = false;
        $candidates = $this->fetchCandidates($cutoff, $pendingReapCutoff, $uploadingCutoff, $maxAttempts, $cursor, $batchSize);

        if ($candidates->isEmpty() && $cursor !== null) {
            $cursor = null;
            $wrapped = true;
            $candidates = $this->fetchCandidates($cutoff, $pendingReapCutoff, $uploadingCutoff, $maxAttempts, null, $batchSize);
        }

        $exhaustedQuery = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where(function ($query) use ($maxAttempts) {
                $query->where(function ($attempts) use ($maxAttempts) {
                    $attempts->where('upload_retries', '>=', $maxAttempts)
                        ->orWhere('recovery_attempts', '>=', $maxAttempts)
                        ->orWhere('pre_dispatch_failures', '>=', $maxAttempts);
                });
            });
        $this->applyRecoverableStatusScope($exhaustedQuery, $pendingReapCutoff);

        $exhaustedCount = (clone $exhaustedQuery)->count();

        $operatorQuery = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where(function ($query) use ($maxAttempts, $pendingReapCutoff) {
                $query->where(function ($exhausted) use ($maxAttempts, $pendingReapCutoff) {
                    $exhausted->where(function ($attempts) use ($maxAttempts) {
                        $attempts->where('upload_retries', '>=', $maxAttempts)
                            ->orWhere('recovery_attempts', '>=', $maxAttempts)
                            ->orWhere('pre_dispatch_failures', '>=', $maxAttempts);
                    });
                    $this->applyRecoverableStatusScope($exhausted, $pendingReapCutoff);
                })->orWhere(function ($permanent) {
                    // Kegagalan permanen tetap dihitung terpisah sebagai
                    // kebutuhan operator, bukan sebagai antrean recovery.
                    $permanent->where('status', StudentDocument::STATUS_FAILED)
                        ->where(function ($reason) {
                            $reason->whereNull('failure_reason')
                                ->orWhere('failure_reason', '!=', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
                        });
                });
            });

        $operatorCount = (clone $operatorQuery)->count();
        $operatorDocumentIds = (clone $operatorQuery)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(10)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $stats = [
            'found' => $candidates->count(),
            'dispatched' => 0,
            'skipped' => 0,
            'busy' => 0,
            'cooldown' => 0,
            'missing_archive' => 0,
            'queued_present' => 0,
            'failed' => 0,
            'dispatch_failed' => 0,
            'needs_operator' => $operatorCount,
            'newly_exhausted' => 0,
            'exhausted' => $exhaustedCount,
            'reasons' => [],
            'stale_minutes' => $staleMinutes,
            'batch_size' => $batchSize,
            'max_attempts' => $maxAttempts,
            'cursor_wrapped' => $wrapped,
        ];

        foreach ($candidates as $candidate) {
            $dispatchLock = $cache->lock('student_document:gdrive_dispatch:'.$candidate->id, 30);

            if (! $dispatchLock->get()) {
                $stats['skipped']++;
                $stats['busy']++;
                $this->writeCursor($cache, $candidate);

                continue;
            }

            try {
                // Pastikan tidak sedang di-upload worker lain saat ini.
                $uploadProbe = $cache->lock(UploadToGoogleDriveJob::lockKey('student_document', $candidate->id), 5);
                if (! $uploadProbe->get()) {
                    $stats['skipped']++;
                    $stats['busy']++;

                    continue;
                }
                $uploadProbe->release();

                $fresh = StudentDocument::find($candidate->id);
                $isStaleUploading = $fresh !== null
                    && $fresh->status === StudentDocument::STATUS_UPLOADING
                    && $this->isStaleUploadingCandidate($fresh, $uploadingCutoff);

                if (! $fresh || ! $this->isEligibleForRecovery($fresh, $isStaleUploading)) {
                    $stats['skipped']++;

                    continue;
                }

                if ($cache->has($this->cooldownKey($fresh->id))) {
                    $stats['cooldown']++;
                    $stats['skipped']++;

                    continue;
                }

                // RC-01: jangan duplikasi job upload yang masih valid menunggu
                // worker di queue, meskipun receipt-nya sudah melewati cutoff.
                if ($this->hasQueuedDispatchJob($fresh)) {
                    $stats['queued_present']++;
                    $stats['skipped']++;

                    continue;
                }

                $archivePath = $fresh->findArchivePath();
                if ($archivePath === null) {
                    $stats['missing_archive']++;
                    $stats['failed']++;
                    $stats['reasons']['missing_archive'] = ($stats['reasons']['missing_archive'] ?? 0) + 1;

                    // RC-02: arsip hilang adalah kegagalan pra-dispatch, bukan
                    // dispatch yang diklaim; gunakan counter terpisah agar
                    // recovery_attempts tetap mencerminkan klaim aktual.
                    $attempts = $this->recordPreDispatchFailure($fresh);
                    if ($attempts !== null && $attempts >= $maxAttempts) {
                        $stats['needs_operator']++;
                        $stats['newly_exhausted']++;
                        $operatorDocumentIds[] = $fresh->id;
                    }

                    continue;
                }

                $previousState = [
                    'status' => $fresh->status,
                    'failure_stage' => $fresh->failure_stage,
                    'failure_reason' => $fresh->failure_reason,
                ];

                // Klaim atomik + rotasi receipt SEBELUM dispatch. Hanya pemenang
                // klaim yang boleh mengirim job; dua scheduler paralel tidak
                // dapat mendispatch kandidat yang sama.
                $dispatchToken = (string) Str::uuid();
                $claimed = $this->claimForDispatch($fresh, $maxAttempts, $isStaleUploading, $dispatchToken);

                if ($claimed === 0) {
                    $stats['skipped']++;

                    continue;
                }

                try {
                    UploadToGoogleDriveJob::dispatch(
                        'student_document',
                        $fresh->id,
                        $fresh->currentUploadVersion(),
                        $dispatchToken
                    );
                } catch (Throwable $e) {
                    // Dispatch gagal: kembalikan state klaim, lalu catat sebagai
                    // percobaan recovery yang benar-benar diklaim (C.6) agar
                    // outage queue tidak berulang tanpa batas.
                    $this->revertClaim($fresh->id, $previousState, $dispatchToken);
                    $stats['dispatch_failed']++;
                    $stats['failed']++;
                    $stats['reasons']['dispatch_exception'] = ($stats['reasons']['dispatch_exception'] ?? 0) + 1;

                    $attempts = $this->recordRecoveryFailure($fresh);
                    if ($attempts !== null && $attempts >= $maxAttempts) {
                        $stats['needs_operator']++;
                        $stats['newly_exhausted']++;
                        $operatorDocumentIds[] = $fresh->id;
                    }

                    Log::warning('[RECOVERY] Dispatch job gagal setelah klaim; klaim dikembalikan.', [
                        'document_id' => $fresh->id,
                        'exception_class' => $e::class,
                        'exception' => SensitiveDataRedactor::redactThrowable($e, 240),
                    ]);

                    continue;
                }

                $stats['dispatched']++;
                $cache->forget($this->cooldownKey($fresh->id));
            } catch (Throwable $e) {
                $stats['failed']++;
                $stats['reasons']['dispatch_exception'] = ($stats['reasons']['dispatch_exception'] ?? 0) + 1;

                // RC-02: exception pada kandidat yang belum diklaim bukan
                // percobaan dispatch; catat pada counter pra-dispatch.
                $attempts = $this->recordPreDispatchFailure($candidate);
                if ($attempts !== null && $attempts >= $maxAttempts) {
                    $stats['needs_operator']++;
                    $stats['newly_exhausted']++;
                    $operatorDocumentIds[] = $candidate->id;
                }

                Log::warning('[RECOVERY] Kandidat gagal diproses sebelum claim.', [
                    'document_id' => $candidate->id,
                    'exception_class' => $e::class,
                    'exception' => SensitiveDataRedactor::redactThrowable($e, 240),
                ]);
            } finally {
                $dispatchLock->release();
                $this->writeCursor($cache, $candidate);
            }
        }

        $logContext = $stats;
        $logContext['operator_document_ids'] = array_slice(array_values(array_unique($operatorDocumentIds)), 0, 10);

        if ($stats['failed'] > 0 || $stats['newly_exhausted'] > 0) {
            Log::warning('[RECOVERY] Siklus pemulihan dokumen selesai dengan kegagalan yang perlu ditindaklanjuti.', $logContext);
        } else {
            Log::info('[RECOVERY] Siklus pemulihan dokumen selesai.', $logContext);
        }

        $this->info(sprintf(
            'Pemulihan dokumen selesai — found=%d, dispatched=%d, skipped=%d, busy=%d, cooldown=%d, missing_archive=%d, queued_present=%d, failed=%d, dispatch_failed=%d, needs_operator=%d, exhausted=%d',
            $stats['found'],
            $stats['dispatched'],
            $stats['skipped'],
            $stats['busy'],
            $stats['cooldown'],
            $stats['missing_archive'],
            $stats['queued_present'],
            $stats['failed'],
            $stats['dispatch_failed'],
            $stats['needs_operator'],
            $stats['exhausted']
        ));

        if ($logContext['operator_document_ids'] !== []) {
            $this->line('Dokumen yang memerlukan investigasi operator: '.implode(', ', $logContext['operator_document_ids']));
        }

        return self::SUCCESS;
    }

    private function lockRepository()
    {
        $store = config('services.google_drive.lock_store');

        return is_string($store) && $store !== '' ? Cache::store($store) : Cache::store();
    }

    /**
     * @return array{updated_at: string, id: string}|null
     */
    private function readCursor($cache): ?array
    {
        $cursor = $cache->get(self::CURSOR_CACHE_KEY);
        if (
            ! is_array($cursor)
            || ! isset($cursor['updated_at'], $cursor['id'])
            || ! is_string($cursor['updated_at'])
            || $cursor['updated_at'] === ''
            || ! is_scalar($cursor['id'])
        ) {
            return null;
        }

        return [
            'updated_at' => $cursor['updated_at'],
            'id' => (string) $cursor['id'],
        ];
    }

    private function writeCursor($cache, StudentDocument $document): void
    {
        $cache->put(self::CURSOR_CACHE_KEY, [
            'updated_at' => $document->updated_at?->toDateTimeString() ?? now()->toDateTimeString(),
            'id' => (string) $document->id,
        ], now()->addDays(self::CURSOR_TTL_DAYS));
    }

    private function fetchCandidates($cutoff, $pendingReapCutoff, $uploadingCutoff, int $maxAttempts, ?array $cursor, int $batchSize)
    {
        $query = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where('updated_at', '<=', $cutoff)
            ->where(function ($query) use ($pendingReapCutoff, $uploadingCutoff) {
                $query->where('status', StudentDocument::STATUS_AI_COMPLETED)
                    ->orWhere(function ($failed) {
                        $failed->where('status', StudentDocument::STATUS_FAILED)
                            ->where('failure_stage', StudentDocument::FAILURE_STAGE_DRIVE)
                            ->where('failure_reason', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
                    })
                    // `pending` normal berarti job sudah terkirim dan mungkin
                    // masih menunggu di queue. Hanya reaping bila receipt
                    // dispatch tidak ada/kedaluwarsa.
                    ->orWhere(function ($pending) use ($pendingReapCutoff) {
                        $pending->where('status', StudentDocument::STATUS_PENDING)
                            ->where(function ($receipt) use ($pendingReapCutoff) {
                                $receipt->whereNull('gdrive_dispatched_at')
                                    ->orWhere('gdrive_dispatched_at', '<=', $pendingReapCutoff);
                            });
                    })
                    // `uploading` hanya dianggap abandoned bila benar-benar
                    // melewati batas stale; worker aktif tidak boleh di-clone.
                    ->orWhere(function ($uploading) use ($uploadingCutoff) {
                        $uploading->where('status', StudentDocument::STATUS_UPLOADING)
                            ->where('updated_at', '<=', $uploadingCutoff)
                            ->where(function ($receipt) use ($uploadingCutoff) {
                                $receipt->whereNull('gdrive_dispatched_at')
                                    ->orWhere('gdrive_dispatched_at', '<=', $uploadingCutoff);
                            });
                    });
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('upload_retries')
                    ->orWhere('upload_retries', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('recovery_attempts')
                    ->orWhere('recovery_attempts', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('pre_dispatch_failures')
                    ->orWhere('pre_dispatch_failures', '<', $maxAttempts);
            });

        if ($cursor !== null) {
            $query->where(function ($query) use ($cursor) {
                $query->where('updated_at', '>', $cursor['updated_at'])
                    ->orWhere(function ($query) use ($cursor) {
                        $query->where('updated_at', $cursor['updated_at'])
                            ->where('id', '>', $cursor['id']);
                    });
            });
        }

        return $query
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($batchSize)
            ->get();
    }

    /**
     * Klaim kondisional: status diubah ke pending hanya jika dokumen masih
     * eligible, receipt lama sudah kedaluwarsa (untuk pending/uploading), dan
     * belum melewati batas percobaan. Receipt baru dirotasi dalam transaksi
     * yang sama sehingga hanya satu scheduler yang dapat dispatch.
     *
     * @return int Jumlah baris yang diklaim (0 atau 1).
     */
    private function claimForDispatch(
        StudentDocument $document,
        int $maxAttempts,
        bool $allowUploading = false,
        ?string $token = null
    ): int {
        $token ??= (string) Str::uuid();
        $pendingReapCutoff = $this->pendingReapCutoff();
        $uploadingCutoff = now()->subMinutes(max(1, (int) config('services.google_drive.recovery_uploading_stale_minutes', 15)));

        $statuses = [
            StudentDocument::STATUS_AI_COMPLETED,
            StudentDocument::STATUS_PENDING,
            StudentDocument::STATUS_FAILED,
        ];
        if ($allowUploading) {
            $statuses[] = StudentDocument::STATUS_UPLOADING;
        }

        $query = DB::table('student_documents')
            ->where('id', $document->id)
            ->whereNull('gdrive_file_id')
            // Compare-and-set terhadap state yang dibaca scheduler. Dua proses
            // yang membaca state sama hanya boleh menghasilkan satu klaim.
            ->whereIn('status', $statuses)
            ->where('status', $document->status)
            ->where('updated_at', $document->updated_at?->toDateTimeString())
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('upload_retries')
                    ->orWhere('upload_retries', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('recovery_attempts')
                    ->orWhere('recovery_attempts', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('pre_dispatch_failures')
                    ->orWhere('pre_dispatch_failures', '<', $maxAttempts);
            });

        if ($document->status === StudentDocument::STATUS_FAILED) {
            $query->where('failure_stage', StudentDocument::FAILURE_STAGE_DRIVE)
                ->where('failure_reason', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
        }

        if ($document->status === StudentDocument::STATUS_PENDING) {
            $query->where(function ($receipt) use ($pendingReapCutoff) {
                $receipt->whereNull('gdrive_dispatched_at')
                    ->orWhere('gdrive_dispatched_at', '<=', $pendingReapCutoff);
            });
        }

        if ($document->status === StudentDocument::STATUS_UPLOADING) {
            $query->where('updated_at', '<=', $uploadingCutoff)
                ->where(function ($receipt) use ($uploadingCutoff) {
                    $receipt->whereNull('gdrive_dispatched_at')
                        ->orWhere('gdrive_dispatched_at', '<=', $uploadingCutoff);
                });
        }

        return $query->update([
            'status' => StudentDocument::STATUS_PENDING,
            'failure_stage' => null,
            'failure_reason' => null,
            'gdrive_dispatch_token' => $token,
            'gdrive_dispatched_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Kembalikan state klaim bila dispatch gagal. Token lama tidak dipulihkan:
     * receipt dikosongkan agar job lama yang mungkin masih hidup tidak dapat
     * menulis hasil ke submission ini.
     *
     * @param  array{status: string, failure_stage: ?string, failure_reason: ?string}  $previousState
     */
    private function revertClaim(string $documentId, array $previousState, string $token): void
    {
        DB::table('student_documents')
            ->where('id', $documentId)
            ->where('status', StudentDocument::STATUS_PENDING)
            ->where('gdrive_dispatch_token', $token)
            ->whereNull('gdrive_file_id')
            ->update([
                'status' => $previousState['status'],
                'failure_stage' => $previousState['failure_stage'],
                'failure_reason' => $previousState['failure_reason'],
                'gdrive_dispatch_token' => null,
                'gdrive_dispatched_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * Cutoff receipt pending diturunkan dari mekanisme queue (RC-01):
     * retry_after + retryUntil + total backoff + margin. Receipt tidak boleh
     * dianggap kedaluwarsa lebih awal dari perkiraan waktu terburuk sebuah job
     * valid masih berada di queue (release/backoff), agar reaper tidak
     * menduplikasi pekerjaan yang masih menunggu worker. Nilai konfigurasi
     * tetap menjadi batas bawah; floor ini menaikkan bila diperlukan.
     *
     * @return Carbon
     */
    private function pendingReapCutoff()
    {
        $configured = max(1, (int) config('services.google_drive.recovery_pending_reap_minutes', 60));
        $queueConnection = (string) config('queue.default', 'sync');
        $retryAfterSeconds = (int) config("queue.connections.{$queueConnection}.retry_after", 0);
        $retryUntilSeconds = max(5, (int) config('services.google_drive.retry_until_minutes', 30)) * 60;
        $backoffSeconds = array_sum((new UploadToGoogleDriveJob('student_document', '0'))->backoff);
        $marginSeconds = 300;
        $derivedFloorMinutes = (int) ceil(($retryAfterSeconds + $retryUntilSeconds + $backoffSeconds + $marginSeconds) / 60);

        return now()->subMinutes(max($configured, $derivedFloorMinutes));
    }

    /**
     * RC-01: bukti keberadaan job upload untuk dokumen ini di queue backend
     * database. Hanya tersedia untuk driver database; backend lain tetap
     * dilindungi fencing token + upload idempoten (lihat laporan audit).
     */
    private function hasQueuedDispatchJob(StudentDocument $document): bool
    {
        if (config('queue.default') !== 'database') {
            return false;
        }

        return DB::table('jobs')
            ->where('payload', 'like', '%UploadToGoogleDriveJob%')
            ->where('payload', 'like', '%'.$document->id.'%')
            ->exists();
    }

    private function recordRecoveryFailure(StudentDocument $document): ?int
    {
        // RC-02: hanya dipanggil untuk dispatch yang BENAR-BENAR diklaim
        // (gagal setelah claim atomik). Kegagalan pra-dispatch memakai
        // recordPreDispatchFailure() agar semantik counter tetap jelas.
        // Jangan menyentuh updated_at di sini: cooldown recovery dikelola eksplisit
        // oleh cache agar kegagalan berulang tidak langsung kembali ke batch berikutnya.
        // Counter terpisah dari upload_retries agar percobaan upload aktual tidak
        // tercampur dengan kegagalan pra-dispatch (C.4).
        $updated = DB::table('student_documents')
            ->where('id', $document->id)
            ->whereNull('gdrive_file_id')
            ->whereIn('status', [
                StudentDocument::STATUS_AI_COMPLETED,
                StudentDocument::STATUS_PENDING,
                StudentDocument::STATUS_FAILED,
                StudentDocument::STATUS_UPLOADING,
            ])
            ->increment('recovery_attempts');

        if ($updated === 0) {
            return null;
        }

        $attempts = (int) StudentDocument::query()->whereKey($document->id)->value('recovery_attempts');
        $this->applyRecoveryCooldown($document->id, $attempts);

        return $attempts;
    }

    /**
     * RC-02: kegagalan pra-dispatch (mis. arsip hilang, exception sebelum
     * klaim) dicatat pada counter terpisah, bukan recovery_attempts.
     */
    private function recordPreDispatchFailure(StudentDocument $document): ?int
    {
        $updated = DB::table('student_documents')
            ->where('id', $document->id)
            ->whereNull('gdrive_file_id')
            ->whereIn('status', [
                StudentDocument::STATUS_AI_COMPLETED,
                StudentDocument::STATUS_PENDING,
                StudentDocument::STATUS_FAILED,
                StudentDocument::STATUS_UPLOADING,
            ])
            ->increment('pre_dispatch_failures');

        if ($updated === 0) {
            return null;
        }

        $attempts = (int) StudentDocument::query()->whereKey($document->id)->value('pre_dispatch_failures');
        $this->applyRecoveryCooldown($document->id, $attempts);

        return $attempts;
    }

    private function applyRecoveryCooldown(string $documentId, int $attempts): void
    {
        $baseSeconds = max(0, (int) config('services.google_drive.recovery_cooldown_seconds', 300));
        if ($baseSeconds === 0) {
            return;
        }

        $maxSeconds = max($baseSeconds, (int) config('services.google_drive.recovery_max_cooldown_seconds', 3600));
        $exponent = min(10, max(0, $attempts - 1));
        $cooldownSeconds = min($maxSeconds, $baseSeconds * (2 ** $exponent));

        $this->lockRepository()->put($this->cooldownKey($documentId), true, $cooldownSeconds);
    }

    private function cooldownKey(string $documentId): string
    {
        return 'student_document:gdrive_recovery_cooldown:'.$documentId;
    }

    private function isEligibleForRecovery(StudentDocument $document, bool $allowStaleUploading = false): bool
    {
        if (filled($document->gdrive_file_id)) {
            return false;
        }

        $statusEligible = $document->status === StudentDocument::STATUS_AI_COMPLETED
            || $document->status === StudentDocument::STATUS_PENDING
            || $document->isRecoverableUploadFailure()
            || ($allowStaleUploading && $document->status === StudentDocument::STATUS_UPLOADING);

        if (! $statusEligible) {
            return false;
        }

        // AI harus sudah selesai; recovery upload tidak boleh memicu ulang Gemini.
        return is_array($document->ai_verification_result)
            && ! array_key_exists('error', $document->ai_verification_result);
    }

    private function isStaleUploadingCandidate(StudentDocument $document, $uploadingCutoff): bool
    {
        return $document->updated_at !== null
            && $document->updated_at->lte($uploadingCutoff)
            && ($document->gdrive_dispatched_at === null
                || $document->gdrive_dispatched_at->lte($uploadingCutoff));
    }

    /**
     * Scope status yang benar-benar dapat dipulihkan otomatis. Status aktif
     * (processing/uploading), uploaded, dan kegagalan permanen tidak dihitung
     * sebagai exhausted agar metrik operator tidak menyesatkan.
     */
    private function applyRecoverableStatusScope($query, $pendingReapCutoff): void
    {
        $query->where(function ($eligible) use ($pendingReapCutoff) {
            $eligible->where('status', StudentDocument::STATUS_AI_COMPLETED)
                ->orWhere(function ($failed) {
                    $failed->where('status', StudentDocument::STATUS_FAILED)
                        ->where('failure_stage', StudentDocument::FAILURE_STAGE_DRIVE)
                        ->where('failure_reason', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
                })
                ->orWhere(function ($pending) use ($pendingReapCutoff) {
                    $pending->where('status', StudentDocument::STATUS_PENDING)
                        ->where(function ($receipt) use ($pendingReapCutoff) {
                            $receipt->whereNull('gdrive_dispatched_at')
                                ->orWhere('gdrive_dispatched_at', '<=', $pendingReapCutoff);
                        });
                });
        });
    }
}
