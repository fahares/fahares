// Visit stats (step 14.473): a page is counted once it has run in a browser. The page carries a signed tag
// (RecordPageView); it is sent back with the page's own referrer, which only the browser knows here. Since step
// 14.838 the browser also sends a random id of its own and one of the visit, the screen's width and the link's
// campaign (and, since step 14.880, the time zone the device is set to); and, each time the page is hidden or left, how long it has been in view and how far it was scrolled.
const VISIT_IDLE = 30 * 60 * 1000;

const randomId = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, '0')).join('');

// A browser that refuses storage sends no ids; its views count all the same
function ids() {
    try {
        let reader = localStorage.getItem('fahares-reader');
        if (!/^[0-9a-f]{16}$/.test(reader ?? '')) {
            reader = randomId();
            localStorage.setItem('fahares-reader', reader);
        }
        const [id, at] = (localStorage.getItem('fahares-visit') ?? '').split('|');
        const visit = /^[0-9a-f]{16}$/.test(id) && Date.now() - Number(at) < VISIT_IDLE ? id : randomId();
        localStorage.setItem('fahares-visit', `${visit}|${Date.now()}`);

        return { i: reader, s: visit };
    } catch {
        return {};
    }
}

function campaign() {
    const asked = new URLSearchParams(location.search);
    const parts = ['utm_source', 'utm_medium', 'utm_campaign'].map((key) => (asked.get(key) ?? '').replaceAll('|', ' ').slice(0, 60));

    return parts.some(Boolean) ? { c: parts.join('|') } : {};
}

function zone() {
    try {
        const name = Intl.DateTimeFormat().resolvedOptions().timeZone;

        return name ? { z: name } : {};
    } catch {
        return {};
    }
}

// A click on a download link says which file (step 14.903); the middle button opens it too
function watchDownloads(beacon) {
    const clicked = (event) => {
        const item = event.target.closest?.('[data-download]')?.dataset.download;
        if (item && event.button < 2) beacon({ f: item, ...ids() });
    };
    document.addEventListener('click', clicked);
    document.addEventListener('auxclick', clicked);
}

export default function pageView() {
    const meta = document.querySelector('meta[name="fahares-view"]');
    if (!meta || !navigator.sendBeacon) return;

    const beacon = (fields) => navigator.sendBeacon(meta.dataset.url, new URLSearchParams({ v: meta.content, ...fields }));
    watchDownloads(beacon);
    let shownAt = null, total = 0, depth = 0, sent = -1;

    const measure = () => {
        const height = document.documentElement.scrollHeight;
        if (height) depth = Math.max(depth, Math.min(100, Math.round(100 * (window.scrollY + window.innerHeight) / height)));
    };
    const show = () => { shownAt ??= performance.now(); };
    const leave = () => {
        if (shownAt === null) return;
        total += performance.now() - shownAt;
        shownAt = null;
        const seconds = Math.round(total / 1000);
        if (seconds === sent) return;
        sent = seconds;
        beacon({ t: seconds, d: depth });
        ids();
    };

    const start = () => {
        beacon({ r: document.referrer, w: window.screen.width, ...ids(), ...campaign(), ...zone() });
        measure();
        if (document.visibilityState === 'visible') show();
        window.addEventListener('scroll', measure, { passive: true });
        document.addEventListener('visibilitychange', () => (document.visibilityState === 'visible' ? show() : leave()));
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', show);
    };
    // A page the browser renders ahead of a click counts only when it is shown
    if (document.prerendering) {
        document.addEventListener('prerenderingchange', start, { once: true });
    } else {
        start();
    }
}
