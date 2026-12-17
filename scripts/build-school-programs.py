#!/usr/bin/env python3
"""Индекс предметных ФРП на 2026/27. Python 3.9+, Poppler. Запуск из корня:

  python3 scripts/build-school-programs.py --download --verify
  python3 scripts/build-school-programs.py --write

Реестр программ с SHA256 фиксирует выбранные редакции, сверенные с каталогом
https://edsoo.ru/rabochie-programmy/ и полными ФОП. При обновлении проверить
распределение по годам, включая ввод ДНКР и переходные программы обществознания.
Содержимое 5–7 классов в одной обложке не означает одновременного введения.
"""
import argparse
from bisect import bisect_right
import hashlib
import json
import re
import subprocess
from collections import defaultdict
from pathlib import Path


LIB = Path(__file__).resolve().parents[1] / 'editorial/source-library'
RAW = LIB / 'raw/school-programs'
OUT = LIB / 'school'
# Страницы PDF, на которых начинается содержание курса. Заголовки курса в ФРП
# математики повторяются до и после таблиц, у разных уровней разные границы.
MATH = {
    'ooo-matematika-base': {14: 'Математика', 41: 'Алгебра', 70: 'Геометрия', 92: 'Вероятность и статистика'},
    'ooo-matematika-advanced': {14: 'Алгебра', 56: 'Геометрия', 83: 'Вероятность и статистика'},
    'soo-matematika-base': {15: 'Алгебра и начала анализа', 32: 'Геометрия', 57: 'Вероятность и статистика'},
    'soo-matematika-advanced': {15: 'Алгебра и начала анализа', 40: 'Геометрия', 71: 'Вероятность и статистика'},
}
# В сводных ФОП до 5700 страниц. Открываем только нужный диапазон, затем
# проверяем номера пунктов в тексте. Физические страницы PDF считаются от 1.
FOP = {
    'https://fgosreestr.edsoo.ru/api/files/foop/33': ('foop-33', {
        '136': (3507, 3550), '137': (3626, 3670), '138': (3745, 3790),
        '139': (3867, 3920), '140': (4014, 4080), '162(1)': (5358, 5387),
    }),
    # 6–9 классы переходят на изменения приказа № 576 с 01.09.2027.
    # Архивная редакция № 370 в библиотеке Томского областного ИПКРО.
    'https://toipkro.ru/content/editor/4.%20CRPM/FGOS/FOP-OOO-dejstv-s-1-09-26.pdf': ('foop-33-25', {
        '139': (3751, 3898), '140': (3899, 4016),
    }),
    'https://fgosreestr.edsoo.ru/api/files/foop/34': ('foop-34', {
        '100': (1759, 1794), '101': (1832, 1872), '102': (1890, 1926),
        '103': (1966, 2006), '104': (2026, 2093), '105': (2153, 2226),
        '123': (2957, 2970), '127(1)': (3360, 3392),
    }),
}


def restore_formulas(name, page, text):
    """Линейная запись формул, сверенных с изображением страниц именно этих PDF.

    Poppler выносит числитель и знаменатель отдельными строками, пропускает
    знак корня и теряет положение показателя степени и значков векторов.
    """
    if name == 'ooo-matematika-base' and page in (43, 44, 47, 48):
        if text in ('𝑘', '𝑥'):
            return ''
        text = text.translate(str.maketrans('𝑥𝑦𝑘𝑎𝑏𝑐', 'xykabc'))
        text = re.sub(r'y\s*=\s*(?=,)', 'y = k/x', text)
        text = re.sub(r'x ?2\s*', 'x²', text).replace('x²+', 'x² +')
        text = re.sub(r'x ?3\s*,', 'x³,', text)
    if name == 'ooo-matematika-advanced' and page in (16, 17):
        if text in ('k', 'x'):
            return ''
        if text.startswith('Функции y = ax2'):
            return 'Функции y = ax², y = x² + b, y = x³, y = |x|, y = √x, y = k/x и их свойства. Кусочно-'
        text = text.replace('ax2', 'ax²').replace('m)2', 'm)²').replace('y = xn', 'y = xⁿ')
    if name == 'soo-fizika-advanced' and page == 22:
        if text.startswith('Взаимная ориентация векторов'):
            return 'Взаимная ориентация векторов E⃗, B⃗, v⃗ в электромагнитной волне.'
        if text.startswith('𝐸,'):
            return ''
    if name == 'soo-himiya-advanced' and page in (8, 9):
        text = text.replace('sp3-', 'sp³-').replace('sp2-', 'sp²-')
    return text


