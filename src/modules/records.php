<?php
// Медкарта: визиты с диагнозами и назначениями.
// Маршруты /api/records/... и /api/patients/{id}/records

declare(strict_types=1);

const ICD_PATTERN = '/^[A-Z]\d{2}(\.\d{1,2})?$/'; // код МКБ-10: I10, J06.9, I25.10

function records_routes(Router $router): void
{
    $router->get('/api/records/my', 'records_my');
    $router->get('/api/patients/{id}/records', 'records_of_patient');
    $router->post('/api/records', 'records_create');
}

// GET /api/records/my — медкарта пациента (только своя)
function records_my(array $params): array
{
    $patientId = require_patient_id();
    return ['records' => load_records($patientId)];
}

// GET /api/patients/{id}/records — медкарта пациента для врача (только своего пациента)
function records_of_patient(array $params): array
{
    $doctorId = require_doctor_id();
    $patientId = (int) $params['id'];
    require_own_patient($doctorId, $patientId);
    return ['records' => load_records($patientId)];
}

// POST /api/records — врач сохраняет визит.
// Тело: { appointment_id? | patient_id?, complaints?, diagnoses: [{icd_code, title}], prescriptions: [{drug, dose, per_day, days}] }
// Первый диагноз в списке — основной.
// С appointment_id визит привязывается к записи, и запись получает статус «состоялся».
function records_create(array $params): array
{
    $doctorId = require_doctor_id();
    $body = read_json_body();
    $appointmentId = int_in_range($body['appointment_id'] ?? null, 1, PHP_INT_MAX);
    $patientId = int_in_range($body['patient_id'] ?? null, 1, PHP_INT_MAX);
    $complaints = str_field($body, 'complaints');
    [$diagnoses, $prescriptions, $errors] = validate_visit($body);

    if ($appointmentId === null && $patientId === null) {
        $errors['patient_id'] = 'Не указан пациент';
    }
    if (mb_strlen($complaints) > 2000) {
        $errors['complaints'] = 'Жалобы — не длиннее 2000 символов';
    }
    fail_if_errors($errors);

    // Визит = несколько вставок в разные таблицы + смена статуса записи.
    // Транзакция гарантирует «всё или ничего»: не останется визита без диагнозов
    // или записи со статусом «состоялся», но без визита.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($appointmentId !== null) {
            // FOR UPDATE блокирует запись до конца транзакции: второй одновременный запрос
            // на ту же запись подождёт и увидит, что она уже «состоялась»
            $appointment = query(
                'SELECT id, patient_id, status, starts_at FROM appointments WHERE id = ? AND doctor_id = ? FOR UPDATE',
                [$appointmentId, $doctorId]
            )->fetch();
            if (!$appointment) {
                throw new HttpError(404, 'Запись на приём не найдена');
            }
            if ($appointment['status'] !== 'booked') {
                throw new HttpError(409, 'По этой записи приём уже проведён или она отменена');
            }
            if (substr($appointment['starts_at'], 0, 10) > date('Y-m-d')) {
                throw new HttpError(409, 'Нельзя провести приём, который назначен на будущий день');
            }
            $patientId = (int) $appointment['patient_id'];
        } else {
            require_own_patient($doctorId, $patientId);
        }

        query(
            'INSERT INTO medical_records (patient_id, doctor_id, appointment_id, visit_date, complaints) VALUES (?, ?, ?, NOW(), ?)',
            [$patientId, $doctorId, $appointmentId, $complaints === '' ? null : $complaints]
        );
        $recordId = (int) $pdo->lastInsertId();

        // Один подготовленный запрос выполняется много раз с разными данными
        $insertDiagnosis = $pdo->prepare('INSERT INTO diagnoses (record_id, icd_code, title, is_primary) VALUES (?, ?, ?, ?)');
        foreach ($diagnoses as $i => $d) {
            $insertDiagnosis->execute([$recordId, $d['icd_code'], $d['title'], $i === 0 ? 1 : 0]);
        }
        $insertPrescription = $pdo->prepare('INSERT INTO prescriptions (record_id, drug, dose, per_day, days) VALUES (?, ?, ?, ?, ?)');
        foreach ($prescriptions as $p) {
            $insertPrescription->execute([$recordId, $p['drug'], $p['dose'], $p['per_day'], $p['days']]);
        }

        if ($appointmentId !== null) {
            query("UPDATE appointments SET status = 'done' WHERE id = ?", [$appointmentId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    http_response_code(201);
    $records = load_records($patientId, $recordId);
    return ['record' => $records[0]];
}

// Проверка диагнозов и назначений из тела запроса.
// Возвращает [очищенные диагнозы, очищенные назначения, ошибки по полям].
function validate_visit(array $body): array
{
    $errors = [];
    $diagnoses = [];
    $prescriptions = [];

    $rawDiagnoses = is_array($body['diagnoses'] ?? null) ? $body['diagnoses'] : [];
    if (count($rawDiagnoses) < 1 || count($rawDiagnoses) > 10) {
        $errors['diagnoses'] = 'Укажите от 1 до 10 диагнозов';
    }
    foreach (array_slice($rawDiagnoses, 0, 10) as $i => $d) {
        $d = is_array($d) ? $d : [];
        $code = strtoupper(str_field($d, 'icd_code'));
        $title = str_field($d, 'title');
        if (!preg_match(ICD_PATTERN, $code)) {
            $errors["diagnoses.$i.icd_code"] = 'Код МКБ-10 в формате J06.9 или I10';
        }
        if (mb_strlen($title) < 2 || mb_strlen($title) > 255) {
            $errors["diagnoses.$i.title"] = 'Название диагноза — от 2 до 255 символов';
        }
        $diagnoses[] = ['icd_code' => $code, 'title' => $title];
    }

    $rawPrescriptions = is_array($body['prescriptions'] ?? null) ? $body['prescriptions'] : [];
    if (count($rawPrescriptions) > 20) {
        $errors['prescriptions'] = 'Не больше 20 назначений';
    }
    foreach (array_slice($rawPrescriptions, 0, 20) as $i => $p) {
        $p = is_array($p) ? $p : [];
        $drug = str_field($p, 'drug');
        $dose = str_field($p, 'dose');
        $perDay = int_in_range($p['per_day'] ?? null, 1, 6);
        $days = int_in_range($p['days'] ?? null, 1, 365);
        if (mb_strlen($drug) < 2 || mb_strlen($drug) > 150) {
            $errors["prescriptions.$i.drug"] = 'Название препарата — от 2 до 150 символов';
        }
        if ($dose === '' || mb_strlen($dose) > 50) {
            $errors["prescriptions.$i.dose"] = 'Укажите дозу (до 50 символов)';
        }
        if ($perDay === null) {
            $errors["prescriptions.$i.per_day"] = 'Приёмов в день — от 1 до 6';
        }
        if ($days === null) {
            $errors["prescriptions.$i.days"] = 'Длительность — от 1 до 365 дней';
        }
        $prescriptions[] = ['drug' => $drug, 'dose' => $dose, 'per_day' => $perDay, 'days' => $days];
    }
    return [$diagnoses, $prescriptions, $errors];
}

// Визиты пациента (новые первыми) с диагнозами и назначениями.
// Если указан $onlyRecordId — только этот визит.
//
// Три запроса вместо «запрос на каждый визит»: сначала все визиты, затем одним запросом
// все их диагнозы и одним — все назначения, и раскладываем их по визитам в PHP.
// Иначе для 30 визитов было бы 61 запрос к БД (так называемая проблема N+1).
function load_records(int $patientId, ?int $onlyRecordId = null): array
{
    $sql = 'SELECT r.id, r.visit_date, r.complaints, r.appointment_id,
                   d.id AS doctor_id, d.full_name AS doctor_name, d.specialty
              FROM medical_records r
              JOIN doctors d ON d.id = r.doctor_id
             WHERE r.patient_id = ?';
    $args = [$patientId];
    if ($onlyRecordId !== null) {
        $sql .= ' AND r.id = ?';
        $args[] = $onlyRecordId;
    }
    $records = query($sql . ' ORDER BY r.visit_date DESC, r.id DESC', $args)->fetchAll();
    if (!$records) {
        return [];
    }

    // Индекс «id визита → номер в массиве», чтобы быстро раскладывать диагнозы и назначения
    $byId = [];
    foreach ($records as $i => $record) {
        $records[$i]['diagnoses'] = [];
        $records[$i]['prescriptions'] = [];
        $byId[$record['id']] = $i;
    }
    $ids = array_keys($byId);
    // Плейсхолдеры для IN (?, ?, ?) — по одному на каждый id. В SQL попадают только знаки «?»,
    // сами значения передаются отдельно, как и везде.
    $in = implode(', ', array_fill(0, count($ids), '?'));

    $diagnoses = query(
        "SELECT record_id, icd_code, title, is_primary FROM diagnoses WHERE record_id IN ($in) ORDER BY is_primary DESC, id",
        $ids
    )->fetchAll();
    foreach ($diagnoses as $d) {
        $records[$byId[$d['record_id']]]['diagnoses'][] = [
            'icd_code' => $d['icd_code'], 'title' => $d['title'], 'is_primary' => (bool) $d['is_primary'],
        ];
    }
    $prescriptions = query(
        "SELECT record_id, drug, dose, per_day, days FROM prescriptions WHERE record_id IN ($in) ORDER BY id",
        $ids
    )->fetchAll();
    foreach ($prescriptions as $p) {
        $recordId = $p['record_id'];
        unset($p['record_id']);
        $records[$byId[$recordId]]['prescriptions'][] = $p;
    }
    return $records;
}
