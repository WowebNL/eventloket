import { test, expect, request as playwrightRequest } from '@playwright/test';
import { loginAlsOrganiser } from './helpers/login.mjs';
import { volgLivewire, livewireRustig } from './helpers/livewire.mjs';

/**
 * Point maps: a change is saved right away, and an erased point counts as
 * empty for "required".
 *
 * The point maps sit inside a Repeater item on the permit steps. The seed has
 * no municipality boundaries, so the wizard cannot be clicked through to
 * those steps; a test-only endpoint gives the organiser a draft with the
 * answers that show the map, opened on that step.
 *
 * Every change is followed by `livewireRustig()` and then an immediate
 * reload: the reload is what lost the change, because a map change within
 * ten seconds of the previous save was not saved.
 */

const ORGANISER = 'noah.degraaf@example.net';
const KENMERKEN = '661aabb7-e927-4a75-8d95-0a665c5d83fe';
const VOORZIENINGEN = 'f4e91db5-fd74-4eba-b818-96ed2cc07d84';
const DOORGANG = '[wire\\:key^="osm-map-picker-data.welkeDoorgangenWiltUAfsluiten"]';

test.beforeEach(({}, testInfo) => testInfo.setTimeout(120_000));

async function seedDraft(step, values) {
    const ctx = await playwrightRequest.newContext({ baseURL: process.env.EF_BASE_URL || 'http://localhost' });
    await ctx.post('/_test/reset-draft', { form: { email: ORGANISER }, timeout: 10_000 });
    const resp = await ctx.post('/_test/seed-draft-on-step', { data: { email: ORGANISER, step, values }, timeout: 10_000 });
    expect(resp.ok(), 'the seed endpoint must create a draft').toBeTruthy();
    const { draft } = await resp.json();
    await ctx.dispose();

    return draft;
}

async function openStep(page, draft, step) {
    const tenant = new URL(page.url()).pathname.split('/')[2];
    await page.goto(`/organiser/${tenant}/aanvraag/${draft}`);
    await page.waitForLoadState('networkidle');
    await page.evaluate((key) => {
        const wizard = window.Alpine.$data(document.querySelector('[x-data*="verticalWizardComponent"]'));
        wizard.step = wizard.getSteps().find((s) => s.key.endsWith(key)).key;
    }, step);
    await livewireRustig(page);
}

/** Opens the "Positie van de doorgang" map, adding a passage when there is none. */
async function openPassageMap(page, draft, { add = true } = {}) {
    await openStep(page, draft, KENMERKEN);
    if (add && await page.locator(`${DOORGANG}:visible`).count() === 0) {
        await page.getByRole('button', { name: 'Wilt u nog een afsluiting toevoegen?' }).click();
        await livewireRustig(page);
    }
    const host = page.locator(`${DOORGANG}:visible`).first();
    await host.waitFor();
    await page.waitForFunction((sel) => {
        const el = document.querySelector(`${sel} [x-ref=map]`);
        return el && el.__featureGroup;
    }, DOORGANG);
    await host.scrollIntoViewIfNeeded();
    const statePath = (await host.getAttribute('wire:key')).replace(/^osm-map-picker-/, '');

    return { host, statePath };
}

/**
 * The points on the map and in the Livewire state, rounded to five decimals.
 * The map can differ from the state in the last decimal after a redraw, so
 * compare positions on the state and only count the points on the map.
 */
async function points(page, statePath) {
    return page.evaluate((sp) => {
        const host = document.querySelector(`[wire\\:key="osm-map-picker-${sp}"]`);
        const el = host.querySelector('[x-ref=map]');
        const value = window.Livewire.find(host.closest('[wire\\:id]').getAttribute('wire:id')).get(sp);
        const round = (n) => Number(Number(n).toFixed(5));

        return {
            kaart: el.__featureGroup.getLayers().filter((l) => l.getLatLng).map((l) => [round(l.getLatLng().lng), round(l.getLatLng().lat)]),
            state: ((value && value.geojson && value.geojson.features) || []).map((f) => f.geometry.coordinates.map(round)),
        };
    }, statePath);
}

