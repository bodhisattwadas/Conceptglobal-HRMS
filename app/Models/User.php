<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable([
    'name',
    'email',
    'password',
    'access_level',
    'module_permissions',
    'desktop_api_token_hash',
    'desktop_api_token_last_used_at',
    'desktop_last_login_machine_ip',
    'desktop_last_login_machine_mac',
])]
#[Hidden(['password', 'remember_token', 'desktop_api_token_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'module_permissions' => 'array',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'desktop_api_token_last_used_at' => 'datetime',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->access_level === 'super_admin';
    }

    public function isEmployee(): bool
    {
        return $this->access_level === 'employee';
    }

    public function hasValidAccessLevel(): bool
    {
        return $this->isSuperAdmin() || $this->isEmployee();
    }

    public function requiresPasswordReset(): bool
    {
        return $this->isEmployee() && (bool) $this->must_change_password;
    }

    public function hasModulePermission(string $permission): bool
    {
        return $this->isSuperAdmin();
    }

    public function hasAnyModulePermission(array $permissions): bool
    {
        return $this->isSuperAdmin();
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }
}
