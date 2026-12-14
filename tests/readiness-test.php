<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/public-brand.php';
require_once __DIR__ . '/../includes/document-terms.php';
require_once __DIR__ . '/../includes/material-terms.php';

$count = 0;
$test = static function (bool $ok, string $reason) use (&$count): void {
    if (!$ok) throw new RuntimeException($reason);
    ++$count;
};
foreach (['Педагогический портал', 'ФГОС.ПРО', 'ФГОС-Практикум', 'Каменный город', PUBLIC_SITE_NAME] as $alias) {
    $test(portalTitle('Обучение | ' . $alias . ' — ' . PUBLIC_SITE_NAME) === 'Обучение | ФГОС-практикум', 'Повтор бренда');
}
$test(portalTitle('Каменный город в поэзии') === 'Каменный город в поэзии', 'Изменилось название работы');
$test(portalPublicationByline(['source'=>'blog', 'author_name'=>'Редакция журнала']) === 'Редакция ФГОС-практикума', 'Подпись блога');
$test(portalPublicationByline(['source'=>'upload', 'author_name'=>'Редакция школы']) === 'Редакция школы', 'Подменён автор');
$graph = portalSchemaBrand(['@graph'=>[
    ['@type'=>'WebSite', 'name'=>'Педагогический портал'],
    ['@type'=>'Organization', 'name'=>'Организация партнёра'],
]])['@graph'];
$test(array_column($graph, 'name') === [PUBLIC_SITE_NAME, 'Организация партнёра'], 'Разметка организаций');
foreach ([[false,false,'Свидетельство — 499 ₽'], [false,true,'Свидетельство — по подписке'],
    [true,false,'Свидетельство входит в вашу подписку'], [true,true,'Свидетельство входит в вашу подписку']] as [$covered,$only,$expected]) {
    $text = publicationTerms(documentOfferLabel(499, $covered, $only));
    $test(str_contains($text, $expected) && str_contains($text, 'бесплатно') && str_contains($text, 'по желанию'), 'Условия свидетельства');
    $test(str_contains($text, '₽') === (!$only && !$covered), 'Разовая оплата при подписке');
}
$test(!str_contains(materialCostLabel(25, true), '25'), 'Списание на безлимите');
$test(str_contains(materialCostLabel(25, false), '25'), 'Цена в токенах');
$test(str_contains(materialAdaptationTerms(35, true), 'без списания'), 'Адаптация на безлимите');

$log = file_get_contents(__DIR__ . '/../editorial/print/proverbs-20261214.md');
foreach (['trude', 'vremenah-goda'] as $slug) {
    foreach (['docx'=>'PK', 'pdf'=>'%PDF-'] as $ext=>$signature) {
        $base = "poslovicy-o-$slug.$ext";
        $file = __DIR__ . '/../assets/docs/' . $base;
        $test(is_file($file) && file_get_contents($file, false, null, 0, strlen($signature)) === $signature, 'Формат ' . $base);
        $test(str_contains($log, hash_file('sha256', $file) . '  ' . $base), 'Нужна повторная сверка ' . $base);
    }
}
echo "Пройдено проверок общих шаблонов и файлов — $count.\n";
