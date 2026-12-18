<?php

namespace App\Http\Controllers;

use App\Http\Resources\ArchiveAccessLogResource;
use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\UploadToGoogleDriveJob;
use App\Models\AcademicYear;
use App\Models\Archive;
use App\Models\ArchiveCategory;
use App\Models\OrganizationUnit;
use App\Models\PpdbDocument;
use App\Models\StaffChangeAttachment;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentMutation;
use App\Services\ArchiveService;
use App\Support\SensitiveDataRedactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ArchiveController extends Controller
{
    /**
     * Permission granular untuk melihat dokumen privat.
     *
     * @var array<string, string>
     */
    private const DOCUMENT_VIEW_PERMISSIONS = [
        'student_document' => 'view_student_documents',
        'photo' => 'view_student_documents',
        'ppdb' => 'view_ppdb_documents',
        'mutation' => 'view_mutation_documents',
        'staff_document' => 'view_staff',
    ];

    /**
     * Permission granular untuk operasi mutasi / retry upload dokumen.
     * Memisahkan hak baca (view_*) dari hak pengelolaan/mutasi.
     *
     * @var array<string, string>
     */
    private const DOCUMENT_RETRY_PERMISSIONS = [
        'student_document' => 'edit_students',
        'photo' => 'edit_students',
        'ppdb' => 'manage_ppdb',
        'mutation' => 'manage_mutations',
        'staff_document' => 'edit_staff',
    ];

    public function __construct(
        private ArchiveService $archiveService,
    ) {}

    /**
     * Daftar Arsip Digital Madrasah (WP8.1).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $this->archiveService->ensureDefaultCategories();

        $query = Archive::query()
            ->with([
                'category:id,code,name',
                'organizationUnit:id,code,name',
                'academicYear:id,year,semester',
                'latestVersion',
                'creator:id,name',
            ])
            ->orderByDesc('created_at');

        if ($request->filled('search')) {
            $search = (string) $request->query('search');
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('archive_number', 'like', "%{$search}%")
                    ->orWhere('classification_code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $query->where('archive_category_id', (string) $request->query('category_id'));
        }

        if ($request->filled('visibility')) {
            $query->where('visibility', (string) $request->query('visibility'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        $this->archiveService->applyViewableScope($query, $user);

        $visibleArchives = $this->archiveService->filterViewable(
            $user,
            $query->limit(200)->get()
        );

        return Inertia::render('Archives/Index', [
            'archives' => $visibleArchives,
            'categories' => ArchiveCategory::where('is_active', true)->orderBy('name')->get(),
            'units' => OrganizationUnit::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'academicYears' => AcademicYear::orderByDesc('year')->get(['id', 'year', 'semester', 'is_active']),
            'canManage' => $this->archiveService->canManage($user),
            'filters' => [
                'search' => (string) $request->query('search', ''),
                'category_id' => (string) $request->query('category_id', ''),
                'visibility' => (string) $request->query('visibility', ''),
                'status' => (string) $request->query('status', ''),
            ],
            'stats' => [
                'total' => $visibleArchives->count(),
                'private_count' => $visibleArchives->where('visibility', Archive::VISIBILITY_PRIVATE)->count(),
                'expired_count' => $visibleArchives->where('status', Archive::STATUS_EXPIRED)->count(),
            ],
        ]);
    }

    /**
     * Simpan Arsip Digital baru beserta file Versi 1.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->archiveService->canManage($user)) {
            abort(403, 'Anda tidak memiliki izin untuk mengunggah arsip.');
        }

        $validated = $request->validate([
            'archive_category_id' => 'required|uuid|exists:archive_categories,id',
            'organization_unit_id' => 'nullable|uuid|exists:org_units,id',
            'academic_year_id' => 'nullable|uuid|exists:academic_years,id',
            'archive_number' => 'nullable|string|max:100|unique:archives,archive_number',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'classification_code' => 'nullable|string|max:50',
            'visibility' => 'required|in:private,internal,role_restricted',
            'allowed_roles' => 'nullable|array',
            'allowed_roles.*' => 'string|in:admin,kepala_madrasah,kaur_tu,staf,operator,guru,pegawai',
            'document_date' => 'nullable|date',
            'retention_until' => 'nullable|date',
            'file' => 'required|file|max:20480|mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,zip',
        ]);

        $archive = $this->archiveService->createArchive(
            data: $validated,
            file: $request->file('file'),
            actor: $user,
            request: $request,
        );

        return redirect()
            ->route('digital-archives.show', $archive->id)
            ->with('success', "Arsip {$archive->archive_number} berhasil disimpan (Versi 1).");
    }

    /**
     * Detail Arsip Digital, daftar versi, signed URL, dan log audit akses.
     */
    public function detail(Request $request, Archive $archive): Response
    {
        $user = $request->user();
        if (! $this->archiveService->canView($user, $archive)) {
            $this->archiveService->logAccess(
                archive: $archive,
                action: 'access_denied',
                actor: $user,
                request: $request,
            );
            abort(403, 'Anda tidak memiliki hak akses untuk melihat arsip ini.');
        }

        $canViewAuditLogs = $user->can('view_audit_logs');

        $archive->load([
            'category',
            'organizationUnit:id,code,name',
            'academicYear:id,year,semester',
            'creator:id,name',
            'ownerUser:id,name',
            'versions.uploader:id,name',
        ]);

        $this->archiveService->logAccess(
            archive: $archive,
            action: 'viewed',
            actor: $user,
            version: $archive->latestVersion,
            request: $request,
        );

        if ($canViewAuditLogs) {
            $archive->load(['accessLogs' => fn ($q) => $q->with('user:id,name,role')->limit(50)]);
        }

        $signedUrls = [];
        foreach ($archive->versions as $ver) {
            $signedUrls[$ver->version_number] = $this->archiveService->temporaryDownloadUrl($archive, $ver);
        }

        $archivePayload = $archive->toArray();
        $archivePayload['access_logs'] = $canViewAuditLogs
            ? ArchiveAccessLogResource::collection($archive->accessLogs)->resolve($request)
            : [];

        return Inertia::render('Archives/Show', [
            'archive' => $archivePayload,
            'signedUrls' => $signedUrls,
            'canManage' => $this->archiveService->canManage($user, $archive),
            'canViewAuditLogs' => $canViewAuditLogs,
            'categories' => ArchiveCategory::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'units' => OrganizationUnit::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    /**
     * Perbarui metadata arsip.
     */
    public function update(Request $request, Archive $archive): RedirectResponse
    {
        $user = $request->user();
        if (! $this->archiveService->canManage($user, $archive)) {
            abort(403, 'Anda tidak memiliki izin untuk mengubah metadata arsip ini.');
        }

        $validated = $request->validate([
            'archive_category_id' => 'required|uuid|exists:archive_categories,id',
            'organization_unit_id' => 'nullable|uuid|exists:org_units,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'classification_code' => 'nullable|string|max:50',
            'visibility' => 'required|in:private,internal,role_restricted',
            'allowed_roles' => 'nullable|array',
            'allowed_roles.*' => 'string|in:admin,kepala_madrasah,kaur_tu,staf,operator,guru,pegawai',
            'document_date' => 'nullable|date',
            'retention_until' => 'nullable|date',
            'status' => 'required|in:active,expired,disposed',
        ]);

        if (! $this->archiveService->canChangeClassificationOrVisibility($user)) {
            $existingRoles = is_array($archive->allowed_roles) ? $archive->allowed_roles : [];
            $incomingRoles = array_key_exists('allowed_roles', $validated) && is_array($validated['allowed_roles'])
                ? $validated['allowed_roles']
                : $existingRoles;

            $existingRetention = $archive->retention_until?->toDateString();
            $incomingRetention = ! empty($validated['retention_until'])
                ? (string) $validated['retention_until']
                : null;

            $attemptingRestrictedChange = $validated['archive_category_id'] !== $archive->archive_category_id
                || ($validated['classification_code'] ?? $archive->classification_code) !== $archive->classification_code
                || $validated['visibility'] !== $archive->visibility
                || $incomingRoles !== $existingRoles
                || $incomingRetention !== $existingRetention
                || $validated['status'] !== $archive->status;

            if ($attemptingRestrictedChange) {
                abort(403, 'Pemilik dokumen tanpa izin pengelolaan arsip tidak dapat mengubah klasifikasi, kategori, visibilitas, atau status retensi arsip.');
            }
        }

        $archive->update($validated);

        $this->archiveService->logAccess(
            archive: $archive,
            action: 'metadata_updated',
            actor: $user,
            request: $request,
        );

        return redirect()->back()->with('success', 'Metadata arsip berhasil diperbarui.');
    }

    /**
     * Unggah versi revisi baru ke arsip.
     */
    public function storeVersion(Request $request, Archive $archive): RedirectResponse
    {
        $user = $request->user();
        if (! $this->archiveService->canManage($user, $archive)) {
            abort(403, 'Anda tidak memiliki izin untuk mengunggah versi baru pada arsip ini.');
        }

        $validated = $request->validate([
            'file' => 'required|file|max:20480|mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,zip',
            'change_notes' => 'nullable|string|max:500',
        ]);

        $version = $this->archiveService->uploadNewVersion(
            archive: $archive,
            file: $request->file('file'),
            actor: $user,
            changeNotes: $validated['change_notes'] ?? null,
            request: $request,
        );

        return redirect()->back()->with('success', "Versi v{$version->version_number} berhasil diunggah.");
    }

    /**
     * Unduh file arsip melalui Temporary Signed URL + pemeriksaan otorisasi & pencatatan audit.
     */
    public function downloadSigned(Request $request, Archive $archive, int $version): BinaryFileResponse
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'Tautan unduhan arsip sudah kedaluwarsa atau tidak valid.');
        }

        $user = $request->user();
        if (! $user || ! $this->archiveService->canView($user, $archive)) {
            abort(403, 'Anda tidak memiliki hak akses untuk mengunduh arsip ini.');
        }

        $archiveVersion = $archive->versions()->where('version_number', $version)->firstOrFail();

        if (! Storage::disk($archiveVersion->storage_disk)->exists($archiveVersion->file_path)) {
            abort(404, 'Berkas fisik arsip tidak ditemukan di penyimpanan.');
        }

        $this->archiveService->logAccess(
            archive: $archive,
            action: 'downloaded',
            actor: $user,
            version: $archiveVersion,
            request: $request,
            metadata: ['version' => $archiveVersion->version_number],
        );

        return response()->download(
            Storage::disk($archiveVersion->storage_disk)->path($archiveVersion->file_path),
            $archiveVersion->original_name
        );
    }

    /**
     * Hapus (soft-delete) arsip digital.
     */
    public function destroy(Request $request, Archive $archive): RedirectResponse
    {
        $user = $request->user();
        if (! $user->can('delete_archives')) {
            abort(403, 'Anda tidak memiliki izin untuk menghapus arsip.');
        }

        $this->archiveService->logAccess(
            archive: $archive,
            action: 'deleted',
            actor: $user,
            request: $request,
        );

        $archive->delete();

        return redirect()->route('digital-archives.index')->with('success', 'Arsip dipindahkan ke tempat sampah.');
    }

    /**
     * Show private files directly from storage (Legacy / PPDB / Mutasi / GTK Document endpoint).
     * Menerapkan sanitasi nama file, validasi whitelist folder, dan otorisasi kepemilikan objek.
     */
    public function show(Request $request, $type, $filename)
    {
        $allowedTypes = ['student_document', 'staff_document', 'staff_change_attachment', 'mutation', 'ppdb', 'photo'];
        if (! in_array($type, $allowedTypes, true)) {
            abort(404, 'Tipe dokumen tidak valid.');
        }

        $decodedFilename = rawurldecode((string) $filename);
        $cleanFilename = basename($decodedFilename);
        if ($cleanFilename !== $decodedFilename || str_contains($decodedFilename, '..')) {
            abort(400, 'Nama berkas tidak valid.');
        }

        $user = $request->user();
        if (! $user) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $isOwner = false;

        if ($type === 'staff_document') {
            $document = StaffDocument::find(pathinfo($cleanFilename, PATHINFO_FILENAME));
            $isOwner = $document !== null && $user->staff_id !== null && $document->staff_id === $user->staff_id;
        } elseif ($type === 'staff_change_attachment') {
            $attachment = StaffChangeAttachment::with('changeRequest')->find(pathinfo($cleanFilename, PATHINFO_FILENAME));
            $isOwner = $attachment?->changeRequest?->requester_user_id === $user->id;
        }

        $permission = self::DOCUMENT_VIEW_PERMISSIONS[$type] ?? null;
        $canViewByPermission = $permission !== null && $user->can($permission);
        $isChangeReviewer = $type === 'staff_change_attachment'
            && ($user->can('verify_staff_changes') || $user->can('approve_staff_changes'));

        // Otorisasi object-level: pemilik dokumen atau pemegang permission jenis dokumen terkait.
        if (! $isOwner && ! $canViewByPermission && ! $isChangeReviewer) {
            abort(403, 'Anda tidak memiliki hak akses untuk membuka dokumen ini.');
        }

        if ($type === 'student_document') {
            $document = StudentDocument::find(pathinfo($cleanFilename, PATHINFO_FILENAME));
            $path = $document?->findArchivePath();
        } else {
            $path = "archives/{$type}/{$cleanFilename}";
        }

        if (! is_string($path) || ! Storage::disk('local')->exists($path)) {
            abort(404, 'File not found or has been uploaded to Google Drive.');
        }

        return response()->file(Storage::disk('local')->path($path));
    }

    /**
     * Retry uploading a document to Google Drive.
     * Memerlukan permission pengelolaan/mutasi (`manage_archives` atau permission write modul terkait),
     * bukan sekadar permission baca (`view_*`).
     */
    public function retry(Request $request, $type, $id)
    {
        $user = $request->user();
        $writePermission = self::DOCUMENT_RETRY_PERMISSIONS[$type] ?? null;
        $canRetry = $user !== null
            && $writePermission !== null
            && ($user->can($writePermission) || $user->can('manage_archives'));

        abort_unless(
            $canRetry,
            403,
            'Anda tidak memiliki hak akses pengelolaan untuk memproses ulang dokumen ini.'
        );

        if ($type === 'ppdb') {
            $model = PpdbDocument::findOrFail($id);
            $model->update(['status' => 'pending', 'upload_retries' => 0]);
            UploadToGoogleDriveJob::dispatch('ppdb', $model->id);
        } elseif ($type === 'mutation') {
            $model = StudentMutation::findOrFail($id);
            $model->update(['document_status' => 'pending', 'upload_retries' => 0]);
            UploadToGoogleDriveJob::dispatch('mutation', $model->id);
        } elseif ($type === 'student_document') {
            return $this->retryStudentDocument($id);
        } elseif ($type === 'staff_document') {
            $model = StaffDocument::findOrFail($id);
            $model->update(['status' => 'pending', 'upload_retries' => 0]);
            UploadToGoogleDriveJob::dispatch('staff_document', $model->id);
        } elseif ($type === 'photo') {
            $model = Student::findOrFail($id);
            $model->update(['photo_upload_status' => 'pending', 'photo_upload_retries' => 0]);
            UploadToGoogleDriveJob::dispatch('photo', $model->id);
        } else {
            abort(400, 'Invalid document type');
        }

        return redirect()->back()->with('success', 'Upload ulang sedang diproses di latar belakang.');
    }

    /**
     * Retry dokumen siswa dengan routing berdasarkan failure_stage.
     *
     * - AI/dispatch tanpa hasil AI: salin arsip versi aktif ke temp dan jalankan
     *   ulang job AI (bukan Drive-only job tanpa input).
     * - Drive/reconciliation: upload arsip versi aktif yang sama.
     * - Arsip/validasi/sumber hilang: minta unggah ulang; tidak pernah menjalankan
     *   Drive-only job tanpa file.
     *
     * Counter hanya direset setelah klaim atomik berhasil, dan klaim selalu
     * menyertakan versi + state yang dibaca sehingga klik berulang atau re-upload
     * bersamaan tidak menghasilkan dispatch ganda.
     */
    private function retryStudentDocument(string $id): RedirectResponse
    {
        $observed = StudentDocument::findOrFail($id);
        $version = $observed->currentUploadVersion();

        if (filled($observed->gdrive_file_id) && $observed->status === StudentDocument::STATUS_UPLOADED) {
            return redirect()->back()->with('info', 'Dokumen sudah berhasil diunggah ke Google Drive.');
        }

        if (in_array($observed->status, [
            StudentDocument::STATUS_PROCESSING,
            StudentDocument::STATUS_UPLOADING,
            StudentDocument::STATUS_PENDING,
        ], true)) {
            return redirect()->back()->with('info', 'Dokumen sedang diproses; percobaan ulang diabaikan.');
        }

        if ($observed->status !== StudentDocument::STATUS_FAILED) {
            return redirect()->back()->with('info', 'Dokumen tidak berada pada status yang dapat diproses ulang.');
        }

        $archivePath = $observed->findArchivePath($version);
        if ($archivePath === null || ! Storage::disk('local')->exists($archivePath)) {
            return redirect()->back()->with(
                'error',
                'Arsip versi aktif tidak ditemukan. Unggah ulang dokumen asli; retry Drive tanpa file tidak dijalankan.'
            );
        }

        $hasValidAiResult = is_array($observed->ai_verification_result)
            && ! array_key_exists('error', $observed->ai_verification_result);

        $isAiStage = $observed->failure_stage === StudentDocument::FAILURE_STAGE_AI
            || $observed->failure_reason === StudentDocument::FAILURE_REASON_AI_FAILED
            || ! $hasValidAiResult;

        if ($observed->failure_stage === StudentDocument::FAILURE_STAGE_VALIDATION) {
            return redirect()->back()->with(
                'error',
                'Dokumen gagal validasi. Unggah ulang dokumen asli untuk diproses kembali.'
            );
        }

        if ($isAiStage) {
            return $this->retryStudentDocumentAi($observed, $version, $archivePath);
        }

        return $this->retryStudentDocumentDrive($observed, $version);
    }

    private function retryStudentDocumentAi(StudentDocument $observed, int $version, string $archivePath): RedirectResponse
    {
        $extension = strtolower((string) pathinfo($archivePath, PATHINFO_EXTENSION)) ?: 'pdf';
        $tempPath = 'temp_docs/'.Str::random(40).'.'.$extension;

        if (! Storage::disk('local')->copy($archivePath, $tempPath)) {
            return redirect()->back()->with('error', 'Gagal menyiapkan salinan arsip untuk diproses ulang.');
        }

        $claimed = StudentDocument::query()
            ->whereKey($observed->id)
            ->where('upload_version', $version)
            ->where('status', StudentDocument::STATUS_FAILED)
            ->where('updated_at', $observed->updated_at?->toDateTimeString())
            ->update([
                'status' => StudentDocument::STATUS_PROCESSING,
                'upload_retries' => 0,
                'recovery_attempts' => 0,
                'failure_stage' => null,
                'failure_reason' => null,
                'gdrive_dispatch_token' => null,
                'gdrive_dispatched_at' => null,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            Storage::disk('local')->delete($tempPath);

            return redirect()->back()->with('info', 'Dokumen sudah diproses oleh permintaan lain.');
        }

        try {
            ProcessStudentDocumentJob::dispatch(
                $observed->id,
                $tempPath,
                (string) (mime_content_type(Storage::disk('local')->path($tempPath)) ?: 'application/octet-stream'),
                basename($archivePath),
                (int) Storage::disk('local')->size($tempPath),
                $version
            );
        } catch (\Throwable $e) {
            $reverted = StudentDocument::query()
                ->whereKey($observed->id)
                ->where('upload_version', $version)
                ->where('status', StudentDocument::STATUS_PROCESSING)
                ->update([
                    'status' => StudentDocument::STATUS_FAILED,
                    'failure_stage' => StudentDocument::FAILURE_STAGE_DISPATCH,
                    'failure_reason' => StudentDocument::FAILURE_REASON_QUEUE_UNAVAILABLE,
                ]);

            if ($reverted > 0) {
                Storage::disk('local')->delete($tempPath);
            }

            Log::error('[ARCHIVE] Retry AI gagal dispatch', [
                'document_id' => $observed->id,
                'upload_version' => $version,
                'exception' => SensitiveDataRedactor::redactThrowable($e, 240),
            ]);

            return redirect()->back()->with('error', 'Gagal menjadwalkan pemrosesan ulang dokumen.');
        }

        return redirect()->back()->with('success', 'Pemrosesan ulang dokumen sedang dijalankan.');
    }

    private function retryStudentDocumentDrive(StudentDocument $observed, int $version): RedirectResponse
    {
        $dispatchToken = (string) Str::uuid();
        $previousState = [
            'status' => $observed->status,
            'failure_stage' => $observed->failure_stage,
            'failure_reason' => $observed->failure_reason,
        ];

        $claimed = StudentDocument::query()
            ->whereKey($observed->id)
            ->where('upload_version', $version)
            ->where('status', StudentDocument::STATUS_FAILED)
            ->where('updated_at', $observed->updated_at?->toDateTimeString())
            ->update([
                'status' => StudentDocument::STATUS_PENDING,
                'upload_retries' => 0,
                'recovery_attempts' => 0,
                'failure_stage' => null,
                'failure_reason' => null,
                'gdrive_dispatch_token' => $dispatchToken,
                'gdrive_dispatched_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return redirect()->back()->with('info', 'Dokumen sudah diproses oleh permintaan lain.');
        }

        try {
            UploadToGoogleDriveJob::dispatch('student_document', $observed->id, $version, $dispatchToken);
        } catch (\Throwable $e) {
            StudentDocument::query()
                ->whereKey($observed->id)
                ->where('upload_version', $version)
                ->where('status', StudentDocument::STATUS_PENDING)
                ->where('gdrive_dispatch_token', $dispatchToken)
                ->update([
                    'status' => $previousState['status'],
                    'failure_stage' => $previousState['failure_stage'],
                    'failure_reason' => $previousState['failure_reason'],
                    'gdrive_dispatch_token' => null,
                    'gdrive_dispatched_at' => null,
                ]);

            Log::error('[ARCHIVE] Retry Drive gagal dispatch', [
                'document_id' => $observed->id,
                'upload_version' => $version,
                'exception' => SensitiveDataRedactor::redactThrowable($e, 240),
            ]);

            return redirect()->back()->with('error', 'Gagal menjadwalkan unggah ulang ke Google Drive.');
        }

        return redirect()->back()->with('success', 'Upload ulang ke Google Drive sedang diproses.');
    }
}
