<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Distinguishes "the scanner couldn't check this file" (error - fail
 * closed, same as infected: never downloadable without staff
 * intervention) from "still waiting to be scanned" (pending) and
 * "scanned clean". See AAK Arbitration System Audit, A-04.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE documents MODIFY scan_status ENUM('pending', 'clean', 'infected', 'error') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        DB::statement("UPDATE documents SET scan_status = 'pending' WHERE scan_status = 'error'");
        DB::statement("ALTER TABLE documents MODIFY scan_status ENUM('pending', 'clean', 'infected') NOT NULL DEFAULT 'pending'");
    }
};
