/**
 * Waiting for Livewire to finish its requests before the next step.
 *
 * `page.waitForLoadState('networkidle')` does not do this: once the page has
 * reached that state after loading, the call resolves at once, whatever is
 * in flight afterwards. A reload right after a change can then go out while
 * the request that stores the change is still running, and the reloaded page
 * shows the state from before the change.
 *
 * Start tracking with `volgLivewire(page)` at the start of a test, before the
 * first action whose request matters, then call `livewireRustig(page)`
 * wherever the test needs every request so far to be answered (typically
 * before `page.reload()`).
 */

const LIVEWIRE_UPDATE = /\/livewire[^/]*\/update/;

const trackers = new WeakMap();

/**
 * Track the Livewire update requests of this page: every one that starts is
 * counted until it finishes or fails. The listeners stay on the page across
 * reloads.
 *
 * A request the old document still had open when a new document replaces it
 * does not always end with an event, so those are dropped once the new
 * document is committed: the first main-frame navigation after a navigation
 * request. A same-document URL change (history.pushState) has no navigation
 * request and keeps them.
 */
export function volgLivewire(page) {
    if (trackers.has(page)) {
        return trackers.get(page);
    }

    const tracker = { open: new Set(), laatsteActiviteit: Date.now() };
    let documentOnderweg = false;
    const einde = (request) => {
        if (tracker.open.delete(request)) {
            tracker.laatsteActiviteit = Date.now();
        }
    };
    page.on('request', (request) => {
        if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
            documentOnderweg = true;
        } else if (LIVEWIRE_UPDATE.test(request.url())) {
            tracker.open.add(request);
            tracker.laatsteActiviteit = Date.now();
        }
    });
    page.on('framenavigated', (frame) => {
        if (frame === page.mainFrame() && documentOnderweg) {
            documentOnderweg = false;
            tracker.open.clear();
            tracker.laatsteActiviteit = Date.now();
        }
    });
    page.on('requestfinished', einde);
    page.on('requestfailed', einde);
    trackers.set(page, tracker);

    return tracker;
}

/**
 * Resolves once no Livewire update request is open and none has started or
 * ended for `stilMs`, counted from this call at the earliest. The quiet
 * period covers a request the page sends just after the action that caused
 * it, and a commit that Livewire holds back until the request before it is
 * answered.
 *
 * Throws after `timeout` ms, naming the requests that are still open.
 */
export async function livewireRustig(page, { stilMs = 500, timeout = 30_000 } = {}) {
    const tracker = trackers.get(page);
    if (!tracker) {
        throw new Error('livewireRustig(page) needs volgLivewire(page) at the start of the test.');
    }

    // The quiet period starts no earlier than this call: the action just
    // before it may not have sent its request yet.
    const begin = Date.now();
    const deadline = begin + timeout;
    for (;;) {
        const nu = Date.now();
        if (tracker.open.size === 0 && nu - Math.max(tracker.laatsteActiviteit, begin) >= stilMs) {
            return;
        }
        if (nu >= deadline) {
            const open = [...tracker.open].map((request) => `${request.method()} ${request.url()}`);
            throw new Error(
                `Livewire did not settle within ${timeout} ms: ${open.length} update request(s) still open`
                + (open.length > 0 ? `:\n  ${open.join('\n  ')}` : ' (requests kept starting within the quiet period).'),
            );
        }
        await page.waitForTimeout(50);
    }
}
