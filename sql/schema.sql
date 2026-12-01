-- Smart Hospital — схема базы данных (MySQL 8 / MariaDB 10.4+).
-- Движок InnoDB (нужен для внешних ключей и транзакций), кодировка utf8mb4 (кириллица, казахские буквы).
--
-- Импорт: локально  — mysql -u root smart_hospital < sql/schema.sql
--         хостинг   — phpMyAdmin → выбрать базу → «Импорт».
-- ВНИМАНИЕ: скрипт удаляет существующие таблицы проекта и создаёт их заново.
-- CREATE DATABASE здесь нет специально: на InfinityFree базу создают в панели, а имя задаёт хостинг.

SET NAMES utf8mb4;
-- Отключаем проверку внешних ключей на время пересоздания таблиц,
-- иначе DROP упадёт из-за связей между таблицами (в т.ч. циклической departments ↔ doctors).
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS prescriptions;
DROP TABLE IF EXISTS diagnoses;
DROP TABLE IF EXISTS medical_records;
DROP TABLE IF EXISTS appointments;
DROP TABLE IF EXISTS patients;
DROP TABLE IF EXISTS doctor_schedules;
DROP TABLE IF EXISTS doctors;
DROP TABLE IF EXISTS departments;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- Учётные записи всех ролей. Логин пациента = его ИИН.
-- ---------------------------------------------------------------------------
CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    login         VARCHAR(50)  NOT NULL,
    password_hash VARCHAR(255) NOT NULL,              -- результат password_hash(), не сам пароль
    role          ENUM('patient', 'doctor', 'admin') NOT NULL,
    is_blocked    TINYINT(1)   NOT NULL DEFAULT 0,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_login (login),
    KEY idx_users_role (role),                        -- фильтр по роли в админке
    CONSTRAINT chk_users_blocked CHECK (is_blocked IN (0, 1))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Отделения. Внешний ключ на заведующего добавляется ниже (после создания doctors),
