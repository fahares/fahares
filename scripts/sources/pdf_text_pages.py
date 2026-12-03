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

    python3 -I pdf_text_pages.py PDF OUT.jsonl.gz --offset 15 --first 1 --last 410 [--persian]

--offset is PDF leaf minus printed page.
"""
import argparse
import gzip
import json
import re
import subprocess
import unicodedata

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


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('pdf')
    ap.add_argument('out')
    ap.add_argument('--offset', type=int, required=True, help='PDF leaf minus printed page')
    ap.add_argument('--first', type=int, required=True)
    ap.add_argument('--last', type=int, required=True)
    ap.add_argument('--persian', action='store_true')
    args = ap.parse_args()
    with gzip.open(args.out, 'wt', encoding='utf-8') as out:
        for page in range(args.first, args.last + 1):
            leaf = page + args.offset
            raw = subprocess.run(['pdftotext', '-f', str(leaf), '-l', str(leaf), '-enc', 'UTF-8', args.pdf, '-'],
                                 capture_output=True, text=True, check=True).stdout
            text = clean(raw, page, args.persian)
            if text:
                out.write(json.dumps({'page': page, 'text': text}, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
