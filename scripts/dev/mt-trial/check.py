#!/usr/bin/env python3
"""Automatic checks of out.jsonl and a side-by-side file compare.md."""
import json
import os
import re
from collections import Counter
from pathlib import Path

HERE = Path(os.environ.get('MT_DIR', '.')).resolve()  # the sample and the output stay outside the repository
QUOTE = re.compile(r'«([^«»]{25,})»')
PERSIAN_WORDS = re.compile(r'\b(است|که|را|می‌\S+|این|آن|از|برای|شده|کرده|نیز|یا)\b')


def norm(s):
    return re.sub(r'\s+', ' ', s.replace('ي', 'ی').replace('ك', 'ک').replace('ى', 'ی').replace('ة', 'ه')).strip()


def strip_quotes(s):
    return re.sub(r'«[^«»]*»|"[^"]*"', ' ', s)


rows = [json.loads(line) for line in (HERE / 'out.jsonl').open()]
titles = {i['id']: (i['title'], i['author']) for i in json.loads((HERE / 'sample.json').read_text())}
flags = {}
stats = Counter()
pairs = []
for row in rows:
    if 'error' in row:
        for i in row['ids']:
            flags.setdefault(i, []).append('error')
        continue
    for i in row['ids']:
        fa, ar = row['fa'][i], row.get('ar', {}).get(i)
        stats['works'] += 1
        f = flags.setdefault(i, [])
        if ar is None:
            f.append('missing')
            continue
        pairs.append((i, fa, ar))
        if row['stop'] != 'end_turn':
            f.append('stop:' + str(row['stop']))
        for q in QUOTE.findall(fa):
            stats['long_quotes'] += 1
            if q not in ar:
                if norm(q) in norm(ar):
                    stats['quote_respelled'] += 1
                    f.append('quote respelled')
                else:
                    stats['quote_changed'] += 1
                    f.append('quote changed: ' + q[:50])
        if Counter(re.findall(r'\d+', fa)) != Counter(re.findall(r'\d+', ar)):
            stats['digits_differ'] += 1
            f.append('digits: ' + str(sorted((Counter(re.findall(r'\d+', fa)) - Counter(re.findall(r'\d+', ar))).elements())[:6])
                     + ' / ' + str(sorted((Counter(re.findall(r'\d+', ar)) - Counter(re.findall(r'\d+', fa))).elements())[:6]))
        if re.search(r'[٠-٩]', ar) and not re.search(r'[٠-٩]', fa):
            f.append('arabic-indic digits')
        if fa.strip() == ar.strip():
            stats['unchanged'] += 1
            f.append('unchanged')
        left = PERSIAN_WORDS.findall(strip_quotes(ar))
        if len(left) >= 3:
            stats['persian_left'] += 1
            f.append('persian outside quotes: %d words' % len(left))
        if set(re.findall(r'[A-Za-z]{3,}', ar)) - set(re.findall(r'[A-Za-z]{3,}', fa)):
            f.append('latin added')
        ratio = len(ar) / max(len(fa), 1)
        if ratio < 0.75 or ratio > 1.45:
            stats['length_odd'] += 1
            f.append('length ratio %.2f' % ratio)
        if fa.count('\n') != ar.count('\n'):
            f.append('line breaks %d/%d' % (fa.count('\n'), ar.count('\n')))

flagged = {i: f for i, f in flags.items() if f}
stats['flagged_works'] = len(flagged)
print(json.dumps(stats, ensure_ascii=False))
for i, f in flagged.items():
    print(i, '|', '; '.join(f))

with (HERE / 'compare.md').open('w') as fh:
    for i, fa, ar in pairs:
        title, author = titles[i]
        fh.write(f'## {i} — {title or "—"} / {author or "—"}\n')
        if flags.get(i):
            fh.write('وارسی خودکار: ' + '; '.join(flags[i]) + '\n')
        fh.write(f'\nFA: {fa}\n\nAR: {ar}\n\n')
