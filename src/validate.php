<?php
// Функции валидации. Каждая возвращает текст ошибки или null, если значение корректно.
// Пример в обработчике:
//   $errors = [];
//   if ($e = validate_iin($iin)) { $errors['iin'] = $e; }
//   fail_if_errors($errors); // если есть ошибки — ответ 422 со списком по полям

declare(strict_types=1);

function fail_if_errors(array $errors): void
{
    if ($errors) {
        throw new HttpError(422, 'Проверьте правильность заполнения полей', $errors);
    }
}

// ФИО: 2–150 символов, только буквы (любого алфавита, включая казахские), пробел, дефис, точка, апостроф.
// Флаг u — строка в UTF-8, \p{L} — любая буква Unicode.
function validate_full_name(string $name): ?string
{
    $length = mb_strlen($name);
    if ($length < 2 || $length > 150) {
        return 'ФИО должно содержать от 2 до 150 символов';
    }
    if (!preg_match("/^[\p{L}][\p{L} .'\-]*$/u", $name)) {
        return 'ФИО может содержать только буквы, пробелы, дефис и точку';
    }
    return null;
}

// Контрольная цифра ИИН (12-я цифра).
// Сумма первых 11 цифр с весами 1..11 по модулю 11; если получилось 10 —
// считаем ещё раз с весами 3..11,1,2; если снова 10 — такой ИИН не выдаётся.
function iin_check_digit(string $first11): ?int
{
    $sum = static function (array $weights) use ($first11): int {
        $total = 0;
        foreach ($weights as $i => $weight) {
            $total += (int) $first11[$i] * $weight;
        }
        return $total % 11;
    };
    $check = $sum([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]);
    if ($check === 10) {
        $check = $sum([3, 4, 5, 6, 7, 8, 9, 10, 11, 1, 2]);
    }
    return $check === 10 ? null : $check;
}

// ИИН: 12 цифр и верная контрольная цифра
function validate_iin(string $iin): ?string
{
    if (!preg_match('/^\d{12}$/', $iin)) {
        return 'ИИН должен состоять из 12 цифр';
    }
    if (iin_check_digit(substr($iin, 0, 11)) !== (int) $iin[11]) {
        return 'Неверный ИИН: не сходится контрольная цифра';
    }
    return null;
}

// ИИН соответствует дате рождения и полу?
// Цифры 1–6 — дата рождения ГГММДД, 7-я — век и пол: 3/4 — 1900-е (муж./жен.), 5/6 — 2000-е.
function validate_iin_matches(string $iin, string $birthDate, string $gender): ?string
{
    $centuryGender = (int) $iin[6];
    $centuries = [3 => 1900, 4 => 1900, 5 => 2000, 6 => 2000];
    if (!isset($centuries[$centuryGender])) {
        return 'Неверный ИИН: 7-я цифра должна быть от 3 до 6';
    }
    $year = $centuries[$centuryGender] + (int) substr($iin, 0, 2);
    $iinDate = sprintf('%04d-%s-%s', $year, substr($iin, 2, 2), substr($iin, 4, 2));
    if ($iinDate !== $birthDate) {
        return 'ИИН не совпадает с датой рождения';
    }
    $iinGender = $centuryGender % 2 === 1 ? 'M' : 'F'; // нечётная — мужской
    if ($iinGender !== $gender) {
        return 'ИИН не совпадает с указанным полом';
    }
    return null;
}

// Целое число в диапазоне [min, max] или null. Принимает число 5 и строку "5", но не 5.5 и не "5abc".
function int_in_range(mixed $value, int $min, int $max): ?int
{
    $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    return $int === false ? null : $int;
}

// Дата-время в формате ГГГГ-ММ-ДД ЧЧ:ММ:СС, существующее в календаре
function is_valid_datetime(string $value): bool
{
    $d = DateTime::createFromFormat('!Y-m-d H:i:s', $value);
    return $d !== false && $d->format('Y-m-d H:i:s') === $value;
}

// Дата в формате ГГГГ-ММ-ДД, существующая в календаре (не 2025-02-30)
function is_valid_date(string $date): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

// Дата рождения: корректная дата, не в будущем, возраст не больше 120 лет
function validate_birth_date(string $date): ?string
{
    if (!is_valid_date($date)) {
        return 'Укажите дату рождения в формате ГГГГ-ММ-ДД';
    }
    if ($date > date('Y-m-d')) {
        return 'Дата рождения не может быть в будущем';
    }
    if ($date < date('Y-m-d', strtotime('-120 years'))) {
        return 'Проверьте год рождения';
    }
    return null;
}

function validate_gender(string $gender): ?string
{
    return in_array($gender, ['M', 'F'], true) ? null : 'Укажите пол';
}

// Телефон Казахстана → единый формат +7XXXXXXXXXX или null, если номер некорректен.
// Принимает «+7 701 123-45-67», «8 (701) 1234567» и т.п.
function normalize_phone(string $phone): ?string
{
    $digits = preg_replace('/\D/', '', $phone); // оставляем только цифры
    if (strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')) {
        return '+7' . substr($digits, 1);
    }
    return null;
}

// Пароль: 8–72 символа, хотя бы одна буква и одна цифра.
// Ограничение 72: алгоритм bcrypt (password_hash) учитывает только первые 72 байта.
function validate_password(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Пароль должен быть не короче 8 символов';
    }
    if (strlen($password) > 72) {
        return 'Пароль слишком длинный (максимум 72 символа)';
    }
    if (!preg_match('/\p{L}/u', $password) || !preg_match('/\d/', $password)) {
        return 'Пароль должен содержать хотя бы одну букву и одну цифру';
    }
    return null;
}

// Логин сотрудника: 3–50 символов, латиница в нижнем регистре, цифры, точка, дефис, подчёркивание.
// Только из цифр нельзя — такие логины у пациентов (ИИН).
function validate_login(string $login): ?string
{
    if (!preg_match('/^[a-z0-9._-]{3,50}$/', $login)) {
        return 'Логин: 3–50 символов — латинские буквы, цифры, точка, дефис';
    }
    if (ctype_digit($login)) {
        return 'Логин не может состоять только из цифр';
    }
    return null;
}

// Время в формате ЧЧ:ММ (00:00–23:59)
function is_valid_time(string $time): bool
{
    return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time);
}
