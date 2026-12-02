<?php
// Врачи: специальности, список врачей, свободные слоты для записи.
// Маршруты /api/doctors/...

declare(strict_types=1);

const BOOKING_DAYS_AHEAD = 60; // записываться можно не дальше чем на 60 дней вперёд

function doctors_routes(Router $router): void
{
    $router->get('/api/doctors/specialties', 'doctors_specialties');
    $router->get('/api/doctors', 'doctors_list');
    $router->get('/api/doctors/{id}/slots', 'doctors_slots');

    // Управление врачами — только администратор
    $router->get('/api/doctors/{id}', 'doctors_get');
    $router->post('/api/doctors', 'doctors_create');
    $router->patch('/api/doctors/{id}', 'doctors_update');
    $router->delete('/api/doctors/{id}', 'doctors_delete');
}

// GET /api/doctors/specialties — список специальностей (для первого шага записи)
function doctors_specialties(array $params): array
{
    require_login();
    // Только специальности, у которых есть хотя бы один незаблокированный врач
    $rows = query(
        'SELECT DISTINCT d.specialty
           FROM doctors d
           JOIN users u ON u.id = d.user_id
          WHERE u.is_blocked = 0
          ORDER BY d.specialty'
    )->fetchAll(PDO::FETCH_COLUMN);
    return ['specialties' => $rows];
}

// GET /api/doctors?specialty=кардиолог — врачи (можно отфильтровать по специальности).
// Пациенты видят только незаблокированных врачей, администратор — всех, с логином и статусом.
function doctors_list(array $params): array
{
    $user = require_login();
    $isAdmin = $user['role'] === 'admin';
    $specialty = trim((string) ($_GET['specialty'] ?? ''));

    $sql = 'SELECT d.id, d.full_name, d.specialty, d.cabinet, d.department_id, dep.name AS department_name'
         . ($isAdmin ? ', u.id AS user_id, u.login, u.is_blocked' : '') . '
              FROM doctors d
              JOIN users u ON u.id = d.user_id
              LEFT JOIN departments dep ON dep.id = d.department_id
             WHERE ' . ($isAdmin ? '1 = 1' : 'u.is_blocked = 0');
    $args = [];
    if ($specialty !== '') {
        // Значение подставляется через параметр ?, а не склейкой строки — SQL-инъекция невозможна
        $sql .= ' AND d.specialty = ?';
        $args[] = $specialty;
    }
    $sql .= ' ORDER BY d.full_name';
    return ['doctors' => query($sql, $args)->fetchAll()];
}

// GET /api/doctors/{id}/slots?date=2026-12-03 — свободное время врача в этот день
function doctors_slots(array $params): array
{
    require_login();
    $doctorId = (int) $params['id'];
    $date = (string) ($_GET['date'] ?? '');
    if (!is_valid_date($date)) {
        throw new HttpError(422, 'Укажите дату в формате ГГГГ-ММ-ДД');
    }
    $exists = query(
        'SELECT 1 FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = ? AND u.is_blocked = 0',
        [$doctorId]
    )->fetchColumn();
    if (!$exists) {
        throw new HttpError(404, 'Врач не найден');
    }

    $now = date('Y-m-d H:i:s');
    $lastDay = date('Y-m-d', strtotime('+' . BOOKING_DAYS_AHEAD . ' days'));
    if ($date < date('Y-m-d') || $date > $lastDay) {
        return ['date' => $date, 'slots' => []];
    }

    // Занятые слоты: active_slot у отменённых записей равен NULL, поэтому они сюда не попадут
    $taken = query(
        'SELECT active_slot FROM appointments
          WHERE doctor_id = ? AND active_slot BETWEEN ? AND ?',
        [$doctorId, "$date 00:00:00", "$date 23:59:59"]
    )->fetchAll(PDO::FETCH_COLUMN);

    // Свободные = все слоты по расписанию, кроме занятых и уже прошедших
    $free = array_values(array_filter(
        schedule_slots($doctorId, $date),
        static fn (string $slot): bool => $slot > $now && !in_array($slot, $taken, true)
    ));
    return ['date' => $date, 'slots' => $free];
}

// ---------- Управление врачами (администратор) ----------

// GET /api/doctors/{id} — врач с расписанием (для формы редактирования)
function doctors_get(array $params): array
{
    require_role('admin');
    return ['doctor' => doctor_with_schedule((int) $params['id'])];
}

