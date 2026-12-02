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
    return ['ok' => true];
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
