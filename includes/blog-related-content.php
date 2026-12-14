<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }

$preschoolProgram = 'https://www.severomorsk-edu.ru/img/all/2_fop_do.pdf';

return [
    'prezentaciya-dlya-detskogo-zanyatiya' => [
        'related' => ['solnyshko-i-dozhdik', 'kak-vybrat-kurs-povysheniya-kvalifikatsii-vospitatelyu'],
        'material' => 'volshebnaya-korobka-uchimsya-videt-svyazi',
        'course' => 'prostaya-nauka-formirovanie-elementarnyh-matematicheskih-i-estestvenno-nauchnyh-predstavleniy-u-doshkolnikov-v-usloviyah-doo',
        'catalog' => '/kursy/dou/vospitatel/',
    ],
    'kak-vybrat-kurs-povysheniya-kvalifikatsii-vospitatelyu' => [
        'related' => ['prezentaciya-dlya-detskogo-zanyatiya', 'solnyshko-i-dozhdik'],
        'files' => [
            ['href' => $preschoolProgram, 'label' => 'ФОП ДО, приказ № 1028 (PDF)'],
        ],
        'catalog' => '/kursy/dou/vospitatel/',
    ],
    'solnyshko-i-dozhdik' => [
        'related' => ['prezentaciya-dlya-detskogo-zanyatiya', 'detskie-schitalki'],
        'files' => [
            ['href' => $preschoolProgram . '#page=70', 'label' => 'ФОП ДО. Раздел о художественно-эстетическом развитии (PDF)'],
        ],
        'competition' => 'muzykalnaya-palitra-dou',
        'catalog' => '/kursy/dou/vospitatel/',
    ],
    'svoya-igra-matematika-3-klass' => [
        'related' => ['kak-sostavit-detskij-krossvord'],
        'files' => [
            ['href' => 'https://edsoo.ru/wp-content/uploads/2025/07/2025_noo_frp_matematika_1-4.pdf', 'label' => 'Федеральная рабочая программа по математике для 1–4 классов (PDF)'],
        ],
        'competition' => 'zanimatelnaya-matematika-metodiki-1-4-klass',
        'catalog' => '/kursy/nachalnaya-shkola/',
    ],
    'kak-sostavit-detskij-krossvord' => [
        'related' => ['svoya-igra-matematika-3-klass'],
        'material' => 'russkiy-alfavit-ili-azbuka-glasnye-i-soglasnye-bukvy',
        'competition' => 'russkiy-yazyk-nachalnaya-shkola',
        'catalog' => '/kursy/nachalnaya-shkola/',
    ],
    'roditelskoe-sobranie-v-nachalnoj-shkole' => [
        'related' => ['den-materi-v-shkole'],
        'files' => [
            [
                'href' => 'https://edu.tatar.ru/upload/storage/org6976/files/%D0%A4%D0%9E%D0%9F%20%D0%9D%D0%9E%D0%9E.pdf#page=3990',
                'label' => 'ФОП НОО. Взаимодействие с родителями (PDF, 20 МБ)',
            ],
        ],
        'course' => 'konsultirovanie-roditeley-s-ispolzovaniem-sovremennogo-formata-vzaimodeystviya',
        'catalog' => '/kursy/nachalnaya-shkola/',
    ],
];
