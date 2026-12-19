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
- **GeoIP:** db-ip.com Lite (`dbip-city.mmdb` + `dbip-asn.mmdb`), обновление 2-го и повторы до 5-го числа каждого месяца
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
17 4 2-5 * * www-data /bin/bash /var/www/ip_logger/lib/mmdb_update.sh --scheduled
```

Cron устанавливает `setup.sh`. Обновление начинается 2-го числа, с 3-го по 5-е повторяются только
неудавшиеся обновления за текущий месяц. Месяц фиксируется отдельно для каждой базы после её установки.
Updater запускается от www-data и использует `flock` для блокировки одновременных запусков. Под этой
блокировкой он очищает свои временные каталоги старше суток, оставшиеся после прерываний. Файлы
скачиваются в закрытый временный каталог внутри `geoip/`. Проверка использует `city()` и `asn()` из
GeoIp2, как и сайт. Замена атомарна для каждой базы. Сбой одной базы сохраняет её текущий файл и
позволяет обработать вторую. Ручной запуск без `--scheduled` проверяет и обновляет обе базы.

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
Админка отклоняет прямые и косвенные циклы между ссылками своего хоста, включая различия регистра,
процентное кодирование символов slug, конечный `/` и отключённые или истёкшие ссылки. Проверка и
сохранение сериализуются между сессиями. Конечные цепочки разрешены, каждый переход учитывается отдельно.
Защита при открытии также возвращает 409 для ранее созданного цикла; внешние URL по HTTP не обходятся.
Нажатие на slug в админке показывает публичные тексты, маршрут и место обрыва, прямые и косвенные
зависимости. Этот просмотр и экран подтверждения отключения или удаления работают по данным `slugs`
и не создают визитов. Кнопка копирования подтверждает успех или показывает полный адрес для ручного копирования.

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
*Маркер в query string различает рассылки. Кодируйте `&`, `;`, `=` и `#` внутри значения маркера как `%26`, `%3B`, `%3D` и `%23`. Gmail и многие современные почтовые клиенты кэшируют картинки через свой прокси — IP получателя не виден, виден IP прокси Google. Outlook/Thunderbird/native mobile — обычно отдают реальный IP.*

**Click-трекинг (клик по ссылке):**
```
https://links.example.com/promo1
```
*Вставляется в письмо/чат/SMS. При клике открывается HTML, который собирает JS-fingerprint и делает
переход на `target_url` сразу по готовности сбора. Отдельный совместимый скрипт выполняет переход
через 1,5 с, если основной скрипт не запустился или завис. На странице есть обычная ссылка на цель.
При выключенном JavaScript срабатывает `<meta refresh>`. При таймауте сбора (1 с) отправляются уже готовые поля с `to=1`; зависшее audio не
мешает headless/fonts. После успешного чтения цели ошибка записи визита/счётчика сохраняет редирект
(при отсутствии ID визита переход начинается сразу без сбора и POST). При отказе начального чтения БД возвращается 503.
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
- Перед записью и отправкой в TG приложение маскирует значения чувствительных ключей (`token`, `key`,
  `secret`, `password` и других), включая `token[]` и percent-encoded `token[value]`. Из аналитической
  копии цели и обеих копий Referer также удаляются встроенные учётные данные и сложные фрагменты.
  Обычные якоря вроде `#part` и маркеры рассылки сохраняются. `setup.sh` очищает эти URL и в старых записях.
  Для перехода используется полный адрес из `slugs`. В карточке визита очищенная цель показана текстом.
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

`visits` и `fingerprints` хранятся бессрочно. В карточке визита можно проверить ID, время и число связанных
записей, затем подтвердить удаление визита и его fingerprint одной транзакцией. Доставленные сообщения
Telegram сохраняются. Для пакетной очистки сначала выберите и проверьте конкретные ID. В одной транзакции
заблокируйте выбранные визиты, удалите связанные данные по `visit_id`, затем удалите сами визиты.
Пример для двух заранее проверенных ID:

