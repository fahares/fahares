// The overflow watch (step 14.881): on a phone or a tablet, a page that scrolls sideways reports the element that
// sticks out of it (App\Support\PageOverflows), so the causes can be read in the panel and mended one by one.
const WIDEST = 1024;
const SLACK = 2;
const PER_PAGE = 3;

const nameOf = (el) => {
    const id = el.id && !/\d/.test(el.id) ? `#${el.id}` : '';

    return (el.localName + id + [...el.classList].slice(0, 8).map((c) => `.${c}`).join('')).slice(0, 200);
};

// The elements that stick out on the side the page scrolls to, each with the outermost one around it. What a box of its
// own scroll or clip holds does not widen the page, nor does a fixed element.
export function findOverflows(root = document.documentElement) {
    const width = root.clientWidth;
    const rtl = getComputedStyle(root).direction === 'rtl';
    const scrolled = window.scrollX;
    const beyond = (rect) => (rect.width && rect.height ? Math.round(rtl ? -(rect.left + scrolled) : rect.right + scrolled - width) : 0);
    const range = document.createRange();
    const found = [];

    const visit = (el, outer) => {
        const style = getComputedStyle(el);
        if (style.display === 'none' || style.position === 'fixed') return 0;
        const own = beyond(el.getBoundingClientRect());
        const top = outer ?? (own > SLACK ? el : null);
        let inside = 0;
        if (style.overflowX === 'visible' && !(el instanceof SVGElement)) {
            for (const node of el.childNodes) {
                if (node.nodeType === Node.ELEMENT_NODE) {
                    inside = Math.max(inside, visit(node, top));
                } else if (node.nodeType === Node.TEXT_NODE && node.data.trim()) {
                    range.selectNodeContents(node);
                    const by = beyond(range.getBoundingClientRect());
                    if (by > SLACK) {
                        found.push({ el, outer: top ?? el, by });
                        inside = Math.max(inside, by);
                    }
                }
            }
        }
        // A box wider than all it holds is itself the cause
        if (own > SLACK && own > inside + SLACK) found.push({ el, outer: top, by: own });

        return Math.max(own, inside);
    };
    visit(document.body, null);

    return found.sort((a, b) => b.by - a.by);
}

export default function overflowWatch() {
    const meta = document.querySelector('meta[name="fahares-overflow"]');
    const root = document.documentElement;
    if (!meta || !navigator.sendBeacon) return;

    const sent = new Set();
    const check = () => {
        const over = root.scrollWidth - root.clientWidth;
        // A page the browser has translated is not the site's own text
        if (over <= SLACK || root.clientWidth >= WIDEST || sent.size >= PER_PAGE || root.matches('.translated-ltr, .translated-rtl')) return;
        const worst = findOverflows()[0];
        const element = worst ? nameOf(worst.el) : '';
        if (sent.has(element)) return;
        sent.add(element);
        navigator.sendBeacon(meta.content, new URLSearchParams({
            p: location.pathname,
            e: element,
            o: worst && worst.outer !== worst.el ? nameOf(worst.outer) : '',
            // Only a guest's page sends its text: a member's may show their own notes
            t: worst && 'text' in meta.dataset ? worst.el.textContent.trim().replace(/\s+/g, ' ').slice(0, 120) : '',
            w: root.clientWidth,
            b: over,
        }));
    };

    let timer = null;
    const soon = () => {
        clearTimeout(timer);
        timer = setTimeout(() => (window.requestIdleCallback ? requestIdleCallback(check, { timeout: 2000 }) : check()), 1000);
    };
    const start = () => {
        soon();
        // What opens later (a tab, a closed section) changes the page's height
        new ResizeObserver(soon).observe(document.body);
    };
    if (document.readyState === 'complete') start();
    else window.addEventListener('load', start, { once: true });
}