function tool(host, title) {
    return host.locator(`[title="${title}"]`).first();
}

async function clickMap(page, host, fx, fy) {
    const box = await host.locator('[x-ref=map]').boundingBox();
    await page.mouse.click(box.x + box.width * fx, box.y + box.height * fy);
}

async function placePoints(page, host, spots) {
    await tool(host, 'Plaats Marker').click();
    for (const [fx, fy] of spots) {
        await clickMap(page, host, fx, fy);
        await livewireRustig(page);
    }
    await tool(host, 'Plaats Marker').click();
}

async function reloadPassageMap(page, draft) {
    await page.reload();
    const map = await openPassageMap(page, draft, { add: false });
    // The map draws the shapes from the state once it is ready.
    await expect.poll(async () => {
        const now = await points(page, map.statePath);
        return now.kaart.length === now.state.length;
    }, { timeout: 5_000 }).toBe(true);

    return map;
}

const passageAnswers = { kruisAanWatVanToepassingIsVoorUwEvenementX: ['A10'] };

test.describe('point map, mouse', () => {
    test('an erased point stays erased after a reload @smoke', async ({ page }) => {
        volgLivewire(page);
        await loginAlsOrganiser(page);
        const draft = await seedDraft(KENMERKEN, passageAnswers);
        const { host, statePath } = await openPassageMap(page, draft);

        await placePoints(page, host, [[0.4, 0.5]]);
        expect((await points(page, statePath)).state).toHaveLength(1);

        await tool(host, 'Verwijder').click();
        await host.locator('.leaflet-marker-icon').first().click();
        await tool(host, 'Verwijder').click();
        await livewireRustig(page);
        expect(await points(page, statePath)).toEqual({ kaart: [], state: [] });

        const reloaded = await reloadPassageMap(page, draft);
        expect(await points(page, reloaded.statePath)).toEqual({ kaart: [], state: [] });
    });

    test('a dragged point stays where it was dragged to after a reload', async ({ page }) => {
        volgLivewire(page);
        await loginAlsOrganiser(page);
        const draft = await seedDraft(KENMERKEN, passageAnswers);
        const { host, statePath } = await openPassageMap(page, draft);

        // The point can be dragged while the marker tool is on.
        await tool(host, 'Plaats Marker').click();
        await clickMap(page, host, 0.4, 0.5);
        await livewireRustig(page);
        const before = await points(page, statePath);

        const icon = await host.locator('.leaflet-marker-icon').first().boundingBox();
        await page.mouse.move(icon.x + icon.width / 2, icon.y + icon.height - 4);
        await page.mouse.down();
        await page.mouse.move(icon.x + icon.width / 2 + 40, icon.y + icon.height + 6, { steps: 8 });
        await page.mouse.move(icon.x + icon.width / 2 + 80, icon.y + icon.height + 16, { steps: 8 });
        await page.mouse.up();
        await livewireRustig(page);
        const after = await points(page, statePath);
        expect(after.state).toHaveLength(1);
        expect(after.state[0]).not.toEqual(before.state[0]);

        const reloaded = await reloadPassageMap(page, draft);
        const now = await points(page, reloaded.statePath);
        expect(now.state).toEqual(after.state);
        expect(now.kaart).toHaveLength(1);
    });

    test('several points on one map are kept after a reload', async ({ page }) => {
        volgLivewire(page);
        await loginAlsOrganiser(page);
        const draft = await seedDraft(KENMERKEN, passageAnswers);
        const { host, statePath } = await openPassageMap(page, draft);

        await placePoints(page, host, [[0.3, 0.5], [0.6, 0.5]]);
        const placed = await points(page, statePath);
        expect(placed.state).toHaveLength(2);

        const reloaded = await reloadPassageMap(page, draft);
        const now = await points(page, reloaded.statePath);
        expect(now.state).toEqual(placed.state);
        expect(now.kaart).toHaveLength(2);
    });

    test('Next with an erased required point shows that the point is required @smoke', async ({ page }) => {
        volgLivewire(page);
        await loginAlsOrganiser(page);
        const draft = await seedDraft(KENMERKEN, passageAnswers);
        const { host, statePath } = await openPassageMap(page, draft);

        await placePoints(page, host, [[0.4, 0.5]]);
        await tool(host, 'Verwijder').click();
        await host.locator('.leaflet-marker-icon').first().click();
        await tool(host, 'Verwijder').click();
        await livewireRustig(page);
        expect((await points(page, statePath)).state).toEqual([]);

        await page.getByRole('button', { name: 'Volgende' }).click();
        await livewireRustig(page);

        await expect(page.getByText('Positie van de doorgang is verplicht.')).toBeVisible({ timeout: 10_000 });
        const step = await page.evaluate(() => window.Alpine.$data(document.querySelector('[x-data*="verticalWizardComponent"]')).step);
        expect(step).toContain(KENMERKEN);
    });
});

