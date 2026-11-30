<?php
// Генератор тестовых данных: создаёт файл sql/seed.sql.
// Запуск: php scripts/make_seed.php
//
// Зачем генератор, а не готовый SQL руками:
//  - пароли должны храниться как password_hash(), а посчитать хеш может только PHP;
//  - у ИИН есть контрольная цифра, её удобнее вычислять кодом;
//  - 30 пациентов и сотни приёмов руками писать долго и легко ошибиться.
//
// Итоговый seed.sql — обычный SQL, его можно импортировать через phpMyAdmin на хостинге (там нет консоли).
// Даты в нём записаны относительно дня импорта (CURDATE() - INTERVAL 5 DAY), поэтому
// после импорта в день защиты у демо-врача будут записи «на сегодня», а у пациентов — будущие приёмы.
// Упрощение: день недели прошлых/будущих приёмов не сверяется с расписанием врача
// (при генерации неизвестно, в какой день недели будет импорт). Для демо это не мешает.

declare(strict_types=1);

// ---------- Настройки ----------
mt_srand(2026);          // фиксированное зерно: при каждом запуске одни и те же люди
const PATIENTS    = 30;
const PAST_DAYS   = 30;  // приёмы за последний месяц
const FUTURE_DAYS = 7;   // и на ближайшую неделю
const PAST_FILL   = 0.08; // доля занятых слотов в прошлом
const FUTURE_FILL = 0.10; // и в будущем

// Демо-учётки. Пароли намеренно простые: это тестовые данные, не для реальной работы.
const PASS_ADMIN   = 'admin2026';
const PASS_DOCTOR  = 'doctor2026';
const PASS_PATIENT = 'patient2026';

// ---------- Справочники ----------
$maleNames   = ['Арман', 'Ерлан', 'Нурлан', 'Данияр', 'Асхат', 'Тимур', 'Бауыржан', 'Алибек', 'Руслан', 'Мирас', 'Санжар', 'Дмитрий', 'Сергей', 'Айбек'];
$femaleNames = ['Айгерим', 'Динара', 'Асель', 'Жанна', 'Камила', 'Мадина', 'Алия', 'Гульнара', 'Сауле', 'Ольга', 'Елена', 'Анна', 'Аружан', 'Томирис'];
// Фамилии в мужской форме; женская форма получается добавлением «а» (кроме «Ким»)
$surnames    = ['Ахметов', 'Сейткалиев', 'Жумабаев', 'Нурланов', 'Касымов', 'Оспанов', 'Абдрахманов', 'Ибраимов', 'Тулегенов',
                'Есенов', 'Смагулов', 'Иванов', 'Петров', 'Ким', 'Сарсенбаев', 'Кенжебеков', 'Омаров', 'Кузнецов', 'Байжанов'];
$streets     = ['Кенесары', 'Абая', 'Сарыарка', 'Туран', 'Мангилик Ел', 'Республики', 'Сыганак', 'Достык'];
$allergens   = ['пенициллин', 'аспирин', 'лактоза', 'пыльца растений', 'орехи', 'йод'];
$bloodTypes  = ['O+', 'O+', 'O+', 'A+', 'A+', 'A+', 'B+', 'B+', 'AB+', 'O-', 'A-', 'B-']; // повторы = примерная частота

// Отделения: название, специальность врачей, этаж (для номера кабинета)
$departments = [
    ['Терапия', 'терапевт', 1],
    ['Кардиология', 'кардиолог', 2],
    ['Неврология', 'невролог', 3],
    ['Пульмонология', 'пульмонолог', 3],
    ['Хирургия', 'хирург', 4],
    ['Эндокринология', 'эндокринолог', 2],
];
// Сколько врачей в каждом отделении (по индексу $departments). Всего 10.
$doctorsPerDepartment = [3, 2, 1, 1, 2, 1];

