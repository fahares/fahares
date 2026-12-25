"""Page texts of a typeset PDF whose text layer breaks words apart, read glyph by glyph (step 14.823):
{"page": printed page, "text": ...} per line, gzipped, for sources:import-pages.

In Fihrist-namah-yi Iran (Word, printed through pdfFactory) pdftotext cuts a word at every justification kashida and
loses the ZWNJ («نس ـخه ه ـای»). The file holds each letter as its own presentation form, with its place on the page, so
the text is put together from the glyphs:
  - glyphs on one baseline are a line; a page whose lines leave the middle free is read as two columns, right one first;
  - from right to left, a gap of about a space starts a new word; a letter at the end of a word (final or isolated form)
    followed without a gap by one at the start of a word (initial or isolated form) has a ZWNJ between them, when it is
    a letter that joins the next;
  - kashidas are dropped, a kashida standing alone is a dash; runs of digits and Latin letters keep their left-to-right
    order; brackets, seen from the page, are mirrored back;
  - the running head and the page number at the foot are left out.

    python -I pdf_glyph_pages.py PDF MAP.json OUT.jsonl.gz [--persian]

MAP is the JSON of printed page -> PDF leaf given to scripts/facsimile/extract_edition_pages.py --map. Needs PyMuPDF.
"""
import argparse
import gzip
import json
import re
import unicodedata

import pymupdf

MIRROR = str.maketrans('()[]{}<>«»', ')(][}{><»«')
ZWNJ = '\u200c'
# letters that never join the one after them: no ZWNJ is written there
NON_JOINING = set('اآأإٱدذرزژوؤةءى')
KASHIDA = 'ـ'
# the Badr fonts' own glyphs, read from the page: a ligature opens its word (initial), a mark sits over its letter
PRIVATE = {'\ue811': 'لمج', '\ue812': 'به', '\ue813': 'په', '\ue814': 'ته', '\ue815': 'نه', '\ue820': '\u064e', '\ue821': '\u064f',
           '\ue822': '\u0652', '\ue824': '\u064c', '\ue825': '\u0651', '\ue826': '\u0650'}
# the bullets, from Wingdings: a catalogue, one of its volumes, a remark
BULLETS = {'v': '❖', '§': '▪', '?': '✓'}


def form(c):
    """'initial', 'medial', 'final', 'isolated' of a presentation form, or '' for any other character."""
    if c in PRIVATE and len(PRIVATE[c]) > 1:
        return 'initial'
    d = unicodedata.decomposition(c)
    m = re.match(r'<(initial|medial|final|isolated)>', d)
    return m.group(1) if m else ''


def is_letter(c):
    return len(PRIVATE.get(c, '')) > 1 or (c != KASHIDA and is_arabic(c) and unicodedata.category(c) == 'Lo')


def ends_word(c):
    """A letter not joined to the one after it: a final or isolated form, or a plain letter (the file writes joined ones as forms)."""
    return is_letter(c) and form(c) in ('final', 'isolated', '')


def is_arabic(c):
    return bool(re.match(r'[\u0600-\u065f\u066e-\u06ef\u06fa-\u06ff\ufb50-\ufdff\ufe70-\ufefe]', c)) or c == KASHIDA


def glyphs(page):
    for block in page.get_text('rawdict')['blocks']:
        for line in block.get('lines', []):
            for span in line['spans']:
                for ch in span['chars']:
                    c = ch['c']
                    if 'Wingdings' in span['font']:
                        c = BULLETS.get(c, c)
                    if len(PRIVATE.get(c, '')) == 1:
                        c = PRIVATE[c]
                    if c.strip() and c not in '\u200c\u200d\u200e\u200f\ufeff\xad':
                        x0, _, x1, _ = ch['bbox']
                        # the box of a slanted glyph is about a fifth of its size too wide on each side
                        if 'Italic' in span['font']:
                            slant = min(0.19 * span['size'], (x1 - x0) / 2 - 0.1)
                            x0, x1 = x0 + slant, x1 - slant
                        yield {'c': c, 'x0': x0, 'x1': x1, 'y': ch['origin'][1], 'size': span['size']}


def lines_of(chars):
    """Glyphs grouped by baseline, top to bottom; a small raised one (a note's number) stays with its line."""
    lines = []
    for g in sorted(chars, key=lambda g: g['y']):
        if lines and g['y'] - lines[-1]['y'] < 5:
            lines[-1]['g'].append(g)
        else:
            lines.append({'y': g['y'], 'g': [g]})
    return [l['g'] for l in lines]


