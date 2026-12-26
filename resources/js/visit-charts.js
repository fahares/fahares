// The charts of «آمار بازدید» in the panel (step 14.838). Each [data-visit-chart] holds its JSON (VisitStatsController::chart):
// «trend» is lines, «stack» is bars on one another. The days run from right to left, as the page is read. The legend,
// with switches, is the page's own HTML; the panel is Persian only, so its strings are not keys of the translations.
const PALETTE = {
    light: ['#A23A26', '#2F7FB8', '#B8862B', '#5B4FA0', '#2E8B6B'],
    dark: ['#D9674C', '#3F8FCB', '#B58A2E', '#8A7BD0', '#2F9C78'],
};
const fa = (n) => Number(n).toLocaleString('fa-IR');
const css = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
const escape = (text) => String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);

function options(spec, hidden) {
    const dark = document.documentElement.classList.contains('dark');
    const [ink, muted, line, surface] = ['--ink', '--muted', '--line', '--surface'].map(css);
    const color = (key) => (key === 'muted' ? muted : PALETTE[dark ? 'dark' : 'light'][key]);
    const estimated = (at) => spec.bands.some(([from, to]) => at >= from && at <= to);
    const stack = spec.kind === 'stack';
    const shown = spec.series.filter((s) => !hidden.has(s.name));

    const series = shown.map((s) => (stack ? {
        name: s.name, type: 'bar', stack: 'all', data: s.data, barMaxWidth: 26,
        itemStyle: { color: color(s.color), borderColor: surface, borderWidth: spec.days.length > 60 ? 0 : 1 },
    } : {
        name: s.name, type: 'line', data: s.data, showSymbol: s.data.length < 3, symbolSize: 8,
        lineStyle: { width: s.dashed ? 1.5 : 2, type: s.dashed ? [5, 4] : 'solid' }, color: color(s.color),
        areaStyle: s.area ? { opacity: 0.12 } : undefined,
    }));
    // The estimated days and the events are drawn by a series of their own, so hiding a line does not hide them
    series.push({
        type: 'line', data: spec.days.map(() => null), silent: true, tooltip: { show: false },
        markArea: { silent: true, itemStyle: { color: muted, opacity: 0.1 }, data: spec.bands.map(([from, to]) => [{ xAxis: from }, { xAxis: to }]) },
        markLine: {
            silent: true, symbol: 'none', lineStyle: { color: muted, type: [2, 3], width: 1 },
            data: spec.marks.map((m) => ({ xAxis: m.at, label: { formatter: m.label, color: muted, fontFamily: 'Vazirmatn', fontSize: 11, position: 'end' } })),
        },
    });

    return {
        animation: !matchMedia('(prefers-reduced-motion: reduce)').matches,
        textStyle: { fontFamily: 'Vazirmatn' },
        grid: { top: 28, bottom: 28, left: 12, right: 52 },
        xAxis: {
            type: 'category', data: spec.ticks, inverse: true, boundaryGap: stack || spec.days.length < 2,
            axisLine: { lineStyle: { color: line } }, axisTick: { show: false }, axisLabel: { color: muted, fontSize: 11, hideOverlap: true },
        },
        yAxis: {
            type: 'value', position: 'right', minInterval: 1, splitNumber: 4,
            axisLabel: { color: muted, fontSize: 11, formatter: fa }, splitLine: { lineStyle: { color: line, width: 1 } },
        },
        tooltip: {
            trigger: 'axis', axisPointer: { type: stack ? 'shadow' : 'line', lineStyle: { color: muted }, shadowStyle: { opacity: 0.12 } },
            backgroundColor: surface, borderColor: line, textStyle: { color: ink, fontSize: 12, fontFamily: 'Vazirmatn' }, confine: true,
            formatter(points) {
                const at = points[0]?.dataIndex ?? 0;
                const rows = shown.map((s) => (s.data[at] == null ? '' : `<div style="display:flex;gap:8px;align-items:center">
                    <span style="width:8px;height:8px;border-radius:2px;background:${color(s.color)}"></span>
                    <span>${escape(s.name)}</span><b style="margin-inline-start:auto;padding-inline-start:12px">${fa(s.data[at])}</b></div>`)).join('');
                const note = estimated(at) ? `<div style="color:${muted};font-size:11px">${stack ? 'روز آلوده به ربات؛ حساب نشده است' : 'برآورد؛ روز آلوده به ربات'}</div>` : '';

                return `<div dir="rtl" style="text-align:right"><b>${escape(spec.days[at])}</b>${note}${rows}</div>`;
            },
        },
        series,
    };
}

export default async function visitCharts() {
    const boxes = [...document.querySelectorAll('[data-visit-chart]')];
    if (!boxes.length) return;
    const { default: echarts } = await import('./echarts-stats');
    const redraw = boxes.map((box) => {
        const spec = JSON.parse(box.dataset.visitChart);
        const hidden = new Set();
        const chart = echarts.init(box, null, { renderer: 'canvas' });
        const draw = () => chart.setOption(options(spec, hidden), true);
        draw();
        new ResizeObserver(() => chart.resize()).observe(box);
        const buttons = [...(box.closest('[data-visit-figure]')?.querySelectorAll('[data-visit-series]') ?? [])];
        for (const button of buttons) {
            button.addEventListener('click', () => {
                const name = button.dataset.visitSeries;
                if (hidden.has(name)) hidden.delete(name);
                else if (hidden.size < spec.series.length - 1) hidden.add(name);
                button.setAttribute('aria-pressed', String(!hidden.has(name)));
                draw();
            });
        }

        return draw;
    });
    new MutationObserver(() => redraw.forEach((draw) => draw())).observe(document.documentElement, { attributeFilter: ['class'] });
}
