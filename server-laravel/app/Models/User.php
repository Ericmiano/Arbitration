<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'email', 'password_hash', 'password_changed_at', 'full_name', 'role', 'status',
        'mfa_secret', 'mfa_enabled', 'mfa_recovery_codes', 'failed_login_count', 'locked_until', 'last_login_at',
    ];

    protected $hidden = ['password_hash', 'mfa_secret', 'mfa_recovery_codes'];

    protected function casts(): array
    {
        return [
            'mfa_enabled' => 'boolean',
            'mfa_recovery_codes' => 'array',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    /** Laravel's Auth facade looks for a password via this hook, not a fixed column name. */
    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function arbitrator(): HasOne
    {
        return $this->hasOne(Arbitrator::class);
    }

    public function party(): HasOne
    {
        return $this->hasOne(Party::class);
    }

    public function isStaff(): bool
    {
        return in_array($this->role, ['admin', 'registrar', 'staff'], true);
    }

    /** Staff without two-step sign-in may only reach MFA setup until they enrol. */
    public function needsMfaSetup(): bool
    {
        return config('app.staff_mfa_required') && $this->isStaff() && ! $this->mfa_enabled;
    }
}