// Типичные диагнозы МКБ-10, жалобы и препараты по специальности
$bySpecialty = [
    'терапевт' => [
        'diagnoses'  => [['J06.9', 'Острая инфекция верхних дыхательных путей неуточнённая'], ['K29.7', 'Гастрит неуточнённый'],
                         ['D50.9', 'Железодефицитная анемия неуточнённая'], ['J20.9', 'Острый бронхит неуточнённый'], ['I10', 'Эссенциальная (первичная) гипертензия']],
        'complaints' => ['Температура, боль в горле', 'Боль в эпигастрии после еды', 'Слабость, быстрая утомляемость', 'Кашель с мокротой', 'Головная боль, повышенное давление'],
        'drugs'      => [['Парацетамол', '500 мг'], ['Омепразол', '20 мг'], ['Железа сульфат', '325 мг'], ['Амброксол', '30 мг'], ['Лизиноприл', '10 мг']],
    ],
    'кардиолог' => [
        'diagnoses'  => [['I10', 'Эссенциальная (первичная) гипертензия'], ['I20.8', 'Другие формы стенокардии'], ['I25.1', 'Атеросклеротическая болезнь сердца'],
                         ['I48', 'Фибрилляция и трепетание предсердий'], ['I50.0', 'Застойная сердечная недостаточность']],
        'complaints' => ['Давящая боль за грудиной при нагрузке', 'Повышенное давление, головная боль', 'Перебои в работе сердца', 'Одышка при подъёме по лестнице', 'Отёки ног к вечеру'],
        'drugs'      => [['Лизиноприл', '10 мг'], ['Бисопролол', '5 мг'], ['Аторвастатин', '20 мг'], ['Ацетилсалициловая кислота', '75 мг'], ['Амлодипин', '5 мг']],
    ],
    'невролог' => [
        'diagnoses'  => [['G43.9', 'Мигрень неуточнённая'], ['M54.5', 'Боль внизу спины'], ['G44.2', 'Головная боль напряжённого типа'],
                         ['G47.0', 'Нарушения засыпания и поддержания сна']],
        'complaints' => ['Приступы сильной головной боли', 'Боль в пояснице, отдаёт в ногу', 'Головокружение, шум в ушах', 'Плохой сон'],
        'drugs'      => [['Ибупрофен', '400 мг'], ['Суматриптан', '50 мг'], ['Мелоксикам', '7.5 мг'], ['Мелатонин', '3 мг']],
    ],
    'пульмонолог' => [
        'diagnoses'  => [['J18.9', 'Пневмония неуточнённая'], ['J45.9', 'Астма неуточнённая'], ['J44.9', 'Хроническая обструктивная болезнь лёгких неуточнённая'],
                         ['J42', 'Хронический бронхит неуточнённый'], ['J30.4', 'Аллергический ринит неуточнённый']],
        'complaints' => ['Кашель и температура несколько дней', 'Приступы удушья ночью', 'Одышка, хронический кашель', 'Кашель по утрам', 'Заложенность носа весной'],
        'drugs'      => [['Амоксициллин/клавуланат', '875 мг'], ['Сальбутамол', '100 мкг'], ['Будесонид', '200 мкг'], ['Тиотропий', '18 мкг'], ['Цетиризин', '10 мг']],
    ],
    'хирург' => [
        'diagnoses'  => [['K40.9', 'Односторонняя паховая грыжа без непроходимости'], ['K80.2', 'Камни желчного пузыря без холецистита'],
                         ['L02.4', 'Абсцесс кожи, фурункул и карбункул конечности'], ['S52.5', 'Перелом нижнего конца лучевой кости']],
        'complaints' => ['Выпячивание в паховой области', 'Боль в правом подреберье после жирной пищи', 'Болезненное уплотнение на коже', 'Травма запястья при падении'],
        'drugs'      => [['Цефтриаксон', '1 г'], ['Кеторолак', '10 мг'], ['Урсодезоксихолевая кислота', '250 мг'], ['Амоксициллин', '500 мг']],
    ],
    'эндокринолог' => [
        'diagnoses'  => [['E11.9', 'Сахарный диабет 2 типа без осложнений'], ['E03.9', 'Гипотиреоз неуточнённый'], ['E66.0', 'Ожирение, обусловленное избыточным поступлением энергетических ресурсов'],
                         ['E05.0', 'Тиреотоксикоз с диффузным зобом']],
        'complaints' => ['Сухость во рту, жажда', 'Слабость, зябкость, набор веса', 'Избыточный вес, одышка', 'Сердцебиение, потливость, похудение'],
        'drugs'      => [['Метформин', '850 мг'], ['Левотироксин', '50 мкг'], ['Тиамазол', '10 мг'], ['Гликлазид', '60 мг']],
    ],
];
$reasons = ['Плановый осмотр', 'Повторный приём', 'Ухудшение самочувствия', 'Консультация', 'Получить результаты анализов', null];

