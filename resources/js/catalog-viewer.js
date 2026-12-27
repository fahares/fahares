// The printed-page viewer (backlog item 94), opened by the `open-catalog-viewer` event with {catalog, catalogName, volume, page}.
// One Pointer Events engine serves mouse, touch and pen: one-finger or mouse drag pans, two fingers pinch around their
// midpoint, a double tap or double click steps through fit / fit-width / 2.5×, and at base zoom a horizontal swipe turns
// the page (right-to-left book: a swipe to the right brings the next page). The image is placed at the stage's top-left
// and moved with translate + scale (origin 0 0), so every zoom keeps the point under the pointer or fingers in place.
// A hand-written engine rather than @panzoom/panzoom: the swipe, tap and double-tap rules need the same pointer stream
// the pinch uses, and panzoom captures it for itself.
import { t, num } from './i18n';
const MAX_ZOOM = 5;          // times the fit scale
const MIN_ZOOM = 0.5;
const STEP = 1.25;           // a zoom button or key press
const TAP_MOVE = 10;         // px: more than this is a drag
const DOUBLE_TAP_MS = 300;
const SWIPE_MIN = 60;        // px of horizontal travel that turns the page
const LONG_GAP = 3;          // pages: a shorter gap (a page left blank in the book) is stepped over but not listed
const PAN_KEY = 75;
// a number in the page's digits, ungrouped (a null shows nothing)
const fa = (n) => (n === null || n === undefined || n === '' ? '' : num(n, { useGrouping: false }));
// Persian or Arabic-Indic digits typed into the jump box
const latin = (s) => String(s).replace(/[۰-۹]/g, (d) => d.charCodeAt(0) - 0x06F0).replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x0660);
const phone = () => window.matchMedia('(max-width: 639px), (pointer: coarse)').matches;

