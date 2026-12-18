<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RC-02 (WP0.5.14.3.4.4): pemisah counter recovery.
     *
     * `recovery_attempts` hanya mencatat percobaan yang benar-benar diklaim
     * (dispatch setelah klaim atomik). Kegagalan pra-dispatch — misalnya arsip
     * aktif hilang atau exception sebelum klaim — dicatat pada counter
     * terpisah ini agar budget intervention operator tetap ada tanpa
     * mencampur semantik dua jenis kegagalan.
     */
    public function up(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->unsignedInteger('pre_dispatch_failures')->default(0)
                ->after('recovery_attempts')
                ->comment('Jumlah kegagalan pra-dispatch scheduler recovery (bukan dispatch yang diklaim)');
        });
    }

    public function down(): void
    {
        Schema::table('student_documents', function (Blueprint $table) {
            $table->dropColumn('pre_dispatch_failures');
        });
    }
};
