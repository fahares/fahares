#!/usr/bin/env python3
"""Page texts and entries of Monzavi's «فهرست نسخه‌های خطی فارسی» from its OCRed pages (step 14.962).

    python3 -I scripts/sources/monzavi_nuskhe.py OCR_DIR OUT_DIR [--volumes 1,2,3]

OCR_DIR/vNN holds a pNNNN.json ({"page", "text"}) for each printed page, a paragraph a line. Writes, for each volume,
OUT_DIR/NN.jsonl.gz, the pages for sources:import-pages, and OUT_DIR/NN.entries.jsonl.gz, the printed entries for
sources:segment --entries, as noor_monzavi.py does for his later «فهرستواره».

An entry is a title on a line of its own («دیوان آصفی قهستانی», «توبه = رسالۀ ...»), the author, incipit and references
of the work, and a numbered line for each copy: «18048 ـ دانشگاه ۶۰۸۶/۲: نستعلیق … [هنر و مردم ۸۶ : ۳۸] .». The parts
(«بخش بیست و پنجم», «دیوان», «الف») and the indexes of authors and titles at the end of each part hold no entry.

The print gives a copy's number before that of its treatise («۶۰۸۶/۲»); on many pages the OCR read the two the other way
round («۲/۶۰۸۶»). They are put back in the head of a copy line: where one is of a hundred or more and the other is not,
the larger goes first; where the size does not tell («۲/۸۹»), they follow what the others of the page do.
"""
import argparse
import gzip
import json
import re
from pathlib import Path

DIGITS = str.maketrans('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', '01234567890123456789')
D = '0-9۰-۹٠-٩'
COPY = re.compile(rf'^\s*[0-9]{{1,5}}\s*(?:\[؟\]\s*)?[ـ–—-]+\s*(?=[^\s{D}])')
PAIR = re.compile(rf'(?<![{D}/])([{D}]+)(\s*/\s*)([{D}]+)(?![{D}]|\s*/)')
# «ع۱/۱۲۶۴», «ج ۲/۱۲۵۵»: a month and its year, not a number
MONTH = re.compile(r'(?<![آ-ی])[عج]\s*$')
SEE = re.compile(r'^(?:بنگرید|نیز بنگرید|آغاز|انجام|چاپ|همان|نسخه)(?![آ-ی])')
ACCOUNT = re.compile(r'^(?:در\s?(?:بخش|ص)(?![آ-ی]*نامه)|متن\s?از\s|بتگرید|منسوب\s?به|در\s?دیباچه|که\s|ناشناخته|رامی \.|نسخۀ )')
SECTION = re.compile(r'^(?:بخش\s.{3,40}|[آ-یء](?:\s*[،ـ-]\s*[آ-ی])*|الف)$')
INDEX = re.compile(rf'(?:[:،.…]|\)|\s)\s*[{D}]{{1,4}}(?:\s*(?:[،,ـو-]|تا)\s*[{D}]{{1,4}})*\s*\.?$')


def number(s):
    return int(s.translate(DIGITS))


def head_of(line):
    """Where the head of a copy line, its library and number, ends."""
    m = COPY.match(line)
    end = re.compile(r'[:؛\[]').search(line, m.end())
    return m.end(), min(end.start() if end else len(line), m.end() + 90)


def pairs(line):
    a, b = head_of(line)
    return [m for m in PAIR.finditer(line, a, b) if not MONTH.search(line[:m.start()])]


def order(m):
    """1: the number first, as printed; -1: the treatise first; 0: the size does not tell."""
    x, y = number(m[1]), number(m[3])
    return 1 if x >= 100 > y else -1 if y >= 100 > x else 0


def put_in_order(pages):
    """The pages with the numbers of their copy lines in the order of the print."""
    habit = {p: sum(order(m) for line in t.split('\n') if COPY.match(line) for m in pairs(line)) for p, t in pages.items()}
    count = {'swapped': 0, 'by_page': 0, 'kept': 0}
    out = {}
    for p, text in pages.items():
        lines = []
        for line in text.split('\n'):
            for m in reversed(pairs(line)) if COPY.match(line) else []:
                o = order(m)
                if o < 0 or (o == 0 and habit[p] < 0):
                    line = line[:m.start()] + m[3] + '/' + m[1] + line[m.end():]
                    count['swapped' if o else 'by_page'] += 1
                else:
                    count['kept'] += 1
            lines.append(line)
        out[p] = '\n'.join(lines)
    return out, count


def is_index(lines):
    """A page of an index: names and titles, a short line each, and no copy."""
    if any(COPY.match(line) for line in lines):
        return False
    return sum(1 for line in lines if len(line) < 70 and INDEX.search(line)) >= max(5, len(lines) / 4)


