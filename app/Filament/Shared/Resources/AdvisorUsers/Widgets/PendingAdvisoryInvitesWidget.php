<?php

namespace App\Filament\Shared\Resources\AdvisorUsers\Widgets;

use App\Filament\Shared\Actions\ResendInviteAction;
use App\Models\Advisory;
use App\Models\AdvisoryInvite;
use App\Models\Municipality;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class PendingAdvisoryInvitesWidget extends TableWidget
{
    #[Locked]
    public ?Advisory $record = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $advisory = $this->invitesAdvisory();

                if (! $advisory) {
                    return AdvisoryInvite::query()->whereRaw('1 = 0');
                }

                $query = AdvisoryInvite::query()->where('advisory_id', $advisory->id);

                // In the municipality panel the list only belongs to an
                // advisory that works for the current municipality.
                $tenant = Filament::getTenant();

                if ($tenant instanceof Municipality) {
                    $query->whereHas('advisory.municipalities', fn (Builder $query): Builder => $query->where('municipalities.id', $tenant->id));
                }

                return $query;
            })
            ->modelLabel(__('admin/resources/advisory.widgets.pending_invites.label'))
            ->pluralModelLabel(__('admin/resources/advisory.widgets.pending_invites.plural_label'))
            ->columns([
                TextColumn::make('email')
                    ->label(__('admin/resources/advisory.widgets.pending_invites.columns.email.label'))
                    ->searchable(),
                TextColumn::make('name')
                    ->label(__('admin/resources/advisory.widgets.pending_invites.columns.name.label'))
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label(__('admin/resources/advisory.widgets.pending_invites.columns.created_at.label'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                //
            ])
            ->recordActions([
                ResendInviteAction::make(),
                DeleteAction::make()
                    ->authorize('delete'),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete'),
            ]);
    }

    /**
     * The advisory the list belongs to: the current tenant in the advisor
     * panel, the advisory the list was opened for elsewhere.
     */
    protected function invitesAdvisory(): ?Advisory
    {
        $tenant = Filament::getTenant();

        if ($tenant instanceof Advisory) {
            return $tenant;
        }

        return $this->record;
    }
}
