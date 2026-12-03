<?php

namespace App\Console\Commands;

use App\Jobs\UploadToGoogleDriveJob;
use App\Models\StudentDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
        $cache = $this->lockRepository();

        $cursor = $this->readCursor($cache);
        $wrapped = false;
        $candidates = $this->fetchCandidates($cutoff, $maxAttempts, $cursor, $batchSize);

        if ($candidates->isEmpty() && $cursor !== null) {
            $cursor = null;
            $wrapped = true;
            $candidates = $this->fetchCandidates($cutoff, $maxAttempts, null, $batchSize);
        }

        $exhaustedQuery = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where(function ($query) use ($maxAttempts) {
                $query->where(function ($attempts) use ($maxAttempts) {
                    $attempts->where('upload_retries', '>=', $maxAttempts)
                        ->orWhere('recovery_attempts', '>=', $maxAttempts);
                });
            });

        $exhaustedCount = (clone $exhaustedQuery)->count();

        $operatorQuery = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where(function ($query) use ($maxAttempts) {
                $query->where(function ($exhausted) use ($maxAttempts) {
                    $exhausted->whereIn('status', [
                        StudentDocument::STATUS_AI_COMPLETED,
                        StudentDocument::STATUS_PENDING,
                        StudentDocument::STATUS_FAILED,
                    ])->where(function ($attempts) use ($maxAttempts) {
                        $attempts->where('upload_retries', '>=', $maxAttempts)
                            ->orWhere('recovery_attempts', '>=', $maxAttempts);
                    });
                })->orWhere(function ($permanent) {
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
                if (! $fresh || ! $this->isEligibleForRecovery($fresh)) {
                    $stats['skipped']++;

                    continue;
                }

                if ($cache->has($this->cooldownKey($fresh->id))) {
                    $stats['cooldown']++;
                    $stats['skipped']++;

                    continue;
                }

                $archivePath = $this->findStudentDocumentArchivePath($fresh);
                if ($archivePath === null) {
                    $stats['missing_archive']++;
                    $stats['failed']++;
                    $stats['reasons']['missing_archive'] = ($stats['reasons']['missing_archive'] ?? 0) + 1;

                    $attempts = $this->recordRecoveryFailure($fresh);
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

                // C.3 — klaim atomik SEBELUM dispatch. Hanya pemenang klaim yang
                // boleh mengirim job; dua scheduler paralel tidak dapat
                // mendispatch kandidat yang sama.
                $claimed = $this->claimForDispatch($fresh, $maxAttempts);

                if ($claimed === 0) {
                    $stats['skipped']++;

                    continue;
                }

                try {
                    UploadToGoogleDriveJob::dispatch('student_document', $fresh->id);
                } catch (Throwable $e) {
                    // Dispatch gagal: kembalikan state klaim agar dokumen tidak
                    // tertahan sebagai pending palsu dan tetap dapat dipulihkan.
                    $this->revertClaim($fresh->id, $previousState);
                    $stats['dispatch_failed']++;
                    $stats['failed']++;
                    $stats['reasons']['dispatch_exception'] = ($stats['reasons']['dispatch_exception'] ?? 0) + 1;
                    $this->applyRecoveryCooldown($fresh->id, 1);

                    Log::warning('[RECOVERY] Dispatch job gagal setelah klaim; klaim dikembalikan.', [
                        'document_id' => $fresh->id,
                        'exception_class' => $e::class,
                    ]);

                    continue;
                }

                $stats['dispatched']++;
                $cache->forget($this->cooldownKey($fresh->id));
            } catch (Throwable $e) {
                $stats['failed']++;
                $stats['reasons']['dispatch_exception'] = ($stats['reasons']['dispatch_exception'] ?? 0) + 1;

                $attempts = $this->recordRecoveryFailure($candidate);
                if ($attempts !== null && $attempts >= $maxAttempts) {
                    $stats['needs_operator']++;
                    $stats['newly_exhausted']++;
                    $operatorDocumentIds[] = $candidate->id;
                }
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
            'Pemulihan dokumen selesai — found=%d, dispatched=%d, skipped=%d, busy=%d, cooldown=%d, missing_archive=%d, failed=%d, dispatch_failed=%d, needs_operator=%d, exhausted=%d',
            $stats['found'],
            $stats['dispatched'],
            $stats['skipped'],
            $stats['busy'],
            $stats['cooldown'],
            $stats['missing_archive'],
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

    private function fetchCandidates($cutoff, int $maxAttempts, ?array $cursor, int $batchSize)
    {
        $query = StudentDocument::query()
            ->whereNull('gdrive_file_id')
            ->where('updated_at', '<=', $cutoff)
            ->where(function ($query) {
                $query->where('status', StudentDocument::STATUS_AI_COMPLETED)
                    ->orWhere(function ($failed) {
                        $failed->where('status', StudentDocument::STATUS_FAILED)
                            ->where('failure_stage', StudentDocument::FAILURE_STAGE_DRIVE)
                            ->where('failure_reason', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
                    })
                    // Reaper klaim: pending yang tidak pernah sampai ke worker karena
                    // proses mati setelah klaim sebelum dispatch.
                    ->orWhere('status', StudentDocument::STATUS_PENDING);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('upload_retries')
                    ->orWhere('upload_retries', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('recovery_attempts')
                    ->orWhere('recovery_attempts', '<', $maxAttempts);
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
     * eligible dan belum melewati batas percobaan. Mengembalikan jumlah baris
     * yang diklaim (0 atau 1).
     */
    private function claimForDispatch(StudentDocument $document, int $maxAttempts): int
    {
        $query = DB::table('student_documents')
            ->where('id', $document->id)
            ->whereNull('gdrive_file_id')
            // Compare-and-set terhadap state yang dibaca scheduler. Dua proses
            // yang membaca state sama hanya boleh menghasilkan satu klaim.
            ->whereIn('status', [
                StudentDocument::STATUS_AI_COMPLETED,
                StudentDocument::STATUS_PENDING,
                StudentDocument::STATUS_FAILED,
            ])
            ->where('status', $document->status)
            ->where('updated_at', $document->updated_at?->toDateTimeString())
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('upload_retries')
                    ->orWhere('upload_retries', '<', $maxAttempts);
            })
            ->where(function ($query) use ($maxAttempts) {
                $query->whereNull('recovery_attempts')
                    ->orWhere('recovery_attempts', '<', $maxAttempts);
            });

        if ($document->status === StudentDocument::STATUS_FAILED) {
            $query->where('failure_stage', StudentDocument::FAILURE_STAGE_DRIVE)
                ->where('failure_reason', StudentDocument::FAILURE_REASON_DRIVE_TRANSIENT);
        }

        return $query->update([
            'status' => StudentDocument::STATUS_PENDING,
            'failure_stage' => null,
            'failure_reason' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array{status: string, failure_stage: ?string, failure_reason: ?string}  $previousState
     */
    private function revertClaim(string $documentId, array $previousState): void
    {
        DB::table('student_documents')
            ->where('id', $documentId)
            ->where('status', StudentDocument::STATUS_PENDING)
            ->whereNull('gdrive_file_id')
            ->update([
                'status' => $previousState['status'],
                'failure_stage' => $previousState['failure_stage'],
                'failure_reason' => $previousState['failure_reason'],
                'updated_at' => now(),
            ]);
    }

    private function recordRecoveryFailure(StudentDocument $document): ?int
    {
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
            ])
            ->increment('recovery_attempts');

        if ($updated === 0) {
            return null;
        }

        $attempts = (int) StudentDocument::query()->whereKey($document->id)->value('recovery_attempts');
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

    private function isEligibleForRecovery(StudentDocument $document): bool
    {
        if (filled($document->gdrive_file_id)) {
            return false;
        }

        $statusEligible = $document->status === StudentDocument::STATUS_AI_COMPLETED
            || $document->status === StudentDocument::STATUS_PENDING
            || $document->isRecoverableUploadFailure();

        if (! $statusEligible) {
            return false;
        }

        // AI harus sudah selesai; recovery upload tidak boleh memicu ulang Gemini.
        return is_array($document->ai_verification_result)
            && ! array_key_exists('error', $document->ai_verification_result);
    }

    private function findStudentDocumentArchivePath(StudentDocument $document): ?string
    {
        return collect(Storage::disk('local')->files('archives/student_document'))
            ->first(fn (string $path) => str_starts_with(basename($path), $document->id.'.'));
    }
}
