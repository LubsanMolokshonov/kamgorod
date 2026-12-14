<?php
declare(strict_types=1);

/** Собственные обложки по рубрикам. Все координаты в пикселях итогового JPEG. */
final class NewsCover
{
    // Цвет контура, фон, акцент и короткое название для предпросмотра в соцсетях.
    private const THEMES = [
        'school' => [0x184383, 0xe9f3ff, 0x9ac4ff, ['Школьное', 'образование']],
        'preschool' => [0x883428, 0xfff0df, 0xffcb8e, ['Детский', 'сад']],
        'standards' => [0x453087, 0xf0edff, 0xc3b7ff, ['ФГОС и', 'документы']],
        'exams' => [0x07555d, 0xe1f6f7, 0x8ddfd7, ['ЕГЭ и ОГЭ']],
        'teachers' => [0x284683, 0xeaefff, 0xb7c9ff, ['Работа', 'педагога']],
        'vocational' => [0x652e77, 0xfaecff, 0xe6b8f5, ['СПО и', 'допобразование']],
        'opportunities' => [0x873519, 0xffefde, 0xffc7a6, ['Возможности', 'для педагогов']],
        'inclusion' => [0x124b48, 0xe0f6ee, 0x91decb, ['Инклюзивное', 'образование']],
    ];
    private const MONTHS = [1=>'января','февраля','марта','апреля','мая','июня',
        'июля','августа','сентября','октября','ноября','декабря'];
    private const GOLD = 0xffbf36;
    private const CORAL = 0xf36a51;
    private const SEA = 0x28b2a1;
    private const FONT = __DIR__ . '/../assets/fonts/Montserrat-Bold.ttf';

    private GdImage $im;

