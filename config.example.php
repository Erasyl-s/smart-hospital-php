<?php
// Пример настроек. Скопируйте файл в config.local.php и впишите свои значения.
// config.local.php не попадает в git (см. .gitignore), поэтому пароль БД не утечёт в репозиторий.
return [
    'db' => [
        'host'    => '127.0.0.1',      // на InfinityFree: sqlXXX.infinityfree.com
        'port'    => 3306,
        'name'    => 'smart_hospital', // на InfinityFree: if0_XXXXXXX_smart_hospital
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    // true — локально (подробные ошибки), false — на хостинге (ошибки только в лог)
    'debug' => true,
    // Часовой пояс для расчёта слотов записи
    'timezone' => 'Asia/Almaty',
];
