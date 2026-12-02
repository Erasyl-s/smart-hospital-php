<?php
// Общие помощники API: ошибки с HTTP-кодом, чтение JSON-тела запроса, IP клиента.

declare(strict_types=1);

// Ошибка, которую можно показать пользователю. Бросаем её в любом месте кода,
// а public/index.php поймает и превратит в JSON-ответ с нужным HTTP-кодом.
//   throw new HttpError(404, 'Врач не найден');
//   throw new HttpError(422, 'Проверьте данные', ['iin' => 'ИИН должен состоять из 12 цифр']);
final class HttpError extends Exception
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $details = [],   // ошибки по полям формы: ['поле' => 'текст']
        public readonly ?string $errorCode = null // машинный код для фронтенда, например 'blocked'
    ) {
        parent::__construct($message);
    }
}

// Отправить JSON-ответ и завершить скрипт
function send_json(array $data, int $status = 200): never
{
    http_response_code($status);
    // JSON_UNESCAPED_UNICODE — кириллица как есть, а не АБ
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Тело запроса в формате JSON → массив. Пустое тело → пустой массив.
const MAX_BODY_BYTES = 64 * 1024; // 64 КБ хватит с запасом даже для визита с 20 назначениями

function read_json_body(): array
{
    // Ограничиваем размер: огромное тело запроса тратило бы память и время сервера
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
    if ($raw !== false && strlen($raw) > MAX_BODY_BYTES) {
        throw new HttpError(413, 'Слишком большой запрос');
    }
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new HttpError(400, 'Тело запроса должно быть JSON-объектом');
    }
    return $data;
}

// Строковое поле из тела запроса (обрезает пробелы по краям).
// Если прислали не строку (число, массив) — считаем, что поле не заполнено.
function str_field(array $body, string $name): string
{
    $value = $body[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

// IP-адрес клиента. Берём только REMOTE_ADDR: заголовок X-Forwarded-For может подделать кто угодно.
function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

// Подключение работает по HTTPS? (нужно для флага Secure у cookie сессии)
function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['SERVER_PORT'] ?? null) == 443
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

// Шаблон для поиска через LIKE: '%текст%'.
// Символы % и _ в LIKE — подстановочные (любая строка / любой символ), поэтому во введённом
// тексте их экранируем: иначе поиск по «%» нашёл бы всех, а «_» — любой символ.
function like_pattern(string $text): string
{
    return '%' . addcslashes($text, '%_\\') . '%';
}

// Логическое значение из JSON: true/false (а также 1/0). Иначе null.
function bool_field(array $body, string $name): ?bool
{
    $value = $body[$name] ?? null;
    if (is_bool($value)) {
        return $value;
    }
    if ($value === 1 || $value === 0) {
        return (bool) $value;
    }
    return null;
}
