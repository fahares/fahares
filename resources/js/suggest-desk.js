// The suggestion modal shared by record pages. Per-field buttons dispatch
// `suggest-field` with {field}; the general button dispatches it with {general: true} (and an optional starting {value}).
// «مشارکت در این صفحه» dispatches it with {choose: true} (step 14.603): the window first asks what the reader wants to
// say (config.cards), and each answer opens only its own form; fixing a value turns on the ✎ of the fields instead.
// «افزودن یادداشت» of a copy's page dispatches it with {newNote: true}: the form then asks the note's type, which is the field.
// Only signed-in users suggest (backlog item 76), but a guest fills the form first (step 14.156): the sign-in dialog
// comes at «ارسال». Its short sign-up sends the waiting suggestion at once; signing in another way returns to the same
// page with `?suggest=<key>`, which reopens the same form. What was typed is kept in sessionStorage meanwhile.
// Templates read field.* before any field is chosen, so "no field" is a blank object, never null
import { t } from './i18n';
const BLANK_FIELD = { name: null, label: '', input: '', current: null, prefill: '', pending: 0 };
// The inputs the edit mode edits in place (backlog item 67); the rest open the form, with its direct-edit button
const INLINE_INPUTS = ['text', 'textarea', 'list', 'quote', 'integer', 'hijri_date', 'choice', 'choices', 'boolean', 'person'];
// How long «بازگردانی» stays after an edit in place
const UNDO_SHOWN_MS = 20000;

