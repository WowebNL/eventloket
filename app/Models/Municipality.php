<?php

namespace App\Models;

use App\Casts\AsGeoJson;
use App\Enums\MunicipalityVariableType;
use App\Enums\Role;
use App\Enums\ZaaktypeRole;
use App\EventForm\Submit\ResolveZaaktype;
use App\Models\Contracts\HasGeometry;
use App\Models\Users\CoordinatorUser;
use App\Models\Users\MunicipalityAdminUser;
use App\Models\Users\MunicipalityUser;
use App\Models\Users\ReviewerMunicipalityAdminUser;
use App\Models\Users\ReviewerUser;
use App\Observers\MunicipalityObserver;
use App\Services\Zgw\ZaaktypeConnectionFallback;
use App\Services\Zgw\ZgwConnectionResolver;
use Brick\Geo\Geometry;
use Database\Factories\MunicipalityFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ObservedBy(MunicipalityObserver::class)]
class Municipality extends Model implements HasGeometry
{
    /** @use HasFactory<MunicipalityFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'brk_identification',
        'brk_uuid',
        'geometry',
        'use_new_report_questions',
    ];

    protected $hidden = [
        'geometry',
    ];

    public function getGeometry($field = 'geometry'): ?Geometry
    {
        return $this->getAttribute($field);
    }

    protected function casts(): array
    {
        return [
            'geometry' => AsGeoJson::class,
            'use_new_report_questions' => 'boolean',
        ];
    }

    public function reviewerUsers()
    {
        return $this->belongsToMany(ReviewerUser::class, 'municipality_user');
    }

    public function coordinatorUsers(): BelongsToMany
    {
        return $this->belongsToMany(CoordinatorUser::class, 'municipality_user');
    }

    public function allCoordinatorUsers(): BelongsToMany
    {
        return $this->municipalityUsers()->coordinators();
    }

    public function municipalityAdminUsers()
    {
        return $this->belongsToMany(MunicipalityAdminUser::class, 'municipality_user');
    }

    /**
     * Gemeentelijk beheerders and koppelingbeheerders together, used by the admin
     * panel's "Gemeentelijke beheerders" tab so both roles are managed in one place.
     *
     * @return BelongsToMany<MunicipalityUser, $this>
     */
    public function municipalityBeheerderUsers(): BelongsToMany
    {
        return $this->belongsToMany(MunicipalityUser::class, 'municipality_user')
            ->whereIn('role', [Role::MunicipalityAdmin->value, Role::KoppelingBeheerder->value]);
    }

    public function reviewerMunicipalityAdminUsers()
    {
        return $this->belongsToMany(ReviewerMunicipalityAdminUser::class, 'municipality_user');
    }

    public function municipalityUsers()
    {
        return $this->belongsToMany(MunicipalityUser::class, 'municipality_user');
    }

    public function allReviewerUsers(): BelongsToMany
    {
        return $this->municipalityUsers()->reviewers();
    }

    public function allAdminUsers()
    {
        return $this->municipalityUsers()->admins();
    }

    public function locations()
    {
        return $this->hasMany(Location::class);
    }

    /**
     * The ZGW connection name to use for calls about this municipality.
     */
    public function zgwConnectionName(): string
    {
        return app(ZgwConnectionResolver::class)->for($this);
    }

    /**
     * Whether Eventloket is the one that destroys this municipality's zaakdata.
     *
     * True for every municipality on our own OpenZaak. A municipality that runs
     * its own ZGW instance is the zorgdrager there and destroys in that system,
     * so the archive module does not act for it — unless some of its zaaktypen
     * fall back to main (an uncoupled role, or a connection that is not
     * activated), because the zaken created on those do live with us.
     *
     * Resolved through {@see Zaaktype::zgwConnectionName()} rather than the
     * `connection` column, so a deactivated connection is accounted for. The
     * resolver memoises per municipality, so the loop costs one resolution.
     */
    public function archivesInEventloket(): bool
    {
        if ($this->zgwConnectionName() === ZgwConnectionResolver::DEFAULT_CONNECTION) {
            return true;
        }

        return $this->zaaktypen->contains(
            fn (Zaaktype $zaaktype): bool => $zaaktype->zgwConnectionName() === ZgwConnectionResolver::DEFAULT_CONNECTION
        );
    }

