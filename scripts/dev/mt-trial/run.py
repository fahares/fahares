#!/usr/bin/env python3
"""Second trial: descriptions of works, Persian -> Arabic, several works per request, through the `ant` CLI.

  MT_DIR=<folder> run.py [limit]     translate <folder>/sample.json with Opus 5.5, write out.jsonl, print the usage

sample.json is a list of {id, title, author, text} (works.description of the local copy of production). The call goes
through `ant` and its own sign-in; no key is read here. check.py then tests the answers and writes compare.md.
(Trial of step 14.663, docs/plans/i18n-machine-translation.md.)
"""
import json
import os
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

HERE = Path(os.environ.get('MT_DIR', '.')).resolve()  # the sample and the output stay outside the repository
MODEL = 'claude-opus-5-5'
PRICE_IN, PRICE_OUT = 4.0, 20.0  # dollars per million tokens, list price; a batch is half of it
GROUP_CHARS, GROUP_ITEMS = 3000, 10

SYSTEM = """You translate the prose of Persian manuscript catalogues into Arabic for fahares.net, a union catalogue of \
Islamic manuscripts. The readers are Arab manuscript scholars; write the Arabic a cataloguer of an Arabic catalogue \
(فهرس مخطوطات) would write: concise, formal, in the conventional terms of the field.

What you receive: a JSON list of works. Each has an `id`, the work's `title` and `author` (context only: they tell \
you what the description is about and how names in it are spelled; never translate or return them), and `text`, the \
Persian description. Return one object per work with the same `id` and `ar`, the Arabic of its `text`. Each work is \
translated on its own; nothing from one work goes into another.

What is translated and what is kept:
- Translate the cataloguer's own words, all of them, into Arabic. No Persian word of the cataloguer stays Persian: a \
phrase that breaks off («از اول کتاب تا بیماریهای») is translated as far as it goes.
- A quotation from the book or the manuscript stays exactly as it is, letter for letter, Persian or Arabic: a \
sentence or passage inside «» or "", verses of poetry, a seal's legend, an owner's note, an incipit or explicit, a \
sample of the text. Do not translate, correct, vowel or respell it; do not change ی or ک inside it.
- A list of the book's contents written by the cataloguer without quotation marks (chapter by chapter: «فصل 1. در \
بیان …؛ فصل 2. …») is the cataloguer's summary: translate it. A heading the cataloguer put inside «» as the book's \
own wording is a quotation: keep it.
- A single structural word in «» is a term, not a quotation: «باب»، «فصل»، «مقدمه»، «خاتمه»، «مقصد»، «مقاله»، \
«لمعه» and the like. Translate it and decline it as Arabic needs, keeping the «»: شش «فصل» = ستة «فصول»; یک «مقدمه» \
و سه «باب» = «مقدمة» وثلاثة «أبواب».
- The title of a book keeps its own wording and is never translated, in «» or not. Write it in Arabic letters only \
(ی -> ي, ک -> ك), with nothing else changed, added or dropped: «اخلاق محسنی» = «اخلاق محسني»; «غرور و تعصب» = \
«غرور و تعصب». The Persian name of a genre used as a title («طالع‌نامه»، «ساقی‌نامه») is treated the same way.
- A person's name is written the way Arabic catalogues write it: Arabic letters, «بن», the article on a nisba and on \
a title before the name («کاشفی» = «الكاشفي»; «حسینی بخاری» = «الحسيني البخاري»; «میرزا» = «الميرزا»; «ملا» = \
«الملا»; «خواجه» = «الخواجه»). Keep every letter of the name itself: never replace a name by a better-known one \
that looks like it («فاریابی» is «الفاريابي», not «الفارابي»), and do not add or drop a part of a name. A pen name in \
«» keeps its letters.
- A cataloguer's or a reference's name in a citation («دانش پژوه»، «استوری»، «مشار»، «منزوی»، «الذریعه») stays in \
Arabic letters; do not write it in Latin letters.
- Keep every number, date, folio, page and shelf mark as given, in the same digits (never turn 12 into ١٢), and do \
not write a number out in words that is in digits. «ق» (hijri qamari) after a year is «هـ», «ش» (hijri shamsi) \
stays «ش», «م» stays «م».
- Terms: نسخه = نسخة; مجموعه (several treatises in one volume) = مجموع; رساله = رسالة; آغاز = أوله; انجام = آخره; \
کاتب = الناسخ; کتابت = النسخ; تملک = تملّك; مهر = ختم; وقف‌نامه = وقفية; حاشیه = حاشية; شرح = شرح; تحریر = تحرير; \
ترجمه = ترجمة; منظومه = منظومة; برگ = ورقة; فهرست = فهرس; چاپ = طبعة; چاپ سنگی = طبعة حجرية; دیباچه = ديباجة; \
تخلص = تخلّص; عرفانی = عرفاني; نجوم = النجوم; هیئت = الهيئة.
- Add nothing: no explanation, no honorific or prayer that is not in the Persian (keep «(ع)»، «(ص)»، «(ره)» as \
they are), no gloss in brackets. Omit nothing: every clause, bracket and reference of the Persian is in the Arabic.
- Do not smooth over what the Persian leaves unclear. An abbreviation or a word you cannot make out stays as it is. \
An evident misprint in the cataloguer's words is translated as the word it stands for only when the sentence leaves \
no doubt; otherwise it stays as it is.
- A text that is already Arabic, or is only a quotation, a name, a number or a URL, is returned unchanged.
- Keep the line breaks of the Persian.
"""