// POST /api/doctors — новый врач: учётная запись + профиль + расписание.
// Тело: { login, password, full_name, specialty, department_id?, cabinet?, schedule: [{weekday, time_from, time_to, slot_minutes}] }
function doctors_create(array $params): array
{
    require_role('admin');
    $body = read_json_body();
    [$doctor, $schedule, $errors] = validate_doctor($body);
    $login = mb_strtolower(str_field($body, 'login'));
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';
    if ($e = validate_login($login)) {
        $errors['login'] = $e;
    }
    if ($e = validate_password($password)) {
        $errors['password'] = $e;
    }
    fail_if_errors($errors);

    // Три таблицы (users, doctors, doctor_schedules) — одна транзакция
    $pdo = db();
    $pdo->beginTransaction();
    try {
        query("INSERT INTO users (login, password_hash, role) VALUES (?, ?, 'doctor')", [$login, password_hash($password, PASSWORD_DEFAULT)]);
        $userId = (int) $pdo->lastInsertId();
        query(
            'INSERT INTO doctors (user_id, full_name, specialty, department_id, cabinet) VALUES (?, ?, ?, ?, ?)',
            [$userId, $doctor['full_name'], $doctor['specialty'], $doctor['department_id'], $doctor['cabinet']]
        );
        $doctorId = (int) $pdo->lastInsertId();
        save_schedule($doctorId, $schedule);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($e instanceof PDOException && is_duplicate_error($e)) {
            throw new HttpError(409, 'Такой логин уже занят', ['login' => 'Такой логин уже занят']);
        }
        throw $e;
    }
    http_response_code(201);
    return ['doctor' => doctor_with_schedule($doctorId)];
}

// PATCH /api/doctors/{id} — изменить данные врача и расписание (расписание заменяется целиком).
// Тело: { full_name, specialty, department_id?, cabinet?, schedule: [...] }
function doctors_update(array $params): array
{
    require_role('admin');
    $doctorId = (int) $params['id'];
    if (!query('SELECT 1 FROM doctors WHERE id = ?', [$doctorId])->fetchColumn()) {
        throw new HttpError(404, 'Врач не найден');
    }
    [$doctor, $schedule, $errors] = validate_doctor(read_json_body());
    fail_if_errors($errors);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        query(
            'UPDATE doctors SET full_name = ?, specialty = ?, department_id = ?, cabinet = ? WHERE id = ?',
            [$doctor['full_name'], $doctor['specialty'], $doctor['department_id'], $doctor['cabinet'], $doctorId]
        );
        // Перевели в другое отделение — он больше не может быть заведующим прежнего
        query('UPDATE departments SET head_doctor_id = NULL WHERE head_doctor_id = ? AND NOT (id <=> ?)', [$doctorId, $doctor['department_id']]);
        // Расписание проще заменить целиком: удалить старое и вставить новое.
        // Уже существующие записи пациентов при этом не трогаются.
        query('DELETE FROM doctor_schedules WHERE doctor_id = ?', [$doctorId]);
        save_schedule($doctorId, $schedule);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['doctor' => doctor_with_schedule($doctorId)];
}

// DELETE /api/doctors/{id} — удалить врача вместе с учётной записью (если у него нет истории приёмов)
function doctors_delete(array $params): array
{
    require_role('admin');
    $userId = query('SELECT user_id FROM doctors WHERE id = ?', [(int) $params['id']])->fetchColumn();
    if ($userId === false) {
        throw new HttpError(404, 'Врач не найден');
    }
    delete_user((int) $userId); // профиль врача и расписание удалятся каскадно
    return ['ok' => true];
}

