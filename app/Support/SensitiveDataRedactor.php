<?php

namespace App\Support;

use Throwable;

/**
 * Redaksi terpusat untuk pesan/log yang berpotensi memuat kredensial.
 *
 * Dipakai oleh GoogleDriveService, job upload, job AI, controller, dan command
 * recovery agar semua jalur memakai pola yang sama dan tidak ada log mentah
 * yang lolos dari satu tempat saja.
 */
final class SensitiveDataRedactor
{
    /**
     * Pola kredensial pada query string, JSON, header Authorization, dan
     * pasangan key=value. Urutan penting: pola spesifik lebih dulu.
     *
     * @var array<int, string>
     */
    private const PATTERNS = [
        '/([?&](?:key|api_key|apikey|access_token|refresh_token|id_token|client_secret|client-key|code)=)[^&\s]+/i',
        '/("(?:access_token|refresh_token|id_token|client_secret|api_key|apikey|private_key)"\s*:\s*")[^"]+/i',
        '/((?:Authorization|authorization)\s*:\s*)(?:Bearer\s+)?[^\s,;"\']+/i',
        '/(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i',
        '/((?:client_secret|client-secret|api_key|apikey|access_token|refresh_token|private_key)\s*[=:]\s*)[^\s&,;"\']+/i',
    ];

    public static function redact(?string $message, int $limit = 300): string
    {
        $message = trim((string) $message);

        foreach (self::PATTERNS as $pattern) {
            $message = preg_replace($pattern, '$1[REDACTED]', $message) ?? $message;
        }

        return mb_substr($message, 0, max(1, $limit));
    }

    /**
     * Redaksi pesan exception beserta rantai previous exception (maksimal 5)
     * agar konteks diagnostik tetap ada tanpa membocorkan kredensial.
     */
    public static function redactThrowable(Throwable $exception, int $limit = 300): string
    {
        $messages = [];
        $current = $exception;
        $depth = 0;

        while ($current !== null && $depth < 5) {
            $safe = self::redact($current->getMessage(), $limit);
            if ($safe !== '') {
                $messages[] = $safe;
            }

            $current = $current->getPrevious();
            $depth++;
        }

        return $messages === [] ? $exception::class : implode(' <- ', $messages);
    }
}