def raw_lines(program, download):
    url = program['url']
    first, options = 1, []
    filename = program['id']
    if url in FOP:
        filename, ranges = FOP[url]
        first, last = ranges[program['section']]
        options = ['-f', str(first), '-l', str(last)]
    pdf = RAW / (filename + '.pdf')
    if download and not pdf.is_file():
        RAW.mkdir(exist_ok=True, parents=True)
        if url not in FOP and not url.startswith('https://edsoo.ru/wp-content/uploads/'):
            raise ValueError('Неизвестный адрес источника')
        subprocess.run(['curl', '-fsSL', '--max-time', '120', '--retry', '2',
                        program['url'], '-o', str(pdf)], check=True)
    if hashlib.sha256(pdf.read_bytes()).hexdigest() != program['sha256']:
        raise ValueError(f'Источник изменился, нужна повторная сверка: {pdf}')
    data = subprocess.check_output(['pdftotext', '-layout', *options, str(pdf), '-']).decode()
    for page, block in enumerate(data.split('\f'), first):
        if page < 4:
            continue
        for line in block.splitlines():
            text = ' '.join(line.split()).replace('\xad ', '-').replace('\xad', '-').replace('\x02', '-')
            text = restore_formulas(program['id'], page, text)
            if not text or text.isdigit() or text.startswith('Федеральная рабочая программа |'):
                continue
            if url in FOP and text.startswith(('Приказ Минпросвещения России от 18.05.2023',
                    'Документ предоставлен', '(ред. от', 'Дата сохранения:', '"Об утверждении федеральной',
                    'КонсультантПлюс', 'надежная правовая поддержка', '(пп. ', '(в ред. Приказа')):
                continue
            if re.fullmatch(r'(?:\d+–\d+ классы ?)?(?:\((?:базовый|углубленный) уровень\))?', text):
                continue
            yield page, text


def excerpt_chunks(lines):
    """Фрагменты без пересказа, страница начала даже при переходе через лист."""
    pages, offsets, pieces, length = [], [], [], 0
    for page, text in lines:
        if pieces and not pieces[-1].endswith('-'):
            pieces.append(' ')
            length += 1
        if not pages or pages[-1] != page:
            pages.append(page)
            offsets.append(length)
        pieces.append(text)
        length += len(text)
    full = ''.join(pieces)
    start = 0
    while start < length:
        end = length
        if length - start > 560:
            # Не отрываем от текста номера пунктов, инициалы, короткий остаток.
            limit = min(start + 510, length - 100)
            body = full[start:limit+1]
            stops = list(re.finditer(r'(?:[;!?]|(?<!\b[А-ЯЁA-Zа-яё])(?<!\d)\.)(?= )', body))
            if not stops or stops[-1].end() < 150:
                stops = list(re.finditer(r'[:,](?= )', body))
            end = start + stops[-1].end() if stops and stops[-1].end() >= 150 else full.rfind(' ', start, limit)
            if end <= start:
                raise ValueError(f'Неразрывная строка в тексте на позиции {start}')
        yield pages[bisect_right(offsets, start)-1], full[start:end]
        start = end + 1


