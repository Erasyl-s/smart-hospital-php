<?php
// Подключение к MySQL через PDO.

declare(strict_types=1);

// Возвращает одно и то же подключение на весь запрос (создаётся при первом вызове)
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config()['db'];
        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset={$c['charset']}";
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            // Любая ошибка SQL — исключение, а не тихий false
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            // Строки результата — ассоциативные массивы ['id' => 1, 'login' => 'admin']
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Настоящие подготовленные запросы на стороне MySQL: запрос и данные
            // уходят на сервер раздельно, поэтому SQL-инъекция невозможна в принципе
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Часовой пояс MySQL = часовой пояс PHP, чтобы NOW() и CURDATE() совпадали с date() в PHP.
        // date('P') возвращает смещение вида '+05:00' — значение наше, не от пользователя.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }
    return $pdo;
}

// Короткая запись для запроса с параметрами:
//   query('SELECT * FROM users WHERE id = ?', [$id])->fetch();
function query(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Ошибка нарушения UNIQUE (дубликат)? Код MySQL 1062.
function is_duplicate_error(PDOException $e): bool
{
    return ($e->errorInfo[1] ?? null) === 1062;
}

// Ошибка «на запись ссылаются другие таблицы» (внешний ключ ON DELETE RESTRICT)? Код MySQL 1451.
function is_foreign_key_error(PDOException $e): bool
{
    return ($e->errorInfo[1] ?? null) === 1451;
}
