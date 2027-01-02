"""A copy of a PDF whose Arabic ligatures pdftotext reads in the right order (step 14.996).

Word 2010 lays the glyphs of an Arabic line from left to right and gives a ligature its letters in reading order
(«لا», «تن») in the font's ToUnicode table. pdftotext turns the whole line round, the letters inside a ligature with
it, and reads «اسالم» for «اسلام», «منت» for «متن» and «املخطوطات» for «المخطوطات». This turns round each entry of two
or more Arabic letters beforehand, so that they come out right; the page images and everything else stay as they are,
and the copy then goes to pdf_text_pages.py. Only for a file seen to have this fault: in a sound one it would make it.

    python3 pdf_fix_ligatures.py PDF OUT.pdf        (a damaged PDF goes through «mutool clean» first)
"""
import re
import sys

import pymupdf


def turn(m):
    chars = re.findall('.{4}', m.group(1))
    if not all(0x0600 <= int(c, 16) <= 0x06FF or 0xFB50 <= int(c, 16) <= 0xFEFF for c in chars):
        return m.group(0)
    turn.count += 1
    return '<' + ''.join(reversed(chars)) + '>'


turn.count = 0
done = set()
doc = pymupdf.open(sys.argv[1])
for xref in range(1, doc.xref_length()):
    if doc.xref_get_key(xref, 'ToUnicode')[0] != 'xref':
        continue
    table = int(doc.xref_get_key(xref, 'ToUnicode')[1].split()[0])
    if table in done:
        continue
    done.add(table)
    text = doc.xref_stream(table).decode('latin-1')
    # a code is four hex digits; only the text of a ligature is longer, in a range's list too
    doc.update_stream(table, re.sub(r'<((?:[0-9A-Fa-f]{4}){2,})>', turn, text).encode('latin-1'))
doc.save(sys.argv[2])
print(f'{turn.count} ligatures turned in {len(done)} tables')
