<?php

namespace App\Filament\Shared\Actions;

use App\Filament\Shared\Actions\Concerns\RevokesMunicipalityInvites;
use App\Models\MunicipalityInvite;
use Filament\Actions\BulkAction;
use Illuminate\Support\Collection;

class RevokeMunicipalityInvitesBulkAction extends BulkAction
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

        $this->authorizeIndividualRecords('delete');

        $this->action(function (Collection $records): void {
            /** @var Collection<int, MunicipalityInvite> $records */
            $this->revokeInvites($records);
        });

        $this->deselectRecordsAfterCompletion();
    }
}
