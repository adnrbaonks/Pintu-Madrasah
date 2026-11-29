<?php

namespace App\Http\Controllers;

use App\Jobs\UploadToGoogleDriveJob;
use App\Models\AcademicYear;
use App\Models\ActivityLog;
use App\Models\DocumentVerification;
use App\Models\PpdbRegistration;
use App\Models\Rombel;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentAcademicCohort;
use App\Models\StudentMutation;
use App\Services\DataOwnershipService;
use App\Services\EmisReconciliationService;
use App\Services\EmisService;
use App\Services\FileCompressionService;
use App\Support\Qr;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class StudentController extends Controller
{
    public function __construct(
        private DataOwnershipService $dataOwnershipService,
        private EmisReconciliationService $reconciliationService,
    ) {}

    private function authorizeEditStudents(Request $request): void
    {
        abort_unless(
            $request->user()?->can('edit_students'),
            403,
            'Anda tidak memiliki kewenangan untuk mengubah data master siswa.'
        );
    }

    /**
     * Display a listing of the students.
     */
    public function index(Request $request)
    {
        $query = Student::query()
            ->with(['currentCohort.rombel', 'currentCohort.academicYear']);

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('nisn', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%");
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($rombelId = $request->input('rombel')) {
            $query->whereHas('currentCohort', function ($q) use ($rombelId) {
                $q->where('rombel_id', $rombelId);
            });
        }

        if ($assistance = $request->input('assistance')) {
            if ($assistance === 'pip') {
                $query->where('pip_eligible', true);
            }
            if ($assistance === 'pkh') {
                $query->where('pkh_eligible', true);
            }
            if ($assistance === 'kks') {
                $query->where('kks_eligible', true);
            }
        }

        if ($verification = $request->input('verification')) {
            if ($verification === 'verified') {
                $query->where('is_verified_by_ai', true);
            }
            if ($verification === 'unverified') {
                $query->where('is_verified_by_ai', false);
            }
        }

        $students = $query->orderBy('name')->paginate(10)->withQueryString();

        $activeYearId = AcademicYear::active()?->id;
        $rombels = $activeYearId ? Rombel::where('academic_year_id', $activeYearId)->orderBy('name')->get(['id', 'name']) : collect();

        return Inertia::render('Students/Index', [
            'students' => $students,
            'rombels' => $rombels,
            'filters' => $request->only(['search', 'status', 'rombel', 'assistance', 'verification']),
        ]);
    }

    /**
     * Update Student Status (Mutation/Graduation)
     */
    public function updateStatus(Request $request, Student $student)
    {
        $this->authorizeEditStudents($request);

        $validated = $request->validate([
            'status' => 'required|in:active,graduated,mutated_out,dropped',
        ]);

        $oldStatus = $student->status;
        $student->update($validated);

        if ($oldStatus !== $validated['status']) {
            $this->reconciliationService->recordOutboundUpdateTask(
                entityType: 'student',
                entityId: $student->id,
                sourceType: 'student_status_update',
                sourceId: null,
                changedFields: [
                    'status' => [
                        'old_value' => $oldStatus,
                        'new_value' => $validated['status'],
                    ],
                ],
                actorId: $request->user()?->id,
            );
        }

        // Jika statusnya pindah/keluar/lulus, kita juga harus menghentikan status aktifnya di cohort terakhir
        if ($validated['status'] !== 'active') {
            if ($cohort = $student->currentCohort) {
                $cohort->update(['status' => 'inactive']);
            }
            // Sinkron balik ke register mutasi agar tidak timpang:
            // status non-aktif manual wajib punya jejak record mutasi.
            if (in_array($validated['status'], ['mutated_out', 'dropped'], true)) {
                $exists = StudentMutation::where('student_id', $student->id)
                    ->where('status', 'completed')
                    ->exists();
                if (! $exists) {
                    StudentMutation::create([
                        'student_id' => $student->id,
                        'name' => $student->name,
                        'nisn' => $student->nisn,
                        'type' => 'out',
                        'mutation_date' => now()->toDateString(),
                        'reason' => 'Dicatat manual dari Master Siswa',
                        'status' => 'completed',
                    ]);
                }
            }
        } else {
            // Jika dikembalikan ke aktif
            if ($cohort = $student->cohorts()->latest()->first()) {
                $cohort->update(['status' => 'active']);
            }
        }

        return back()->with('success', 'Status siswa berhasil diperbarui.');
    }

    /**
     * Display the specified student.
     */
    public function show(Student $student)
    {
        $student->load([
            'cohorts.rombel',
            'cohorts.academicYear',
            'documents',
        ]);

        // Riwayat perubahan data (20 terbaru)
        $activityLogs = ActivityLog::where('model_type', Student::class)
            ->where('model_id', $student->id)
            ->with('user')
            ->latest('created_at')
            ->limit(5)
            ->get();

        $student->current_rombel_name = $student->currentRombel()?->name;

        return Inertia::render('Students/Show', [
            'student' => $student,
            'activityLogs' => $activityLogs,
        ]);
    }

    /**
     * Upload foto profil siswa.
     */
    public function uploadPhoto(Request $request, Student $student, FileCompressionService $compressionService)
    {
        $this->authorizeEditStudents($request);

        $request->validate([
            'photo' => 'required|image|mimes:jpg,jpeg,png|max:5120', // max 5MB, will compress
        ]);

        // Hapus foto lama jika ada
        if ($student->profile_photo && Storage::disk('local')->exists($student->profile_photo)) {
            Storage::disk('local')->delete($student->profile_photo);
        }

        $file = $request->file('photo');
        $filePath = $file->getPathname();
        $mimeType = $file->getMimeType();
        $extension = $file->getClientOriginalExtension();

        // 1. Kompres file
        $compressedPath = $compressionService->compressIfNeeded($filePath, $mimeType, $extension);

        // 2. Simpan di folder privat lokal
        $newFilename = $student->id.'_'.time().'.'.$extension;
        $archivePath = 'archives/photo/'.$newFilename;
        Storage::disk('local')->put($archivePath, file_get_contents($compressedPath));

        $student->update([
            'profile_photo' => $archivePath,
            'photo_upload_status' => 'pending',
            'gdrive_photo_id' => null,
            'gdrive_photo_url' => null,
            'photo_upload_retries' => 0,
        ]);

        // 3. Dispatch background job untuk upload ke GDrive
        UploadToGoogleDriveJob::dispatch('photo', $student->id);

        return back()->with('success', 'Foto profil berhasil diperbarui dan sedang diunggah ke Google Drive.');
    }

    /**
     * Hapus foto profil siswa.
     */
    public function deletePhoto(Request $request, Student $student)
    {
        $this->authorizeEditStudents($request);

        if ($student->profile_photo) {
            Storage::disk('local')->delete($student->profile_photo);
            $student->update([
                'profile_photo' => null,
                'gdrive_photo_id' => null,
                'gdrive_photo_url' => null,
                'photo_upload_status' => null,
            ]);
        }

        return back()->with('success', 'Foto profil berhasil dihapus.');
    }

    /**
     * Print Student Biodata to PDF.
     */
    public function printBiodata(Student $student)
    {
        $student->load(['currentCohort.rombel', 'currentCohort.academicYear']);

        $verification = DocumentVerification::issue(
            DocumentVerification::TYPE_BIODATA,
            $student,
            [
                'madrasah' => Setting::get('madrasah_name', config('app.madrasah_name', 'MTs')),
                'nama' => $student->name,
                'nisn' => $student->nisn,
                'nik' => $student->nik,
                'rombel' => $student->currentCohort?->rombel?->name,
                'status' => $student->status_label,
                'tanggal_cetak' => now()->format('d-m-Y'),
            ]
        );

        $pdf = Pdf::loadView('pdf.student-biodata', [
            'student' => $student,
            'madrasahName' => Setting::get('madrasah_name', config('app.madrasah_name', 'MTs Negeri Contoh')),
            'madrasahAddress' => Setting::get('school_address', config('app.madrasah_address', 'Jl. Contoh No. 1')),
            'qrDataUri' => Qr::dataUri($verification->verifyUrl()),
            'verifyUrl' => $verification->verifyUrl(),
        ]);

        return $pdf->stream("Biodata_{$student->nisn}_{$student->name}.pdf");
    }

    /**
     * Print Exam Cards for a specific Rombel.
     */
    public function printExamCards(Request $request)
    {
        $rombelId = $request->input('rombel_id');

        if (! $rombelId) {
            return redirect()->back()->with('error', 'Rombel ID is required.');
        }

        $rombel = Rombel::with(['cohorts' => function ($q) {
            $q->where('status', 'active')->whereHas('student')->with('student');
        }, 'academicYear'])->findOrFail($rombelId);

        $students = $rombel->cohorts->pluck('student')->filter()->sortBy('name');

        $pdf = Pdf::loadView('pdf.exam-cards', [
            'rombel' => $rombel,
            'students' => $students,
            'madrasahName' => Setting::get('madrasah_name', config('app.madrasah_name', 'MTs Negeri Contoh')),
            'examName' => $request->input('exam_name', 'Ujian Akhir Semester'),
        ]);

        // A4 paper, portrait
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream("Kartu_Ujian_{$rombel->name}.pdf");
    }

    /**
     * Show Seat Layout Builder (Denah Kelas)
     */
    public function seatLayout(Request $request)
    {
        $rombelId = $request->input('rombel_id');
        $rombels = Rombel::all();
        $students = [];
        $activeRombel = null;

        if ($rombelId) {
            $activeRombel = Rombel::find($rombelId);
            $students = Student::whereHas('cohorts', function ($q) use ($rombelId) {
                $q->where('rombel_id', $rombelId)->where('status', 'active');
            })->orderBy('name')->get();
        }

        return Inertia::render('Students/SeatLayout', [
            'rombels' => $rombels,
            'students' => $students,
            'activeRombel' => $activeRombel,
        ]);
    }

    public function exportData(Request $request)
    {
        $fileName = 'Data_Siswa_Madrasah_'.date('Y-m-d').'.csv';

        // Headers untuk memandu Browser mengunduh file sebagai CSV
        $headers = [
            'Content-type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=$fileName",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        // Buat stream callback yang akan menulis baris-baris CSV langsung ke Output
        $callback = function () use ($request) {
            $file = fopen('php://output', 'w');

            // Tulis UTF-8 BOM untuk kompatibilitas Microsoft Excel
            fwrite($file, "\xEF\xBB\xBF");

            // Header kolom sesuai format Excel
            fputcsv($file, [
                'No', 'KELAS', 'NO ABSEN', 'NISM', 'NISN', 'NAMA', 'L/P',
                'Nomor Induk Kependudukan (NIK) Siswa', 'Tempat', 'Tanggal Lahir', 'Asal Sekolah Dasar', 'Status',
            ], ';');

            $query = Student::query()->with(['currentCohort.rombel']);

            if ($status = $request->input('status')) {
                $query->where('status', $status);
            }
            if ($search = $request->input('search')) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('nisn', 'like', "%{$search}%")
                        ->orWhere('nik', 'like', "%{$search}%");
                });
            }

            $students = $query->orderBy('name')->get();

            $sanitizeCsvCell = static function ($value): string|int {
                if (is_int($value)) {
                    return $value;
                }
                $text = (string) ($value ?? '');
                if ($text !== '' && $text !== '-' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'".$text;
                }

                return $text;
            };

            $no = 1;
            foreach ($students as $student) {
                fputcsv($file, array_map($sanitizeCsvCell, [
                    $no++,
                    $student->currentCohort?->rombel?->name ?? '-',
                    '-', // NO ABSEN belum di-mapping
                    $student->nis_local,
                    $student->nisn,
                    $student->name,
                    $student->gender,
                    $student->nik,
                    $student->birth_place,
                    $student->birth_date ? $student->birth_date->format('d/m/Y') : '',
                    $student->prev_school_name,
                    $student->status_label,
                ]), ';');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export multiple types of reports as PDF
     */
    public function exportPdf(Request $request)
    {
        $type = $request->input('type', 'daftar_siswa'); // daftar_siswa, daftar_hadir, form_nilai

        $query = Student::query()->with(['currentCohort.rombel']);

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('nisn', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%");
            });
        }

        $students = $query->orderBy('name')->get();

        $pdf = Pdf::loadView('pdf.student-report', [
            'students' => $students,
            'type' => $type,
            'madrasahName' => Setting::get('madrasah_name', config('app.madrasah_name', 'MTs Negeri Contoh')),
        ]);

        $pdf->setPaper('a4', 'landscape'); // Format laporan tabel lebih cocok landscape

        return $pdf->stream("Laporan_{$type}_".date('Ymd').'.pdf');
    }

    /**
     * Sinkronisasi detail individu dari EMIS.
     */
    public function edit(Request $request, Student $student)
    {
        $this->authorizeEditStudents($request);

        $student->current_rombel_name = $student->currentRombel()?->name;

        return Inertia::render('Students/Edit', [
            'student' => $student,
            'ownership' => config('data_ownership.student', []),
        ]);
    }

    public function update(Request $request, Student $student)
    {
        $this->authorizeEditStudents($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'nis_local' => ['nullable', 'string', 'max:20'],
            'nisn' => ['nullable', 'regex:/^\d{10}$/', Rule::unique('students', 'nisn')->ignore($student->id)],
            'nik' => ['nullable', 'regex:/^\d{16}$/', Rule::unique('students', 'nik')->ignore($student->id)],
            'gender' => ['required', 'in:L,P'],
            'birth_place' => ['required', 'string', 'max:100'],
            'birth_date' => ['required', 'date'],
            'religion' => ['nullable', 'string', 'max:50'],
            'family_status' => ['nullable', 'string', 'max:50'],
            'child_order' => ['nullable', 'integer', 'min:1'],
            'child_number' => ['nullable', 'integer', 'min:1'],
            'siblings_count' => ['nullable', 'integer', 'min:0'],

            // Alamat
            'address' => ['nullable', 'string', 'max:500'],
            'rt' => ['nullable', 'string', 'max:10'],
            'rw' => ['nullable', 'string', 'max:10'],
            'rt_rw' => ['nullable', 'string', 'max:20'],
            'village' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'regency' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'residence_type' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:100'],
            'parent_phone' => ['nullable', 'string', 'max:30'],

            // Ayah
            'father_name' => ['nullable', 'string', 'max:255'],
            'father_nik' => ['nullable', 'regex:/^\d{16}$/'],
            'father_birth_place' => ['nullable', 'string', 'max:100'],
            'father_birth_date' => ['nullable', 'date'],
            'father_education' => ['nullable', 'string', 'max:100'],
            'father_job' => ['nullable', 'string', 'max:100'],
            'father_occupation' => ['nullable', 'string', 'max:100'],
            'father_income' => ['nullable', 'string', 'max:50'],
            'father_phone' => ['nullable', 'string', 'max:30'],

            // Ibu
            'mother_name' => ['nullable', 'string', 'max:255'],
            'mother_nik' => ['nullable', 'regex:/^\d{16}$/'],
            'mother_birth_place' => ['nullable', 'string', 'max:100'],
            'mother_birth_date' => ['nullable', 'date'],
            'mother_education' => ['nullable', 'string', 'max:100'],
            'mother_job' => ['nullable', 'string', 'max:100'],
            'mother_occupation' => ['nullable', 'string', 'max:100'],
            'mother_income' => ['nullable', 'string', 'max:50'],
            'mother_phone' => ['nullable', 'string', 'max:30'],

            // Wali
            'guardian_name' => ['nullable', 'string', 'max:255'],
            'guardian_nik' => ['nullable', 'regex:/^\d{16}$/'],
            'guardian_job' => ['nullable', 'string', 'max:100'],
            'guardian_occupation' => ['nullable', 'string', 'max:100'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_address' => ['nullable', 'string', 'max:500'],

            // Bantuan Sosial & Ekstra
            'kip_number' => ['nullable', 'string', 'max:50'],
            'kk_number' => ['nullable', 'regex:/^\d{16}$/'],
            'prev_school_name' => ['nullable', 'string', 'max:255'],
            'graduation_year' => ['nullable', 'integer'],
            'distance_to_school' => ['nullable', 'string', 'max:50'],
            'transportation' => ['nullable', 'string', 'max:50'],
            'enrollment_type' => ['nullable', 'string', 'max:50'],
            'pip_eligible' => ['nullable', 'boolean'],
            'pkh_eligible' => ['nullable', 'boolean'],
            'kks_eligible' => ['nullable', 'boolean'],

            // Alasan perubahan identitas (wajib bila mengubah identitas siswa yang sudah terkunci/terverifikasi)
            'identity_change_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $identityChangeReason = isset($validated['identity_change_reason'])
            ? trim((string) $validated['identity_change_reason'])
            : null;
        unset($validated['identity_change_reason']);

        // Auto-uppercase nama siswa dan orang tua/wali
        $nameFields = ['name', 'father_name', 'mother_name', 'guardian_name'];
        foreach ($nameFields as $field) {
            if (! empty($validated[$field])) {
                $validated[$field] = strtoupper($validated[$field]);
            }
        }

        // Filter atribut sesuai matriks Data Ownership (mencegah modifikasi read_only seperti emis_student_id)
        $allowedData = $this->dataOwnershipService->filterAllowedAttributes('student', $validated);

        $changedPairs = [];
        $changedDocumentRequiredFields = [];
        $changedIdentityFields = [];
        $identityBefore = [];
        $identityAfter = [];

        foreach ($allowedData as $field => $newValue) {
            $oldRaw = $student->{$field};
            $oldNorm = $this->normalizeStudentFieldValue($oldRaw);
            $newNorm = $this->normalizeStudentFieldValue($newValue);

            if ($oldNorm === $newNorm) {
                continue;
            }

            $changedPairs[$field] = [
                'old_value' => $oldNorm,
                'new_value' => $newNorm,
            ];

            if ($this->dataOwnershipService->requiresVerification('student', $field)) {
                $changedIdentityFields[] = $field;
                $identityBefore[$field] = $oldNorm;
                $identityAfter[$field] = $newNorm;
            }

            if ($oldNorm !== null && $this->dataOwnershipService->requiresDocument('student', $field)) {
                $changedDocumentRequiredFields[] = $field;
            }
        }

        if ($changedDocumentRequiredFields !== []) {
            $fieldDocTypeMap = [
                'nisn' => ['ijazah', 'skhun', 'kartu_keluarga', 'akta_kelahiran'],
                'nik' => ['kartu_keluarga', 'akta_kelahiran', 'ktp_ortu'],
                'kk_number' => ['kartu_keluarga'],
                'name' => ['kartu_keluarga', 'akta_kelahiran', 'ijazah'],
                'birth_place' => ['kartu_keluarga', 'akta_kelahiran', 'ijazah'],
                'birth_date' => ['kartu_keluarga', 'akta_kelahiran', 'ijazah'],
            ];

            foreach ($changedDocumentRequiredFields as $docField) {
                $allowedDocTypes = $fieldDocTypeMap[$docField] ?? ['kartu_keluarga', 'akta_kelahiran', 'ijazah', 'ktp_ortu'];
                $hasVerifiedDoc = $student->documents()
                    ->where('status', 'verified')
                    ->whereIn('document_type', $allowedDocTypes)
                    ->exists();

                if (! $hasVerifiedDoc) {
                    $message = "Perubahan atribut identitas penting ({$docField}) wajib didukung dokumen identitas siswa yang relevan dan telah berstatus terverifikasi (verified).";
                    throw ValidationException::withMessages([
                        $docField => $message,
                        'identity_verification' => $message,
                    ]);
                }
            }
        }

        if ($changedIdentityFields !== [] && $student->isIdentityFieldProtected() && ($identityChangeReason === null || $identityChangeReason === '')) {
            throw ValidationException::withMessages([
                'identity_change_reason' => 'Identitas siswa telah terverifikasi/terkunci. Perubahan identitas wajib menyertakan alasan resmi perubahan data (identity_change_reason).',
            ]);
        }

        DB::transaction(function () use ($request, $student, $allowedData, $changedPairs, $changedIdentityFields, $identityBefore, $identityAfter, $identityChangeReason): void {
            $student->update($allowedData);

            if ($changedIdentityFields !== []) {
                ActivityLog::record(
                    action: 'student_identity_updated',
                    model: $student,
                    before: $identityBefore,
                    after: array_filter([
                        ...$identityAfter,
                        'identity_change_reason' => $identityChangeReason,
                    ], fn ($v) => $v !== null && $v !== ''),
                );
            } elseif ($changedPairs !== []) {
                ActivityLog::record(
                    action: 'student_master_updated',
                    model: $student,
                    before: array_map(fn (array $pair) => $pair['old_value'], $changedPairs),
                    after: array_map(fn (array $pair) => $pair['new_value'], $changedPairs),
                );
            }

            if ($changedPairs !== []) {
                $this->reconciliationService->recordOutboundUpdateTask(
                    entityType: 'student',
                    entityId: $student->id,
                    sourceType: 'student_operator_update',
                    sourceId: null,
                    changedFields: $changedPairs,
                    actorId: $request->user()?->id,
                );
            }
        });

        return back()->with('success', 'Data siswa berhasil diperbarui.');
    }

    private function normalizeStudentFieldValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    public function previewEmisDetail(Student $student, EmisService $emis)
    {
        if (! $student->emis_student_id) {
            return response()->json(['message' => 'Siswa ini tidak memiliki ID EMIS. Lakukan Tarik Data EMIS bulk terlebih dahulu atau sinkron ulang.'], 400);
        }

        if (! $emis->hasActiveEmisToken()) {
            return response()->json(['message' => 'Sesi EMIS kedaluwarsa. Silakan login EMIS terlebih dahulu di Pengaturan.'], 400);
        }

        $detail = $emis->fetchStudentDetail($student->emis_student_id);

        if (! $detail) {
            return response()->json(['message' => 'Gagal menarik data dari server EMIS. Pastikan koneksi lancar.'], 400);
        }

        // Tarik learning activity untuk data asal sekolah
        $prevSchoolName = null;
        try {
            $encId = $emis->encryptEmisId($student->emis_student_id);
            $token = cache('emis:token:siswa');
            $caFile = '/etc/ssl/certs/ca-certificates.crt';
            $laRes = Http::withOptions(['verify' => file_exists($caFile) ? $caFile : true])
                ->withToken($token)
                ->timeout(30)
                ->get("https://api-emis.kemenag.go.id/v1/students/students/{$encId}/learning-activities/list");
            if ($laRes->ok()) {
                $results = $laRes->json('results') ?? [];

                // Cari sekolah pertama di riwayat yang BUKAN MTsN 5 Sumedang
                // (Berlaku untuk jenjang SD/MI sebelumnya, atau sekolah asal jika pindahan)
                $prevSchool = collect($results)->first(function ($item) {
                    $name = strtoupper($item['institution_name'] ?? '');

                    return ! str_contains($name, 'MTSN 5 SUMEDANG');
                });

                $prevSchoolName = $prevSchool['institution_name'] ?? null;
            }
        } catch (\Throwable $e) {
            // Jika gagal tarik asal sekolah, lanjutkan tanpa error
        }

        // Mapping Data Detail EMIS ke kolom Model Student.
        // Jika data EMIS null atau '-', pertahankan data lokal.
        $parents = $detail['parents'] ?? [];

        // Helper: kembalikan null jika nilai EMIS adalah '-' atau kosong
        $emv = fn ($val) => (isset($val) && $val !== '-' && $val !== '') ? $val : null;

        // Helper: ubah range penghasilan EMIS ("800.001 - 1.200.000") ke nilai tengah integer
        $parseEmisIncome = function (?array $incomeObj): ?int {
            $name = $incomeObj['name'] ?? null;
            if (! $name || $name === '-') {
                return null;
            }
            // Hapus titik ribuan, ambil angka-angka dari string
            $clean = preg_replace('/[^0-9,\-]/', '', str_replace('.', '', $name));
            $parts = array_map('intval', preg_split('/\s*[,\-]\s*/', $clean));
            $parts = array_filter($parts, fn ($v) => $v > 0);
            if (empty($parts)) {
                return null;
            }

            return (int) round(array_sum($parts) / count($parts));
        };

        $proposedData = [
            'nisn' => $emv($detail['nisn']) ?? $student->nisn,
            'nik' => $emv($detail['nik']) ?? $student->nik,
            // 'name' => Jangan timpa nama; data Dukcapil lokal lebih akurat.
            'gender' => $emis->parseGender($detail['m_gender'] ?? $detail['gender'] ?? $detail['jenis_kelamin'] ?? $detail['jk'] ?? null) ?? $student->gender,
            'birth_place' => $emv($detail['birth_place']) ?? $student->birth_place,
            'birth_date' => $emv($detail['birth_date']) ?? $student->birth_date,

            'child_order' => $emv($detail['child_of_num']) ?? $student->child_order,
            'siblings_count' => $emv($detail['siblings_num']) ?? $student->siblings_count,

            // Alamat
            'address' => $emv($detail['address']) ?? $student->address,
            'rt' => $emv($detail['rt']) ?? $student->rt,
            'rw' => $emv($detail['rw']) ?? $student->rw,
            'postal_code' => $emv((string) ($detail['postal_code_num'] ?? null)) ?? $student->postal_code,
            'village' => $emv($detail['m_sub_district']['name'] ?? null) ?? $student->village,
            'district' => $emv($detail['m_district']['name'] ?? null) ?? $student->district,
            'regency' => $emv($detail['m_city']['name'] ?? null) ?? $student->regency,
            'distance_to_school' => $emv($detail['m_residence_distance']['name'] ?? null) ?? $student->distance_to_school,
            'transportation' => $emv($detail['m_transportation']['name'] ?? null) ?? $student->transportation,

            // Ayah
            'father_name' => $emv($parents['father_full_name'] ?? null) ?? $student->father_name,
            'father_nik' => $emv($parents['father_nik'] ?? null) ?? $student->father_nik,
            'father_job' => $emv($parents['father_job']['name'] ?? $parents['father_m_job'] ?? null) ?? $student->father_job,
            'father_phone' => $emv($parents['father_phone_number'] ?? null) ?? $student->father_phone,
            'father_income' => $parseEmisIncome($parents['father_average_income_per_month'] ?? null) ?? $student->father_income,

            // Ibu
            'mother_name' => $emv($parents['mother_full_name'] ?? null) ?? $student->mother_name,
            'mother_nik' => $emv($parents['mother_nik'] ?? null) ?? $student->mother_nik,
            'mother_job' => $emv($parents['mother_job']['name'] ?? $parents['mother_m_job'] ?? null) ?? $student->mother_job,
            'mother_phone' => $emv($parents['mother_phone_number'] ?? null) ?? $student->mother_phone,
            'mother_income' => $parseEmisIncome($parents['mother_average_income_per_month'] ?? null) ?? $student->mother_income,

            // Wali
            'guardian_name' => $emv($parents['wali_full_name'] ?? null) ?? $student->guardian_name,
            'guardian_nik' => $emv($parents['wali_nik'] ?? null) ?? $student->guardian_nik,
            'guardian_job' => $emv($parents['wali_job']['name'] ?? null) ?? $student->guardian_job,
            'guardian_phone' => $emv($parents['wali_phone_number'] ?? null) ?? $student->guardian_phone,

            // KK & Bansos
            'kk_number' => $emv($detail['kk_num'] ?? $detail['no_kk'] ?? $detail['nomor_kk'] ?? $parents['no_kk'] ?? $parents['nomor_kk'] ?? $detail['family_card_num'] ?? $detail['kk_number'] ?? null) ?? $student->kk_number,
            'kip_number' => $emv($detail['nomor_kip'] ?? $detail['kip_num'] ?? null) ?? $student->kip_number,
            'pip_eligible' => filter_var($detail['is_pip'] ?? (! empty($detail['nomor_kip']) || ! empty($detail['kip_num'])), FILTER_VALIDATE_BOOLEAN) ?: $student->pip_eligible,
            'pkh_eligible' => filter_var(! empty($parents['father_pkh_number']) || ! empty($parents['mother_pkh_number']) || ! empty($parents['wali_pkh_number']) || ! empty($detail['pkh_family']) || ! empty($detail['is_pkh']), FILTER_VALIDATE_BOOLEAN) ?: $student->pkh_eligible,
            'kks_eligible' => filter_var(! empty($parents['father_kks_number']) || ! empty($parents['mother_kks_number']) || ! empty($parents['wali_kks_number']) || ! empty($detail['is_kks']), FILTER_VALIDATE_BOOLEAN) ?: $student->kks_eligible,

            // Asal Sekolah
            'prev_school_name' => $emv($prevSchoolName) ?? $student->prev_school_name,
        ];

        // Tentukan Enrollment Type berdasarkan logika user
        $currentLevel = $detail['m_level_id'] ?? $detail['tingkat_kelas_id'] ?? null;
        $isSameSchool = $prevSchoolName && str_contains(strtoupper($prevSchoolName), 'MTSN 5 SUMEDANG');
        $enrollmentType = $student->enrollment_type;

        if ($prevSchoolName) {
            if (! $isSameSchool) {
                // Dari luar jenjang/sekolah
                if ($currentLevel == 7) {
                    $enrollmentType = 'Siswa Baru';
                } else {
                    $enrollmentType = 'Pindahan';
                }
            } else {
                // Dari sekolah yang sama
                $enrollmentType = 'Naik Kelas';
            }
        } else {
            // Jika tidak ada riwayat sekolah sebelumnya di EMIS, kita tebak dari kelas atau deskripsi status
            if ($currentLevel == 7) {
                $enrollmentType = 'Siswa Baru';
            } elseif ($currentLevel == 8 || $currentLevel == 9) {
                $enrollmentType = 'Pindahan'; // Kemungkinan pindahan jika tidak ada riwayat historis sebelumnya
            }
        }

        // Ambil dari deskripsi status EMIS jika tersedia (misal: "Siswa Baru")
        if (isset($results) && count($results) > 0 && ! empty($results[0]['status_description'])) {
            $desc = $results[0]['status_description'];
            if (str_contains(strtolower($desc), 'baru')) {
                $enrollmentType = 'Siswa Baru';
            }
            if (str_contains(strtolower($desc), 'pindah')) {
                $enrollmentType = 'Pindahan';
            }
            if (str_contains(strtolower($desc), 'naik')) {
                $enrollmentType = 'Naik Kelas';
            }
        }

        // Khusus jika status kelulusan sudah diatur EMIS atau aktif di tingkat akhir
        if (($detail['status_siswa'] ?? '') === 'Lulus' || $student->status === 'graduated') {
            $enrollmentType = 'Lulus';
        }

        $proposedData['enrollment_type'] = $enrollmentType;

        $changes = [];
        $labels = [
            'nisn' => 'NISN', 'nik' => 'NIK', 'gender' => 'Jenis Kelamin',
            'birth_place' => 'Tempat Lahir', 'birth_date' => 'Tanggal Lahir',
            'child_order' => 'Anak Ke-', 'siblings_count' => 'Jml Saudara',
            'address' => 'Alamat', 'rt' => 'RT', 'rw' => 'RW',
            'postal_code' => 'Kode Pos', 'village' => 'Kelurahan',
            'district' => 'Kecamatan', 'regency' => 'Kabupaten',
            'distance_to_school' => 'Jarak ke Madrasah', 'transportation' => 'Transportasi',
            'enrollment_type' => 'Status Masuk',
            'father_name' => 'Nama Ayah', 'father_nik' => 'NIK Ayah',
            'father_job' => 'Pekerjaan Ayah', 'father_phone' => 'No. HP Ayah', 'father_income' => 'Gaji Ayah',
            'mother_name' => 'Nama Ibu', 'mother_nik' => 'NIK Ibu',
            'mother_job' => 'Pekerjaan Ibu', 'mother_phone' => 'No. HP Ibu', 'mother_income' => 'Gaji Ibu',
            'guardian_name' => 'Nama Wali', 'guardian_nik' => 'NIK Wali',
            'guardian_job' => 'Pekerjaan Wali', 'guardian_phone' => 'No. HP Wali',
            'kk_number' => 'No. KK', 'kip_number' => 'No. KIP', 'prev_school_name' => 'Asal Sekolah',
            'pip_eligible' => 'Penerima PIP', 'pkh_eligible' => 'Penerima PKH', 'kks_eligible' => 'Penerima KKS',
        ];

        // Helper format nilai boolean agar lebih mudah dibaca
        $booleanFields = ['pip_eligible', 'pkh_eligible', 'kks_eligible'];

        foreach ($proposedData as $key => $newValue) {
            $oldValue = $student->$key;
            if ($oldValue instanceof Carbon) {
                $oldValue = $oldValue->format('Y-m-d');
            }

            // Format nilai boolean menjadi label yang ramah pengguna
            if (in_array($key, $booleanFields)) {
                $oldStr = (bool) $oldValue ? 'Ya (Penerima)' : 'Tidak';
                $newStr = (bool) $newValue ? 'Ya (Penerima)' : 'Tidak';
            } else {
                $oldStr = trim((string) $oldValue);
                $newStr = trim((string) $newValue);
            }

            if ($oldStr !== $newStr) {
                $changes[] = [
                    'field' => $key,
                    'label' => $labels[$key] ?? $key,
                    'old' => $oldStr ?: '(Kosong)',
                    'new' => $newStr ?: '(Kosong)',
                ];
            }
        }

        return response()->json([
            'success' => true,
            'changes' => $changes,
            'update_data' => $proposedData,
        ]);
    }

    public function commitEmisDetail(Request $request, Student $student)
    {
        $this->authorizeEditStudents($request);

        if (! $this->dataOwnershipService->canImportFromEmis()) {
            ActivityLog::record(
                action: 'emis_detail_commit_blocked_in_production',
                model: $student,
                after: [
                    'lifecycle_mode' => $this->dataOwnershipService->lifecycleMode(),
                    'requested_fields' => array_keys((array) $request->input('update_data', [])),
                ],
            );

            return back()->withErrors([
                'emis_sync' => 'Mutasi data master Siswa dari EMIS dinonaktifkan pada mode produksi. PINTU MADRASAH adalah sumber kebenaran utama (SSOT).',
            ]);
        }

        $updateData = (array) $request->input('update_data', []);
        $allowedData = $this->dataOwnershipService->filterAllowedAttributes('student', $updateData);

        // Kebijakan SSOT Produksi: EMIS tidak boleh menimpa atribut master PINTU yang sudah terisi secara otomatis.
        // Hanya atribut yang masih kosong pada master PINTU yang dapat dilengkapi dari detail EMIS.
        $fillEmptyOnly = [];
        $skippedOverwrites = [];

        foreach ($allowedData as $field => $emisValue) {
            if ($emisValue === null || $emisValue === '') {
                continue;
            }

            $currentNorm = $this->normalizeStudentFieldValue($student->{$field});
            $emisNorm = $this->normalizeStudentFieldValue($emisValue);

            if ($currentNorm === null) {
                $fillEmptyOnly[$field] = $emisValue;
            } elseif ($currentNorm !== $emisNorm) {
                $skippedOverwrites[$field] = [
                    'pintu_value' => $currentNorm,
                    'emis_value' => $emisNorm,
                ];
            }
        }

        if ($fillEmptyOnly !== []) {
            $student->update($fillEmptyOnly);
        }

        if ($skippedOverwrites !== []) {
            ActivityLog::record(
                action: 'emis_detail_overwrite_blocked',
                model: $student,
                before: array_map(fn (array $pair) => $pair['pintu_value'], $skippedOverwrites),
                after: array_map(fn (array $pair) => $pair['emis_value'], $skippedOverwrites),
            );
        }

        return back()->with('success', 'Pelengkapan kolom kosong dari EMIS selesai (atribut master PINTU yang sudah terisi dipertahankan sebagai SSOT).');
    }

    public function generateNismView(Request $request)
    {
        $this->authorizeEditStudents($request);

        $studentsWithoutNismCount = Student::where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('nis_local')->orWhere('nis_local', '');
            })
            ->count();

        return Inertia::render('Students/GenerateNism', [
            'studentsWithoutNismCount' => $studentsWithoutNismCount,
        ]);
    }

    public function generateNism(Request $request)
    {
        $this->authorizeEditStudents($request);

        $nsm = Setting::where('key', 'nsm')->value('value');
        if (! $nsm) {
            return back()->with('error', 'NSM belum diatur di pengaturan aplikasi.');
        }

        // Cast to string and allow nullable for active students without NIS
        $studentIds = Student::where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('nis_local')->orWhere('nis_local', '');
            })
            ->pluck('id');

        $generated = 0;
        $failedDuplicates = 0;

        DB::transaction(function () use ($nsm, $studentIds, &$generated, &$failedDuplicates) {
            foreach ($studentIds as $studentId) {
                $student = Student::whereKey($studentId)->lockForUpdate()->first();
                if (! $student || filled($student->nis_local)) {
                    continue;
                }

                $firstCohort = $student->cohorts()->with('academicYear')->orderBy('created_at', 'asc')->first();
                if (! $firstCohort || ! $firstCohort->academicYear) {
                    continue;
                }

                $yearString = $firstCohort->academicYear->year;
                $yearParts = explode('/', $yearString);
                if (count($yearParts) < 1) {
                    continue;
                }

                $entryYear = substr($yearParts[0], -2);
                $prefix = $nsm.$entryYear;

                $lastStudent = Student::withTrashed()
                    ->where('nis_local', 'like', $prefix.'%')
                    ->lockForUpdate()
                    ->orderBy('nis_local', 'desc')
                    ->first();

                $urut = 1;
                if ($lastStudent && $lastStudent->nis_local) {
                    $lastUrut = (int) substr($lastStudent->nis_local, strlen($prefix), 4);
                    $urut = $lastUrut + 1;
                }

                $nism = $prefix.str_pad((string) $urut, 4, '0', STR_PAD_LEFT);

                // Check duplicate before update
                if (Student::withTrashed()->where('nis_local', $nism)->exists()) {
                    $failedDuplicates++;

                    continue;
                }

                $student->update(['nis_local' => $nism]);
                $generated++;
            }
        });

        $msg = "$generated NISM berhasil di-generate secara otomatis sesuai urutan.";
        if ($failedDuplicates > 0) {
            $msg .= " Perhatian: $failedDuplicates nama siswa tidak memiliki NIS unik (competition after NISM generation).";
        }

        return back()->with('success', $msg);
    }

    /**
     * Halaman Penempatan Rombel dari PPDB + Siswa EMIS Tanpa Rombel.
     * Menampilkan:
     * 1. Pendaftar PPDB terverifikasi (belum ditempatkan)
     * 2. Siswa dari EMIS yang belum punya rombel di tahun ajaran aktif
     */
    public function placement(Request $request)
    {
        $activeYear = AcademicYear::active();

        // 1. Pendaftar PPDB yang siap ditempatkan (status verified)
        $verifiedRegistrations = PpdbRegistration::where('status', PpdbRegistration::STATUS_VERIFIED)
            ->orderBy('name', 'asc')
            ->get();

        // 2. Siswa dari EMIS yang BELUM punya rombel di tahun ajaran aktif
        $studentIdsWithCohort = StudentAcademicCohort::where('academic_year_id', $activeYear?->id)
            ->pluck('student_id')
            ->toArray();

        $unassignedStudents = Student::where('status', 'active')
            ->whereNotNull('emis_student_id')
            ->whereNotIn('id', $studentIdsWithCohort)
            ->orderBy('name', 'asc')
            ->get();

        // Tentukan tingkat siswa dari riwayat cohort terakhir, fallback ke student.grade_level
        foreach ($unassignedStudents as $student) {
            $lastCohort = StudentAcademicCohort::where('student_id', $student->id)
                ->with('rombel.schoolClass')
                ->orderBy('academic_year_id', 'desc')
                ->first();
            $student->grade_level = $lastCohort?->rombel?->schoolClass?->grade_level ?? $student->grade_level;
        }

        // Pendaftar yang sudah ditempatkan (status placed)
        $placedRegistrations = PpdbRegistration::where('status', PpdbRegistration::STATUS_PLACED)
            ->with(['convertedStudent.cohorts.rombel'])
            ->orderBy('updated_at', 'desc')
            ->take(20)
            ->get();

        // Daftar Rombel untuk tahun ajaran aktif (semua tingkat)
        $rombels = [];
        if ($activeYear) {
            $rombels = Rombel::where('academic_year_id', $activeYear->id)
                ->with('schoolClass')
                ->withCount('cohorts')
                ->with(['cohorts.student' => function ($q) {
                    $q->select('id', 'gender');
                }])
                ->orderBy('name', 'asc')
                ->get()
                ->map(function ($rombel) {
                    $maxCapacity = 32;
                    $current = $rombel->cohorts_count;
                    $maleCount = $rombel->cohorts->filter(fn ($c) => $c->student?->gender === 'L')->count();
                    $femaleCount = $current - $maleCount;

                    return [
                        'id' => $rombel->id,
                        'name' => $rombel->name,
                        'grade_level' => $rombel->schoolClass?->grade_level ?? '-',
                        'current_students' => $current,
                        'male_count' => $maleCount,
                        'female_count' => $femaleCount,
                        'max_capacity' => $maxCapacity,
                        'remaining_capacity' => max(0, $maxCapacity - $current),
                        'is_full' => $current >= $maxCapacity,
                    ];
                });
        }

        return Inertia::render('Students/Placement', [
            'activeYear' => $activeYear,
            'verifiedRegistrations' => $verifiedRegistrations,
            'unassignedStudents' => $unassignedStudents,
            'placedRegistrations' => $placedRegistrations,
            'rombels' => $rombels,
        ]);
    }

    /**
     * Tempatkan pendaftar PPDB / Siswa EMIS ke Rombel.
     * Mendukung 2 jenis input: registration_ids[] dan student_ids[].
     */
    public function assignRombel(Request $request)
    {
        $request->validate([
            'registration_ids' => 'nullable|array',
            'registration_ids.*' => 'exists:ppdb_registrations,id',
            'student_ids' => 'nullable|array',
            'student_ids.*' => 'exists:students,id',
            'rombel_id' => 'required|exists:rombels,id',
        ]);

        $rombel = Rombel::with('academicYear')->findOrFail($request->rombel_id);
        $academicYear = $rombel->academicYear ?? AcademicYear::active();

        if (! $academicYear) {
            return back()->with('error', 'Tahun ajaran aktif tidak ditemukan.');
        }

        $registrationIds = $request->registration_ids ?? [];
        $studentIds = $request->student_ids ?? [];
        $totalToAssign = count($registrationIds) + count($studentIds);

        if ($totalToAssign === 0) {
            return back()->with('error', 'Tidak ada siswa yang dipilih.');
        }

        $currentCount = StudentAcademicCohort::where('rombel_id', $rombel->id)
            ->where('academic_year_id', $academicYear->id)
            ->count();

        if (($currentCount + $totalToAssign) > 32) {
            return back()->with('error', "Kapasitas Rombel {$rombel->name} tidak mencukupi. Saat ini ada {$currentCount} siswa, maksimal 32.");
        }

        $successCount = 0;

        DB::transaction(function () use ($registrationIds, $studentIds, $rombel, $academicYear, &$successCount) {
            // Proses pendaftar PPDB
            if (! empty($registrationIds)) {
                $registrations = PpdbRegistration::whereIn('id', $registrationIds)
                    ->whereIn('status', [PpdbRegistration::STATUS_VERIFIED, PpdbRegistration::STATUS_RE_ENROLLED])
                    ->get();

                foreach ($registrations as $reg) {
                    $student = null;
                    if (! empty($reg->nisn)) {
                        $student = Student::where('nisn', $reg->nisn)->first();
                    }
                    if (! $student && ! empty($reg->nik)) {
                        $student = Student::where('nik', $reg->nik)->first();
                    }

                    if (! $student) {
                        $student = Student::create([
                            'name' => mb_strtoupper($reg->name, 'UTF-8'),
                            'nisn' => $reg->nisn,
                            'nik' => $reg->nik,
                            'gender' => $reg->gender,
                            'birth_place' => $reg->birth_place,
                            'birth_date' => $reg->birth_date,
                            'religion' => $reg->religion ?? 'Islam',
                            'address' => $reg->address,
                            'rt' => $reg->rt,
                            'rw' => $reg->rw,
                            'village' => $reg->village,
                            'district' => $reg->district,
                            'regency' => $reg->regency,
                            'postal_code' => $reg->postal_code,
                            'prev_school_name' => $reg->prev_school_name,
                            'graduation_year' => $reg->graduation_year,
                            'father_name' => $reg->father_name,
                            'father_nik' => $reg->father_nik,
                            'father_job' => $reg->father_job,
                            'father_income' => $reg->father_income,
                            'father_phone' => $reg->father_phone,
                            'mother_name' => $reg->mother_name,
                            'mother_nik' => $reg->mother_nik,
                            'mother_job' => $reg->mother_job,
                            'mother_income' => $reg->mother_income,
                            'mother_phone' => $reg->mother_phone,
                            'guardian_name' => $reg->guardian_name,
                            'guardian_nik' => $reg->guardian_nik,
                            'guardian_job' => $reg->guardian_job,
                            'guardian_phone' => $reg->guardian_phone,
                            'status' => 'active',
                            'enrollment_type' => 'Baru',
                        ]);
                    }

                    self::assignStudentToRombel($student, $rombel, $academicYear);

                    $reg->update([
                        'status' => PpdbRegistration::STATUS_PLACED,
                        'converted_student_id' => $student->id,
                    ]);

                    $successCount++;
                }
            }

            // Proses siswa EMIS tanpa rombel
            if (! empty($studentIds)) {
                $students = Student::whereIn('id', $studentIds)
                    ->where('status', 'active')
                    ->get();

                foreach ($students as $student) {
                    self::assignStudentToRombel($student, $rombel, $academicYear);
                    $successCount++;
                }
            }
        });

        return back()->with('success', "Berhasil menempatkan {$successCount} siswa ke {$rombel->name}.");
    }

    /**
     * Helper: Assign siswa ke rombel via StudentAcademicCohort.
     */
    private static function assignStudentToRombel(Student $student, Rombel $rombel, AcademicYear $academicYear): void
    {
        $existingCohort = StudentAcademicCohort::where('student_id', $student->id)
            ->where('academic_year_id', $academicYear->id)
            ->first();

        if (! $existingCohort) {
            $nextAttendanceNumber = StudentAcademicCohort::where('rombel_id', $rombel->id)
                ->where('academic_year_id', $academicYear->id)
                ->max('attendance_number') ?? 0;

            StudentAcademicCohort::create([
                'student_id' => $student->id,
                'academic_year_id' => $academicYear->id,
                'semester' => $academicYear->semester,
                'rombel_id' => $rombel->id,
                'attendance_number' => $nextAttendanceNumber + 1,
                'status' => 'active',
            ]);
        } else {
            $existingCohort->update([
                'rombel_id' => $rombel->id,
                'status' => 'active',
            ]);
        }
    }
}
