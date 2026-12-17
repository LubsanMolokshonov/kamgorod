#!/usr/bin/env python3
"""Выдержки ФГОС и общих разделов ФОП для учебного года 2026/27.

Нужны Python 3.9+, lxml и curl. --fetch обновляет только локальные источники,
--verify сверяет их с индексом без сети. --write применяют после проверки редакций.
Школьные рабочие программы по предметам собираются отдельно.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import time
from lxml import html

BASE = Path(__file__).resolve().parents[1] / 'editorial' / 'source-library'
CACHE = BASE / 'raw' / 'school-standards'
OUT = BASE / 'school'
REGISTRY = 'https://fgosreestr.edsoo.ru/api/files/'
LAW = 'https://sudact.ru/law/prikaz-'
CHECKED = '2026-12-17'
DOCS = {
    # Код, дата приказа, дата редакции, источник. Документ 48 — именно редакция № 413.
    286: ('fgos-noo', '31.05.2021', '18.06.2025', 'fgos-standart/29'),
    287: ('fgos-ooo', '31.05.2021', '18.06.2025', 'fgos-standart/30'),
    413: ('fgos-soo', '17.05.2012', '12.02.2025', 'fgos-standart-doc/48'),
    414: ('fgos-soo-414', '11.06.2026', '11.06.2026', 'fgos-standart/31'),
    # В реестре у ФОП НОО на дату сверки PDF за 10.11.2025. Указываем
    # первичную публикацию и отдельно сводный текст с изменениями № 576.
    372: ('fop-noo', '18.05.2023', '19.08.2026', 'https://publication.pravo.gov.ru/document/0001202307130044'),
    370: ('fop-ooo', '18.05.2023', '19.08.2026', 'foop/33'),
    371: ('fop-soo', '18.05.2023', '19.08.2026', 'foop/34'),
}
FOP = {372: ('nachalnogo', 17, 169), 370: ('osnovnogo', 16, 165), 371: ('srednego', 16, 129)}
AMENDMENT = 'https://edsoo.ru/wp-content/uploads/2026/10/0001202610130011.pdf'
SCOPE = 'Текстовые пункты стандарта без таблиц.'
SECTIONS = ('Общие положения, целевой раздел, формирование УУД, воспитание и организационный '
            'раздел. Таблицы и варианты учебных планов см. в документе.')
POINT = re.compile(r'^(\d+(?:\(\d+\))?(?:\.\d+(?:\(\d+\))?)*)(?:\. |(?<=165\.2\.1) |(?<=165\.2\.2) )')
DELETED = re.compile(r'утратил[аи]? силу|исключен[ыа]?(?: с 1 сентября \d{4} года)?\. - Приказ', re.I)
MAX_CHARS = 1000


def urls(number):
    """Только конкретные нормативные тексты. Реквизиты разделов проверяются при разборе."""
    ministry = 'minobrnauki' if number == 413 else 'minprosveshcheniia'
    date = DOCS[number][1].replace('.', '')
    base = f'{LAW}{ministry}-rossii-ot-{date}-n-{number}/'
    if number not in FOP:
        yield f'sudact{number}.html', base
        return
    slug, notes, uud = FOP[number]
    base += f'federalnaia-obrazovatelnaia-programma-{slug}-obshchego/'
    parts = ['i'] + [f'ii/{p}' for p in range(notes, notes + 3)]
    if number == 372:
        parts.append(f'iii/{uud}')
    else:
        parts.extend(f'iii/{uud}/{uud}.{p}' for p in range(1, 4))
    parts.extend(f'iii/{uud + 1}/{uud + 1}.{p}' for p in range(1, 5))
    for p in range(uud + 2, uud + 6):
        parts.append(f'iv/{p}')
        if p == 131:
            parts.extend(['iv/131/131.8', 'iv/131/131.20'])
        if p == 173:
            parts.extend(['iv/173/173.7', 'iv/173/173.13'])
    for part in parts:
        yield f"{number}-{part.replace('/', '-')}.html", base + part + '/'


def pdf(number):
    source = DOCS[number][3]
    if number == 372:
        return '576.pdf', AMENDMENT
    name = source.replace('/', '-') if number in FOP else source.rsplit('/', 1)[1]
    return name + '.pdf', REGISTRY + source


def fetch():
    CACHE.mkdir(parents=True, exist_ok=True)
    for num in DOCS:
        for name, url in [pdf(num), *urls(num)]:
            file = CACHE / name
            print(name, flush=True)
            tmp = file.with_suffix('.part')
            subprocess.run(['curl', '-fsSL', '--max-time', '180', '--retry', '2', url, '-o', str(tmp)], check=True)
            tmp.replace(file)
            time.sleep(0.7)


def bodies(number, path):
    tree = html.fromstring(path.read_text(encoding='utf-8'))
    title = tree.findtext('.//title') or ''
    _, date, edition, _ = DOCS[number]
    if f'от {date} N {number}' not in title or (number != 414 and f'(ред. от {edition})' not in title):
        raise ValueError(f'Проверьте редакцию {path.name}: {title}')
    if number in FOP:
        blocks = tree.xpath('//div[@id="law_text_body"]')
        heading = tree.findtext('.//h1') or ''
        if len(blocks) != 1 or not heading.startswith(('I.' if path.stem.endswith('-i') else path.stem.split('-')[-1] + '.')):
            raise ValueError(f'Проверьте заголовок {path.name}: {heading}')
        return blocks
    blocks = tree.xpath('//div[starts-with(@id, "lawchunkbody_")]')
    # В начале — реквизиты, приказ и гриф утверждения. В индексе только приложение.
    if len(blocks) != 7:
        raise ValueError(f'Проверьте состав ФГОС: {path.name}')
    return blocks[3:]


def paragraphs(number, path):
    # Берём текстовые абзацы первого уровня. Таблицы без заголовков колонок, сноски,
    # редакционные примечания и отменённые нормы в поисковую выдачу не попадают.
    for block in bodies(number, path):
        point = '131.20' if path.stem.endswith('-131.20') else None
        for p in block.xpath('./p[@class="pBoth"]'):
            line = ' '.join(p.text_content().split())
            if not line or line in ('.', '-' * 32) or line.startswith('<'):
                continue
            if line.startswith('Сентябрь:') and number in FOP:
                # После 170.3, 174.3 и 134.3 идёт ненумерованный перечень дат.
                point = str(FOP[number][2] + 5)
            if match := POINT.match(line):
                point = match[1]
                line = line[match.end():]
            if DELETED.search(line) or 'до 1 сентября 2025 г. может реализовывать учебный план' in line:
                continue
            text = re.sub(r' ?<(?:\d+(?:\(\d+\))?|\*+)>', '', line)
            if not point or re.search('[<>]', text):
                raise ValueError(f'Не распознан абзац {path.name}: {line[:100]}')
            yield point, text, p.xpath('./a/@name')[-1]


def chunks(number, filename, url):
    current = None
    for point, text, anchor in paragraphs(number, CACHE / filename):
        if current and (point != current['point'] or len(current['text']) + 1 + len(text) > MAX_CHARS):
            yield current
            current = None
        if current:
            current['text'] += ' ' + text
        else:
            current = dict(point=point, text=text, url=url + '#' + anchor)
    if current:
        yield current


def serialize(data):
    return (json.dumps(data, ensure_ascii=False, indent=2) + '\n').encode()


def build():
    index = {}
    manifest = []
    for number, (code, date, edition, source) in DOCS.items():
        rows = [row for filename, url in urls(number) for row in chunks(number, filename, url)]
        stage = code.split('-')[1]
        name = ('ФОП ' if number in FOP else 'ФГОС ') + {'noo': 'НОО', 'ooo': 'ООО', 'soo': 'СОО'}[stage]
        if number in (413, 414):
            name += f' № {number}'
        ministry = 'Минобрнауки' if number == 413 else 'Минпросвещения'
        data = serialize(rows)
        index[OUT / 'standards' / (code + '.json')] = data
        filename, raw_url = pdf(number)
        original = (CACHE / filename).read_bytes()
        if not original.startswith(b'%PDF-'):
            raise ValueError('Требуется PDF: ' + filename)
        manifest.append(dict(
            id=code, stage=stage, name=name, order=f'Приказ {ministry} России от {date} № {number}',
            edition=edition, url=source if number == 372 else raw_url,
            # Контрольная сумма воспроизводимого индекса и отдельно исходного файла.
            sha256=hashlib.sha256(data).hexdigest(),
            pdfUrl=raw_url, pdfSha256=hashlib.sha256(original).hexdigest(),
            consolidated=next(urls(number))[1].split('/federalnaia-')[0].rstrip('/') + '/',
            checked=CHECKED, points=len({x['point'] for x in rows}), fragments=len(rows),
            scope=SECTIONS if number in FOP else SCOPE,
            applies=('10 класс с 2027/28, 11 класс с 2028/29. Абзац 1 подпункта 4 пункта 43 '
                     'стандарта вступает в силу 01.09.2030 (п. 3 приказа).') if number == 414 else
                    '10–11 классы в 2026/27, 11 класс в 2027/28' if number == 413 else '2026/27',
        ))
    index[OUT / 'standards.json'] = serialize(manifest)
    return index


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    action = parser.add_mutually_exclusive_group(required=True)
    for flag in ['fetch', 'verify', 'write']:
        action.add_argument('--' + flag, action='store_true')
    args = parser.parse_args()
    if args.fetch:
        fetch()
        return
    for path, data in build().items():
        if args.write:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        elif not path.exists() or path.read_bytes() != data:
            raise SystemExit(f'Проверьте источник и редакцию: {path.name}')
        print(path.name, len(data))


if __name__ == '__main__':
    main()