export default (config) => ({
    config,
    open: false,
    mode: 'field',
    field: BLANK_FIELD,
    value: '',
    // «نامعلوم است»: the field is asked to be emptied, and no value goes with it (step 14.690)
    clear: false,
    // The value that goes with the field's own: a title's transliteration (field.pair)
    pairValue: '',
    // A note to add to a copy (step 14.318): the form asks its type, and the field is «note_new_<type>» once chosen
    picking: false,
    newNoteName: '',
    rationale: '',
    // The ready-made ground of a suggestion (config.basis); `rationale` is then its optional detail
    basisKey: '',
    personId: null,
    personResults: [],
    personTimer: null,
    relationKey: '',
    targetQuery: '',
    targetResults: [],
    target: null,
    targetTimer: null,
    // The name shown beside the correction once approved: on by default, the submitter may untick it
    creditOn: true,
    creditName: '',
    // A person connected with the copy (relation person_role)
    roleKey: '',
    roleName: '',
    // The work's people row a removal is about (relation person_role_removed, from that row's own button)
    roleRowId: null,
    // The copy moved or was renumbered (relation relocate)
    newShelfmark: '',
    // The volume of a source a cataloger suggestion is about, '' for all (relation volume_cataloger, step 14.58)
    volumeId: '',
    // Research notes
    noteType: '',
    note: {},
    noteFiles: [],
    // A note's images from before, while it is edited: {index, url, keep}
    keptFiles: [],
    rightsOk: false,
    submitting: false,
    errors: {},
    done: null,
    // The form being filled, as a key for the return address and the saved draft: field.<name>, general[.<relation>] or note
    formKey: null,
    // Sign-in dialog for guests
    gate: false,
    gateErrors: {},
    gateBusy: false,
    // A guest pressed «ارسال»: the suggestion goes out as soon as the dialog's sign-up succeeds
    pendingSend: false,
    // Signed up in the dialog without a reload: the page around the form still shows a guest's header
    signedUpHere: false,
    // The date conflict the form answers (step 14.169): a note beside a date opened it, here or from the other record's page
    conflictId: null,
    // The edit mode's editor in place (backlog item 67): where it stands on the page, and the edit to take back
    inline: false,
    inlinePos: { top: 0, left: 0, width: 420 },
    undo: null,
    undoTimer: null,
    undoBusy: false,
    // ...and its «correction of substance»: filed as an adopted reading with its source (config.readingUrl)
    documented: false,
    publicNote: '',
    previousStanding: 'superseded',
    // One of the user's own suggestions, opened from «پیشنهادهای من» with ?edit_suggestion= (backlog item 33):
    // config.editing while its form is open, and its id once it is saved
    editing: null,
    editedId: null,

    init() {
        if (this.config.editing) {
            this.$nextTick(() => this.startEdit());
            return;
        }
        const params = new URLSearchParams(window.location.search);
        const key = params.get('suggest');
        if (!key) return;
        // Back from signing in: drop the parameter and open the form the guest asked for
        params.delete('suggest');
        const conflict = params.get('conflict');
        const prefill = params.get('prefill');
        params.delete('conflict');
        params.delete('prefill');
        const query = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
        // A guest gets the form only when a conflict note of another page sent them here; signing in comes at «ارسال»
        if (!this.config.signedIn && !conflict) return;
        const detail = this.detailFor(key);
        if (!detail) return;
        if (conflict && !detail.mode) detail.conflict = conflict;
        if (conflict && prefill && detail.general) detail.value = prefill;
        // Bring the field itself into view too, for when the form closes
        if (detail.field) document.querySelector(`[data-suggest-field="${CSS.escape(detail.field)}"]`)?.scrollIntoView({ block: 'center' });
        this.$nextTick(() => this.start(detail));
    },

    // The form of the suggestion being edited, filled with what it says now; its kind and field stay
    startEdit() {
        const edit = this.config.editing;
        if (edit.detail.field) document.querySelector(`[data-suggest-field="${CSS.escape(edit.detail.field)}"]`)?.scrollIntoView({ block: 'center' });
        this.start({ ...edit.detail, form: true, editing: true, conflict: edit.conflict ?? undefined });
        Object.assign(this, JSON.parse(JSON.stringify(edit.state)));
        this.open = true;
    },

    // After the edit is saved, or when another form is opened: the page's address no longer asks for it
    stopEditing() {
        this.config.editing = null;
        this.editing = null;
        const params = new URLSearchParams(window.location.search);
        if (!params.has('edit_suggestion')) return;
        params.delete('edit_suggestion');
        const query = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
    },

    keyFor(detail) {
        if (detail.mode) return 'mode';
        if (detail.choose) return 'choose';
        if (detail.note) return 'note';
        if (detail.newNote) return 'newnote';
        if (detail.general) return detail.relation ? 'general.' + detail.relation : 'general';
        return 'field.' + detail.field;
    },

    detailFor(key) {
        const [kind, ...rest] = key.split('.');
        const name = rest.join('.');
        if (kind === 'mode') return { mode: true };
        if (kind === 'choose') return { choose: true };
        if (kind === 'note') return Object.keys(this.config.noteTypes).length ? { note: true } : null;
        if (kind === 'newnote') return this.config.newNotes ? { newNote: true } : null;
        if (kind === 'general') return name ? { general: true, relation: name } : { general: true };
        return kind === 'field' && this.config.fields[name] ? { field: name } : null;
    },

    // Where to come back after signing in: this page, with the form to reopen
    get intended() {
        const params = new URLSearchParams(window.location.search);
        params.set('suggest', this.formKey ?? 'mode');
        if (this.conflictId) params.set('conflict', this.conflictId);
        return window.location.pathname + '?' + params.toString();
    },

    authUrl(base) {
        return base + '?intended=' + encodeURIComponent(this.intended);
    },

    draftKey() {
        return 'suggest-draft:' + window.location.pathname + ':' + this.formKey;
    },

    saveDraft() {
        if (!this.formKey || ['mode', 'choose'].includes(this.formKey) || this.editing) return;
        const draft = {
            value: this.value, clear: this.clear, pairValue: this.pairValue, rationale: this.rationale, basisKey: this.basisKey, personId: this.personId, relationKey: this.relationKey,
            roleKey: this.roleKey, roleName: this.roleName, newShelfmark: this.newShelfmark, volumeId: this.volumeId,
            noteType: this.noteType, note: this.note, creditOn: this.creditOn, creditName: this.creditName, newNoteName: this.newNoteName,
        };
        try { sessionStorage.setItem(this.draftKey(), JSON.stringify(draft)); } catch (e) { /* storage blocked */ }
    },

    restoreDraft() {
        let draft = null;
        try { draft = JSON.parse(sessionStorage.getItem(this.draftKey()) ?? 'null'); } catch (e) { /* storage blocked */ }
        if (draft) Object.assign(this, draft);
    },

    clearDraft() {
        try { sessionStorage.removeItem(this.draftKey()); } catch (e) { /* storage blocked */ }
    },

    start(detail) {
        if (detail.editing) {
            this.editing = this.config.editing;
        } else if (this.editing) {
            this.stopEditing();
        }
        this.editedId = null;
        this.keptFiles = [];
        this.formKey = this.keyFor(detail);
        this.conflictId = detail.conflict ?? null;
        if (detail.mode) {
            // Back from signing in with nothing typed yet
            this.$store.suggest.on = true;
            return;
        }
        this.errors = {};
        this.done = null;
        if (detail.choose) {
            // The window's first step: what the reader wants to say
            this.mode = 'choose';
            this.field = BLANK_FIELD;
            this.relationKey = '';
            this.inline = false;
            this.pendingSend = false;
            this.open = true;
            return;
        }
        this.personId = null;
        this.personResults = [];
        this.clear = false;
        this.rationale = '';
        this.basisKey = '';
        this.relationKey = '';
        this.targetQuery = '';
        this.targetResults = [];
        this.target = null;
        this.roleKey = '';
        this.roleName = '';
        this.roleRowId = null;
        this.newShelfmark = '';
        this.volumeId = '';
        this.picking = Boolean(detail.newNote);
        this.newNoteName = '';
        if (detail.newNote) {
            this.mode = 'field';
            this.field = BLANK_FIELD;
            this.value = '';
            this.pairValue = '';
        } else if (detail.note) {
            this.mode = 'note';
            this.field = BLANK_FIELD;
            this.noteType = Object.keys(this.config.noteTypes)[0] ?? '';
            this.note = {};
            this.noteFiles = [];
            this.rightsOk = false;
        } else if (detail.general) {
            this.mode = 'general';
            this.field = BLANK_FIELD;
            // e.g. «گزارش نشانی نادرست» starts the text with the reference it is about
            this.value = detail.value ?? '';
            // Opened for one relation type, e.g. from «اشخاص مرتبط با نسخه»
            if (detail.relation && this.config.relations.some((r) => r.key === detail.relation)) this.relationKey = detail.relation;
        } else {
            this.mode = 'field';
            this.field = { name: detail.field, ...this.config.fields[detail.field] };
            this.value = this.field.prefill;
            this.pairValue = this.field.pair?.current ?? '';
            if (this.editsInPlace(detail)) {
                this.openInline(detail.field);
                return;
            }
        }
        this.inline = false;
        this.toggleCredit();
        if (!this.editing) this.restoreDraft();
        if (this.picking) this.chooseNewNote();
        // Opened from one of the record's people rows: its role, person or name, and the row itself (over any draft)
        // Opened with the other record chosen, e.g. from «احتمالاً همان نسخه» (step 14.16)
        if (this.relationKey && detail.target && !detail.roleRowId) {
            this.target = detail.target;
            if (detail.role) this.roleKey = detail.role;
        }
        // Opened from one volume's catalogers on a source page
        if (this.relationKey && detail.volume) {
            this.volumeId = String(detail.volume);
            if (detail.role) this.roleKey = detail.role;
        }
        if (this.relation?.apply === 'volume_cataloger' && !this.roleKey) this.roleKey = 'cataloger';
        if (this.relationKey && detail.roleRowId) {
            this.roleKey = detail.role ?? '';
            this.roleName = detail.roleName ?? '';
            this.target = detail.target ?? null;
            this.roleRowId = detail.roleRowId;
        }
        this.pendingSend = false;
        this.open = true;
    },

    get clearing() {
        return this.mode === 'field' && this.clear && Boolean(this.field.clearable);
    },

    // One of the window's choices (step 14.603): a card of config.cards, «field» (the ✎ of the fields), «note» or «free»
    pickCard(key) {
        if (key === 'field') {
            this.open = false;
            this.$store.suggest.on = true;
            return;
        }
        if (key === 'note') this.start({ note: true });
        else if (key === 'free') this.start({ general: true });
        else this.start({ general: true, relation: key });
    },

    // The card the open general form belongs to: the one that holds its relation, or «free» for the free text
    get cardKey() {
        if (this.mode === 'note') return 'note';
        if (this.mode !== 'general') return null;
        if (!this.relationKey) return 'free';
        return this.config.cards.find((c) => c.relations.some((r) => r.key === this.relationKey))?.key ?? null;
    },

    get card() {
        return this.config.cards.find((c) => c.key === this.cardKey) ?? null;
    },

    // Back to the window's choices; what was typed stays as this form's draft
    backToChoices() {
        this.saveDraft();
        this.start({ choose: true });
    },

    // The grounds offered for this form: a typo is a ground for a field's value only
    get basisOptions() {
        if (this.mode === 'note' || this.mode === 'choose') return [];
        // ...and a note to add is no typo (step 14.318)
        return this.config.basis.filter((b) => (this.mode === 'field' && !this.picking && !this.field.newNote) || !b.fieldOnly);
    },

    get basis() {
        return this.basisOptions.find((b) => b.key === this.basisKey) ?? null;
    },

    // What is stored as the suggestion's ground: the chosen one, then what the submitter added
    get fullRationale() {
        const detail = this.rationale.trim();
        if (!this.basisOptions.length || !this.basis) return detail;
        return this.basis.label + (detail ? ': ' + detail : '');
    },

    toggleCredit() {
        // Start from the submitter's own name the first time the box is ticked
        if (this.creditOn && !this.creditName.trim()) this.creditName = this.config.creditName || this.config.userName || '';
    },

    // The edit mode edits a field in place, unless the ✎ asked for the form (detail.form) or the input needs it
    editsInPlace(detail) {
        return this.$store.edit.on && Boolean(this.config.directUrl) && !detail.form
            && INLINE_INPUTS.includes(this.field.input) && !this.field.adds && !this.field.newNote;
    },

    openInline(name) {
        this.placeInline(name);
        this.open = false;
        this.documented = false;
        this.publicNote = '';
        this.previousStanding = 'superseded';
        this.inline = true;
        this.$nextTick(() => this.$refs.inlineInput?.querySelector('input, textarea, select')?.focus());
    },

    // Fixed under the field and kept there while the page scrolls (@scroll.window): page coordinates go wrong in RTL
    // once anything widens the page, as scrollX is then negative
    placeInline(name = this.field.name) {
        const button = document.querySelector(`[data-suggest-field="${CSS.escape(name)}"]`);
        const block = button?.closest('[data-edit-block]') ?? button?.parentElement;
        const rect = block?.getBoundingClientRect();
        // under a section's or a tall block's ✎ (a heading, a long source text), not under the whole of it
        const below = (block?.tagName === 'SECTION' || (rect && rect.height > 240) ? button : block)?.getBoundingClientRect();
        const width = Math.min(['textarea', 'list', 'quote'].includes(this.field.input) ? 560 : 420, document.documentElement.clientWidth - 16);
        // its right edge on the block's (RTL), kept inside the window
        const right = rect ? rect.right : document.documentElement.clientWidth - 8;
        this.inlinePos = {
            top: (below ? below.bottom : 80) + 6,
            left: Math.max(8, Math.min(right - width, document.documentElement.clientWidth - width - 8)),
            width,
        };
    },

    // «فرم کامل»: the same field in the suggestion form, e.g. to file it as a documented suggestion
    inlineToForm() {
        const name = this.field.name;
        this.inline = false;
        // after this click is done, or the form's own «click outside» would close it at once
        setTimeout(() => this.start({ field: name, form: true }));
    },

    // Puts the page's new text for a field in place: the block around each of its ✎, from the page as the server now renders it
    async refreshField(name) {
        const selector = `[data-suggest-field="${CSS.escape(name)}"]`;
        try {
            const res = await fetch(window.location.href, { headers: { Accept: 'text/html' }, cache: 'no-store' });
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            const now = [...document.querySelectorAll(selector)];
            const fresh = [...doc.querySelectorAll(selector)];
            if (!res.ok || !now.length || now.length !== fresh.length) throw new Error('layout changed');
            now.forEach((button, i) => {
                const block = button.closest('[data-edit-block]') ?? button.parentElement;
                const next = fresh[i].closest('[data-edit-block]') ?? fresh[i].parentElement;
                block.innerHTML = next.innerHTML;
            });
            // ...and the page's readings and correction history, which a reading or its undo changes (step 14.466)
            document.querySelectorAll('[data-edit-refresh]').forEach((section) => {
                const next = doc.querySelector(`[data-edit-refresh="${CSS.escape(section.dataset.editRefresh)}"]`);
                if (next) section.replaceWith(document.importNode(next, true));
            });
        } catch (e) {
            window.location.reload();
        }
    },

    showUndo(logId, name, before) {
        clearTimeout(this.undoTimer);
        this.undo = logId ? { id: logId, name, label: this.field.label, before } : { id: null, name, label: this.field.label };
        this.undoTimer = setTimeout(() => { this.undo = null; }, UNDO_SHOWN_MS);
    },

    async takeBack() {
        if (!this.undo?.id || this.undoBusy) return;
        this.undoBusy = true;
        clearTimeout(this.undoTimer);
        const { id, name, before } = this.undo;
        try {
            const res = await fetch(this.config.undoUrl.replace('__LOG__', id), {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                Object.assign(this.config.fields[name], before);
                await this.refreshField(name);
                this.undo = { id: null, name, label: this.undo.label, undone: true };
            } else {
                this.undo = { ...this.undo, error: data.message || t('بازگردانی انجام نشد.') };
            }
        } catch (e) {
            this.undo = { ...this.undo, error: t('ارتباط با سرور برقرار نشد.') };
        }
        this.undoBusy = false;
        this.undoTimer = setTimeout(() => { this.undo = null; }, UNDO_SHOWN_MS);
    },

    close() {
        if (this.inline) {
            this.inline = false;
            return;
        }
        // The dialog closed without signing in: back to the form, with what was typed
        if (this.gate && this.pendingSend) {
            this.gate = false;
            this.pendingSend = false;
            this.open = true;
            return;
        }
        this.open = false;
        this.gate = false;
        // The header and the account menu of the page are still a guest's
        if (this.signedUpHere) window.location.reload();
    },

    // «انصراف» drops what was typed; closing the window any other way keeps it for next time
    cancel() {
        this.clearDraft();
        this.close();
    },

    // The short sign-up form of the dialog; on success the page reloads at the intended address
    async register(form) {
        this.gateBusy = true;
        this.gateErrors = {};
        const body = new FormData(form);
        body.append('intended', this.intended);
        // No name field in the dialog: the account takes the name written for the credit, if any
        body.append('desk', '1');
        if (this.creditOn && this.creditName.trim()) body.append('name', this.creditName.trim());
        try {
            const res = await fetch(this.config.registerUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
                body,
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && data.csrf && this.pendingSend) {
                // Signed in on this very page: send what was waiting, with the new session's token
                this.config.csrf = data.csrf;
                this.config.signedIn = true;
                this.config.userName = data.name;
                this.signedUpHere = true;
                this.pendingSend = false;
                this.gate = false;
                this.gateBusy = false;
                this.open = true;
                await this.submit();
                return;
            }
            if (res.ok && data.redirect) {
                window.location.assign(data.redirect);
                return;
            }
            this.gateErrors = res.status === 422
                ? Object.fromEntries(Object.entries(data.errors ?? {}).map(([k, v]) => [k, v[0]]))
                : { form: res.status === 429 ? t('تلاش‌ها بیش از حد بود. کمی بعد دوباره تلاش کنید.') : t('ثبت‌نام انجام نشد. صفحه را تازه کنید و دوباره تلاش کنید.') };
        } catch (e) {
            this.gateErrors = { form: t('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.') };
        }
        this.gateBusy = false;
    },

    // The type chosen for a note to add: its field, with what was typed so far kept
    chooseNewNote() {
        const def = this.config.fields[this.newNoteName];
        this.field = def ? { name: this.newNoteName, ...def } : BLANK_FIELD;
        delete this.errors.note_type;
    },

    get noteDef() {
        return this.config.noteTypes[this.noteType] ?? { fields: [], required: [], hint: '' };
    },

    // Shrinks large photos in the browser so each upload stays under the server's 2 MB limit
    async pickFiles(event) {
        const picked = [...event.target.files].slice(0, this.config.maxFiles);
        this.noteFiles = await Promise.all(picked.map((f) => this.shrink(f)));
    },

    async shrink(file, maxSide = 2400, quality = 0.85) {
        if (file.size <= 1.8 * 1024 * 1024) return file;
        const img = await new Promise((resolve, reject) => {
            const i = new Image();
            i.onload = () => resolve(i);
            i.onerror = reject;
            i.src = URL.createObjectURL(file);
        });
        const scale = Math.min(1, maxSide / Math.max(img.width, img.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
        URL.revokeObjectURL(img.src);
        const out = new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
        return out.size > 1.9 * 1024 * 1024 && maxSide > 1200 ? this.shrink(file, maxSide - 600, 0.75) : out;
    },

    get title() {
        if (this.mode === 'note') return t('افزودن یادداشت یا منبع پژوهشی');
        if (this.picking && !this.field.name) return t('پیشنهاد افزودن یادداشت به این نسخه');
        if (this.mode === 'field' && this.field.adds) return t('پیشنهاد :label', { label: this.field.label });
        if (this.mode === 'general') return t('پیشنهاد کلی دربارۀ این :type', { type: this.config.typeLabel });
        return this.field.label.includes('«') ? t('پیشنهاد اصلاح :label', { label: this.field.label }) : t('پیشنهاد اصلاح «:label»', { label: this.field.label });
    },

    get relation() {
        return this.config.relations.find((r) => r.key === this.relationKey) ?? null;
    },

    // A relation's option with both records named, once the other is chosen: ««الف» شرحی است بر «ب»» (step 14.290)
    relationLabel(label) {
        if (this.relation?.apply !== 'record_relation' || !this.target || !this.config.recordLabel) return label;
        const short = (name) => '«' + (name.length > 60 ? name.slice(0, 59) + '…' : name) + '»';
        const [here, chosen] = this.config.type === 'manuscript' ? [t('این نسخه'), t('نسخۀ انتخاب‌شده')] : [t('این اثر'), t('اثر انتخاب‌شده')];
        return label.replace(chosen, short(this.target.label)).replace(here, short(this.config.recordLabel));
    },

    chooseRelation() {
        // a volume's cataloger is most often the one asked about
        if (this.relation?.apply === 'volume_cataloger' && !this.roleKey) this.roleKey = 'cataloger';
        this.target = null;
        this.targetQuery = '';
        this.targetResults = [];
    },

    searchTargets() {
        this.target = null;
        clearTimeout(this.targetTimer);
        const q = this.targetQuery.trim();
        if (!q || !this.relation) {
            this.targetResults = [];
            return;
        }
        this.targetTimer = setTimeout(async () => {
            try {
                const url = this.config.lookupUrl + '?type=' + this.relation.target + '&q=' + encodeURIComponent(q);
                const res = await fetch(url, { headers: { Accept: 'application/json' } });
                this.targetResults = (res.ok ? await res.json() : []).filter((r) => !(this.relation.target === this.config.type && r.id === this.config.id));
            } catch (e) {
                this.targetResults = [];
            }
        }, 300);
    },

    pickTarget(record) {
        this.target = record;
        this.targetResults = [];
    },

    searchPeople() {
        this.personId = null;
        clearTimeout(this.personTimer);
        const q = this.value.trim();
        if (q.length < 2) {
            this.personResults = [];
            return;
        }
        this.personTimer = setTimeout(async () => {
            try {
                const res = await fetch(this.config.peopleUrl + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                this.personResults = res.ok ? await res.json() : [];
            } catch (e) {
                this.personResults = [];
            }
        }, 300);
    },

    pickPerson(person) {
        this.value = person.name;
        this.personId = person.id;
        this.personResults = [];
    },

    // Admins only: the chosen relation, opened in the panel's structural tools to preview and apply (backlog item 45)
    openStructure() {
        const params = new URLSearchParams({ relation: this.relationKey });
        if (this.target) params.set('target', this.target.id);
        if (this.value) params.set('suggested_value', this.value);
        if (this.relation?.options && this.roleKey) params.set('role', this.roleKey);
        if (this.relation?.apply === 'person_role' && this.roleName) params.set('role_name', this.roleName);
        if (this.relation?.apply === 'relocate' && this.newShelfmark) params.set('shelfmark', this.newShelfmark);
        window.location = this.config.structureUrl + '?' + params.toString();
    },

    // Reviewers only: applies the value at once and reloads the page to show it
    async submitDirect() {
        if (this.picking && !this.field.name) {
            this.errors = { note_type: t('نوع یادداشت را برگزینید.') };
            return;
        }
        this.submitting = true;
        this.errors = {};
        const body = new FormData();
        body.append('type', this.config.type);
        body.append('id', this.config.id);
        if (this.config.locale) body.append('locale', this.config.locale);
        body.append('field_name', this.field.name);
        body.append('suggested_value', this.value);
        if (this.field.pair) body.append('pair_value', this.pairValue);
        if (this.personId) body.append('person_id', this.personId);
        // a name of the site's list that the reviewer chose as new in the picker is made (step 14.682)
        if (this.field.vocab && !this.field.vocab.single) body.append('create_terms', '1');
        // In place, a correction of substance goes as a reading with its source
        const documented = this.inline && this.documented && this.config.readingUrl;
        if (documented) {
            body.append('rationale_citation', this.rationale.trim());
            body.append('public_note', this.publicNote.trim());
            body.append('previous_standing', this.previousStanding);
        }
        try {
            const res = await fetch(documented ? this.config.readingUrl : this.config.directUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
                body,
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok && this.inline) {
                // In place: the new value goes where the old one was, and the edit can be taken back for a while
                const name = this.field.name;
                const def = this.config.fields[name];
                const before = { current: def.current, prefill: def.prefill, pair: def.pair ? { ...def.pair } : null, adopted: def.adopted };
                if (data.field) {
                    def.current = data.field.current;
                    def.prefill = data.field.prefill;
                    if (data.field.adopted) def.adopted = true;
                    if (def.pair) def.pair = { ...def.pair, current: data.field.pair };
                }
                await this.refreshField(name);
                this.showUndo(data.log_id, name, before);
                this.inline = false;
                this.submitting = false;
                return;
            }
            if (res.ok) {
                window.location.reload();
                return;
            }
            this.errors = res.status === 422
                ? Object.fromEntries(Object.entries(data.errors ?? {}).map(([k, v]) => [k, v[0]]))
                : { form: t('ویرایش با خطا روبه‌رو شد.') };
        } catch (e) {
            this.errors = { form: t('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.') };
        }
        this.submitting = false;
    },

    async submit() {
        if (this.picking && !this.field.name) {
            this.errors = { note_type: t('نوع یادداشت را برگزینید.') };
            return;
        }
        // ...which the free text of a general suggestion may go without
        if (this.basisOptions.length && !this.basis && !(this.mode === 'general' && !this.relationKey)) {
            this.errors = { rationale_citation: t('یکی از گزینه‌های «بر چه پایه‌ای؟» را برگزینید.') };
            return;
        }
        if (this.basis?.detail === 'required' && this.rationale.trim().length < 5) {
            this.errors = { rationale_citation: t('دلیل یا منبع را در یک جمله بنویسید.') };
            return;
        }
        if (!this.config.signedIn) {
            // The last step of a guest: an email and a password, then the suggestion goes out by itself
            this.saveDraft();
            this.errors = {};
            this.gateErrors = {};
            this.pendingSend = true;
            this.open = false;
            this.gate = true;
            return;
        }
        this.submitting = true;
        this.errors = {};
        const body = new FormData();
        body.append('type', this.config.type);
        body.append('id', this.config.id);
        const kind = this.mode === 'general' && this.relationKey ? 'relation' : this.mode;
        body.append('kind', kind);
        if (kind === 'note') {
            body.append('field_name', this.noteType);
            for (const f of this.noteDef.fields) body.append(`note[${f}]`, this.note[f] ?? '');
            if (this.noteDef.files) this.noteFiles.forEach((file) => body.append('files[]', file));
            if (this.rightsOk) body.append('rights_confirmed', '1');
        }
        if (this.mode === 'field') body.append('field_name', this.field.name);
        if (kind === 'relation') {
            body.append('field_name', this.relationKey);
            body.append('target_id', this.target?.id ?? '');
            if (this.relation?.options) body.append('role', this.roleKey);
            if (['person_role', 'volume_cataloger'].includes(this.relation?.apply)) body.append('role_name', this.roleName);
            if (this.relation?.apply === 'volume_cataloger') body.append('volume_id', this.volumeId);
            if ((this.relation?.remove || this.relation?.from_row) && this.roleRowId) body.append('role_row_id', this.roleRowId);
            if (this.relation?.apply === 'relocate') body.append('shelfmark', this.newShelfmark);
        }
        body.append('suggested_value', this.clearing ? '' : this.value);
        if (this.clearing) body.append('clear', '1');
        if (this.mode === 'field' && this.field.pair && !this.clearing) body.append('pair_value', this.pairValue);
        body.append('rationale_citation', this.fullRationale);
        if (this.personId && !this.clearing) body.append('person_id', this.personId);
        if (this.creditOn) body.append('credit_name', this.creditName);
        // an edit keeps the name's choice as the form now shows it, unticked too
        else if (this.editing) body.append('credit_name', '');
        if (this.editing && kind === 'note') this.keptFiles.filter((f) => f.keep).forEach((f) => body.append('keep_files[]', f.index));
        if (this.conflictId) body.append('date_conflict_id', this.conflictId);

        try {
            const res = await fetch(this.editing ? this.editing.url : this.config.storeUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
                body,
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                this.done = data.message;
                if (this.editing) {
                    // a rejected or retracted one is pending again
                    if (this.mode === 'field' && this.editing.status !== 'pending') this.config.fields[this.field.name].pending++;
                    this.editedId = this.editing.id;
                    this.stopEditing();
                } else {
                    this.clearDraft();
                    if (this.mode === 'field') this.config.fields[this.field.name].pending++;
                }
            } else if (res.status === 401) {
                // Signed out meanwhile: keep the text and offer to sign in again
                this.saveDraft();
                this.config.signedIn = false;
                this.pendingSend = true;
                this.open = false;
                this.gate = true;
            } else if (res.status === 419) {
                this.saveDraft();
                this.errors = { form: t('نشست شما منقضی شده است. صفحه را تازه کنید؛ متنی که نوشته‌اید نگه داشته شده است.') };
            } else if (res.status === 422) {
                this.errors = Object.fromEntries(Object.entries(data.errors ?? {}).map(([k, v]) => [k, v[0]]));
            } else if (res.status === 429) {
                this.errors = { form: t('تعداد پیشنهادهای ارسالی از این نشانی زیاد است. لطفاً کمی بعد دوباره تلاش کنید.') };
            } else {
                this.errors = { form: t('ارسال با خطا روبه‌رو شد. لطفاً دوباره تلاش کنید یا به :email بنویسید.', { email: document.querySelector('meta[name="contact-email"]')?.content ?? '' }) };
            }
        } catch (e) {
            this.errors = { form: t('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.') };
        }
        this.submitting = false;
    },
});
