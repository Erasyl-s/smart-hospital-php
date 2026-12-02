<?php
// Авторизация: CSRF-токен, регистрация пациента, вход, выход, текущий пользователь.
// Маршруты /api/auth/...

declare(strict_types=1);

function auth_routes(Router $router): void
{
    $router->get('/api/auth/csrf', 'auth_csrf');
    $router->post('/api/auth/register', 'auth_register');
    $router->post('/api/auth/login', 'auth_login');
    $router->post('/api/auth/logout', 'auth_logout');
    $router->get('/api/auth/me', 'auth_me');
    $router->patch('/api/auth/password', 'auth_change_password');

    // Управление пользователями — только администратор
    $router->get('/api/users', 'users_list');
    $router->patch('/api/users/{id}/block', 'users_block');
    $router->delete('/api/users/{id}', 'users_delete');
}

// Хеш-заглушка для входа с несуществующим логином. Проверка пароля по ней занимает
// столько же времени, сколько по настоящему хешу, поэтому по скорости ответа
// нельзя понять, существует ли такой логин. Значение — password_hash('dummy-password').
const DUMMY_PASSWORD_HASH = '$2y$12$C.HVztMjeexoPPeYteTpzuJB1G/7q.vxUFob.Aalm6I49EX39KFCa';

// GET /api/auth/csrf — токен для форм входа и регистрации (до входа)
function auth_csrf(array $params): array
{
    return ['csrf_token' => csrf_token()];
}

// POST /api/auth/register — регистрация пациента. После регистрации сразу входим.
// Тело: { full_name, iin, birth_date, gender, phone?, password }
function auth_register(array $params): array
{
    $body = read_json_body();
    $fullName = preg_replace('/\s+/u', ' ', str_field($body, 'full_name')); // лишние пробелы → один
    $iin = str_field($body, 'iin');
    $birthDate = str_field($body, 'birth_date');
    $gender = str_field($body, 'gender');
    $phoneRaw = str_field($body, 'phone');
    $password = is_string($body['password'] ?? null) ? $body['password'] : ''; // пароль не обрезаем

    // Проверяем все поля сразу, чтобы показать пользователю все ошибки за один раз
    $errors = [];
    if ($e = validate_full_name($fullName)) {
        $errors['full_name'] = $e;
    }
    if ($e = validate_iin($iin)) {
        $errors['iin'] = $e;
    }
    if ($e = validate_birth_date($birthDate)) {
        $errors['birth_date'] = $e;
    }
    if ($e = validate_gender($gender)) {
        $errors['gender'] = $e;
    }
    // ИИН сверяем с датой и полом, только если сами поля уже корректны
    if (!$errors && ($e = validate_iin_matches($iin, $birthDate, $gender))) {
        $errors['iin'] = $e;
    }
    $phone = null;
    if ($phoneRaw !== '') {
        $phone = normalize_phone($phoneRaw);
        if ($phone === null) {
            $errors['phone'] = 'Телефон в формате +7 7XX XXX XX XX';
        }
    }
    if ($e = validate_password($password)) {
        $errors['password'] = $e;
    }
    fail_if_errors($errors);

    // Две связанные вставки (users + patients) — в транзакции: либо обе, либо ни одной.
    // Без транзакции при ошибке во второй вставке осталась бы учётка без профиля пациента.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        query(
            "INSERT INTO users (login, password_hash, role) VALUES (?, ?, 'patient')",
            [$iin, password_hash($password, PASSWORD_DEFAULT)]
        );
        $userId = (int) $pdo->lastInsertId();
        query(
            'INSERT INTO patients (user_id, full_name, iin, birth_date, gender, phone) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $fullName, $iin, $birthDate, $gender, $phone]
        );
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        // UNIQUE на users.login и patients.iin не даст зарегистрировать ИИН дважды —
        // даже если два запроса придут одновременно
        if (is_duplicate_error($e)) {
            throw new HttpError(409, 'Пользователь с таким ИИН уже зарегистрирован', ['iin' => 'Этот ИИН уже зарегистрирован']);
        }
        throw $e;
    }

    $user = ['id' => $userId, 'login' => $iin, 'role' => 'patient'];
    login_user($user);
    http_response_code(201);
    return ['user' => user_with_profile($user), 'csrf_token' => csrf_token()];
}

