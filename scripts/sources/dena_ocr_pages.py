#!/usr/bin/env python3
"""Page texts of Dena's vol. 5 from its OCRed pages, for sources:import-pages (step 14.965).

    python3 -I scripts/sources/dena_ocr_pages.py OCR_DIR OUT.jsonl.gz

The PDF of this volume has no Unicode in its font, so pdf_text_pages.py, which gives the other volumes, cannot read it.
OCR_DIR holds a pNNNN.json ({"page", "text"}) for each printed page. Evened out with the other volumes: the bullet of an
entry («●» to «•»), digits all Persian, and the catalogue at the end of a copy line, «[ف: ۳ -۱۱۹۸]» to «[ف: ۳ - ۱۱۹۸]».
The copies' numbers keep the order of the print («ش: ۴۰/۳»), which UnionLines::shelfmark tells by its unspaced stroke. A page
with no text (blank in the scan) is left out.
"""
import argparse
import gzip
import json
import re
from pathlib import Path

DIGITS = str.maketrans('0123456789٠١٢٣٤٥٦٧٨٩', '۰۱۲۳۴۵۶۷۸۹' * 2)
LATIN = re.compile(r'[A-Za-z]')
# the end of a copy line: «[name: volume - page]», «[سنا: ف-۱ -۳۹۵]»
CITE = re.compile(r'\[[^\[\]\n]{1,40}:[^\[\]\n]{1,20}\]')


def even(text):
    lines = []
    for line in text.split('\n'):
        line = re.sub(r'^\s*[●•]\s*', '• ', line.replace('\u200d', '').rstrip())
        if not LATIN.search(line):
            line = line.translate(DIGITS)
        # «(تهران – دانشگاه ش: …)»
        line = re.sub(r'(\([^()–]{2,30}?)\s*–\s*(?=[^()]{2,60}ش\s*:)', r'\1 - ', line)
        # «(قم - گلپایگانی ش: ۷۹۴۷/ ۳-۵۴/۳۷)»
        line = re.sub(r'(ش\s*:[^()]{0,30}?[۰-۹])\s*/\s*(?=[۰-۹][^()]{0,30}\))', r'\1/', line)
        line = CITE.sub(lambda m: re.sub(r'\s*[-–]\s*', ' - ', m[0]), line)
        lines.append(line)
    return '\n'.join(lines).strip()


if __name__ == '__main__':
    args = argparse.ArgumentParser()
    args.add_argument('ocr')
    args.add_argument('out')
    args = args.parse_args()
    n = 0
    with gzip.open(args.out, 'wt', encoding='utf-8') as out:
        for f in sorted(Path(args.ocr).glob('p[0-9]*.json')):
            page = json.loads(f.read_text(encoding='utf-8'))
            if text := even(page['text']):
                out.write(json.dumps({'page': page['page'], 'text': text}, ensure_ascii=False) + '\n')
                n += 1
    print(f'{n} pages')
