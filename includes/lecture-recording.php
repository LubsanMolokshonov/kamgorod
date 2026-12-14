<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

/** Доступность по данным карточки. Проверку самого видео выполняем до сохранения нового адреса. */
function lectureRecordingAvailable(array $webinar): bool
{
    $url = trim((string)($webinar['video_url'] ?? ''));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true)) {
        return false;
    }

    // 14.12.2026 сокращатель заблокировал переход на запись о критериальном оценивании.
    // После замены ссылки в карточке доступ вернётся без изменения кода.
    return !(strtolower(parse_url($url, PHP_URL_HOST) ?? '') === 'clck.ru'
        && trim(parse_url($url, PHP_URL_PATH) ?? '', '/') === '3Tm8iG');
}

/** Для записей отделяем программу от анонса прямого эфира. Исходные данные в админке сохраняются. */
function lecturePublicCopy(array $webinar): array
{
    if (($webinar['status'] ?? '') !== 'videolecture') return $webinar;

    $summary = (string)($webinar['short_description'] ?? '');
    $webinar['short_description'] = preg_replace(
        ['~^(?:Бесплатный )?[Вв]ебинар (?=о |для )~u', '~^На вебинаре рассмотрим ~u'],
        ['Видеолекция ', 'В видеолекции рассматриваем '],
        $summary
    );
    if (($webinar['slug'] ?? '') !== 'kriterialnoe-ocenivanie-7-instrumentov') return $webinar;

    // Только версия из миграции 101. После редактуры текст соответствующего поля берём из карточки.
    if (hash('sha256', $summary) === 'b9af5f857b20948526e9ed5acab55de6ad91edb5a611fe440e0c74a2944e1c96') {
        $webinar['short_description'] = 'Как объяснить ученику отметку, составить рубрикатор и обсудить критерии с родителями. В программе семь инструментов для урока.';
    }
    $description = preg_replace('~\s+~u', ' ', $webinar['description'] ?? '');
    if (hash('sha256', $description) === '9e688e51669ad82346159a84e9069081213377631af40e960f16b1c46c8e3d42') {
        preg_match_all('~<ul>.*?</ul>~u', $description, $lists);
        [$program, $audience] = $lists[0];
        $webinar['description'] = '<h3>Семь инструментов критериального оценивания</h3>'
            . str_replace('как за 30 секунд объяснить', 'как объяснить', $program)
            . '<h3>Для кого эта видеолекция</h3>' . $audience
            . '<h3>Задание от редакции</h3><p>Выберите одно задание из своего урока. По каким признакам ученик до сдачи работы сможет понять, что выполнил его полностью? Сформулируйте два таких критерия и обсудите их с классом.</p>';
    }
    return $webinar;
}
