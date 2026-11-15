# ip_logger — links.example.com

Tracking pixel and click tracker for self-hosted deployments.

## Назначение

Два режима в одном эндпоинте:

| URL | Назначение | Поведение |
|-----|------------|-----------|
| `https://links.example.com/i.gif?<любой-маркер>` | **Email-трекинг (загрузка пикселя)** — вставляется как `<img>` в HTML-письмо | Лог + отдача 1×1 transparent GIF |
| `https://links.example.com/<slug>` | **Click-трекинг + fingerprint** — отправляется как обычная ссылка | Лог + HTML с JS-fingerprint → редирект на `target_url` slug-а |
| `https://links.example.com/admin/` | Админка | Login → дашборд + управление slug-ами |

> **Что на самом деле измеряется.** Пиксель фиксирует *загрузку картинки*, а не гарантированное
> «открытие человеком». Содержимое могут подгружать прокси и сканеры почты, предпросмотрщики ссылок,
> антивирусы и фоновый prefetch; кэш клиента способен не повторить запрос. Apple Mail Privacy
> Protection скачивает изображения в фоне при получении письма и прячет реальный IP за прокси Apple
> (аналогично Gmail-прокси). Поэтому число запросов ≠ число прочтений, а IP/гео могут принадлежать
> инфраструктуре, а не получателю. `is_proxy` — эвристика по заголовкам, не доказательство.

## Назначение и контекст

Инструмент для самостоятельного размещения и аналитики собственных рассылок и ссылок.

## Стек

- **Web:** Apache 2, HTTPS и `mod_rewrite`.
- **PHP:** 8.4, composer + `geoip2/geoip2`
- **БД:** MariaDB 11.8 — schema `ip_logger`, пользователь `iplog` (only `ip_logger.*`)
- **GeoIP:** db-ip.com Lite (`dbip-city.mmdb` + `dbip-asn.mmdb`), обновление 2-го числа каждого месяца
- **Нотификации:** Telegram (`sendMessage`).

Миграции схемы рассчитаны на MariaDB (включая `ADD COLUMN IF NOT EXISTS`);
совместимость с MySQL не заявлена.

## Файловая структура

```
/var/www/ip_logger/                 (production, код принадлежит root, данные GeoIP — www-data)
├── i.gif                           1×1 transparent GIF89a
├── favicon.ico                     тот же GIF: браузеры сами просят /favicon.ico, визит не пишется
├── composer.json                   зависимости для vendor/ (geoip2)
├── index.php                       роутер: pixel | click
├── fp.php                          POST-приёмник JS fingerprint
├── robots.txt                      Disallow: /
├── .htaccess                       rewrite + защита /inc /vendor /lib /geoip
├── .iplog_db_pass                  пароль к БД (www-data; политика прав — ниже)
├── inc/
│   ├── bootstrap.php               загрузка config + autoload + util
│   ├── config.php                  токены, креды (www-data; политика прав — ниже)
│   ├── db.php                      PDO + миграции схемы (db_init_schema)
│   ├── geo.php                     обёртка над GeoIp2\Database\Reader
│   ├── notify.php                  TG sendMessage + форматирование
│   └── util.php                    client_ip, parse_ua, generate_slug, ...
├── admin/
│   ├── _common.php                 session-auth + layout
│   ├── index.php                   список визитов (фильтры: kind/slug/cc/ip/days)
│   ├── visit.php?id=N              детальная карточка визита + fingerprint
│   └── slugs.php                   slug → target_url: create / enable-disable / delete (без edit)
├── geoip/
│   ├── dbip-city.mmdb              ~125 MB, обновляется cron-ом
│   └── dbip-asn.mmdb               ~9 MB
├── lib/
│   ├── mmdb_update.sh              ежемесячный refresh (db-ip.com)
│   ├── set_admin.php               задаёт admin user/password в config.php
│   └── setup.sh                    post-deploy: права + схема БД (+ пароль при первой установке)
└── vendor/                         composer-зависимости (geoip2, maxmind-db)
```

## Cron

```
/etc/cron.d/ip_logger_mmdb
17 4 2 * * www-data /bin/bash /var/www/ip_logger/lib/mmdb_update.sh
```

Cron устанавливает `setup.sh`. Updater отказывается работать от root, скачивает во временный
каталог с непредсказуемым именем и правами `700` внутри `geoip/`, проверяет тип базы, метаданные и
чтение записей настоящим MaxMind Reader, затем атомарно заменяет каждую базу отдельно.
Сбой одного скачивания сохраняет прежнюю базу и не мешает второму.

## Схема БД

4 таблицы (см. `inc/db.php` → `db_init_schema()`):
- `slugs` — slug → target_url (label, enabled, expires_at, visits_count)
- `visits` — каждый запрос: kind=pixel|click, IP, гео, ASN, парсенный UA, headers JSON
- `fingerprints` — данные с клиента: canvas/webgl/audio hash, шрифты, screen, tz, headless score
- `login_fails` — счётчик попыток входа в админку по IP

