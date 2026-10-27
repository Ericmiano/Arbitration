<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * mfa_secret/mfa_enabled already existed (reserved, never wired up - see
 * DATABASE.md). Recovery codes are the missing piece needed to actually
 * ship MFA without a real risk of locking an account out the moment its
 * authenticator app is lost or the phone is replaced (AAK Arbitration
 * System Audit, A-16). Stored hashed, one-time-use - each is removed from
 * the array the moment it's redeemed, the same single-use discipline as
 * password_reset_tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('mfa_recovery_codes')->nullable()->after('mfa_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('mfa_recovery_codes');
        });
    }
};