def words_of(line):
    """The words of a line in reading order (from the right), each a string, joined by spaces."""
    line = sorted(line, key=lambda g: -(g['x0'] + g['x1']) / 2)
    tokens, prev, kashida = [], None, False
    for g in line:
        if g['c'] == KASHIDA or g['c'] == '\ufe7f':
            g = dict(g, c=KASHIDA)
        # a mark over a letter (shadda, tanwin) adds no gap
        if prev and unicodedata.category(g['c']) == 'Mn':
            tokens.append(g['c'])
            continue
        gap = prev['x0'] - g['x1'] if prev else 0
        space = prev is not None and gap > 0.15 * min(max(prev['size'], g['size']), 12)
        if space:
            tokens.append(' ')
        elif prev and ends_word(prev['c']) and is_letter(g['c']) and form(g['c']) in ('initial', 'isolated', '') \
                and unicodedata.normalize('NFKC', prev['c'])[-1] not in NON_JOINING:
            tokens.append(ZWNJ)
        tokens.append(PRIVATE.get(g['c'], g['c']))
        if prev is None or g['x0'] < prev['x0'] or space:
            prev = g
    if not any(is_letter(g['c']) for g in line) and any(re.match('LATIN|CYRILLIC', unicodedata.name(g['c'], '')) for g in line):
        # a line of a Latin title: from the left
        text, prev = '', None
        for g in reversed(line):
            text += (' ' if prev and g['x0'] - prev['x1'] > 0.15 * g['size'] else '') + g['c']
            prev = g
        return text
    # a kashida between two spaces is a dash, any other one is dropped
    text = ''.join(tokens)
    text = re.sub(rf'(?:(?<= )|^){KASHIDA}+(?= |$)', '\u2013', text).replace(KASHIDA, '')
    # digits and Latin letters were collected from the right too: each such run is turned back
    ltr = r"[0-9۰-۹٠-٩A-Za-zÀ-ɏḀ-ỿЀ-ӿ]"
    text = re.sub(rf"{ltr}(?:(?:[^\u0600-\u06ff\ufb50-\ufefe]|[۰-۹٠-٩])*{ltr})?", lambda m: turn(m.group(0)), text)
    keep = []
    for part in re.split(r"([A-Za-zÀ-ɏḀ-ỿЀ-ӿ][^\u0600-\u06ff\ufb50-\ufefe]*)", text):
        keep.append(part if re.match(r'[A-Za-zÀ-ɏḀ-ỿЀ-ӿ]', part) else part.translate(MIRROR))
    text = ''.join(unicodedata.normalize('NFKC', c) if is_arabic(c) else c for c in ''.join(keep))
    return text


def turn(run):
    """A left-to-right run back in its order. Numbers of an Arabic-script line («151 - 208») read from the right."""
    if re.search(r'[A-Za-zÀ-ɏḀ-ỿЀ-ӿ]', run):
        return run[::-1]
    return re.sub(r'[0-9۰-۹٠-٩]+', lambda m: m.group(0)[::-1], run)


def page_text(page, number, persian):
    width = page.rect.width
    lines = lines_of(glyphs(page))
    if not lines:
        return ''
    crossing = [any(g['x0'] < width / 2 + 2 and g['x1'] > width / 2 - 2 for g in l) for l in lines]
    columns = 2 if sum(crossing) < 0.12 * len(lines) and len(lines) > 6 else 1
    # the running head, and the page number alone at the foot
    head = words_of(lines[0])
    if re.search('فهرست.?نامه|کتاب.?شناسی فهرست', head.replace('ي', 'ی').replace('ك', 'ک')) and len(head) < 90:
        lines = lines[1:]
    if lines and re.fullmatch(r'[0-9۰-۹]+', words_of(lines[-1]).strip()):
        lines = lines[:-1]
    # the printer's note at the head of an opening page: «ص 37-53 مقدمه مؤلف»
    if lines and re.match(r'ص ?[0-9]+(-[0-9]+)?( |$)', words_of(lines[0])) and len(words_of(lines[0])) < 45:
        lines = lines[1:]
    out = []
    if columns == 1:
        out = [words_of(l) for l in lines]
    else:
        for side in (lambda x: x >= width / 2, lambda x: x < width / 2):
            col = [[g for g in l if side((g['x0'] + g['x1']) / 2)] for l in lines]
            out += [words_of(l) for l in col if l] + ['']
    text = '\n'.join(out)
    text = text.replace('االله', 'الله')
    text = re.sub(r' (?=[\u064b-\u0652])', '', text)
    text = re.sub(r' +([:،؛.)\]»])', r'\1', text)
    text = re.sub(r'([(\[«]) +', r'\1', text)
    text = re.sub(r'\n{3,}', '\n\n', text).strip()
    if persian:
        text = text.replace('ي', 'ی').replace('ك', 'ک').replace('ى', 'ی')
    return text


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('pdf')
    ap.add_argument('map')
    ap.add_argument('out')
    ap.add_argument('--persian', action='store_true')
    args = ap.parse_args()
    doc = pymupdf.open(args.pdf)
    with open(args.map) as f:
        leaves = {int(k): v for k, v in json.load(f).items()}
    with gzip.open(args.out, 'wt', encoding='utf-8') as out:
        for number, leaf in sorted(leaves.items()):
            text = page_text(doc[leaf - 1], number, args.persian)
            if text:
                out.write(json.dumps({'page': number, 'text': text}, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
