<?php

namespace App\Models\Users;

use App\Enums\Role;
use App\Models\Traits\ScopesByRole;

class ArchivistUser extends MunicipalityUser
{
    use ScopesByRole;

    public static function getRole(): Role
    {
        return Role::Archivist;
    }
}
