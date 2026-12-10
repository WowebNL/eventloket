<?php

namespace App\Models;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Mail\MunicipalityInviteMail;
use App\Models\Traits\Expirable;
use App\Models\Traits\NormalisesEmail;
use Database\Factories\MunicipalityInviteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Mail;

class MunicipalityInvite extends Model
{
    /** @use HasFactory<MunicipalityInviteFactory> */
    use Expirable, HasFactory, NormalisesEmail;

    protected $fillable = [
        'name',
        'email',
        'role',
        'archive_role',
        'token',
    ];

    protected $hidden = [
        'token',
    ];

    public function municipalities(): BelongsToMany
    {
        return $this->belongsToMany(Municipality::class);
    }

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'archive_role' => ArchiveRole::class,
        ];
    }

    /**
     * What the invite is for, as shown to the invitee: the archive right when
     * it grants one (the role is then only what a new account starts with),
     * the role otherwise.
     */
    public function getInvitedAsLabel(): string
    {
        /** @var ArchiveRole|null $archiveRole */
        $archiveRole = $this->archive_role;

        if ($archiveRole !== null) {
            return $archiveRole->getLabel();
        }

        /** @var Role $role */
        $role = $this->role;

        return $role->getLabel();
    }

    /**
     * Withdraw the invite for one municipality. An invite can be linked to
     * several municipalities; the others keep it, and it is only deleted
     * once no municipality is left.
     */
    public function revokeFor(int $municipalityId): void
    {
        $this->municipalities()->detach($municipalityId);

        if (! $this->municipalities()->exists()) {
            $this->delete();
        }
    }

    /**
     * Send the invite again, with a fresh expiry period. The accept page and
     * the cleanup of expired invites both count from created_at, so a link
     * sent near the end of the period would otherwise expire right away.
     */
    public function resend(): void
    {
        $this->created_at = now();
        $this->save();

        Mail::to($this->email)->send(new MunicipalityInviteMail($this));
    }

    /**
     * Why the account behind this email address cannot take on the role
     * through a municipality invite, or null when there is no account or
     * it can (see User::refusalForMunicipalityRoleInvite()).
     *
     * @param  array<int, int>  $municipalityIds
     */
    public static function refusalForExistingAccount(string $email, Role $role, array $municipalityIds): ?string
    {
        $user = User::withTrashed()->where('email', strtolower($email))->first();

        return $user?->refusalForMunicipalityRoleInvite($role, $municipalityIds);
    }
}