// ---------- Вспомогательные функции ----------
function pick(array $items)
{
    return $items[mt_rand(0, count($items) - 1)];
}

function chance(float $p): bool
{
    return mt_rand() / mt_getrandmax() < $p;
}

// Значение для SQL: строка в кавычках (с экранированием), число как есть, null → NULL.
// Здесь склейка допустима: данные наши, а не от пользователя. В приложении — только подготовленные запросы.
function q($value): string
{
    if ($value === null) {
        return 'NULL';
    }
    if (is_int($value)) {
        return (string) $value;
    }
    return "'" . str_replace(['\\', "'"], ['\\\\', "''"], (string) $value) . "'";
}

// Дата-время относительно дня импорта: смещение в днях и время 'HH:MM'
function relDateTime(int $dayOffset, string $time): string
{
    $sign = $dayOffset < 0 ? '-' : '+';
    return sprintf("TIMESTAMP(CURDATE() %s INTERVAL %d DAY, '%s:00')", $sign, abs($dayOffset), $time);
}

// Многострочный INSERT: INSERT INTO t (a, b) VALUES (...), (...);
function insertSql(string $table, array $columns, array $rows): string
{
    $lines = array_map(fn ($row) => '    (' . implode(', ', $row) . ')', $rows);
    return "INSERT INTO $table (" . implode(', ', $columns) . ") VALUES\n" . implode(",\n", $lines) . ";\n\n";
}

