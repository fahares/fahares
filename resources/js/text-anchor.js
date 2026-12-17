// A reader's private notes on pieces of a source's text (step 14.570, backlog item 118). A piece is kept by its words:
// the quote and up to 32 folded letters before and after it. Text is folded as App\Support\TextAnchor folds it —
// only letters and digits, «ي ى»→«ی», «ك»→«ک», «أ إ آ ٱ»→«ا», «ة ۀ»→«ه», Persian and Arabic digits as Latin — so the
// page's links, digits and spacing do not matter. Keep the two alike.

import { t, num } from './i18n';
const MAP = {
    'ي': 'ی', 'ى': 'ی', 'ك': 'ک', 'أ': 'ا', 'إ': 'ا', 'آ': 'ا', 'ٱ': 'ا', 'ة': 'ه', 'ۀ': 'ه',
};
'۰۱۲۳۴۵۶۷۸۹'.split('').forEach((d, i) => { MAP[d] = String(i); });
'٠١٢٣٤٥٦٧٨٩'.split('').forEach((d, i) => { MAP[d] = String(i); });
const KEEP = /[\p{L}\p{N}]/u;
const DROP = /\p{Lm}/u;

export function foldChar(c) {
    const m = MAP[c] ?? c.toLowerCase();
    return KEEP.test(m) && !DROP.test(m) ? m : '';
}

export function fold(text) {
    let out = '';
    for (const c of text) out += foldChar(c);
    return out;
}

// The root's text folded, with the text node and offset of every folded letter
function index(root) {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode: (n) => (n.parentElement.closest('[data-anchor-skip], script, style, button') ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT),
    });
    let text = '';
    const at = [];
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        const value = node.nodeValue;
        for (let i = 0; i < value.length; i++) {
            const f = foldChar(value[i]);
            if (f) { text += f; at.push([node, i]); }
        }
    }
    return { text, at };
}

// The anchor of a selection inside the root: { quote, prefix, suffix }, or null
export function capture(root, range) {
    const quote = range.toString().replace(/\s+/g, ' ').trim().slice(0, 1000);
    if (!fold(quote)) return null;
    const { text, at } = index(root);
    let start = -1;
    let end = -1;
    for (let i = 0; i < at.length; i++) {
        if (range.isPointInRange(at[i][0], at[i][1])) {
            if (start < 0) start = i;
            end = i + 1;
        } else if (start >= 0) break;
    }
    if (start < 0) return { quote, prefix: null, suffix: null };
    return { quote, prefix: text.slice(Math.max(0, start - 32), start), suffix: text.slice(end, end + 32) };
}

function common(a, b, fromEnd) {
    let n = 0;
    while (n < a.length && n < b.length && (fromEnd ? a[a.length - 1 - n] === b[b.length - 1 - n] : a[n] === b[n])) n++;
    return n;
}

function bigrams(s) {
    const out = new Map();
    for (let i = 0; i < s.length - 1; i++) { const g = s.slice(i, i + 2); out.set(g, (out.get(g) || 0) + 1); }
    return out;
}

function dice(a, b) {
    let total = 0;
    let both = 0;
    for (const c of a.values()) total += c;
    for (const c of b.values()) total += c;
    for (const [g, c] of a) both += Math.min(c, b.get(g) || 0);
    return total ? (2 * both) / total : 0;
}

// Where the quote is in the folded text, [start, end), or null: the quote as it was, by its best context; else
// what lies between the prefix and the suffix; else the stretch most like it (bigram Dice ≥ 0.75). As
// App\Support\TextAnchor::locate (step 14.589); keep the two alike.
export function find(text, a) {
    const q = fold(a.quote || '');
    if (!q) return null;
    const pre = a.prefix || '';
    const suf = a.suffix || '';
    let best = -1;
    let score = -1;
    for (let i = text.indexOf(q); i >= 0; i = text.indexOf(q, i + 1)) {
        const s = common(text.slice(Math.max(0, i - 32), i), pre, true) + common(text.slice(i + q.length, i + q.length + 32), suf, false);
        if (s > score) { score = s; best = i; }
    }
    if (best >= 0) return [best, best + q.length];
    if (pre.length >= 8 && suf.length >= 8) {
        for (let i = text.indexOf(pre); i >= 0; i = text.indexOf(pre, i + 1)) {
            const from = i + pre.length;
            const j = text.indexOf(suf, from);
            if (j >= 0 && j - from >= q.length / 2 && j - from <= q.length * 1.5) return [from, j];
        }
    }
    const n = q.length;
    if (n < 12 || text.length < n / 2) return null;
    const want = bigrams(q);
    const like = (at) => dice(want, bigrams(text.slice(at, at + n)));
    const step = Math.max(1, Math.floor(n / 10));
    const last = Math.max(0, text.length - n);
    let bestAt = 0;
    let bestLike = -1;
    for (let at = 0; at <= last; at += step) { const l = like(at); if (l > bestLike) { bestAt = at; bestLike = l; } }
    for (let at = Math.max(0, bestAt - step); at <= Math.min(last, bestAt + step); at++) { const l = like(at); if (l > bestLike) { bestAt = at; bestLike = l; } }
    return bestLike >= 0.75 ? [bestAt, Math.min(text.length, bestAt + n)] : null;
}

