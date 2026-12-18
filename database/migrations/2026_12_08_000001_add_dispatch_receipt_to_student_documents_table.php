<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penambahan kolom aditif untuk bukti dispatch (C.7):
     * - gdrive_dispatch_token: token unik per percobaan dispatch/claim,
     * - gdrive_dispatched_at: waktu dispatch terakhir yang masih valid.
     *
     * Recovery hanya boleh menganggap dokumen `pending` sebagai abandoned bila
     * bukti dispatch sudah kedaluwarsa atau tidak ada. Kolom ini tidak mengubah
     * data lama; baris existing otomatis memiliki receipt null (diperlakukan
     * sebagai dokumen legacy yang belum pernah menerima receipt).
     */
    public function up(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->string('gdrive_dispatch_token', 64)->nullable()->after('failure_reason')
                ->comment('Token kepemilikan dispatch/claim terakhir untuk UploadToGoogleDriveJob');
            $table->timestamp('gdrive_dispatched_at')->nullable()->after('gdrive_dispatch_token')
                ->comment('Waktu dispatch terakhir; dipakai recovery untuk membedakan queued vs abandoned');

            $table->index(['status', 'gdrive_dispatched_at'], 'student_documents_status_dispatched_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->dropIndex('student_documents_status_dispatched_at_index');
            $table->dropColumn([
                'gdrive_dispatch_token',
                'gdrive_dispatched_at',
            ]);
        });
    }
};
