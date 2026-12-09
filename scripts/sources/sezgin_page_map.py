"""The page map of Sezgin's Tarikh al-turath al-'arabi (step 14.527): the cited page -> the Arabic page image.

Fankha cites Sezgin «page/volume» with the volume of the German GAS and, nearly always, the German page, which the
Arabic edition (Imam University, Riyadh, vols. 1, 2, 8; King Saud University, vols. 4-6) prints in its margin. Vols. 1
and 2 come in four and five parts, each paged from 1, so their pages are images of separate catalogs (sezgin,
sezgin-p2 ... sezgin-p5), as the Majlis catalogue's separately paged parts are (majlis-p2).

Input: ../fahares-sources/sezgin/margins/german_margins.json, {file: {german page: [Arabic leaf, how, height on the leaf]}}, read off the
margins by margins/marks.py, ocr.py, seq.py, align.py and final.py (leaf = Arabic page in every file).
Vol. 3 (medicine, pharmacy, zoology, veterinary medicine; the scan has no title page) came later, from khazaneha 1799 (step 14.549): margins/final_v03.py
adds its file, tta0300t, with three numbers fixed on the leaves (103, 251, 271).
Output: database/data/sezgin_pages.json, {volume: {cited page: [catalog, Arabic page]}}.

Which reading a citation has was told by the cited work's title on both candidate pages, for 113 of the 137 citations
(margins/results/*.json):
- the German page, unless below;
- the Arabic page where the German pages of the volume have ended (400/4, 494/4, 430/8, 433/8), in the volumes of
  one part;
- vol. 4 from page 300 on, but 314 (the Arabic Jabir lists, 306-397, cited as such), and 454/1 (al-Hakim, part 1);
- none for five citations of vol. 2 that are not poetry (Zaydi fiqh, al-Maturidi, al-Sulami: 289, 298, 301, 378,
  497), which are on neither page.

    python3 scripts/sources/sezgin_page_map.py
"""
import json
import os

REPO = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
# ../fahares-sources beside the checkout (from a worktree under .claude/worktrees, beside the main checkout)
_up = REPO
while not os.path.isdir(os.path.join(_up, '..', 'fahares-sources')) and _up != '/':
    _up = os.path.dirname(_up)
SRC = os.path.join(_up, '..', 'fahares-sources', 'sezgin', 'margins', 'german_margins.json')
OUT = os.path.join(REPO, 'database', 'data', 'sezgin_pages.json')

# Fankha's volume -> its Arabic files, in order: (file, catalog, leaves)
PARTS = {
    1: [('tta0101', 'sezgin', 507), ('tta0102', 'sezgin-p2', 309), ('tta0103', 'sezgin-p3', 399), ('tta0104', 'sezgin-p4', 584)],
    2: [('tta0201', 'sezgin', 176), ('tta0202', 'sezgin-p2', 373), ('tta0203', 'sezgin-p3', 269), ('tta0204', 'sezgin-p4', 289),
        ('tta0205', 'sezgin-p5', 330)],
    3: [('tta0300t', 'sezgin', 844)],
    4: [('tta0400', 'sezgin', 601)],
    5: [('tta0500', 'sezgin', 618)],
    6: [('tta0600', 'sezgin', 778)],
    8: [('tta0800', 'sezgin', 728)],
}
ARABIC = {1: [454], 4: [p for p in range(300, 347) if p != 314]}
NONE = {2: [289, 298, 301, 378, 497]}

margins = json.load(open(SRC))
pages = {}
for volume, parts in PARTS.items():
    m = {}
    for f, catalog, leaves in parts:
        nums = margins[f]
        for g, (leaf, how, y) in nums.items():
            # the German page runs from its number to the next one's: the leaf that holds most of it
            nxt = nums.get(str(int(g) + 1))
            if y is not None and nxt and nxt[2] is not None and nxt[0] > leaf:
                share = {leaf: 1 - y, nxt[0]: nxt[2]}
                share.update({k: 1.0 for k in range(leaf + 1, nxt[0])})
                leaf = max(share, key=lambda k: (share[k], -k))
            m[int(g)] = [catalog, leaf]
    if len(parts) == 1:
        f, catalog, leaves = parts[0]
        for p in range(max(m) + 1, leaves + 1):
            m[p] = [catalog, p]
    for p in ARABIC.get(volume, []):
        m[p] = [parts[0][1], p]
    for p in NONE.get(volume, []):
        m.pop(p, None)
    pages[str(volume)] = {str(p): m[p] for p in sorted(m)}
    print(volume, len(m), 'pages', min(m), '-', max(m))
with open(OUT, 'w') as fh:
    json.dump(pages, fh, ensure_ascii=False, separators=(',', ':'))
    fh.write('\n')
