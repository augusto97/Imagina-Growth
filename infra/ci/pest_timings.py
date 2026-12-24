#!/usr/bin/env python3
"""Reparte las pruebas del hub por lo que tarda cada archivo (hub/tests/.pest/shards.json).

Lee los registros de los grupos «Hub · Pest» de una corrida de GitHub y suma lo que tardó cada archivo. Con eso, `pest --shard`
arma grupos que tardan lo mismo; sin eso, los corta en partes iguales por cantidad y uno termina en 6 minutos y otro en 17.

Un archivo de pruebas nuevo que no esté aquí corre igual (se reparte entre los grupos), así que no hay que actualizarlo en cada
versión: solo cuando los grupos vuelvan a quedar disparejos.

    for id in $(gh api "repos/<dueño>/<repo>/actions/runs/<corrida>/jobs?per_page=100" --jq '.jobs[]|select(.name|test("Pest \\\\(parte"))|.id'); do
      gh api "repos/<dueño>/<repo>/actions/jobs/$id/logs" > "pest-$id.log"
    done
    python3 infra/ci/pest_timings.py pest-*.log
"""
import datetime
import hashlib
import json
import pathlib
import re
import sys

COLOR = re.compile(r'\x1b\[[0-9;]*m')
HEAD = re.compile(r'^\s*(?:PASS|WARN|FAIL|SKIP|TODO|NOTI|DEPR|RISK)\s+(Tests\\\S+)\s*$')
TEST = re.compile(r'\s(\d+(?:\.\d+)?)s\s*$')


def read(path: str) -> dict[str, float]:
    times: dict[str, float] = {}
    current = None
    for raw in open(path, encoding='utf-8', errors='replace'):
        line = COLOR.sub('', raw.rstrip('\n')).split(' ', 1)[-1]
        head = HEAD.match(line)
        if head:
            current = head.group(1)
            times.setdefault(current, 0.0)
            continue
        if current and re.match(r'^\s*[✓!⨯✗…↓\-→]\s', line):
            spent = TEST.search(line)
            if spent:
                times[current] += float(spent.group(1))
    return times


def main() -> None:
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    times: dict[str, float] = {}
    for path in sys.argv[1:]:
        found = read(path)
        print(f'{path}: {len(found)} archivos, {sum(found.values()) / 60:.1f} min')
        times.update(found)
    if not times:
        sys.exit('Ningún registro trae tiempos: ¿son de los grupos «Hub · Pest»?')
    out = pathlib.Path(__file__).resolve().parents[2] / 'hub/tests/.pest/shards.json'
    out.parent.mkdir(parents=True, exist_ok=True)
    data = {
        'timings': {name: round(times[name], 2) for name in sorted(times)},
        'checksum': hashlib.md5('\n'.join(sorted(times)).encode()).hexdigest(),
        'updated_at': datetime.datetime.now(datetime.timezone.utc).isoformat(timespec='seconds'),
    }
    out.write_text(json.dumps(data, indent=4, ensure_ascii=False) + '\n', encoding='utf-8')
    print(f'{out}: {len(times)} archivos, {sum(times.values()) / 60:.1f} min en total')


if __name__ == '__main__':
    main()
