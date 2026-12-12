import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap } from './helpers/form-invullen.mjs';
import { schrijfRealistischeGpx } from './helpers/gpx-fixture.mjs';
import { volgLivewire, livewireRustig } from './helpers/livewire.mjs';

/**
 * Changes made on a map while the map is still saving.
 *
 * Every change on a map (a shape drawn, a point dragged, a shape erased) is
 * written to the form state and sent to the server at once. When the next
 * change came while that request still ran, the answer to the request could
 * undo it: an erased area or route came back on the map and on the server.
 * The map now writes one change at a time and writes again, in full, once the
 * request is answered.
 *
 * The scenarios do what an organiser does, with the mouse or by tapping, and
 * most of them hold every Livewire update back for a while to keep the
 * request open. After each scenario the map, the form state and the reloaded
 * draft must hold the same shapes.
 *
 * On the route map the buttons under the map are disabled while a request
 * runs, so a second button cannot be pressed during a save. The route
 * scenarios send the actions of those buttons the way the buttons do (a
 * window event for the map), to cover the save queue for routes as well.
 *
 * Background tiles are answered locally, so no external service is involved.
 */

const LIVEWIRE_UPDATE = /\/livewire[^/]*\/update/;
const VERTRAGING_MS = 1500;
const VLAK = [[0.3, 0.3], [0.5, 0.3], [0.5, 0.6]];
const ROUTE = [[0.15, 0.5], [0.3, 0.35], [0.45, 0.55], [0.6, 0.4], [0.75, 0.55]];

// The map and the controls under it fit in the window at once.
test.use({ viewport: { width: 1440, height: 1000 } });

/** Collect uncaught page errors and Alpine expression errors. */
function verzamelFouten(page) {
    const fouten = [];
    page.on('pageerror', (error) => {
        // Known and not caused by saving: Leaflet throws this now and then
        // when the map zooms (also without this change). It does not stop the
        // map or the drawing.
        if (/reading '_latLngToNewLayerPoint'/.test(error.message)) {
            return;
        }
        fouten.push(`pageerror: ${error.message}`);
    });
    page.on('console', (message) => {
        if (/Alpine Expression Error/i.test(message.text())) {
            fouten.push(`console.${message.type()}: ${message.text().split('\n')[0]}`);
        }
    });

    return fouten;
}

const SOORTEN = {
    vlak: { vinkje: /Buiten op/i, statePath: 'data.locatieSOpKaart' },
    route: { vinkje: /Op een route/i, statePath: 'data.routesOpKaart' },
};

async function naarKaart(page, soort, naam) {
    await page.route(/^https:\/\/[^/]*pdok\.nl\//, (route) => route.fulfill({ status: 204, body: '' }));
    volgLivewire(page);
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
    await page.getByRole('checkbox', { name: SOORTEN[soort].vinkje }).check();
    const kaart = await wachtOpKaart(page);
    await livewireRustig(page);

    return kaart;
}

async function wachtOpKaart(page) {
    const kaart = page.locator('[x-ref="map"]').first();
    await expect(kaart).toHaveClass(/leaflet-container/, { timeout: 15_000 });
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 15_000 }).toBe(true);
    // A fixed view, so the clicks below land on the same spots every run.
    await kaart.evaluate((el) => el.__leafletMap.setView([50.8514, 5.6910], 14, { animate: false }));
    await kaart.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    await page.waitForTimeout(100);

    return kaart;
}

/** Hold every Livewire update back for ms before it goes out. */
async function trageOpslag(page, ms = VERTRAGING_MS) {
    await page.route(LIVEWIRE_UPDATE, async (route) => {
        await new Promise((resolve) => setTimeout(resolve, ms));
        await route.continue().catch(() => {});
    });
}

function punt(box, fx, fy) {
    return { x: box.x + box.width * fx, y: box.y + box.height * fy };
}

/**
 * The number of positions of each shape on the map and in the form state.
 * For an area that is its outer ring, closing position included.
 */
async function toestand(kaart, soort) {
    return kaart.evaluate((el, statePath) => {
        const wire = window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'));
        const state = wire.get(statePath) || {};
        const features = state.geojson && Array.isArray(state.geojson.features) ? state.geojson.features : [];
        const lengte = (geometry) => {
            if (!geometry || !Array.isArray(geometry.coordinates)) return null;

            return geometry.type === 'Polygon' ? geometry.coordinates[0].length : geometry.coordinates.length;
        };

        return {
            kaart: el.__featureGroup.toGeoJSON().features.map((f) => lengte(f.geometry)),
            state: features.map((f) => lengte(f && f.geometry)),
        };
    }, SOORTEN[soort].statePath);
}

