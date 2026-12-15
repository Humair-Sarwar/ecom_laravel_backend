<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasUuids, HasApiTokens;

    protected $keyType = 'string';
    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'gender',
        'email',
        'password',
        'phone',
        'phone_country_code',
        'alt_phone_country_code',
        'alternative_phone',
        'profile_image',
        'auto_submit_eod',
        'dob',
        'country',
        'user_type',
        'status',
        'business_name',
        'last_login_at',
        'last_login_ip',
        'last_login_device',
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
            'password' => 'hashed',
            'dob' => 'date',
            'user_type' => 'integer',
            'status' => 'boolean',
            'auto_submit_eod' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Record the user's latest login timestamp, IP address, and device/user-agent.
     */
    public function recordLastLogin(\Illuminate\Http\Request $request): void
    {
        $this->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'last_login_device' => substr((string) $request->userAgent(), 0, 255) ?: null,
        ])->save();
    }
}