// The DOM ranges of the anchors in the root, by the best place of each quote; null for one not found
export function locate(root, anchors) {
    const { text, at } = index(root);
    return anchors.map((a) => {
        const span = find(text, a);
        if (!span || span[1] <= span[0]) return null;
        const range = document.createRange();
        const [sn, so] = at[span[0]];
        const [en, eo] = at[span[1] - 1];
        range.setStart(sn, so);
        range.setEnd(en, eo + 1);
        return range;
    });
}

// Wraps the text of a range in <mark> elements, one per text node it crosses
export function wrap(range, make) {
    const nodes = [];
    const walker = document.createTreeWalker(range.commonAncestorContainer.nodeType === 3 ? range.commonAncestorContainer.parentNode : range.commonAncestorContainer, NodeFilter.SHOW_TEXT);
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        if (range.intersectsNode(n)) nodes.push(n);
    }
    const marks = [];
    for (let node of nodes) {
        let from = node === range.startContainer ? range.startOffset : 0;
        const to = node === range.endContainer ? range.endOffset : node.nodeValue.length;
        if (to <= from || !node.nodeValue.slice(from, to).trim()) continue;
        if (from > 0) { node = node.splitText(from); }
        if (to - from < node.nodeValue.length) node.splitText(to - from);
        const mark = make();
        node.parentNode.insertBefore(mark, node);
        mark.appendChild(node);
        marks.push(mark);
    }
    return marks;
}

export function unwrap(marks) {
    for (const mark of marks) {
        const parent = mark.parentNode;
        if (!parent) continue;
        while (mark.firstChild) parent.insertBefore(mark.firstChild, mark);
        parent.removeChild(mark);
        parent.normalize();
    }
}

// Where a guest's selection waits while they sign in (step 14.582)
const PENDING = 'fahares-text-note';
// The reader's choice to hide the margin of the notes (step 14.678)
const MARGIN = 'fahares-note-margin';

