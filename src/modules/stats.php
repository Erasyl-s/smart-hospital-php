<?php
// Статистика для администратора: агрегатные SQL-запросы (COUNT, SUM, GROUP BY, JOIN).
// Маршрут /api/stats/overview?days=30

declare(strict_types=1);

function stats_routes(Router $router): void
{
    $router->get('/api/stats/overview', 'stats_overview');
}

function stats_overview(array $params): array
{
    require_role('admin');
    // Период — строго целое число из белого списка. Простое (int) здесь не годится:
    // (int) '30; DROP TABLE users' даёт 30, и мусор молча принимался бы как корректное значение.
    $days = int_in_range($_GET['days'] ?? 30, 1, 365);
    if (!in_array($days, [7, 30, 90], true)) {
        throw new HttpError(422, 'Период: 7, 30 или 90 дней');
    }
    // Начало периода считаем в PHP и передаём параметром — так SQL одинаков для любого периода
    $from = date('Y-m-d 00:00:00', strtotime("-$days days"));
    $now = date('Y-m-d H:i:s');

    return [
        'days'          => $days,
        'summary'       => stats_summary($from, $now),
        'doctor_load'   => stats_doctor_load($from, $now),
        'top_diagnoses' => stats_top_diagnoses($from),
        'departments'   => stats_departments($from, $now),
    ];
}

// Сводные цифры. SUM(условие) считает строки, где условие истинно (в MySQL true = 1, false = 0).
function stats_summary(string $from, string $now): array
{
    $row = query(
        "SELECT SUM(starts_at <= ? AND status = 'done')      AS done,
                SUM(starts_at <= ? AND status = 'cancelled') AS cancelled,
                SUM(starts_at > ? AND status = 'booked')     AS upcoming
           FROM appointments
          WHERE starts_at >= ?",
        [$now, $now, $now, $from]
    )->fetch();
    $done = (int) $row['done'];
    $cancelled = (int) $row['cancelled'];
    return [
        'patients'       => (int) query('SELECT COUNT(*) FROM patients')->fetchColumn(),
        'doctors'        => (int) query('SELECT COUNT(*) FROM doctors')->fetchColumn(),
        'visits'         => $done,
        'upcoming'       => (int) $row['upcoming'],
        // Доля отмен среди прошедших записей, в процентах
        'cancel_percent' => $done + $cancelled > 0 ? round($cancelled * 100 / ($done + $cancelled)) : 0,
    ];
}

// Загрузка врачей: сколько приёмов состоялось и отменено за период, сколько запланировано вперёд.
// LEFT JOIN — чтобы в списке были и врачи без единого приёма (с нулями).
// Условие на дату стоит в ON, а не в WHERE: в WHERE оно отбросило бы врачей без записей.
function stats_doctor_load(string $from, string $now): array
{
    $rows = query(
        "SELECT d.id, d.full_name, d.specialty,
                COALESCE(SUM(a.status = 'done' AND a.starts_at <= ?), 0)      AS done,
                COALESCE(SUM(a.status = 'cancelled' AND a.starts_at <= ?), 0) AS cancelled,
                COALESCE(SUM(a.status = 'booked' AND a.starts_at > ?), 0)     AS booked
           FROM doctors d
           LEFT JOIN appointments a ON a.doctor_id = d.id AND a.starts_at >= ?
          GROUP BY d.id, d.full_name, d.specialty
          ORDER BY done DESC, d.full_name",
        [$now, $now, $now, $from]
    )->fetchAll();
    return array_map(static fn (array $r): array => [
        'id' => $r['id'], 'full_name' => $r['full_name'], 'specialty' => $r['specialty'],
        'done' => (int) $r['done'], 'cancelled' => (int) $r['cancelled'], 'booked' => (int) $r['booked'],
    ], $rows);
}

// Топ-10 диагнозов за период: JOIN диагнозов с визитами (дата визита — в medical_records)
function stats_top_diagnoses(string $from): array
{
    $rows = query(
        'SELECT dg.icd_code, MIN(dg.title) AS title, COUNT(*) AS cases, COUNT(DISTINCT r.patient_id) AS patients
           FROM diagnoses dg
           JOIN medical_records r ON r.id = dg.record_id
          WHERE r.visit_date >= ?
          GROUP BY dg.icd_code
          ORDER BY cases DESC, dg.icd_code
          LIMIT 10',
        [$from]
    )->fetchAll();
    return array_map(static fn (array $r): array => [
        'icd_code' => $r['icd_code'], 'title' => $r['title'],
        'cases' => (int) $r['cases'], 'patients' => (int) $r['patients'],
    ], $rows);
}

// Записи по отделениям: три таблицы через LEFT JOIN (отделение → врачи → записи)
function stats_departments(string $from, string $now): array
{
    $rows = query(
        "SELECT dep.id, dep.name,
                COUNT(DISTINCT d.id)                                       AS doctors,
                COUNT(a.id)                                                AS appointments,
                COALESCE(SUM(a.status = 'done' AND a.starts_at <= ?), 0)   AS done,
                COALESCE(SUM(a.status = 'cancelled'), 0)                   AS cancelled,
                COUNT(DISTINCT a.patient_id)                               AS patients
           FROM departments dep
           LEFT JOIN doctors d ON d.department_id = dep.id
           LEFT JOIN appointments a ON a.doctor_id = d.id AND a.starts_at >= ?
          GROUP BY dep.id, dep.name
          ORDER BY appointments DESC, dep.name",
        [$now, $from]
    )->fetchAll();
    return array_map(static fn (array $r): array => [
        'id' => $r['id'], 'name' => $r['name'], 'doctors' => (int) $r['doctors'],
        'appointments' => (int) $r['appointments'], 'done' => (int) $r['done'],
        'cancelled' => (int) $r['cancelled'], 'patients' => (int) $r['patients'],
    ], $rows);
}
