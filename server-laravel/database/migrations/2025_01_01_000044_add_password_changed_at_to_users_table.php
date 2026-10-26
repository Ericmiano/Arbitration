<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backs session revocation on password change/reset (AAK Arbitration
 * System Audit, A-11). A session's auth cookie stays valid across a file-
 * or database-driven session store either way, so "log out every other
 * session" can't be done by deleting session rows - instead, login stamps
 * the session with the password_changed_at value as of that moment, and
 * EnsureAuthenticated rejects any request where the two have since
 * diverged. Null (never changed since account creation) is a valid,
 * matching baseline - no backfill needed for existing accounts/sessions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_changed_at')->nullable()->after('password_hash');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_changed_at');
        });
    }
};
