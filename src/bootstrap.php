<?php
// Подготовка приложения: подключение файлов, настройки PHP, обработка ошибок, сессия.
// Подключается из public/index.php в начале каждого запроса к API.

declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/db.php';
require __DIR__ . '/router.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/validate.php';
require __DIR__ . '/modules/auth.php';
require __DIR__ . '/modules/doctors.php';
require __DIR__ . '/modules/appointments.php';
require __DIR__ . '/modules/patients.php';
require __DIR__ . '/modules/records.php';
require __DIR__ . '/modules/departments.php';
require __DIR__ . '/modules/stats.php';

date_default_timezone_set(config()['timezone'] ?? 'Asia/Almaty');

// Ошибки PHP никогда не выводим в ответ (это сломало бы JSON и раскрыло бы детали сервера),
// только пишем в лог сервера. Это и есть display_errors = 0.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Предупреждения PHP (warning, notice) превращаем в исключения — тогда они не теряются,
// а попадают в общий обработчик в index.php и пишутся в лог.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

start_session();
