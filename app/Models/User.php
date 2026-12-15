<?php

namespace App\Models;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Traits\HasUuid;
use App\Models\Users\AdminUser;
use App\Models\Users\AdvisorUser;
use App\Models\Users\ArchivistUser;
use App\Models\Users\CoordinatorUser;
use App\Models\Users\KoppelingBeheerderUser;
use App\Models\Users\MunicipalityAdminUser;
use App\Models\Users\OrganiserUser;
use App\Models\Users\ReviewerMunicipalityAdminUser;
use App\Models\Users\ReviewerUser;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * @property array<string>|null $app_authentication_recovery_codes
 * @property Role $role
 * @property ?Carbon $anonymised_at
 */
class User extends Authenticatable implements HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuid, LogsActivity, Notifiable, SoftDeletes;

    protected $table = 'users';

    public function getForeignKey()
    {
        return 'user_id';
    }

    public function getMorphClass()
    {
        return User::class;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'name',
        'email',
        'email_verified_at',
        'phone',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'role',
        'password',
        'remember_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'openzaak_jwt',
        'openzaak_jwt_valid_till',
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
            'anonymised_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'openzaak_jwt' => 'encrypted',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->logExcept(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes', 'openzaak_jwt', 'openzaak_jwt_valid_till']);
    }

    public function unreadMessages()
    {
        return $this->belongsToMany(Message::class, 'unread_messages');
    }

    public function notificationPreferences()
    {
        return $this->hasMany(NotificationPreference::class);
    }

    /** @return BelongsToMany<Municipality, $this> */
    public function municipalities(): BelongsToMany
    {
        return $this->belongsToMany(Municipality::class, 'municipality_user')
            ->withPivot('archive_role');
    }

    /**
     * The archive right this user holds in the given municipality, if any.
     *
     * Archive rights live on the municipality_user pivot, next to the role, so
     * they are read from the (cached) municipalities relation.
     */
    public function archiveRoleIn(int $municipalityId): ?ArchiveRole
    {
        $municipality = $this->municipalities->firstWhere('id', $municipalityId);

        return $municipality instanceof Municipality ? self::pivotArchiveRole($municipality) : null;
    }

    /**
     * Whether this user holds an archive right: the given one, or any when no
     * right is given. Scoped to one municipality when an id is given, otherwise
     * a right in any of the user's municipalities counts.
     */
    public function hasArchiveRole(?ArchiveRole $archiveRole = null, ?int $municipalityId = null): bool
    {
        $municipalities = $municipalityId === null
            ? $this->municipalities
            : $this->municipalities->where('id', $municipalityId);

        return $municipalities->contains(function (Municipality $municipality) use ($archiveRole): bool {
            $held = self::pivotArchiveRole($municipality);

            return $held !== null && ($archiveRole === null || $held === $archiveRole);
        });
    }

    /**
     * The archive right on the municipality_user pivot a municipality was
     * loaded with through the municipalities relation.
     */
    private static function pivotArchiveRole(Municipality $municipality): ?ArchiveRole
    {
        if (! $municipality->relationLoaded('pivot')) {
            return null;
        }

        $pivot = $municipality->getRelation('pivot');
        $value = $pivot instanceof Model ? $pivot->getAttribute('archive_role') : null;

        return is_string($value) ? ArchiveRole::tryFrom($value) : null;
    }

    /**
     * The roles an existing account may have to take on a role through a
     * municipality invite: the roles the municipality panel itself hands out.
     */
    public const MUNICIPALITY_INVITE_ROLES = [
        Role::Reviewer,
        Role::Coordinator,
        Role::MunicipalityAdmin,
        Role::ReviewerMunicipalityAdmin,
    ];

    /**
     * Why this existing account cannot take on the invited role in the given
     * municipalities, or null when it can. The role holds for all of the
     * account's municipalities, so an account that also belongs to a
     * municipality outside the invite would change role there too. An
     * invite for the role the account already has only adds the link.
     *
     * @param  array<int, int>  $municipalityIds
     */
    public function refusalForMunicipalityRoleInvite(Role $invitedRole, array $municipalityIds): ?string
    {
        if ($this->trashed()) {
            return 'deleted_account';
        }

        // The same role only adds municipalities and changes nothing
        // elsewhere, as it did before roles were set through an invite. This
        // also covers a koppeling beheerder invited as one again.
        if ($invitedRole === $this->role) {
            return null;
        }

        if (! in_array($this->role, self::MUNICIPALITY_INVITE_ROLES, true)) {
            return 'role_not_allowed';
        }

        // A koppeling beheerder cannot hold an archive right and has a
        // different job; that takes a separate account.
        if ($invitedRole === Role::KoppelingBeheerder) {
            return 'koppeling_beheerder';
        }

        $ownMunicipalityIds = $this->municipalities()->pluck('municipalities.id')->map(fn ($id): int => (int) $id)->all();

        if (array_diff($ownMunicipalityIds, array_map('intval', $municipalityIds)) !== []) {
            return 'other_municipality';
        }

        return null;
    }

    /**
     * Record a change of the archive right in the activity log. The right
     * lives on the pivot, which the model's own activity logging does not
     * see, and it unlocks irreversible destruction, so every grant, switch and
     * revoke is recorded: who, for whom, where, and from what to what. The
     * causer defaults to the logged in user.
     */
    public function recordArchiveRoleChange(int $municipalityId, ?ArchiveRole $previous, ?ArchiveRole $current, ?User $causer = null): void
    {
        if ($previous === $current) {
            return;
        }

        activity()
            ->performedOn($this)
            ->causedBy($causer ?? auth()->user())
            ->event('archive_role_changed')
            ->withProperties([
                'municipality_id' => $municipalityId,
                'old' => $previous?->value,
                'new' => $current?->value,
            ])
            ->log('Archive right changed.');
    }

    /**
     * Whether this user holds an archive right in the municipality the panel
     * is currently scoped to. Outside a municipality context (no tenant) this
     * is false: a right in some municipality is not a right here, so a caller
     * without a tenant has to check a specific municipality instead.
     */
    public function hasArchiveRoleInCurrentMunicipality(?ArchiveRole $archiveRole = null): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Municipality && $this->hasArchiveRole($archiveRole, $tenant->id);
    }

    /**
     * Always store email in lowercase for consistency
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower($value),
        );
    }

    /**
     * setup name based on first and last name
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: function (string $value, array $attributes) {
                if (! empty($attributes['first_name']) && ! empty($attributes['last_name'])) {
                    return $attributes['first_name'].' '.$attributes['last_name'];
                }

                return $value;
            },
            set: function ($value, $attributes) {
                // set name when first_name and last_name have value
                if (! empty($attributes['first_name']) && ! empty($attributes['last_name'])) {
                    return $attributes['first_name'].' '.$attributes['last_name'];
                }

                return $value;
            }
        );
    }

    /**
     * Returns the model for a specific role
     */
    public static function resolveClassForRole(Role $role): string
    {
        return match ($role) {
            Role::Admin => AdminUser::class,
            Role::MunicipalityAdmin => MunicipalityAdminUser::class,
            Role::ReviewerMunicipalityAdmin => ReviewerMunicipalityAdminUser::class,
            Role::Coordinator => CoordinatorUser::class,
            Role::Reviewer => ReviewerUser::class,
            Role::Advisor => AdvisorUser::class,
            Role::Organiser => OrganiserUser::class,
            Role::KoppelingBeheerder => KoppelingBeheerderUser::class,
            Role::Archivist => ArchivistUser::class,
        };
    }

    public function newFromBuilder($attributes = [], $connection = null)
    {
        $attributes = (array) $attributes;

        // Partial rows, such as those hydrated by pluck() for an attribute
        // with an accessor, do not carry the role; keep the current class then.
        $class = isset($attributes['role'])
            ? self::resolveClassForRole(Role::from($attributes['role']))
            : static::class;

        $model = (new $class)->newInstance([], true);

        $model->setRawAttributes($attributes, true);

        $model->setConnection($connection ?: $this->getConnectionName());

        $model->fireModelEvent('retrieved', false);

        return $model;
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        $this->app_authentication_secret = $secret;
        $this->save();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return ?array<string>
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /**
     * @param  array<string> | null  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        $this->app_authentication_recovery_codes = $codes;
        $this->save();
    }

    /**
     * Get notification channels for a specific notification class
     */
    public function getNotificationChannels(string $notificationClass): array
    {
        $preference = $this->notificationPreferences()
            ->where('notification_class', $notificationClass)
            ->first();

        // Default to both mail and database if no preference is set
        return $preference ? $preference->channels : ['mail', 'database'];
    }
}
