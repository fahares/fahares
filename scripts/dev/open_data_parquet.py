"""Writes the Parquet files of one open-data release (backlog item 203) from the folder of `data:open-export`.

It reads fahares.sqlite and takes each column's type from datapackage.json, so the Parquet columns are typed
(integer, float, boolean, timestamp, text); a list or an object stays JSON text, as in the CSV. Each table is one
file, zstd compressed, in <out>/parquet/<table>.parquet, with README.md, CITATION.cff and datapackage.json beside
them in the zip that open-data-package makes. Needs pyarrow: run it with the virtualenv's python
(scripts/dev/open-data-package finds it).

    python open_data_parquet.py <export folder> <out folder>
"""

import json
import sqlite3
import sys
from datetime import datetime
from pathlib import Path

import pyarrow as pa
import pyarrow.parquet as pq

TYPES = {
    'integer': pa.int64(),
    'number': pa.float64(),
    'boolean': pa.bool_(),
    'datetime': pa.timestamp('s'),
}
BATCH = 50_000


def convert(value, kind):
    if value is None:
        return None
    if kind == 'boolean':
        return bool(value)
    if kind == 'datetime':
        return datetime.fromisoformat(str(value).replace('T', ' ')[:19])
    if kind == 'integer':
        return int(value)
    if kind == 'number':
        return float(value)
    return str(value)


def write_table(db, resource, path):
    fields = resource['schema']['fields']
    schema = pa.schema([
        pa.field(f['name'], TYPES.get(f['type'], pa.string()), metadata={'title': f.get('title', '')})
        for f in fields
    ], metadata={'title': resource.get('title', ''), 'description': resource.get('description', '')})
    columns = ', '.join(f'"{f["name"]}"' for f in fields)
    kinds = [f['type'] for f in fields]
    cursor = db.execute(f'SELECT {columns} FROM "{resource["name"]}"')
    rows = 0
    with pq.ParquetWriter(path, schema, compression='zstd') as writer:
        while batch := cursor.fetchmany(BATCH):
            data = [[convert(row[i], kind) for row in batch] for i, kind in enumerate(kinds)]
            writer.write_table(pa.Table.from_arrays([pa.array(c, type=schema.field(i).type) for i, c in enumerate(data)], schema=schema))
            rows += len(batch)
        if rows == 0:
            writer.write_table(schema.empty_table())
    return rows


def main(src, out):
    src, out = Path(src), Path(out)
    package = json.loads((src / 'datapackage.json').read_text())
    manifest = json.loads((src / 'manifest.json').read_text())
    (out / 'parquet').mkdir(parents=True, exist_ok=True)
    db = sqlite3.connect(f'file:{src / "fahares.sqlite"}?mode=ro', uri=True)
    for resource in package['resources']:
        rows = write_table(db, resource, out / 'parquet' / f'{resource["name"]}.parquet')
        expected = manifest['rows'].get(resource['name'])
        if expected is not None and rows != expected:
            sys.exit(f'{resource["name"]}: {rows} rows, the manifest says {expected}')
        print(f'{resource["name"]:<28} {rows:>9} rows')


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit('usage: open_data_parquet.py <export folder> <out folder>')
    main(sys.argv[1], sys.argv[2])