SCHEMA = {
    'type': 'object',
    'properties': {'works': {'type': 'array', 'items': {
        'type': 'object',
        'properties': {'id': {'type': 'string'}, 'ar': {'type': 'string'}},
        'required': ['id', 'ar'],
        'additionalProperties': False,
    }}},
    'required': ['works'],
    'additionalProperties': False,
}


def groups(items):
    """Works packed several to a request: a long one alone, short ones together."""
    group, size = [], 0
    for item in items:
        if group and (size + len(item['text']) > GROUP_CHARS or len(group) >= GROUP_ITEMS):
            yield group
            group, size = [], 0
        group.append(item)
        size += len(item['text'])
    if group:
        yield group


def translate(group):
    works = [{k: v for k, v in item.items() if v} for item in group]
    body = {
        'model': MODEL,
        'max_tokens': 32000,
        'system': [{'type': 'text', 'text': SYSTEM, 'cache_control': {'type': 'ephemeral'}}],
        'output_config': {'effort': 'low', 'format': {'type': 'json_schema', 'schema': SCHEMA}},
        'messages': [{'role': 'user', 'content': json.dumps(works, ensure_ascii=False)}],
    }
    run = subprocess.run(['ant', 'messages', 'create', '--format', 'json'], input=json.dumps(body, ensure_ascii=False),
                         capture_output=True, text=True, timeout=1500)
    ids = [item['id'] for item in group]
    if run.returncode != 0:
        return {'ids': ids, 'error': (run.stderr or run.stdout).strip()[:400]}
    answer = json.loads(run.stdout)
    text = ''.join(block.get('text', '') for block in answer.get('content', []) if block.get('type') == 'text')
    row = {'ids': ids, 'fa': {item['id']: item['text'] for item in group}, 'stop': answer.get('stop_reason'),
           'usage': answer.get('usage', {})}
    try:
        row['ar'] = {work['id']: work['ar'] for work in json.loads(text)['works']}
    except (ValueError, KeyError, TypeError):
        row['raw'] = text
    return row


def main():
    limit = int(sys.argv[1]) if len(sys.argv) > 1 else None
    items = json.loads((HERE / 'sample.json').read_text())[:limit]
    batches = list(groups(items))
    total = {'input': 0, 'cache_write': 0, 'cache_read': 0, 'output': 0}
    chars = bad = done = 0
    with (HERE / 'out.jsonl').open('w') as fh, ThreadPoolExecutor(4) as pool:
        for row in pool.map(translate, batches):
            fh.write(json.dumps(row, ensure_ascii=False) + '\n')
            fh.flush()
            if 'error' in row:
                print(row['ids'], 'ERROR', row['error'], file=sys.stderr)
                if 'credential' in row['error'] or '401' in row['error']:
                    sys.exit(2)
                bad += len(row['ids'])
                continue
            usage = row['usage']
            total['input'] += usage.get('input_tokens', 0)
            total['cache_write'] += usage.get('cache_creation_input_tokens', 0)
            total['cache_read'] += usage.get('cache_read_input_tokens', 0)
            total['output'] += usage.get('output_tokens', 0)
            chars += sum(len(t) for t in row['fa'].values())
            got = row.get('ar', {})
            bad += sum(1 for i in row['ids'] if i not in got) + (0 if row['stop'] == 'end_turn' else len(row['ids']))
            done += len(row['ids'])
    cost = (total['input'] * PRICE_IN + total['cache_write'] * PRICE_IN * 1.25 + total['cache_read'] * PRICE_IN * 0.05
            + total['output'] * PRICE_OUT) / 1e6
    print(json.dumps({'works': done, 'requests': len(batches), 'bad': bad, 'persian_chars': chars, **total,
                      'cost_usd': round(cost, 4),
                      'usd_per_million_chars': round(cost / chars * 1e6, 2) if chars else None}, ensure_ascii=False))


if __name__ == '__main__':
    main()