/** Wait for every request, then compare the map, the state and the reloaded draft. */
async function verwachtOveral(page, kaart, soort, verwacht) {
    await livewireRustig(page, { stilMs: 1000 });
    expect(await toestand(kaart, soort)).toEqual({ kaart: verwacht, state: verwacht });
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.reload();
    const opnieuw = page.locator('[x-ref="map"]').first();
    await expect.poll(() => opnieuw.evaluate((el) => Boolean(el.__featureGroup)), { timeout: 15_000 }).toBe(true);
    await page.waitForTimeout(500);
    expect(await toestand(opnieuw, soort)).toEqual({ kaart: verwacht, state: verwacht });
}

/** Draw an area with the toolbar and close it on its first point. */
async function tekenVlak(page, kaart, { tik = false } = {}) {
    const knop = page.locator('.leaflet-pm-icon-polygon').first();
    await (tik ? knop.tap() : knop.click());
    const box = await kaart.boundingBox();
    for (const [fx, fy] of [...VLAK, VLAK[0]]) {
        const p = punt(box, fx, fy);
        await (tik ? page.touchscreen.tap(p.x, p.y) : page.mouse.click(p.x, p.y));
        await page.waitForTimeout(350);
    }
}

/** Erase the area with the eraser of the toolbar. */
async function gumVlak(page, kaart, { tik = false } = {}) {
    const knop = page.locator('.leaflet-pm-icon-delete').first();
    await (tik ? knop.tap() : knop.click());
    const box = await kaart.boundingBox();
    const p = punt(box, 0.45, 0.38);
    await (tik ? page.touchscreen.tap(p.x, p.y) : page.mouse.click(p.x, p.y));
}

/** Drag the middle marker between the first two vertices: adds a vertex. */
async function sleepMiddenpunt(page, kaart) {
    const midden = kaart.locator('.marker-icon-middle').first();
    const mb = await midden.boundingBox();
    await page.mouse.move(mb.x + mb.width / 2, mb.y + mb.height / 2);
    await page.mouse.down();
    await page.mouse.move(mb.x + 10, mb.y - 60, { steps: 8 });
    await page.mouse.up();
}

/** Draw a route with the buttons under the route map. */
async function tekenRoute(page, kaart) {
    const bediening = page.locator('[data-route-draw-controls]').first();
    await bediening.getByRole('button', { name: 'Route tekenen', exact: true }).click();
    await kaart.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    const box = await kaart.boundingBox();
    for (const [fx, fy] of ROUTE) {
        const p = punt(box, fx, fy);
        await page.mouse.click(p.x, p.y);
        await page.waitForTimeout(400);
    }
    await bediening.getByRole('button', { name: 'Route afronden', exact: true }).click();
}

/** Send an action to the route map the way its buttons do. */
async function routeActie(page, action, extra = {}) {
    await page.evaluate(({ action, extra }) => {
        window.dispatchEvent(new CustomEvent('route-draw-action', {
            detail: { ...extra, statePath: 'data.routesOpKaart', action },
        }));
    }, { action, extra });
}