def courses(program, lines):
    name = program['id']
    math = MATH.get(name, {})
    music = program['subject'] == 'muzyka'
    tech = name == 'ooo-trud-base'
    modules = {}
    kind = course = ''
    grade = 0
    units = defaultdict(list)

    for i, (page, text) in enumerate(lines):
        if text.startswith(('ТЕМАТИЧЕСКОЕ ПЛАНИРОВАНИЕ', 'ПОУРОЧНОЕ ПЛАНИРОВАНИЕ',
                            'ПРИМЕРНОЕ РАСПРЕДЕЛЕНИЕ', 'ФИЗИЧЕСКАЯ КУЛЬТУРА. МОДУЛИ')):
            if not math:
                break
            kind = ''
        if text.startswith('ПЛАНИРУЕМЫЕ РЕЗУЛЬТАТЫ'):
            kind = ''
        if text.startswith(('ВАРИАТИВНЫЙ МОДУЛЬ «БАЗОВАЯ ФИЗИЧЕСКАЯ ПОДГОТОВКА', 'ВАРИАТИВНЫЕ МОДУЛИ')) and not music:
            kind = ''
        if text.startswith('СОДЕРЖАНИЕ ОБУЧЕНИЯ'):
            kind = 'content'
            grade = 4 if program['subject'] == 'orkse' else 0
            course = math[page] if math else ''
            continue
        if text.startswith('ПРЕДМЕТНЫЕ РЕЗУЛЬТАТЫ'):
            kind = 'result'
            grade = 0
            if not math:
                course = ''
            continue
        if not kind:
            continue
        if music:
            # Программа задаёт результаты по модулям, а не для конца каждого класса.
            m = re.match(r'(?:Модуль|К концу изучения модуля) № (\d+)', text)
            if m:
                grade = int(m[1])
                if kind == 'content':
                    modules[grade] = text.rstrip('.')
                course = f'{modules[grade]} · общая программа ступени'
        elif tech and text.startswith(('Модуль «', 'Предметные результаты освоения содержания модуля')):
            grade = 0
            course = re.search('«([^»]+)»', text + ' ' + lines[i+1][1] + ' ' + lines[i+2][1])[1]
        elif name == 'soo-himiya-advanced' and text.startswith(('ОРГАНИЧЕСКАЯ ХИМИЯ',
                 'ОБЩАЯ И НЕОРГАНИЧЕСКАЯ ХИМИЯ', 'Предметные результаты освоения курса «')):
            grade = 11 if 'неорганическая' in text.lower() else 10
        elif kind == 'content':
            m = re.fullmatch(r'(\d+) (?:КЛАСС|класс)[.0-9]?', text)
            if m:
                grade = int(m[1])
                continue
        elif text.startswith(('К концу ', 'Предметные результаты ', 'В процессе изучения курса ')):
            full = text
            if 'класс' not in text and not text.endswith('.'):
                full += ' ' + lines[i+1][1]
            m = re.search(r'\b(\d+) класс[еа]?\b', full)
            if m:
                grade = int(m[1])

        if name in ('noo-izo-base', 'noo-orkse-base'):
            if text.startswith('Модуль «'):
                course = text.rstrip(':')
            elif text.startswith('К концу обучения в'):
                # Вводная фраза перед перечнем модулей следующего класса.
                course = ''
            if not course:
                continue
        if program['subject'] == 'istoriya' and kind == 'content':
            for title in ('Всеобщая история', 'История России', 'История Древнего мира',
                          'История нашего края', 'Обобщающее повторение'):
                if text.startswith(title.upper()):
                    course = title
                    break
        if grade:
            units[grade, kind, course].append((page, text))
    return units


