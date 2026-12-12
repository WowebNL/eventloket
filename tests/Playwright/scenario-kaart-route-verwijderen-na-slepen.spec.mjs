import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap } from './helpers/form-invullen.mjs';
import { schrijfRealistischeGpx } from './helpers/gpx-fixture.mjs';
import { volgLivewire, livewireRustig } from './helpers/livewire.mjs';

/**
 * Removing a route after one of its points was dragged.
 *
 * Dragging a point of a route makes Geoman listen for layers that leave the
 * map, so it can stop snapping to them. It stops listening once the drag
 * ends. That failed when the map was reached through Alpine's reactive
 * proxy: the listener stayed, and every layer removed afterwards threw a page
 * error. "Route verwijderen" then left the route on the map and in the form,
 * and a route read from a GPX file was drawn next to the old route instead of
 * replacing it.
 *
 * The scenarios drag the marker between two points (which adds a point), with
 * the mouse and with a finger, and then remove the route with its button or
 * replace it with a GPX file. The map, the form state and the reloaded draft
 * must agree, and the page must not throw.
 *
 * Background tiles are answered locally, so no external service is involved.
 */

const ROUTE = [[0.2, 0.5], [0.4, 0.35], [0.6, 0.5], [0.8, 0.4]];
const GPX_PUNTEN = 40;

// The map and the controls under it fit in the window at once.
test.use({ viewport: { width: 1440, height: 1000 } });

/** Collect uncaught page errors and Alpine expression errors. */
function verzamelFouten(page) {
    const fouten = [];
    page.on('pageerror', (error) => {
        // Known and not caused by removing: Leaflet throws this now and then
        // when the map zooms. It does not stop the map or the drawing.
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

async function naarRouteKaart(page, naam) {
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
    await page.getByRole('checkbox', { name: /Op een route/i }).check();

    return wachtOpKaart(page);
}

async function wachtOpKaart(page) {
    const kaart = page.locator('[x-ref="map"]').first();
    await expect(kaart).toHaveClass(/leaflet-container/, { timeout: 15_000 });
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 15_000 }).toBe(true);
    // A fixed view, so the clicks below land on the same spots every run.
    await kaart.evaluate((el) => el.__leafletMap.setView([50.8514, 5.6910], 14, { animate: false }));
    await livewireRustig(page);

    return kaart;
}

function knop(page, naam) {
    return page.locator('[data-route-draw-controls]').first().getByRole('button', { name: naam, exact: true });
}

function bevestiging(page) {
    return page.locator('.fi-modal-window').filter({ has: page.locator('[data-route-draw-confirm]') });
}

/**
 * The box of the map, after scrolling it to the middle of the window. A click
 * on a button under the map scrolls the page, which can leave part of the map
 * out of view.
 */
async function kaartBox(kaart) {
    await kaart.evaluate((el) => el.scrollIntoView({ block: 'center', inline: 'nearest' }));
    await kaart.page().waitForTimeout(100);

    return kaart.boundingBox();
}

function punt(box, fx, fy) {
    return { x: box.x + box.width * fx, y: box.y + box.height * fy };
}

/** The number of points of each route on the map and in the form state. */
async function toestand(kaart) {
    return kaart.evaluate((el) => {
        const wire = window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'));
        const state = wire.get('data.routesOpKaart') || {};
        const features = state.geojson && Array.isArray(state.geojson.features) ? state.geojson.features : [];
        const lengte = (geometry) => (geometry && Array.isArray(geometry.coordinates) ? geometry.coordinates.length : null);

        return {
            kaart: el.__featureGroup.toGeoJSON().features.map((f) => lengte(f.geometry)),
            state: features.map((f) => lengte(f && f.geometry)),
        };
    });
}

/** Wait for every request, then compare the map, the state and the reloaded draft. */
async function verwachtOveral(page, kaart, verwacht) {
    await expect.poll(() => toestand(kaart), { timeout: 20_000 }).toEqual({ kaart: verwacht, state: verwacht });
    await livewireRustig(page, { stilMs: 1000 });
    expect(await toestand(kaart)).toEqual({ kaart: verwacht, state: verwacht });
    await page.reload();
    const opnieuw = await wachtOpKaart(page);
    await expect.poll(() => toestand(opnieuw), { timeout: 15_000 }).toEqual({ kaart: verwacht, state: verwacht });
}

/** Draw the route with the buttons under the map, by clicking or tapping. */
async function tekenRoute(page, kaart, { tik = false } = {}) {
    await (tik ? knop(page, 'Route tekenen').tap() : knop(page, 'Route tekenen').click());
    const box = await kaartBox(kaart);
    for (const [fx, fy] of ROUTE) {
        const p = punt(box, fx, fy);
        await (tik ? page.touchscreen.tap(p.x, p.y) : page.mouse.click(p.x, p.y));
        await page.waitForTimeout(450);
    }
    await (tik ? knop(page, 'Route afronden').tap() : knop(page, 'Route afronden').click());
    await expect.poll(() => toestand(kaart)).toEqual({ kaart: [ROUTE.length], state: [ROUTE.length] });
    await livewireRustig(page, { stilMs: 500 });
}

/**
 * Drag the marker between the first two points of the route, which adds a
 * point there. With a finger the touch is sent through the Chromium DevTools
 * protocol: Playwright's touchscreen only taps.
 */
async function sleepTussenpunt(page, kaart, { vinger = false } = {}) {
    await kaartBox(kaart);
    const midden = kaart.locator('.marker-icon-middle').first();
    await expect(midden).toBeVisible();
    const mb = await midden.boundingBox();
    const van = { x: mb.x + mb.width / 2, y: mb.y + mb.height / 2 };
    const naar = { x: van.x + 15, y: van.y - 70 };

    if (vinger) {
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ ...van, id: 1 }] });
        for (let stap = 1; stap <= 8; stap++) {
            const x = van.x + ((naar.x - van.x) * stap) / 8;
            const y = van.y + ((naar.y - van.y) * stap) / 8;
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y, id: 1 }] });
            await page.waitForTimeout(30);
        }
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await cdp.detach();
    } else {
        await page.mouse.move(van.x, van.y);
        await page.mouse.down();
        await page.mouse.move(naar.x, naar.y, { steps: 8 });
        await page.mouse.up();
    }

    await expect.poll(() => toestand(kaart)).toEqual({ kaart: [ROUTE.length + 1], state: [ROUTE.length + 1] });
    await livewireRustig(page, { stilMs: 500 });
}

