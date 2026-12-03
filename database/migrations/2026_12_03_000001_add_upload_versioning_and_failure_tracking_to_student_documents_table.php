<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penambahan kolom aditif untuk:
     * - versi upload dokumen (C.1 re-upload integrity),
     * - pointer file Drive versi sebelumnya (audit trail tanpa menghapus file),
     * - klasifikasi kegagalan (C.2 recovery untuk status failed),
     * - counter percobaan recovery yang terpisah dari percobaan upload (C.4).
     *
     * Tidak ada data lama yang dihapus. Baris existing otomatis menjadi versi 1
     * dengan recovery_attempts = 0 sehingga tetap kompatibel dengan idempotency
     * key legacy.
     */
    public function up(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->unsignedInteger('upload_version')->default(1)->after('upload_retries')
                ->comment('Versi submission dokumen; versi 1 memakai idempotency key legacy');
            $table->unsignedInteger('recovery_attempts')->default(0)->after('upload_version')
                ->comment('Jumlah kegagalan pra-dispatch yang dicatat recovery scheduler');
            $table->string('previous_gdrive_file_id')->nullable()->after('gdrive_view_url')
                ->comment('File Drive versi sebelumnya; tidak pernah dihapus otomatis');
            $table->text('previous_gdrive_view_url')->nullable()->after('previous_gdrive_file_id');
            $table->timestamp('superseded_at')->nullable()->after('previous_gdrive_view_url')
                ->comment('Waktu file Drive sebelumnya digantikan versi baru');
            $table->string('failure_stage', 32)->nullable()->after('status')
                ->comment('ai | drive | archive | dispatch | validation');
            $table->string('failure_reason', 64)->nullable()->after('failure_stage')
                ->comment('Kode alasan kegagalan yang dapat diklasifikasikan recovery');

            $table->index(['status', 'failure_stage'], 'student_documents_status_failure_stage_index');
        });
    }

    public function down(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->dropIndex('student_documents_status_failure_stage_index');
            $table->dropColumn([
                'upload_version',
                'recovery_attempts',
                'previous_gdrive_file_id',
                'previous_gdrive_view_url',
                'superseded_at',
                'failure_stage',
                'failure_reason',
            ]);
        });
    }
};
