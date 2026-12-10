import { test, expect } from '@playwright/test';
import { verseStart, stap1Contactgegevens, stap2HetEvenement } from './helpers/wizard-flow.mjs';
import { endsWithSelector, huidigeStap } from './helpers/form-invullen.mjs';

/**
 * Drawing a route with the controls under the route map.
 *
 * A map that only draws lines has its own buttons instead of the Geoman
 * toolbar: draw a route, finish it, undo the last point, stop or remove the
 * route being drawn, adjust the routes and remove one. A help text under the
 * map follows the drawing. A double click finishes the line as well, without
 * zooming the map, and so does a click on the last point.
 *
 * The scenarios click and tap the map the way an organiser does, including a
 * double click whose second click lands a few pixels off and a route that
 * ends on a point of another route. After each change the state the form
 * sends to the server must hold the same routes as the map shows.
 *
 * Background tiles are answered locally, so no external service is involved.
 */

/** Collect uncaught page errors and Alpine expression errors. */
function verzamelFouten(page) {
    const fouten = [];
    page.on('pageerror', (error) => {
        // Known and not caused by drawing: Leaflet throws this now and then
        // when the map zooms (also on the main branch, with or without the
        // route controls). It does not stop the map or the drawing.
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
    await expect.poll(() => kaart.evaluate((el) => Boolean(el.__leafletMap && el.__featureGroup)), { timeout: 10_000 }).toBe(true);
    await expect(uitleg(page)).toBeVisible({ timeout: 10_000 });
    await kaart.scrollIntoViewIfNeeded();
    // A fixed view, so the clicks below land on the same spots every run.
    await kaart.evaluate((el) => el.__leafletMap.setView([50.8514, 5.6910], 14, { animate: false }));

    return kaart;
}

function bediening(page) {
    return page.locator('[data-route-draw-controls]').first();
}

function knop(page, naam) {
    return bediening(page).getByRole('button', { name: naam, exact: true });
}

function uitleg(page) {
    return page.locator('[data-route-draw-help]').first();
}

function bevestiging(page) {
    return page.locator('.fi-modal-window').filter({ has: page.locator('[data-route-draw-confirm]') });
}

function hoekpunten(kaart) {
    // The marker that follows the cursor while drawing is not a vertex.
    return kaart.locator('.marker-icon:not(.marker-icon-middle):not(.cursor-marker)');
}

/**
 * The box of the map, after scrolling it to the middle of the window. A click
 * on a button under the map scrolls the page, which can leave part of the map
 * out of view, and a click there would not reach the map.
 */
async function kaartBox(kaart) {
    await kaart.evaluate((el) => el.scrollIntoView({ block: 'center', inline: 'nearest' }));
    await kaart.page().waitForTimeout(100);

    return kaart.boundingBox();
}

function punt(box, fx, fy) {
    return { x: box.x + box.width * fx, y: box.y + box.height * fy };
}

/** Single clicks on the map, far enough apart in time to stay single clicks. */
async function klikPunten(page, kaart, punten) {
    const box = await kaartBox(kaart);
    for (const [fx, fy] of punten) {
        const p = punt(box, fx, fy);
        await page.mouse.click(p.x, p.y);
        await page.waitForTimeout(400);
    }
}

/** What the map shows and what the form state holds. */
async function toestand(kaart) {
    return kaart.evaluate((el) => {
        const map = el.__leafletMap;
        const draw = map.pm.Draw.Line;
        const round = (coordinates) => coordinates.map(([lng, lat]) => [Number(lng.toFixed(6)), Number(lat.toFixed(6))]);
        const wire = window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'));
        const state = wire.get('data.routesOpKaart');
        const stateFeatures = state && state.geojson && Array.isArray(state.geojson.features) ? state.geojson.features : [];

        return {
            zoom: map.getZoom(),
            tekenen: draw.enabled(),
            puntenInTekening: draw.enabled() && draw._layer ? draw._layer.getLatLngs().length : 0,
            routesOpKaart: el.__featureGroup.toGeoJSON().features.map((f) => round(f.geometry.coordinates)),
            routesInState: stateFeatures.map((f) => (f.geometry ? round(f.geometry.coordinates) : null)),
        };
    });
}

/** Wait until the form state holds exactly the routes the map shows. */
async function verwachtStateGelijkAanKaart(kaart, aantal) {
    await expect.poll(async () => {
        const t = await toestand(kaart);

        return t.routesOpKaart.length === aantal && JSON.stringify(t.routesInState) === JSON.stringify(t.routesOpKaart);
    }, { timeout: 15_000, message: 'state and map must hold the same routes' }).toBe(true);
}

/**
 * Resolves once the server answered a request that saved the route map. A
 * reload before that answer would drop the change, as for any form field.
 */
function opgeslagen(page) {
    return page.waitForResponse((response) => response.request().method() === 'POST'
        && response.url().includes('/livewire')
        && (response.request().postData() || '').includes('"data.routesOpKaart"'), { timeout: 15_000 });
}

/** A double click whose second click lands dx pixels to the right of the first. */
async function dubbelklikVerschoven(page, p, dx) {
    await page.mouse.move(p.x, p.y);
    await page.mouse.down({ clickCount: 1 });
    await page.mouse.up({ clickCount: 1 });
    await page.mouse.move(p.x + dx, p.y);
    await page.mouse.down({ clickCount: 2 });
    await page.mouse.up({ clickCount: 2 });
}

// The map and the controls under it fit in the window at once.
test.use({ viewport: { width: 1440, height: 1000 } });

test('map: a route is drawn and finished with the buttons under the map', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Route tekenen met knoppen');

    // The Geoman toolbar is gone from the route map; the zoom buttons stay.
    await expect(kaart.locator('.leaflet-pm-toolbar')).toHaveCount(0);
    await expect(kaart.locator('.leaflet-control-zoom-in')).toBeVisible();

    await expect(uitleg(page)).toContainText('Route tekenen');
    await knop(page, 'Route tekenen').click();
    await expect(uitleg(page)).toContainText('beginpunt');
    await expect(knop(page, 'Route afronden')).toBeDisabled();
    await expect(knop(page, 'Laatste punt ongedaan maken')).toBeDisabled();

    await klikPunten(page, kaart, [[0.25, 0.5]]);
    await expect(uitleg(page)).toContainText('volgende punt');
    await expect(knop(page, 'Route afronden')).toBeDisabled();
    await expect(knop(page, 'Laatste punt ongedaan maken')).toBeEnabled();

    await klikPunten(page, kaart, [[0.4, 0.35], [0.55, 0.55]]);
    await expect(uitleg(page)).toContainText('Route afronden');
    await expect(knop(page, 'Route afronden')).toBeEnabled();
    // The hint next to the cursor names the last point, not any point.
    await expect(kaart.locator('.leaflet-tooltip')).toContainText('Klik op het laatste punt of dubbelklik');
    const zoom = (await toestand(kaart)).zoom;

    await knop(page, 'Route afronden').click();
    const na = await toestand(kaart);
    expect(na.tekenen).toBe(false);
    expect(na.zoom).toBe(zoom);
    expect(na.routesOpKaart).toHaveLength(1);
    expect(na.routesOpKaart[0]).toHaveLength(3);
    await verwachtStateGelijkAanKaart(kaart, 1);

    // A route that was just finished can be adjusted right away. Every
    // change is saved already, so the help text asks for no further step.
    await expect(uitleg(page)).toHaveText('Je route is afgerond. Wil je nog een punt verplaatsen? Sleep het naar de goede plek. Het laatste punt weghalen kan met ‘Laatste punt verwijderen’.');
    await expect(hoekpunten(kaart)).toHaveCount(3);
    await expect(knop(page, 'Nog een route tekenen')).toBeVisible();
    await expect(knop(page, 'Klaar met aanpassen')).toBeVisible();
    await expect(knop(page, 'Route verwijderen')).toBeVisible();

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: a double click or a click on the last point finishes a route without zooming', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(180_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Route afronden met dubbelklik');

    // Each case draws two points and then finishes on a third spot. The
    // routes are drawn at different heights so they do not cross.
    const gevallen = [
        ['double click on a new end point', 0.2, async (p) => page.mouse.dblclick(p.x, p.y)],
        ['double click with the second click 3px off', 0.3, async (p) => dubbelklikVerschoven(page, p, 3)],
        ['double click with the second click 6px off', 0.4, async (p) => dubbelklikVerschoven(page, p, 6)],
        ['double click with the second click 10px off', 0.5, async (p) => dubbelklikVerschoven(page, p, 10)],
        ['double click with 4px jitter during the second press', 0.6, async (p) => {
            await page.mouse.move(p.x, p.y);
            await page.mouse.down({ clickCount: 1 });
            await page.mouse.up({ clickCount: 1 });
            await page.mouse.down({ clickCount: 2 });
            await page.mouse.move(p.x + 4, p.y, { steps: 2 });
            await page.mouse.up({ clickCount: 2 });
        }],
        ['a click on the last point', 0.7, async (p) => {
            await page.mouse.click(p.x, p.y);
            await page.waitForTimeout(700);
            await page.mouse.click(p.x, p.y);
        }],
    ];

    let routes = 0;
    for (const [naam, hoogte, rondAf] of gevallen) {
        await knop(page, routes === 0 ? 'Route tekenen' : 'Nog een route tekenen').click();
        await klikPunten(page, kaart, [[0.2, hoogte], [0.4, hoogte]]);
        const voor = await toestand(kaart);
        expect(voor.puntenInTekening, naam).toBe(2);

        const box = await kaartBox(kaart);
        await rondAf(punt(box, 0.6, hoogte));
        routes++;

        await expect.poll(async () => (await toestand(kaart)).tekenen, { message: naam }).toBe(false);
        await page.waitForTimeout(600);
        const na = await toestand(kaart);
        expect(na.zoom, `${naam}: the map must not zoom`).toBe(voor.zoom);
        expect(na.routesOpKaart, naam).toHaveLength(routes);
        expect(na.routesOpKaart[routes - 1], `${naam}: no extra point`).toHaveLength(3);
        await verwachtStateGelijkAanKaart(kaart, routes);
    }

    // Outside drawing, a double click zooms the map as before.
    const box = await kaartBox(kaart);
    const zoom = (await toestand(kaart)).zoom;
    const leeg = punt(box, 0.85, 0.85);
    await page.mouse.dblclick(leeg.x, leeg.y);
    await expect.poll(async () => (await toestand(kaart)).zoom).toBe(zoom + 1);

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: a route can end on a point of another route', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Route eindigt op een andere route');

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35], [0.55, 0.55]]);
    await knop(page, 'Route afronden').click();
    await verwachtStateGelijkAanKaart(kaart, 1);
    const eerste = (await toestand(kaart)).routesOpKaart[0];
    // The first route is in vertex editing now.
    await expect(hoekpunten(kaart)).toHaveCount(3);

    // The second route ends with a double click on the end point of the first.
    await knop(page, 'Nog een route tekenen').click();
    await expect(hoekpunten(kaart)).toHaveCount(0);
    await klikPunten(page, kaart, [[0.7, 0.3], [0.8, 0.5]]);
    const voor = await toestand(kaart);
    const box = await kaartBox(kaart);
    const eindpunt = punt(box, 0.55, 0.55);
    await page.mouse.dblclick(eindpunt.x, eindpunt.y);

    await expect.poll(async () => (await toestand(kaart)).tekenen).toBe(false);
    await page.waitForTimeout(600);
    const na = await toestand(kaart);
    expect(na.zoom).toBe(voor.zoom);
    expect(na.routesOpKaart).toHaveLength(2);
    expect(na.routesOpKaart[0]).toEqual(eerste);
    expect(na.routesOpKaart[1]).toHaveLength(3);
    await verwachtStateGelijkAanKaart(kaart, 2);
    // Both routes can be adjusted again.
    await expect(hoekpunten(kaart)).toHaveCount(6);

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: the last point is undone and routes are removed after a confirmation', { tag: '@smoke' }, async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Route ongedaan maken en verwijderen');

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35], [0.55, 0.55]]);
    expect((await toestand(kaart)).puntenInTekening).toBe(3);

    await knop(page, 'Laatste punt ongedaan maken').click();
    expect((await toestand(kaart)).puntenInTekening).toBe(2);
    await knop(page, 'Laatste punt ongedaan maken').click();
    await knop(page, 'Laatste punt ongedaan maken').click();
    // Undoing the first point keeps the drawing going, without points.
    let t = await toestand(kaart);
    expect(t.tekenen).toBe(true);
    expect(t.puntenInTekening).toBe(0);
    await expect(uitleg(page)).toContainText('beginpunt');
    await expect(knop(page, 'Laatste punt ongedaan maken')).toBeDisabled();

    // Removing the route being drawn asks first; cancelling keeps drawing.
    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35]]);
    await knop(page, 'Route verwijderen').click();
    await expect(bevestiging(page)).toBeVisible();
    await bevestiging(page).getByRole('button', { name: 'Annuleren' }).click();
    await expect(bevestiging(page)).toBeHidden();
    t = await toestand(kaart);
    expect(t.tekenen).toBe(true);
    expect(t.puntenInTekening).toBe(2);
    await knop(page, 'Route verwijderen').click();
    await bevestiging(page).getByRole('button', { name: 'Verwijderen' }).click();
    t = await toestand(kaart);
    expect(t.tekenen).toBe(false);
    expect(t.routesOpKaart).toHaveLength(0);
    await expect(knop(page, 'Route tekenen')).toBeVisible();

    // Two finished routes: each gets its own remove button in a list.
    for (const hoogte of [0.3, 0.6]) {
        await knop(page, /^(Nog een route tekenen|Route tekenen)$/).click();
        await klikPunten(page, kaart, [[0.2, hoogte], [0.4, hoogte], [0.6, hoogte]]);
        await knop(page, 'Route afronden').click();
    }
    await verwachtStateGelijkAanKaart(kaart, 2);
    const tweede = (await toestand(kaart)).routesOpKaart[1];
    const lijst = page.locator('[data-route-draw-list]');
    await expect(lijst.getByRole('listitem')).toHaveCount(2);
    await expect(knop(page, 'Route verwijderen')).toBeHidden();

    await lijst.getByRole('button', { name: 'Route 1 verwijderen' }).click();
    await expect(bevestiging(page)).toContainText('Route 1 verwijderen?');
    await bevestiging(page).getByRole('button', { name: 'Verwijderen' }).click();
    await verwachtStateGelijkAanKaart(kaart, 1);
    expect((await toestand(kaart)).routesOpKaart[0]).toEqual(tweede);
    await expect(lijst).toBeHidden();

    await knop(page, 'Route verwijderen').click();
    await bevestiging(page).getByRole('button', { name: 'Verwijderen' }).click();
    await verwachtStateGelijkAanKaart(kaart, 0);
    await expect(uitleg(page)).toContainText('Route tekenen');

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: zooming in and out while drawing keeps the drawing', async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Zoomen tijdens tekenen');

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.3, 0.5]]);
    const start = await toestand(kaart);

    // The zoom buttons.
    await kaart.locator('.leaflet-control-zoom-in').click();
    await expect.poll(async () => (await toestand(kaart)).zoom).toBe(start.zoom + 1);
    // Let the zoom animation end first; Leaflet skips a zoom during one.
    await page.waitForTimeout(600);
    await kaart.locator('.leaflet-control-zoom-out').click();
    await expect.poll(async () => (await toestand(kaart)).zoom).toBe(start.zoom);
    let t = await toestand(kaart);
    expect(t.tekenen).toBe(true);
    expect(t.puntenInTekening).toBe(1);

    // The scroll wheel.
    const box = await kaartBox(kaart);
    const midden = punt(box, 0.5, 0.5);
    await page.mouse.move(midden.x, midden.y);
    await page.mouse.wheel(0, -400);
    await expect.poll(async () => (await toestand(kaart)).zoom).toBeGreaterThan(start.zoom);
    await page.waitForTimeout(500);
    t = await toestand(kaart);
    expect(t.tekenen).toBe(true);
    expect(t.puntenInTekening).toBe(1);

    await klikPunten(page, kaart, [[0.6, 0.4]]);
    await knop(page, 'Route afronden').click();
    t = await toestand(kaart);
    expect(t.routesOpKaart).toHaveLength(1);
    expect(t.routesOpKaart[0]).toHaveLength(2);
    await verwachtStateGelijkAanKaart(kaart, 1);

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: routes survive a render of the form and a reload, and can be adjusted', async ({ page }) => {
    test.setTimeout(150_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarRouteKaart(page, 'Route na herladen');

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35], [0.55, 0.55]]);
    await knop(page, 'Route afronden').click();
    await verwachtStateGelijkAanKaart(kaart, 1);

    // A field next to the map that sends every keystroke makes Livewire
    // render the form; the map and its controls are left alone.
    const naamVeld = page.locator(endsWithSelector('input', 'data.naamVanDeRoute')).first();
    await naamVeld.fill('Rondje door het park');
    await page.waitForLoadState('networkidle');
    await expect(uitleg(page)).toContainText('Je route is afgerond');
    await expect(hoekpunten(kaart)).toHaveCount(3);
    await verwachtStateGelijkAanKaart(kaart, 1);

    await page.reload({ waitUntil: 'networkidle' });
    kaart = await wachtOpKaart(page);
    await expect.poll(async () => (await toestand(kaart)).routesOpKaart.length).toBe(1);
    await expect(uitleg(page)).toContainText('Route aanpassen');
    await expect(hoekpunten(kaart)).toHaveCount(0);

    // Adjust: drag the middle point of the route.
    await knop(page, 'Route aanpassen').click();
    await expect(hoekpunten(kaart)).toHaveCount(3);
    await expect(uitleg(page)).toContainText('Sleep het naar de goede plek');
    await expect(uitleg(page)).toContainText('Klaar? Klik op ‘Klaar met aanpassen’.');
    const voor = (await toestand(kaart)).routesOpKaart[0];
    await kaartBox(kaart);
    const hoekpunt = await hoekpunten(kaart).nth(1).boundingBox();
    await page.mouse.move(hoekpunt.x + hoekpunt.width / 2, hoekpunt.y + hoekpunt.height / 2);
    await page.mouse.down();
    await page.mouse.move(hoekpunt.x + 60, hoekpunt.y + 40, { steps: 8 });
    await page.mouse.up();
    await expect.poll(async () => JSON.stringify((await toestand(kaart)).routesOpKaart[0])).not.toBe(JSON.stringify(voor));
    await verwachtStateGelijkAanKaart(kaart, 1);

    await knop(page, 'Klaar met aanpassen').click();
    await expect(hoekpunten(kaart)).toHaveCount(0);
    await expect(knop(page, 'Route aanpassen')).toBeVisible();

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test.describe('touch', () => {
    test.use({ hasTouch: true });

    test('map: a route is drawn by tapping, and finished with the button or a tap on the last point', { tag: '@smoke' }, async ({ page }) => {
        test.setTimeout(150_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarRouteKaart(page, 'Route tekenen met tikken');

        const tik = async (fx, fy) => {
            const box = await kaartBox(kaart);
            const p = punt(box, fx, fy);
            await page.touchscreen.tap(p.x, p.y);
            await page.waitForTimeout(500);
        };

        // Finished with the button.
        await knop(page, 'Route tekenen').tap();
        await tik(0.25, 0.4);
        await tik(0.45, 0.3);
        await tik(0.6, 0.45);
        const zoom = (await toestand(kaart)).zoom;
        await knop(page, 'Route afronden').tap();
        let t = await toestand(kaart);
        expect(t.tekenen).toBe(false);
        expect(t.routesOpKaart).toHaveLength(1);
        expect(t.routesOpKaart[0]).toHaveLength(3);

        // Finished with a tap on the last point.
        await knop(page, 'Nog een route tekenen').tap();
        await tik(0.25, 0.7);
        await tik(0.45, 0.6);
        await tik(0.6, 0.75);
        await page.waitForTimeout(300);
        await tik(0.6, 0.75);
        await expect.poll(async () => (await toestand(kaart)).tekenen).toBe(false);
        t = await toestand(kaart);
        expect(t.zoom).toBe(zoom);
        expect(t.routesOpKaart).toHaveLength(2);
        expect(t.routesOpKaart[1]).toHaveLength(3);
        await verwachtStateGelijkAanKaart(kaart, 2);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });

    test('map: a pinch zooms the map while drawing and keeps the drawing', async ({ page, browserName }) => {
        test.skip(browserName !== 'chromium', 'the pinch is sent through the Chromium DevTools protocol');
        test.setTimeout(120_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarRouteKaart(page, 'Knijpzoom tijdens tekenen');

        await knop(page, 'Route tekenen').tap();
        const box = await kaartBox(kaart);
        const eerste = punt(box, 0.3, 0.5);
        await page.touchscreen.tap(eerste.x, eerste.y);
        await page.waitForTimeout(500);
        const start = await toestand(kaart);
        expect(start.puntenInTekening).toBe(1);

        // Two fingers move apart around the middle of the map.
        const cdp = await page.context().newCDPSession(page);
        const midden = punt(box, 0.5, 0.5);
        const vingers = (afstand) => [
            { x: midden.x - afstand, y: midden.y, id: 1 },
            { x: midden.x + afstand, y: midden.y, id: 2 },
        ];
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: vingers(30) });
        for (let afstand = 40; afstand <= 160; afstand += 20) {
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: vingers(afstand) });
            await page.waitForTimeout(30);
        }
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

        await expect.poll(async () => (await toestand(kaart)).zoom, { timeout: 5_000 }).toBeGreaterThan(start.zoom);
        await page.waitForTimeout(500);
        const t = await toestand(kaart);
        expect(t.tekenen).toBe(true);
        expect(t.puntenInTekening).toBe(1);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });
});

