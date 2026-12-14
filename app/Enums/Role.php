<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum Role: string implements HasLabel
{
    case Admin = 'admin'; // Platformbeheerder
    case MunicipalityAdmin = 'municipality_admin'; // Gemeentelijk beheerder
    case ReviewerMunicipalityAdmin = 'reviewer_municipality_admin'; // Gemeentelijk beheerder (+behandelaar)
    case Coordinator = 'coordinator'; // Coördinator (+behandelaar)
    case Reviewer = 'reviewer'; // Behandelaar
    case Advisor = 'advisor'; // Adviesdienst medewerker
    case Organiser = 'organiser'; // Organisator
    case KoppelingBeheerder = 'koppeling_beheerder'; // Koppeling beheerder (ZGW-connectie en mapping)
    // Municipality staff that only does archive work. The role grants no
    // archive right by itself: those are held per municipality on the
    // municipality_user pivot (see ArchiveRole), next to any role.
    case Archivist = 'archivist';

    /**
     * Roles that handle zaken on the municipality side.
     *
     * @return self[]
     */
    public static function reviewerRoles(): array
    {
        return [
            self::Reviewer,
            self::ReviewerMunicipalityAdmin,
            self::Coordinator,
        ];
    }

    public function getLabel(): string
    {
        return __("enums/role.{$this->value}.label");
    }
}
