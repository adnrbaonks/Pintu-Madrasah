<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Student;
use Google_Client;
use Google_Service_Drive;
use Google_Service_Drive_DriveFile;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleDriveService
{
    public const IDEMPOTENCY_PROPERTY_KEY = 'pintu_idempotency_key';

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
     * Buat kunci idempotensi stabil berbasis tipe dan ID entitas (bukan nama file).
     */
    public function buildIdempotencyKey(string $type, string $modelId): string
    {
        return hash('sha256', "pintu:{$type}:{$modelId}");
    }

    /**
     * Cari file yang sudah terunggah di Google Drive berdasarkan appProperties idempotency key.
     *
     * @return array{gdrive_file_id: string, gdrive_view_url: ?string}|null
     */
    public function findFileByIdempotencyKey(string $idempotencyKey, ?string $folderId = null): ?array
    {
        if (! isset($this->service)) {
            return null;
        }

        try {
            $safeKey = str_replace("'", "\\'", $idempotencyKey);
            $query = sprintf(
                "appProperties has { key='%s' and value='%s' } and trashed=false",
                self::IDEMPOTENCY_PROPERTY_KEY,
                $safeKey
            );

            $targetFolder = $folderId ?? $this->folderId;
            if (is_string($targetFolder) && $targetFolder !== '') {
                $query .= sprintf(" and '%s' in parents", str_replace("'", "\\'", $targetFolder));
            }

            $found = $this->service->files->listFiles([
                'q' => $query,
                'fields' => 'files(id, webViewLink, appProperties)',
                'pageSize' => 1,
            ]);

            $files = $found->getFiles();
            if (empty($files)) {
                return null;
            }

            $first = $files[0];
            $fileId = $first->getId();
            if (! is_string($fileId) || $fileId === '') {
                return null;
            }

            return [
                'gdrive_file_id' => $fileId,
                'gdrive_view_url' => $first->getWebViewLink(),
            ];
        } catch (Throwable $e) {
            Log::warning('[GDRIVE] Gagal memeriksa file eksisting berdasarkan idempotency key', [
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Unggah file dengan pola effectively-once:
     * 1) Cek file eksisting berdasarkan idempotency key pada appProperties.
     * 2) Jika belum ada, unggah dengan menyematkan appProperties idempotency key.
     * 3) Jika unggah melempar error (mis. HTTP timeout setelah file tersimpan di server Google Drive),
     *    lakukan satu kali rekonsiliasi pencarian file eksisting sebelum meneruskan error.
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
        $existing = $this->findFileByIdempotencyKey($idempotencyKey, $folderId);
        if ($existing !== null) {
            Log::info('[GDRIVE] File eksisting ditemukan melalui idempotency key; upload duplikat dilewati.', [
                'file_id' => $existing['gdrive_file_id'],
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
            ]);

            return $existing;
        }

        // Kompatibilitas dengan subclass test yang hanya meng-override uploadFile().
        if (static::class !== self::class && ! isset($this->service)) {
            return $this->uploadFile($filePath, $mimeType, $originalName, $folderId);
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
                ]
            );

            Log::info('[GDRIVE] File uploaded successfully (private ACL, idempotent metadata)', [
                'file_id' => $result->getId(),
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
            ]);

            return [
                'gdrive_file_id' => $result->getId(),
                'gdrive_view_url' => $result->getWebViewLink(),
            ];
        } catch (Throwable $e) {
            Log::warning('[GDRIVE] Upload gagal atau timeout; mencoba rekonsiliasi via idempotency key.', [
                'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                'error' => $e->getMessage(),
            ]);

            $reconciled = $this->findFileByIdempotencyKey($idempotencyKey, $folderId);
            if ($reconciled !== null) {
                Log::info('[GDRIVE] Rekonsiliasi pasca-timeout berhasil menemukan file di Google Drive.', [
                    'file_id' => $reconciled['gdrive_file_id'],
                    'idempotency_key_prefix' => substr($idempotencyKey, 0, 12),
                ]);

                return $reconciled;
            }

            throw $e;
        }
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
            Log::error('[GDRIVE] Error uploading file', ['error' => $e->getMessage()]);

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
            Log::warning('[GDRIVE] Gagal siapkan folder', ['name' => $name, 'error' => $e->getMessage()]);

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