export default (config) => ({
    open: false,
    catalog: 'fankha',
    catalogName: '',
    volume: 1,
    page: 1,
    // The volume's page range, from the page-images endpoint; null until known (next is then not capped)
    first: 1,
    last: null,
    // The runs of pages the volume has, [[first, last], …], when its images skip pages; null when they do not
    segments: null,
    // The address of the volume's page text without the page, when the site has its text
    textBase: null,
    // The volume's id and the address of its pages, «…/page/{page}» (step 14.849); null when the images are no volume's
    volumeId: null,
    pageBase: null,
    // The reader's bookmarked pages of the volume, {page: bookmark id}; null until known
    marks: null,
    marking: false,
    // The image on screen and its size; it changes only once the next page has loaded, so the old page stays meanwhile
    shownUrl: '',
    natW: 0,
    natH: 0,
    loading: false,
    hasError: false,
    // View: scale and top-left offset in stage pixels; mode is the base the view returns to
    scale: 1,
    x: 0,
    y: 0,
    mode: 'fit',
    animate: false,
    gesturing: false,
    barsHidden: false,
    jumpOpen: false,
    jumpValue: '',
    fa,

    pointers: new Map(),
    gesture: null,
    lastTap: null,
    tapTimer: null,
    preloaded: new Map(),
    ranges: new Map(),
    pushedState: false,

    init() {
        window.addEventListener('open-catalog-viewer', (e) => this.openViewer(e.detail || {}));
        // The former event name
        window.addEventListener('open-fankha-viewer', (e) => this.openViewer({ catalog: 'fankha', catalogName: 'فنخا', ...(e.detail || {}) }));
        window.addEventListener('bookmark-changed', ({ detail }) => {
            if (detail.volume !== this.volumeId || !this.marks) return;
            const { [detail.page]: gone, ...rest } = this.marks;
            this.marks = detail.id ? { ...rest, [detail.page]: detail.id } : rest;
        });
        window.addEventListener('keydown', (e) => this.onKey(e));
        window.addEventListener('resize', () => this.open && this.relayout());
        // The Android back button (or the browser's) closes the viewer instead of leaving the page
        window.addEventListener('popstate', () => {
            if (this.open && this.pushedState) {
                this.pushedState = false;
                this.closeViewer();
            }
        });
    },

    get pageLabel() {
        // «،» rather than «•», which reads as a Persian zero beside the digits
        return t('ج :volume، ص :page', { volume: fa(this.volume), page: fa(this.page) });
    },

    get countLabel() {
        return this.last ? t('صفحۀ :page از :last', { page: fa(this.page), last: fa(this.last) }) : t('صفحۀ :page', { page: fa(this.page) });
    },

    get zoomLabel() {
        return t(':n٪', { n: fa(Math.round((this.scale / (this.fitScale() || 1)) * 100)) });
    },

    get canPrev() {
        return this.step(this.page, -1) !== null;
    },

    get canNext() {
        return this.step(this.page, 1) !== null;
    },

    // The runs of pages the volume lacks between the ones it has: [[556, 1080], [1676, 1676]]
    get gaps() {
        if (!this.segments) return [];
        return this.segments.slice(1).map(([a], i) => [this.segments[i][1] + 1, a - 1]);
    },

    // The long gaps, for the jump box and the notice: «۵۵۶–۱۰۸۰»; null when there are none, so a volume with only
    // blank pages here and there gets no extra line
    get gapsLabel() {
        const long = this.gaps.filter(([a, b]) => b - a + 1 >= LONG_GAP);
        return long.length ? long.map(([a, b]) => `${fa(a)}–${fa(b)}`).join('، ') : null;
    },

    // The page on screen is in a short gap: most likely a page left blank in the book
    get inShortGap() {
        return this.gaps.some(([a, b]) => b - a + 1 < LONG_GAP && this.page >= a && this.page <= b);
    },

    // The page is not among the volume's images (it falls in a gap, or outside the range)
    get absent() {
        return this.last !== null && !this.has(this.page);
    },

    has(page) {
        if (this.last === null) return page >= this.first;
        if (!this.segments) return page >= this.first && page <= this.last;
        return this.segments.some(([a, b]) => page >= a && page <= b);
    },

    // The page the viewer turns to from `page` (dir +1 next, -1 previous), over any gap; null at either end
    step(page, dir) {
        let next = page + dir;
        if (next < this.first || (this.last !== null && next > this.last)) return null;
        if (this.segments && !this.has(next)) {
            const run = dir > 0 ? this.segments.find(([a]) => a > page) : [...this.segments].reverse().find(([, b]) => b < page);
            if (!run) return null;
            next = dir > 0 ? run[0] : run[1];
        }
        return next;
    },

    get atMax() {
        return this.natW > 0 && this.scale >= this.maxScale() - 1e-6;
    },

    get atMin() {
        return this.natW > 0 && this.scale <= this.minScale() + 1e-6;
    },

    get transform() {
        return `translate3d(${this.x}px, ${this.y}px, 0) scale(${this.scale})`;
    },

    urlFor(page) {
        const v = String(this.volume).padStart(2, '0');
        const p = String(page).padStart(4, '0');
        return `${config.baseUrl}/${this.catalog}/v${v}/p${p}.webp`;
    },

    get imageUrl() {
        return this.urlFor(this.page);
    },

    get textUrl() {
        return this.textBase ? this.textBase + this.page : null;
    },

    // The address of a page without text: the image's own page, for notes and for sending it to others
    get leafUrl() {
        return this.pageBase && !this.textBase && !this.absent ? this.pageBase.replace('{page}', this.page) : null;
    },

    get marked() {
        return !!this.marks?.[this.page];
    },

    // A guest's way to the bookmark: through the sign-in to the page itself, which adds it
    get guestMarkUrl() {
        return `${config.marks.add}?${new URLSearchParams({ type: 'source-page', id: this.volumeId, page: this.page })}`;
    },

    get canMark() {
        return !!this.volumeId && !this.absent && !this.hasError && (!config.marks.volume || this.marks !== null);
    },

    async request(url, method = 'GET', body = null) {
        const res = await fetch(url, {
            method,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.marks.csrf },
            body: body ? JSON.stringify(body) : null,
        });
        if (!res.ok) throw new Error(res.status);
        return res.json();
    },

    async fetchMarks() {
        if (!this.volumeId || !config.marks.volume) return;
        const id = this.volumeId;
        const found = await this.request(config.marks.volume.replace(/0$/, id)).catch(() => null);
        if (found && id === this.volumeId) this.marks = { ...found.pages };
    },

    // Adds the page shown to the reader's desk, or takes it off (step 14.849)
    async toggleMark() {
        if (this.marking || !this.canMark) return;
        this.marking = true;
        const { volumeId: volume, page } = this;
        const old = this.marks[page];
        try {
            let id = null;
            if (old) await this.request(`${config.marks.store}/${old}`, 'DELETE');
            else ({ id } = await this.request(config.marks.store, 'POST', { type: 'source-page', id: volume, page }));
            // The button of the page under the viewer, and this viewer's own list, follow
            window.dispatchEvent(new CustomEvent('bookmark-changed', { detail: { volume, page, id } }));
        } catch (e) {
            alert(t('نشان ذخیره نشد؛ دوباره بکوشید.'));
        }
        this.marking = false;
    },

    // The citation of the page shown (step 14.389, backlog item 132)
    get citeUrl() {
        if (!config.citeUrl) return null;
        const q = new URLSearchParams({ catalog: this.catalog, volume: this.volume, page: this.page });
        return `${config.citeUrl}?${q}`;
    },

    openViewer(detail) {
        const catalog = detail.catalog || 'fankha';
        const volume = parseInt(detail.volume) || 1;
        const sameVolume = this.catalog === catalog && this.volume === volume;
        this.catalog = catalog;
        this.catalogName = detail.catalogName || '';
        this.volume = volume;
        if (!sameVolume) {
            this.first = 1;
            this.last = null;
            this.segments = null;
            this.textBase = null;
            this.volumeId = null;
            this.pageBase = null;
            this.marks = null;
        }
        this.mode = phone() ? 'width' : 'fit';
        this.barsHidden = false;
        this.jumpOpen = false;
        if (!this.open) {
            this.open = true;
            document.body.classList.add('overflow-hidden');
            history.pushState({ catalogViewer: true }, '');
            this.pushedState = true;
        }
        this.fetchRange();
        this.goTo(parseInt(detail.page) || 1, true);
        setTimeout(() => this.$refs.close?.focus({ preventScroll: true }));
    },

    closeViewer() {
        if (!this.open) return;
        this.open = false;
        this.jumpOpen = false;
        this.pointers.clear();
        this.gesture = null;
        document.body.classList.remove('overflow-hidden');
        // Closed by its own button or Esc: drop the history entry it added
        if (this.pushedState) {
            this.pushedState = false;
            history.back();
        }
    },

    async fetchRange() {
        const key = `${this.catalog}/${this.volume}`;
        if (!this.ranges.has(key)) {
            this.ranges.set(key, fetch(`${config.rangeUrl}/${this.catalog}/${this.volume}?v=3`, { headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : null)).catch(() => null));
        }
        const range = await this.ranges.get(key);
        if (range && key === `${this.catalog}/${this.volume}`) {
            this.first = range.first;
            this.last = range.last;
            this.segments = Array.isArray(range.segments) && range.segments.length > 1 ? range.segments : null;
            this.textBase = range.text || null;
            this.pageBase = range.page || null;
            if (this.volumeId !== (range.id || null) || this.marks === null) {
                this.volumeId = range.id || null;
                this.fetchMarks();
            }
            // A page the volume lacks: show the notice rather than wait for the image to fail
            if (this.absent) {
                this.loading = false;
                this.hasError = true;
            }
        }
    },

    // Loads a page into the cache; resolves with the Image, or rejects
    load(page, bust = false) {
        const url = this.urlFor(page) + (bust ? `?t=${Date.now()}` : '');
        if (!bust && this.preloaded.has(url)) return this.preloaded.get(url);
        const promise = new Promise((resolve, reject) => {
            const img = new Image();
            img.decoding = 'async';
            img.onload = () => resolve(img);
            img.onerror = () => reject(new Error('missing'));
            img.src = url;
        });
        promise.catch(() => this.preloaded.delete(url));
        this.preloaded.set(url, promise);
        if (this.preloaded.size > 12) this.preloaded.delete(this.preloaded.keys().next().value);
        return promise;
    },

    goTo(page, fresh = false, bust = false) {
        page = Math.max(this.first, this.last ? Math.min(this.last, page) : page);
        if (!fresh && page === this.page && !this.hasError) return;
        this.page = page;
        // A page in a gap of a volume whose range is known: no request, just the notice
        if (this.absent) {
            this.loading = false;
            this.hasError = true;
            return;
        }
        this.loading = true;
        this.hasError = false;
        const wanted = `${this.catalog}/${this.volume}/${page}`;
        this.load(page, bust).then((img) => {
            if (wanted !== `${this.catalog}/${this.volume}/${this.page}`) return;
            this.shownUrl = img.src;
            this.natW = img.naturalWidth;
            this.natH = img.naturalHeight;
            this.loading = false;
            this.resetView(false);
            // The adjacent pages, for an instant turn
            for (const dir of [-1, 1]) {
                const near = this.step(page, dir);
                if (near !== null) this.load(near);
            }
        }).catch(() => {
            if (wanted !== `${this.catalog}/${this.volume}/${this.page}`) return;
            this.loading = false;
            this.hasError = true;
        });
    },

    retry() {
        this.goTo(this.page, true, true);
    },

    prevPage() {
        const page = this.step(this.page, -1);
        if (page !== null) this.goTo(page);
    },

    nextPage() {
        const page = this.step(this.page, 1);
        if (page !== null) this.goTo(page);
    },

    toggleJump() {
        this.jumpOpen = !this.jumpOpen;
        if (this.jumpOpen) {
            this.jumpValue = '';
            // Once x-show has shown the box
            setTimeout(() => this.$refs.jumpInput?.focus());
        }
    },

    submitJump() {
        const page = parseInt(latin(this.jumpValue));
        this.jumpOpen = false;
        if (page > 0) this.goTo(page);
    },

    // ---- geometry ----

    // The stage area the image may use: the whole stage less the bars on screen
    box(withBars = !this.barsHidden) {
        const stage = this.$refs.stage;
        const W = stage?.clientWidth || window.innerWidth;
        const H = stage?.clientHeight || window.innerHeight;
        const top = withBars ? (this.$refs.header?.offsetHeight || 0) : 0;
        const bottom = withBars ? (this.$refs.footer?.offsetHeight || 0) : 0;
        return { W, H, top, bottom, h: H - top - bottom };
    },

    pad() {
        return phone() ? 4 : 16;
    },

    fitScale() {
        if (!this.natW) return 1;
        const b = this.box(true);
        const p = this.pad();
        return Math.min((b.W - 2 * p) / this.natW, (b.h - 2 * p) / this.natH);
    },

    widthScale() {
        if (!this.natW) return 1;
        return (this.box(true).W - 2 * (phone() ? 0 : this.pad())) / this.natW;
    },

    baseScale() {
        return this.mode === 'width' ? this.widthScale() : this.fitScale();
    },

    minScale() {
        return this.fitScale() * MIN_ZOOM;
    },

    maxScale() {
        return Math.max(this.fitScale() * MAX_ZOOM, this.widthScale() * 2.5);
    },

    // Whether the view is at its base zoom, where a swipe turns the page
    atBase() {
        return this.scale <= Math.max(this.fitScale(), this.widthScale()) * 1.02 && this.natW * this.scale <= this.box().W + 1;
    },

    // Keeps the image inside the stage: centred along an axis it fits in, edge to edge along one it overflows
    clamp(x, y, s = this.scale) {
        const b = this.box();
        const w = this.natW * s;
        const h = this.natH * s;
        x = w <= b.W ? (b.W - w) / 2 : Math.min(0, Math.max(b.W - w, x));
        y = h <= b.h ? b.top + (b.h - h) / 2 : Math.min(b.top, Math.max(b.top + b.h - h, y));
        return { x, y };
    },

    setView(s, x, y, animate = true) {
        const c = this.clamp(x, y, s);
        this.animate = animate;
        this.scale = s;
        this.x = c.x;
        this.y = c.y;
    },

    // Zooms to scale s keeping the stage point (px, py) still; without a point, around the centre of the free area
    zoomTo(s, px, py, animate = true) {
        s = Math.min(this.maxScale(), Math.max(this.minScale(), s));
        if (px === undefined) {
            const b = this.box();
            px = b.W / 2;
            py = b.top + b.h / 2;
        }
        const k = s / this.scale;
        this.setView(s, px - (px - this.x) * k, py - (py - this.y) * k, animate);
    },

    zoomIn(px, py) {
        this.zoomTo(this.scale * STEP, px, py);
    },

    zoomOut(px, py) {
        this.zoomTo(this.scale / STEP, px, py);
    },

    // Back to the base mode, with the top (and the right edge, where a line starts) of the page in view
    resetView(animate = true) {
        this.setView(this.baseScale(), -Infinity, Infinity, animate);
    },

    toggleMode() {
        this.mode = this.mode === 'fit' ? 'width' : 'fit';
        this.resetView();
    },

    relayout() {
        if (this.atBase()) this.resetView(false);
        else this.setView(this.scale, this.x, this.y, false);
    },

    toggleBars() {
        this.barsHidden = !this.barsHidden;
        this.jumpOpen = false;
        this.setView(this.scale, this.x, this.y);
    },

    // Double tap: the next larger of fit, fit-width and 2.5× fit, or back to the smallest
    cycleZoom(px, py) {
        const fit = this.fitScale();
        const width = this.widthScale();
        const levels = [fit];
        if (Math.abs(width - fit) / fit > 0.04) levels.push(width);
        levels.sort((a, b) => a - b);
        levels.push(Math.max(fit * 2.5, levels[levels.length - 1] * 1.6));
        const next = levels.find((l) => l > this.scale * 1.02) ?? levels[0];
        if (next === levels[0] || Math.abs(next - fit) < 1e-6) this.mode = 'fit';
        if (Math.abs(next - width) < 1e-6) this.mode = 'width';
        if (next === levels[0]) this.resetView();
        else this.zoomTo(next, px, py);
    },

    // ---- pointer gestures ----

    point(e) {
        const r = this.$refs.stage.getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    },

    startPan(p) {
        this.gesture = { kind: 'pending', sx: p.x, sy: p.y, x0: this.x, y0: this.y, t: Date.now(), moved: false, base: this.atBase(), multi: this.gesture?.multi };
    },

    startPinch() {
        const [a, b] = [...this.pointers.values()];
        this.gesture = {
            kind: 'pinch', multi: true, moved: true,
            d0: Math.hypot(a.x - b.x, a.y - b.y) || 1,
            mx: (a.x + b.x) / 2, my: (a.y + b.y) / 2,
            s0: this.scale, x0: this.x, y0: this.y,
        };
    },

    onPointerDown(e) {
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        if (this.jumpOpen) {
            this.jumpOpen = false;
            return;
        }
        try {
            this.$refs.stage.setPointerCapture(e.pointerId);
        } catch (err) { /* a pointer the browser no longer tracks */ }
        this.pointers.set(e.pointerId, this.point(e));
        this.gesturing = true;
        this.animate = false;
        if (this.pointers.size === 1) this.startPan(this.point(e));
        else if (this.pointers.size === 2) this.startPinch();
    },

    onPointerMove(e) {
        if (!this.pointers.has(e.pointerId) || !this.gesture || !this.natW) return;
        const p = this.point(e);
        this.pointers.set(e.pointerId, p);
        const g = this.gesture;
        if (g.kind === 'pinch') {
            if (this.pointers.size < 2) return;
            const [a, b] = [...this.pointers.values()];
            const s = Math.min(this.maxScale(), Math.max(this.minScale(), g.s0 * Math.hypot(a.x - b.x, a.y - b.y) / g.d0));
            const mx = (a.x + b.x) / 2;
            const my = (a.y + b.y) / 2;
            // The image point that was under the starting midpoint follows the current midpoint
            this.setView(s, mx - (g.mx - g.x0) * (s / g.s0), my - (g.my - g.y0) * (s / g.s0), false);
            return;
        }
        const dx = p.x - g.sx;
        const dy = p.y - g.sy;
        if (g.kind === 'pending') {
            if (Math.hypot(dx, dy) < TAP_MOVE) return;
            g.moved = true;
            // At base zoom a mainly horizontal touch drag is a page swipe; anything else pans
            g.kind = g.base && e.pointerType !== 'mouse' && Math.abs(dx) > Math.abs(dy) ? 'swipe' : 'pan';
        }
        if (g.kind === 'swipe') {
            g.dx = dx;
            // The page follows the finger a little, as feedback
            this.x = this.clamp(g.x0, g.y0).x + dx * 0.35;
        } else {
            this.setView(this.scale, g.x0 + dx, g.y0 + dy, false);
        }
    },

    onPointerUp(e) {
        if (!this.pointers.has(e.pointerId)) return;
        const p = this.point(e);
        this.pointers.delete(e.pointerId);
        const g = this.gesture;
        if (this.pointers.size === 1) {
            // A finger of the pinch lifted: the other one carries on panning
            this.startPan([...this.pointers.values()][0]);
            this.gesture.kind = 'pan';
            return;
        }
        if (this.pointers.size > 0) return;
        this.gesturing = false;
        this.gesture = null;
        if (!g) return;
        if (g.kind === 'swipe') {
            if (e.type !== 'pointercancel' && Math.abs(g.dx) >= SWIPE_MIN && (g.dx > 0 ? this.canNext : this.canPrev)) {
                if (g.dx > 0) this.nextPage();
                else this.prevPage();
            } else {
                this.setView(this.scale, g.x0, g.y0);
            }
            return;
        }
        if (g.kind === 'pinch' || g.multi) {
            // Let a pinch below the fit settle back
            if (this.scale < this.fitScale()) this.resetView();
            return;
        }
        if (g.moved || e.type === 'pointercancel' || Date.now() - g.t > 500) return;
        this.onTap(p, e.pointerType);
    },

    onTap(p, type) {
        const now = Date.now();
        const last = this.lastTap;
        if (last && now - last.t < DOUBLE_TAP_MS && Math.hypot(p.x - last.x, p.y - last.y) < 30) {
            clearTimeout(this.tapTimer);
            this.lastTap = null;
            this.cycleZoom(p.x, p.y);
            return;
        }
        this.lastTap = { ...p, t: now };
        // A single tap shows or hides the bars on a touch screen, once it is clear no second tap follows
        if (type !== 'mouse') {
            clearTimeout(this.tapTimer);
            this.tapTimer = setTimeout(() => this.toggleBars(), DOUBLE_TAP_MS);
        }
    },

    onWheel(e) {
        if (!this.natW) return;
        if (e.ctrlKey || e.metaKey) {
            // Ctrl+wheel, and a trackpad pinch, zoom around the pointer
            const p = this.point(e);
            const factor = Math.exp(-e.deltaY * (e.deltaMode === 1 ? 0.05 : 0.0025));
            this.zoomTo(this.scale * factor, p.x, p.y, false);
        } else {
            this.setView(this.scale, this.x - e.deltaX, this.y - e.deltaY * 0.9, false);
        }
    },

    onKey(e) {
        if (!this.open) return;
        if (e.target?.closest?.('input, textarea')) {
            if (e.key === 'Escape') {
                e.preventDefault();
                this.jumpOpen = false;
            }
            return;
        }
        const keys = {
            Escape: () => (this.jumpOpen ? (this.jumpOpen = false) : this.closeViewer()),
            ArrowUp: () => this.setView(this.scale, this.x, this.y + PAN_KEY),
            ArrowDown: () => this.setView(this.scale, this.x, this.y - PAN_KEY),
            ArrowLeft: () => this.setView(this.scale, this.x + PAN_KEY, this.y),
            ArrowRight: () => this.setView(this.scale, this.x - PAN_KEY, this.y),
            PageUp: () => this.prevPage(),
            PageDown: () => this.nextPage(),
            '+': () => this.zoomIn(),
            '=': () => this.zoomIn(),
            '-': () => this.zoomOut(),
            _: () => this.zoomOut(),
            0: () => this.resetView(),
        };
        if (keys[e.key] && !e.ctrlKey && !e.metaKey && !e.altKey) {
            e.preventDefault();
            keys[e.key]();
        }
    },
});
