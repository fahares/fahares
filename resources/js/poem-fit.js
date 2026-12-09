// A poem wider than its column (.book-poem, App\Support\PrintedPage::poem(): the page texts, step 13.95, and the verses
// of the works' and copies' fields, backlog item 120) first closes up, a narrower gap and type down to 85%, to keep its
// two hemistichs side by side, and goes in steps (.book-poem.is-stepped in app.css) only when that is not enough;
// measured again on a resize and once the fonts (Mtif Lotus, step 14.307) have loaded, since the fallback is wider.
export default function poemFit() {
    const step = () => document.querySelectorAll('[data-poem]').forEach((p) => {
        p.classList.remove('is-stepped');
        p.style.fontSize = p.style.columnGap = '';
        const room = p.parentElement.clientWidth + 1;
        if (p.scrollWidth <= room) return;
        p.style.columnGap = '1.5em';
        const scale = Math.floor(room / p.scrollWidth * 100) / 100;
        if (scale >= 0.85) {
            p.style.fontSize = scale + 'em';
            if (p.scrollWidth <= room) return;
        }
        p.style.fontSize = p.style.columnGap = '';
        p.classList.add('is-stepped');
    });
    if (!document.querySelector('[data-poem]')) return;
    step();
    document.fonts?.ready.then(step);
    window.addEventListener('resize', step);
}
