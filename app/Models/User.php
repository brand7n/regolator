<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Exception;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property int|null $current_team_id
 * @property string|null $profile_photo_path
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property string|null $kennel
 * @property string|null $nerd_name
 * @property string|null $shirt_size
 * @property string|null $short_bus
 * @property string|null $comment
 * @property int|null $invited_by_id
 * @property string|null $phone
 * @property int|null $strava_athlete_id
 * @property string|null $strava_access_token
 * @property string|null $strava_refresh_token
 * @property Carbon|null $strava_expires_at
 * @property-read Collection<int, Activity> $activities
 * @property-read int|null $activities_count
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read Collection<int, Order> $orders
 * @property-read int|null $orders_count
 * @property-read string $profile_photo_url
 *
 * @method static Builder<static>|User newModelQuery()
 * @method static Builder<static>|User newQuery()
 * @method static Builder<static>|User query()
 * @method static Builder<static>|User whereComment($value)
 * @method static Builder<static>|User whereCreatedAt($value)
 * @method static Builder<static>|User whereCurrentTeamId($value)
 * @method static Builder<static>|User whereEmail($value)
 * @method static Builder<static>|User whereEmailVerifiedAt($value)
 * @method static Builder<static>|User whereId($value)
 * @method static Builder<static>|User whereInvitedById($value)
 * @method static Builder<static>|User whereKennel($value)
 * @method static Builder<static>|User whereName($value)
 * @method static Builder<static>|User whereNerdName($value)
 * @method static Builder<static>|User wherePassword($value)
 * @method static Builder<static>|User wherePhone($value)
 * @method static Builder<static>|User whereProfilePhotoPath($value)
 * @method static Builder<static>|User whereRememberToken($value)
 * @method static Builder<static>|User whereShirtSize($value)
 * @method static Builder<static>|User whereShortBus($value)
 * @method static Builder<static>|User whereTwoFactorRecoveryCodes($value)
 * @method static Builder<static>|User whereTwoFactorSecret($value)
 * @method static Builder<static>|User whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class User extends Authenticatable implements FilamentUser, PasskeyUser
{
    // use HasApiTokens;
    // use HasFactory;
    use HasProfilePhoto;

    // use TwoFactorAuthenticatable;
    use LogsActivity;
    use Notifiable;
    use PasskeyAuthenticatable;
    use SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontLogIfAttributesChangedOnly(['remember_token', 'email_verified_at', 'updated_at'])
            ->setDescriptionForEvent(function (string $eventName): string {
                return "user {$eventName}: {$this->name}";
            });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'kennel',
        'nerd_name',
        'shirt_size',
        'short_bus',
        'comment',
        'is_admin',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'strava_access_token',
        'strava_refresh_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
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
            'strava_athlete_id' => 'integer',
            'strava_access_token' => 'encrypted',
            'strava_refresh_token' => 'encrypted',
            'strava_expires_at' => 'datetime',
        ];
    }

    /** Whether this user has lent us Strava access we can still use. */
    public function stravaConnected(): bool
    {
        return filled($this->strava_access_token) && filled($this->strava_refresh_token);
    }

    public function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = strtolower($value);
    }

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'shirt_size' => 'MD',
        'short_bus' => 'N',
    ];

    // fake attribute since it's not in the database anymore
    public ?Carbon $rego_paid_at = null;

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function getQuickLogin(?Carbon $expiresAt = null): string
    {
        $data = [
            'hash' => $this->password,
            'id' => $this->id,
        ];
        if ($expiresAt) {
            $data['expires'] = $expiresAt->toIso8601String();
        }
        $user_data = json_encode($data);

        return Crypt::encryptString($user_data);
    }

    /**
     * @return array{user: User, expires_at: string|null}|null
     */
    public static function fromQuickLogin(string $quick_login): ?array
    {
        try {
            $user_data = json_decode(Crypt::decryptString($quick_login), true);
            $expiresAt = $user_data['expires'] ?? null;

            if ($expiresAt && Carbon::parse($expiresAt)->isPast()) {
                Log::warning('quick login expired', $user_data);

                return null;
            }
            $user = User::where('id', $user_data['id'])->first();
            if ($user && $user->password === $user_data['hash']) {
                return ['user' => $user, 'expires_at' => $expiresAt];
            }
        } catch (Exception $e) {
            Log::error('error processing quick login: '.$e->getMessage());
        }

        return null;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_admin;
    }
}
