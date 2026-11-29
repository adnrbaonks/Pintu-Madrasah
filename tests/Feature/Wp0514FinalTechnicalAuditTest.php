<?php

namespace Tests\Feature;

use App\Http\Controllers\RoleController;
use App\Jobs\ProcessStudentDocumentJob;
use App\Jobs\PullEmisGtkDataJob;
use App\Jobs\PullEmisMutationDataJob;
use App\Jobs\PullEmisStudentDataJob;
use App\Jobs\RunEmisGtkSyncJob;
use App\Models\AcademicYear;
use App\Models\EmisGtkStaging;
use App\Models\EmisStaging;
use App\Models\EmisUpdateTask;
use App\Models\IntegrationToken;
use App\Models\Letter;
use App\Models\OutboxEvent;
use App\Models\Rombel;
use App\Models\SchoolClass;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAcademicCohort;
use App\Models\StudentDocument;
use App\Models\StudentMutation;
use App\Models\Subject;
use App\Models\User;
use App\Services\EmisPiiSanitizer;
use App\Services\EmisService;
use App\Services\GeminiVerificationService;
use App\Services\GoogleDriveService;
use App\Services\IntegrationTokenService;
use App\Services\WebhookPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionProperty;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Wp0514FinalTechnicalAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_matrix_update_blocks_governance_privilege_escalation_and_preserves_seeded_permissions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operatorRole = Role::findByName('operator', 'web');
        $kaurTuRole = Role::findByName('kaur_tu', 'web');
        $kepalaRole = Role::findByName('kepala_madrasah', 'web');

        // 1. Admin tidak boleh menyuntikkan permission substantif/break-glass ke role operator
        foreach (RoleController::RESTRICTED_GOVERNANCE_PERMISSIONS as $restrictedPermission) {
            $response = $this->actingAs($admin)->putJson("/pengaturan/roles/{$operatorRole->id}", [
                'permissions' => ['view_students', $restrictedPermission],
            ]);

            $response->assertStatus(422);
            $this->assertFalse($operatorRole->fresh()->hasPermissionTo($restrictedPermission));
        }

        // 2. Menyimpan role Kaur TU tidak boleh menghapus verify_staff_changes maupun permission modul Wave 2
        $kaurTuPermsBefore = $kaurTuRole->permissions->pluck('name')->sort()->values()->all();
        $editableSubset = array_values(array_diff(
            $kaurTuPermsBefore,
            RoleController::RESTRICTED_GOVERNANCE_PERMISSIONS
        ));

        $saveResponse = $this->actingAs($admin)->put("/pengaturan/roles/{$kaurTuRole->id}", [
            'permissions' => $editableSubset,
        ]);

        $saveResponse->assertRedirect();
        $kaurTuPermsAfter = $kaurTuRole->fresh()->permissions->pluck('name')->sort()->values()->all();
        $this->assertSame($kaurTuPermsBefore, $kaurTuPermsAfter);
        $this->assertTrue($kaurTuRole->fresh()->hasPermissionTo('verify_staff_changes'));
        $this->assertTrue($kaurTuRole->fresh()->hasPermissionTo('view_meetings'));
        $this->assertTrue($kaurTuRole->fresh()->hasPermissionTo('verify_programs'));

        // 3. Menyimpan role Kepala Madrasah tetap mempertahankan approve_staff_changes
        $kepalaEditable = array_values(array_diff(
            $kepalaRole->permissions->pluck('name')->all(),
            RoleController::RESTRICTED_GOVERNANCE_PERMISSIONS
        ));

        $this->actingAs($admin)->put("/pengaturan/roles/{$kepalaRole->id}", [
            'permissions' => $kepalaEditable,
        ])->assertRedirect();

        $this->assertTrue($kepalaRole->fresh()->hasPermissionTo('approve_staff_changes'));
    }

    public function test_google_drive_service_does_not_grant_public_anyone_permission_and_reads_config(): void
    {
        $source = file_get_contents(app_path('Services/GoogleDriveService.php'));
        $this->assertIsString($source);
        $this->assertStringNotContainsString("'type' => 'anyone'", $source);
        $this->assertStringNotContainsString('permissions->create', $source);
        $this->assertStringNotContainsString('env(', $source);

        config(['services.google_drive.folder_id' => 'cfg-folder-wp0514']);
        $service = new GoogleDriveService;

        $prop = new ReflectionProperty(GoogleDriveService::class, 'folderId');
        $this->assertSame('cfg-folder-wp0514', $prop->getValue($service));
    }

    public function test_emis_web_token_and_sync_routes_enforce_sync_emis_and_sanitize_gtk_staging_props(): void
    {
        Queue::fake();

        $staf = User::factory()->create(['role' => 'staf']); // memiliki view_emis, tanpa sync_emis
        $operator = User::factory()->create(['role' => 'operator']); // memiliki sync_emis

        $issued = app(IntegrationTokenService::class)->issue(
            $operator,
            IntegrationToken::PURPOSE_EMIS_GTK,
            'Operator Token',
            null,
            IntegrationToken::ABILITIES
        );
        /** @var IntegrationToken $token */
        $token = $issued['token'];

        EmisGtkStaging::factory()->create([
            'nik' => '3201123456780001',
            'nip' => '198501012010011009',
            'full_name_with_titles' => 'Guru Uji Sanitasi',
            'raw_data' => ['nik' => '3201123456780001', 'secret_note' => 'raw'],
        ]);

        // Staf ditolak menerbitkan token, mencabut token, atau memicu sync GTK
        $this->actingAs($staf)->post('/emis/tokens', [
            'purpose' => IntegrationToken::PURPOSE_EMIS_GTK,
            'label' => 'Escalated Token',
            'abilities' => IntegrationToken::ABILITIES,
        ])->assertForbidden();

        $this->actingAs($staf)->post("/emis/tokens/{$token->id}/revoke")->assertForbidden();
        $this->actingAs($staf)->post('/emis/gtk/sync')->assertForbidden();
        Queue::assertNotPushed(RunEmisGtkSyncJob::class);

        // Halaman /emis/gtk untuk staf tidak membocorkan daftar token operator maupun NIK utuh
        $pageResponse = $this->actingAs($staf)->get('/emis/gtk');
        $pageResponse->assertOk();
        $props = $pageResponse->viewData('page')['props'];
        $this->assertSame([], $props['integrationTokens']);
        $this->assertFalse($props['canSyncEmis']);

        $firstRow = $props['stagings']['data'][0];
        $this->assertNotSame('3201123456780001', $firstRow['nik']);
        $this->assertArrayNotHasKey('raw_data', $firstRow);
    }

    public function test_emis_update_task_status_response_sanitizes_pii_by_caller_level(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);
        $student = Student::factory()->create(['nik' => '3201999988880001']);

        $task = EmisUpdateTask::create([
            'entity_type' => 'student',
            'entity_id' => $student->id,
            'source_type' => 'student_manual_edit',
            'source_id' => $student->id,
            'changed_fields' => [
                'name' => [
                    'old_value' => 'Ahmad Lama',
                    'new_value' => 'Ahmad Baru',
                ],
                'nik' => [
                    'old_value' => '3201000011110001',
                    'new_value' => '3201999988880001',
                ],
                'mother_name' => [
                    'old_value' => 'Ibu Lama',
                    'new_value' => 'Ibu Baru Rahasia',
                ],
            ],
            'status' => EmisUpdateTask::STATUS_PENDING,
            'created_by' => $operator->id,
        ]);

        // Sesi operator: name tetap tampil, nik dimasking parsial, mother_name disamarkan penuh
        $resOperator = $this->actingAs($operator)->patchJson("/api/emis/update-tasks/{$task->id}", [
            'status' => EmisUpdateTask::STATUS_IN_PROGRESS,
            'notes' => 'Diproses operator',
        ]);

        $resOperator->assertOk();
        $this->assertSame('Ahmad Baru', $resOperator->json('data.changed_fields.name.new_value'));
        $this->assertSame('32**********0001', $resOperator->json('data.changed_fields.nik.new_value'));
        $this->assertSame(
            EmisPiiSanitizer::REDACTED,
            $resOperator->json('data.changed_fields.mother_name.new_value')
        );

        // Bersihkan sesi operator agar request berikutnya murni memakai Bearer token integrasi
        $this->app['auth']->forgetGuards();

        // Token integrasi ditolak memutasi task (session-only) dan name ikut disamarkan [REDACTED] pada GET
        $issued = app(IntegrationTokenService::class)->issue(
            $operator,
            IntegrationToken::PURPOSE_EMIS_SISWA,
            'Task Bot',
            null,
            ['tasks:read']
        );

        $this->withHeader('Authorization', 'Bearer '.$issued['plain_token'])
            ->patchJson("/api/emis/update-tasks/{$task->id}", [
                'status' => EmisUpdateTask::STATUS_COMPLETED,
            ])->assertForbidden();

        $resToken = $this->withHeader('Authorization', 'Bearer '.$issued['plain_token'])
            ->getJson('/api/emis/update-tasks');

        $resToken->assertOk();
        $this->assertSame(
            EmisPiiSanitizer::REDACTED,
            $resToken->json('data.0.changed_fields.name.new_value')
        );
        $this->assertSame('32**********0001', $resToken->json('data.0.changed_fields.nik.new_value'));
    }

    public function test_emis_pull_jobs_preserve_committed_staging_and_completed_mutations_and_avoid_double_json(): void
    {
        // 1. Committed GTK staging tidak ditimpa ulang ke pending & raw_data tersimpan sebagai array
        $committedGtk = EmisGtkStaging::factory()->create([
            'emis_gtk_id' => 'emis-gtk-uuid-committed-01',
            'nik' => '3201777766660001',
            'full_name_with_titles' => 'GTK Sudah Commit',
            'status' => 'committed',
        ]);

        $mockEmis = $this->partialMock(EmisService::class, function ($mock): void {
            $mock->shouldReceive('fetchGtkList')->once()->andReturn([
                'results' => [
                    [
                        'uuid' => 'emis-gtk-uuid-committed-01',
                        'name' => 'GTK Berubah Di EMIS',
                        'phone' => '081234567890',
                    ],
                    [
                        'uuid' => 'emis-gtk-uuid-new-02',
                        'name' => 'GTK Baru Staging',
                        'phone' => '081234567891',
                    ],
                ],
                'total' => 2,
                'last_page' => 1,
            ]);
        });

        (new PullEmisGtkDataJob)->handle($mockEmis);

        $this->assertSame('committed', $committedGtk->fresh()->status);
        $this->assertSame('GTK Sudah Commit', $committedGtk->fresh()->full_name_with_titles);

        $newGtk = EmisGtkStaging::where('emis_gtk_id', 'emis-gtk-uuid-new-02')->firstOrFail();
        $this->assertSame('pending', $newGtk->status);
        $this->assertIsArray($newGtk->raw_data);

        // 2. Committed Student staging tidak ditimpa ulang ke pending
        $committedStudent = EmisStaging::create([
            'nisn' => '0099887766',
            'nik' => '3201555544440001',
            'name' => 'Siswa Sudah Commit',
            'gender' => 'L',
            'status' => 'committed',
            'source' => 'api',
            'raw_data' => ['full_name' => 'Siswa Sudah Commit'],
        ]);

        $mockStudentEmis = $this->partialMock(EmisService::class, function ($mock): void {
            $mock->shouldReceive('fetchAllStudents')->once()->andReturn([
                'results' => [
                    [
                        'id' => 'emis-stu-1',
                        'nisn' => '0099887766',
                        'nik' => '3201555544440001',
                        'full_name' => 'Siswa Diubah EMIS',
                        'gender_id' => 1,
                    ],
                ],
                'total' => 1,
                'last_page' => 1,
            ]);
        });

        (new PullEmisStudentDataJob)->handle($mockStudentEmis);
        $this->assertSame('committed', $committedStudent->fresh()->status);
        $this->assertSame('Siswa Sudah Commit', $committedStudent->fresh()->name);

        // 3. Completed StudentMutation tidak di-reset oleh PullEmisMutationDataJob
        $completedMutation = StudentMutation::create([
            'emis_student_id' => 'emis-mut-01',
            'name' => 'Siswa Mutasi Selesai',
            'nisn' => '0011223344',
            'type' => 'in',
            'mutation_date' => '2026-01-10',
            'status' => 'completed',
        ]);

        $mockMutationEmis = $this->partialMock(EmisService::class, function ($mock): void {
            $mock->shouldReceive('fetchMutations')->with('in', 1, 50)->once()->andReturn([
                'results' => [
                    [
                        'student_id' => 'emis-mut-01',
                        'name' => 'Siswa Mutasi Ditimpa',
                        'student' => ['nisn' => '0011223344', 'full_name' => 'Siswa Mutasi Ditimpa'],
                    ],
                ],
                'last_page' => 1,
            ]);
            $mock->shouldReceive('fetchMutations')->with('out', 1, 50)->once()->andReturn([
                'results' => [],
                'last_page' => 1,
            ]);
        });

        (new PullEmisMutationDataJob)->handle($mockMutationEmis);
        $this->assertSame('completed', $completedMutation->fresh()->status);
        $this->assertSame('Siswa Mutasi Selesai', $completedMutation->fresh()->name);
    }

    public function test_api_key_authentication_rejects_unhashed_plaintext_fallback(): void
    {
        $rawKey = 'pm_live_unhashed_legacy_secret_key_000001';

        // Sisipkan langsung ke DB tanpa key_hash (mensimulasikan baris legacy yang belum di-hash)
        DB::table('api_clients')->insert([
            'id' => (string) Str::uuid(),
            'name' => 'Unhashed Legacy Client',
            'api_key' => $rawKey,
            'key_hash' => null,
            'key_prefix' => substr($rawKey, 0, 12),
            'scopes' => json_encode(['students:read']),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeader('X-API-KEY', $rawKey)
            ->getJson('/api/v1/students')
            ->assertUnauthorized();
    }

    public function test_web_mutation_routes_enforce_granular_permissions_and_csv_formula_sanitization(): void
    {
        $kepala = User::factory()->create(['role' => 'kepala_madrasah']);
        $staf = User::factory()->create(['role' => 'staf']);
        $guru = User::factory()->create(['role' => 'guru']);
        $operator = User::factory()->create(['role' => 'operator']);
        $student = Student::factory()->create([
            'name' => '=CMD("calc")',
            'prev_school_name' => '+SUM(A1:A2)',
            'status' => 'active',
        ]);

        // Kepala Madrasah hanya punya view_students/view_emis/view_rombels/view_academic_years/view_letters
        $this->actingAs($kepala)->post('/students/generate-nism')->assertForbidden();
        $this->actingAs($kepala)->post("/students/{$student->id}/documents", [
            'document_type' => 'kartu_keluarga',
            'file' => UploadedFile::fake()->create('kk.pdf', 100, 'application/pdf'),
        ])->assertForbidden();
        $this->actingAs($kepala)->post('/siswa/mutasi', [])->assertForbidden();
        $this->actingAs($kepala)->post('/siswa/mutasi/sync')->assertForbidden();
        $this->actingAs($kepala)->post('/siswa/penempatan/assign', [])->assertForbidden();
        $this->actingAs($kepala)->post('/siswa/kenaikan-kelas/promote', [])->assertForbidden();
        $this->actingAs($kepala)->post('/siswa/kenaikan-kelas/graduate', [])->assertForbidden();
        $this->actingAs($kepala)->post('/rombel', [])->assertForbidden();
        $this->actingAs($kepala)->post('/persuratan', [])->assertForbidden();

        // Staf tidak punya manage_ppdb atau manage_academic_years
        $this->actingAs($staf)->post('/ppdb/periods', [])->assertForbidden();
        $this->actingAs($staf)->post('/master/academic-years', [])->assertForbidden();

        // Role dengan akses grup siswa tetapi tanpa export_students ditolak oleh permission:export_students
        $roleStaf = Role::findByName('staf', 'web');
        $roleStaf->revokePermissionTo('export_students');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($staf->fresh())->get('/export-students')->assertForbidden();
        $this->actingAs($staf->fresh())->get('/export-students/pdf')->assertForbidden();
        $roleStaf->givePermissionTo('export_students');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Guru tidak punya export_students; Operator tidak punya manage_letters
        $this->actingAs($guru)->get('/export-students')->assertForbidden();
        $this->actingAs($guru)->get('/export-students/pdf')->assertForbidden();
        $this->actingAs($operator)->post('/persuratan', [])->assertForbidden();

        // Operator punya export_students dan output CSV disanitasi terhadap formula injection
        $csvResponse = $this->actingAs($operator)->get('/export-students');
        $csvResponse->assertOk();
        $csvBody = $csvResponse->streamedContent();
        $this->assertStringContainsString("'=CMD(\"\"calc\"\")", $csvBody);
        $this->assertStringContainsString("'+SUM(A1:A2)", $csvBody);
    }

    public function test_leger_rejects_grade_and_formula_mutations_when_academic_year_is_locked(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);
        $lockedYear = AcademicYear::factory()->create([
            'year' => '2025/2026',
            'semester' => 'Ganjil',
            'is_active' => false,
            'is_locked' => true,
        ]);
        $class = SchoolClass::factory()->create(['grade_level' => 7]);
        $rombel = Rombel::factory()->create([
            'name' => 'VII-A',
            'academic_year_id' => $lockedYear->id,
            'class_id' => $class->id,
        ]);
        $subject = Subject::factory()->create(['code' => 'MTK', 'name' => 'Matematika', 'grade_level' => 7, 'kkm' => 75]);
        $student = Student::factory()->create();

        $this->actingAs($operator)->postJson('/kelas/leger/grade', [
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $lockedYear->id,
            'semester' => 'Ganjil',
            'p1' => 90,
        ])->assertStatus(422);

        $this->actingAs($operator)->post('/kelas/leger/formula', [
            'subject_id' => $subject->id,
            'academic_year_id' => $lockedYear->id,
            'weight_p1' => 25,
            'weight_p2' => 25,
            'weight_sts' => 25,
            'weight_sas' => 25,
            'threshold_a' => 90,
            'threshold_b' => 80,
            'threshold_c' => 75,
        ])->assertSessionHas('error');
    }

    public function test_global_search_enforces_entity_permissions_and_blocks_nik_oracle_enumeration(): void
    {
        $guru = User::factory()->create(['role' => 'guru']); // punya view_students, TANPA view_staff & view_letters
        $staf = User::factory()->create(['role' => 'staf']); // punya view_students, view_staff, view_letters

        Student::factory()->create([
            'name' => 'Zaidan Siswa Uji',
            'nik' => '3201888877776666',
        ]);
        Staff::factory()->create([
            'full_name_with_titles' => 'Ustadz Pencarian Uji',
            'nik' => '3201444433332222',
            'nip' => '198801012015011003',
        ]);
        Letter::create([
            'type' => 'incoming',
            'number' => 'SRT-RAHASIA-001',
            'subject' => 'Surat Rahasia Kepegawaian',
            'from_to' => 'Kemenag',
            'letter_date' => '2026-02-01',
        ]);

        // Guru tidak boleh melihat hasil surat maupun gtk di /api/search
        $guruLetterSearch = $this->actingAs($guru)->getJson('/api/search?q=Rahasia');
        $guruLetterSearch->assertOk();
        $this->assertSame([], collect($guruLetterSearch->json('results'))->where('type', 'surat')->values()->all());

        $guruStaffSearch = $this->actingAs($guru)->getJson('/api/search?q=Ustadz');
        $guruStaffSearch->assertOk();
        $this->assertSame([], collect($guruStaffSearch->json('results'))->where('type', 'gtk')->values()->all());

        // Pencarian berdasarkan potongan NIK 16 digit tidak boleh mengembalikan Siswa/GTK walau user punya view permission
        $nikStudentSearch = $this->actingAs($staf)->getJson('/api/search?q=32018888');
        $nikStudentSearch->assertOk();
        $this->assertSame([], collect($nikStudentSearch->json('results'))->where('type', 'siswa')->values()->all());

        $nikStaffSearch = $this->actingAs($staf)->getJson('/api/search?q=32014444');
        $nikStaffSearch->assertOk();
        $this->assertSame([], collect($nikStaffSearch->json('results'))->where('type', 'gtk')->values()->all());
    }

    public function test_print_controller_excludes_secret_settings_and_handles_soft_deleted_students(): void
    {
        Setting::set('madrasah_name', 'MTs Negeri Uji');
        Setting::set('gemini_api_key', 'AIzaSySecretKeyTestValue');
        Setting::set('emis_sso_token', 'sso-secret-token-value');

        $year = AcademicYear::create([
            'year' => '2026/2027',
            'semester' => 'Ganjil',
            'is_active' => true,
            'is_locked' => false,
        ]);
        $class = SchoolClass::create(['name' => 'VIII', 'grade_level' => 8]);
        $rombel = Rombel::create([
            'name' => 'VIII-A',
            'academic_year_id' => $year->id,
            'class_id' => $class->id,
        ]);

        $activeStudent = Student::factory()->create(['name' => 'Siswa Aktif']);
        $deletedStudent = Student::factory()->create(['name' => 'Siswa Terhapus']);

        StudentAcademicCohort::create([
            'student_id' => $activeStudent->id,
            'academic_year_id' => $year->id,
            'rombel_id' => $rombel->id,
            'semester' => 'Ganjil',
            'status' => 'active',
        ]);
        StudentAcademicCohort::create([
            'student_id' => $deletedStudent->id,
            'academic_year_id' => $year->id,
            'rombel_id' => $rombel->id,
            'semester' => 'Ganjil',
            'status' => 'active',
        ]);
        $deletedStudent->delete();

        $staf = User::factory()->create(['role' => 'staf']);
        $response = $this->actingAs($staf)->get("/cetak-format/daftar-siswa?rombel_id={$rombel->id}");

        $response->assertOk();
        $props = $response->viewData('page')['props'];
        foreach (Setting::SECRET_KEYS as $secretKey) {
            $this->assertArrayNotHasKey($secretKey, $props['settings']);
        }
        $this->assertCount(1, $props['students']);
    }

    public function test_gemini_uses_header_api_key_and_document_job_preserves_temp_file_on_retry_and_records_emis_task(): void
    {
        Queue::fake();
        Storage::fake('local');
        Setting::set('gemini_api_key', 'AIzaSyHeaderOnlyKey999');

        $student = Student::factory()->create([
            'nik' => null,
            'mother_name' => null,
        ]);
        $document = StudentDocument::create([
            'student_id' => $student->id,
            'document_type' => 'kartu_keluarga',
            'status' => 'processing',
        ]);

        $tempPath = 'temp_docs/test-kk-wp0514.jpg';
        Storage::disk('local')->put($tempPath, 'fake-image-binary-content');

        // Percobaan 1: Gemini gagal HTTP 500 -> API key dikirim lewat header (bukan URL) & file temp TIDAK terhapus
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => 'upstream error'], 500)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'is_readable' => true,
                                    'document_type_detected' => 'kartu_keluarga',
                                    'nik' => '3201666655554444',
                                    'mother_name' => 'Siti Aminah',
                                    'match_score' => 92,
                                ]),
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $job = new ProcessStudentDocumentJob($document->id, $tempPath, 'image/jpeg', 'kk.jpg', 25);

        try {
            $job->handle(new GeminiVerificationService);
            $this->fail('Expected RuntimeException when Gemini returns empty result on 500.');
        } catch (\RuntimeException) {
            // File sementara harus masih ada untuk retry ke-2
            $this->assertTrue(Storage::disk('local')->exists($tempPath));
        }

        Http::assertSent(function (HttpClientRequest $request): bool {
            return ! str_contains($request->url(), 'AIzaSyHeaderOnlyKey999')
                && $request->hasHeader('x-goog-api-key', 'AIzaSyHeaderOnlyKey999');
        });

        // Percobaan 2 (retry): berhasil mengisi field kosong & mencatat EmisUpdateTask
        $job->handle(new GeminiVerificationService);

        $this->assertFalse(Storage::disk('local')->exists($tempPath));
        $this->assertSame('3201666655554444', $student->fresh()->nik);
        $this->assertSame('Siti Aminah', $student->fresh()->mother_name);

        $this->assertDatabaseHas('emis_update_tasks', [
            'entity_type' => 'student',
            'entity_id' => $student->id,
            'source_type' => 'student_document_ai',
            'source_id' => $document->id,
        ]);
    }

    public function test_generate_nism_handles_existing_numbers_without_controller_fresh_fatal_error(): void
    {
        $operator = User::factory()->create(['role' => 'operator']);
        Setting::set('nsm', '121232010001');

        $year = AcademicYear::create([
            'year' => '2026/2027',
            'semester' => 'Ganjil',
            'is_active' => true,
            'is_locked' => false,
        ]);
        $class = SchoolClass::create(['name' => 'VII', 'grade_level' => 7]);
        $rombel = Rombel::create([
            'name' => 'VII-NISM',
            'academic_year_id' => $year->id,
            'class_id' => $class->id,
        ]);

        // Siswa pertama sudah memakai nomor urut 0001
        Student::factory()->create([
            'name' => 'Aaron Sudah Ada NISM',
            'nis_local' => '121232010001260001',
            'status' => 'active',
        ]);

        $targetStudent = Student::factory()->create([
            'name' => 'Budi Belum Ada NISM',
            'nis_local' => null,
            'status' => 'active',
        ]);
        StudentAcademicCohort::create([
            'student_id' => $targetStudent->id,
            'academic_year_id' => $year->id,
            'rombel_id' => $rombel->id,
            'semester' => 'Ganjil',
            'status' => 'active',
        ]);

        // Siswa non-aktif tanpa nis_local tidak boleh ikut diberi NISM
        $inactiveStudent = Student::factory()->create([
            'name' => 'Citra Nonaktif',
            'nis_local' => null,
            'status' => 'mutated_out',
        ]);

        $response = $this->actingAs($operator)->post('/students/generate-nism');
        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertSame('121232010001260002', $targetStudent->fresh()->nis_local);
        $this->assertNull($inactiveStudent->fresh()->nis_local);
    }

    public function test_queue_retry_after_exceeds_longest_job_timeout_and_sqlite_backup_runs_cleanly(): void
    {
        $this->assertGreaterThan(1200, (int) config('queue.connections.database.retry_after'));
        $this->assertGreaterThan(1200, (int) config('queue.connections.redis.retry_after'));

        $tempSourceDb = storage_path('app/private/wp0514_src_test.sqlite');
        $backupDir = Storage::disk('local')->path('backups');
        @mkdir(dirname($tempSourceDb), 0755, true);
        @mkdir($backupDir, 0755, true);
        @unlink($tempSourceDb);

        $pdo = new \PDO('sqlite:'.$tempSourceDb);
        $pdo->exec('CREATE TABLE sample_audit (id INTEGER PRIMARY KEY, label TEXT);');
        $pdo->exec("INSERT INTO sample_audit (label) VALUES ('wp0514-hot-backup');");
        unset($pdo);

        $originalDefault = config('database.default');
        $originalSqliteDb = config('database.connections.sqlite.database');

        try {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $tempSourceDb,
            ]);

            $beforeFiles = glob($backupDir.'/backup-*.sqlite') ?: [];
            $exitCode = Artisan::call('backup:run', ['--keep' => 5]);
            $this->assertSame(0, $exitCode);

            $afterFiles = glob($backupDir.'/backup-*.sqlite') ?: [];
            $createdFiles = array_values(array_diff($afterFiles, $beforeFiles));
            $this->assertNotEmpty($createdFiles);

            $checkPdo = new \PDO('sqlite:'.$createdFiles[0]);
            $val = $checkPdo->query('SELECT label FROM sample_audit LIMIT 1')->fetchColumn();
            $this->assertSame('wp0514-hot-backup', $val);
            unset($checkPdo);

            foreach ($createdFiles as $file) {
                @unlink($file);
            }
        } finally {
            config([
                'database.default' => $originalDefault,
                'database.connections.sqlite.database' => $originalSqliteDb,
            ]);
            @unlink($tempSourceDb);
        }
    }

    public function test_staff_change_request_rejects_malformed_and_duplicate_values_with_validation_errors(): void
    {
        $staffA = Staff::factory()->create(['nik' => '3201111122223333']);
        $staffB = Staff::factory()->create(['nik' => '3201111122224444']);
        $guruUser = User::factory()->create([
            'role' => 'guru',
            'staff_id' => $staffA->id,
        ]);

        // 1. Array bersarang ditolak 422 (bukan ErrorException Array to string conversion)
        $this->actingAs($guruUser)->postJson('/profil-gtk/pengajuan', [
            'changes' => [
                'phone_number' => ['nested' => 'invalid'],
            ],
        ])->assertStatus(422);

        // 2. Format tanggal tidak valid ditolak 422
        $this->actingAs($guruUser)->postJson('/profil-gtk/pengajuan', [
            'changes' => [
                'birth_date' => '31-02-2026',
            ],
        ])->assertStatus(422);

        // 3. NIK duplikat milik GTK lain ditolak 422
        $this->actingAs($guruUser)->postJson('/profil-gtk/pengajuan', [
            'changes' => [
                'nik' => $staffB->nik,
            ],
        ])->assertStatus(422);

        // 4. Tanggal ISO-8601 dan boolean native false diterima secara valid
        $this->actingAs($guruUser)->post('/profil-gtk/pengajuan', [
            'reason' => 'Pembaruan TMT golongan dan status TPG',
            'changes' => [
                'civil_rank_tmt' => '2024-01-15T00:00:00.000000Z',
                'tpg_status' => false,
            ],
        ])->assertRedirect();
    }

    public function test_student_graduation_records_transactional_outbox_emis_task_and_deactivates_cohorts(): void
    {
        Queue::fake();

        $operator = User::factory()->create(['role' => 'operator']);
        $year = AcademicYear::create([
            'year' => '2025/2026',
            'semester' => 'Genap',
            'is_active' => true,
            'is_locked' => false,
        ]);
        $class = SchoolClass::create(['name' => 'IX', 'grade_level' => 9]);
        $rombel = Rombel::create([
            'name' => 'IX-A',
            'academic_year_id' => $year->id,
            'class_id' => $class->id,
        ]);
        $student = Student::factory()->create(['status' => 'active']);
        $cohort = StudentAcademicCohort::create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'rombel_id' => $rombel->id,
            'semester' => 'Genap',
            'status' => 'active',
        ]);

        $response = $this->actingAs($operator)->post('/siswa/kenaikan-kelas/graduate', [
            'student_ids' => [$student->id],
        ]);

        $response->assertRedirect();
        $this->assertSame('graduated', $student->fresh()->status);
        $this->assertSame('inactive', $cohort->fresh()->status);

        $this->assertSame(
            1,
            OutboxEvent::where('event_type', 'student.mutated')->count(),
            'Kelulusan 1 siswa harus menghasilkan tepat 1 event student.mutated tanpa duplikasi.'
        );
        $this->assertDatabaseHas('emis_update_tasks', [
            'entity_type' => 'student',
            'entity_id' => $student->id,
            'source_type' => 'student_graduation',
        ]);

        // Verifikasi promote mengaktifkan kembali cohort target yang sudah ada tetapi berstatus inactive
        $nextYear = AcademicYear::factory()->create([
            'year' => '2026/2027',
            'semester' => 'Ganjil',
            'is_active' => false,
            'is_locked' => false,
        ]);
        $nextRombel = Rombel::factory()->create([
            'name' => 'IX-B',
            'academic_year_id' => $nextYear->id,
            'class_id' => $class->id,
        ]);
        $promotedStudent = Student::factory()->create(['status' => 'active']);
        $inactiveTargetCohort = StudentAcademicCohort::create([
            'student_id' => $promotedStudent->id,
            'academic_year_id' => $nextYear->id,
            'rombel_id' => $rombel->id,
            'semester' => 'Ganjil',
            'status' => 'inactive',
        ]);

        $this->actingAs($operator)->post('/siswa/kenaikan-kelas/promote', [
            'student_ids' => [$promotedStudent->id],
            'target_academic_year_id' => $nextYear->id,
            'target_rombel_id' => $nextRombel->id,
        ])->assertRedirect();

        $this->assertSame('active', $inactiveTargetCohort->fresh()->status);
        $this->assertSame($nextRombel->id, $inactiveTargetCohort->fresh()->rombel_id);

        // Verifikasi tambahan PII keys pada WebhookPublisher
        $this->assertContains('emis_gtk_id', WebhookPublisher::PII_KEYS);
        $this->assertContains('father_nik', WebhookPublisher::PII_KEYS);
        $this->assertContains('mother_phone', WebhookPublisher::PII_KEYS);
    }
}
