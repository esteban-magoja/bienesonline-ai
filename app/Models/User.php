<?php

namespace App\Models;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Wave\Traits\HasProfileKeyValues;
use Wave\User as WaveUser;

class User extends WaveUser implements HasLocalePreference
{
    use HasFactory, HasProfileKeyValues, Notifiable;

    public $guard_name = 'web';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'username',
        'avatar',
        'password',
        'role_id',
        'verification_code',
        'verified',
        'trial_ends_at',
        'agency',
        'movil',
        'address',
        'city',
        'state',
        'country',
        'locale',
        'terms_accepted',
        'terms_accepted_at',
        'whatsapp_opt_in',
        'whatsapp_opt_in_at',
        'movil_verified_at',
        'movil_verification_token',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'terms_accepted' => 'boolean',
        'terms_accepted_at' => 'datetime',
        'whatsapp_opt_in' => 'boolean',
        'whatsapp_opt_in_at' => 'datetime',
        'movil_verified_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        // Listen for the creating event of the model
        static::creating(function ($user) {
            // Check if the username attribute is empty
            if (empty($user->username)) {
                // Use the name to generate a slugified username
                $base = !empty($user->agency) ? $user->agency : $user->name;
                $username = Str::slug($base, '');
                $i = 1;
                while (self::where('username', $username)->exists()) {
                    $username = Str::slug($base, '').$i;
                    $i++;
                }
                $user->username = $username;
            }
        });

        // Un número nuevo debe verificarse de nuevo: se borra la verificación del anterior
        // (y su token, para que el link enviado al número viejo no verifique el nuevo).
        // Solo cambia de formato (espacios, guiones) no cuenta como número nuevo.
        static::updating(function (self $user) {
            if (! $user->isDirty('movil') || $user->isDirty('movil_verified_at')) {
                return;
            }

            if (self::phoneDigits($user->getOriginal('movil')) === self::phoneDigits($user->movil)) {
                return;
            }

            $user->movil_verified_at = null;
            $user->movil_verification_token = null;
            Cache::forget($user->phoneVerificationCooldownKey());
        });

        // Listen for the created event of the model
        static::created(function ($user) {
            // Remove all roles
            $user->syncRoles([]);
            // Assign the default role
            $user->assignRole(config('wave.default_user_role', 'registered'));
        });
    }

    /**
     * Si el móvil fue verificado con el link enviado por WhatsApp.
     */
    public function hasVerifiedPhone(): bool
    {
        return ! empty($this->movil) && $this->movil_verified_at !== null;
    }

    /**
     * Envía por WhatsApp el link de verificación del móvil (genera el token si no existe).
     */
    public function sendPhoneVerification(): void
    {
        if (empty($this->movil_verification_token)) {
            $this->movil_verification_token = Str::random(64);
            $this->saveQuietly();
        }

        $this->notify(new \App\Notifications\PhoneVerificationNotification);

        $cooldownMinutes = (int) config('whatsapp.verification_resend_cooldown_minutes');

        if ($cooldownMinutes > 0) {
            Cache::put($this->phoneVerificationCooldownKey(), now()->addMinutes($cooldownMinutes)->timestamp, now()->addMinutes($cooldownMinutes));
        }
    }

    /**
     * Minutos que faltan para poder pedir otro link de verificación (0 si ya se puede).
     */
    public function phoneVerificationCooldownMinutes(): int
    {
        $availableAt = (int) Cache::get($this->phoneVerificationCooldownKey(), 0);
        $seconds = $availableAt - now()->timestamp;

        return $seconds > 0 ? (int) ceil($seconds / 60) : 0;
    }

    private function phoneVerificationCooldownKey(): string
    {
        return 'phone-verification-sent:' . $this->id;
    }

    private static function phoneDigits(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone);
    }

    /**
     * Get the property listings for the user.
     */
    public function propertyListings()
    {
        return $this->hasMany(\App\Models\PropertyListing::class);
    }

    public function profileSetting(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(UserProfileSetting::class);
    }

    public function profileServices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(UserProfileService::class)->orderBy('sort_order')->orderBy('id');
    }

    public function profileMembers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(UserProfileMember::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Get the admin notes for the user.
     */
    public function userNotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\UserNote::class)->latest();
    }

    /**
     * Correos enviados a este usuario desde el admin (Comunicaciones → Mensajes).
     */
    public function emailRecipients(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\EmailSendRecipient::class);
    }

    /**
     * Get the property requests for the user.
     */
    public function propertyRequests()
    {
        return $this->hasMany(\App\Models\PropertyRequest::class);
    }

    /**
     * Check if user has accepted terms and conditions.
     */
    public function hasAcceptedTerms(): bool
    {
        return $this->terms_accepted;
    }

    /**
     * Accept terms and conditions.
     */
    public function acceptTerms(): void
    {
        $this->update([
            'terms_accepted' => true,
            'terms_accepted_at' => now(),
        ]);
    }

    /**
     * Send the email verification notification.
     *
     * @return void
     */
    public function sendEmailVerificationNotification()
    {
        $this->notify(new \App\Notifications\VerifyEmail);
    }

    public function preferredLocale()
    {
        return in_array($this->locale, ['es', 'en']) ? $this->locale : config('app.locale', 'es');
    }
}
