# Smart Hospital (PHP) — групповой проект по PHP

## Суть
Веб-система записи к врачу в больнице: пациенты регистрируются и записываются к врачу на свободный слот,
врачи ведут медкарты (визиты, диагнозы МКБ-10, назначения), администратор управляет врачами, отделениями
и пользователями и смотрит статистику.

Это перенос моего проекта `../smart-hospital` (Node.js + MongoDB, курсовой по NoSQL) на **PHP + MySQL**.
Старый проект — только образец логики и фронтенда. **Не изменяй ничего в `../smart-hospital`.**

## Требования задания (обязательные, по ним ставят оценку)
- PHP + MySQL, полноценное веб-приложение.
- Интерфейс минимум из 3 страниц.
- MySQL минимум 3 таблицы (у нас больше).
- Регистрация и вход.
- CRUD-операции.
- Поиск или фильтрация.
- Валидация данных (на сервере обязательно, на клиенте — дополнительно).
- Меры безопасности.
- GitHub: минимум 3 осмысленных коммита (проект делаю один, все коммиты мои).
- Размещение на бесплатном хостинге (InfinityFree), защита 5–7 минут с демо.
- Документация: README, ER-диаграмма, итоговый отчёт (на казахском).

Оценка: отчёт и документация 30%, функционал 30%, качество кода + безопасность + история коммитов 20%,
защита и хостинг 20%.