for (const [omschrijving, vertraging] of [['', 0], [', with slow saving', VERTRAGING_MS]]) {
    test(`map: an area erased right after it was finished stays erased${omschrijving}`, { tag: '@smoke' }, async ({ page }) => {
        test.setTimeout(150_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarKaart(page, 'vlak', 'Vlak gummen');
        if (vertraging) await trageOpslag(page, vertraging);

        await tekenVlak(page, kaart);
        await page.waitForTimeout(200);
        await gumVlak(page, kaart);

        await verwachtOveral(page, kaart, 'vlak', []);
        expect(fouten, fouten.join('\n')).toEqual([]);
    });
}

test('map: a vertex dragged while the area is saved stays where it was dragged to', async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'vlak', 'Vlak slepen');
    await trageOpslag(page);

    await tekenVlak(page, kaart);
    await page.waitForTimeout(200);
    await sleepMiddenpunt(page, kaart);

    // Three corners plus the dragged one, and the closing position.
    await verwachtOveral(page, kaart, 'vlak', [5]);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: an area dragged and erased right away while it is saved stays erased', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'vlak', 'Vlak slepen en gummen');
    await trageOpslag(page);

    await tekenVlak(page, kaart);
    await page.waitForTimeout(200);
    await sleepMiddenpunt(page, kaart);
    await gumVlak(page, kaart);

    await verwachtOveral(page, kaart, 'vlak', []);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: Next pressed while an erased area is saved checks the map without the area', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'vlak', 'Volgende tijdens opslaan');
    await trageOpslag(page);

    await tekenVlak(page, kaart);
    await page.waitForTimeout(200);
    await gumVlak(page, kaart);
    // The click lands while the saves are still running. Playwright would
    // wait for the request to end before a normal click; a keyboard user
    // does not have to.
    await page.getByRole('button', { name: /^volgende$/i }).first().dispatchEvent('click');

    await livewireRustig(page, { stilMs: 1000 });
    expect(await huidigeStap(page)).toMatch(/Locatie/i);
    await expect(page.getByText('Teken een volledige vorm op de kaart voordat u verder gaat.')).toBeVisible();
    await verwachtOveral(page, kaart, 'vlak', []);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: Next pressed while an area is saved checks the step with the area', async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'vlak', 'Volgende na tekenen');
    await trageOpslag(page);

    await tekenVlak(page, kaart);
    await page.getByRole('button', { name: /^volgende$/i }).first().dispatchEvent('click');

    // Whether the step moves on depends on the municipality of the area,
    // which the test data does not have; the map must not count as empty.
    await livewireRustig(page, { stilMs: 1000 });
    await expect(page.getByText('Teken een volledige vorm op de kaart voordat u verder gaat.')).toHaveCount(0);
    await verwachtOveral(page, kaart, 'vlak', [4]);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test.describe('touch', () => {
    test.use({ hasTouch: true });

    test('map: an area erased with taps while it is saved stays erased', { tag: '@smoke' }, async ({ page }) => {
        test.setTimeout(150_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarKaart(page, 'vlak', 'Vlak gummen met tikken');
        await trageOpslag(page);

        await tekenVlak(page, kaart);
        await page.waitForTimeout(200);
        await gumVlak(page, kaart, { tik: true });

        await verwachtOveral(page, kaart, 'vlak', []);
        expect(fouten, fouten.join('\n')).toEqual([]);
    });

    test('map: a route point dragged with a finger while the route is saved stays where it was dragged to', async ({ page, browserName }) => {
        test.skip(browserName !== 'chromium', 'the finger is moved through the Chromium DevTools protocol');
        test.setTimeout(150_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarKaart(page, 'route', 'Route slepen met vinger');
        await trageOpslag(page);

        await tekenRoute(page, kaart);
        await page.waitForTimeout(200);
        const midden = kaart.locator('.marker-icon-middle').first();
        const mb = await midden.boundingBox();
        const x = mb.x + mb.width / 2;
        const y = mb.y + mb.height / 2;
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y, id: 1 }] });
        for (let stap = 1; stap <= 8; stap++) {
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + stap, y: y - stap * 8, id: 1 }] });
            await page.waitForTimeout(30);
        }
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

        await verwachtOveral(page, kaart, 'route', [6]);
        expect(fouten, fouten.join('\n')).toEqual([]);
    });
});

test('map: removing the last point and then the route while it is saved removes the route', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'route', 'Route weghalen tijdens opslaan');
    await tekenRoute(page, kaart);
    await livewireRustig(page);
    await trageOpslag(page);

    await routeActie(page, 'removeLastPoint', { index: 0 });
    await routeActie(page, 'remove', { index: 0 });

    await verwachtOveral(page, kaart, 'route', []);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

for (const [omschrijving, vertraging] of [['', 0], [', with slow saving', VERTRAGING_MS]]) {
    test(`map: a route removed right after it was finished stays removed${omschrijving}`, async ({ page }) => {
        test.setTimeout(150_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarKaart(page, 'route', 'Route weghalen na afronden');
        if (vertraging) await trageOpslag(page, vertraging);

        await tekenRoute(page, kaart);
        await page.waitForTimeout(200);
        await routeActie(page, 'remove', { index: 0 });

        await verwachtOveral(page, kaart, 'route', []);
        expect(fouten, fouten.join('\n')).toEqual([]);
    });
}

test('map: a route point dragged while the route is saved stays where it was dragged to', async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'route', 'Route slepen');
    await trageOpslag(page);

    await tekenRoute(page, kaart);
    await page.waitForTimeout(200);
    await sleepMiddenpunt(page, kaart);

    // Five points plus the dragged one.
    await verwachtOveral(page, kaart, 'route', [6]);
    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: a route read from a GPX file during a save comes onto the map', { tag: '@smoke' }, async ({ page }, testInfo) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarKaart(page, 'route', 'GPX tijdens opslaan');
    await trageOpslag(page);

    await tekenRoute(page, kaart);
    await page.waitForTimeout(200);
    // A change waiting in the queue while the file is read.
    await routeActie(page, 'removeLastPoint', { index: 0 });
    const veld = page.locator('[data-field-wrapper]', { hasText: 'GPX bestand van de route' }).first();
    await veld.locator('input[type=file]').first().setInputFiles(schrijfRealistischeGpx(testInfo, 300, 1));

    await expect.poll(async () => (await toestand(kaart, 'route')).kaart, { timeout: 30_000 }).toEqual([300]);
    await verwachtOveral(page, kaart, 'route', [300]);
    expect(fouten, fouten.join('\n')).toEqual([]);
});