test('map: keyboard focus moves on when the start and finish buttons hide', async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    const kaart = await naarRouteKaart(page, 'Route tekenen met toetsenbord');

    // Route tekenen hides itself; focus goes to the button that stops drawing.
    await knop(page, 'Route tekenen').focus();
    await page.keyboard.press('Enter');
    await expect(knop(page, 'Route afronden')).toBeVisible();
    await expect(knop(page, 'Stoppen met tekenen')).toBeFocused();

    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35], [0.55, 0.55]]);

    // Route afronden hides itself; focus goes to the button for the next route.
    await knop(page, 'Route afronden').focus();
    await page.keyboard.press('Enter');
    await verwachtStateGelijkAanKaart(kaart, 1);
    await expect(knop(page, 'Nog een route tekenen')).toBeFocused();
    // Saving the route disables the buttons for a moment; the focus stays.
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(500);
    await expect(knop(page, 'Nog een route tekenen')).toBeFocused();

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: a map shown again after unchecking the route handles each action once', async ({ page }) => {
    test.setTimeout(120_000);
    const fouten = verzamelFouten(page);
    await naarRouteKaart(page, 'Route na opnieuw aanvinken');

    // Uncheck and check the route again: the form builds a new map.
    await page.getByRole('checkbox', { name: /Op een route/i }).uncheck();
    await expect(page.locator('[data-route-draw-controls]')).toHaveCount(0);
    await page.getByRole('checkbox', { name: /Op een route/i }).check();
    const kaart = await wachtOpKaart(page);

    // One action must bring one state update for this map, not one from the
    // old map as well.
    const updates = await page.evaluate(async () => {
        const statePath = window.Alpine.$data(document.querySelector('[data-route-draw-controls]')).statePath;
        let count = 0;
        const counter = (e) => {
            if (e.detail && e.detail.statePath === statePath) count++;
        };
        window.addEventListener('route-draw-state', counter);
        window.dispatchEvent(new CustomEvent('route-draw-action', { detail: { statePath, action: 'sync' } }));
        await new Promise((resolve) => setTimeout(resolve, 200));
        window.removeEventListener('route-draw-state', counter);

        return count;
    });
    expect(updates).toBe(1);

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.25, 0.5], [0.4, 0.35], [0.55, 0.55]]);
    await knop(page, 'Route afronden').click();
    await verwachtStateGelijkAanKaart(kaart, 1);

    // A remove action only takes a whole number within the routes.
    await page.evaluate(() => {
        const statePath = window.Alpine.$data(document.querySelector('[data-route-draw-controls]')).statePath;
        for (const index of ['0', 1, -1, 0.5, null]) {
            window.dispatchEvent(new CustomEvent('route-draw-action', { detail: { statePath, action: 'remove', index } }));
        }
    });
    await page.waitForTimeout(500);
    await verwachtStateGelijkAanKaart(kaart, 1);

    expect(fouten, fouten.join('\n')).toEqual([]);
});