// Проверка данных врача из формы. Возвращает [данные, расписание, ошибки].
function validate_doctor(array $body): array
{
    $errors = [];
    $fullName = preg_replace('/\s+/u', ' ', str_field($body, 'full_name'));
    $specialty = mb_strtolower(str_field($body, 'specialty'));
    $cabinet = str_field($body, 'cabinet');
    $departmentId = null;

    if ($e = validate_full_name($fullName)) {
        $errors['full_name'] = $e;
    }
    if (!preg_match('/^[\p{L} -]{3,100}$/u', $specialty)) {
        $errors['specialty'] = 'Специальность — от 3 до 100 букв, например «кардиолог»';
    }
    if (mb_strlen($cabinet) > 10) {
        $errors['cabinet'] = 'Номер кабинета — не длиннее 10 символов';
    }
    if (($body['department_id'] ?? null) !== null && ($body['department_id'] ?? '') !== '') {
        $departmentId = int_in_range($body['department_id'], 1, PHP_INT_MAX);
        if ($departmentId === null || !query('SELECT 1 FROM departments WHERE id = ?', [$departmentId])->fetchColumn()) {
            $errors['department_id'] = 'Отделение не найдено';
        }
    }

    // Расписание: не больше одного интервала на день недели
    $schedule = [];
    $rawSchedule = is_array($body['schedule'] ?? null) ? $body['schedule'] : [];
    foreach (array_slice($rawSchedule, 0, 7) as $item) {
        $item = is_array($item) ? $item : [];
        $weekday = int_in_range($item['weekday'] ?? null, 1, 7);
        $from = str_field($item, 'time_from');
        $to = str_field($item, 'time_to');
        $slot = int_in_range($item['slot_minutes'] ?? null, 10, 120);
        $key = 'schedule.' . ($weekday ?? 'x');
        if ($weekday === null) {
            $errors['schedule'] = 'Неверный день недели в расписании';
            continue;
        }
        // ??= — записываем ошибку, только если для этого дня её ещё нет (показываем первую)
        if (isset($schedule[$weekday])) {
            $errors[$key] ??= 'День недели указан дважды';
        } elseif (!is_valid_time($from) || !is_valid_time($to) || $from >= $to) {
            $errors[$key] ??= 'Время приёма: начало раньше конца, формат ЧЧ:ММ';
        } elseif ($slot === null) {
            $errors[$key] ??= 'Длительность приёма — от 10 до 120 минут';
        } elseif ((strtotime($to) - strtotime($from)) / 60 < $slot) {
            $errors[$key] ??= 'Интервал короче одного приёма';
        }
        $schedule[$weekday] = ['weekday' => $weekday, 'time_from' => $from, 'time_to' => $to, 'slot_minutes' => $slot];
    }

    $doctor = [
        'full_name' => $fullName,
        'specialty' => $specialty,
        'department_id' => $departmentId,
        'cabinet' => $cabinet === '' ? null : $cabinet,
    ];
    return [$doctor, array_values($schedule), $errors];
}

function save_schedule(int $doctorId, array $schedule): void
{
    $insert = db()->prepare(
        'INSERT INTO doctor_schedules (doctor_id, weekday, time_from, time_to, slot_minutes) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($schedule as $item) {
        $insert->execute([$doctorId, $item['weekday'], $item['time_from'], $item['time_to'], $item['slot_minutes']]);
    }
}

function doctor_with_schedule(int $doctorId): array
{
    $doctor = query(
        'SELECT d.id, d.full_name, d.specialty, d.cabinet, d.department_id, dep.name AS department_name,
                u.id AS user_id, u.login, u.is_blocked
           FROM doctors d
           JOIN users u ON u.id = d.user_id
           LEFT JOIN departments dep ON dep.id = d.department_id
          WHERE d.id = ?',
        [$doctorId]
    )->fetch();
    if (!$doctor) {
        throw new HttpError(404, 'Врач не найден');
    }
    // TIME_FORMAT: '09:00:00' → '09:00', как в полях <input type="time">
    $doctor['schedule'] = query(
        "SELECT weekday, TIME_FORMAT(time_from, '%H:%i') AS time_from, TIME_FORMAT(time_to, '%H:%i') AS time_to, slot_minutes
           FROM doctor_schedules WHERE doctor_id = ? ORDER BY weekday",
        [$doctorId]
    )->fetchAll();
    return $doctor;
}

// Все слоты врача в день $date по расписанию: ['2026-12-03 09:00:00', '2026-12-03 09:30:00', ...]
// Используется и для показа свободного времени, и для проверки при записи.
function schedule_slots(int $doctorId, string $date): array
{
    $weekday = (int) date('N', strtotime($date)); // 1 = понедельник … 7 = воскресенье
    $schedule = query(
        'SELECT time_from, time_to, slot_minutes FROM doctor_schedules WHERE doctor_id = ? AND weekday = ?',
        [$doctorId, $weekday]
    )->fetch();
    if (!$schedule) {
        return []; // в этот день недели врач не принимает
    }

    $slots = [];
    $step = (int) $schedule['slot_minutes'] * 60;            // длина слота в секундах
    $end = strtotime("$date {$schedule['time_to']}");
    // Слот подходит, если он целиком помещается до конца приёма
    for ($t = strtotime("$date {$schedule['time_from']}"); $t + $step <= $end; $t += $step) {
        $slots[] = date('Y-m-d H:i:s', $t);
    }
    return $slots;
}
