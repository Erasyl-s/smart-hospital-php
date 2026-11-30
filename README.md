# Smart Hospital (PHP + MySQL)

Веб-система записи к врачу: пациенты записываются на приём, врачи ведут медкарты, администратор управляет
врачами, отделениями и пользователями.

Стек: PHP 8 (без фреймворка), MySQL 8 / MariaDB, PDO, HTML/CSS/JavaScript.

> Черновик. README будет дополнен: возможности, ссылка на сайт, скриншоты.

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

9 таблиц: `users`, `departments`, `doctors`, `doctor_schedules`, `patients`, `appointments`,
`medical_records`, `diagnoses`, `prescriptions`.

![ER-диаграмма](docs/er-diagram.png)

Исходник диаграммы — [docs/er-diagram.md](docs/er-diagram.md) (Mermaid).
