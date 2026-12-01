#!/usr/bin/env python3
"""NetApp 부품 엑셀(Hardware Universe 내보내기)을 MRS 부품 기준 자료(api/inc/parts_seed.json)로 바꿉니다.

쓰는 법 (openpyxl 필요):
  python3 tools/mrs_parts_import.py --drives "Drive Search Results.xlsx" --adapters AdaptersPNSearch.xlsx \
      --shelves Shelf_Specification.xlsx "Shelf_Specification (1).xlsx" ...
만든 파일을 서버에 올리면 MRS 가 처음 쓸 때 DB 의 mrs_part_* 표를 새 자료로 바꿉니다.
엑셀에 있는 값만 옮기며, 비어 있는 칸은 비워 둡니다.
"""
import argparse, hashlib, json, os, re, sys
import openpyxl


def cell(v):
    if v is None:
        return ''
    return str(v).strip()


def rows_of(path):
    wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
    return [tuple(cell(c) for c in r) for r in wb.active.iter_rows(values_only=True)]


def drives(path):
    rows = rows_of(path)
    hdr = next(i for i, r in enumerate(rows) if r and r[0] == 'Part Number')
    out, models, cur = [], [], None
    for r in rows[hdr + 1:]:
        a = r[0]
        if not a:
            continue
        if a.startswith('Sysconfig strings'):
            if cur is not None:
                cur['standards'] = r[5].replace('Standards:', '').strip() if len(r) > 5 else ''
                for blk in re.split(r'\n\s*\n', r[1] or ''):
                    lines = [x.strip() for x in blk.strip().split('\n') if x.strip()]
                    if not lines:
                        continue
                    m = {'model': lines[0], 'pn': cur['pn'], 'firmware': '', 'vendor_eos': ''}
                    for x in lines[1:]:
                        if x.lower().startswith('firmware:'):
                            m['firmware'] = x.split(':', 1)[1].strip()
                        elif x.lower().startswith('end of support'):
                            m['vendor_eos'] = x.split(':', 1)[1].strip()
                    m['prefix'] = m['model'].split('_', 1)[0] if '_' in m['model'] else ''
                    models.append(m)
            continue
        if a.startswith('Platform:') or a.startswith('Shelf:'):
            if cur is not None:
                k = 'platforms' if a.startswith('Platform:') else 'shelves'
                cur[k].append(a.split(':', 1)[1].strip())
            continue
        if a.startswith('Compute Node') or '\n' in (r[1] or ''):
            cur = None  # 디스크가 아닌 줄(서버 노드 등)
            continue
        cur = {'pn': a, 'type': r[1], 'capacity': r[2], 'physical': r[3], 'right_sized': r[4], 'encrypted': r[5],
               'rpm': r[6], 'checksum': r[7], 'iface': r[8], 'eoa': r[9], 'eos': r[10], 'standards': '', 'platforms': [], 'shelves': []}
        out.append(cur)
    for d in out:
        d['platforms'] = ', '.join(dict.fromkeys(d['platforms']))
        d['shelves'] = ', '.join(dict.fromkeys(d['shelves']))
    return out, models


def adapters(path):
    rows = rows_of(path)
    hdr = next(i for i, r in enumerate(rows) if r and r[0] == 'Mktg Part No')
    out = {}
    for r in rows[hdr + 1:]:
        if not r[0]:
            continue
        m = re.match(r'^(.*?)\s*(?:\(([^)]*)\)?)?\s*(?:\[\d+\])?\s*$', r[0])
        pn, fam = (m.group(1).strip(), (m.group(2) or '').strip()) if m else (r[0], '')
        key = (pn, r[1])
        a = out.get(key) or {'pn': pn, 'family': fam, 'mfg_pn': r[1], 'descr': r[2], 'category': [], 'bus': r[4], 'plug': r[5],
                             'optical': r[6], 'protocols': r[7], 'min_os': r[8], 'eoa': r[9], 'eos': r[10]}
        if r[3] and r[3] not in a['category']:
            a['category'].append(r[3])
        out[key] = a
    for a in out.values():
        a['category'] = ', '.join(a['category'])
    return list(out.values())


def shelves(paths):
    out = {}
    for p in paths:
        raw = [tuple(r) for r in openpyxl.load_workbook(p, read_only=True, data_only=True).active.iter_rows(values_only=True)]
        hdr = next(i for i, r in enumerate(raw) if r and cell(r[0]) == 'Specifications')
        names = [cell(x) for x in raw[hdr][1:] if cell(x)]
        for j, name in enumerate(names, start=1):
            specs, sect = [], ''
            for r in raw[hdr + 1:]:
                if not r or not cell(r[0]) or cell(r[0]).startswith('Legal Disclaimer'):
                    continue
                if all(x is None for x in r[1:]):  # 값 칸이 모두 비어 있는(None) 줄 = 구분 제목
                    sect = cell(r[0])
                    continue
                v = cell(r[j]) if j < len(r) else ''
                if v:
                    specs.append([sect, cell(r[0]), v])
            if name not in out or len(specs) > len(out[name]):
                out[name] = specs
    return [{'model': k, 'specs': v} for k, v in sorted(out.items())]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--drives', required=True)
    ap.add_argument('--adapters', required=True)
    ap.add_argument('--shelves', nargs='+', required=True)
    ap.add_argument('--out', default=os.path.join(os.path.dirname(__file__), '..', 'mrs', 'api', 'inc', 'parts_seed.json'))
    a = ap.parse_args()
    d, m = drives(a.drives)
    seed = {'disks': d, 'disk_models': m, 'adapters': adapters(a.adapters), 'shelves': shelves(a.shelves)}
    body = json.dumps(seed, ensure_ascii=False, separators=(',', ':'), sort_keys=True)
    seed = {'version': hashlib.sha1(body.encode()).hexdigest()[:12], **seed}
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(seed, f, ensure_ascii=False, separators=(',', ':'))
    print('disks', len(d), 'disk_models', len(m), 'adapters', len(seed['adapters']), 'shelves', len(seed['shelves']), '->', a.out, seed['version'])


if __name__ == '__main__':
    sys.exit(main())
