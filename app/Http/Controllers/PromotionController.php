<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Rombel;
use App\Models\Student;
use App\Models\StudentAcademicCohort;
use App\Services\EmisReconciliationService;
use App\Services\OutboxService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PromotionController extends Controller
{
    public function index()
    {
        $academicYears = AcademicYear::orderBy('year', 'desc')->get(['id', 'year', 'semester', 'is_active']);
        $rombels = Rombel::with('schoolClass:id,grade_level,major_name')
            ->orderBy('name')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'academic_year_id' => $r->academic_year_id,
                'grade_level' => $r->schoolClass?->grade_level,
            ]);

        return Inertia::render('Students/Promotion/Index', [
            'academicYears' => $academicYears,
            'rombels' => $rombels,
        ]);
    }

    /**
     * Ambil siswa dari rombel asal yang BELUM terdaftar di tahun ajaran tujuan.
     */
    public function getStudents(Request $request)
    {
        $request->validate([
            'rombel_id' => 'required|uuid',
            'target_academic_year_id' => 'nullable|uuid',
        ]);

        $rombel = Rombel::with('schoolClass:id,grade_level')->findOrFail($request->rombel_id);

        // Ambil ID siswa yang sudah ada di tahun ajaran tujuan (untuk disaring)
        $alreadyPromotedIds = [];
        if ($request->filled('target_academic_year_id')) {
            $alreadyPromotedIds = StudentAcademicCohort::where('academic_year_id', $request->target_academic_year_id)
                ->pluck('student_id')
                ->toArray();
        }

        $students = StudentAcademicCohort::with('student:id,name,nisn,gender')
            ->where('rombel_id', $request->rombel_id)
            ->whereNotIn('student_id', $alreadyPromotedIds)
            ->whereHas('student', fn ($q) => $q->where('status', 'active'))
            ->paginate($request->per_page ?? 5)
            ->through(fn ($cohort) => [
                'id' => $cohort->student->id,
                'name' => $cohort->student->name,
                'nisn' => $cohort->student->nisn,
                'gender' => $cohort->student->gender,
            ]);

        // Deteksi apakah rombel ini adalah kelas akhir (misal VI, IX, atau XII)
        $grade = $rombel->schoolClass->grade_level ?? '';
        $isLastGrade = in_array($grade, ['VI', 'IX', 'XII']);

        return response()->json([
            'students' => $students,
            'is_last_grade' => $isLastGrade,
            'grade_level' => $rombel->schoolClass?->grade_level,
        ]);
    }

    /**
     * Proses kenaikan kelas massal ke rombel baru.
     */
    public function promote(Request $request)
    {
        $request->validate([
            'student_ids' => 'required|array|min:1',
            'student_ids.*' => 'uuid|exists:students,id',
            'target_academic_year_id' => 'required|uuid|exists:academic_years,id',
            'target_rombel_id' => 'required|uuid|exists:rombels,id',
        ]);

        $targetAcademicYear = AcademicYear::findOrFail($request->target_academic_year_id);
        $targetRombel = Rombel::findOrFail($request->target_rombel_id);

        DB::transaction(function () use ($request, $targetAcademicYear, $targetRombel) {
            foreach ($request->student_ids as $studentId) {
                StudentAcademicCohort::where('student_id', $studentId)
                    ->where('academic_year_id', '!=', $request->target_academic_year_id)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);

                $exists = StudentAcademicCohort::where('student_id', $studentId)
                    ->where('academic_year_id', $request->target_academic_year_id)
                    ->where('semester', $targetAcademicYear->semester)
                    ->exists();

                if (! $exists) {
                    StudentAcademicCohort::create([
                        'student_id' => $studentId,
                        'academic_year_id' => $request->target_academic_year_id,
                        'semester' => $targetAcademicYear->semester,
                        'rombel_id' => $request->target_rombel_id,
                        'status' => 'active',
                    ]);
                }
            }

            app(OutboxService::class)->record(
                aggregateType: 'rombel',
                aggregateId: (string) $targetRombel->id,
                eventType: 'student.promoted',
                payload: [
                    'student_ids' => array_values($request->student_ids),
                    'target_academic_year_id' => $request->target_academic_year_id,
                    'target_rombel_id' => $request->target_rombel_id,
                    'target_rombel' => $targetRombel->name,
                ],
            );
        });

        return back()->with('success', count($request->student_ids).' siswa berhasil dinaikkan kelasnya.');
    }

    /**
     * Proses kelulusan massal (hanya untuk kelas akhir).
     */
    public function graduate(Request $request)
    {
        $request->validate([
            'student_ids' => 'required|array|min:1',
            'student_ids.*' => 'uuid|exists:students,id',
        ]);

        DB::transaction(function () use ($request) {
            $students = Student::whereIn('id', $request->student_ids)->lockForUpdate()->get();
            $graduatedIds = [];

            foreach ($students as $student) {
                $oldStatus = $student->status;
                if ($oldStatus === 'graduated') {
                    continue;
                }

                $student->update(['status' => 'graduated']);
                $graduatedIds[] = (string) $student->id;

                StudentAcademicCohort::where('student_id', $student->id)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);

                app(EmisReconciliationService::class)->recordOutboundUpdateTask(
                    entityType: 'student',
                    entityId: (string) $student->id,
                    sourceType: 'student_graduation',
                    sourceId: null,
                    changedFields: ['status' => ['old_value' => $oldStatus, 'new_value' => 'graduated']],
                    actorId: $request->user()?->id,
                );
            }

            if ($graduatedIds !== []) {
                app(OutboxService::class)->record(
                    aggregateType: 'student_batch',
                    aggregateId: (string) $graduatedIds[0],
                    eventType: 'student.mutated',
                    payload: [
                        'student_ids' => $graduatedIds,
                        'reason' => 'graduated',
                    ],
                );
            }
        });

        return back()->with('success', count($request->student_ids).' siswa berhasil diluluskan.');
    }
}
