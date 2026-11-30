<?php

use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftStore;
use App\Jobs\Archiving\ZaakDestroyNotificationReceived;
use App\Models\Archiving\ZaakDestructionLog;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use App\Services\Archiving\EventloketDataDestroyer;
use App\ValueObjects\OpenNotification;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\ZgwHttpFake;

/**
 * The local data and the row that records its destruction go together: a
 * failure to write the record leaves the zaak in place and fails visibly, so
 * a retry can finish the job and nothing disappears without evidence.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(fn () => Http::response(['detail' => 'not found'], 404));

    Config::set('openzaak.objectsapi.url', 'https://objects.example.com/');

    $zaaktype = Zaaktype::factory()->create([
        'zgw_zaaktype_url' => ZgwHttpFake::$baseUrl.'/catalogi/api/v1/zaaktypen/1',
    ]);

    $this->zaak = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/z1',
        'data_object_url' => null,
    ]);
});

function failLogInsert(): void
{
    Event::listen('eloquent.creating: '.ZaakDestructionLog::class, function (): never {
        throw new RuntimeException('The destruction log could not be written.');
    });
}

function restoreLogInsert(): void
{
    Event::forget('eloquent.creating: '.ZaakDestructionLog::class);
}

test('a failing log insert keeps the zaak and a second run records it once', function () {
    failLogInsert();

    expect(fn () => app(EventloketDataDestroyer::class)->destroy($this->zaak))
        ->toThrow(RuntimeException::class);

    expect(Zaak::withTrashed()->find($this->zaak->id))->not->toBeNull()
        ->and(ZaakDestructionLog::count())->toBe(0);

    restoreLogInsert();

    app(EventloketDataDestroyer::class)->destroy(Zaak::withTrashed()->findOrFail($this->zaak->id));

    expect(Zaak::withTrashed()->find($this->zaak->id))->toBeNull()
        ->and(ZaakDestructionLog::count())->toBe(1);
});

test('the notification job fails visibly when the log cannot be written', function () {
    failLogInsert();

    $job = new ZaakDestroyNotificationReceived(new OpenNotification(
        actie: 'destroy',
        kanaal: 'zaken',
        resource: 'zaak',
        hoofdObject: (string) $this->zaak->zgw_zaak_url,
        resourceUrl: (string) $this->zaak->zgw_zaak_url,
        aanmaakdatum: now()->toIso8601String(),
        senderConnection: 'main',
    ));

    expect(fn () => $job->handle(app(EventloketDataDestroyer::class)))
        ->toThrow(RuntimeException::class);

    expect(Zaak::withTrashed()->find($this->zaak->id))->not->toBeNull();
});

test('destroying a zaak removes its local application PDF and form attachments', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');

    $organisation = Organisation::factory()->create();
    $dir = "event-form-uploads/{$organisation->uuid}";
    $this->zaak->forceFill([
        'organisation_id' => $organisation->id,
        'form_state_snapshot' => ['values' => [
            'veiligheidsplan' => "{$dir}/plan.pdf",
            'bijlagen1' => ["{$dir}/drawing.pdf", "{$dir}/copied.pdf"],
        ]],
    ])->save();

    // A deelzaak holds a copy of the snapshot and does not keep the files.
    Zaak::factory()->create([
        'zaaktype_id' => $this->zaak->zaaktype_id,
        'organisation_id' => $organisation->id,
        'hoofdzaak_id' => $this->zaak->id,
        'form_state_snapshot' => $this->zaak->form_state_snapshot,
    ]);

    // A concept copied from this zaak still holds one of the files.
    Draft::create([
        'user_id' => User::factory()->create()->id,
        'organisation_id' => $organisation->id,
        'state' => ['values' => ['bijlagen1' => ["{$dir}/copied.pdf"]], 'system' => []],
    ]);

    $disk->put("zaken/{$this->zaak->id}/aanvraagformulier.pdf", 'application');
    $disk->put("{$dir}/plan.pdf", 'plan');
    $disk->put("{$dir}/drawing.pdf", 'drawing');
    $disk->put("{$dir}/copied.pdf", 'copied');
    $disk->put("{$dir}/unrelated.pdf", 'unrelated');
    $disk->put('zaken/other-zaak/aanvraagformulier.pdf', 'other application');

    app(EventloketDataDestroyer::class)->destroy($this->zaak);

    expect(Zaak::withTrashed()->find($this->zaak->id))->toBeNull()
        ->and($disk->exists("zaken/{$this->zaak->id}/aanvraagformulier.pdf"))->toBeFalse()
        ->and($disk->exists("zaken/{$this->zaak->id}"))->toBeFalse()
        ->and($disk->exists("{$dir}/plan.pdf"))->toBeFalse()
        ->and($disk->exists("{$dir}/drawing.pdf"))->toBeFalse()
        ->and($disk->exists("{$dir}/copied.pdf"))->toBeTrue()
        ->and($disk->exists("{$dir}/unrelated.pdf"))->toBeTrue()
        ->and($disk->exists('zaken/other-zaak/aanvraagformulier.pdf'))->toBeTrue();
});

test('a failing log insert keeps the local files along with the zaak', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $disk->put("zaken/{$this->zaak->id}/aanvraagformulier.pdf", 'application');

    failLogInsert();

    expect(fn () => app(EventloketDataDestroyer::class)->destroy($this->zaak))
        ->toThrow(RuntimeException::class);

    restoreLogInsert();

    expect($disk->exists("zaken/{$this->zaak->id}/aanvraagformulier.pdf"))->toBeTrue();
});

test('an attachment a concept still holds survives the destruction and goes when that concept expires', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');

    $organisation = Organisation::factory()->create();
    $path = "event-form-uploads/{$organisation->uuid}/held.pdf";
    $this->zaak->forceFill([
        'organisation_id' => $organisation->id,
        'form_state_snapshot' => ['values' => ['bijlagen1' => [$path]]],
    ])->save();
    $disk->put($path, 'held');

    // A concept copied from the zaak before copies got their own files.
    $draft = Draft::create([
        'user_id' => User::factory()->create()->id,
        'organisation_id' => $organisation->id,
        'state' => ['values' => ['bijlagen1' => [$path]], 'system' => []],
    ]);

    app(EventloketDataDestroyer::class)->destroy($this->zaak);

    expect(Zaak::withTrashed()->find($this->zaak->id))->toBeNull()
        ->and($disk->exists($path))->toBeTrue();

    // The destroyed zaak no longer counts as holding the file.
    Draft::whereKey($draft->id)->update(['updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay()]);
    expect(app(DraftStore::class)->pruneExpired())->toBe(1);

    expect($disk->exists($path))->toBeFalse();
});
