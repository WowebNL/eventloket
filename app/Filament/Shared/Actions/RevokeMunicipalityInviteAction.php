<?php

namespace App\Filament\Shared\Actions;

use App\Filament\Shared\Actions\Concerns\RevokesMunicipalityInvites;
use App\Models\MunicipalityInvite;
use Filament\Actions\Action;

class RevokeMunicipalityInviteAction extends Action
{
    use RevokesMunicipalityInvites;

    public static function getDefaultName(): ?string
    {
        return 'revoke';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRevoke();

        $this->authorize('delete');

        $this->action(function (MunicipalityInvite $record): void {
            $this->revokeInvites([$record]);
        });
    }
}
