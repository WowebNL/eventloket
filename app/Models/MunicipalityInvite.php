<?php

namespace App\Models;

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Traits\Expirable;
use App\Models\Traits\NormalisesEmail;
use Database\Factories\MunicipalityInviteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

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
}
