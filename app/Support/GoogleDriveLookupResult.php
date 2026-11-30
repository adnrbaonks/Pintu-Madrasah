<?php

namespace App\Support;

use App\Exceptions\GoogleDriveLookupException;
use Throwable;

final class GoogleDriveLookupResult
{
    public const STATUS_FOUND = 'FOUND';

    public const STATUS_NOT_FOUND = 'NOT_FOUND';

    public const STATUS_LOOKUP_ERROR = 'LOOKUP_ERROR';

    /**
     * @param  array<string, string>  $appProperties
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $gdriveFileId = null,
        public readonly ?string $gdriveViewUrl = null,
        public readonly array $appProperties = [],
        public readonly ?string $errorReason = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $transient = false,
        public readonly ?string $errorMessage = null,
        public readonly ?Throwable $exception = null,
    ) {}

    /**
     * @param  array<string, string>  $appProperties
     */
    public static function found(string $gdriveFileId, ?string $gdriveViewUrl = null, array $appProperties = []): self
    {
        return new self(
            status: self::STATUS_FOUND,
            gdriveFileId: $gdriveFileId,
            gdriveViewUrl: $gdriveViewUrl,
            appProperties: $appProperties,
        );
    }

    public static function notFound(): self
    {
        return new self(status: self::STATUS_NOT_FOUND);
    }

    public static function error(
        string $reason,
        string $message,
        ?int $httpStatus = null,
        bool $transient = true,
        ?Throwable $exception = null
    ): self {
        return new self(
            status: self::STATUS_LOOKUP_ERROR,
            errorReason: $reason,
            httpStatus: $httpStatus,
            transient: $transient,
            errorMessage: $message,
            exception: $exception,
        );
    }

    public function isFound(): bool
    {
        return $this->status === self::STATUS_FOUND;
    }

    public function isNotFound(): bool
    {
        return $this->status === self::STATUS_NOT_FOUND;
    }

    public function isError(): bool
    {
        return $this->status === self::STATUS_LOOKUP_ERROR;
    }

    /**
     * @return array{gdrive_file_id: string, gdrive_view_url: ?string}|null
     */
    public function toFileArray(): ?array
    {
        if (! $this->isFound() || $this->gdriveFileId === null) {
            return null;
        }

        return [
            'gdrive_file_id' => $this->gdriveFileId,
            'gdrive_view_url' => $this->gdriveViewUrl,
        ];
    }

    public function toException(): GoogleDriveLookupException
    {
        if ($this->exception instanceof GoogleDriveLookupException) {
            return $this->exception;
        }

        return new GoogleDriveLookupException(
            message: $this->errorMessage ?? 'Google Drive idempotency lookup failed.',
            reason: $this->errorReason ?? 'lookup_error',
            httpStatus: $this->httpStatus,
            transient: $this->transient,
            previous: $this->exception,
        );
    }
}