## Создание slug-а

В админке `slugs.php` или SQL:
```sql
INSERT INTO slugs (slug, target_url, label) VALUES ('promo1', 'https://example.com/landing', 'rassylka 03.05');
```
Slug 3-32 символа из `[A-Za-z0-9_-]`. Если оставить пустым — генерируется случайный (см. `generate_slug()`).
Админка отклоняет прямые и косвенные циклы между ссылками своего хоста, включая различия регистра
и отключённые/истёкшие slug. Конечные цепочки разрешены, каждый переход учитывается отдельно.
Защита при открытии также возвращает 409 для ранее созданного цикла; внешние URL по HTTP не обходятся.

Необязательные поля **Public title** (до 120 символов) и **Public description** (до 300) задают публичные
`title`/`description` и Open Graph. Внутренний `label`, query-маркеры и адрес назначения в метаданные
не попадают. Без настроек остаётся `Loading…`. Превью не содержит изображения и не скачивает целевую
страницу; разные slug отдают свои тексты. `noindex,nofollow`, fingerprint и no-JS-переход сохраняются.
Клиенты чатов могут игнорировать метаданные, следовать редиректу либо кэшировать карточку независимо
от `Cache-Control`; смена текста не гарантирует обновления уже отправленной карточки. Проверка реальной
карточки в чате остаётся ручной после деплоя; локально проверены HTML и выполнение перехода.
Запрос preview-бота тоже является сырым событием, а не доказанным кликом человека.

## Использование

**Email-трекинг (открытие письма):**
```html
<img src="https://links.example.com/i.gif?msg=user42-abc" width="1" height="1" alt="">
```
*Маркер в query string различает рассылки. Gmail и многие современные почтовые клиенты кэшируют картинки через свой прокси — IP получателя не виден, виден IP прокси Google. Outlook/Thunderbird/native mobile — обычно отдают реальный IP.*

**Click-трекинг (клик по ссылке):**
```
https://links.example.com/promo1
```
*Вставляется в письмо/чат/SMS. При клике открывается HTML, который собирает JS-fingerprint и делает
тихий редирект на `target_url` сразу по готовности сбора; независимый жёсткий таймер (1.5 с)
гарантирует переход, даже если отдельная проба зависла. Если JS отключён — мгновенный `<meta refresh>`
без fingerprint. При таймауте сбора (1 с) отправляются уже готовые поля с `to=1`; зависшее audio не
мешает headless/fonts. После успешного чтения цели ошибка записи визита/счётчика сохраняет редирект
(важнее строки лога). При отказе начального чтения БД возвращается 503: кэша целей нет.
Клиентские 1,5 с отсчитываются после получения HTML и не ограничивают серверные запросы.*

## Безопасность

- `inc/config.php` и файл пароля БД должны быть доступны только доверенным пользователям и процессу PHP.
- Код закреплён за root; `setup.sh` сохраняет режимы и группы общего дерева, исключая секреты и `geoip/`
  из смены владельца. Ежемесячный updater запускается от www-data, поэтому запись в GeoIP не даёт прав root.
- DB пользователь `iplog` имеет права только на `ip_logger.*`
- `<DirectoryMatch>` блокирует прямой HTTP-доступ к `inc/`, `geoip/`, `vendor/`, `lib/`
- Админка: bcrypt + session, IP-binding + идл/абсолютный TTL сессии (2 ч / 24 ч), CSRF-токен на
  всех POST, выход — тоже POST, мутации slug-ов через POST→303→GET. После 5 неудачных входов с IP —
  блокировка на 15 мин (`login_fails`); снять раньше — `DELETE FROM login_fails`. Смена пароля
  действующие сессии не отзывает (ограничены только TTL).
- Query-строка и query в обеих копиях Referer (поле и headers JSON) перед записью и отправкой в TG
  чистятся от значений чувствительных ключей (`token/key/secret/password/...`), включая `token[]`
  и percent-encoded `token[value]`. Копия target в `visits`/TG очищается так же. Полный target в
  `slugs` нужен для перехода и доступен администратору; фактический редирект не меняется.
  Маркеры рассылки остаются как есть. Очистка действует на новые события, старые строки не переписываются.
- `robots.txt: Disallow /`

### Принудительный отзыв админ-сессии

