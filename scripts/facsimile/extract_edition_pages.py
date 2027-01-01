"""Render the pages of a library catalogue edition (backlog item 51) to WebP for the catalog page viewer.

The PDF is an image scan whose leaves run a fixed offset ahead of the printed pages (Masjid-e A'zam vol. 2,
Ostadi 1365, from Ghaemiyeh: leaf = page + 2, checked on the headers of pp. 100, 415, 700 and 827). Each printed
page is rendered in grayscale at the scan's own width (no upscaling) to
storage/app/public/catalogs/{code}/v{NN}/p{NNNN}.webp, named by printed page number. Existing files are skipped,
so the run can be resumed. --out writes elsewhere (from a worktree, the main checkout's storage, which the local
site serves).

    python3 extract_edition_pages.py PDF --code masjid-azam-ostadi --volume 2 --offset 2 --first 1 --last 827 \
        [--width 899] [--workers 6] [--out DIR]

A scan whose leaves are out of order, or miss pages, or change offset at plates (Majlis, step 14.122) takes
--map instead of --offset/--first/--last: a JSON object of printed page -> PDF leaf, read leaf by leaf.

    python3 extract_edition_pages.py PDF --code majlis --volume 2 --map v02.map.json [--width 1100]

A scan of open spreads, two printed pages per leaf (Majlis short catalogue, step 14.136), names the half in the map:
"LEAF:r" for the right page, "LEAF:l" for the left one (a plain number is still the whole leaf). "LEAF:u" is a whole
leaf scanned upside down (step 14.143), turned before anything else. The leaf is rendered
at twice --width and cut at its gutter, the column of least ink near the middle; the black scanner bed at the outer
edge and at the foot of each half is trimmed.

A scan placed on a larger PDF page with white padding and a thin frame line (Malek vols. 7 and 8, step 14.145) takes
--pad-trim, which drops both before the leaf is cut.

Spreads printed on grey paper (University of Tehran central library, step 14.163: paper rows average about 220) take
--keep-foot: bottom_trim walks up from a dark last row through every row of 235 or less, which on grey paper is the whole
foot of the text, so it is left out there.

Grey, weak print on grey paper (University of Tehran vol. 19, step 14.986) takes --faint: few of its letters are dark
enough for the plain gutter search, whose widest quiet band then ran through the ends of the lines on some 50 pages.

--crop X0,Y0,X1,Y1 keeps one box of every page, as fractions of the page (step 14.267): the Sepahsalar second edition is
typeset on pages whose text fills about 57 x 65 per cent of them, the same box on every page. The page is rendered so
that the box comes out --width wide.

Photographs of open spreads taken by hand (Fehrest-e moshtarak-e Pakistan vol. 3, step 14.519) take --photo: the dark
around the book is the table and the fingers holding it, and the outer trim cut into the text where a shadow fell, so
the halves are left as cut at the gutter.

--mupdf renders with PyMuPDF instead of pdftoppm (step 14.192): on the 300 dpi JPEG scans of Sepahsalar pdftoppm took about
7 s of CPU per page at 1100 px, MuPDF about 1 s. The output is the same size and goes through the same trims.
"""
import argparse
import functools
import json
import os
import subprocess
import tempfile

import numpy as np
from PIL import Image, ImageFilter
from concurrent.futures import ProcessPoolExecutor

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..'))


