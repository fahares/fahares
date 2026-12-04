"""Page texts of a typeset PDF with a text layer, for sources:import-pages (step 14.519): {"page": printed page,
"text": ...} per line, gzipped.

pdftotext gives the Arabic script of these files (Word or InDesign exports: the Damghan manuscripts catalogue of
the al-Jawad institute, Tabataba'i's Maktabat al-Allama al-Hilli) as presentation forms, in visual order where
brackets and punctuation meet a right-to-left run. This evens that out:
  - NFKC (presentation forms to letters), bidi marks dropped;
  - brackets mirrored back: «)فقه -عربی(» → «(فقه -عربی)», «]الذریعة …[» → «[الذریعة …]»;
  - a comma, colon or semicolon written before the word it follows moves back after it: «بهائی ،محمد» → «بهائی، محمد»;
  - justification kashidas (ـ runs, «الســ ـ ـها») and the broken Allah ligature («االله» → «الله»);
  - the running head (a short line holding the page number, or a dotted leader) is left out;
  - --persian: Arabic yeh and kaf as Persian ones (ی، ک), as the site keeps Persian text.
Number runs next to letters may still come out of order («حسین۱۰۳۱-۹۳۵ ،ق»); the page image shows them right.

    python3 -I pdf_text_pages.py PDF OUT.jsonl.gz --offset 15 --first 1 --last 410 [--persian] [--columns 2]

--columns N reads the page in N columns from its word boxes (`pdftotext -bbox-layout`) instead, for a page set in
columns that pdftotext runs together (DENA, step 14.529). Each line goes to the column its middle falls in; columns are
read right to left, lines top to bottom, the words of a line right to left. The word boxes give each word in visual
order, so a word in Arabic script is turned back and brackets are mirrored. The top band holding the page number (the
running head) is left out.

--offset is PDF leaf minus printed page.
"""
import argparse
import gzip
import json
import re
import subprocess
import unicodedata
import html

DIGITS = str.maketrans('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', '01234567890123456789')
ARABIC = '؀-ۿ'


def clean(text, page, persian):
    text = unicodedata.normalize('NFKC', text)
    text = re.sub(r'[‎‏‪-‮⁦-⁩]', '', text)
    text = text.replace('االله', 'الله')
    text = re.sub(r'ـ[\sـ]*', '', text)
    lines = []
    for line in text.splitlines():
        line = line.strip()
        if not line:
            lines.append('')
            continue
        bare = re.sub(r'[.\s…]', '', line)
        numbers = re.findall(r'\d+', line.translate(DIGITS))
        # the running head: a dotted leader, or a short line with the page number in it, before any body text
        if not [l for l in lines if l] and (len(bare) < len(line) / 2 or (str(page) in numbers and len(line.split()) <= 7)):
            continue
        if re.search(f'[{ARABIC}]', line):
            line = line.translate(str.maketrans('()[]', ')(]['))
            line = re.sub(rf'\s([،:؛])([{ARABIC}\d])', r'\1 \2', line)
        lines.append(line)
    text = re.sub(r'\n{3,}', '\n\n', '\n'.join(lines)).strip()
    if persian:
        text = text.replace('ي', 'ی').replace('ك', 'ک').replace('ى', 'ی')
    return text


def bbox_text(pdf, leaf, page, columns, persian):
    """The text of a leaf set in columns, from its word boxes (see --columns)."""
    raw = subprocess.run(['pdftotext', '-bbox-layout', '-f', str(leaf), '-l', str(leaf), '-enc', 'UTF-8', pdf, '-'],
                         capture_output=True, text=True).stdout
    size = re.search(r'<page width="([\d.]+)"', raw)
    if not size:
        return ''
    width = float(size.group(1))
    lines = []
    for m in re.finditer(r'<line xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="[\d.]+">(.*?)</line>', raw, re.S):
        x0, y0, x1 = float(m.group(1)), float(m.group(2)), float(m.group(3))
        words = [(float(b), html.unescape(w)) for b, w in
                 re.findall(r'<word xMin="[\d.]+" yMin="[\d.]+" xMax="([\d.]+)" yMax="[\d.]+">(.*?)</word>', m.group(4))]
        lines.append((x0, y0, x1, words))
    if not lines:
        return ''
    top = min(l[1] for l in lines)
    band = [l for l in lines if l[1] - top < 6]
    if any(str(page) in ' '.join(w for _, w in l[3]).translate(DIGITS) for l in band):
        lines = [l for l in lines if l not in band]

    def word(w):
        # turned back before NFKC, so a lam-alef ligature (one glyph) opens into «لا», not «ال»
        if re.search(r'[\u0600-\u06ff\ufb50-\ufdff\ufe70-\ufeff]', w) and not re.fullmatch(r'[\d۰-۹٠-٩/.,:-]+', w):
            w = w[::-1]
        return unicodedata.normalize('NFKC', w).translate(str.maketrans('()[]', ')(]['))

    out = []
    for c in range(columns - 1, -1, -1):
        col = [l for l in lines if int((l[0] + l[2]) / 2 / width * columns) == c]
        for l in sorted(col, key=lambda l: l[1]):
            text = ' '.join(word(w) for _, w in sorted(l[3], key=lambda w: -w[0]))
            text = re.sub(r'\s+([:،؛.)\]])', r'\1', text)
            text = re.sub(r'([(\[])\s+', r'\1', text)
            out.append(text.replace('االله', 'الله'))
        out.append('')
    text = '\n'.join(out).strip()
    if persian:
        text = text.replace('ي', 'ی').replace('ك', 'ک').replace('ى', 'ی')
    return text


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('pdf')
    ap.add_argument('out')
    ap.add_argument('--offset', type=int, required=True, help='PDF leaf minus printed page')
    ap.add_argument('--first', type=int, required=True)
    ap.add_argument('--last', type=int, required=True)
    ap.add_argument('--persian', action='store_true')
    ap.add_argument('--columns', type=int, help='read the page in this many columns, from its word boxes')
    args = ap.parse_args()
    with gzip.open(args.out, 'wt', encoding='utf-8') as out:
        for page in range(args.first, args.last + 1):
            leaf = page + args.offset
            if args.columns:
                text = bbox_text(args.pdf, leaf, page, args.columns, args.persian)
                if text:
                    out.write(json.dumps({'page': page, 'text': text}, ensure_ascii=False) + '\n')
                continue
            raw = subprocess.run(['pdftotext', '-f', str(leaf), '-l', str(leaf), '-enc', 'UTF-8', args.pdf, '-'],
                                 capture_output=True, text=True, check=True).stdout
            text = clean(raw, page, args.persian)
            if text:
                out.write(json.dumps({'page': page, 'text': text}, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
