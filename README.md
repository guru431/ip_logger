# ip_logger — links.example.com

Tracking pixel and click tracker for self-hosted deployments.

## Назначение

Два режима в одном эндпоинте:

| URL | Назначение | Поведение |
|-----|------------|-----------|
| `https://links.example.com/i.gif?<любой-маркер>` | **Email-трекинг (открытия писем)** — вставляется как `<img>` в HTML-письмо | Лог + отдача 1×1 transparent GIF |
| `https://links.example.com/<slug>` | **Click-трекинг + fingerprint** — отправляется как обычная ссылка | Лог + HTML с JS-fingerprint → редирект на `target_url` slug-а |
| `https://links.example.com/admin/` | Админка | Login → дашборд + управление slug-ами |

## Стек

- **Web:** Apache 2, HTTPS и `mod_rewrite`.
- **PHP:** 8.4, composer + `geoip2/geoip2`
- **БД:** MariaDB 11.8 — schema `ip_logger`, пользователь `iplog` (only `ip_logger.*`)
- **GeoIP:** db-ip.com Lite (`dbip-city.mmdb` + `dbip-asn.mmdb`), обновление 2-го числа каждого месяца
- **Нотификации:** Telegram (`sendMessage`).

## Файловая структура

```
/var/www/ip_logger/                 (production, owner www-data)
├── i.gif                           1×1 transparent GIF89a
├── favicon.ico                     тот же GIF: браузеры сами просят /favicon.ico, визит не пишется
├── composer.json                   зависимости для vendor/ (geoip2)
├── index.php                       роутер: pixel | click
├── fp.php                          POST-приёмник JS fingerprint
├── robots.txt                      Disallow: /
├── .htaccess                       rewrite + защита /inc /vendor /lib /geoip
├── .iplog_db_pass                  пароль к БД (chmod 600, www-data)
├── inc/
│   ├── bootstrap.php               загрузка config + autoload + util
│   ├── config.php                  токены, креды (chmod 600)
│   ├── db.php                      PDO + миграции схемы (db_init_schema)
│   ├── geo.php                     обёртка над GeoIp2\Database\Reader
│   ├── notify.php                  TG sendMessage + форматирование
│   └── util.php                    client_ip, parse_ua, generate_slug, ...
├── admin/
│   ├── _common.php                 session-auth + layout
│   ├── index.php                   список визитов (фильтры: kind/slug/cc/ip/days)
│   ├── visit.php?id=N              детальная карточка визита + fingerprint
│   └── slugs.php                   CRUD slug → target_url
├── geoip/
│   ├── dbip-city.mmdb              ~125 MB, обновляется cron-ом
│   └── dbip-asn.mmdb               ~9 MB
├── lib/
│   ├── mmdb_update.sh              ежемесячный refresh (db-ip.com)
│   ├── set_admin.php               задаёт admin user/password в config.php
│   └── setup.sh                    one-shot первичная настройка
└── vendor/                         composer-зависимости (geoip2, maxmind-db)
```

## Cron

```
/etc/cron.d/ip_logger_mmdb
17 4 2 * * root /var/www/ip_logger/lib/mmdb_update.sh
```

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
*Вставляется в письмо/чат/SMS. При клике открывается HTML с JS-фингерпринтом (300 ms), потом тихий редирект на `target_url`. Если JS отключён — мгновенный `<meta refresh>` без fingerprint, но визит лог пишется на сервере независимо от JS.*

## Безопасность

- `inc/config.php` — chmod 600, owner www-data — содержит TG-токен и хеш админ-пароля
- `.iplog_db_pass` — chmod 600, owner www-data — пароль `iplog` к MariaDB
- DB пользователь `iplog` имеет права только на `ip_logger.*`
- `<DirectoryMatch>` блокирует прямой HTTP-доступ к `inc/`, `geoip/`, `vendor/`, `lib/`
- Админка: bcrypt + session, IP-binding (привязка к IP при login), CSRF-токен на всех POST,
  выход — тоже POST. После 5 неудачных входов с IP — блокировка на 15 мин (`login_fails`);
  снять раньше — `DELETE FROM login_fails`
- `robots.txt: Disallow /`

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

## Что НЕ в git

`vendor/`, `geoip/`, `inc/config.php` (содержит хеш пароля), `.iplog_db_pass`, `composer.lock` — см. `www/.gitignore`.