def fop_parts(program, lines):
    """Границы глав полных ФОП, если отдельной актуальной ФРП нет на ЕДСОО."""
    section = program['section']
    stage = program['stage']
    title = 'ФОП ООО' if stage == 'ooo' else 'ФОП СОО'
    positions, parts = {}, {}
    for i, (_, text) in enumerate(lines):
        point = re.match(r'^(\d+(?:\(1\))?(?:\.\d+)*)\. ', text)
        if point:
            positions.setdefault(point[1], i)
        # Французский углублённый, у результатов двух классов общий номер.
        if section == '101' and text.startswith('Предметные результаты изучения иностранного (французского) языка (углубленный'):
            positions['101.8.6-11'] = i

    def add(grade, kind, start, end, shared=''):
        key = section + '.' + start
        begin = positions[key]
        stop = positions[section + '.' + end if end else '141']
        excerpt = lines[begin:stop]
        if not excerpt or (not shared and f'{grade} класс' not in ' '.join(t for _, t in excerpt[:5])):
            raise ValueError(f'Проверить привязку п. {key} к {grade} классу')
        label = f"{title}, п. {key.split('-')[0]}{shared}"
        parts[grade, kind, label] = excerpt

    for grade in program['grades']:
        if program['subject'] == 'obzr':
            # В ФОП нет распределения этих разделов по годам. Индексируем
            # курс безопасности жизнедеятельности и его результаты по ступени.
            span = '8–9' if stage == 'ooo' else '10–11'
            shared = f' · общий раздел для {span} классов'
            add(grade, 'content', '3.2', '4', shared)
            add(grade, 'result', '4.5.3.2', '5', shared)
        elif section == '123':
            add(grade, 'content', '4', '5')
            add(grade, 'result', '5.5', '6')
        elif stage == 'ooo':
            add(grade, 'content', str(grade-2), str(grade-1))
            stop = f'8.4.{grade-3}' if grade < 9 else ('9' if section == '139' else None)
            add(grade, 'result', f'8.4.{grade-4}', stop)
        else:
            add(grade, 'content', str(grade-4), str(grade-3))
            limits = {'100': ('8.6.1', '8.6.2'), '101': ('8.6', '8.6-11'),
                      '105': ('8.5.9', '8.5.10')}.get(section, ('8.7', '8.8'))
            add(grade, 'result', limits[grade-10], limits[1] if grade == 10 else '9')
    return parts


def build(program, lines):
    parts = fop_parts(program, lines) if 'section' in program else courses(program, lines)
    index = []
    for grade in program['grades']:
        for kind, label in [('content', 'Содержание обучения'), ('result', 'Предметные результаты')]:
            before = len(index)
            for (g, k, course), excerpt in parts.items():
                if kind != k:
                    continue
                if program['subject'] == 'muzyka':
                    # Проверяем присутствие модуля в тематическом планировании года.
                    actual = 0
                    for _, text in lines:
                        if re.fullmatch(r'\d+ КЛАСС', text):
                            actual = int(text.split()[0])
                        if actual == grade and re.match(rf'Модуль (?:№\s*)?{g}\b', text):
                            break
                    else:
                        continue
                elif grade != g:
                    continue
                point = f'{course} · {label}' if course else label
                for page, text in excerpt_chunks(excerpt):
                    index.append(dict(grade=grade, kind=kind, point=point, page=page, text=text))
            if len(index) == before:
                raise ValueError(f"Нет раздела «{label}», {grade} класс")
    return index


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--download', action='store_true', help='Получить недостающие PDF из ЕДСОО')
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--write', action='store_true', help='Собрать файлы индекса')
    mode.add_argument('--verify', action='store_true', help='Сверить файлы индекса с PDF')
    args = parser.parse_args()
    programs = json.loads((OUT/'programs.json').read_text())
    total = 0
    problems = []
    for program in programs:
        try:
            rows = build(program, list(raw_lines(program, args.download)))
            total += len(rows)
            out = OUT/'subjects'/(program['id'] + '.json')
            if args.verify:
                if json.loads(out.read_text()) != rows:
                    raise ValueError('Индекс отличается от результата сборки')
            else:
                out.parent.mkdir(exist_ok=True)
                out.write_text(json.dumps(rows, ensure_ascii=False, indent=2)+'\n')
        except Exception as err:
            problems.append(f"{program['id']}: {err}")
    if problems:
        raise SystemExit('\n'.join(problems))
    print(f'ФРП: {len(programs)} программ, {total} фрагментов.')


if __name__ == '__main__':
    main()