// POST /api/auth/login — вход по логину (у пациента — ИИН) и паролю
function auth_login(array $params): array
{
    $body = read_json_body();
    $login = mb_strtolower(str_field($body, 'login'));
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';
    if ($login === '' || $password === '') {
        throw new HttpError(422, 'Введите логин и пароль');
    }
    // Логинов длиннее 50 символов не бывает — не тратим на них запрос к БД и проверку пароля
    if (mb_strlen($login) > 50 || strlen($password) > 72) {
        throw new HttpError(401, 'Неверный логин или пароль');
    }

    check_login_rate_limit($login);

    $user = query('SELECT id, login, role, password_hash, is_blocked FROM users WHERE login = ?', [$login])->fetch();
    // password_verify вызываем всегда (с заглушкой, если логина нет) — одинаковое время ответа
    $passwordOk = password_verify($password, $user['password_hash'] ?? DUMMY_PASSWORD_HASH);
    if (!$user || !$passwordOk) {
        record_failed_login($login);
        // Одно сообщение для обоих случаев: не подсказываем, что именно неверно — логин или пароль
        throw new HttpError(401, 'Неверный логин или пароль');
    }
    // О блокировке сообщаем только после правильного пароля
    if ($user['is_blocked']) {
        throw new HttpError(403, 'Ваша учётная запись заблокирована администратором', [], 'blocked');
    }

    clear_failed_logins($login);
    // Если PHP перешёл на более стойкий алгоритм хеширования — обновим хеш, пока знаем пароль
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        query('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    $user = ['id' => (int) $user['id'], 'login' => $user['login'], 'role' => $user['role']];
    login_user($user);
    return ['user' => user_with_profile($user), 'csrf_token' => csrf_token()];
}

// POST /api/auth/logout
function auth_logout(array $params): array
{
    logout_user();
    return ['ok' => true];
}

// GET /api/auth/me — кто вошёл (или 401) + CSRF-токен для дальнейших запросов
function auth_me(array $params): array
{
    $user = require_login();
    return ['user' => user_with_profile($user), 'csrf_token' => csrf_token()];
}

// PATCH /api/auth/password — смена своего пароля (любая роль).
// Тело: { current_password, new_password }
function auth_change_password(array $params): array
{
    $user = require_login();
    $body = read_json_body();
    $current = is_string($body['current_password'] ?? null) ? $body['current_password'] : '';
    $new = is_string($body['new_password'] ?? null) ? $body['new_password'] : '';

    $hash = query('SELECT password_hash FROM users WHERE id = ?', [$user['id']])->fetchColumn();
    // Текущий пароль спрашиваем, чтобы чужой человек за незаблокированным компьютером не сменил пароль
    if (!password_verify($current, $hash)) {
        throw new HttpError(422, 'Неверный текущий пароль', ['current_password' => 'Неверный текущий пароль']);
    }
    $errors = [];
    if ($e = validate_password($new)) {
        $errors['new_password'] = $e;
    } elseif ($new === $current) {
        $errors['new_password'] = 'Новый пароль должен отличаться от текущего';
    }
    fail_if_errors($errors);

    query('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $user['id']]);
    // Новый id сессии: если старый кто-то украл, он больше не подойдёт
    login_user($user);
    return ['ok' => true, 'csrf_token' => csrf_token()];
}

// Добавляет к пользователю профиль: пациента или врача (у администратора профиля нет)
function user_with_profile(array $user): array
{
    $profile = null;
    if ($user['role'] === 'patient') {
        $profile = query(
            'SELECT id, full_name, iin, birth_date, gender, blood_type, phone, email, address, allergies
               FROM patients WHERE user_id = ?',
            [$user['id']]
        )->fetch() ?: null;
    } elseif ($user['role'] === 'doctor') {
        $profile = query(
            'SELECT d.id, d.full_name, d.specialty, d.cabinet, d.department_id, dep.name AS department_name
               FROM doctors d
               LEFT JOIN departments dep ON dep.id = d.department_id
              WHERE d.user_id = ?',
            [$user['id']]
        )->fetch() ?: null;
    }
    return $user + ['profile' => $profile];
}

// ---------- Пользователи (администратор) ----------

// GET /api/users?role=doctor&q=ахмет&status=blocked — список пользователей с поиском и фильтрами.
// q ищет по логину и ФИО (ФИО берётся из профиля пациента или врача).
function users_list(array $params): array
{
    require_role('admin');
    $role = (string) ($_GET['role'] ?? '');
    $status = (string) ($_GET['status'] ?? '');
    $q = trim((string) ($_GET['q'] ?? ''));

    // Условия собираем списком, а значения — отдельным массивом параметров.
    // В текст SQL попадают только наши фиксированные куски, введённое пользователем — только через «?».
    $where = [];
    $args = [];
    if ($role !== '') {
        if (!in_array($role, ['patient', 'doctor', 'admin'], true)) {
            throw new HttpError(422, 'Неизвестная роль');
        }
        $where[] = 'u.role = ?';
        $args[] = $role;
    }
    if ($status === 'blocked' || $status === 'active') {
        $where[] = 'u.is_blocked = ?';
        $args[] = $status === 'blocked' ? 1 : 0;
    }
    if ($q !== '') {
        if (mb_strlen($q) > 100) {
            throw new HttpError(422, 'Слишком длинный поисковый запрос');
        }
        $where[] = '(u.login LIKE ? OR p.full_name LIKE ? OR d.full_name LIKE ?)';
        $pattern = like_pattern($q);
        array_push($args, $pattern, $pattern, $pattern);
    }

    $sql = 'SELECT u.id, u.login, u.role, u.is_blocked, u.created_at,
                   COALESCE(p.full_name, d.full_name) AS full_name
              FROM users u
              LEFT JOIN patients p ON p.user_id = u.id
              LEFT JOIN doctors d ON d.user_id = u.id'
         . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY u.role, full_name, u.login
             LIMIT 200';
    $users = query($sql, $args)->fetchAll();
    foreach ($users as &$user) {
        $user['is_blocked'] = (bool) $user['is_blocked'];
    }
    unset($user);
    return ['users' => $users];
}

// PATCH /api/users/{id}/block — заблокировать / разблокировать. Тело: { blocked: true | false }
function users_block(array $params): array
{
    $admin = require_role('admin');
    $id = (int) $params['id'];
    $blocked = bool_field(read_json_body(), 'blocked');
    if ($blocked === null) {
        throw new HttpError(422, 'Укажите blocked: true или false');
    }
    if ($id === $admin['id']) {
        throw new HttpError(409, 'Нельзя заблокировать самого себя');
    }
    $updated = query('UPDATE users SET is_blocked = ? WHERE id = ?', [$blocked ? 1 : 0, $id])->rowCount();
    // rowCount = 0 и когда пользователя нет, и когда статус уже такой — различаем
    if ($updated === 0 && !query('SELECT 1 FROM users WHERE id = ?', [$id])->fetchColumn()) {
        throw new HttpError(404, 'Пользователь не найден');
    }
    // Заблокированный пользователь будет выкинут из системы при следующем же запросе:
    // current_user() проверяет is_blocked в БД на каждом запросе
    return ['ok' => true, 'blocked' => $blocked];
}

// DELETE /api/users/{id} — удалить учётную запись.
// Профиль пациента / врача удаляется вместе с ней (ON DELETE CASCADE), но если у него есть
// записи на приём или визиты, база не даст удалить (ON DELETE RESTRICT) — медицинская история не теряется.
function users_delete(array $params): array
{
    $admin = require_role('admin');
    $id = (int) $params['id'];
    if ($id === $admin['id']) {
        throw new HttpError(409, 'Нельзя удалить самого себя');
    }
    delete_user($id);
    return ['ok' => true];
}

// Удаление пользователя с понятной ошибкой, если мешает история. Используется и при удалении врача.
function delete_user(int $userId): void
{
    try {
        $deleted = query('DELETE FROM users WHERE id = ?', [$userId])->rowCount();
    } catch (PDOException $e) {
        if (is_foreign_key_error($e)) {
            throw new HttpError(409, 'Нельзя удалить: у пользователя есть записи на приём или медкарта. Заблокируйте его вместо удаления.');
        }
        throw $e;
    }
    if ($deleted === 0) {
        throw new HttpError(404, 'Пользователь не найден');
    }
}

