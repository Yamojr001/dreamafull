<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected string $guard_name = 'web';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'username',
        'email',
        'phone',
        'password',
        'language',
        'gender',
        'state',
        'lga',
        'status',
        'consent_version',
        'consented_at',
        'checkins_enabled',
        'context_survey_consented_at',
        'consecutive_checkin_skips',
        'checkin_snoozed_until',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'consented_at' => 'datetime',
            'checkins_enabled' => 'boolean',
            'context_survey_consented_at' => 'datetime',
            'checkin_snoozed_until' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
        ];
    }

    public function isStaff(): bool
    {
        return $this->hasAnyRole(['super_admin', 'admin', 'clinician', 'analyst', 'support']);
    }

    public function isDoctor(): bool
    {
        return $this->hasRole('doctor');
    }

    /** @return HasOne<Doctor, $this> */
    public function doctor(): HasOne
    {
        return $this->hasOne(Doctor::class);
    }

    /** @return HasMany<ChangeEvent, $this> */
    public function changeEvents(): HasMany
    {
        return $this->hasMany(ChangeEvent::class);
    }

    /** @return HasMany<LifeEvent, $this> */
    public function lifeEvents(): HasMany
    {
        return $this->hasMany(LifeEvent::class);
    }

    /** @return HasMany<ReadingContext, $this> */
    public function readingContexts(): HasMany
    {
        return $this->hasMany(ReadingContext::class);
    }

    /** @return HasMany<Share, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(Share::class);
    }

    /** @return HasMany<Consent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /** @return HasMany<Screening, $this> */
    public function screenings(): HasMany
    {
        return $this->hasMany(Screening::class);
    }

    /** @return HasMany<OgttTest, $this> */
    public function ogttTests(): HasMany
    {
        return $this->hasMany(OgttTest::class);
    }

    /** @return HasMany<GlucoseLog, $this> */
    public function glucoseLogs(): HasMany
    {
        return $this->hasMany(GlucoseLog::class);
    }
}
