<?php

declare(strict_types=1);

use App\Enums\DocumentVertrouwelijkheden;
use App\Enums\OrganisationRole;
use App\Enums\Role;
use App\Jobs\Zaak\UploadDocumentsJob;
use App\Livewire\Zaken\ZaakDocumentsTable;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Notifications\ZaakOutcome;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\ClosingZaaksysteem;
use Tests\Fakes\ZgwHttpFake;

use function Pest\Livewire\livewire;

/**
 * A zaak can be closed in its zaaksysteem while the local copy still shows it
 * open, for instance when a notification did not arrive. Documents for such a
 * zaak are not sent: the zaaksysteem would refuse the link and leave the
 * document behind without a zaak.
 */
beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');
    Storage::fake('local');

    $municipality = Municipality::factory()->create();
    $this->organisation = Organisation::factory()->create(['type' => 'business']);
    $this->organiser = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation->users()->attach($this->organiser, ['role' => OrganisationRole::Admin->value]);

    $this->zaak = Zaak::factory()->create([
        'organisation_id' => $this->organisation->id,
        'zaaktype_id' => Zaaktype::factory()->create([
            'municipality_id' => $municipality->id,
            'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
        ])->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    $this->zgw = ClosingZaaksysteem::state();
});

function uploadJobFor(Zaak $zaak, User $user): UploadDocumentsJob
{
    Storage::put('documents/late.pdf', '%PDF-1.4 late');

    return new UploadDocumentsJob(
        zaak: $zaak,
        files: [[
            'path' => 'documents/late.pdf',
            'titel' => 'Draaiboek',
            'original_name' => 'late.pdf',
            'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1',
        ]],
        vertrouwelijkheidaanduiding: DocumentVertrouwelijkheden::Zaakvertrouwelijk->value,
        userId: $user->id,
    );
}

function documentCreatesTo(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/documenten/api/v1/enkelvoudiginformatieobjecten'))->count();
}

describe('the upload job', function () {
    it('sends nothing for a zaak the zaaksysteem closed, and tells the uploader', function () {
        Notification::fake();
        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;
        $this->zgw->einddatum = '2026-12-14';
        $this->zgw->statustype = ClosingZaaksysteem::EIND_STATUSTYPE;
        ClosingZaaksysteem::fake($this->zgw);

        uploadJobFor($this->zaak, $this->organiser)->handle();

        expect(documentCreatesTo())->toBe(0);
        Storage::assertMissing('documents/late.pdf');
        // Read again, so the zaak shows as closed here too.
        expect($this->zaak->fresh()->isClosed())->toBeTrue();
        Notification::assertSentTo($this->organiser, ZaakOutcome::class, fn (ZaakOutcome $outcome): bool => $outcome->status === ZaakOutcome::WARNING
            && $outcome->body === trans_choice('shared/upload-documents.closed_in_zaaksysteem.body', 1, ['count' => 1]));
    });
});

describe('the upload action', function () {
    // The component reads the zaak again on every request, and the upload
    // policy refuses a closed zaak, so a form opened on an open zaak cannot
    // queue anything once the zaak is closed.
    it('queues nothing for a zaak that was closed after the form was opened', function () {
        Queue::fake();
        ClosingZaaksysteem::fake($this->zgw);
        Cache::forever("zaak.{$this->zaak->id}.documenten", collect());
        $this->actingAs($this->organiser);

        $table = livewire(ZaakDocumentsTable::class, ['zaak' => $this->zaak])
            ->mountTableAction('upload');

        $this->zaak->reference_data = new ZaakReferenceData(...array_merge($this->zaak->reference_data->toArray(), ['resultaat' => 'Verleend'])); // @phpstan-ignore assign.propertyReadOnly
        $this->zaak->save();

        $table->fillForm([
            'files' => [UploadedFile::fake()->createWithContent('late.pdf', '%PDF-1.4 late')],
            'document_metadata' => [
                ['_temp_path' => '/tmp/php1', 'titel' => 'Draaiboek', 'informatieobjecttype' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/informatieobjecttypen/1'],
            ],
        ])
            ->callMountedAction();

        Queue::assertNotPushed(UploadDocumentsJob::class);
    });
});
