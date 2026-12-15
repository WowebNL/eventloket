<?php

declare(strict_types=1);

use App\Actions\FinishZaak;
use App\Enums\FinishZaakFailure;
use App\Enums\FinishZaakKind;
use App\Enums\Role;
use App\Jobs\Zaak\AddResultaatZGW;
use App\Models\Municipality;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Users\MunicipalityUser;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Notifications\ZaakOutcome;
use App\Services\Zgw\ZaakResync;
use App\ValueObjects\FinishZaakObject;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Fakes\ClosingZaaksysteem;
use Tests\Fakes\ZgwHttpFake;

/**
 * The chain that closes a zaak runs on the queue, so the page only says it
 * started. Its last step tells the user it is done; when a step fails for
 * good, the zaak is read again and the user is told where it stands.
 */
beforeEach(function () {
    Config::set('openzaak.url', ZgwHttpFake::$baseUrl.'/');

    $municipality = Municipality::factory()->create();
    $zaaktype = Zaaktype::factory()->create([
        'municipality_id' => $municipality->id,
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $this->zaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => Organisation::factory()->create()->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/1',
    ]);

    // The finish action marks the zaak as being processed before the chain runs.
    $this->zaak->reference_data = new ZaakReferenceData(...array_merge($this->zaak->reference_data->toArray(), ['resultaat' => ZaakResync::PLACEHOLDER])); // @phpstan-ignore assign.propertyReadOnly
    $this->zaak->save();

    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->user = MunicipalityUser::query()->findOrFail($reviewer->id);

    $this->zgw = ClosingZaaksysteem::state();
    ClosingZaaksysteem::fake($this->zgw);

    Notification::fake();
});

function chainFinishObject(Zaak $zaak, MunicipalityUser $user): FinishZaakObject
{
    return new FinishZaakObject(
        zaak: $zaak,
        user: $user,
        resultaattype: ClosingZaaksysteem::REQUESTED_TYPE,
        message_title: 'Afgerond',
        message_content: 'De aanvraag is afgerond.',
        besluittype: null,
        datum_besluit: null,
    );
}

function sentOutcome(User $user): ?ZaakOutcome
{
    return Notification::sent($user, ZaakOutcome::class)->last();
}

it('tells the user who finished the zaak that it is done after the last step', function () {
    FinishZaak::dispatch($this->zaak, $this->user, FinishZaakKind::Finish, [
        new AddResultaatZGW(chainFinishObject($this->zaak, $this->user)),
    ]);

    $outcome = sentOutcome($this->user);
    expect($outcome)->not->toBeNull()
        ->and($outcome->status)->toBe(ZaakOutcome::SUCCESS)
        ->and($outcome->title)->toBe(__('shared/finish-zaak.finish.succeeded.title', ['zaak' => $this->zaak->public_id]));
});

it('reads the zaak again and tells the user when a step fails for good', function () {
    $this->zgw->resultaatPost = Http::response(['detail' => 'unavailable'], 503);

    expect(fn () => FinishZaak::dispatch($this->zaak, $this->user, FinishZaakKind::Finish, [
        new AddResultaatZGW(chainFinishObject($this->zaak, $this->user)),
    ]))->toThrow(Exception::class);

    $outcome = sentOutcome($this->user);
    expect($outcome)->not->toBeNull()
        ->and($outcome->status)->toBe(ZaakOutcome::DANGER)
        ->and($outcome->body)->toBe(__('shared/finish-zaak.finish.failed.reopened'))
        // The zaak is still open in the zaaksysteem, so it is open here again
        // and can be finished once more.
        ->and($this->zaak->fresh()->isClosed())->toBeFalse();
});

describe('after a failed chain', function () {
    it('opens the zaak again when the zaaksysteem has not closed it', function () {
        expect(FinishZaak::failed($this->zaak->id, $this->user->id, FinishZaakKind::Withdraw))->toBe(FinishZaakFailure::Reopened)
            ->and($this->zaak->fresh()->reference_data->resultaat)->toBeNull()
            ->and(sentOutcome($this->user)->body)->toBe(__('shared/finish-zaak.withdraw.failed.reopened'));
    });

    it('says the zaak is closed when the zaaksysteem closed it and a later step failed', function () {
        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;
        $this->zgw->einddatum = '2026-12-14';
        $this->zgw->statustype = ClosingZaaksysteem::EIND_STATUSTYPE;

        expect(FinishZaak::failed($this->zaak->id, $this->user->id, FinishZaakKind::Finish))->toBe(FinishZaakFailure::Closed)
            ->and($this->zaak->fresh()->reference_data->resultaat)->toBe('Verleend');
    });

    it('says the zaak is half closed when it has a resultaat but no final status', function () {
        $this->zgw->resultaattype = ClosingZaaksysteem::REQUESTED_TYPE;

        expect(FinishZaak::failed($this->zaak->id, $this->user->id, FinishZaakKind::Finish))->toBe(FinishZaakFailure::HalfClosed)
            ->and(sentOutcome($this->user)->body)->toBe(__('shared/finish-zaak.finish.failed.half_closed'));
    });

    it('keeps the placeholder and says so when the zaak cannot be read again', function () {
        $this->zgw->zaakReadFails = true;

        expect(FinishZaak::failed($this->zaak->id, $this->user->id, FinishZaakKind::Finish))->toBe(FinishZaakFailure::Unread)
            ->and($this->zaak->fresh()->reference_data->resultaat)->toBe(ZaakResync::PLACEHOLDER);
    });

    it('does not throw when reading the zaak again throws', function () {
        app()->instance(ZaakResync::class, new class extends ZaakResync
        {
            public function run(Zaak $zaak, bool $dryRun = false, bool $notifyStatusChange = false, bool $withCounts = false): never
            {
                throw new RuntimeException('lock store unavailable');
            }
        });

        expect(FinishZaak::failed($this->zaak->id, $this->user->id, FinishZaakKind::Finish))->toBe(FinishZaakFailure::Unread)
            ->and(sentOutcome($this->user)->status)->toBe(ZaakOutcome::DANGER);
    });
});
