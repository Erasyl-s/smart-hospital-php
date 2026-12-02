<?php
// Пациенты: свои контакты (пациент), список своих пациентов и карточка пациента (врач).
// Маршруты /api/patients/...

declare(strict_types=1);

function patients_routes(Router $router): void
{
    $router->patch('/api/patients/me', 'patients_update_me');
    $router->get('/api/patients/my', 'patients_of_doctor');
    $router->get('/api/patients/{id}', 'patients_get');
}

// PATCH /api/patients/me — пациент меняет свои контакты.
// Тело: { phone?, email?, address? } — пустая строка очищает поле.
// ФИО, ИИН и дату рождения пациент сам не меняет: это данные документа.
function patients_update_me(array $params): array
{
    $patientId = require_patient_id();
    $body = read_json_body();
    $phone = str_field($body, 'phone');
    $email = str_field($body, 'email');
    $address = str_field($body, 'address');

    $errors = [];
    if ($phone !== '') {
        $phone = normalize_phone($phone);
        if ($phone === null) {
            $errors['phone'] = 'Телефон в формате +7 7XX XXX XX XX';
        }
    }
    if ($email !== '' && (mb_strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        $errors['email'] = 'Неверный адрес электронной почты';
    }
    if (mb_strlen($address) > 255) {
        $errors['address'] = 'Адрес — не длиннее 255 символов';
    }
    fail_if_errors($errors);

    query(
        'UPDATE patients SET phone = ?, email = ?, address = ? WHERE id = ?',
        [$phone ?: null, $email ?: null, $address ?: null, $patientId]
    );
    return ['patient' => patient_by_id($patientId)];
}

// GET /api/patients/my?q=ахмет — пациенты врача: все, кто записывался к нему или был на приёме,
// с числом визитов и датой последнего визита. q — поиск по ФИО или началу ИИН.
function patients_of_doctor(array $params): array
{
    $doctorId = require_doctor_id();
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) > 100) {
        throw new HttpError(422, 'Слишком длинный поисковый запрос');
    }

    $search = '';
    $args = [$doctorId, $doctorId, $doctorId];
    if ($q !== '') {
        // ФИО — вхождение в любом месте, ИИН — по началу (так удобнее искать по дате рождения)
        $search = ' AND (p.full_name LIKE ? OR p.iin LIKE ?)';
        $args[] = like_pattern($q);
        $args[] = addcslashes($q, '%_\\') . '%';
    }
    $rows = query(
        'SELECT p.id, p.full_name, p.iin, p.birth_date, p.gender,
                COUNT(r.id) AS visits, MAX(r.visit_date) AS last_visit
           FROM patients p
           LEFT JOIN medical_records r ON r.patient_id = p.id AND r.doctor_id = ?
          WHERE (p.id IN (SELECT patient_id FROM appointments WHERE doctor_id = ?)
                 OR p.id IN (SELECT patient_id FROM medical_records WHERE doctor_id = ?))'
        . $search . '
          GROUP BY p.id, p.full_name, p.iin, p.birth_date, p.gender
          ORDER BY p.full_name',
        $args
    )->fetchAll();
    foreach ($rows as &$row) {
        $row['visits'] = (int) $row['visits'];
    }
    unset($row); // после foreach по ссылке обязательно разрываем ссылку
    return ['patients' => $rows];
}

// GET /api/patients/{id} — карточка пациента для врача (только своего)
function patients_get(array $params): array
{
    $doctorId = require_doctor_id();
    $patientId = (int) $params['id'];
    require_own_patient($doctorId, $patientId);
    return ['patient' => patient_by_id($patientId)];
}

function patient_by_id(int $id): array
{
    return query(
        'SELECT id, full_name, iin, birth_date, gender, blood_type, phone, email, address, allergies
           FROM patients WHERE id = ?',
        [$id]
    )->fetch();
}