/**
 * The flow an organiser reported: draw a short route and finish it with a
 * double click on a page that was just opened, remove it, and do that again
 * a few times, also after a reload and after logging in again. Each round
 * must behave the same as the first.
 */
async function tekenRouteMetDubbelklik(page, kaart, hoogte) {
    const voor = await toestand(kaart);
    await bediening(page).locator('[data-route-draw-action="start"]').click();
    await klikPunten(page, kaart, [[0.25, hoogte], [0.4, hoogte - 0.1]]);
    const box = await kaartBox(kaart);
    const eind = punt(box, 0.55, hoogte);
    await page.mouse.dblclick(eind.x, eind.y);
    await page.waitForTimeout(400);
    const na = await toestand(kaart);
    expect(na.tekenen, 'the double click finishes the route').toBe(false);
    expect(na.zoom, 'the double click does not zoom').toBe(voor.zoom);
    expect(na.routesOpKaart).toHaveLength(voor.routesOpKaart.length + 1);
    expect(na.routesOpKaart.at(-1), 'the route has the three points').toHaveLength(3);
    await verwachtStateGelijkAanKaart(kaart, voor.routesOpKaart.length + 1);
}

async function verwijderEnigeRoute(page, kaart) {
    await knop(page, 'Route verwijderen').click();
    await bevestiging(page).getByRole('button', { name: 'Verwijderen' }).click();
    await expect(bevestiging(page)).toBeHidden();
    await verwachtStateGelijkAanKaart(kaart, 0);
    await expect(knop(page, 'Route tekenen')).toBeVisible();
}

