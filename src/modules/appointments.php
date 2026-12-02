<?php
// Записи на приём: запись к врачу (в транзакции), мои записи, отмена, записи врача на сегодня.
// Маршруты /api/appointments/...

declare(strict_types=1);

function appointments_routes(Router $router): void
{
    $router->post('/api/appointments', 'appointments_create');
    $router->get('/api/appointments/my', 'appointments_my');
    $router->patch('/api/appointments/{id}/cancel', 'appointments_cancel');
    $router->get('/api/appointments/doctor', 'appointments_doctor');
}

// POST /api/appointments — пациент записывается к врачу.
// Тело: { doctor_id, starts_at: '2026-12-03 10:30:00', reason? }
//
// Защита от двойной записи в два слоя:
// 1) в транзакции проверяем, что слот есть в расписании, в будущем и свободен, — это даёт
//    понятные сообщения об ошибках;
// 2) UNIQUE (doctor_id, active_slot) в БД — гарантия: если два пациента нажмут «Записаться»
//    одновременно, обе проверки могут пройти, но второй INSERT база всё равно отклонит.
function appointments_create(array $params): array
{
    $patientId = require_patient_id();
    $body = read_json_body();
    $doctorId = int_in_range($body['doctor_id'] ?? null, 1, PHP_INT_MAX);
    $startsAt = str_field($body, 'starts_at');
    $reason = str_field($body, 'reason');

    $errors = [];
    if ($doctorId === null) {
        $errors['doctor_id'] = 'Выберите врача';
    }
    if (!is_valid_datetime($startsAt)) {
        $errors['starts_at'] = 'Выберите время приёма';
    }
    if (mb_strlen($reason) > 255) {
        $errors['reason'] = 'Причина обращения — не длиннее 255 символов';
    }
    fail_if_errors($errors);

    if ($startsAt <= date('Y-m-d H:i:s')) {
        throw new HttpError(422, 'Нельзя записаться на прошедшее время');
    }
    if (substr($startsAt, 0, 10) > date('Y-m-d', strtotime('+' . BOOKING_DAYS_AHEAD . ' days'))) {
        throw new HttpError(422, 'Запись открыта не дальше чем на ' . BOOKING_DAYS_AHEAD . ' дней вперёд');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $doctor = query(
            'SELECT d.id FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = ? AND u.is_blocked = 0',
            [$doctorId]
        )->fetch();
        if (!$doctor) {
            throw new HttpError(404, 'Врач не найден');
        }
        if (!in_array($startsAt, schedule_slots($doctorId, substr($startsAt, 0, 10)), true)) {
            throw new HttpError(422, 'Это время не входит в расписание врача');
        }
        // FOR UPDATE — блокирует найденные строки до конца транзакции
        $taken = query(
            'SELECT 1 FROM appointments WHERE doctor_id = ? AND active_slot = ? FOR UPDATE',
            [$doctorId, $startsAt]
        )->fetchColumn();
        if ($taken) {
            throw new HttpError(409, 'Это время уже занято, выберите другое');
        }
        $busy = query(
            'SELECT 1 FROM appointments WHERE patient_id = ? AND active_slot = ? FOR UPDATE',
            [$patientId, $startsAt]
        )->fetchColumn();
        if ($busy) {
            throw new HttpError(409, 'У вас уже есть запись на это время');
        }

        query(
            'INSERT INTO appointments (patient_id, doctor_id, starts_at, reason) VALUES (?, ?, ?, ?)',
            [$patientId, $doctorId, $startsAt, $reason === '' ? null : $reason]
        );
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($e instanceof PDOException && is_duplicate_error($e)) {
            throw new HttpError(409, 'Это время только что заняли, выберите другое');
        }
        throw $e;
    }

    http_response_code(201);
    return ['appointment' => appointment_by_id($id)];
}

