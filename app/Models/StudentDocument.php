<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StudentDocument extends Model
{
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_AI_COMPLETED = 'ai_completed';

    public const STATUS_PENDING = 'pending';

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_VERIFIED = 'verified';

    public const FAILURE_STAGE_AI = 'ai';

    public const FAILURE_STAGE_DRIVE = 'drive';

    public const FAILURE_STAGE_ARCHIVE = 'archive';

    public const FAILURE_STAGE_DISPATCH = 'dispatch';

    public const FAILURE_STAGE_VALIDATION = 'validation';

    public const FAILURE_REASON_DRIVE_TRANSIENT = 'drive_transient';

    public const FAILURE_REASON_DRIVE_PERMANENT = 'drive_permanent';

    public const FAILURE_REASON_LOCAL_FILE_MISSING = 'local_file_missing';

    public const FAILURE_REASON_QUEUE_UNAVAILABLE = 'queue_unavailable';

    public const FAILURE_REASON_AI_FAILED = 'ai_processing_failed';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'student_id',
        'document_type',
        'gdrive_file_id',
        'gdrive_view_url',
        'file_size',
        'is_verified_ai',
        'ai_verification_result',
        'status',
        'upload_retries',
        'upload_version',
        'recovery_attempts',
        'pre_dispatch_failures',
        'previous_gdrive_file_id',
        'previous_gdrive_view_url',
        'superseded_at',
        'failure_stage',
        'failure_reason',
        'gdrive_dispatch_token',
        'gdrive_dispatched_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'string',
            'student_id' => 'string',
            'is_verified_ai' => 'boolean',
            'ai_verification_result' => 'array',
            'upload_retries' => 'integer',
            'upload_version' => 'integer',
            'recovery_attempts' => 'integer',
            'pre_dispatch_failures' => 'integer',
            'superseded_at' => 'datetime',
            'gdrive_dispatched_at' => 'datetime',
        ];
    }

    /**
     * Versi submission aktif. Baris legacy tanpa kolom versi dianggap versi 1
     * agar idempotency key lama tetap dapat ditemukan.
     */
    public function currentUploadVersion(): int
    {
        return max(1, (int) ($this->upload_version ?? 1));
    }

    /**
     * Path arsip lokal yang terikat pada versi submission.
     *
     * Format baru selalu version-scoped: archives/student_document/{id}/v{n}.{ext}.
     */
    public static function archivePathForVersion(string $documentId, int $version, string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));

        return "archives/student_document/{$documentId}/v{$version}.{$extension}";
    }

    /**
     * Resolusi arsip lokal untuk versi tertentu (default versi aktif).
     *
     * Versi > 1 hanya boleh memakai arsip version-scoped; tidak pernah fallback
     * ke file versi lain. Versi 1 memakai arsip scoped bila ada, lalu fallback
     * ke path legacy `{id}.{ext}` selama tepat satu kandidat ditemukan. Jika
     * kandidat ambigu, hasilnya null sehingga pemanggil wajib gagal eksplisit
     * (tidak menebak file mana yang benar).
     */
    public function findArchivePath(?int $version = null): ?string
    {
        $version ??= $this->currentUploadVersion();
        $directory = "archives/student_document/{$this->id}";
        $pattern = '/^v'.preg_quote((string) $version, '/').'\.[a-z0-9]+$/i';

        $scoped = collect(Storage::disk('local')->files($directory))
            ->filter(fn (string $path): bool => preg_match($pattern, basename($path)) === 1)
            ->values();

        if ($scoped->count() === 1) {
            return $scoped->first();
        }

        if ($scoped->count() > 1 || $version > 1) {
            return null;
        }

        $legacy = collect(Storage::disk('local')->files('archives/student_document'))
            ->filter(fn (string $path): bool => str_starts_with(basename($path), $this->id.'.'))
            ->values();

        return $legacy->count() === 1 ? $legacy->first() : null;
    }

    /**
     * Hanya kegagalan upload Drive yang bersifat transien yang boleh dipulihkan
     * otomatis oleh scheduler. Kegagalan permanen, validasi, AI, dan arsip
     * hilang memerlukan tindakan operator.
     */
    public function isRecoverableUploadFailure(): bool
    {
        return $this->status === self::STATUS_FAILED
            && $this->failure_stage === self::FAILURE_STAGE_DRIVE
            && $this->failure_reason === self::FAILURE_REASON_DRIVE_TRANSIENT;
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(fn ($m) => $m->id ??= (string) Str::uuid());
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function getDocumentTypeLabelAttribute(): string
    {
        return match ($this->document_type) {
            'akta_kelahiran' => 'Akta Kelahiran', 'kartu_keluarga' => 'Kartu Keluarga',
            'ijazah_sd' => 'Ijazah SD/MI', 'foto' => 'Pas Foto', default => ucwords(str_replace('_', ' ', $this->document_type)),
        };
    }
}