def is_title(line):
    # an account that ends in no stop: «ازملامحسن فیض‌کاشانی، نگارندۀ …», «متن از شیخ بهائی …», «دربخش عرفان ص ۱۲۰۵ گذشت»
    if ACCOUNT.match(line) or (len(line) > 45 and re.match(r'^(?:از|متن|این|بروزگار|منسوب)', line)):
        return False
    return (2 <= len(line) <= 95 and not COPY.match(line) and not SEE.match(line)
            and (line.endswith('...') or not re.search(r'[.\]؛،:»]$', line)) and not re.match(rf'^[{D}\[(]', line)
            and not re.match(r'^از\s', line) and not re.search(r'[\[\]]', line))


def finished(line):
    return bool(re.search(r'[.\]…]\s*$', line))


def title_of(line):
    title = re.sub(r'\s+', ' ', re.split(r'\s*=\s*', line.lstrip(' ='), maxsplit=1)[0])
    # «دیوان شرف سبزواری. در ص ۲۳۳۳»: where another title of it stands
    return re.sub(rf'\s*[،.(]?\s*(?:در\s?)?ص\s*:?\s*[{D}ـ-]+\s*(?:گذشت)?\s*\)?$', '', title).strip(' .:،,ـ')


def entries_of(pages):
    entries, current, before = [], None, ''
    started = False
    for page, text in pages.items():
        lines = [line.strip() for line in text.split('\n') if line.strip()]
        started = started or any(COPY.match(line) for line in lines)
        if not started or is_index(lines):
            current, before = None, ''
            continue
        for i, line in enumerate(lines):
            after = lines[i + 1] if i + 1 < len(lines) else ''
            if SECTION.match(line) and (before == '' or finished(before) or SECTION.match(before)):
                current, before = None, line
                continue
            # the line under a title with no «=» tells of the author, with or without «از»
            under = current is not None and len(current['lines']) == 1 and '=' not in current['heading']
            ends = (before == '' or finished(before) or SECTION.match(before) or (current is not None and len(current['lines']) == 1)
                    # after a line whose stop is not printed, a short one with the author under it
                    or (len(line) < 60 and re.match(r'^(?:از|متن|ناشناخته|گویا)', after)))
            part_name = SECTION.match(before) and SECTION.match(after)
            if (line.startswith('=') or before.endswith('=')) and current is not None and len(current['lines']) == 1:
                # a title of two lines
                current['heading'] += ' ' + line
                current['lines'][0] = current['heading']
                before = line
                continue
            if is_title(line) and ends and not part_name and (not under or '=' in line):
                current = {'heading': line, 'page': page, 'lines': [line], 'breaks': []}
                entries.append(current)
            elif current is not None:
                if page != (current['breaks'][-1][1] if current['breaks'] else current['page']):
                    current['breaks'].append((len('\n'.join(current['lines'])) + 1, page))
                    if i == 0 and len(current['lines']) > 1 and not finished(before) and not COPY.match(line):
                        current['lines'][-1] += ' ' + line
                        before = line
                        continue
                current['lines'].append(line)
            before = line
    out, per_page = [], {}
    for e in entries:
        page = e['page']
        per_page[page] = per_page.get(page, 0) + 1
        out.append({'key': f'{page}#{per_page[page]}', 'kind': 'entry', 'title': title_of(e['heading']), 'heading': e['heading'],
                    'page_start': page, 'page_end': e['breaks'][-1][1] if e['breaks'] else page, 'text': '\n'.join(e['lines']),
                    'page_breaks': [list(b) for b in e['breaks']], 'parent_key': None})
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('ocr')
    ap.add_argument('out')
    ap.add_argument('--volumes', default='1,2,3')
    args = ap.parse_args()
    out = Path(args.out)
    out.mkdir(parents=True, exist_ok=True)
    for v in map(int, args.volumes.split(',')):
        pages = {}
        for f in sorted(Path(args.ocr, f'v{v:02d}').glob('p*.json')):
            row = json.loads(f.read_text(encoding='utf-8'))
            if row['text'].strip():
                pages[int(row['page'])] = row['text'].strip().replace('هٔ', 'ۀ')
        pages, count = put_in_order(pages)
        entries = entries_of(pages)
        rows = [{'page': p, 'text': t} for p, t in pages.items()]
        for name, data in ((f'{v:02d}.jsonl.gz', rows), (f'{v:02d}.entries.jsonl.gz', entries)):
            with gzip.GzipFile(out / name, 'wb', mtime=0) as g:
                g.write(''.join(json.dumps(r, ensure_ascii=False) + '\n' for r in data).encode())
        copies = sum(1 for t in pages.values() for line in t.split('\n') if COPY.match(line))
        held = sum(1 for e in entries for line in e['text'].split('\n') if COPY.match(line))
        print(f'v{v}: {len(pages)} pages, {len(entries)} entries, {copies} copy lines, {held} of them in an entry; numbers {count}')


if __name__ == '__main__':
    main()
