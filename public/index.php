<?php
// Фронт-контроллер: сюда приходят все запросы /api/... (см. .htaccess).
// Находит обработчик по методу и пути и отправляет его результат как JSON.

declare(strict_types=1);

// Код приложения лежит вне папки сайта (../src), чтобы его нельзя было открыть по URL.
// Если на хостинге файлы пришлось положить внутрь сайта — ищем их в папке app/ (она закрыта .htaccess).
$appRoot = is_dir(__DIR__ . '/../src') ? __DIR__ . '/..' : __DIR__ . '/app';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Корень сайта — на страницу входа
if ($path === '/' || $path === '/index.php') {
    header('Location: /login.html');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff'); // браузер не пытается «угадать» тип ответа
header('Cache-Control: no-store');         // ответы API (личные данные) не кэшируются

try {
    require $appRoot . '/src/bootstrap.php';

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    // Все изменяющие запросы (POST, PATCH, DELETE) должны прислать CSRF-токен
    if ($method !== 'GET') {
        check_csrf();
    }

    $router = new Router();
    auth_routes($router);
    doctors_routes($router);
    appointments_routes($router);
    patients_routes($router);
    records_routes($router);
    departments_routes($router);
    stats_routes($router);

    send_json($router->dispatch($method, $path), http_response_code() ?: 200);
} catch (HttpError $e) {
    // Ожидаемая ошибка — понятное сообщение пользователю
    $response = ['error' => $e->getMessage()];
    if ($e->details) {
        $response['details'] = $e->details;
    }
    if ($e->errorCode) {
        $response['code'] = $e->errorCode;
    }
    send_json($response, $e->status);
} catch (Throwable $e) {
    // Неожиданная ошибка (сбой БД, ошибка в коде): подробности — только в лог сервера
    error_log('[smart-hospital] ' . $e);
    $response = ['error' => 'Внутренняя ошибка сервера. Попробуйте позже.'];
    // В режиме разработки показываем причину, чтобы было проще искать ошибку
    $debug = false;
    try {
        $debug = function_exists('config') && (config()['debug'] ?? false);
    } catch (Throwable) {
        // нет config.local.php — считаем, что режим разработки выключен
    }
    if ($debug) {
        $response['debug'] = $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    send_json($response, 500);
}
