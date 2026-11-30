<?php
// Загрузка настроек приложения из config.local.php (лежит в корне проекта, не в git).

function config(): array
{
    // static — файл читается один раз за запрос, дальше берётся сохранённый массив
    static $config = null;
    if ($config === null) {
        $path = __DIR__ . '/../config.local.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit('Не найден config.local.php — скопируйте config.example.php и заполните настройки.');
        }
        $config = require $path;
    }
    return $config;
}