## Стек
- PHP 8.x **без фреймворка** и без генераторов каркаса, код пишем с нуля.
- MySQL 8 / MariaDB (InfinityFree), движок InnoDB, кодировка `utf8mb4`.
- Доступ к БД только через **PDO** с подготовленными запросами (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES=false`).
- Авторизация: `password_hash` / `password_verify`, PHP-сессии (`session_regenerate_id` после входа,
  cookie `HttpOnly`, `SameSite=Lax`, `Secure` на хостинге).
- Фронтенд: статические HTML/CSS + чистый JS (`fetch` к JSON API), графики — Chart.js.
  За основу берём `../smart-hospital/public/` и адаптируем под новое API.
- Локально: `php -S localhost:8000 -t public` + MySQL на Mac (Homebrew или MAMP).
- Composer не используем: на InfinityFree нет SSH, проект должен работать простой загрузкой файлов по FTP.

## Структура папок
```
public/                 корень сайта (document root на хостинге = htdocs)
  index.php             фронт-контроллер API: /api/... → роутер
  .htaccess             переписывание /api/* на index.php
  login.html, patient.html, doctor.html, admin.html
  css/, js/
  vendor/               сторонние библиотеки (Chart.js), GitHub не считает их в статистике языков
src/
  bootstrap.php         подключение файлов, настройки PHP, обработчик ошибок, старт сессии
  config.php            чтение настроек (config.local.php, не в git)
  db.php                PDO-подключение
  router.php            простой роутер (метод + путь → обработчик)
  helpers.php           json-ответ, чтение тела запроса, ошибки
  auth.php              сессия, текущий пользователь, require_role, CSRF
  validate.php          функции валидации
  modules/
    auth.php            регистрация, вход, выход, me, смена пароля, пользователи (admin)
    departments.php
    doctors.php         список, специальности, свободные слоты, расписание, добавление (admin)
    patients.php        профиль, карточка пациента для врача, поиск
    appointments.php    запись, мои записи, отмена, записи врача на сегодня
    records.php         медкарта: визит с диагнозами и назначениями
    stats.php           статистика для админа (агрегатные SQL-запросы)
sql/
  schema.sql            CREATE TABLE с ключами, индексами, CHECK
  seed.sql              тестовые данные (или scripts/seed.php)
docs/
  er-diagram.png        ER-диаграмма
  security.md           меры безопасности (таблица «угроза → защита → где в коде»)
  deploy.md             инструкция по деплою на InfinityFree
  report-kk.docx        итоговый отчёт (позже)
config.example.php      пример настроек (в git)
```

## Схема БД (MySQL)
- `users` — id, login (UNIQUE; у пациента = ИИН), password_hash, role ENUM('patient','doctor','admin'),
  is_blocked, created_at
- `departments` — id, name (UNIQUE), head_doctor_id (FK → doctors, NULL)
- `doctors` — id, user_id (FK → users, UNIQUE), full_name, specialty (INDEX), department_id (FK), cabinet
- `doctor_schedules` — id, doctor_id (FK), weekday (1–7), time_from, time_to, slot_minutes
- `patients` — id, user_id (FK, UNIQUE), full_name (FULLTEXT или INDEX для поиска), iin CHAR(12) UNIQUE,
  birth_date, gender ENUM('M','F'), blood_type, phone, email, address, allergies (TEXT)
- `appointments` — id, patient_id (FK), doctor_id (FK), starts_at DATETIME, status ENUM('booked','done','cancelled'),
  reason, created_at, active_slot (вычисляемый: NULL у отменённых); **UNIQUE (doctor_id, active_slot)** и
  (patient_id, active_slot) — защита от двойной записи, отменённая запись слот не занимает
- `medical_records` — id, patient_id (FK), doctor_id (FK), appointment_id (FK, UNIQUE, NULL), visit_date, complaints
- `diagnoses` — id, record_id (FK ON DELETE CASCADE), icd_code, title, is_primary
- `prescriptions` — id, record_id (FK ON DELETE CASCADE), drug, dose, per_day, days
- `login_attempts` — id, login, ip, attempted_at — неудачные входы (лимит: 5 на логин+IP, 20 на IP за 15 минут)

Запись к врачу и создание визита — в **транзакции** (`beginTransaction` / `commit` / `rollBack`):
- запись: проверить, что слот входит в расписание врача, в будущем и свободен, затем INSERT;
- визит: INSERT medical_records + diagnoses + prescriptions, appointment → `done`.

Из старого проекта **не переносим**: датчики/vitals, тревоги, SSE, Telegram-бот, симулятор — на бесплатном
PHP-хостинге это не работает и заданию не нужно.

## Роли
- **patient** — регистрация (по ИИН), запись к врачу (специальность → врач → дата → слот), отмена записи,
  мои записи, моя медкарта, редактирование контактов.
- **doctor** — записи на сегодня, мои пациенты с поиском, карточка пациента с медкартой, форма визита.
- **admin** — пользователи (поиск, фильтр по роли, блокировка, удаление), врачи (добавление, редактирование),
  отделения (CRUD), статистика.

## Безопасность (обязательно, это 20% оценки)
- SQL-инъекции: только подготовленные запросы, никакой склейки SQL со строками пользователя.
- XSS: на фронте выводить через `textContent`, не через `innerHTML` с данными; на сервере не отдавать HTML.
- CSRF: токен в сессии, отдаётся в `/api/auth/me`, каждый POST/PATCH/DELETE шлёт его в заголовке `X-CSRF-Token`.
- Пароли — только `password_hash`. Ограничение попыток входа (счётчик в сессии или таблице).
- Проверка роли и владельца на каждом эндпоинте (пациент видит только свои записи и медкарту).
- Ошибки: пользователю — понятное сообщение, подробности — только в лог; `display_errors=0` на хостинге.
- `config.local.php` с паролем БД — в `.gitignore`.

## Правила работы
- Работаем **по одному этапу из PLAN.md за раз**. Не делай несколько этапов одним запросом — дождись задачи.
- Перед этапом коротко опиши план, после — что сделано, какие файлы изменены и как проверить.
- Код понятный: я должен уметь объяснить каждую строку на защите. Комментарии — на русском.
- Интерфейс и сообщения об ошибках — на русском.
- **Не коммить** — коммиты делаю сам. В конце этапа предложи текст коммита.
- Не трогай и не выводи `config.local.php` и пароли.
- Если требование неясно — спроси, а не додумывай.
