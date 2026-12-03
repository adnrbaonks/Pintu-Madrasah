<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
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
        'previous_gdrive_file_id',
        'previous_gdrive_view_url',
        'superseded_at',
        'failure_stage',
        'failure_reason',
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
            'superseded_at' => 'datetime',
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
