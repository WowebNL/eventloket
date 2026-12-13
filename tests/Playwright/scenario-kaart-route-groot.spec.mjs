import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap } from './helpers/form-invullen.mjs';
import { schrijfRealistischeGpx } from './helpers/gpx-fixture.mjs';
import { volgLivewire, livewireRustig } from './helpers/livewire.mjs';

/**
 * Regression: a long recorded route (one position per second) made the form
 * unusable. The route travelled in the Livewire snapshot with every request,
 * so above the request size Livewire accepts every following action failed,
 * and a draft with a very long route could not be opened again.
 *
 * The server now keeps such a geometry out of the snapshot and the map fetches
 * it separately. This walks the whole path with routes of 20,000 and 50,000
 * positions: upload, type a name, draw a line next to the route, open the
 * draft again, remove the uploaded route, open it again. No request may fail
 * and none may come near the limit. The sizes and times are printed, so a run
 * also serves as a measurement.
 *
 * The routes are generated per test (see helpers/gpx-fixture.mjs) and the
 * background tiles are answered locally, so no external service is involved.
 */

const LIVEWIRE_LIMIET = 1024 * 1024;

function instrumenteer(page) {
    const meting = { verzoeken: [], fouten: [] };
    page.on('pageerror', (error) => meting.fouten.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (/Alpine Expression Error/i.test(message.text())) {
            meting.fouten.push(`console.${message.type()}: ${message.text().split('\n')[0]}`);
        }
    });
    page.on('requestfinished', async (request) => {
        if (!/\/livewire[^/]*\/update/.test(request.url())) {
            return;
        }
        const response = await request.response();
        let ontvangen = -1;
        try {
            ontvangen = (await response.body()).length;
        } catch {
            // The page navigated away before the body was read.
        }
        meting.verzoeken.push({ status: response ? response.status() : 0, verstuurd: (request.postData() || '').length, ontvangen });
    });

    return meting;
}

async function wachtOpKaart(page) {
    const kaart = page.locator('[x-ref="map"]').first();
    await expect(kaart).toHaveClass(/leaflet-container/, { timeout: 30_000 });
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 60_000 }).toBe(true);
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

/** Number of positions of the shapes the map has drawn. */
async function puntenOpKaart(kaart) {
    return kaart.evaluate((el) => {
        if (!el.__featureGroup) return -1;
        let count = 0;
        for (const feature of el.__featureGroup.toGeoJSON().features) {
            count += feature.geometry.coordinates.length;
        }

        return count;
    });
}

/** Whether every shape on the map is locked against vertex editing. */
async function allesVergrendeld(kaart) {
    return kaart.evaluate((el) => el.__featureGroup.getLayers().every((layer) => Boolean(layer._editCapSaved)));
}

/** Size of the largest Livewire snapshot on the page, as the browser holds it. */
async function snapshotBytes(page) {
    return page.evaluate(() => {
        const sizes = window.Livewire.all().map((wire) => {
            const component = wire.__instance || wire;

            return component.snapshotEncoded ? component.snapshotEncoded.length : 0;
        });

        return Math.max(0, ...sizes);
    });
}

/**
 * Wait until every Livewire request so far is answered. Saving the map runs
 * the municipality check against the whole route first, which takes over a
 * second on a slow machine; a reload before the answer reads the draft
 * without the change.
 */
async function rustig(page) {
    await livewireRustig(page);
}

for (const punten of [20000, 50000]) {
    test(`map: a recorded route of ${punten} positions keeps the form working`, { tag: '@smoke' }, async ({ page }, testInfo) => {
        // Takes about 20 seconds; the limit keeps a failing run from using up
        // the time of the whole job, retries included.
        test.setTimeout(75_000);
        const meting = instrumenteer(page);
        volgLivewire(page);
        const resultaat = { punten };

        let kaart = await naarRouteKaart(page, `Lange route ${punten}`);

        // 1. Upload: the whole route is drawn and locked against editing.
        let t0 = Date.now();
        const wrapper = page.locator('[data-field-wrapper]', { hasText: 'GPX bestand van de route' }).first();
        await wrapper.locator('input[type=file]').first().setInputFiles(schrijfRealistischeGpx(testInfo, punten));
        await expect.poll(() => puntenOpKaart(kaart), { timeout: 30_000 }).toBe(punten);
        resultaat.uploadTotGetekendMs = Date.now() - t0;
        await rustig(page);
        expect(await allesVergrendeld(kaart)).toBe(true);
        resultaat.snapshotNaUpload = await snapshotBytes(page);

        // 2. Type in another field.
        await page.locator(endsWithSelector('input', 'data.naamVanDeRoute')).first().fill('Rondje');
        await rustig(page);

        // 3. Draw a short line next to the route.
        await kaart.evaluate((el) => {
            const layer = window.L.polyline([[50.86, 5.70], [50.87, 5.71]]);
            el.__leafletMap.fire('pm:create', { layer, shape: 'Line' });
        });
        await rustig(page);
        expect(await puntenOpKaart(kaart)).toBe(punten + 2);
        await page.screenshot({ path: testInfo.outputPath(`kaart-${punten}-getekend.png`) });

        // 4. Open the draft again: the route and the line come back.
        t0 = Date.now();
        await page.reload();
        kaart = await wachtOpKaart(page);
        await expect.poll(() => puntenOpKaart(kaart), { timeout: 30_000 }).toBe(punten + 2);
        resultaat.heropenenTotGetekendMs = Date.now() - t0;
        resultaat.snapshotNaHeropenen = await snapshotBytes(page);
        await rustig(page);

        // 5. Remove the uploaded route on the map; the drawn line stays and
        //    is editable again, below the cap.
        await kaart.evaluate((el) => {
            const groot = el.__featureGroup.getLayers().find((layer) => layer.getLatLngs().length > 2);
            el.__leafletMap.fire('pm:remove', { layer: groot });
        });
        await rustig(page);
        expect(await puntenOpKaart(kaart)).toBe(2);
        expect(await kaart.evaluate((el) => el.__featureGroup.getLayers().some((layer) => Boolean(layer._editCapSaved)))).toBe(false);

        // 6. Open it again: only the drawn line is left.
        await page.reload();
        kaart = await wachtOpKaart(page);
        await expect.poll(() => puntenOpKaart(kaart), { timeout: 30_000 }).toBe(2);
        await rustig(page);

        resultaat.verzoeken = meting.verzoeken.length;
        resultaat.statussen = [...new Set(meting.verzoeken.map((v) => v.status))];
        resultaat.grootsteVerzoek = Math.max(0, ...meting.verzoeken.map((v) => v.verstuurd));
        resultaat.grootsteAntwoord = Math.max(0, ...meting.verzoeken.map((v) => v.ontvangen));
        console.log(`RESULT ${JSON.stringify(resultaat)}`);

        expect(meting.fouten, meting.fouten.join('\n')).toEqual([]);
        expect(meting.verzoeken.filter((v) => v.status >= 400), JSON.stringify(meting.verzoeken)).toEqual([]);
        expect(resultaat.grootsteVerzoek).toBeLessThan(LIVEWIRE_LIMIET / 4);
    });
}