async function tekenEnVerwijderHerhaald(page, kaart, keer) {
    for (let ronde = 1; ronde <= keer; ronde++) {
        await test.step(`round ${ronde}: draw, finish with a double click, remove`, async () => {
            await tekenRouteMetDubbelklik(page, kaart, 0.5);
            await verwijderEnigeRoute(page, kaart);
        });
    }
}

test.describe('tester flow', () => {
    test('map: on a fresh form a double click finishes the first route, and draw and remove repeat', async ({ page }) => {
        test.setTimeout(180_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarRouteKaart(page, 'Testerverloop vers formulier');

        await tekenEnVerwijderHerhaald(page, kaart, 4);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });

    test('map: draw and remove keep working after a reload', async ({ page }) => {
        test.setTimeout(180_000);
        const fouten = verzamelFouten(page);
        let kaart = await naarRouteKaart(page, 'Testerverloop na herladen');

        const getekend = opgeslagen(page);
        await tekenRouteMetDubbelklik(page, kaart, 0.5);
        await getekend;
        await page.reload({ waitUntil: 'networkidle' });
        kaart = await wachtOpKaart(page);
        await expect.poll(async () => (await toestand(kaart)).routesOpKaart.length).toBe(1);
        await verwijderEnigeRoute(page, kaart);

        await tekenEnVerwijderHerhaald(page, kaart, 3);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });

    test('map: with two routes, one and then the other is removed', async ({ page }) => {
        test.setTimeout(180_000);
        const fouten = verzamelFouten(page);
        const kaart = await naarRouteKaart(page, 'Testerverloop twee routes');

        await tekenRouteMetDubbelklik(page, kaart, 0.35);
        await tekenRouteMetDubbelklik(page, kaart, 0.7);
        const tweede = (await toestand(kaart)).routesOpKaart[1];

        const lijst = page.locator('[data-route-draw-list]');
        await lijst.getByRole('button', { name: 'Route 1 verwijderen' }).click();
        await bevestiging(page).getByRole('button', { name: 'Verwijderen' }).click();
        await verwachtStateGelijkAanKaart(kaart, 1);
        expect((await toestand(kaart)).routesOpKaart[0]).toEqual(tweede);

        await verwijderEnigeRoute(page, kaart);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });
});

test.describe('tester flow with its own login', () => {
    // A session of its own, so logging out leaves the shared session alone.
    test.use({ storageState: { cookies: [], origins: [] } });

    test('map: draw and remove keep working after logging out and in again', async ({ page }) => {
        test.setTimeout(240_000);
        const fouten = verzamelFouten(page);
        let kaart = await naarRouteKaart(page, 'Testerverloop opnieuw inloggen');

        await tekenEnVerwijderHerhaald(page, kaart, 1);
        const getekend = opgeslagen(page);
        await tekenRouteMetDubbelklik(page, kaart, 0.5);
        await getekend;

        // Log out the way the user menu does, then log in again.
        await page.locator('form[action$="/logout"]').first().evaluate((form) => form.submit());
        await page.waitForURL(/\/login/, { timeout: 15_000 });

        kaart = await naarRouteKaart(page, 'Testerverloop opnieuw inloggen');
        await tekenEnVerwijderHerhaald(page, kaart, 3);

        expect(fouten, fouten.join('\n')).toEqual([]);
    });
});

test('map: the last point of a finished route is removed while adjusting it', async ({ page }) => {
    test.setTimeout(180_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarRouteKaart(page, 'Laatste punt van een route verwijderen');

    await knop(page, 'Route tekenen').click();
    await klikPunten(page, kaart, [[0.2, 0.5], [0.35, 0.35], [0.5, 0.55], [0.65, 0.4]]);
    await knop(page, 'Route afronden').click();
    await verwachtStateGelijkAanKaart(kaart, 1);
    const getekend = (await toestand(kaart)).routesOpKaart[0];
    expect(getekend).toHaveLength(4);

    // A route that was just finished is in edit mode; the help text names
    // the button.
    await expect(uitleg(page)).toContainText('Laatste punt verwijderen');
    await expect(knop(page, 'Laatste punt verwijderen')).toBeEnabled();
    await knop(page, 'Laatste punt verwijderen').click();
    await verwachtStateGelijkAanKaart(kaart, 1);
    expect((await toestand(kaart)).routesOpKaart[0]).toEqual(getekend.slice(0, 3));
    await expect(hoekpunten(kaart)).toHaveCount(3);

    const korter = opgeslagen(page);
    await knop(page, 'Laatste punt verwijderen').click();
    await korter;
    await verwachtStateGelijkAanKaart(kaart, 1);
    expect((await toestand(kaart)).routesOpKaart[0]).toEqual(getekend.slice(0, 2));
    // A line keeps at least two points.
    await expect(knop(page, 'Laatste punt verwijderen')).toBeDisabled();

    // The shorter route is what the form stored.
    await page.reload({ waitUntil: 'networkidle' });
    kaart = await wachtOpKaart(page);
    await expect.poll(async () => (await toestand(kaart)).routesOpKaart.length).toBe(1);
    await verwachtStateGelijkAanKaart(kaart, 1);
    expect((await toestand(kaart)).routesOpKaart[0]).toEqual(getekend.slice(0, 2));

    // The button only shows while adjusting.
    await expect(knop(page, 'Laatste punt verwijderen')).toBeHidden();
    await knop(page, 'Route aanpassen').click();
    await expect(knop(page, 'Laatste punt verwijderen')).toBeVisible();
    await expect(knop(page, 'Laatste punt verwijderen')).toBeDisabled();
    await expect(uitleg(page)).toContainText('Laatste punt verwijderen');
    await knop(page, 'Klaar met aanpassen').click();
    await expect(knop(page, 'Laatste punt verwijderen')).toBeHidden();

    expect(fouten, fouten.join('\n')).toEqual([]);
});

test('map: with two routes the last point is removed from the chosen route only', async ({ page }) => {
    test.setTimeout(180_000);
    const fouten = verzamelFouten(page);
    let kaart = await naarRouteKaart(page, 'Laatste punt bij twee routes');

    for (const hoogte of [0.3, 0.6]) {
        await bediening(page).locator('[data-route-draw-action="start"]').click();
        await klikPunten(page, kaart, [[0.2, hoogte], [0.4, hoogte], [0.6, hoogte]]);
        await knop(page, 'Route afronden').click();
    }
    await verwachtStateGelijkAanKaart(kaart, 2);
    const [eerste, tweede] = (await toestand(kaart)).routesOpKaart;

    const lijst = page.locator('[data-route-draw-list]');

    // Pointing at a row highlights its route, and only while pointing.
    const kleur = (index) => kaart.evaluate((el, i) => el.__featureGroup.getLayers()[i].options.color, index);
    const gewoon = await kleur(0);
    await lijst.getByRole('listitem').first().hover();
    await expect.poll(() => kleur(0)).toBe('#f59e0b');
    await page.mouse.move(5, 5);
    await expect.poll(() => kleur(0)).toBe(gewoon);

    const korter = opgeslagen(page);
    await lijst.getByRole('button', { name: 'Laatste punt verwijderen, route 2' }).click();
    await korter;
    await verwachtStateGelijkAanKaart(kaart, 2);
    let routes = (await toestand(kaart)).routesOpKaart;
    expect(routes[0]).toEqual(eerste);
    expect(routes[1]).toEqual(tweede.slice(0, 2));
    await expect(lijst.getByRole('button', { name: 'Laatste punt verwijderen, route 2' })).toBeDisabled();
    await expect(lijst.getByRole('button', { name: 'Laatste punt verwijderen, route 1' })).toBeEnabled();

    await page.reload({ waitUntil: 'networkidle' });
    kaart = await wachtOpKaart(page);
    await expect.poll(async () => (await toestand(kaart)).routesOpKaart.length).toBe(2);
    routes = (await toestand(kaart)).routesOpKaart;
    expect(routes[0]).toEqual(eerste);
    expect(routes[1]).toEqual(tweede.slice(0, 2));
    await verwachtStateGelijkAanKaart(kaart, 2);

    expect(fouten, fouten.join('\n')).toEqual([]);
});
