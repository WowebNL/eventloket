<?php

namespace App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages;

use App\Enums\ArchiveRole;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource;
use App\Models\Municipality;
use App\Models\Users\MunicipalityUser;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditArchiveUser extends EditRecord
{
    protected static string $resource = ArchiveUserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ArchiveUserResource::revokeArchiveRoleAction()
                ->successRedirectUrl(fn (): string => ArchiveUserResource::getUrl('index')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var MunicipalityUser $record */
        $record = $this->getRecord();

        $data['archive_role'] = $record->archiveRoleIn($this->municipality()->id)?->value;

        return $data;
    }

    /**
     * The archive right is stored on the municipality_user pivot, not on the
     * user, so it is taken out of the data and written there. The user's role
     * is never part of this form.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $archiveRole = ArchiveRole::tryFrom((string) ($data['archive_role'] ?? ''));
        unset($data['archive_role']);

        $record->update($data);

        if ($record instanceof MunicipalityUser && $archiveRole !== null) {
            $record->setArchiveRoleIn($this->municipality()->id, $archiveRole);
        }

        return $record;
    }

    private function municipality(): Municipality
    {
        /** @var Municipality $tenant */
        $tenant = Filament::getTenant();

        return $tenant;
    }
}
