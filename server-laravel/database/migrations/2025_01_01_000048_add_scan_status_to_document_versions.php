<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An archived version keeps its own scan_status from the moment it was
 * superseded - downloading it must still be gated on that, the same as the
 * live document (AAK Arbitration System Audit, A-03/A-04). Needed now that
 * storeVersion() stops deleting the superseded file and a download route
 * for old versions exists to actually serve it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $table) {
            $table->enum('scan_status', ['pending', 'clean', 'infected', 'error'])
                ->default('clean')->after('file_size');
        });
    }

    public function down(): void
    {
        Schema::table('document_versions', function (Blueprint $table) {
            $table->dropColumn('scan_status');
        });
    }
};