// GET /api/appointments/my — записи пациента: предстоящие и история
function appointments_my(array $params): array
{
    $patientId = require_patient_id();
    $rows = query(
        'SELECT a.id, a.starts_at, a.status, a.reason,
                d.id AS doctor_id, d.full_name AS doctor_name, d.specialty, d.cabinet
           FROM appointments a
           JOIN doctors d ON d.id = a.doctor_id
          WHERE a.patient_id = ?
          ORDER BY a.starts_at DESC',
        [$patientId]
    )->fetchAll();

    // Предстоящие — запланированные и ещё не наступившие (ближайшая первой), остальное — история
    $now = date('Y-m-d H:i:s');
    $upcoming = [];
    $past = [];
    foreach ($rows as $row) {
        if ($row['status'] === 'booked' && $row['starts_at'] > $now) {
            $upcoming[] = $row;
        } else {
            $past[] = $row;
        }
    }
    return ['upcoming' => array_reverse($upcoming), 'past' => $past];
}

// PATCH /api/appointments/{id}/cancel — пациент отменяет свою предстоящую запись.
// Транзакция не нужна: проверка и изменение — один UPDATE, его условия WHERE
// проверяются атомарно (строка изменится, только если всё ещё подходит под условия).
function appointments_cancel(array $params): array
{
    $patientId = require_patient_id();
    $id = (int) $params['id'];
    $updated = query(
        "UPDATE appointments SET status = 'cancelled'
          WHERE id = ? AND patient_id = ? AND status = 'booked' AND starts_at > NOW()",
        [$id, $patientId]
    )->rowCount();

    if ($updated === 0) {
        // Ничего не изменилось — выясняем причину, чтобы дать понятный ответ.
        // Чужая запись выглядит так же, как несуществующая: не раскрываем чужие данные.
        $own = query('SELECT 1 FROM appointments WHERE id = ? AND patient_id = ?', [$id, $patientId])->fetchColumn();
        if (!$own) {
            throw new HttpError(404, 'Запись не найдена');
        }
        throw new HttpError(409, 'Отменить можно только предстоящую запись');
    }
    return ['appointment' => appointment_by_id($id)];
}

// GET /api/appointments/doctor?date=2026-12-02&status=booked — записи врача за день
// с фильтром по статусу. Без даты — сегодня, без статуса — все статусы.
function appointments_doctor(array $params): array
{
    $doctorId = require_doctor_id();
    $date = (string) ($_GET['date'] ?? date('Y-m-d'));
    $status = (string) ($_GET['status'] ?? '');
    if (!is_valid_date($date)) {
        throw new HttpError(422, 'Укажите дату в формате ГГГГ-ММ-ДД');
    }

    $sql = 'SELECT a.id, a.starts_at, a.status, a.reason,
                   p.id AS patient_id, p.full_name AS patient_name, p.birth_date, p.gender
              FROM appointments a
              JOIN patients p ON p.id = a.patient_id
             WHERE a.doctor_id = ? AND a.starts_at BETWEEN ? AND ?';
    $args = [$doctorId, "$date 00:00:00", "$date 23:59:59"];
    if ($status !== '') {
        // Статус проверяем по белому списку, а в запрос всё равно передаём параметром
        if (!in_array($status, ['booked', 'done', 'cancelled'], true)) {
            throw new HttpError(422, 'Неизвестный статус записи');
        }
        $sql .= ' AND a.status = ?';
        $args[] = $status;
    }
    $rows = query($sql . ' ORDER BY a.starts_at', $args)->fetchAll();
    return ['date' => $date, 'appointments' => $rows];
}

function appointment_by_id(int $id): array
{
    return query(
        'SELECT a.id, a.starts_at, a.status, a.reason,
                d.id AS doctor_id, d.full_name AS doctor_name, d.specialty, d.cabinet
           FROM appointments a
           JOIN doctors d ON d.id = a.doctor_id
          WHERE a.id = ?',
        [$id]
    )->fetch();
}
