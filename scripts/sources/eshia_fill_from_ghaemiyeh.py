#!/usr/bin/env python3
"""The words eshia's text of a book dropped, put back from Qaimiyeh's text of the same print (step 14.515).

eshia's Ahl al-Bayt fi al-Maktaba al-Arabiyya (book 10399) lacks what the print sets apart in an entry's author line, the
author's kunya and name: «٥٥٨ ـ فضائل علي : / إمام الحنابلة ، المتوفّى سنة ٢٤١» where the print has «لأبي عبدالله أحمد
بن حنبل ، إمام الحنابلة». Qaimiyeh's text (ebook-reader/get-page, the print's own page numbers) keeps those words, on a line
of their own, and the rest of the paragraph on the next line, from its comma: «لأبي عبد اللّه أحمد بن حنبل / ،إمام
الحنابلة». So a line of Qaimiyeh's page whose next line opens with a comma is what eshia dropped wherever a paragraph
of eshia's same page opens with that next line's words, and does not hold the line itself.

The output is a fixes file for fetch_eshia.py extract --fixes: {volume: {page: [{"paragraph", "text"}]}}. A pair found on
the page but not at a paragraph's start is counted and listed, for a look by eye.

    python3 eshia_fill_from_ghaemiyeh.py ESHIA_OUT GHAEMIYEH_RAW_GLOB OUT.json --book 10399 [--volume 1]
"""
import argparse
import glob
import gzip
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import fetch_eshia  # noqa: E402

fetch_eshia.ARABIC = True
MARKS = re.compile(r'[ً-ٰٟـ‌‍]')
LETTERS = str.maketrans({'ى': 'ي', 'ی': 'ي', 'ک': 'ك', 'أ': 'ا', 'إ': 'ا', 'آ': 'ا', 'ٱ': 'ا', 'ة': 'ه', 'ؤ': 'و', 'ئ': 'ي'})
DIGITS = str.maketrans('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', '01234567890123456789')
TO_ARABIC = str.maketrans('0123456789', '٠١٢٣٤٥٦٧٨٩')
COMMA = '،,.:؛'


def norm(s):
    """Letters and digits only, the forms the two texts write differently made one (اللّه/الله, ى/ي, 241/٢٤١)."""
    return re.sub(r'[^\w]', '', MARKS.sub('', s).translate(LETTERS).translate(DIGITS))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('eshia_out')
    ap.add_argument('ghaemiyeh')
    ap.add_argument('out')
    ap.add_argument('--book', type=int, required=True)
    ap.add_argument('--volume', type=int, default=1)
    args = ap.parse_args()

    qpages = {}
    for path in glob.glob(args.ghaemiyeh):
        for line in open(path, encoding='utf-8'):
            d = json.loads(line)
            qpages[d['pageNumber']] = d['text']

    fixes, elsewhere, found = {}, [], 0
    for page, qtext in sorted(qpages.items()):
        raw = fetch_eshia.raw_path(args.eshia_out, args.book, args.volume, page)
        if not raw.exists():
            continue
        paragraphs = [t for k, t in fetch_eshia.blocks(gzip.open(raw, 'rt', encoding='utf-8').read()) if k == 'line']
        used = set()
        lines = [l.strip() for l in qtext.split('\n')]
        for i in range(len(lines) - 1):
            dropped, rest = lines[i], lines[i + 1]
            if not dropped or not rest or rest[0] not in COMMA or len(dropped) > 150 or fetch_eshia.NUMBERED.match(dropped):
                continue
            key, words = norm(rest[1:])[:20], norm(dropped)
            if len(key) < 8 or len(words) < 3:
                continue
            at = next((j for j, p in enumerate(paragraphs) if j not in used and norm(p).startswith(key) and words not in norm(p)), None)
            if at is None:
                if any(key in norm(p) and words not in norm(p) for p in paragraphs):
                    elsewhere.append((page, dropped, rest[:40]))
                continue
            used.add(at)
            found += 1
            text = dropped.translate(TO_ARABIC) + ' ، ' + paragraphs[at]
            fixes.setdefault(str(args.volume), {}).setdefault(str(page), []).append({'paragraph': paragraphs[at], 'text': text})

    out = {'_note': f'made by eshia_fill_from_ghaemiyeh.py: words eshia book {args.book} dropped, from Qaimiyeh\'s text'}
    out.update(fixes)
    with open(args.out, 'w', encoding='utf-8') as f:
        json.dump(out, f, ensure_ascii=False, indent=1)
    print(f'{len(qpages)} Qaimiyeh pages; {found} paragraphs completed on {sum(len(p) for p in fixes.values())} pages; '
          f'{len(elsewhere)} dropped words found inside a paragraph, not at its start:')
    for page, dropped, rest in elsewhere:
        print(f'  p{page}: «{dropped}» before «{rest}»')


if __name__ == '__main__':
    main()