def gutter(page):
    """The column to cut a two-page spread at: the middle of the widest run of inkless columns in the central fifth."""
    w = page.shape[1]
    lo, hi = int(w * 0.4), int(w * 0.6)
    body = page[int(page.shape[0] * 0.1):int(page.shape[0] * 0.9), lo:hi]
    ink = (body < 90).sum(axis=0)
    quiet = ink <= max(2, int(np.percentile(ink, 10)))
    best, start = (0, w // 2 - lo), None
    for x, q in enumerate(list(quiet) + [False]):
        if q and start is None:
            start = x
        elif not q and start is not None:
            best = max(best, (x - start, (start + x) // 2))
            start = None
    return lo + best[1]


def faint_gutter(page):
    """gutter() for grey print on grey paper, whose letters are not under 90 (step 14.986): ink is what is darker than the
    paper around it, so the seam's shadow is none, and a cut never runs through the ends of the lines."""
    w = page.shape[1]
    lo, hi = int(w * 0.4), int(w * 0.6)
    body = page[int(page.shape[0] * 0.12):int(page.shape[0] * 0.9), lo:hi]
    small = Image.fromarray(np.ascontiguousarray(body))
    small = small.resize((small.width // 4, small.height // 4)).filter(ImageFilter.MedianFilter(9))
    paper = np.asarray(small.resize((body.shape[1], body.shape[0]))).astype(int)
    ink = (body.astype(int) < paper - 35).sum(axis=0)
    quiet = ink <= max(2, int(np.percentile(ink, 10)))
    best, start = (0, w // 2 - lo), None
    for x, q in enumerate(list(quiet) + [False]):
        if q and start is None:
            start = x
        elif not q and start is not None:
            best = max(best, (x - start, (start + x) // 2))
            start = None
    return lo + best[1]


def outer_trim(half, side):
    """Drop the dark scanner bed at the outer edge of a half page (the scan has a white margin outside it): cut after
    the innermost dark column (mean below 120) of the outer fifth. Text on paper never darkens a column that far."""
    w = half.shape[1]
    mean = half.mean(axis=0)
    band = range(w // 5) if side == 'l' else range(w - 1, w - 1 - w // 5, -1)
    dark = [x for x in band if mean[x] < 120]
    if not dark:
        return half
    return half[:, max(dark) + 1:] if side == 'l' else half[:, :min(dark)]


def bottom_trim(half):
    """Drop the dark scanner bed under a half page (step 14.136: about 9% of the height on every page of the Majlis
    short catalogue): cut at the first row of the bottom fifth whose mean is below 120, moved up past the grey rows of
    the edge (mean 235 or less). Text lines never darken a whole row that far."""
    h = half.shape[0]
    mean = half.mean(axis=1)
    band = [y for y in range(h - h // 5, h) if mean[y] < 120]
    if not band:
        return half
    cut = band[0]
    while cut > h - h // 5 and mean[cut - 1] <= 235:
        cut -= 1
    return half[:cut]


def edge_band(profile, grey=0.015):
    """How many lines to drop at one edge (profile runs from the edge inward): a near-black band (mean below 60, the
    scanner bed) that starts within the outer tenth, after a white margin, and is at least 1% of the length thick
    without a break, plus at most 1.5% of grey lines (235 or less) after it. A thin rule (the line under a running
    header) is no band, and neither is a photograph of a manuscript, which is never that dark across a whole line;
    the grey lines are capped so that text close to the band is never taken with it (step 14.143), and none are taken on
    grey paper (grey=0), where every line is 235 or less and the cap itself cut the first letters of the lines."""
    n = len(profile)
    i = 0
    while i < n // 10 and profile[i] > 200:
        i += 1
    j = i
    while j < n // 5 and profile[j] < 60:
        j += 1
    if j - i < max(8, n // 100):
        return 0
    stop = j + int(n * grey)
    while j < stop and profile[j] <= 235:
        j += 1
    return j


def trim_edges(page, grey=0.015):
    """--trim-edges (step 14.138): drop dark scanner bands on the four sides of a whole leaf (edge_band). With
    --keep-foot, which says the paper is grey, only the black band goes."""
    rows, cols = page.mean(axis=1), page.mean(axis=0)
    top, bottom = edge_band(rows, grey), edge_band(rows[::-1], grey)
    left, right = edge_band(cols, grey), edge_band(cols[::-1], grey)
    return page[top:page.shape[0] - bottom, left:page.shape[1] - right]


def pad_trim(page):
    """--pad-trim (step 14.145): a scan printed onto a larger PDF page (pdfFactory, Malek vols. 7 and 8) sits in pure
    white padding with a thin dark frame line around the image. Drop the padding (lines of mean 254 or more) on the
    four sides, then up to 1% of dark frame lines (mean below 200) at each edge of what is left."""
    def cut(profile):
        n, i = len(profile), 0
        while i < n // 4 and profile[i] >= 254:
            i += 1
        j = i
        while j < i + max(2, n // 100) and profile[j] < 200:
            j += 1
        return j if j > i else i
    rows, cols = page.mean(axis=1), page.mean(axis=0)
    top, bottom, left, right = cut(rows), cut(rows[::-1]), cut(cols), cut(cols[::-1])
    return page[top:page.shape[0] - bottom, left:page.shape[1] - right]


@functools.lru_cache(maxsize=1)
def document(pdf):
    """The PDF, kept open for the worker's next pages: with large embedded fonts (al-Azhar, step 14.898) the first page
    drawn after opening takes 7 seconds and every other one 0.04."""
    import pymupdf
    return pymupdf.open(pdf)


def render(job):
    pdf, leaf, width, target, edges, pad, foot = job[:7]
    mupdf = len(job) > 7 and job[7]
    crop = job[8] if len(job) > 8 else None
    photo = len(job) > 9 and job[9]
    faint = len(job) > 10 and job[10]
    if os.path.exists(target):
        return 'skip'
    leaf, side = (int(leaf), None) if ':' not in str(leaf) else (int(str(leaf).split(':')[0]), str(leaf).split(':')[1])
    os.makedirs(os.path.dirname(target), exist_ok=True)
    with tempfile.TemporaryDirectory(dir=os.path.dirname(target)) as tmp:
        base = os.path.join(tmp, 'page')
        x = width * (2 if side in ('r', 'l') else 1)
        if crop:
            x = round(x / (crop[2] - crop[0]))  # the box comes out --width wide
        if mupdf:
            import pymupdf
            page = document(pdf)[leaf - 1]
            z = x / page.rect.width
            pm = page.get_pixmap(matrix=pymupdf.Matrix(z, z), colorspace=pymupdf.csGRAY)
            Image.frombytes('L', (pm.width, pm.height), pm.samples).save(base + '.pgm')
        else:
            subprocess.run(['pdftoppm', '-q', '-f', str(leaf), '-l', str(leaf), '-scale-to-x', str(x),
                            '-scale-to-y', '-1', '-gray', '-singlefile', pdf, base], check=True)
        if side == 'u':
            Image.open(base + '.pgm').rotate(180).save(base + '.pgm')
            side = None
        if pad:
            page = pad_trim(np.asarray(Image.open(base + '.pgm').convert('L')))
            Image.fromarray(np.ascontiguousarray(page)).save(base + '.pgm')
        if edges and not side:
            page = trim_edges(np.asarray(Image.open(base + '.pgm').convert('L')), 0 if foot else 0.015)
            Image.fromarray(np.ascontiguousarray(page)).save(base + '.pgm')
        if side:
            spread = np.asarray(Image.open(base + '.pgm').convert('L'))
            x = faint_gutter(spread) if faint else gutter(spread)
            half = spread[:, :x] if side == 'l' else spread[:, x:]
            if not photo:
                half = outer_trim(half, side)
                half = half if foot else bottom_trim(half)
            Image.fromarray(half).save(base + '.pgm')
        if crop:
            im = Image.open(base + '.pgm')
            w, h = im.size
            im.crop((round(crop[0] * w), round(crop[1] * h), round(crop[2] * w), round(crop[3] * h))).save(base + '.pgm')
        subprocess.run(['cwebp', '-quiet', '-q', '75', base + '.pgm', '-o', target + '.tmp'], check=True)
    os.replace(target + '.tmp', target)
    return 'done'


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('pdf')
    parser.add_argument('--code', required=True, help='facsimile_code of the catalog_volumes row')
    parser.add_argument('--volume', type=int, required=True)
    parser.add_argument('--offset', type=int, help='PDF leaf minus printed page')
    parser.add_argument('--first', type=int)
    parser.add_argument('--last', type=int)
    parser.add_argument('--map', help='JSON object of printed page -> PDF leaf (or "LEAF:r"/"LEAF:l", a half of a two-page leaf), in place of --offset/--first/--last')
    parser.add_argument('--width', type=int, default=899, help="the scan's own width in px (pdfimages -list)")
    parser.add_argument('--workers', type=int, default=6)
    parser.add_argument('--trim-edges', action='store_true', help='drop dark scanner bands at the edges of whole leaves')
    parser.add_argument('--pad-trim', action='store_true', help='drop the white padding and thin frame around a scan placed on a larger PDF page')
    parser.add_argument('--mupdf', action='store_true', help='render with PyMuPDF instead of pdftoppm (step 14.192: about 7 times less CPU on 300 dpi JPEG scans)')
    parser.add_argument('--keep-foot', action='store_true', help='the paper is grey: do not trim the foot of a half page, and with --trim-edges drop only the black band')
    parser.add_argument('--faint', action='store_true', help='grey print on grey paper (step 14.986): find the gutter by what is darker than the paper beside it')
    parser.add_argument('--photo', action='store_true', help='photographs of open spreads (step 14.519): the dark around the book is the table and fingers, not a scanner bed, so the halves are not trimmed')
    parser.add_argument('--crop', help='X0,Y0,X1,Y1: keep this box of every page, as fractions of its width and height (typeset pages with wide white margins, step 14.267); the box comes out --width wide')
    parser.add_argument('--out', default=os.path.join(REPO, 'storage', 'app', 'public', 'catalogs'))
    args = parser.parse_args()

    folder = os.path.join(args.out, args.code, f'v{args.volume:02d}')
    if args.map:
        with open(args.map) as f:
            leaves = {int(page): leaf for page, leaf in json.load(f).items()}
    elif None in (args.offset, args.first, args.last):
        parser.error('give --map, or --offset, --first and --last')
    else:
        leaves = {page: page + args.offset for page in range(args.first, args.last + 1)}
    crop = tuple(float(v) for v in args.crop.split(',')) if args.crop else None
    jobs = [(args.pdf, leaf, args.width, os.path.join(folder, f'p{page:04d}.webp'), args.trim_edges, args.pad_trim, args.keep_foot, args.mupdf, crop, args.photo, args.faint) for page, leaf in sorted(leaves.items())]
    with ProcessPoolExecutor(args.workers) as pool:
        results = list(pool.map(render, jobs, chunksize=8))
    print(f"{len(jobs)} pages: {results.count('done')} rendered, {results.count('skip')} already there, in {folder}")


if __name__ == '__main__':
    main()