// The Alpine component of <x-text-notes>: the selection's button, the writing box, the marks and the note shown.
// A note is the reader's own (`mine`), private or public, or another's published note, marked in another colour.
export default (config) => ({
    config,
    root: null,
    pub: false,
    credit: config.creditName,
    moving: null,
    links: config.links || [],
    linkMarks: {},
    linking: false,
    target: { type: 'person', id: null, row: null, page: '' },
    // a page of a source as the target (step 14.693): the chosen source and its volumes with their pages
    pageSource: null,
    q: '',
    found: [],
    searching: false,
    shownLink: null,
    // a correction of the selected words (step 14.598, backlog item 131)
    corrections: config.corrections || [],
    fixMarks: {},
    fixing: false,
    fix: { replacement: '', kind: 'typo', reason: '' },
    shownFix: null,
    notes: config.notes,
    lost: [],
    marks: {},
    button: false,
    x: 0,
    y: 0,
    anchor: null,
    writing: false,
    body: '',
    saving: false,
    shown: null,
    px: 0,
    py: 0,
    // the margin of the notes on a wide screen (step 14.678): the card in hand, the one under the pointer, and the
    // line from the piece to its card
    rail: null,
    page: null,
    wide: false,
    railOn: false,
    marginWanted: true,
    active: null,
    hover: null,
    line: '',
    lineTone: '',
    sized: 0,
    // the link of the text a mark lies in, opened from the note shown instead of at the first click
    via: null,
    // the notes where the last click fell, when more than one piece lies there
    stack: [],
    // a new note written in the margin, its piece marked meanwhile; the writer's own note edited in its card
    // (step 14.684)
    draft: false,
    draftMarks: [],
    editing: null,
    editBody: '',

    init() {
        this.root = config.kind === 'source-page'
            ? document.querySelector('[data-printed-page] .book-sheet__body')
            : document.querySelector('[data-copy]')?.parentElement;
        if (!this.root) return;
        this.draw(this.notes);
        this.drawLinks(this.links);
        this.drawFixes(this.corrections);
        this.margin();
        // from a record's «یادکرد در منابع، به پیوند خوانندگان»: the linked piece in sight
        const linked = /^#link-(\d+)$/.exec(location.hash);
        if (linked && this.linkMarks['l' + linked[1]]) {
            this.linkMarks['l' + linked[1]][0].scrollIntoView({ block: 'center' });
            this.linkMarks['l' + linked[1]].forEach((m) => m.classList.add('desk-link--on'));
        }
        const target = /^#note-(\d+)$/.exec(location.hash);
        if (target && this.marks[target[1]]) {
            this.marks[target[1]][0].scrollIntoView({ block: 'center' });
            this.marks[target[1]].forEach((m) => m.classList.add('desk-mark--on'));
            if (this.railOn) this.$nextTick(() => this.activate(Number(target[1])));
        }
        this.resume();
    },

    // The notes whose piece is in the text, in the order of their pieces
    get placed() {
        return this.notes.filter((n) => this.marks[n.id]);
    },

    // Sets up the margin of a source page or entry: shown on a wide screen when the page has notes, unless the reader hid it
    margin() {
        // a source page's sheet, or an entry's text (step 14.687)
        this.rail = document.querySelector('[data-note-rail]');
        if (!this.rail) return;
        this.page = document.querySelector('[data-note-page]');
        try { this.marginWanted = localStorage.getItem(MARGIN) !== 'off'; } catch (e) { /* storage closed */ }
        const wide = window.matchMedia('(min-width: 1280px)');
        this.wide = wide.matches;
        wide.addEventListener('change', (e) => { this.wide = e.matches; this.sync(); });
        // the sheet's size changes with the window, the fonts and the page's width: the cards follow
        new ResizeObserver(() => this.layout()).observe(this.rail.parentElement);
        this.sync();
    },

    setMargin(on) {
        this.marginWanted = on;
        try { localStorage.setItem(MARGIN, on ? 'on' : 'off'); } catch (e) { /* storage closed */ }
        // a note being written goes on in the box under the page (sync()), not lost
        if (!on && !this.draft) this.activate(null, true);
        this.sync();
    },

    // The margin shown or not, as the screen, the reader's choice and the page's notes say
    sync() {
        if (!this.rail) return;
        // a page whose first note is being written has the margin for it already
        this.railOn = this.wide && this.marginWanted && (this.placed.length > 0 || this.draft);
        if (!this.railOn && this.draft) { this.cancelDraft(true); this.writing = true; }
        if (!this.railOn) this.editing = null;
        this.page?.classList.toggle('note-margin-on', this.railOn);
        if (this.railOn) this.shown = null;
        else if (this.sized) { this.sized = 0; this.rail.parentElement.style.paddingBottom = ''; }
        this.$nextTick(() => this.layout());
    },

    // Each card level with the first line of its piece, below the margin's head. A card that would cover the one
    // above it goes down; the card in hand stands at its piece, and those above it go up to make room for it.
    layout() {
        if (!this.railOn || !this.rail) return;
        // a note longer than its three lines gets «ادامه» (a class of its card, which the CSS shows it by), measured
        // while the card is short
        this.rail.querySelectorAll('[data-rail-note]').forEach((card) => {
            const body = card.querySelector('[data-note-body]');
            if (Number(card.dataset.railNote) === this.active || !body) return;
            card.classList.toggle('note-card--long', body.scrollHeight > body.clientHeight + 2);
        });
        const top = this.rail.getBoundingClientRect().top;
        const head = this.rail.querySelector('[data-note-rail-head]')?.offsetHeight || 0;
        const gap = 8;
        const ids = this.placed.map((n) => n.id).concat(this.draft ? ['draft'] : []);
        const items = ids.map((id) => {
            const el = this.rail.querySelector('[data-rail-note="' + id + '"]');
            const first = this.marksOf(id)?.[0];
            if (!el || !first) return null;
            const rect = first.getClientRects()[0] || first.getBoundingClientRect();
            return { id, el, want: Math.max(head + gap, rect.top - top - 6), height: el.offsetHeight };
        }).filter(Boolean).sort((a, b) => a.want - b.want);
        if (!items.length) return;
        let pin = items.findIndex((i) => i.id === this.active);
        if (pin < 0) pin = 0;
        items[pin].at = items[pin].want;
        for (let i = pin + 1; i < items.length; i++) {
            items[i].at = Math.max(items[i].want, items[i - 1].at + items[i - 1].height + gap);
        }
        for (let i = pin - 1; i >= 0; i--) {
            items[i].at = Math.min(items[i].want, items[i + 1].at - items[i].height - gap);
        }
        // pushed above the head: the whole stack goes down
        const over = head + gap - items[0].at;
        if (over > 0) {
            items[0].at += over;
            for (let i = 1; i < items.length; i++) items[i].at = Math.max(items[i].at, items[i - 1].at + items[i - 1].height + gap);
        }
        items.forEach((i) => { i.el.style.top = i.at + 'px'; });
        // a stack longer than the sheet: the room under the sheet grows, so the cards do not cover what follows
        const last = items[items.length - 1];
        const need = Math.ceil(last.at + last.height + gap);
        const sheet = this.rail.parentElement;
        const room = Math.max(0, need - (sheet.offsetHeight - this.sized));
        if (room !== this.sized) {
            this.sized = room;
            sheet.style.paddingBottom = room ? room + 'px' : '';
        }
        this.drawLine();
    },

    // The line from the end of the piece along its last line to the sheet's edge, and on to its card
    drawLine() {
        const id = this.hover ?? this.active;
        const marks = id !== null && this.railOn ? this.marksOf(id) : null;
        const card = marks && this.rail.querySelector('[data-rail-note="' + id + '"]');
        if (!card) { this.line = ''; return; }
        const rects = marks.flatMap((m) => [...m.getClientRects()]);
        const box = this.rail.getBoundingClientRect();
        const sheet = this.rail.parentElement.getBoundingClientRect();
        // the margin on the sheet's left or right: the line leaves the piece at its side nearest the margin
        const left = box.left < sheet.left;
        const near = rects.reduce((a, r) => (left ? r.left < a.left : r.right > a.right) ? r : a);
        const x0 = (left ? near.left : near.right) - box.left;
        const y0 = near.bottom - box.top;
        const edge = (left ? sheet.left : sheet.right) - box.left;
        // the card's place as laid out, not as it is while it slides there
        const x1 = left ? box.width : 0;
        const y1 = (parseFloat(card.style.top) || 0) + 14;
        this.line = `M ${x0} ${y0} H ${edge} L ${x1} ${y1}`;
        this.lineTone = this.notes.find((n) => n.id === id)?.mine === false ? 'public' : '';
    },

    // A mark inside a link of the text (an entry's heading, a record's line): the click opens the mark's note, not the
    // link, which the note then offers. The link's own handler (a catalogue's viewer) does not run either.
    through(e) {
        const a = e.target.closest?.('a[href]');
        if (!a || !this.root.contains(a)) { this.via = null; return; }
        e.preventDefault();
        e.stopPropagation();
        this.via = { href: a.href, text: a.textContent.replace(/\s+/g, ' ').trim().slice(0, 80) };
    },

    hoverOn(id) {
        this.hover = id;
        this.light();
        this.drawLine();
    },

    // The card in hand, opened whole, with its piece lit and the line drawn; null puts it down
    activate(id, force = false) {
        if (this.active === id) return;
        // a note being written or edited is not put down by a click elsewhere or Escape
        if (!force && (this.draft || this.editing !== null)) return;
        if (this.draft) this.cancelDraft(true);
        this.editing = null;
        this.active = id;
        this.light();
        this.$nextTick(() => {
            this.layout();
            const card = id !== null && this.rail?.querySelector('[data-rail-note="' + id + '"]');
            if (card) {
                const r = card.getBoundingClientRect();
                if (r.bottom > window.innerHeight || r.top < 0) card.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        });
    },

    light() {
        Object.entries(this.marks).forEach(([id, marks]) => {
            const on = Number(id) === this.active || Number(id) === this.hover;
            marks.forEach((m) => m.classList.toggle('desk-mark--on', on));
        });
    },

    get publicCount() {
        return this.notes.filter((n) => n.public === 'published' && this.marks[n.id]).length;
    },

    // Back from the sign-in: the selection the guest made opens in the writing box
    resume() {
        let pending = null;
        try { pending = JSON.parse(sessionStorage.getItem(PENDING) || 'null'); } catch (e) { /* none */ }
        if (!pending || pending.path !== location.pathname || config.guest) return;
        sessionStorage.removeItem(PENDING);
        const range = locate(this.root, [pending.anchor])[0];
        if (!range) return;
        range.startContainer.parentElement?.scrollIntoView({ block: 'center' });
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        this.anchor = pending.anchor;
        this.open_(pending.what);
    },

    draw(notes) {
        const ranges = locate(this.root, notes);
        notes.forEach((note, i) => {
            // a note written on this text's other address whose piece is not here is that address's (step 14.687)
            if (!ranges[i]) { if (note.mine !== false && !note.elsewhere) this.lost.push(note); return; }
            this.marks[note.id] = wrap(ranges[i], () => {
                const mark = document.createElement('mark');
                mark.className = note.mine === false ? 'desk-mark desk-mark--public' : 'desk-mark';
                mark.dataset.deskNote = note.id;
                mark.addEventListener('click', (e) => this.open(note, e));
                mark.addEventListener('mouseenter', () => { if (this.railOn) this.hoverOn(note.id); });
                mark.addEventListener('mouseleave', () => { if (this.railOn) this.hoverOn(null); });
                return mark;
            });
        });
    },

    check() {
        if (this.writing || this.linking || this.fixing || this.draft) return;
        const sel = window.getSelection();
        const range = sel && !sel.isCollapsed && sel.rangeCount ? sel.getRangeAt(0) : null;
        if (!range || !this.root || !this.root.contains(range.commonAncestorContainer) || !fold(sel.toString())) {
            this.button = false;
            return;
        }
        const rect = range.getBoundingClientRect();
        this.x = rect.left + rect.width / 2;
        // a long selection may end below the window: the button stays in sight
        this.y = Math.max(8, Math.min(rect.bottom, window.innerHeight - 48));
        this.button = true;
        // a selection near the screen's edge: the bar, centred under it, stays inside the screen (a phone's is
        // narrower than the bar's three buttons side by side)
        this.$nextTick(() => {
            const half = (this.$refs.bar?.offsetWidth || 0) / 2;
            if (half) this.x = Math.min(Math.max(this.x, half + 8), window.innerWidth - half - 8);
        });
    },

    start(what = 'note') {
        const sel = window.getSelection();
        if (!sel.rangeCount) return;
        this.anchor = capture(this.root, sel.getRangeAt(0));
        if (!this.anchor) return;
        if (this.moving) { this.move(this.moving, this.anchor); return; }
        if (config.guest) {
            sessionStorage.setItem(PENDING, JSON.stringify({ path: location.pathname, anchor: this.anchor, what }));
            location.href = config.login + '?intended=' + encodeURIComponent(location.pathname + location.search);
            return;
        }
        this.open_(what);
    },

    // Opens the writing box, or the linking box (step 14.591)
    open_(what) {
        this.button = false;
        this.shown = null;
        this.shownLink = null;
        this.shownFix = null;
        if (what === 'fix') {
            this.fixing = true;
            this.writing = false;
            this.linking = false;
            this.fix = { replacement: this.anchor.quote, kind: 'typo', reason: '' };
            this.$nextTick(() => this.$refs.fix?.focus());
            return;
        }
        this.fixing = false;
        if (what === 'link') {
            this.linking = true;
            this.writing = false;
            this.target = { type: this.target.type, id: null, row: null, page: '' };
            this.pageSource = null;
            this.q = '';
            this.found = [];
            this.$nextTick(() => this.$refs.q?.focus());
            return;
        }
        this.linking = false;
        this.body = '';
        if (this.railOn && this.startDraft()) return;
        this.writing = true;
        this.$nextTick(() => this.$refs.body?.focus());
    },

    // The writing card in the margin, level with the piece, which stays marked while the selection is gone
    startDraft() {
        const sel = window.getSelection();
        const range = sel?.rangeCount && !sel.isCollapsed ? sel.getRangeAt(0) : locate(this.root, [this.anchor])[0];
        if (!range) return false;
        this.draftMarks = wrap(range.cloneRange(), () => {
            const mark = document.createElement('mark');
            mark.className = 'desk-mark desk-mark--draft';
            return mark;
        });
        if (!this.draftMarks.length) return false;
        sel?.removeAllRanges();
        this.pub = false;
        this.editing = null;
        this.hover = null;
        this.draft = true;
        this.active = 'draft';
        this.light();
        this.$nextTick(() => {
            this.layout();
            this.$refs.draftBody?.focus({ preventScroll: true });
        });
        return true;
    },

    // The writing card put away; `keep` leaves its words for the box that takes its place
    cancelDraft(keep = false) {
        unwrap(this.draftMarks);
        this.draftMarks = [];
        this.draft = false;
        this.active = null;
        if (!keep) this.body = '';
        this.light();
        this.$nextTick(() => this.layout());
    },

    marksOf(id) {
        return id === 'draft' ? this.draftMarks : this.marks[id];
    },

    edit(note) {
        this.editing = note.id;
        this.editBody = note.body ?? '';
        // the card's textarea is inside a loop of the margin, which $refs does not reach
        this.$nextTick(() => { this.layout(); this.rail?.querySelector('[data-rail-edit-body]')?.focus(); });
    },

    // The writer's note saved from its card: a public one edited goes to review again (NotesController::update)
    async saveEdit(note) {
        const body = this.editBody.trim();
        if (!body || this.saving) return;
        this.saving = true;
        try {
            const res = await fetch(config.notesUrl + '/' + note.id, {
                method: 'PATCH',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({ body }),
            });
            if (!res.ok) throw new Error(res.status);
            const saved = await res.json();
            Object.assign(note, { html: saved.html, body: saved.body, public: saved.public, review_note: saved.review_note });
            this.editing = null;
            this.$nextTick(() => this.layout());
        } catch (e) {
            alert(t('ذخیره نشد؛ دوباره بکوشید.'));
        }
        this.saving = false;
    },

    async search() {
        this.target.id = null;
        this.target.row = null;
        this.target.page = '';
        this.pageSource = null;
        const q = this.q.trim();
        if (q.length < 1) { this.found = []; return; }
        this.searching = true;
        const page = this.target.type === 'page';
        try {
            // a page's address pasted: /sources/monzavi/5/page/3366 (step 14.693)
            const address = page && /\/sources\/([^/?#\s]+)\/(\d+)\/page\/(\d+)/.exec(q);
            if (address) {
                this.found = [];
                await this.pickSource({ code: decodeURIComponent(address[1]) }, Number(address[2]), address[3]);
            } else {
                const type = page ? 'source' : this.target.type;
                const res = await fetch(config.lookup + '?type=' + encodeURIComponent(type) + '&q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                this.found = res.ok ? await res.json() : [];
                if (this.found.length === 1) this.pick(this.found[0]);
            }
        } catch (e) { this.found = []; }
        this.searching = false;
    },

    // A record of the results chosen; for a page, the source whose volume and page are chosen next
    pick(r) {
        if (this.target.type === 'page') { this.pickSource({ id: r.id }); return; }
        this.target.id = r.id;
        this.target.row = r;
    },

    async pickSource(by, volumeNumber = null, page = '') {
        const query = by.code ? 'code=' + encodeURIComponent(by.code) : 'source=' + by.id;
        const res = await fetch(config.linkVolumes + '?' + query, { headers: { Accept: 'application/json' } });
        const data = res.ok ? await res.json() : null;
        this.pageSource = data || { source: null, volumes: [] };
        const volume = data?.volumes.find((v) => v.number === volumeNumber) || data?.volumes[0];
        this.target.id = volume ? volume.id : null;
        this.target.page = volume && page ? String(page) : '';
        this.$nextTick(() => this.$refs.page?.focus());
    },

    // the chosen volume of the chosen source
    pageVolume() {
        return this.pageSource?.volumes.find((v) => v.id === Number(this.target.id)) || null;
    },

    // a volume with no title of its own, by its number in the page's digits
    volumeName(v) {
        return num(v.number);
    },

    // the volume's first and last page, as a hint
    pageRange() {
        const v = this.pageVolume();
        return v ? t('از :first تا :last', { first: num(v.first, { useGrouping: false }), last: num(v.last, { useGrouping: false }) }) : '';
    },

    // «[source]، ج ۳، ص ۱۲۰», as the link will read
    pageLabel() {
        const v = this.pageVolume();
        const page = this.pageNumber();
        if (!v || !page) return '';
        const unit = this.pageSource.unit + ' ' + num(page, { useGrouping: false });
        return this.pageSource.source.label + '، ' + (this.pageSource.volumes.length > 1 ? t('ج') + ' ' + num(v.number) + '، ' + unit : unit);
    },

    // the page typed, in any digits; 0 when it is not a number
    pageNumber() {
        const latin = String(this.target.page).trim().replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
        return /^\d+$/.test(latin) ? Number(latin) : 0;
    },

    linkReady() {
        return this.target.type === 'page' ? !!(this.pageVolume() && this.pageLabel()) : !!this.target.id;
    },

    async saveLink() {
        if (!this.linkReady() || this.saving) return;
        this.saving = true;
        try {
            const res = await fetch(config.linkStore, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({
                    link: { type: config.kind, id: config.id, page: config.page || null }, anchor: this.anchor,
                    target: { type: this.target.type, id: this.target.id, page: this.target.type === 'page' ? this.pageNumber() : null }, credit_name: this.credit,
                }),
            });
            const saved = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(saved.message || res.status);
            if (!this.links.some((l) => l.id === saved.id)) { this.links.push(saved); this.drawLinks([saved]); }
            window.getSelection().removeAllRanges();
            this.linking = false;
        } catch (e) {
            alert(typeof e.message === 'string' && e.message.length > 4 ? e.message : t('پیوند ذخیره نشد؛ دوباره بکوشید.'));
        }
        this.saving = false;
    },

    async saveFix() {
        if (this.saving || !this.fix.replacement.trim()) return;
        this.saving = true;
        try {
            const res = await fetch(config.correctionStore, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({
                    link: { type: config.kind, id: config.id, page: config.page || null }, anchor: this.anchor,
                    replacement: this.fix.replacement, kind: this.fix.kind, reason: this.fix.reason, credit_name: this.credit,
                }),
            });
            const saved = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(saved.message || res.status);
            window.getSelection().removeAllRanges();
            this.fixing = false;
            // a typo written in: the page shows the text as it now is
            if (saved.reload) { location.reload(); return; }
            this.corrections.push(saved);
            this.drawFixes([saved]);
        } catch (e) {
            alert(typeof e.message === 'string' && e.message.length > 4 ? e.message : t('ذخیره نشد؛ دوباره بکوشید.'));
        }
        this.saving = false;
    },

    drawFixes(fixes) {
        const ranges = locate(this.root, fixes);
        fixes.forEach((fix, i) => {
            if (!ranges[i]) return;
            this.fixMarks[fix.id] = wrap(ranges[i], () => {
                const mark = document.createElement('mark');
                mark.className = 'desk-fix' + (fix.status === 'pending' ? ' desk-fix--pending' : '');
                mark.dataset.textFix = fix.correction;
                mark.addEventListener('click', (e) => this.openFix(fix, e));
                return mark;
            });
        });
    },

    openFix(fix, e) {
        if (window.getSelection()?.toString()) return;
        e.stopPropagation();
        this.through(e);
        const rect = e.target.getBoundingClientRect();
        this.px = rect.left + rect.width / 2;
        this.py = rect.bottom;
        this.shown = null;
        this.shownLink = null;
        this.shownFix = fix;
    },

    async removeFix(fix) {
        if (!confirm(t('این پیشنهاد پس گرفته شود؟'))) return;
        const res = await fetch(config.correctionsUrl + '/' + fix.correction, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf } });
        if (!res.ok) { alert(t('پس گرفته نشد؛ دوباره بکوشید.')); return; }
        unwrap(this.fixMarks[fix.id] || []);
        delete this.fixMarks[fix.id];
        this.corrections = this.corrections.filter((c) => c.id !== fix.id);
        this.shownFix = null;
    },

    drawLinks(links) {
        const ranges = locate(this.root, links);
        links.forEach((link, i) => {
            if (!ranges[i]) return;
            this.linkMarks[link.id] = wrap(ranges[i], () => {
                const mark = document.createElement('mark');
                mark.className = 'desk-link' + (link.status === 'published' ? '' : ' desk-link--pending');
                mark.dataset.textLink = link.link;
                mark.addEventListener('click', (e) => this.openLink(link, e));
                return mark;
            });
        });
    },

    openLink(link, e) {
        if (window.getSelection()?.toString()) return;
        e.stopPropagation();
        this.through(e);
        const rect = e.target.getBoundingClientRect();
        this.px = rect.left + rect.width / 2;
        this.py = rect.bottom;
        this.shown = null;
        this.shownLink = link;
    },

    async removeLink(link) {
        if (!confirm(t('این پیوند پاک شود؟'))) return;
        const res = await fetch(config.linksUrl + '/' + link.link, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf } });
        if (!res.ok) { alert(t('پاک نشد؛ دوباره بکوشید.')); return; }
        unwrap(this.linkMarks[link.id] || []);
        delete this.linkMarks[link.id];
        this.links = this.links.filter((l) => l.id !== link.id);
        this.shownLink = null;
    },

    async save() {
        if (!this.body.trim() || this.saving) return;
        this.saving = true;
        try {
            const res = await fetch(config.store, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
                body: JSON.stringify({
                    body: this.body, link: { type: config.kind, id: config.id, page: config.page || null }, anchor: this.anchor,
                    public: this.pub, credit_name: this.credit,
                }),
            });
            if (!res.ok) throw new Error(res.status);
            const saved = await res.json();
            const note = {
                id: saved.id, html: saved.html, body: saved.body, quote: this.anchor.quote, prefix: this.anchor.prefix, suffix: this.anchor.suffix,
                mine: true, public: saved.public, credit: saved.credit_name, review_note: null,
            };
            const inMargin = this.draft;
            if (inMargin) this.cancelDraft();
            this.notes.push(note);
            this.draw([note]);
            this.sync();
            if (inMargin) this.$nextTick(() => this.activate(note.id));
            window.getSelection().removeAllRanges();
            this.writing = false;
            config.count += 1;
            window.dispatchEvent(new CustomEvent('desk-note-count', { detail: config.count }));
        } catch (e) {
            alert(t('یادداشت ذخیره نشد؛ دوباره بکوشید.'));
        }
        this.saving = false;
    },

    open(note, e) {
        if (window.getSelection()?.toString()) return;
        // every note where the click fell, the innermost first: two notes' pieces may lie over each other
        const ids = [];
        for (let el = e.target; el && el !== this.root; el = el.parentElement) {
            const id = Number(el.dataset?.deskNote);
            if (id && !ids.includes(id)) ids.push(id);
        }
        if (!ids.length) ids.push(note.id);
        // in the margin the note is in sight already: a mark inside a link leaves the link to work. A second click
        // on the same place takes the next of its notes in hand.
        if (this.railOn) {
            if (e.target.closest?.('a[href]')) return;
            e.stopPropagation?.();
            this.activate(ids[(ids.indexOf(this.active) + 1) % ids.length]);
            return;
        }
        // the outer marks' own handlers would open their note over this one
        e.stopPropagation?.();
        if (e.preventDefault) this.through(e); else this.via = null;
        const rect = e.target.getBoundingClientRect();
        this.px = rect.left + rect.width / 2;
        this.py = rect.bottom;
        this.stack = ids;
        this.show(ids[0]);
    },

    // One of the notes where the click fell, shown with its piece lit
    show(id) {
        this.shown = this.notes.find((n) => n.id === id) || null;
        Object.values(this.marks).flat().forEach((m) => m.classList.toggle('desk-mark--on', m.dataset.deskNote === String(id)));
    },

    step(d) {
        const n = this.stack.length;
        if (n < 2) return;
        this.show(this.stack[(this.stack.indexOf(this.shown?.id) + d + n) % n]);
    },

    // A lost note's piece, chosen anew by its writer (step 14.589)
    async move(note, anchor) {
        this.button = false;
        const res = await fetch(config.notesUrl + '/' + note.id + '/links/' + note.link + '/anchor', {
            method: 'PATCH',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
            body: JSON.stringify({ anchor }),
        });
        if (!res.ok) { alert(t('ذخیره نشد؛ دوباره بکوشید.')); return; }
        const saved = await res.json();
        Object.assign(note, anchor, { public: saved.public });
        this.lost = this.lost.filter((n) => n.id !== note.id);
        this.moving = null;
        window.getSelection().removeAllRanges();
        this.draw([note]);
        this.sync();
    },

    // Opens a public note from the list under the text: its piece comes into sight
    reveal(note, e) {
        const mark = this.marks[note.id]?.[0];
        if (!mark) return;
        mark.scrollIntoView({ block: 'center' });
        setTimeout(() => this.open(note, { target: mark }), 300);
        e.stopPropagation();
    },

    async setPublic(note, on) {
        const res = await fetch(config.notesUrl + '/' + note.id + '/public', {
            method: 'PATCH',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf },
            body: JSON.stringify({ public: on, credit_name: note.credit || this.credit }),
        });
        if (!res.ok) { alert(t('ذخیره نشد؛ دوباره بکوشید.')); return; }
        const saved = await res.json();
        note.public = saved.public;
        note.credit = saved.credit_name;
        note.review_note = saved.review_note;
        if (!this.railOn) this.shown = { ...note };
        const i = this.notes.findIndex((n) => n.id === note.id);
        if (i >= 0) this.notes[i] = note;
        this.$nextTick(() => this.layout());
    },

    close() {
        this.shown = null;
        this.stack = [];
        Object.values(this.marks).flat().forEach((m) => m.classList.remove('desk-mark--on'));
    },

    async remove(note) {
        if (!confirm(t('این یادداشت پاک شود؟'))) return;
        const res = await fetch(config.notesUrl + '/' + note.id, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf } });
        if (!res.ok) { alert(t('پاک نشد؛ دوباره بکوشید.')); return; }
        unwrap(this.marks[note.id] || []);
        delete this.marks[note.id];
        this.notes = this.notes.filter((n) => n.id !== note.id);
        this.lost = this.lost.filter((n) => n.id !== note.id);
        this.shown = null;
        if (this.active === note.id) this.active = null;
        if (this.hover === note.id) this.hover = null;
        this.sync();
        if (note.elsewhere) return;
        config.count = Math.max(0, config.count - 1);
        window.dispatchEvent(new CustomEvent('desk-note-count', { detail: config.count }));
    },
});