-- потому что таблицы ссылаются друг на друга.
-- ---------------------------------------------------------------------------
CREATE TABLE departments (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name           VARCHAR(100) NOT NULL,
    head_doctor_id INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_departments_name (name)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Врачи. Один пользователь — максимум один профиль врача (UNIQUE user_id).
-- ---------------------------------------------------------------------------
CREATE TABLE doctors (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       INT UNSIGNED NOT NULL,
    full_name     VARCHAR(150) NOT NULL,
    specialty     VARCHAR(100) NOT NULL,
    department_id INT UNSIGNED NULL,
    cabinet       VARCHAR(10)  NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_doctors_user (user_id),
    KEY idx_doctors_specialty (specialty),            -- выбор «специальность → врач» при записи
    -- Удалили пользователя — удаляется и профиль врача.
    -- Но если у врача есть записи/визиты, их внешние ключи (RESTRICT) не дадут удалить: историю не теряем.
    CONSTRAINT fk_doctors_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    -- Удалили отделение — врач остаётся, просто без отделения
    CONSTRAINT fk_doctors_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

ALTER TABLE departments
    ADD CONSTRAINT fk_departments_head FOREIGN KEY (head_doctor_id) REFERENCES doctors (id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- Расписание врача: по одному интервалу на день недели (1 = понедельник … 7 = воскресенье).
-- Из него сервер нарезает слоты по slot_minutes минут.
-- ---------------------------------------------------------------------------
CREATE TABLE doctor_schedules (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    doctor_id    INT UNSIGNED NOT NULL,
    weekday      TINYINT UNSIGNED NOT NULL,
    time_from    TIME NOT NULL,
    time_to      TIME NOT NULL,
    slot_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    PRIMARY KEY (id),
    UNIQUE KEY uq_schedule_day (doctor_id, weekday),  -- один интервал на день
    CONSTRAINT fk_schedules_doctor FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE CASCADE,
    CONSTRAINT chk_schedules_weekday CHECK (weekday BETWEEN 1 AND 7),
    CONSTRAINT chk_schedules_time CHECK (time_from < time_to),
    CONSTRAINT chk_schedules_slot CHECK (slot_minutes BETWEEN 10 AND 120)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Пациенты.
-- ---------------------------------------------------------------------------
CREATE TABLE patients (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    full_name  VARCHAR(150) NOT NULL,
    iin        CHAR(12)     NOT NULL,
    birth_date DATE         NOT NULL,
    gender     ENUM('M', 'F') NOT NULL,
    blood_type ENUM('O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-') NULL,
    phone      VARCHAR(20)  NULL,
    email      VARCHAR(100) NULL,
    address    VARCHAR(255) NULL,
    allergies  TEXT         NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_patients_user (user_id),
    UNIQUE KEY uq_patients_iin (iin),
    KEY idx_patients_name (full_name),                -- поиск по началу ФИО: LIKE 'Ахмет%'
    CONSTRAINT fk_patients_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT chk_patients_iin CHECK (iin REGEXP '^[0-9]{12}$')
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Записи на приём.
--
-- Защита от двойной записи сделана на уровне БД, а не только в PHP-коде:
-- даже если два запроса придут одновременно, второй INSERT упадёт с ошибкой дубликата.
--
-- Почему не просто UNIQUE (doctor_id, starts_at): тогда отменённая запись навсегда
-- «занимала» бы слот, и на это время никто не смог бы записаться снова.
-- Поэтому есть вычисляемый столбец active_slot: для активных записей он равен starts_at,
-- для отменённых — NULL. А в UNIQUE-индексе NULL-значения между собой не конфликтуют.
-- ---------------------------------------------------------------------------
CREATE TABLE appointments (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    patient_id  INT UNSIGNED NOT NULL,
    doctor_id   INT UNSIGNED NOT NULL,
    starts_at   DATETIME     NOT NULL,
    status      ENUM('booked', 'done', 'cancelled') NOT NULL DEFAULT 'booked',
    reason      VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    active_slot DATETIME AS (IF(status = 'cancelled', NULL, starts_at)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_appointments_doctor_slot (doctor_id, active_slot),   -- у врача один пациент на слот
    UNIQUE KEY uq_appointments_patient_slot (patient_id, active_slot), -- пациент не в двух местах сразу
    KEY idx_appointments_doctor_time (doctor_id, starts_at),           -- «записи врача на сегодня»
    KEY idx_appointments_patient_time (patient_id, starts_at),         -- «мои записи»
    CONSTRAINT fk_appointments_patient FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_doctor FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Медкарта: один визит. Привязка к записи необязательна (appointment_id может быть NULL),
-- но одна запись — максимум один визит (UNIQUE).
-- ---------------------------------------------------------------------------
CREATE TABLE medical_records (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    patient_id     INT UNSIGNED NOT NULL,
    doctor_id      INT UNSIGNED NOT NULL,
    appointment_id INT UNSIGNED NULL,
    visit_date     DATETIME     NOT NULL,
    complaints     TEXT         NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_records_appointment (appointment_id),
    KEY idx_records_patient_date (patient_id, visit_date),
    KEY idx_records_doctor (doctor_id),
    CONSTRAINT fk_records_patient FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT,
    CONSTRAINT fk_records_doctor FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
    CONSTRAINT fk_records_appointment FOREIGN KEY (appointment_id) REFERENCES appointments (id) ON DELETE SET NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Диагнозы визита (код МКБ-10, например J06.9). Удалили визит — удаляются и диагнозы (CASCADE).
-- ---------------------------------------------------------------------------
CREATE TABLE diagnoses (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_id  INT UNSIGNED NOT NULL,
    icd_code   VARCHAR(10)  NOT NULL,
    title      VARCHAR(255) NOT NULL,
    is_primary TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_diagnoses_record (record_id),
    KEY idx_diagnoses_icd (icd_code),                 -- статистика «топ диагнозов»
    CONSTRAINT fk_diagnoses_record FOREIGN KEY (record_id) REFERENCES medical_records (id) ON DELETE CASCADE,
    -- Формат МКБ-10: буква, две цифры, необязательно точка и 1–2 цифры (I10, J06.9, I25.10)
    CONSTRAINT chk_diagnoses_icd CHECK (icd_code REGEXP '^[A-Z][0-9]{2}([.][0-9]{1,2})?$'),
    CONSTRAINT chk_diagnoses_primary CHECK (is_primary IN (0, 1))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Назначения визита (препарат, доза, раз в день, сколько дней).
-- ---------------------------------------------------------------------------
CREATE TABLE prescriptions (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_id INT UNSIGNED NOT NULL,
    drug      VARCHAR(150) NOT NULL,
    dose      VARCHAR(50)  NOT NULL,
    per_day   TINYINT UNSIGNED  NOT NULL,
    days      SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_prescriptions_record (record_id),
    CONSTRAINT fk_prescriptions_record FOREIGN KEY (record_id) REFERENCES medical_records (id) ON DELETE CASCADE,
    CONSTRAINT chk_prescriptions_per_day CHECK (per_day BETWEEN 1 AND 6),
    CONSTRAINT chk_prescriptions_days CHECK (days BETWEEN 1 AND 365)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Неудачные попытки входа — для ограничения подбора пароля.
-- Внешнего ключа на users нет специально: попытки с несуществующими логинами тоже считаются.
-- Записи старше суток удаляются автоматически (src/auth.php).
-- ---------------------------------------------------------------------------
CREATE TABLE login_attempts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    login        VARCHAR(50)  NOT NULL,
    ip           VARCHAR(45)  NOT NULL,                -- 45 символов хватает и для IPv6
    attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attempts_ip_time (ip, attempted_at)         -- подсчёт попыток с IP за 15 минут
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
