<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\AdminPermission;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'permissions',
        'phone',
        'date_of_birth',
        'profile_photo_path',
        'preferred_language',
        'chronic_conditions',
        'wallet_balance',
        'doctor_wallet_balance',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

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
            'date_of_birth' => 'date',
            'wallet_balance' => 'decimal:2',
            'doctor_wallet_balance' => 'decimal:2',
            'permissions' => 'array',
            'chronic_conditions' => 'array',
        ];
    }

    /**
     * Check if user is a patient
     */
    public function isPatient(): bool
    {
        return $this->role === 'patient';
    }

    /**
     * Check if user is a doctor
     */
    public function isDoctor(): bool
    {
        return $this->role === 'doctor';
    }

    /**
     * Check if user is a receptionist.
     */
    public function isReceptionist(): bool
    {
        return $this->role === 'receptionist';
    }

    /**
     * Check if user is an accountant.
     */
    public function isAccountant(): bool
    {
        return $this->role === 'accountant';
    }

    /**
     * Check if user is an admin (super_admin or admin).
     */
    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'admin'], true);
    }

    /**
     * Check if user may sign in to the admin portal.
     */
    public function canAccessAdminPortal(): bool
    {
        return $this->isAdmin() || $this->isReceptionist() || $this->isAccountant();
    }

    /**
     * Check if user is a super admin (full access).
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Check if admin user has a specific permission. Super admins have all.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->isReceptionist()) {
            return in_array($permission, AdminPermission::receptionist(), true);
        }

        if ($this->isAccountant()) {
            return in_array($permission, AdminPermission::accountant(), true);
        }

        if ($this->role !== 'admin') {
            return false;
        }

        $permissions = $this->permissions ?? [];

        if (! is_array($permissions)) {
            return false;
        }

        if (in_array($permission, $permissions, true)) {
            return true;
        }

        $impliedBy = AdminPermission::impliedBy()[$permission] ?? null;

        return $impliedBy !== null && in_array($impliedBy, $permissions, true);
    }

    /**
     * Get the healthcare professional profile
     */
    public function healthcareProfessional(): HasOne
    {
        return $this->hasOne(HealthcareProfessional::class);
    }

    public function patientConsultations(): HasMany
    {
        return $this->hasMany(Consultation::class, 'patient_id');
    }

    public function doctorConsultations(): HasMany
    {
        return $this->hasMany(Consultation::class, 'doctor_id');
    }

    public function patientPrescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class, 'patient_id');
    }

    public function doctorPrescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class, 'doctor_id');
    }

    public function dependants(): HasMany
    {
        return $this->hasMany(Dependant::class, 'patient_id');
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }
}
