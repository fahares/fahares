// The picker of a field whose value is names from one of the site's lists (step 14.682): a work's subjects and
// languages, a copy's scripts. The reader chooses from the list (field.vocab: { url, separator }; the url gives
// [{ name, label, hint }] in the page's language, fetched once per page when the picker first shows that list);
// a name the list lacks may still be proposed, and shows as new. The value stays the field's wording, the chosen
// names joined by the list's separator («فقه، اصول», «نسخ و تحریری»), bound to the form's `value` with x-modelable.

// Letters that differ only in how they were typed: ي/ی, ك/ک, ة/ۀ/ه, the hamza seats, the vowel marks and the ZWNJ
import { normalize } from './normalize';

const NONE = { url: null, separator: '، ' };

// the lists of this page, by address: a promise each, so two pickers of one list fetch it once
const lists = new Map();

// Inside the form, whose `field` it reads: the field may change while the picker stays (from «موضوع» to «زبان»)
export default () => ({
    get vocab() {
        return this.field?.vocab || NONE;
    },
    items: [],
    loaded: false,
    text: '',

    init() {
        this.load();
        this.$watch('field', () => this.load());
    },

    async load() {
        const url = this.vocab.url;
        this.loaded = false;
        this.items = [];
        if (!url) return;
        if (!lists.has(url)) {
            lists.set(url, fetch(url, { headers: { Accept: 'application/json' } })
                .then((res) => (res.ok ? res.json() : Promise.reject(res.status))));
        }
        try {
            const items = await lists.get(url);
            if (this.vocab.url === url) {
                this.items = items;
                this.loaded = true;
            }
        } catch {
            // tried again the next time the picker opens
            lists.delete(url);
        }
    },

    query: '',
    open: false,
    active: 0,

    // the names of the value, split as its wording is: «،» for all, and «و» between scripts
    get chosen() {
        // one word, whatever it holds (a library's city or country, step 14.710)
        if (this.vocab.single) return (this.text || '').trim() ? [(this.text || '').trim()] : [];
        const split = this.vocab.separator.trim() === 'و' ? /\s+و\s+|[،,]/ : /[،,/]/;
        return [...new Set((this.text || '').split(split).map((name) => name.trim()).filter(Boolean))];
    },

    write(names) {
        this.text = names.join(this.vocab.separator);
    },

    find(name) {
        return this.items.find((item) => item.name === name);
    },

    label(name) {
        return this.find(name)?.label || name;
    },

    // (not before the list has come: every name would look new)
    isNew(name) {
        return this.loaded && !this.find(name);
    },

    // the list's names not chosen yet that hold what is typed: the same name first, then those that begin with it (an
    // Arabic name with or without its «ال»: «طب» finds «الطب» before «الطبیعیات»), then the rest
    get matches() {
        const q = normalize(this.query);
        const chosen = this.chosen;
        const found = this.items.filter((item) => !chosen.includes(item.name)
            && (q === '' || normalize(item.label).includes(q) || normalize(item.name).includes(q)));
        if (q !== '') {
            const bare = (text) => normalize(text).replace(/^ال/, '');
            const q2 = q.replace(/^ال/, '');
            const rank = (item) => {
                const forms = [item.label, item.name];
                if (forms.some((form) => normalize(form) === q || bare(form) === q2)) return 0;
                return forms.some((form) => normalize(form).startsWith(q) || bare(form).startsWith(q2)) ? 1 : 2;
            };
            found.sort((a, b) => rank(a) - rank(b));
        }
        return found.slice(0, 60);
    },

    // what is typed is a new name only if the list has nothing written so
    get canPropose() {
        const q = normalize(this.query);
        return this.loaded && q !== '' && !this.items.some((item) => normalize(item.label) === q || normalize(item.name) === q)
            && !this.chosen.some((name) => normalize(name) === q);
    },

    add(name) {
        if (this.vocab.single) {
            this.write([name]);
            this.open = false;
        } else if (!this.chosen.includes(name)) {
            this.write([...this.chosen, name]);
        }
        this.query = '';
        this.active = 0;
        this.$refs.search?.focus();
    },

    remove(index) {
        const names = this.chosen;
        names.splice(index, 1);
        this.write(names);
    },

    enter() {
        const item = this.matches[this.active];
        if (this.query.trim() !== '' && item) {
            this.add(item.name);
        } else if (this.canPropose) {
            this.add(this.query.trim());
        }
    },

    move(step) {
        this.open = true;
        const last = this.matches.length - 1;
        this.active = Math.max(0, Math.min(last, this.active + step));
    },
});
