// The edit mode's editor for the columns outside the suggestion registry (backlog item 67, phase 3): a cataloger's
// name and biography, a subject's name, a source entry's text. Each ✎ (<x-edit.pencil>) dispatches `edit-inline` with
// its editor (App\Support\EditMode::editor); the values go to admin.inline.update, the block around the ✎ is put back
// from the page as the server now renders it, and «بازگردانی» takes the edit back for a while.
import { t } from './i18n';
const UNDO_SHOWN_MS = 20000;

export default (config) => ({
    config,
    open: false,
    editor: null,
    values: {},
    files: {},
    removeImage: false,
    pos: { top: 0, left: 0, width: 420 },
    errors: {},
    saving: false,
    undo: null,
    undoTimer: null,
    undoBusy: false,

    selector(key) {
        return `[data-inline-key="${CSS.escape(key)}"]`;
    },

    start(editor) {
        this.editor = editor;
        // a list of links (step 14.482) is copied, so a row dropped and not saved stays on the ✎; an empty list gets a blank row
        this.values = Object.fromEntries(editor.inputs.map((i) => [i.name, i.input === 'links'
            ? (i.value.length ? i.value.map((l) => ({ ...l })) : [this.blankLink(i, [])])
            : i.value]));
        this.files = {};
        this.removeImage = false;
        this.errors = {};
        this.place();
        this.open = true;
        this.$nextTick(() => this.$refs.inputs?.querySelector('input:not([type=checkbox]), textarea')?.focus());
    },

    // Fixed under the ✎'s block, kept there while the page scrolls
    place() {
        const button = document.querySelector(this.selector(this.editor.key));
        const block = button?.closest('[data-edit-block]') ?? button?.parentElement;
        const rect = block?.getBoundingClientRect();
        // under a section's or a tall block's ✎ (a heading, a long source text), not under the whole of it
        const below = (block?.tagName === 'SECTION' || (rect && rect.height > 240) ? button : block)?.getBoundingClientRect();
        const width = Math.min(this.editor.inputs.some((i) => ['textarea', 'links'].includes(i.input)) ? 640 : 420, document.documentElement.clientWidth - 16);
        const right = rect ? rect.right : document.documentElement.clientWidth - 8;
        this.pos = {
            top: Math.min((below ? below.bottom : 80) + 6, window.innerHeight - 120),
            left: Math.max(8, Math.min(right - width, document.documentElement.clientWidth - width - 8)),
            width,
        };
    },

    async save() {
        if (this.saving) return;
        this.saving = true;
        this.errors = {};
        const editor = this.editor;
        try {
            const res = editor.inputs.some((i) => i.input === 'image') ? await this.upload(editor) : await fetch(this.config.url, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
                body: JSON.stringify({ target: editor.target, id: editor.id, values: this.values }),
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                await this.refresh(editor.key);
                this.open = false;
                this.showUndo(data.log_id, editor.label);
                this.saving = false;
                return;
            }
            this.errors = res.status === 422 && data.errors
                ? Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k.replace(/^values\./, ''), v[0]]))
                : { form: data.message || t('ویرایش با خطا روبه‌رو شد.') };
        } catch (e) {
            this.errors = { form: t('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.') };
        }
        this.saving = false;
    },

    // A row of a list of links (step 14.482): the first kind that the list does not have yet, or the last kind
    blankLink(input, rows = this.values[input.name] ?? []) {
        const kinds = Object.keys(input.kinds ?? {});
        const used = rows.map((l) => l.kind);
        return { kind: kinds.find((k) => !used.includes(k)) ?? kinds[kinds.length - 1] ?? 'other', label: '', url: '' };
    },

    addLink(input) {
        this.values[input.name].push(this.blankLink(input));
    },

    removeLink(input, index) {
        this.values[input.name].splice(index, 1);
    },

    // A library's logo (step 14.476): the file, its plate and «حذف نشان» as a form to admin.inline.logo
    upload(editor) {
        const form = new FormData();
        form.append('id', editor.id);
        form.append('logo_on_dark', this.values.logo_on_dark === '1' ? '1' : '0');
        form.append('remove_logo', this.removeImage ? '1' : '0');
        if (this.files.logo) form.append('logo', this.files.logo);
        return fetch(this.config.logoUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
            body: form,
        });
    },

    // The block around each ✎ of this editor, from the page as the server now renders it; the ✎ carries its values
    async refresh(key) {
        try {
            const res = await fetch(window.location.href, { headers: { Accept: 'text/html' }, cache: 'no-store' });
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            const now = [...document.querySelectorAll(this.selector(key))];
            const fresh = [...doc.querySelectorAll(this.selector(key))];
            if (!res.ok || !now.length || now.length !== fresh.length) throw new Error('layout changed');
            now.forEach((button, i) => {
                const block = button.closest('[data-edit-block]') ?? button.parentElement;
                const next = fresh[i].closest('[data-edit-block]') ?? fresh[i].parentElement;
                block.innerHTML = next.innerHTML;
            });
        } catch (e) {
            window.location.reload();
        }
    },

    showUndo(logId, label) {
        clearTimeout(this.undoTimer);
        this.undo = { id: logId, key: this.editor.key, label };
        this.undoTimer = setTimeout(() => { this.undo = null; }, UNDO_SHOWN_MS);
    },

    async takeBack() {
        if (!this.undo?.id || this.undoBusy) return;
        this.undoBusy = true;
        clearTimeout(this.undoTimer);
        const { id, key, label } = this.undo;
        try {
            const res = await fetch(this.config.undoUrl.replace('__LOG__', id), {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.config.csrf },
            });
            const data = await res.json().catch(() => ({}));
            if (res.ok) {
                await this.refresh(key);
                this.undo = { id: null, key, label, undone: true };
            } else {
                this.undo = { ...this.undo, error: data.message || t('بازگردانی انجام نشد.') };
            }
        } catch (e) {
            this.undo = { ...this.undo, error: t('ارتباط با سرور برقرار نشد.') };
        }
        this.undoBusy = false;
        this.undoTimer = setTimeout(() => { this.undo = null; }, UNDO_SHOWN_MS);
    },
});
