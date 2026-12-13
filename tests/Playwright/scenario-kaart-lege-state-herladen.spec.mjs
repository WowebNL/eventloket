import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap, vulEindigendOp } from './helpers/form-invullen.mjs';
import { livewireRustig, volgLivewire } from './helpers/livewire.mjs';

/**
 * Regression: once the last shape of a map was removed, the map state holds
 * an empty FeatureCollection. After a reload the map picker fitted the map to
 * the bounds of that empty collection, Leaflet threw "Bounds are not valid."
 * and the map never finished starting: no shapes could be drawn any more.
 *
 * Every form of an empty state (no geojson, an empty collection, features
 * without a geometry or without coordinates) must open the map the way a new
 * form does, and drawing must work again.
 *
 * Background tiles are answered locally, so no external service is involved.
 */

const ROUTE = [[50.853, 5.690], [50.856, 5.694], [50.858, 5.697]];
const VLAK = [[50.853, 5.690], [50.858, 5.690], [50.858, 5.700], [50.853, 5.700]];

/** Collect uncaught page errors and Alpine expression errors. */
function verzamelFouten(page) {
    const fouten = [];
    page.on('pageerror', (error) => fouten.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (/Alpine Expression Error/i.test(message.text())) {
            fouten.push(`console.${message.type()}: ${message.text().split('\n')[0]}`);
        }
    });

    return fouten;
}

async function naarLocatieStap(page, naam) {
    volgLivewire(page);
    await page.route(/^https:\/\/[^/]*pdok\.nl\//, (route) => route.fulfill({ status: 204, body: '' }));

    await verseStart(page);
    // The contact details are prefilled from the profile when it has them;
    // fill them here so the scenario does not depend on the seed.
    for (const [veld, waarde] of [['watIsUwVoornaam', 'Test'], ['watIsUwAchternaam', 'Organiser'], ['watIsUwTelefoonnummer', '0612345678']]) {
        const input = page.locator(endsWithSelector('input', `data.${veld}`)).first();
        if (await input.count() > 0 && (await input.inputValue()) === '') {
            await input.fill(waarde);
        }
    }
    await stap1Contactgegevens(page);
    await stap2HetEvenement(page, { naam });
    expect(await huidigeStap(page)).toMatch(/Locatie/i);
}

async function naarRouteKaart(page) {
    await naarLocatieStap(page, 'Empty route map');
    await page.getByRole('checkbox', { name: /Op een route/i }).check();

    return wachtOpKaart(page);
}

async function naarVlakKaart(page) {
    await naarLocatieStap(page, 'Empty area map');
    await page.getByRole('checkbox', { name: /Buiten op één of meerdere plaatsen/i }).check();
    const toevoegen = page.getByRole('button', { name: /Toevoegen aan locatie/i }).first();
    if (await toevoegen.count() > 0) {
        await toevoegen.click();
    }
    await vulEindigendOp(page, 'input', '.naamVanDeLocatieKaart', 'Test area').catch(() => {});

    return wachtOpKaart(page);
}

/** Wait until the map picker has fully started: a Leaflet map and its shapes. */
async function wachtOpKaart(page) {
    const kaart = page.locator('[x-ref="map"]').first();
    await expect(kaart).toHaveClass(/leaflet-container/, { timeout: 15_000 });
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 10_000 }).toBe(true);
    await kaart.scrollIntoViewIfNeeded();

    return kaart;
}

/** State path of the map, read from the key the view puts on its wrapper. */
async function statePath(kaart) {
    return kaart.evaluate((el) => el.closest('[wire\\:key^="osm-map-picker-"]').getAttribute('wire:key').replace('osm-map-picker-', ''));
}

/** The state of the map as Livewire holds it. */
async function kaartState(kaart) {
    const path = await statePath(kaart);

    return kaart.evaluate((el, path) => {
        const wire = window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'));

        return JSON.parse(JSON.stringify(wire.get(path) ?? null));
    }, path);
}

/** Coordinates of every feature in the state, as [lng, lat] pairs. */
async function geometrieenInState(kaart) {
    const state = await kaartState(kaart);
    const features = state && state.geojson && Array.isArray(state.geojson.features) ? state.geojson.features : [];

    return features.map((feature) => feature.geometry && feature.geometry.coordinates);
}

/** Put a value in the state of the map and send it to the server. */
async function zetState(kaart, value) {
    const path = await statePath(kaart);
    await kaart.evaluate(async (el, { path, value }) => {
        const wire = window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'));
        wire.set(path, value);
        await wire.$commit();
    }, { path, value });
}

/** Click the first shape while the eraser is on. */
async function verwijderMetGum(page, kaart) {
    await kaart.locator('path.leaflet-interactive').first().click();
    await livewireRustig(page);
}

/** Toggle the removal mode (the eraser) with the toolbar button. */
async function klikGumModus(kaart) {
    await kaart.locator('a.leaflet-buttons-control-button:has(.leaflet-pm-icon-delete)').first().click();
}

/** Draw a shape the way Geoman does once a drawing is finished. */
async function tekenVorm(page, kaart, soort, coords) {
    await kaart.evaluate((el, { soort, coords }) => {
        const layer = soort === 'Line' ? window.L.polyline(coords) : window.L.polygon(coords);
        el.__leafletMap.fire('pm:create', { layer, shape: soort });
    }, { soort, coords });
    await livewireRustig(page);
}

/** The route controls under a route map, by the action of the button. */
function routeKnop(page, actie) {
    return page.locator(`[data-route-draw-controls] [data-route-draw-action="${actie}"]`).first();
}

