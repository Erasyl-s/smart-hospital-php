# Деплой на InfinityFree

Composer и SSH не нужны: сайт загружается обычными файлами по FTP (или через файловый менеджер панели).

## 1. Аккаунт и база данных

1. Зарегистрироваться на infinityfree.com и создать хостинг-аккаунт (бесплатный поддомен, например `smart-hospital.infinityfreeapp.com`).
2. В панели (Control Panel) → **MySQL Databases** создать базу, например `smart_hospital`.
   Хостинг сам добавит префикс: получится `if0_XXXXXXXX_smart_hospital`.
3. Записать: **MySQL Hostname** (`sqlXXX.infinityfree.com`), **MySQL Username** (`if0_XXXXXXXX`),
   **MySQL Password** (пароль аккаунта хостинга, его видно в разделе Account Details) и имя базы.
4. **phpMyAdmin** → выбрать базу → вкладка «Импорт»:
   сначала `sql/schema.sql`, затем `sql/seed.sql`.

## 2. Файлы

На InfinityFree корень сайта — папка `htdocs`. Код из `src/` и файл с паролем БД не должны
открываться из браузера, поэтому кладём их в папку `htdocs/app/` и закрываем её через `.htaccess`.

```
htdocs/
  index.php, .htaccess, login.html, patient.html, doctor.html, admin.html   ← содержимое public/
  css/, js/                                                                  ← из public/
  app/
    .htaccess          ← закрывает папку (см. ниже)
    config.local.php   ← настройки хостинга (создать вручную, в git его нет)
    src/               ← папка src/ целиком
```

`public/index.php` сам находит код: если рядом нет `../src`, он ищет `app/src`.

Содержимое `htdocs/app/.htaccess` (то же, что в `src/.htaccess`):

```apache
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
```

`htdocs/app/config.local.php` — копия `config.example.php` со своими значениями:
`host`, `name`, `user`, `pass` из шага 1 и **`'debug' => false`**
(иначе при ошибке в ответе будут видны технические подробности).

Файлы удобно загружать через FileZilla: данные FTP — в панели, раздел **FTP Details**.
Лишнее (`sql/`, `docs/`, `scripts/`, `.git`) на хостинг не загружаем.

## 3. HTTPS

Панель → **SSL/TLS** → бесплатный сертификат для поддомена. После выпуска открывать сайт по `https://`.
Cookie сессии автоматически получит флаг `Secure` (см. `start_session()` в `src/auth.php`).

## 4. Проверка после загрузки

| Что открыть / сделать                            | Ожидается                                   |
|--------------------------------------------------|---------------------------------------------|
| `https://<сайт>/`                                | перенаправление на страницу входа           |
| `https://<сайт>/api/auth/me`                     | `{"error":"Требуется вход в систему"}`      |
| `https://<сайт>/app/config.local.php`            | **403 Forbidden** (пароль БД недоступен)    |
| `https://<сайт>/app/src/db.php`                  | 403 Forbidden                               |
| Вход `admin` / `doctor` / пациент                | переход в свой кабинет, имя в шапке         |
| Кнопка «Выйти»                                   | возврат на страницу входа                   |
| Регистрация нового пациента                      | вход в кабинет пациента                     |
| DevTools → Application → Cookies                 | `SHSESSID` с флагами HttpOnly, Secure, Lax  |

Если API отвечает HTML-страницей вместо JSON — проверить, что `.htaccess` загружен
(файлы, начинающиеся с точки, FTP-клиенты иногда скрывают) и что `mod_rewrite` работает.

## Известные особенности бесплатного хостинга

- InfinityFree защищает сайты от ботов проверкой в браузере (cookie `__test`). Из браузера всё работает,
  а вот `curl` к API хостинга получит HTML-страницу проверки — это нормально.
- Даты в `seed.sql` считаются от дня импорта, поэтому перед защитой стоит импортировать
  `schema.sql` и `seed.sql` заново.
