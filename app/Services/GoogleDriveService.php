<?php

namespace App\Services;

use App\Exceptions\GoogleDriveLookupException;
use App\Models\AcademicYear;
use App\Models\Student;
use App\Support\GoogleDriveLookupResult;
use App\Support\SensitiveDataRedactor;
use Google\Service\Drive\FileList as GoogleDriveFileList;
use Google\Service\Exception as GoogleServiceException;
use Google_Client;
use Google_Service_Drive;
use Google_Service_Drive_DriveFile;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleDriveService
{
    public const IDEMPOTENCY_PROPERTY_KEY = 'pintu_idempotency_key';

    /**
     * Properti versi submission. Hanya diverifikasi bila caller secara eksplisit
     * meminta versi > 1, sehingga file legacy versi 1 tetap kompatibel.
     */
    public const VERSION_PROPERTY_KEY = 'pintu_doc_version';

    /**
     * Field appProperties yang wajib membuktikan identitas dokumen.
     *
     * @var array<int, string>
     */
    public const IDENTITY_METADATA_FIELDS = ['pintu_doc_type', 'pintu_doc_id'];

    protected Google_Client $client;

    protected Google_Service_Drive $service;

    protected ?string $folderId;

    public function __construct()
    {
        $this->client = new Google_Client;

        $connectTimeout = max(5, (int) config('services.google_drive.http_connect_timeout', 15));
        $httpTimeout = max($connectTimeout + 5, (int) config('services.google_drive.http_timeout', 120));
        $this->client->setHttpClient(new GuzzleClient([
            'connect_timeout' => $connectTimeout,
            'timeout' => $httpTimeout,
        ]));

        // ── Prioritas 1: Service Account (sesuai blueprint + .env.example) ──
        $saJson = config('services.google_drive.service_account_json');
        if (is_string($saJson) && $saJson !== '' && file_exists($saJson)) {
            $this->client->setAuthConfig($saJson);
            $this->client->addScope(Google_Service_Drive::DRIVE_FILE);
        } else {
            // ── Fallback: OAuth refresh-token (legacy GDRIVE_*) ──
            $clientId = config('services.google_drive.client_id');
            $clientSecret = config('services.google_drive.client_secret');
            $refreshToken = config('services.google_drive.refresh_token');

            if (is_string($clientId) && $clientId !== '') {
                $this->client->setClientId($clientId);
            }
            if (is_string($clientSecret) && $clientSecret !== '') {
                $this->client->setClientSecret($clientSecret);
            }
            if (is_string($refreshToken) && $refreshToken !== '') {
                $this->client->refreshToken($refreshToken);
            }
        }

        $this->service = new Google_Service_Drive($this->client);
        $folderId = config('services.google_drive.folder_id');
        $this->folderId = is_string($folderId) && $folderId !== '' ? $folderId : null;
    }

    /**
     * Ganti HTTP client Guzzle internal (berguna untuk pengujian/transport kustom).
     */
    public function setHttpClient(GuzzleClient $httpClient): void
    {
        $this->client->setHttpClient($httpClient);
    }

    /**
     * Buat kunci idempotensi stabil berbasis tipe, ID entitas, dan versi submission.
     *
     * Versi 1 sengaja mempertahankan format legacy tanpa suffix agar file yang
     * sudah terunggah sebelum fitur versioning tetap ditemukan. Versi 2 dan
     * seterusnya memakai suffix `:v{n}` sehingga re-upload sah menghasilkan
     * identitas upload baru, sementara retry pada versi yang sama tetap
     * idempoten.
     */
    public function buildIdempotencyKey(string $type, string $modelId, ?int $version = null): string
    {
        if ($version === null || $version <= 1) {
            return hash('sha256', "pintu:{$type}:{$modelId}");
        }

        return hash('sha256', "pintu:{$type}:{$modelId}:v{$version}");
    }

    /**
     * Lookup idempotency lintas folder berbasis appProperties dengan 3 status eksplisit:
     * - FOUND: file ditemukan dan appProperties cocok dengan identitas dokumen.
     * - NOT_FOUND: pencarian valid ke Google Drive berhasil dan file belum ada.
     * - LOOKUP_ERROR: timeout, jaringan, auth/rate-limit/server error, metadata_conflict,
     *   metadata_incomplete, atau respons tidak valid.
     *
     * Pencarian sengaja tidak membatasi `'<folderId>' in parents` agar file yang berada di
     * folder arsip tahun ajaran lama atau dipindahkan admin tetap ditemukan dalam ruang Drive
     * yang dikelola aplikasi (scope DRIVE_FILE + appProperties privat per aplikasi).
     *
     * @param  array<string, string>  $expectedMetadata
     */
    public function lookupFileByIdempotencyKey(
        string $idempotencyKey,
        ?string $folderId = null,
        array $expectedMetadata = [],
        ?float $requestTimeout = null,
        ?float $connectTimeout = null
    ): GoogleDriveLookupResult {
        if (! isset($this->service)) {
            return GoogleDriveLookupResult::error(
                reason: 'service_uninitialized',
                message: 'Google Drive service client is not initialized.',
                httpStatus: null,
                transient: false,
            );
        }

        try {
            $safeKey = str_replace("'", "\\'", $idempotencyKey);
            $query = sprintf(
                "appProperties has { key='%s' and value='%s' } and trashed=false",
                self::IDEMPOTENCY_PROPERTY_KEY,
                $safeKey
            );

            $maxPages = max(1, min(100, (int) config('services.google_drive.lookup_max_pages', 20)));
            $pageSize = max(1, min(1000, (int) config('services.google_drive.lookup_page_size', 100)));

            $params = [
                'q' => $query,
                'fields' => 'nextPageToken, files(id, name, webViewLink, parents, appProperties, createdTime)',
                'pageSize' => $pageSize,
                'orderBy' => 'createdTime asc',
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true,
            ];

            $sharedDriveId = config('services.google_drive.shared_drive_id');
            if (is_string($sharedDriveId) && $sharedDriveId !== '') {
                $params['corpora'] = 'drive';
                $params['driveId'] = $sharedDriveId;
            }

            $pageToken = null;
            $pagesFetched = 0;
            $seenPageTokens = [];
            $lookupBudgetSeconds = $requestTimeout !== null
                ? max(0.05, (float) $requestTimeout)
                : max(0.05, min(300.0, (float) config('services.google_drive.lookup_max_total_seconds', 60)));
            $lookupDeadline = $this->monotonicNowSeconds() + $lookupBudgetSeconds;

            while (true) {
                if ($pagesFetched >= $maxPages) {
                    return GoogleDriveLookupResult::error(
                        reason: 'pagination_limit_exceeded',
                        message: sprintf(
                            'Google Drive idempotency lookup stopped after %d page(s) while nextPageToken was still present; refusing to conclude NOT_FOUND or upload.',
                            $pagesFetched
                        ),
                        httpStatus: null,
                        transient: true,
                    );
                }

                if (is_string($pageToken) && $pageToken !== '') {
                    $params['pageToken'] = $pageToken;
                } else {
                    unset($params['pageToken']);
                }

                $pageTimeout = $lookupBudgetSeconds;
                $pageConnectTimeout = $connectTimeout;

                $remainingSeconds = $lookupDeadline - $this->monotonicNowSeconds();
                if ($remainingSeconds < 0.05) {
                    return GoogleDriveLookupResult::error(
                        reason: 'lookup_deadline_exceeded',
                        message: 'Google Drive idempotency lookup deadline was exhausted before the next page could be checked.',
                        httpStatus: null,
                        transient: true,
                    );
                }

                $pageTimeout = round(min($lookupBudgetSeconds, $remainingSeconds), 3);
                $pageConnectTimeout = round(min((float) ($connectTimeout ?? $pageTimeout), $pageTimeout), 3);

                $found = $this->withScopedHttpTimeout(
                    $pageTimeout,
                    $pageConnectTimeout,
                    fn () => $this->service->files->listFiles($params)
                );

                $pagesFetched++;

                if (! ($found instanceof GoogleDriveFileList) && (! is_object($found) || ! method_exists($found, 'getFiles'))) {
                    return GoogleDriveLookupResult::error(
                        reason: 'invalid_response',
                        message: 'Google Drive lookup returned an invalid response object.',
                        httpStatus: null,
                        transient: true,
                    );
                }

                $files = $found->getFiles();
                if (! is_array($files)) {
                    return GoogleDriveLookupResult::error(
                        reason: 'invalid_response',
                        message: 'Google Drive lookup returned a non-array file list.',
                        httpStatus: null,
                        transient: true,
                    );
                }

                foreach ($files as $candidate) {
                    if (! is_object($candidate) || ! method_exists($candidate, 'getId')) {
                        return GoogleDriveLookupResult::error(
                            reason: 'invalid_response',
                            message: 'Google Drive lookup returned a malformed file entry.',
                            httpStatus: null,
                            transient: true,
                        );
                    }

                    $fileId = $candidate->getId();
                    if (! is_string($fileId) || $fileId === '') {
                        return GoogleDriveLookupResult::error(
                            reason: 'invalid_response',
                            message: 'Google Drive lookup returned a file entry without a valid ID.',
                            httpStatus: null,
                            transient: true,
                        );
                    }

                    $rawProps = method_exists($candidate, 'getAppProperties') ? $candidate->getAppProperties() : null;
                    if (! is_array($rawProps)) {
                        return GoogleDriveLookupResult::error(
                            reason: 'invalid_response',
                            message: 'Google Drive lookup response is missing appProperties metadata required for verification.',
                            httpStatus: null,
                            transient: true,
                        );
                    }

                    $normalizedProps = [];
                    foreach ($rawProps as $k => $v) {
                        if (is_string($k) && is_scalar($v)) {
                            $normalizedProps[$k] = (string) $v;
                        }
                    }

                    $storedKey = $normalizedProps[self::IDEMPOTENCY_PROPERTY_KEY] ?? null;
                    if (! is_string($storedKey) || ! hash_equals($idempotencyKey, $storedKey)) {
                        Log::warning('[GDRIVE] Mengabaikan kandidat file dengan appProperties idempotency key tidak cocok.', [
                            'candidate_file_id' => $fileId,
                            'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                        ]);

                        continue;
                    }

                    $integrity = $this->classifyMetadataIntegrity($normalizedProps, $expectedMetadata);
                    if ($integrity['status'] !== 'ok') {
                        $reason = $integrity['status'] === 'incomplete'
                            ? 'metadata_incomplete'
                            : 'metadata_conflict';

                        Log::error('[GDRIVE] Metadata identitas dokumen tidak lengkap atau bertentangan pada file dengan idempotency key yang sama (fail-closed).', [
                            'candidate_file_id' => $fileId,
                            'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                            'reason' => $reason,
                            'affected_fields' => $integrity['fields'],
                            'expected_doc_type' => $expectedMetadata['pintu_doc_type'] ?? null,
                            'stored_doc_type' => $normalizedProps['pintu_doc_type'] ?? null,
                            'expected_doc_id' => $expectedMetadata['pintu_doc_id'] ?? null,
                            'stored_doc_id' => $normalizedProps['pintu_doc_id'] ?? null,
                        ]);

                        return GoogleDriveLookupResult::error(
                            reason: $reason,
                            message: sprintf(
                                'Google Drive identity metadata %s for idempotency key prefix %s (%s).',
                                $reason === 'metadata_incomplete' ? 'is missing or empty' : 'does not match the expected document',
                                substr($idempotencyKey, 0, 12),
                                implode(', ', $integrity['fields'])
                            ),
                            httpStatus: null,
                            transient: false,
                        );
                    }

                    $viewUrl = method_exists($candidate, 'getWebViewLink') ? $candidate->getWebViewLink() : null;

                    return GoogleDriveLookupResult::found(
                        gdriveFileId: $fileId,
                        gdriveViewUrl: is_string($viewUrl) ? $viewUrl : null,
                        appProperties: $normalizedProps,
                    );
                }

                $nextPageToken = method_exists($found, 'getNextPageToken') ? $found->getNextPageToken() : null;

                if ($nextPageToken === null || $nextPageToken === '') {
                    return GoogleDriveLookupResult::notFound();
                }

                if (! is_string($nextPageToken)) {
                    return GoogleDriveLookupResult::error(
                        reason: 'pagination_token_invalid',
                        message: 'Google Drive lookup returned a non-string nextPageToken.',
                        httpStatus: null,
                        transient: false,
                    );
                }

                if (isset($seenPageTokens[$nextPageToken])) {
                    return GoogleDriveLookupResult::error(
                        reason: 'pagination_token_invalid',
                        message: 'Google Drive lookup returned a repeated nextPageToken; pagination cannot be completed confidently.',
                        httpStatus: null,
                        transient: false,
                    );
                }

                $seenPageTokens[$nextPageToken] = true;
                $pageToken = $nextPageToken;
            }
        } catch (Throwable $e) {
            $classified = self::classifyDriveException($e);

            Log::warning('[GDRIVE] Gagal memeriksa file eksisting berdasarkan idempotency key (fail-closed)', [
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                'reason' => $classified['reason'],
                'http_status' => $classified['http_status'],
                'transient' => $classified['transient'],
                'error' => $this->redactSensitive($e->getMessage()),
            ]);

            return GoogleDriveLookupResult::error(
                reason: $classified['reason'],
                message: 'Google Drive idempotency lookup failed ('.$classified['reason'].'): '.$this->redactSensitive($e->getMessage()),
                httpStatus: $classified['http_status'],
                transient: $classified['transient'],
                exception: $e,
            );
        }
    }

    /**
     * Cari file yang sudah terunggah di Google Drive berdasarkan appProperties idempotency key.
     *
     * Mengembalikan array file saat FOUND, null saat NOT_FOUND yang terverifikasi,
     * dan melempar GoogleDriveLookupException saat LOOKUP_ERROR (termasuk metadata_conflict
     * dan metadata_incomplete).
     *
     * @return array{gdrive_file_id: string, gdrive_view_url: ?string}|null
     *
     * @throws GoogleDriveLookupException
     */
    public function findFileByIdempotencyKey(string $idempotencyKey, ?string $folderId = null): ?array
    {
        $result = $this->lookupFileByIdempotencyKey($idempotencyKey, $folderId);

        if ($result->isError()) {
            throw $result->toException();
        }

        return $result->toFileArray();
    }

    /**
     * Unggah file dengan pola effectively-once (fail-closed):
     * 1) Pra-upload lookup lintas folder berdasarkan appProperties idempotency key.
     *    - FOUND -> kembalikan file eksisting tanpa upload baru.
     *    - LOOKUP_ERROR -> lempar GoogleDriveLookupException (TIDAK melakukan upload baru).
     *    - NOT_FOUND -> lanjutkan upload baru dengan menyematkan appProperties.
     * 2) Jika upload mengalami error ambigu/sementara (timeout, jaringan, 408/429/5xx),
     *    lakukan rekonsiliasi berbatas dengan exponential backoff untuk menangani
     *    eventual consistency Google Drive sebelum melempar error agar queue melakukan retry.
     *
     * @param  array<string, string>  $metadata
     * @return array{gdrive_file_id: string, gdrive_view_url: ?string}|null
     */
    public function uploadFileIdempotent(
        string $filePath,
        string $mimeType,
        string $originalName,
        ?string $folderId,
        string $idempotencyKey,
        array $metadata = []
    ): ?array {
        // Kompatibilitas dengan subclass test yang hanya meng-override uploadFile() tanpa menginisialisasi service Drive.
        if (static::class !== self::class && ! isset($this->service)) {
            return $this->uploadFile($filePath, $mimeType, $originalName, $folderId);
        }

        $lookup = $this->lookupFileByIdempotencyKey($idempotencyKey, $folderId, $metadata);
        if ($lookup->isFound()) {
            Log::info('[GDRIVE] File eksisting ditemukan melalui idempotency key; upload duplikat dilewati.', [
                'file_id' => $lookup->gdriveFileId,
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
            ]);

            return $lookup->toFileArray();
        }

        if ($lookup->isError()) {
            throw $lookup->toException();
        }

        $targetFolder = $folderId ?? $this->folderId;
        if (! $targetFolder) {
            Log::warning('[GDRIVE] Folder ID belum dikonfigurasi (GOOGLE_DRIVE_FOLDER_ID)');

            return null;
        }

        $appProperties = array_merge($metadata, [
            self::IDEMPOTENCY_PROPERTY_KEY => $idempotencyKey,
        ]);

        try {
            $file = new Google_Service_Drive_DriveFile;
            $file->setName($originalName);
            $file->setParents([$targetFolder]);
            $file->setAppProperties($appProperties);

            $result = $this->service->files->create(
                $file,
                [
                    'data' => file_get_contents($filePath),
                    'mimeType' => $mimeType,
                    'uploadType' => 'multipart',
                    'fields' => 'id, webViewLink, appProperties',
                    'supportsAllDrives' => true,
                ]
            );

            $uploadedId = $result->getId();
            if (! is_string($uploadedId) || $uploadedId === '') {
                throw new \RuntimeException('Google Drive upload returned an empty file ID.');
            }

            Log::info('[GDRIVE] File uploaded successfully (private ACL, idempotent metadata)', [
                'file_id' => $uploadedId,
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
            ]);

            return [
                'gdrive_file_id' => $uploadedId,
                'gdrive_view_url' => $result->getWebViewLink(),
            ];
        } catch (Throwable $e) {
            $uploadError = self::classifyDriveException($e);

            Log::warning('[GDRIVE] Upload gagal atau timeout; mengevaluasi rekonsiliasi via idempotency key.', [
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                'reason' => $uploadError['reason'],
                'http_status' => $uploadError['http_status'],
                'transient' => $uploadError['transient'],
                'error' => $this->redactSensitive($e->getMessage()),
            ]);

            if (! $uploadError['transient']) {
                throw $e;
            }

            return $this->reconcileAfterUploadFailure($idempotencyKey, $folderId, $metadata, $e);
        }
    }

    /**
     * Rekonsiliasi berbatas pasca-timeout/error upload sementara dengan hard wall-clock deadline
     * (berbasis monotonic clock) dan exponential backoff untuk mengantisipasi eventual consistency
     * pencarian appProperties Google Drive.
     *
     * Setiap HTTP lookup yang dikirim di dalam fase rekonsiliasi dibatasi agar `timeout` dan
     * `connect_timeout` Guzzle tidak pernah melebihi sisa waktu hingga deadline.
     *
     * Tidak pernah memicu upload ulang di dalam pemanggilan yang sama. Jika tetap tidak
     * konklusif setelah batas percobaan atau deadline wall-clock tercapai, lempar exception
     * agar Laravel Queue menjalankan retry sesuai kebijakan (backoff + maxExceptions + retryUntil).
     *
     * @param  array<string, string>  $metadata
     * @return array{gdrive_file_id: string, gdrive_view_url: ?string}
     */
    protected function reconcileAfterUploadFailure(
        string $idempotencyKey,
        ?string $folderId,
        array $metadata,
        Throwable $uploadException
    ): array {
        $maxAttempts = max(1, min(5, (int) config('services.google_drive.reconcile_max_attempts', 3)));
        $initialDelayMs = max(0, min(5000, (int) config('services.google_drive.reconcile_initial_delay_ms', 500)));
        $maxTotalSeconds = max(1, min(30, (int) config('services.google_drive.reconcile_max_total_seconds', 15)));
        $defaultConnectTimeout = max(1, (int) config('services.google_drive.http_connect_timeout', 15));
        $defaultHttpTimeout = max($defaultConnectTimeout, (int) config('services.google_drive.http_timeout', 120));

        $deadline = $this->monotonicNowSeconds() + $maxTotalSeconds;
        $minUsableRequestWindowSeconds = 0.05;

        $lastResult = null;
        $attemptsExecuted = 0;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $remainingSeconds = $deadline - $this->monotonicNowSeconds();
            if ($remainingSeconds < $minUsableRequestWindowSeconds) {
                break;
            }

            if ($initialDelayMs > 0) {
                $plannedDelaySeconds = ($initialDelayMs * (2 ** ($attempt - 1))) / 1000;
                if (($remainingSeconds - $plannedDelaySeconds) < $minUsableRequestWindowSeconds) {
                    break;
                }

                $this->sleepMilliseconds((int) floor($plannedDelaySeconds * 1000));

                $remainingSeconds = $deadline - $this->monotonicNowSeconds();
                if ($remainingSeconds < $minUsableRequestWindowSeconds) {
                    break;
                }
            }

            $effectiveTimeout = round(min((float) $defaultHttpTimeout, $remainingSeconds), 3);
            $effectiveConnectTimeout = round(min((float) $defaultConnectTimeout, $effectiveTimeout), 3);

            $attemptsExecuted++;
            $result = $this->lookupFileByIdempotencyKey(
                idempotencyKey: $idempotencyKey,
                folderId: $folderId,
                expectedMetadata: $metadata,
                requestTimeout: $effectiveTimeout,
                connectTimeout: $effectiveConnectTimeout,
            );
            $lastResult = $result;

            if ($result->isFound()) {
                Log::info('[GDRIVE] Rekonsiliasi pasca-timeout berhasil menemukan file di Google Drive.', [
                    'file_id' => $result->gdriveFileId,
                    'attempt' => $attempt,
                    'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                ]);

                return $result->toFileArray();
            }

            if ($result->isError() && ! $result->transient) {
                throw $result->toException();
            }
        }

        if ($lastResult !== null && $lastResult->isError() && $lastResult->errorReason !== 'timeout') {
            throw $lastResult->toException();
        }

        throw new GoogleDriveLookupException(
            message: sprintf(
                'Google Drive post-timeout reconciliation was inconclusive after %d/%d lookup attempt(s) within %ds deadline; deferring to queue retry.',
                $attemptsExecuted,
                $maxAttempts,
                $maxTotalSeconds
            ),
            reason: 'reconciliation_inconclusive',
            httpStatus: null,
            transient: true,
            previous: $lastResult?->exception ?? $uploadException,
        );
    }

    /**
     * Eksekusi operasi Drive API dengan pembatasan timeout Guzzle per-request
     * tanpa mengubah konfigurasi timeout permanen milik client utama.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withScopedHttpTimeout(float $timeoutSeconds, float $connectTimeoutSeconds, callable $callback): mixed
    {
        $originalClient = $this->client->getHttpClient();
        $baseConfig = method_exists($originalClient, 'getConfig') ? (array) $originalClient->getConfig() : [];

        $scopedConfig = $baseConfig;
        $scopedConfig['timeout'] = $timeoutSeconds;
        $scopedConfig['connect_timeout'] = min($connectTimeoutSeconds, $timeoutSeconds);

        $this->client->setHttpClient(new GuzzleClient($scopedConfig));

        try {
            return $callback();
        } finally {
            $this->client->setHttpClient($originalClient);
        }
    }

    protected function monotonicNowSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    protected function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }

    /**
     * Klasifikasikan integritas metadata identitas dokumen pada appProperties.
     *
     * Ketersediaan kedua field identitas selalu diwajibkan. Metadata yang hilang atau
     * kosong diklasifikasikan sebagai `incomplete` dan tidak pernah dianggap sebagai
     * kecocokan implisit. Field yang tersedia namun berbeda dari nilai yang diharapkan
     * diklasifikasikan sebagai `conflict`.
     *
     * @param  array<string, string>  $storedProps
     * @param  array<string, string>  $expectedMetadata
     * @return array{status: 'ok'|'incomplete'|'conflict', fields: array<int, string>}
     */
    protected function classifyMetadataIntegrity(array $storedProps, array $expectedMetadata): array
    {
        $incompleteFields = [];
        $conflictFields = [];

        foreach (self::IDENTITY_METADATA_FIELDS as $key) {
            $storedValue = $storedProps[$key] ?? null;
            $storedIsPresent = is_scalar($storedValue) && trim((string) $storedValue) !== '';

            if (! $storedIsPresent) {
                $incompleteFields[] = $key;

                continue;
            }

            $expectedValue = $expectedMetadata[$key] ?? null;
            $expectedIsPresent = is_scalar($expectedValue) && trim((string) $expectedValue) !== '';

            if ($expectedIsPresent && ! hash_equals((string) $expectedValue, (string) $storedValue)) {
                $conflictFields[] = $key;
            }
        }

        $expectedVersion = $expectedMetadata[self::VERSION_PROPERTY_KEY] ?? null;
        if ($expectedVersion !== null) {
            $expectedVersion = trim((string) $expectedVersion);
            $storedVersion = $storedProps[self::VERSION_PROPERTY_KEY] ?? null;
            $storedVersion = is_scalar($storedVersion) ? trim((string) $storedVersion) : '';

            // Versi hanya diverifikasi bila diminta eksplisit (versi > 1), sehingga
            // file legacy versi 1 tanpa properti versi tetap kompatibel.
            if ($expectedVersion !== '' && ($storedVersion === '' || ! hash_equals($expectedVersion, $storedVersion))) {
                $conflictFields[] = self::VERSION_PROPERTY_KEY;
            }
        }

        if ($incompleteFields !== []) {
            return ['status' => 'incomplete', 'fields' => $incompleteFields];
        }

        if ($conflictFields !== []) {
            return ['status' => 'conflict', 'fields' => $conflictFields];
        }

        return ['status' => 'ok', 'fields' => []];
    }

    /**
     * Kembalikan daftar field metadata identitas dokumen yang hilang, kosong, atau bertentangan.
     *
     * @param  array<string, string>  $storedProps
     * @param  array<string, string>  $expectedMetadata
     * @return array<int, string>
     */
    protected function detectMetadataConflicts(array $storedProps, array $expectedMetadata): array
    {
        return $this->classifyMetadataIntegrity($storedProps, $expectedMetadata)['fields'];
    }

    /**
     * Pastikan metadata identitas dokumen lengkap dan (bila diharapkan) cocok.
     *
     * @param  array<string, string>  $storedProps
     * @param  array<string, string>  $expectedMetadata
     */
    protected function matchesExpectedMetadata(array $storedProps, array $expectedMetadata): bool
    {
        return $this->classifyMetadataIntegrity($storedProps, $expectedMetadata)['status'] === 'ok';
    }

    /**
     * Redaksi nilai sensitif dari pesan exception pihak ketiga sebelum masuk log.
     *
     * Tidak menghilangkan reason/status teknis yang dibutuhkan debugging, tetapi
     * mencegah API key, OAuth token, dan authorization header ikut tersimpan.
     */
    protected function redactSensitive(?string $message): string
    {
        return SensitiveDataRedactor::redact($message);
    }

    /**
     * Klasifikasikan exception Google Drive / Guzzle menjadi reason, HTTP status, dan sifat transient.
     *
     * Klasifikasi memakai status HTTP + reason terstruktur dari Google
     * (`error.errors[].reason`), bukan substring mentah. 403 dengan reason
     * rate limit tetap transien; 403 permission/config permanen; reason 403
     * yang tidak dikenal diperlakukan konservatif sebagai permanen agar tidak
     * berputar tanpa batas, sementara rekonsiliasi tetap aman.
     *
     * @return array{reason: string, http_status: ?int, transient: bool}
     */
    public static function classifyDriveException(Throwable $e): array
    {
        if ($e instanceof GoogleDriveLookupException) {
            return [
                'reason' => $e->reason(),
                'http_status' => $e->httpStatus(),
                'transient' => $e->isTransient(),
            ];
        }

        $httpStatus = null;

        if ($e instanceof GoogleServiceException) {
            $code = (int) $e->getCode();
            if ($code >= 400 && $code <= 599) {
                $httpStatus = $code;
            }
        } elseif ($e instanceof RequestException && $e->hasResponse()) {
            $httpStatus = $e->getResponse()?->getStatusCode();
        } elseif ((int) $e->getCode() >= 400 && (int) $e->getCode() <= 599) {
            $httpStatus = (int) $e->getCode();
        }

        $providerReason = self::extractProviderReason($e);
        $normalizedReason = $providerReason !== null ? strtolower($providerReason) : null;

        if ($httpStatus === 401) {
            return ['reason' => 'http_401', 'http_status' => 401, 'transient' => false];
        }

        if ($httpStatus === 403) {
            $transientReasons = [
                'ratelimitexceeded',
                'userratelimitexceeded',
                'quotaexceeded',
                'rate_limit_exceeded',
                'rate limit exceeded',
            ];
            $permanentReasons = [
                'permissiondenied',
                'permission_denied',
                'insufficientfilepermissions',
                'insufficient permissions',
                'forbidden',
                'accessnotconfigured',
                'invalidcredentials',
                'invalid_credentials',
                'unauthorized',
                'autherror',
                'domainpolicy',
            ];

            if ($normalizedReason !== null && in_array($normalizedReason, $transientReasons, true)) {
                return [
                    'reason' => 'http_403_rate_limit',
                    'http_status' => 403,
                    'transient' => true,
                ];
            }

            if ($normalizedReason !== null && in_array($normalizedReason, $permanentReasons, true)) {
                return ['reason' => 'http_403', 'http_status' => 403, 'transient' => false];
            }

            // Reason tidak dikenal: hanya pesan rate-limit eksplisit yang boleh
            // dianggap transien; selain itu konservatif permanen.
            if (preg_match('/\brate\s*limit\b|\bquota\s+exceeded\b/i', $e->getMessage()) === 1) {
                return [
                    'reason' => 'http_403_rate_limit',
                    'http_status' => 403,
                    'transient' => true,
                ];
            }

            return ['reason' => 'http_403', 'http_status' => 403, 'transient' => false];
        }

        if ($httpStatus === 429) {
            return ['reason' => 'http_429', 'http_status' => 429, 'transient' => true];
        }

        if ($httpStatus === 408) {
            return ['reason' => 'timeout', 'http_status' => 408, 'transient' => true];
        }

        if ($httpStatus !== null && $httpStatus >= 500 && $httpStatus <= 599) {
            return ['reason' => 'http_'.$httpStatus, 'http_status' => $httpStatus, 'transient' => true];
        }

        if ($httpStatus !== null && $httpStatus >= 400 && $httpStatus < 500) {
            return ['reason' => 'http_'.$httpStatus, 'http_status' => $httpStatus, 'transient' => false];
        }

        $message = strtolower($e->getMessage());
        if (
            str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'curl error 28')
        ) {
            return ['reason' => 'timeout', 'http_status' => null, 'transient' => true];
        }

        if ($e instanceof ConnectException) {
            return ['reason' => 'network_error', 'http_status' => null, 'transient' => true];
        }

        return ['reason' => 'lookup_error', 'http_status' => $httpStatus, 'transient' => true];
    }

    /**
     * Ambil reason terstruktur dari Google Service Exception atau body Guzzle.
     */
    private static function extractProviderReason(Throwable $e): ?string
    {
        if ($e instanceof GoogleServiceException) {
            $errors = $e->getErrors();
            if (is_array($errors)) {
                foreach ($errors as $error) {
                    if (is_array($error) && isset($error['reason']) && is_string($error['reason'])) {
                        return $error['reason'];
                    }
                }
            }
        }

        if ($e instanceof RequestException && $e->hasResponse()) {
            $body = (string) $e->getResponse()->getBody();
            $decoded = json_decode($body, true);

            if (is_array($decoded)) {
                $reason = $decoded['error']['errors'][0]['reason']
                    ?? $decoded['error']['details'][0]['reason']
                    ?? $decoded['error']['status']
                    ?? null;

                if (is_string($reason) && $reason !== '') {
                    return $reason;
                }
            }
        }

        return null;
    }

    /**
     * Upload a file to Google Drive and return the file ID and Web View Link.
     * File tetap privat pada folder/service account secara default (tidak pernah dibagikan ke 'anyone').
     */
    public function uploadFile(string $filePath, string $mimeType, string $originalName, ?string $folderId = null): ?array
    {
        try {
            if (! $this->folderId && ! $folderId) {
                Log::warning('[GDRIVE] Folder ID belum dikonfigurasi (GOOGLE_DRIVE_FOLDER_ID)');

                return null;
            }

            $file = new Google_Service_Drive_DriveFile;
            $file->setName($originalName);
            $file->setParents([$folderId ?? $this->folderId]);

            $result = $this->service->files->create(
                $file,
                [
                    'data' => file_get_contents($filePath),
                    'mimeType' => $mimeType,
                    'uploadType' => 'multipart',
                    'fields' => 'id, webViewLink',
                ]
            );

            Log::info('[GDRIVE] File uploaded successfully (private ACL)', ['file_id' => $result->getId()]);

            return [
                'gdrive_file_id' => $result->getId(),
                'gdrive_view_url' => $result->getWebViewLink(),
            ];
        } catch (\Exception $e) {
            Log::error('[GDRIVE] Error uploading file', [
                'error' => SensitiveDataRedactor::redactThrowable($e, 240),
            ]);

            return null;
        }
    }

    /** Cache id folder per path selama request. */
    protected array $folderCache = [];

    /**
     * Pastikan struktur folder bertingkat ada, kembalikan ID folder daun.
     * Contoh: "ARSIP_DIGITAL_MADRASAH/SISWA/2026-2027/VII-A/1234567890_NAMA"
     */
    public function ensureFolderPath(string $path): ?string
    {
        if (! $this->folderId) {
            return null;
        }

        $segments = array_values(array_filter(array_map(
            fn ($s) => trim(preg_replace('/[^\w\s\-.()]/u', '', $s)),
            explode('/', $path)
        )));

        if (empty($segments)) {
            return $this->folderId;
        }

        $parentId = $this->folderId;
        $walked = '';
        foreach ($segments as $name) {
            $walked .= '/'.$name;
            if (isset($this->folderCache[$walked])) {
                $parentId = $this->folderCache[$walked];

                continue;
            }
            $parentId = $this->findOrCreateFolder($name, $parentId);
            if (! $parentId) {
                return null;
            }
            $this->folderCache[$walked] = $parentId;
        }

        return $parentId;
    }

    protected function findOrCreateFolder(string $name, string $parentId): ?string
    {
        try {
            $found = $this->service->files->listFiles([
                'q' => sprintf(
                    "mimeType='application/vnd.google-apps.folder' and name='%s' and '%s' in parents and trashed=false",
                    str_replace("'", "\\'", $name),
                    $parentId
                ),
                'fields' => 'files(id)',
                'pageSize' => 1,
            ]);

            $files = $found->getFiles();
            if (! empty($files)) {
                return $files[0]->getId();
            }

            $folder = new Google_Service_Drive_DriveFile;
            $folder->setName($name);
            $folder->setMimeType('application/vnd.google-apps.folder');
            $folder->setParents([$parentId]);

            return $this->service->files->create($folder, ['fields' => 'id'])->getId();
        } catch (\Exception $e) {
            Log::warning('[GDRIVE] Gagal siapkan folder', [
                'name' => $name,
                'error' => SensitiveDataRedactor::redactThrowable($e, 240),
            ]);

            return null;
        }
    }

    /**
     * Tentukan path arsip sesuai blueprint §6 per jenis dokumen.
     * Fallback ke folder akar bila relasi tidak lengkap.
     */
    public function resolveArchivePath(string $type, object $model): string
    {
        $year = str_replace('/', '-', AcademicYear::active()?->year ?? date('Y').'/'.(date('Y') + 1));

        $studentName = function ($student): string {
            if (! $student) {
                return 'TANPA_NAMA';
            }
            $safe = trim(preg_replace('/[^\w\s]/u', '', (string) ($student->name ?? 'TANPA_NAMA')));
            $safe = preg_replace('/\s+/', '_', $safe);

            return substr(($student->nisn ?? 'NONISN').'_'.$safe, 0, 80);
        };

        return match ($type) {
            'ppdb' => sprintf(
                'ARSIP_DIGITAL_MADRASAH/PPDB/%s/%s',
                $year,
                $studentName($model->registration ?? null) !== 'TANPA_NAMA'
                    ? $studentName($model->registration)
                    : ($model->ppdb_registration_id ?? 'ARSIP'),
            ),
            'mutation' => sprintf(
                'ARSIP_DIGITAL_MADRASAH/MUTASI/%s/%s',
                $year,
                $studentName($model->student ?? Student::find($model->student_id ?? null)),
            ),
            'student_document' => sprintf(
                'ARSIP_DIGITAL_MADRASAH/SISWA/%s/%s/%s',
                $year,
                $model->student?->currentCohort?->rombel?->name ?? 'TANPA_ROMBEL',
                $studentName($model->student),
            ),
            'staff_document' => sprintf(
                'ARSIP_DIGITAL_MADRASAH/GTK/%s',
                substr(
                    (($model->staff?->nip ?: $model->staff?->nuptk ?: $model->staff?->nik) ?? 'NOID').'_'.
                    preg_replace('/\s+/', '_', trim(preg_replace('/[^\w\s]/u', '', (string) ($model->staff?->full_name_with_titles ?? 'GTK')))),
                    0,
                    80
                ),
            ),
            'photo' => sprintf(
                'ARSIP_DIGITAL_MADRASAH/SISWA/%s/FOTO/%s',
                $year,
                $studentName($model),
            ),
            default => 'ARSIP_DIGITAL_MADRASAH/LAINNYA',
        };
    }
}
