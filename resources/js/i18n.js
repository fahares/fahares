// The page's language for the scripts (backlog item 138, step 14.622). The Persian text is the key, as in the
// templates: t('ذخیره نشد؛ دوباره بکوشید.') gives the page's language, and the Persian itself on the Persian page,
// which prints no table. A value goes in by its name: t('صفحۀ :page از :last', { page, last }). The layout prints
// the table (window.faharesI18n) for the keys App\Support\JsStrings finds in these files: write the key as a plain
// 'single-quoted' string right inside t( … ), or the scan does not see it.
const data = window.faharesI18n || {};

// the locale whose digits the page shows: fa-IR ۱۲۳, ar-EG ١٢٣, en-US 123
export const locale = data.locale || 'fa-IR';

export function t(key, values) {
    let text = (data.t && data.t[key]) || key;
    for (const [name, value] of Object.entries(values || {})) {
        // a function, so that «$&» in a user's text is not read as a pattern
        text = text.replace(':' + name, () => value);
    }
    return text;
}

// a number in the page's digits: num(1234) → ۱٬۲۳۴; num(1259, { useGrouping: false }) → ۱۲۵۹
export function num(n, options) {
    return Number(n).toLocaleString(locale, options);
}