    public static function make(string $category, string $title, string $publishedAt, ?string $root = null): string
    {
        $root ??= dirname(__DIR__);
        $dir = $root . '/uploads/news';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Каталог обложек недоступен');
        }
        $hash = hash('sha256', "edition-3|$category|$title|$publishedAt");
        $file = '/uploads/news/' . substr($hash, 0, 32) . '.jpg';
        if (is_file($root . $file)) return $file;
        $card = (new self())->draw($category, $title, $publishedAt);
        $tmp = tempnam($dir, '.cover-');
        try {
            if (!$tmp || !imagejpeg($card, $tmp, 91) || !chmod($tmp, 0644) || !rename($tmp, $root . $file)) {
                throw new RuntimeException('Не удалось сохранить обложку');
            }
        } finally {
            if ($tmp && is_file($tmp)) unlink($tmp);
        }
        return $file;
    }

    private function draw(string $category, string $title, string $publishedAt): GdImage
    {
        if (!isset(self::THEMES[$category])) throw new InvalidArgumentException('Неизвестная рубрика новости.');
        [$ink, $paper, $accent, $lines] = self::THEMES[$category];
        // Более точная тема только при прямом упоминании в заголовке.
        if ($category === 'exams' && preg_match_all('~\b(?:ЕГЭ|ОГЭ)\b~u', $title, $matches)) {
            if (count(array_unique($matches[0])) === 1) $lines = [$matches[0][0]];
        }
        if ($category === 'teachers' && preg_match('~\bаттестаци~iu', $title)) $lines = ['Аттестация', 'педагогов'];
        if ($category === 'opportunities' && preg_match('~\bконкурс~iu', $title)) $lines = ['Конкурсы'];
        $date = News::date($publishedAt);
        $dateLabel = $date->format('j') . ' ' . self::MONTHS[(int)$date->format('n')] . ' ' . $date->format('Y')
            . '  ·  ' . $date->format('H:i') . ' мск';

        // Рисуем с двойным разрешением, затем уменьшаем для сглаживания краёв.
        $this->im = imagecreatetruecolor(2400, 1260);
        $this->rect(0, 0, 1200, 630, $paper);
        $this->circle(897, 316, 258, $accent);
        $this->poly([68, 67, 87, 73, 87, 101, 68, 95], $ink);
        $this->poly([91, 73, 110, 67, 110, 95, 91, 101], $ink);
        $this->text('ФГОС-практикум', 126, 96, 31, $ink);
        $size = 88;
        foreach ($lines as $line) {
            $bounds = imagettfbbox(1.5 * $size, 0, self::FONT, $line);
            if (!$bounds) throw new RuntimeException('Не удалось получить размер текста обложки');
            if ($bounds[2] > 1080) $size = (int)floor($size * 1080 / $bounds[2]);
        }
        $y = count($lines) === 2 ? 300 : 341;
        foreach ($lines as $line) {
            $this->text($line, 62, $y, $size, $ink);
            $y += (int)($size * 1.15);
        }
        $this->rect(68, 511, 60, 6, $ink, 3);
        $this->text($dateLabel, 66, 565, 31, $ink);
        $this->spark(684, 159, 24, $ink);
        $this->spark(1124, 480, 28, $ink);
        $this->spark(1090, 112, 16, $ink);

        switch ($category) {
            case 'school':
                // Школьная доска и мел.
                $this->rect(697, 181, 400, 262, $ink, 18);
                $this->rect(709, 193, 376, 234, 0x136660, 9);
                $this->text('А Б В', 747, 281, 59, 0xffffff);
                $this->text('2 + 3 = 5', 747, 369, 53, 0xffecad);
                $this->rect(681, 431, 432, 19, self::GOLD, 8);
                $this->rect(986, 420, 62, 11, 0xffffff, 5);
                $this->book(786, 450, 222, self::CORAL, $ink);
                $this->book(765, 484, 259, $ink, $ink);
                break;
            case 'preschool':
                // Конструктор с буквами и цветными фигурами.
                $this->poly([705, 255, 835, 120, 965, 255], self::CORAL);
                $this->rect(724, 260, 222, 113, 0xfffaf4, 10);
                $this->circle(835, 317, 35, self::SEA);
                $this->rect(724, 378, 109, 109, $ink, 10);
                $this->text('А', 751, 454, 65, 0xffffff);
                $this->rect(837, 378, 109, 109, self::GOLD, 10);
                $this->text('Б', 869, 454, 65, $ink);
                $this->circle(1012, 302, 65, self::SEA);
                $this->rect(953, 372, 118, 115, self::CORAL, 10);
                $this->rect(694, 487, 409, 10, $ink, 5);
                break;
            case 'standards':
                // Папка с документами и закладкой.
                $this->rect(723, 184, 329, 309, $ink, 18);
                $this->rect(723, 153, 135, 80, $ink, 18);
                $this->rect(769, 125, 247, 301, 0xffffff, 10);
                $this->poly([946, 125, 981, 125, 981, 201, 964, 186, 946, 201], self::CORAL);
                $this->text('§', 791, 219, 68, $ink);
                for ($i = 0; $i < 3; $i++) $this->rect(792, 240 + 26 * $i, 197 - 28 * $i, 9, $accent, 4);
                $this->poly([722, 487, 759, 326, 1094, 326, 1050, 494, 732, 494], self::GOLD);
                $this->rect(810, 379, 195, 59, 0xffffff, 8);
                $this->text('ФГОС', 846, 422, 36, $ink);
                break;
            case 'exams':
                // Бланк ответов.
                $this->rect(754, 147, 271, 364, $ink, 17);
                $this->rect(741, 134, 271, 364, 0xffffff, 17);
                $this->rect(814, 110, 125, 50, $ink, 10);
                $this->rect(849, 128, 55, 10, $accent, 5);
                for ($i = 0; $i < 3; $i++) {
                    $yy = 214 + 80 * $i;
                    $this->rect(778, $yy, 41, 41, $ink, 5);
                    $this->rect(782, $yy + 4, 33, 33, 0xffffff, 3);
                    if ($i < 2) {
                        $this->poly([779,$yy+15,787,$yy+8,800,$yy+21,827,$yy-8,834,$yy,800,$yy+35], self::SEA);
                    }
                    $this->rect(847, $yy + 4, 127 - $i * 12, 12, $ink, 6);
                    $this->rect(847, $yy + 26, 91 - $i * 8, 8, $accent, 4);
                }
                $this->pencil(1052, 247, $ink);
                break;
            case 'teachers':
                // Стопка книг и стакан с карандашами.
                $this->book(732, 463, 343, $ink, $ink);
                $this->book(759, 428, 296, self::CORAL, $ink);
                $this->book(724, 393, 335, self::SEA, $ink);
                $this->poly([837, 347, 763, 167, 793, 154, 864, 334], self::GOLD);
                $this->rect(859, 115, 32, 222, $ink, 8);
                $this->poly([909, 337, 956, 148, 986, 155, 939, 344], self::CORAL);
                $this->circle(987, 309, 59, $ink);
                $this->circle(987, 309, 38, $accent);
                $this->rect(783, 231, 210, 162, $ink, 29);
                $this->rect(783, 231, 210, 22, $ink);
                $this->spark(889, 310, 45, 0xffffff);
                break;
            case 'vocational':
                // Чертёжный угольник и шестерёнка.
                $this->poly([714, 153, 714, 485, 1062, 485], self::GOLD);
                $this->poly([778, 302, 778, 429, 910, 429], $accent);
                for ($i = 0; $i < 8; $i++) $this->rect(714, 259 + 26 * $i, $i % 2 ? 21 : 29, 5, $ink);
                for ($i = 0; $i < 8; $i++) {
                    $points = [];
                    foreach ([[96,-25],[132,-21],[132,21],[96,25]] as [$x,$y]) {
                        $a = $i * M_PI / 4;
                        $points[] = (int)round(965 + $x * cos($a) - $y * sin($a));
                        $points[] = (int)round(249 + $x * sin($a) + $y * cos($a));
                    }
                    $this->poly($points, $ink);
                }
                $this->circle(965, 249, 102, $ink);
                $this->circle(965, 249, 58, 0xffffff);
                $this->circle(965, 249, 37, $accent);
                break;
            case 'opportunities':
                // Наградной кубок.
                foreach ([777,1017] as $x) {
                    $this->circle($x, 255, 80, $ink);
                    $this->circle($x, 255, 59, $accent);
                }
                $this->rect(866, 332, 62, 125, 0xf79826);
                $this->circle(897, 269, 126, self::GOLD);
                $this->rect(771, 156, 252, 119, self::GOLD);
                $this->rect(751, 139, 292, 28, $ink, 13);
                $this->poly([897,200,918,248,970,254,930,291,941,342,897,316,852,342,864,291,824,254,876,248], 0xffffff);
                $this->rect(802, 437, 190, 39, self::GOLD, 12);
                $this->rect(767, 463, 260, 39, $ink, 10);
                break;
            case 'inclusion':
                // Диалог и поддержка.
                $this->rect(700, 142, 288, 187, $ink, 59);
                $this->poly([751, 302, 751, 380, 838, 302], $ink);
                foreach ([774, 843, 912] as $x) $this->circle($x, 227, 18, 0xffffff);
                $this->rect(819, 275, 278, 179, 0xffffff, 57);
                $this->poly([969, 432, 1052, 505, 1052, 432], 0xffffff);
                $this->circle(930, 349, 34, self::CORAL);
                $this->circle(985, 349, 34, self::CORAL);
                $this->poly([905, 372, 958, 422, 1010, 372, 958, 340], self::CORAL);
                break;
        }
        return imagescale($this->im, 1200, 630, IMG_BILINEAR_FIXED);
    }

    private function book(int $x, int $y, int $width, int $cover, int $edge): void
    {
        $this->rect($x, $y, $width, 35, $cover, 8);
        $this->rect($x + 25, $y + 6, $width - 25, 23, 0xffffff, 3);
        $this->rect($x + 7, $y + 6, 6, 23, $edge, 3);
    }

    private function pencil(int $x, int $y, int $ink): void
    {
        $this->poly([$x,$y,$x+48,$y+16,$x-40,$y+257,$x-87,$y+241], self::GOLD);
        $this->poly([$x+32,$y+11,$x+48,$y+16,$x-40,$y+257,$x-56,$y+252], 0xf08a28);
        $this->poly([$x-87,$y+241,$x-40,$y+257,$x-85,$y+298], 0xffdab1);
        $this->poly([$x-85,$y+298,$x-86,$y+275,$x-68,$y+282], $ink);
        $this->poly([$x,$y,$x+48,$y+16,$x+59,$y-13,$x+11,$y-29], $ink);
    }

    private function spark(int $x, int $y, int $r, int $color): void
    {
        $d = intdiv($r, 4);
        $this->poly([$x,$y-$r,$x+$d,$y-$d,$x+$r,$y,$x+$d,$y+$d,$x,$y+$r,$x-$d,$y+$d,$x-$r,$y,$x-$d,$y-$d], $color);
    }

    private function rect(int $x, int $y, int $w, int $h, int $color, int $r = 0): void
    {
        imagefilledrectangle($this->im, $x*2, ($y+$r)*2, ($x+$w)*2, ($y+$h-$r)*2, $color);
        if (!$r) return;
        imagefilledrectangle($this->im, ($x+$r)*2, $y*2, ($x+$w-$r)*2, ($y+$h)*2, $color);
        foreach ([$x+$r,$x+$w-$r] as $cx) {
            foreach ([$y+$r,$y+$h-$r] as $cy) $this->circle($cx, $cy, $r, $color);
        }
    }

    private function circle(int $x, int $y, int $r, int $color): void
    {
        imagefilledellipse($this->im, $x*2, $y*2, $r*4, $r*4, $color);
    }

    private function poly(array $points, int $color): void
    {
        imagefilledpolygon($this->im, array_map(static fn(int $n): int => $n*2, $points), $color);
    }

    private function text(string $text, int $x, int $y, int $size, int $color): void
    {
        if (!imagettftext($this->im, $size * 1.5, 0, $x*2, $y*2, $color, self::FONT, $text)) {
            throw new RuntimeException('Не удалось нарисовать текст обложки');
        }
    }
}
