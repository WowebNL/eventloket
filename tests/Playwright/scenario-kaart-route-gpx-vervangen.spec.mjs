import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap } from './helpers/form-invullen.mjs';
import { schrijfRealistischeGpx, schrijfGpxMetSegmenten } from './helpers/gpx-fixture.mjs';
import { volgLivewire, livewireRustig } from './helpers/livewire.mjs';

/**
 * Regression: choosing a second GPX file while the first one was still in the
 * field made the second file disappear without a word. The first file stayed
 * in the field and its route stayed on the map.
 *
 * A new file now replaces the previous one: only the new file is left in the
 * field, and its route replaces the previous route on the map, also after the
 * draft is opened again. Both a route below and one above the point cap of the
 * map (the latter is kept out of the Livewire snapshot) are covered.
 *
 * The routes are generated per test (see helpers/gpx-fixture.mjs) and the
 * background tiles are answered locally, so no external service is involved.
 */

function instrumenteer(page) {
    const meting = { statussen: [], fouten: [] };
    page.on('pageerror', (error) => meting.fouten.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (/Alpine Expression Error/i.test(message.text())) {
            meting.fouten.push(`console.${message.type()}: ${message.text().split('\n')[0]}`);
        }
    });
    page.on('response', (response) => {
        if (response.url().includes('/livewire')) {
            meting.statussen.push(response.status());
        }
    });

    return meting;
}

async function wachtOpKaart(page) {
    const kaart = page.locator('[x-ref="map"]').first();
    await expect(kaart).toHaveClass(/leaflet-container/, { timeout: 30_000 });
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 30_000 }).toBe(true);
    await kaart.scrollIntoViewIfNeeded();

    return kaart;
}

async function naarRouteKaart(page, naam) {
    await page.route(/^https:\/\/[^/]*pdok\.nl\//, (route) => route.fulfill({ status: 204, body: '' }));
    await verseStart(page);
    for (const [veld, waarde] of [['watIsUwVoornaam', 'Test'], ['watIsUwAchternaam', 'Organiser'], ['watIsUwTelefoonnummer', '0612345678']]) {
        const input = page.locator(endsWithSelector('input', `data.${veld}`)).first();
        if (await input.count() > 0 && (await input.inputValue()) === '') {
            await input.fill(waarde);
        }
    }
    await stap1Contactgegevens(page);
    await stap2HetEvenement(page, { naam });
    expect(await huidigeStap(page)).toMatch(/Locatie/i);
    await page.getByRole('checkbox', { name: /Op een route/i }).check();

    return wachtOpKaart(page);
}

/** Number of positions per shape the map has drawn. */
async function vormenOpKaart(kaart) {
    return kaart.evaluate((el) => el.__featureGroup.toGeoJSON().features.map((feature) => feature.geometry.coordinates.length));
}

function gpxVeld(page) {
    return page.locator('[data-field-wrapper]', { hasText: 'GPX bestand van de route' }).first();
}

/** Names of the files the upload field shows. */
async function bestandenInVeld(page) {
    return gpxVeld(page).locator('.filepond--item .filepond--file-info-main').allTextContents();
}

/** Number of files in the state of the upload field. */
async function bestandenInState(page) {
    return gpxVeld(page).evaluate((veld) => {
        const root = veld.closest('[wire\\:id]');
        const state = window.Livewire.find(root.getAttribute('wire:id')).get('data.gpxBestandVanDeRoute');

        return state ? Object.keys(state).length : 0;
    });
}

/** Wait until every Livewire request so far is answered. */
async function rustig(page) {
    await livewireRustig(page);
}

for (const [eerste, tweede] of [[300, 400], [300, 5000]]) {
    test(`map: a second GPX file of ${tweede} positions replaces the first without removing it`, { tag: '@smoke' }, async ({ page }, testInfo) => {
        // Takes about 20 seconds; the limit keeps a failing run from using up
        // the time of the whole job, retries included.
        test.setTimeout(50_000);
        const meting = instrumenteer(page);
        volgLivewire(page);
        let kaart = await naarRouteKaart(page, `Route vervangen ${tweede}`);
        const invoer = gpxVeld(page).locator('input[type=file]').first();

        await invoer.setInputFiles(schrijfRealistischeGpx(testInfo, eerste, 1));
        await expect.poll(() => vormenOpKaart(kaart), { timeout: 20_000 }).toEqual([eerste]);
        await rustig(page);

        // The second file goes straight onto the field; the first is not
        // removed beforehand.
        const bestandB = schrijfRealistischeGpx(testInfo, tweede, 2);
        await invoer.setInputFiles(bestandB);
        await expect.poll(() => vormenOpKaart(kaart), { timeout: 20_000 }).toEqual([tweede]);
        await rustig(page);

        const naamB = bestandB.split('/').pop();
        await expect.poll(() => bestandenInVeld(page), { timeout: 15_000 }).toEqual([naamB]);
        expect(await bestandenInState(page)).toBe(1);
        await page.screenshot({ path: testInfo.outputPath(`vervangen-${tweede}.png`) });

        // Opening the draft again shows the route of B only. The file itself
        // is still a temporary upload at this point, and those do not come
        // back with a reopened draft (with or without this change), so only
        // the map is checked here.
        await rustig(page);
        await page.reload();
        kaart = await wachtOpKaart(page);
        await expect.poll(() => vormenOpKaart(kaart), { timeout: 20_000 }).toEqual([tweede]);

        expect(meting.fouten, meting.fouten.join('\n')).toEqual([]);
        expect(meting.statussen.filter((status) => status >= 400)).toEqual([]);
    });
}

test('map: a GPX file with more long lines than the form can carry is refused and changes nothing', { tag: '@smoke' }, async ({ page }, testInfo) => {
    // Takes about 20 seconds; see above for the limit.
    test.setTimeout(50_000);
    const meting = instrumenteer(page);
    volgLivewire(page);
    const kaart = await naarRouteKaart(page, 'Route geweigerd');
    const invoer = gpxVeld(page).locator('input[type=file]').first();

    const bestandA = schrijfRealistischeGpx(testInfo, 300, 1);
    await invoer.setInputFiles(bestandA);
    await expect.poll(() => vormenOpKaart(kaart), { timeout: 20_000 }).toEqual([300]);
    await rustig(page);

    // 51 lines of 501 positions: one more long line than the form can carry
    // (maps.editing.max_references_per_field and max_points).
    await invoer.setInputFiles(schrijfGpxMetSegmenten(testInfo, 51, 501));
    await expect(page.getByText('GPX bestand niet ingeladen')).toBeVisible({ timeout: 20_000 });
    await rustig(page);

    // The route and the file that were there stay; the refused file is gone.
    expect(await vormenOpKaart(kaart)).toEqual([300]);
    await expect.poll(() => bestandenInVeld(page), { timeout: 15_000 }).toEqual([bestandA.split('/').pop()]);
    expect(await bestandenInState(page)).toBe(1);
    await page.screenshot({ path: testInfo.outputPath('geweigerd.png') });

    expect(meting.fouten, meting.fouten.join('\n')).toEqual([]);
    expect(meting.statussen.filter((status) => status >= 400)).toEqual([]);
});
