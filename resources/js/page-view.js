// Visit stats (step 14.473): a page is counted once it has run in a browser. The page carries a signed tag
// (RecordPageView); it is sent back with the page's own referrer, which only the browser knows here.
export default function pageView() {
    const meta = document.querySelector('meta[name="fahares-view"]');
    if (!meta || !navigator.sendBeacon) return;

    const send = () => {
        const body = new URLSearchParams({ v: meta.content, r: document.referrer });
        navigator.sendBeacon(meta.dataset.url, body);
    };
    // A page the browser renders ahead of a click counts only when it is shown
    if (document.prerendering) {
        document.addEventListener('prerenderingchange', send, { once: true });
    } else {
        send();
    }
}