test.describe('point map, touch', () => {
    test.use({ viewport: { width: 412, height: 915 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2.625 });

    test('a point erased with a tap stays erased after a reload', async ({ page }) => {
        volgLivewire(page);
        await loginAlsOrganiser(page);
        const draft = await seedDraft(KENMERKEN, passageAnswers);
        const { host, statePath } = await openPassageMap(page, draft);

        await tool(host, 'Plaats Marker').tap();
        const box = await host.locator('[x-ref=map]').boundingBox();
        await page.touchscreen.tap(box.x + box.width * 0.4, box.y + box.height * 0.5);
        await livewireRustig(page);
        await tool(host, 'Plaats Marker').tap();
        expect((await points(page, statePath)).state).toHaveLength(1);

        await tool(host, 'Verwijder').tap();
        const icon = await host.locator('.leaflet-marker-icon').first().boundingBox();
        await page.touchscreen.tap(icon.x + icon.width / 2, icon.y + icon.height / 2);
        await livewireRustig(page);
        expect(await points(page, statePath)).toEqual({ kaart: [], state: [] });

        const reloaded = await reloadPassageMap(page, draft);
        expect(await points(page, reloaded.statePath)).toEqual({ kaart: [], state: [] });
    });
});

test('staff staying overnight shows the map for their overnight stay', async ({ page }) => {
    volgLivewire(page);
    await loginAlsOrganiser(page);
    const draft = await seedDraft(VOORZIENINGEN, {
        welkeVoorzieningenZijnAanwezigBijUwEvenement: ['A17'],
        isErSprakeVanOvernachtenDoorPubliekDeelnemers: 'Nee',
        isErSprakeVanOvernachtenDoorPubliekDeelnemers1: 'Ja',
    });
    await openStep(page, draft, VOORZIENINGEN);

    await expect(page.getByText('Op welke locatie of locaties is er sprake van overnachten door personeel/organisatie?')).toBeVisible({ timeout: 10_000 });
    await page.getByRole('button', { name: 'Nog een locatie toevoegen' }).first().click();
    await livewireRustig(page);
    await expect(page.locator('[wire\\:key^="osm-map-picker-data.opWelkeLocatieOfLocatiesIsErSprakeVanOvernachtenDoorPersoneelOrganisatie2"]:visible')).toHaveCount(1);
});

test('a reloaded map with one point opens around the point, with room to zoom in', async ({ page }) => {
    volgLivewire(page);
    await loginAlsOrganiser(page);
    const draft = await seedDraft(KENMERKEN, passageAnswers);
    const { host } = await openPassageMap(page, draft);

    await placePoints(page, host, [[0.5, 0.5]]);

    const reloaded = await reloadPassageMap(page, draft);
    // A single point used to be fitted to the last zoom level, where the
    // basemap is nearly empty and the zoom-in button is disabled.
    const zoom = await page.evaluate((sp) => {
        const el = document.querySelector(`[wire\\:key="osm-map-picker-${sp}"] [x-ref=map]`);
        return { zoom: el.__leafletMap.getZoom(), max: el.__leafletMap.getMaxZoom() };
    }, reloaded.statePath);
    expect(zoom.zoom).toBeLessThanOrEqual(16);
    expect(zoom.zoom).toBeLessThan(zoom.max);
    await expect(reloaded.host.locator('.leaflet-control-zoom-in')).not.toHaveClass(/leaflet-disabled/);
});