```sql
START TRANSACTION;
SELECT id, ts FROM visits WHERE id IN (123, 124) ORDER BY id FOR UPDATE;
DELETE FROM fingerprints WHERE visit_id IN (123, 124);
DELETE FROM visits WHERE id IN (123, 124);
SELECT COUNT(*) FROM fingerprints WHERE visit_id IN (123, 124);
SELECT COUNT(*) FROM visits WHERE id IN (123, 124);
-- При ожидаемых результатах COMMIT, иначе ROLLBACK.
```

`visits_count` — накопительный счётчик переходов. Список и счётчики журнала используют один снимок БД.
`matched` показывает точное число строк по фильтру, `shown` — до 500 последних по времени и ID.
`total (all)` и `today (all)` относятся ко всей БД. Время в журнале, карточках и уведомлениях, а также
граница `today` используют `site.tz`. Фильтр IP принимает IPv4 и эквивалентные записи IPv6.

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

1. Из корня локального репозитория передайте отслеживаемые файлы `www/` выбранной ревизии.
   В архив входят `composer.json` и образец конфигурации, локальные секреты игнорируются Git.

   ```bash
   git archive --format=tar HEAD:www | \
     ssh admin@server.example.org \
       'sudo install -d -o root -g root -m 0755 /var/www/ip_logger && sudo tar -xf - --no-same-owner -C /var/www/ip_logger'
   ```

2. На хосте настройте MariaDB (`ip_logger`, пользователь `iplog` с правами на `ip_logger.*`), PHP 8.4
   с расширениями из `composer.json` и POSIX, Composer, `curl`, `gzip`, `openssl`, `timeout`, `runuser` и `flock`. Настройки vhost `links.example.com`
3. Скопируйте `inc/config.php.example` в `inc/config.php`, задайте TG-токен и chat ID (либо используйте
   `IP_LOGGER_TG_*`). Запишите пароль БД в `.iplog_db_pass`. Оба файла создайте от `www-data` с режимом `600`.
4. Выполните `composer install --working-dir=/var/www/ip_logger`. Затем запустите
   `sudo bash /var/www/ip_logger/lib/setup.sh`. Он создаст схему, задания и каталог GeoIP. При действующем
   placeholder сгенерированный пароль сохраняется в `/etc/ip_logger/admin_pass`.
5. Запустите `sudo runuser -u www-data -- /bin/bash /var/www/ip_logger/lib/mmdb_update.sh`. Проверьте код
   выхода и записи `ok city` и `ok asn` в системном журнале с тегом `ip_logger_mmdb`.

Для следующих обновлений используйте команду повторного деплоя из предыдущего раздела.

## Тесты

Быстрый локальный smoke без БД/сети/браузера: `php tests/smoke.php`. Нужны PHP с расширениями из
`composer.json`, Node.js в PATH, Bash, `timeout` и `openssl` (на Windows Git Bash). Набор проверяет php -l всех файлов
`www/`, контракты `parse_ua`/`tg_escape`/`redact_query`/`client_ip`, лимит длины TG-сообщения, компиляцию
и исполнение генерируемого клик-JS в Node VM с детерминированными таймерами,
регрессии fingerprint/query/Referer/циклов/preview/NULL и GeoIP/setup). Перед первым запуском:
`composer install --working-dir=www` — нужен настоящий MMDB Reader; сами тесты работают без сети.
Отдельные проверки: `php -d max_execution_time=30 tests/regressions.php` и
`/bin/bash tests/maintenance.sh` (Windows: Git Bash; Debian: `/bin/bash`). У updater и setup отдельные лимиты по 30 с.
Запускать перед деплоем. MariaDB, браузерный редирект и реальная доставка TG — ручные integration-проверки.
MariaDB: `php -d max_execution_time=30 tests/integration.php` на Windows/Debian с отдельным локальным
сервером `127.0.0.1:33999` (root без пароля только в изолированном экземпляре). Проверка создаёт и удаляет
свою случайную БД `iplog_test_*`. Набор проверяет миграции, параллельное создание ссылок, зависимости,
фильтры журнала, границы дня, fingerprint и транзакционное удаление визита.

## Что НЕ в git

`vendor/`, `geoip/`, `inc/config.php` (содержит хеш пароля), `.iplog_db_pass`, `composer.lock` — см. `www/.gitignore`.
