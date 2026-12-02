# Smart Hospital (PHP + MySQL)

Веб-система записи к врачу: пациенты записываются на приём, врачи ведут медкарты, администратор управляет
врачами, отделениями и пользователями.

Стек: PHP 8 (без фреймворка), MySQL 8 / MariaDB, PDO, HTML/CSS/JavaScript, Chart.js (файл в `public/vendor/`).

> Черновик. README будет дополнен: возможности, ссылка на сайт, скриншоты.

## API (готово)

| Метод | Путь | Описание |
|---|---|---|
| GET | `/api/auth/csrf` | CSRF-токен для форм до входа |
| POST | `/api/auth/register` | регистрация пациента (сразу вход) |
| POST | `/api/auth/login` | вход по ИИН / логину |
| POST | `/api/auth/logout` | выход |
| GET | `/api/auth/me` | текущий пользователь с профилем + CSRF-токен |
| PATCH | `/api/auth/password` | смена своего пароля |
| GET | `/api/doctors/specialties` | специальности |
| GET | `/api/doctors?specialty=` | врачи (фильтр по специальности) |
| GET | `/api/doctors/{id}/slots?date=` | свободное время врача на дату |
| POST | `/api/appointments` | пациент: запись к врачу (транзакция) |
| GET | `/api/appointments/my` | пациент: предстоящие записи и история |
| PATCH | `/api/appointments/{id}/cancel` | пациент: отмена своей записи |
| GET | `/api/appointments/doctor?date=&status=` | врач: записи за день с фильтром по статусу |
| PATCH | `/api/patients/me` | пациент: свои контакты |
| GET | `/api/patients/my?q=` | врач: мои пациенты, поиск по ФИО или ИИН |
| GET | `/api/patients/{id}` | врач: карточка своего пациента |
| GET | `/api/patients/{id}/records` | врач: медкарта своего пациента |
| GET | `/api/records/my` | пациент: своя медкарта |
| POST | `/api/records` | врач: визит с диагнозами и назначениями (транзакция) |
| GET | `/api/users?q=&role=&status=` | админ: пользователи с поиском и фильтрами |
| PATCH | `/api/users/{id}/block` | админ: заблокировать / разблокировать |
| DELETE | `/api/users/{id}` | админ: удалить пользователя |
| GET, POST | `/api/doctors/{id}`, `/api/doctors` | админ: врач с расписанием, добавить врача |
| PATCH, DELETE | `/api/doctors/{id}` | админ: изменить / удалить врача |
| GET, POST | `/api/departments` | отделения; админ: создать |
| PATCH, DELETE | `/api/departments/{id}` | админ: изменить / удалить отделение |
| GET | `/api/stats/overview?days=` | админ: статистика за 7 / 30 / 90 дней |

Все POST/PATCH/DELETE требуют заголовок `X-CSRF-Token`. Меры безопасности — [docs/security.md](docs/security.md).

## Структура

```
public/    корень сайта (страницы, css, js, index.php — API)
src/       PHP-код: настройки, БД, роутер, модули API
sql/       schema.sql — таблицы; seed.sql — тестовые данные
scripts/   make_seed.php — генератор seed.sql
docs/      ER-диаграмма, отчёт
```

## Локальная установка (macOS)

1. PHP 8 и MySQL: `brew install php mysql`, затем `brew services start mysql`.
2. Создать базу:
   ```bash
   mysql -u root -e "CREATE DATABASE smart_hospital CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   ```
3. Импортировать схему и тестовые данные:
   ```bash
   mysql -u root smart_hospital < sql/schema.sql
   mysql -u root smart_hospital < sql/seed.sql
   ```
4. Скопировать `config.example.php` в `config.local.php` и указать доступ к БД.
5. Запустить сервер: `php -S localhost:8000 -t public`.

Деплой на InfinityFree — [docs/deploy.md](docs/deploy.md).

Тестовые данные можно пересоздать: `php scripts/make_seed.php` (перезапишет `sql/seed.sql`).
Даты приёмов в seed.sql считаются от дня импорта, поэтому перед демонстрацией его стоит импортировать заново.

## Демо-учётки

| Роль          | Логин          | Пароль        |
|---------------|----------------|---------------|
| Администратор | `admin`        | `admin2026`   |
| Врач          | `doctor`       | `doctor2026`  |
| Пациент       | `880122310002` | `patient2026` |

Остальные врачи — `doctor2` … `doctor10` (пароль `doctor2026`); у всех пациентов логин — ИИН, пароль `patient2026`.

## База данных

10 таблиц: `users`, `departments`, `doctors`, `doctor_schedules`, `patients`, `appointments`,
`medical_records`, `diagnoses`, `prescriptions` и служебная `login_attempts` (ограничение подбора пароля).

![ER-диаграмма](docs/er-diagram.png)

Исходник диаграммы — [docs/er-diagram.md](docs/er-diagram.md) (Mermaid).