    /**
     * The municipality's own ZGW connection, when configured. Its absence means
     * the municipality falls back to the global "main" connection.
     *
     * @return HasOne<MunicipalityZgwConnection, $this>
     */
    public function zgwConnection(): HasOne
    {
        return $this->hasOne(MunicipalityZgwConnection::class);
    }

    public function variables()
    {
        return $this->hasMany(MunicipalityVariable::class);
    }

    public function defaultAdviceQuestions()
    {
        return $this->hasMany(DefaultAdviceQuestion::class);
    }

    /** @return HasMany<MunicipalityVariable, $this> */
    public function oldReportQuestions(): HasMany
    {
        return $this->variables()->where('type', MunicipalityVariableType::ReportQuestion);
    }

    /** @return HasMany<ReportQuestion, $this> */
    public function reportQuestions(): HasMany
    {
        return $this->hasMany(ReportQuestion::class);
    }

    /** @return HasMany<MunicipalityFormQuestion, $this> */
    public function formQuestions(): HasMany
    {
        return $this->hasMany(MunicipalityFormQuestion::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('archive_role');
    }

    /** @return HasMany<Zaaktype, $this> */
    public function zaaktypen(): HasMany
    {
        return $this->hasMany(Zaaktype::class);
    }

    public function doorkomstZaaktype(): BelongsTo
    {
        return $this->belongsTo(Zaaktype::class, 'doorkomst_zaaktype_id');
    }

    /**
     * The active doorkomst zaaktype to use when creating route-passage deelzaken
     * for this municipality, or null when none is configured.
     *
     * Resolution order, mirroring {@see ResolveZaaktype}:
     *   1. the per-municipality blueprint mapping for the Doorkomst role;
     *   2. the explicit role column on a zaaktype of this municipality;
     *   3. the legacy doorkomst_zaaktype_id FK.
     *
     * Own-instance municipalities are skipped by SyncZaaktypen's name-link (which
     * sets doorkomst_zaaktype_id), so the blueprint/role steps are what give them
     * a doorkomst zaaktype.
     *
     * The row that comes out of those steps is then put through the same
     * connection fallback the aanvraag path uses ({@see ZaaktypeConnectionFallback}).
     * Without it this resolution mirrored only the lookup and not the fallback, so
     * a municipality whose own connection cannot be used got a deelzaak on main
     * carrying a zaaktype url of its own catalogus, which main does not host.
     */
    public function resolveDoorkomstZaaktype(): ?Zaaktype
    {
        $zaaktype = $this->findDoorkomstZaaktype();

        if ($zaaktype === null) {
            return null;
        }

        return app(ZaaktypeConnectionFallback::class)->follow($this, ZaaktypeRole::Doorkomst, $zaaktype);
    }

    /**
     * The configured doorkomst zaaktype row for this municipality, before the
     * connection fallback is applied.
     */
    private function findDoorkomstZaaktype(): ?Zaaktype
    {
        $mapping = MunicipalityZaaktypeMapping::forMunicipalityRole($this, ZaaktypeRole::Doorkomst);

        if ($mapping && $mapping->zaaktype_identificatie) {
            $byMapping = Zaaktype::query()
                ->where('municipality_id', $this->id)
                ->where('is_active', true)
                ->where('identificatie', $mapping->zaaktype_identificatie)
                ->first();

            if ($byMapping) {
                return $byMapping;
            }
        }

        // Own connection first. A main row linked to this municipality is an
        // (active or historical) fallback, so once the own row is usable again it
        // has to win deterministically -- the same ordering ResolveZaaktype applies
        // for the aanvraag roles.
        $byRole = Zaaktype::query()
            ->where('municipality_id', $this->id)
            ->where('is_active', true)
            ->where('role', ZaaktypeRole::Doorkomst->value)
            ->orderByRaw("case when connection = 'main' then 1 else 0 end")
            ->first();

        if ($byRole) {
            return $byRole;
        }

        /** @var Zaaktype|null $legacy */
        $legacy = $this->doorkomstZaaktype;

        return $legacy && $legacy->is_active ? $legacy : null;
    }

    /** @return HasMany<MunicipalityZaaktypeMapping, $this> */
    public function zaaktypeMappings(): HasMany
    {
        return $this->hasMany(MunicipalityZaaktypeMapping::class);
    }

    public function advisories()
    {
        return $this->belongsToMany(Advisory::class);
    }
}
