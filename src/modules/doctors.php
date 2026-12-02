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

// GET /api/doctors?specialty=кардиолог — врачи (можно отфильтровать по специальности)
function doctors_list(array $params): array
{
    require_login();
    $specialty = trim((string) ($_GET['specialty'] ?? ''));

    $sql = 'SELECT d.id, d.full_name, d.specialty, d.cabinet, dep.name AS department_name
              FROM doctors d
              JOIN users u ON u.id = d.user_id
              LEFT JOIN departments dep ON dep.id = d.department_id
             WHERE u.is_blocked = 0';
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