// Контрольная цифра ИИН: сумма цифр с весами 1..11 по модулю 11;
// если вышло 10 — повторить с весами 3..11,1,2; если снова 10 — такой номер не выдаётся (null).
function iinCheckDigit(string $first11): ?int
{
    $calc = function (array $weights) use ($first11): int {
        $sum = 0;
        for ($i = 0; $i < 11; $i++) {
            $sum += (int) $first11[$i] * $weights[$i];
        }
        return $sum % 11;
    };
    $check = $calc([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
    if ($check === 10) {
        $check = $calc([3, 4, 5, 6, 7, 8, 9, 10, 11, 1, 2]);
    }
    return $check === 10 ? null : $check;
}

// ИИН: ГГММДД + цифра века и пола (3/4 — 1900-е муж./жен., 5/6 — 2000-е) + 4 цифры номера + контрольная
function makeIin(string $birthDate, string $gender, int &$serial): string
{
    [$y, $m, $d] = explode('-', $birthDate);
    $centuryGender = ((int) $y >= 2000 ? 5 : 3) + ($gender === 'F' ? 1 : 0);
    while (true) {
        $first11 = substr($y, 2) . $m . $d . $centuryGender . sprintf('%04d', $serial++);
        $check = iinCheckDigit($first11);
        if ($check !== null) {
            return $first11 . $check;
        }
    }
}

function fullName(string $surname, string $first, string $gender): string
{
    if ($gender === 'F' && $surname !== 'Ким') {
        $surname .= 'а';
    }
    return "$surname $first";
}

// Слоты по 30 минут с 09:00 до 16:30 (последний приём начинается в 16:30, заканчивается в 17:00)
$slots = [];
for ($minutes = 9 * 60; $minutes < 17 * 60; $minutes += 30) {
    $slots[] = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

// ---------- Генерация ----------
$users = [];        // строки для INSERT INTO users
$doctorRows = [];
$scheduleRows = [];
$patientRows = [];
$userId = 0;

// Администратор
$users[] = [++$userId, q('admin'), q(password_hash(PASS_ADMIN, PASSWORD_DEFAULT)), q('admin')];

// Отделения и врачи
$departmentRows = [];
$doctors = [];      // [id, specialty] — для генерации приёмов
$heads = [];        // department_id => id заведующего
$doctorId = 0;
foreach ($departments as $i => [$depName, $specialty, $floor]) {
    $depId = $i + 1;
    $departmentRows[] = [$depId, q($depName)];
    for ($k = 0; $k < $doctorsPerDepartment[$i]; $k++) {
        $doctorId++;
        $gender = chance(0.5) ? 'M' : 'F';
        $name = fullName(pick($surnames), pick($gender === 'M' ? $maleNames : $femaleNames), $gender);
        // Первый врач — демо-учётка «doctor», остальные doctor2 … doctor10
        $login = $doctorId === 1 ? 'doctor' : 'doctor' . $doctorId;
        $users[] = [++$userId, q($login), q(password_hash(PASS_DOCTOR, PASSWORD_DEFAULT)), q('doctor')];
        $cabinet = $floor . sprintf('%02d', $doctorId);
        $doctorRows[] = [$doctorId, $userId, q($name), q($specialty), $depId, q($cabinet)];
        $doctors[] = ['id' => $doctorId, 'specialty' => $specialty];
        $heads[$depId] ??= $doctorId; // заведующий — первый врач отделения

        // Расписание: демо-врач работает каждый день (чтобы в любой день защиты были слоты),
        // остальные — пн–пт, часть ещё и в субботу
        $lastDay = $doctorId === 1 ? 7 : (chance(0.4) ? 6 : 5);
        $startHour = $doctorId === 1 ? 9 : pick([9, 9, 10]);
        for ($weekday = 1; $weekday <= $lastDay; $weekday++) {
            $from = sprintf('%02d:00:00', $startHour);
            $to = $weekday === 6 ? sprintf('%02d:00:00', $startHour + 4) : sprintf('%02d:00:00', $startHour + 8);
            $scheduleRows[] = [$doctorId, $weekday, q($from), q($to), 30];
        }
    }
}

// Пациенты. Первый — демо-пациент (логин = его ИИН).
$iinSerial = 1000;
$demoPatientIin = '';
for ($p = 1; $p <= PATIENTS; $p++) {
    $gender = chance(0.5) ? 'M' : 'F';
    $name = fullName(pick($surnames), pick($gender === 'M' ? $maleNames : $femaleNames), $gender);
    $birth = sprintf('%04d-%02d-%02d', mt_rand(1950, 2008), mt_rand(1, 12), mt_rand(1, 28));
    $iin = makeIin($birth, $gender, $iinSerial);
    if ($p === 1) {
        $demoPatientIin = $iin;
    }
    $users[] = [++$userId, q($iin), q(password_hash(PASS_PATIENT, PASSWORD_DEFAULT)), q('patient')];
    $phone = '+77' . pick(['01', '02', '05', '07', '47', '77']) . sprintf('%07d', mt_rand(0, 9999999));
    $email = chance(0.7) ? 'patient' . $p . '@example.com' : null;
    $address = 'г. Астана, ул. ' . pick($streets) . ', д. ' . mt_rand(1, 120) . ', кв. ' . mt_rand(1, 200);
    $allergies = chance(0.3) ? pick($allergens) : null;
    $patientRows[] = [$p, $userId, q($name), q($iin), q($birth), q($gender), q(pick($bloodTypes)), q($phone), q($email), q($address), q($allergies)];
}

// Приёмы, визиты, диагнозы, назначения
$appointmentRows = [];
$recordRows = [];
$diagnosisRows = [];
$prescriptionRows = [];
$appointmentId = 0;
$recordId = 0;
$busy = []; // занятые слоты: "d<врач>|день|время" и "p<пациент>|день|время" — чтобы не нарушить UNIQUE

// Добавить приём; для прошедших — сразу визит с диагнозами и назначениями
$addAppointment = function (int $doctorIdx, int $patientId, int $day, string $time, string $status)
    use (&$appointmentRows, &$recordRows, &$diagnosisRows, &$prescriptionRows, &$appointmentId, &$recordId, &$busy, $doctors, $bySpecialty, $reasons): bool {
    $doctor = $doctors[$doctorIdx];
    $dKey = "d{$doctor['id']}|$day|$time";
    $pKey = "p$patientId|$day|$time";
    if (isset($busy[$dKey]) || isset($busy[$pKey])) {
        return false;
    }
    if ($status !== 'cancelled') { // отменённые слот не занимают (как active_slot в схеме)
        $busy[$dKey] = $busy[$pKey] = true;
    }
    $startsAt = relDateTime($day, $time);
    // created_at — за несколько дней до приёма (но не позже сегодняшнего дня)
    $createdAt = sprintf('CURDATE() - INTERVAL %d DAY', max(0, -$day) + mt_rand(1, 7));
    $appointmentRows[] = [++$appointmentId, $patientId, $doctor['id'], $startsAt, q($status), q(pick($reasons)), $createdAt];

    if ($status === 'done') {
        $data = $bySpecialty[$doctor['specialty']];
        $recordRows[] = [++$recordId, $patientId, $doctor['id'], $appointmentId, $startsAt, q(pick($data['complaints']))];
        // 1 основной диагноз + иногда сопутствующий (другой)
        $diagIdx = array_rand($data['diagnoses']);
        [$code, $title] = $data['diagnoses'][$diagIdx];
        $diagnosisRows[] = [$recordId, q($code), q($title), 1];
        if (chance(0.3)) {
            $otherIdx = ($diagIdx + 1) % count($data['diagnoses']);
            [$code, $title] = $data['diagnoses'][$otherIdx];
            $diagnosisRows[] = [$recordId, q($code), q($title), 0];
        }
        // 1–3 разных препарата
        $drugKeys = (array) array_rand($data['drugs'], mt_rand(1, min(3, count($data['drugs']))));
        foreach ($drugKeys as $key) {
            [$drug, $dose] = $data['drugs'][$key];
            $prescriptionRows[] = [$recordId, q($drug), q($dose), mt_rand(1, 3), pick([5, 7, 10, 14, 30])];
        }
    }
    return true;
};

$doctorCount = count($doctors);

// Сначала демо-сценарии, чтобы они точно попали в данные:
// у демо-врача (индекс 0) — 4 записи на сегодня; у демо-пациента (id 1) — история и будущие приёмы.
foreach (['10:00', '11:30', '14:00', '15:30'] as $i => $time) {
    $addAppointment(0, $i === 0 ? 1 : mt_rand(2, PATIENTS), 0, $time, 'booked');
}
$addAppointment(0, 1, -20, '10:00', 'done');
$addAppointment(1, 1, -12, '11:00', 'done');   // второй терапевт
$addAppointment(3, 1, -5, '09:30', 'done');    // кардиолог
$addAppointment(5, 1, -3, '12:00', 'cancelled');
$addAppointment(5, 1, 2, '10:30', 'booked');
$addAppointment(9, 1, 4, '15:00', 'booked');   // эндокринолог

// Прошлый месяц: у каждого врача занята часть слотов (PAST_FILL)
for ($day = -PAST_DAYS; $day <= -1; $day++) {
    for ($d = 0; $d < $doctorCount; $d++) {
        foreach ($slots as $time) {
            if (chance(PAST_FILL)) {
                // 85% приёмов состоялись, 15% отменены
                $addAppointment($d, mt_rand(1, PATIENTS), $day, $time, chance(0.85) ? 'done' : 'cancelled');
            }
        }
    }
}

// Ближайшая неделя: часть слотов уже занята (FUTURE_FILL)
for ($day = 1; $day <= FUTURE_DAYS; $day++) {
    for ($d = 0; $d < $doctorCount; $d++) {
        foreach ($slots as $time) {
            if (chance(FUTURE_FILL)) {
                $addAppointment($d, mt_rand(1, PATIENTS), $day, $time, 'booked');
            }
        }
    }
}

// ---------- Запись файла ----------
$sql = "-- Тестовые данные Smart Hospital. Файл СГЕНЕРИРОВАН: php scripts/make_seed.php — не правьте вручную.\n"
     . "-- Импортировать после sql/schema.sql. Скрипт очищает таблицы проекта перед вставкой.\n"
     . "--\n"
     . "-- Демо-учётки:\n"
     . "--   администратор: admin / " . PASS_ADMIN . "\n"
     . "--   врач:          doctor / " . PASS_DOCTOR . "  (остальные врачи: doctor2 … doctor10, тот же пароль)\n"
     . "--   пациент:       $demoPatientIin / " . PASS_PATIENT . "  (логин пациента — ИИН; у всех пациентов тот же пароль)\n\n"
     . "SET NAMES utf8mb4;\n"
     . "SET FOREIGN_KEY_CHECKS = 0;\n";
foreach (['prescriptions', 'diagnoses', 'medical_records', 'appointments', 'patients', 'doctor_schedules', 'doctors', 'departments', 'users'] as $table) {
    $sql .= "TRUNCATE TABLE $table;\n";
}
$sql .= "SET FOREIGN_KEY_CHECKS = 1;\n\n";

$sql .= insertSql('users', ['id', 'login', 'password_hash', 'role'], $users);
$sql .= insertSql('departments', ['id', 'name'], $departmentRows);
$sql .= insertSql('doctors', ['id', 'user_id', 'full_name', 'specialty', 'department_id', 'cabinet'], $doctorRows);
foreach ($heads as $depId => $headId) {
    $sql .= "UPDATE departments SET head_doctor_id = $headId WHERE id = $depId;\n";
}
$sql .= "\n";
$sql .= insertSql('doctor_schedules', ['doctor_id', 'weekday', 'time_from', 'time_to', 'slot_minutes'], $scheduleRows);
$sql .= insertSql('patients', ['id', 'user_id', 'full_name', 'iin', 'birth_date', 'gender', 'blood_type', 'phone', 'email', 'address', 'allergies'], $patientRows);
$sql .= insertSql('appointments', ['id', 'patient_id', 'doctor_id', 'starts_at', 'status', 'reason', 'created_at'], $appointmentRows);
$sql .= insertSql('medical_records', ['id', 'patient_id', 'doctor_id', 'appointment_id', 'visit_date', 'complaints'], $recordRows);
$sql .= insertSql('diagnoses', ['record_id', 'icd_code', 'title', 'is_primary'], $diagnosisRows);
$sql .= insertSql('prescriptions', ['record_id', 'drug', 'dose', 'per_day', 'days'], $prescriptionRows);

$target = __DIR__ . '/../sql/seed.sql';
file_put_contents($target, $sql);

printf(
    "Готово: %s\nПользователей: %d, врачей: %d, пациентов: %d, приёмов: %d, визитов: %d, диагнозов: %d, назначений: %d\nДемо-пациент: %s\n",
    realpath($target), count($users), count($doctorRows), count($patientRows), count($appointmentRows),
    count($recordRows), count($diagnosisRows), count($prescriptionRows), $demoPatientIin
);