async function verwijderRoute(page, { tik = false } = {}) {
    await (tik ? knop(page, 'Route verwijderen').tap() : knop(page, 'Route verwijderen').click());
    await expect(bevestiging(page)).toBeVisible();
    const verwijderen = bevestiging(page).getByRole('button', { name: 'Verwijderen' });
    await (tik ? verwijderen.tap() : verwijderen.click());
    await expect(bevestiging(page)).toBeHidden();
}

async function laadGpx(page, testInfo) {
    const veld = page.locator('[data-field-wrapper]', { hasText: 'GPX bestand van de route' }).first();
    await veld.locator('input[type=file]').first().setInputFiles(schrijfRealistischeGpx(testInfo, GPX_PUNTEN, 3));
}

for (const invoer of ['mouse', 'touch']) {
    const tik = invoer === 'touch';

    test.describe(invoer, () => {
        test.use({ hasTouch: tik });

        test(`map: a route with a dragged point is removed with its button (${invoer})`, { tag: tik ? [] : ['@smoke'] }, async ({ page, browserName }) => {
            test.skip(tik && browserName !== 'chromium', 'the finger drag is sent through the Chromium DevTools protocol');
            test.setTimeout(150_000);
            const fouten = verzamelFouten(page);
            const kaart = await naarRouteKaart(page, `Route verwijderen na slepen ${invoer}`);

            await tekenRoute(page, kaart, { tik });
            await sleepTussenpunt(page, kaart, { vinger: tik });
            await verwijderRoute(page, { tik });

            await verwachtOveral(page, kaart, []);
            expect(fouten, fouten.join('\n')).toEqual([]);
        });

        test(`map: a GPX file replaces a route with a dragged point (${invoer})`, async ({ page, browserName }, testInfo) => {
            test.skip(tik && browserName !== 'chromium', 'the finger drag is sent through the Chromium DevTools protocol');
            test.setTimeout(150_000);
            const fouten = verzamelFouten(page);
            const kaart = await naarRouteKaart(page, `GPX na slepen ${invoer}`);

            await tekenRoute(page, kaart, { tik });
            await sleepTussenpunt(page, kaart, { vinger: tik });
            await laadGpx(page, testInfo);

            await verwachtOveral(page, kaart, [GPX_PUNTEN]);
            expect(fouten, fouten.join('\n')).toEqual([]);
        });
    });
}

test('map: a reloaded route with a dragged point leaves editing and is removed', async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarRouteKaart(page, 'Route verwijderen na herladen en slepen');

    await tekenRoute(page, kaart);
    await page.reload();
    kaart = await wachtOpKaart(page);
    await expect.poll(() => toestand(kaart)).toEqual({ kaart: [ROUTE.length], state: [ROUTE.length] });

    // A route loaded with the draft is adjusted with its own button first.
    await knop(page, 'Route aanpassen').click();
    await sleepTussenpunt(page, kaart);
    await knop(page, 'Klaar met aanpassen').click();
    await expect(knop(page, 'Route aanpassen')).toBeVisible();
    await expect(kaart.locator('.marker-icon')).toHaveCount(0);
    await verwijderRoute(page);

    await verwachtOveral(page, kaart, []);
    expect(fouten, fouten.join('\n')).toEqual([]);
});