/** Draw a route the way a user does: Route tekenen, three clicks, Route afronden. */
async function tekenRouteMetKnoppen(page, kaart) {
    await routeKnop(page, 'start').click();
    // The button sits under the map; bring the whole map into view again.
    await kaart.evaluate((el) => el.scrollIntoView({ block: 'center', inline: 'nearest' }));
    const box = await kaart.boundingBox();
    for (const [x, y] of [[0.3, 0.4], [0.5, 0.5], [0.7, 0.6]]) {
        await page.mouse.click(box.x + box.width * x, box.y + box.height * y);
        // Far enough apart to stay single clicks.
        await page.waitForTimeout(400);
    }
    await routeKnop(page, 'finish').click();
    await livewireRustig(page);
}

/** Remove the only route the way a user does: Route verwijderen, then confirm. */
async function verwijderRouteMetKnop(page) {
    await routeKnop(page, 'remove').click();
    await page.locator('[data-route-draw-confirm="remove"]').click();
    await livewireRustig(page);
}

/** Reload the page and wait for the map; a failed start names the page errors. */
async function herlaad(page, fouten) {
    await page.reload({ waitUntil: 'networkidle', timeout: 30_000 });
    expect(await huidigeStap(page)).toMatch(/Locatie/i);
    try {
        return await wachtOpKaart(page);
    } catch (error) {
        throw new Error(`the map did not start after a reload. Page errors: ${fouten.join(' | ') || 'none'}`, { cause: error });
    }
}

test('map: removing the last route, then reloading, keeps the map working', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarRouteKaart(page);

    await tekenRouteMetKnoppen(page, kaart);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(1);

    // Remove the route the way a user does: the remove button under the
    // map, then confirm.
    await verwijderRouteMetKnop(page);
    await expect.poll(() => kaart.evaluate((el) => el.__featureGroup.getLayers().length), { timeout: 10_000 }).toBe(0);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(0);
    // This is what the map writes once its last shape is gone.
    expect((await kaartState(kaart)).geojson).toEqual({ type: 'FeatureCollection', features: [] });

    kaart = await herlaad(page, fouten);
    expect(fouten, fouten.join('\n')).toEqual([]);
    expect(await kaart.evaluate((el) => el.__featureGroup.getLayers().length)).toBe(0);
    await expect(kaart.locator('.leaflet-control-zoom-in')).toBeVisible();

    // Drawing works again, and the new route reaches the state.
    await tekenRouteMetKnoppen(page, kaart);
    await expect.poll(() => kaart.evaluate((el) => el.__featureGroup.getLayers().length), { timeout: 10_000 }).toBe(1);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(1);
    const getekend = (await geometrieenInState(kaart))[0];
    expect(getekend).toHaveLength(3);

    // And it comes back after another reload.
    kaart = await herlaad(page, fouten);
    await expect.poll(() => kaart.evaluate((el) => el.__featureGroup.getLayers().length), { timeout: 10_000 }).toBe(1);
    expect(await geometrieenInState(kaart)).toEqual([getekend]);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: removing the last area with the eraser, then reloading, keeps the map working', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarVlakKaart(page);

    await tekenVorm(page, kaart, 'Polygon', VLAK);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(1);

    await klikGumModus(kaart);
    await verwijderMetGum(page, kaart);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(0);
    await klikGumModus(kaart);

    kaart = await herlaad(page, fouten);
    expect(fouten, fouten.join('\n')).toEqual([]);

    await tekenVorm(page, kaart, 'Polygon', VLAK);
    await expect.poll(() => geometrieenInState(kaart), { timeout: 15_000 }).toHaveLength(1);
    kaart = await herlaad(page, fouten);
    await expect.poll(() => kaart.evaluate((el) => el.__featureGroup.getLayers().length), { timeout: 10_000 }).toBe(1);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

// Other forms an empty state can take, for example in a draft stored by an
// older version, or after an edit outside the map.
const legeVormen = {
    'no geojson': (state) => ({ ...state, geojson: null }),
    'an empty list as geojson': (state) => ({ ...state, geojson: [] }),
    'an empty feature list': (state) => ({ ...state, geojson: { type: 'FeatureCollection', features: [] } }),
    'a feature without a geometry': (state) => ({ ...state, geojson: { type: 'FeatureCollection', features: [{ type: 'Feature', properties: {}, geometry: null }] } }),
    'a line without coordinates': (state) => ({ ...state, geojson: { type: 'FeatureCollection', features: [{ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: [] } }] } }),
};

for (const [vorm, maakState] of Object.entries(legeVormen)) {
    test(`map: a route map with ${vorm} in its state starts after a reload`, async ({ page }) => {
        test.setTimeout(120_000);
        const fouten = verzamelFouten(page);
        let kaart = await naarRouteKaart(page);

        await zetState(kaart, maakState((await kaartState(kaart)) ?? {}));
        kaart = await herlaad(page, fouten);
        expect(fouten, fouten.join('\n')).toEqual([]);

        await tekenVorm(page, kaart, 'Line', ROUTE);
        // A stored line without coordinates stays an empty layer; count the
        // layers that have points.
        await expect.poll(() => kaart.evaluate((el) => el.__featureGroup.getLayers()
            .filter((layer) => layer.getLatLngs && layer.getLatLngs().flat(Infinity).length > 0).length), { timeout: 10_000 }).toBe(1);
        await expect.poll(async () => (await geometrieenInState(kaart)).filter((coords) => Array.isArray(coords) && coords.length > 0), { timeout: 15_000 }).toHaveLength(1);
        expect(fouten, fouten.join('\n')).toEqual([]);
    });
}