Поправка к исторической F14: отдельного сессионного секрета нет; рестарт FPM не удаляет файловые
сессии и не отзывает cookie. Смена пароля по-прежнему не отзывает сессии автоматически.
Сначала установить **эффективные настройки FPM этого vhost**, а не PHP CLI:
`session.save_handler`, `session.save_path` (включая формат `N;MODE;/path`) и имя cookie `IPLOGADM`.
Для `files` конкретную сессию отзывают удалением только файла `sess_<ID>` с ID из cookie
ip_logger и в проверенном каталоге (при `N` — в соответствующем подкаталоге). ID и cookie не писать
в команды, логи или историю. Удаление выполнять при отсутствии параллельного запроса этой сессии;
затем повторить запрос со старым cookie и убедиться, что показана форма входа.
Общий каталог PHP-сессий очищать нельзя. Для отзыва всех сессий без известных ID требуется
отдельный путь хранения ip_logger или версия авторизации — это отдельная ранее отложенная доработка.

## Хранение данных

Автоматической очистки нет: `visits` и `fingerprints` хранятся бессрочно, база растёт. При
необходимости удалять старые записи вручную (напр. `DELETE FROM visits WHERE ts < NOW() - INTERVAL
N DAY` + связанные `fingerprints`). Параметр `retention_days` убран как неработавший.
`visits_count` — приблизительный счётчик. В журнале `?slug=X&days=0` поле `matched` показывает
точное число строк по фильтру, `shown` — максимум 500; `total (all)`/`today (all)` относятся ко всей БД.

## TG-нотификации

Формат click:
```
🎯 click /promo1 (label)
📍 RU · Москва · Demo ISP (AS64496)
📡 192.0.2.18
🌐 Chrome 120 · Windows 10/11 · ru-RU
🔗 https://t.me/...
👆 https://example.com/landing
🕐 2026-05-03 07:25 MSK
```

Follow-up при получении fingerprint:
```
🔬 fp #123
· 🕒 tz=Europe/Moscow
· 🖥 1920x1080@1
· 🎮 NVIDIA GeForce RTX 3060
```

Доставка best-effort: сбой отправки (как и прочие ошибки приложения — БД, GeoIP) пишется в
`/var/log/ip_logger/error.log` (каталог и logrotate создаёт `setup.sh`).

## Первичная установка нового хоста

Команда деплоя выше — это **post-deploy существующего** хоста: она исключает `vendor/`,
`composer.*`, `geoip/` и секреты, а `setup.sh` настраивает владельцев, cron и схему. На чистом хосте эти
предпосылки надо создать вручную **до** первого деплоя:

1. MariaDB: база `ip_logger` + пользователь `iplog` с правами только на `ip_logger.*`.
2. `inc/config.php` ← скопировать из `config.php.example`, вписать TG-токен/chat_id (или через
   `IP_LOGGER_TG_*`); `.iplog_db_pass` ← пароль `iplog` (оба chmod 600 www-data).
3. `composer install` в веб-корне → `vendor/` (пакет `geoip2/geoip2`).
4. `geoip/`: создать через `install -d -o www-data -g www-data -m 0750 /var/www/ip_logger/geoip`,
   первый прогон — `sudo -u www-data /bin/bash /var/www/ip_logger/lib/mmdb_update.sh`
   (или скачать `dbip-city/asn` вручную и отдать файлы www-data).
5. cron `/etc/cron.d/ip_logger_mmdb` создаст `setup.sh` (см. раздел Cron).

Затем обычный деплой из `www/` + `setup.sh` (на первой установке он сгенерирует пароль админки в
`/etc/ip_logger/admin_pass`). `composer.lock` в git не хранится — точная фиксация версий зависимостей
не задана.

## Тесты

Быстрый локальный smoke без БД/сети/браузера: `php tests/smoke.php` (php -l всех файлов `www/`,
контракты `parse_ua`/`tg_escape`/`redact_query`/`client_ip`, лимит длины TG-сообщения, синтаксис
генерируемого клик-JS через `node --check`, исполнение JS с детерминированными таймерами,
регрессии fingerprint/query/Referer/циклов/preview/NULL и GeoIP/setup). Перед первым запуском:
`composer install --working-dir=www` — нужен настоящий MMDB Reader; сами тесты работают без сети.
Отдельные проверки: `php -d max_execution_time=30 tests/regressions.php` и
`timeout 30 /bin/bash tests/maintenance.sh` (Windows: Git Bash; Debian: `/bin/bash`).
Запускать перед деплоем. MariaDB, браузерный редирект и реальная доставка TG — ручные integration-проверки.
MariaDB: `php -d max_execution_time=30 tests/integration.php` на Windows/Debian с отдельным локальным
сервером `127.0.0.1:33999` (root без пароля только в изолированном экземпляре). Проверка создаёт и удаляет
свою случайную БД `iplog_test_*`, проверяет обновление схемы дважды, циклы, preview, JSON и filtered count.

## Что НЕ в git

`vendor/`, `geoip/`, `inc/config.php` (содержит хеш пароля), `.iplog_db_pass`, `composer.lock` — см. `www/.gitignore`.
