<?php
// Сессии, текущий пользователь, проверка роли, CSRF-токен и ограничение попыток входа.

declare(strict_types=1);

const SESSION_IDLE_SECONDS = 2 * 60 * 60; // без активности 2 часа — сессия завершается
const LOGIN_WINDOW_MINUTES = 15;          // окно подсчёта неудачных попыток входа
const LOGIN_MAX_PER_ACCOUNT = 5;          // неудачных попыток на один логин с одного IP
const LOGIN_MAX_PER_IP = 20;              // неудачных попыток с одного IP на любые логины

// ---------- Сессия ----------

function start_session(): void
{
    // Сессия хранит только id пользователя, роль и CSRF-токен; сами данные лежат на сервере,
    // а у браузера — лишь cookie со случайным идентификатором сессии.
    ini_set('session.use_strict_mode', '1');   // не принимать id сессии, придуманный клиентом
    ini_set('session.use_only_cookies', '1');  // id только из cookie, не из URL
    session_name('SHSESSID');
    session_set_cookie_params([
        'lifetime' => 0,          // cookie живёт до закрытия браузера
        'path'     => '/',
        'httponly' => true,       // JavaScript на странице не может прочитать cookie (защита при XSS)
        'samesite' => 'Lax',      // браузер не шлёт cookie с POST-запросами с чужих сайтов
        'secure'   => is_https(), // на хостинге (HTTPS) — только по защищённому соединению
    ]);
    session_start();

    // Завершаем сессию, если пользователь долго ничего не делал
    $now = time();
    if (isset($_SESSION['last_activity']) && $now - $_SESSION['last_activity'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = $now;
}

// Войти: новая сессия (новый id) + запоминаем пользователя
function login_user(array $user): void
{
    // Новый id сессии после входа — защита от фиксации сессии: если злоумышленник
    // заранее подсунул жертве свой id, после входа этот id станет недействительным.
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['role'] = $user['role'];
    // Новый CSRF-токен на новую сессию
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function logout_user(): void
{
    $_SESSION = [];
    // Удаляем cookie сессии в браузере (время в прошлом), с теми же параметрами, что при установке
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $params['path'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
        'secure'   => $params['secure'],
    ]);
    session_destroy();
}

// ---------- Текущий пользователь и роли ----------

// Данные вошедшего пользователя из БД или null, если не вошёл.
// Читаем из БД на каждом запросе, а не доверяем сессии: если админ заблокировал
// или удалил учётку, это сработает сразу, а не после повторного входа.
function current_user(): ?array
{
    static $user = false; // false — ещё не проверяли; null — не вошёл
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $row = query('SELECT id, login, role, is_blocked FROM users WHERE id = ?', [$_SESSION['user_id']])->fetch();
    if (!$row) {
        logout_user(); // учётку удалили
        return null;
    }
    if ($row['is_blocked']) {
        logout_user();
        throw new HttpError(403, 'Ваша учётная запись заблокирована администратором', [], 'blocked');
    }
    $row['id'] = (int) $row['id'];
    unset($row['is_blocked']);
    $user = $row;
    return $user;
}

// Требует входа. Возвращает пользователя или отвечает 401.
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        throw new HttpError(401, 'Требуется вход в систему');
    }
    return $user;
}

// Требует одну из ролей: require_role('admin') или require_role('doctor', 'admin')
function require_role(string ...$roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        throw new HttpError(403, 'Недостаточно прав');
    }
    return $user;
}

// Требует роль «пациент» и возвращает id его профиля в таблице patients
function require_patient_id(): int
{
    $user = require_role('patient');
    $id = query('SELECT id FROM patients WHERE user_id = ?', [$user['id']])->fetchColumn();
    if ($id === false) {
        throw new HttpError(403, 'Профиль пациента не найден');
    }
    return (int) $id;
}

// Требует роль «врач» и возвращает id его профиля в таблице doctors
function require_doctor_id(): int
{
    $user = require_role('doctor');
    $id = query('SELECT id FROM doctors WHERE user_id = ?', [$user['id']])->fetchColumn();
    if ($id === false) {
        throw new HttpError(403, 'Профиль врача не найден');
    }
    return (int) $id;
}

// Проверка владельца для врача: открыть карточку и медкарту можно только «своего» пациента —
// того, кто записывался к этому врачу или уже был у него на приёме.
// Иначе любой врач мог бы перебором id читать медкарты всех пациентов больницы.
function require_own_patient(int $doctorId, int $patientId): void
{
    $own = query(
        'SELECT EXISTS (SELECT 1 FROM appointments WHERE doctor_id = ? AND patient_id = ?)
             OR EXISTS (SELECT 1 FROM medical_records WHERE doctor_id = ? AND patient_id = ?)',
        [$doctorId, $patientId, $doctorId, $patientId]
    )->fetchColumn();
    if (!$own) {
        // 404, а не 403: не подтверждаем даже существование пациента с таким id
        throw new HttpError(404, 'Пациент не найден среди ваших пациентов');
    }
}

// ---------- CSRF ----------
// CSRF — атака, когда чужой сайт заставляет браузер жертвы отправить запрос на наш сайт
// (cookie сессии браузер приложит сам). Защита: каждый изменяющий запрос должен содержать
// секретный токен из сессии в заголовке X-CSRF-Token. Чужой сайт этот токен узнать не может.

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); // 64 случайных hex-символа
    }
    return $_SESSION['csrf_token'];
}

function check_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    // hash_equals сравнивает за одинаковое время — по скорости ответа нельзя подобрать токен
    if (empty($_SESSION['csrf_token']) || !is_string($sent) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        throw new HttpError(403, 'Сессия устарела, обновите страницу и повторите действие', [], 'csrf');
    }
}

// ---------- Ограничение попыток входа ----------
// Неудачные попытки пишем в таблицу login_attempts (а не в сессию: сессию злоумышленник
// сбросит, просто удалив cookie). Перед проверкой пароля считаем попытки за последние 15 минут.

function check_login_rate_limit(string $login): void
{
    $row = query(
        'SELECT COUNT(*) AS by_ip, COALESCE(SUM(login = ?), 0) AS by_login
           FROM login_attempts
          WHERE ip = ? AND attempted_at > NOW() - INTERVAL ' . LOGIN_WINDOW_MINUTES . ' MINUTE',
        [$login, client_ip()]
    )->fetch();
    if ($row['by_login'] >= LOGIN_MAX_PER_ACCOUNT || $row['by_ip'] >= LOGIN_MAX_PER_IP) {
        throw new HttpError(429, 'Слишком много неудачных попыток входа. Попробуйте через ' . LOGIN_WINDOW_MINUTES . ' минут.');
    }
}

function record_failed_login(string $login): void
{
    query('INSERT INTO login_attempts (login, ip) VALUES (?, ?)', [mb_substr($login, 0, 50), client_ip()]);
    // Заодно удаляем старые записи, чтобы таблица не росла бесконечно
    query('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
}

function clear_failed_logins(string $login): void
{
    query('DELETE FROM login_attempts WHERE login = ? AND ip = ?', [$login, client_ip()]);
}
