#!/usr/bin/env python3
"""Оглавления программ родных и государственных языков и литературы, 2026/27.

python3 scripts/build-school-programs-languages.py --download --verify
python3 scripts/build-school-programs-languages.py --write

Для воспроизведения нужны только три оглавления ФОП. У вариантов с одинаковым
названием разные пункты и разные ссылки. В самих программах распределение
по годам и условия преподавания зависят от варианта, здесь указана ступень.
"""
import argparse
from html.parser import HTMLParser
import json
from pathlib import Path
import re
import subprocess


LIB = Path(__file__).resolve().parents[1] / 'editorial/source-library'
RAW = LIB / 'raw/school-programs'
OUTPUT = LIB / 'school/languages.json'
# Номер приказа, адрес ФОП, первый пункт языков, литературы, иностранного языка.
CHAPTERS = {
    'noo': (372, 'nachalnogo', 22, 99, 157),
    'ooo': (370, 'osnovnogo', 21, 86, 136),
    'soo': (371, 'srednego', 22, 63, 96),
}


class Directory(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []
        self.href = None

    def handle_starttag(self, tag, attrs):
        if tag == 'a':
            self.href = dict(attrs).get('href')
            self.label = []

    def handle_data(self, data):
        if self.href:
            self.label.append(data)

    def handle_endtag(self, tag):
        if tag == 'a' and self.href:
            self.links.append((self.href, ' '.join(''.join(self.label).split())))
            self.href = None


def directory(stage, download):
    order, slug, first, literature, end = CHAPTERS[stage]
    root = (f'/law/prikaz-minprosveshcheniia-rossii-ot-18052023-n-{order}/'
            f'federalnaia-obrazovatelnaia-programma-{slug}-obshchego/')
    path = RAW / f'{order}-i.html'
    if download and not path.exists():
        RAW.mkdir(exist_ok=True, parents=True)
        subprocess.run(['curl', '-fsSL', '--max-time', '60', '--retry', '2',
                        'https://sudact.ru' + root + 'i/', '-o', str(path)], check=True)
    text = path.read_text(encoding='utf-8')
    if 'ред. от 19.08.2026' not in text:
        raise ValueError(f'Проверить редакцию приказа № {order}')
    parser = Directory()
    parser.feed(text)
    parsed = {}
    for href, title in parser.links:
        if not re.fullmatch(re.escape(root) + r'iii/[0-9a-z_-]+/', href):
            continue
        point = re.match(r'^((\d+)(?:\(\d+\))?)\.? ', title)
        if not point or not first <= int(point[2]) < end:
            continue
        if point[1] in parsed:
            raise ValueError(f'Повтор пункта {title}')
        parsed[point[1]] = href
        if 'утратил силу' in title.lower():
            continue
        # В оглавлениях иногда не закрыты кавычки и скобка в названии
        # государственного марийского языка. Сохраняем номер и адрес без правок.
        name = re.split(r'учебному предмету |учебного предмета ', title)[-1].replace('"', '').rstrip('.')
        name = re.sub(r'(марийский \([^)]+\)) язык', r'\1) язык', name)
        kind = 'literature' if int(point[2]) >= literature else 'language'
        if not name.startswith(('Родная', 'Литературное') if kind == 'literature' else ('Родной', 'Государственный')):
            raise ValueError(f'Проверить название {title}')
        yield dict(stage=stage, kind=kind, point=point[1], name=name, url='https://sudact.ru' + href)
    missing = set(map(str, range(first, end))) - parsed.keys()
    if missing:
        raise ValueError(f'Не найдены пункты ФОП {order}: {missing}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--download', action='store_true', help='Получить недостающие оглавления')
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--write', action='store_true', help='Записать каталог')
    mode.add_argument('--verify', action='store_true', help='Сверить каталог с оглавлениями')
    args = parser.parse_args()
    entries = [item for stage in CHAPTERS for item in directory(stage, args.download)]
    if args.write:
        OUTPUT.parent.mkdir(parents=True, exist_ok=True)
        OUTPUT.write_text(json.dumps(entries, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    elif json.loads(OUTPUT.read_text(encoding='utf-8')) != entries:
        raise SystemExit('Оглавления не совпадают с каталогом')
    print(f'Родные и государственные языки, чтение и литература: {len(entries)} ссылок.')


if __name__ == '__main__':
    main()
