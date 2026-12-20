# ip_logger

Self-hosted аналитика собственных рассылок и ссылок на PHP и MariaDB. Приложение регистрирует загрузки email-пикселя и переходы по коротким ссылкам. В админке можно создавать ссылки, просматривать события и фильтровать журнал. Геолокация по IP через DB-IP Lite и уведомления в Telegram подключаются отдельно.

| Адрес | Что делает |
| --- | --- |
| `/i.gif` | Регистрирует запрос изображения и возвращает прозрачный GIF размером 1 × 1 пиксель. |
| `/<slug>` | Регистрирует запрос, собирает доступные браузеру параметры устройства и перенаправляет на заданный URL. |
| `/admin/` | Вход, журнал событий и управление ссылками. |

Почтовые прокси, сканеры и предпросмотры могут запрашивать пиксель или ссылку автоматически. Кэш может скрывать повторные загрузки. Журнал отражает запросы, поэтому его счётчики нельзя напрямую приравнивать к прочтениям или кликам людей.

## Установка на Debian

Понадобятся Apache 2 с `mod_rewrite`, PHP 8.4 с PHP-FPM и расширениями `curl`, `mbstring`, `PDO`, `pdo_mysql`, `session`, `tokenizer`, `posix`, MariaDB, Composer, `cron`, `logrotate`, `curl`, `gzip`, `openssl` и `util-linux`. Далее используется отдельный HTTPS-хост `links.example.com`. Подставьте свой домен.

1. Из корня клона перенесите содержимое `www/` в выделенный веб-корень:

   ```bash
   sudo install -d -o root -g root -m 0755 /var/www/ip_logger
   git archive --format=tar HEAD:www | sudo tar -xf - --no-same-owner --no-same-permissions -C /var/www/ip_logger
   composer install --working-dir=www --no-dev
   sudo cp -R www/vendor /var/www/ip_logger/
   ```

2. Через `sudo mariadb` создайте базу и отдельного пользователя. Замените пароль в примере на сгенерированный:

   ```sql
   CREATE DATABASE ip_logger CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'iplog'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_A_STRONG_PASSWORD';
   GRANT ALL PRIVILEGES ON ip_logger.* TO 'iplog'@'127.0.0.1';
   ```

3. Создайте конфигурацию и файл пароля с доступом для веб-процесса:

   ```bash
   sudo install -o root -g www-data -m 0640 /var/www/ip_logger/inc/config.php.example /var/www/ip_logger/inc/config.php
   sudo install -o root -g www-data -m 0640 /dev/null /etc/ip_logger-db.pass
   sudoedit /var/www/ip_logger/inc/config.php /etc/ip_logger-db.pass
   ```

   В `inc/config.php` установите `site.base` на внешний HTTPS-адрес и при необходимости измените `site.tz`. Запишите пароль MariaDB одной строкой в `/etc/ip_logger-db.pass`. Для уведомлений укажите токен бота и ID чата в секции `tg` либо задайте `IP_LOGGER_TG_TOKEN` и `IP_LOGGER_TG_CHAT` в окружении PHP-FPM. Пустые значения отключают отправку.

4. Подключите PHP-FPM и `mod_rewrite` в Apache. Используйте `/var/www/ip_logger` как `DocumentRoot` HTTPS-виртуального хоста. В его конфигурацию добавьте:

   ```apache
   <Directory /var/www/ip_logger>
       Options -Indexes +FollowSymLinks
       AllowOverride AuthConfig FileInfo Indexes Options
       Require all granted
   </Directory>

   <DirectoryMatch "^/var/www/ip_logger/(inc|vendor|lib|geoip)(/|$)">
       Require all denied
   </DirectoryMatch>
   ```

   Если перед Apache есть reverse proxy, укажите его адреса в `trusted_proxies`, только если он дописывает адрес клиента в `X-Forwarded-For`. При прямом подключении оставьте список пустым.

5. Создайте схему БД и служебные задания:

   ```bash
   sudo bash /var/www/ip_logger/lib/setup.sh
   ```

   При первой установке скрипт создаст случайный пароль для админки и запишет его в доступный `root` файл `/etc/ip_logger/admin_pass`. Настройка использует логин из `config.php`. Повторный запуск сохраняет действующий пароль. Для ручной смены запустите `sudo php /var/www/ip_logger/lib/set_admin.php` и введите новый пароль.

6. Для геолокации загрузите базы DB-IP Lite. Cron затем обновляет их ежемесячно:

   ```bash
   sudo runuser -u www-data -- /bin/bash /var/www/ip_logger/lib/mmdb_update.sh
   ```

7. Проверьте конфигурацию командой `sudo apachectl configtest` и перечитайте её через `sudo systemctl reload apache2`. Проверьте страницу `/admin/`, в том числе вход, и убедитесь, что Apache возвращает отказ для `/inc/config.php` и `/lib/setup.sh`. После входа создайте тестовую ссылку, откройте её и проверьте переход и запись в журнале.

Для обновления сохраните `inc/config.php` и файл пароля БД. Повторите копирование из шага 1 и запустите `setup.sh` для миграций. Существующий каталог `geoip/` можно использовать дальше.

## Данные и конфиденциальность

События могут содержать IP-адреса, геолокацию, параметры запроса, заголовки и браузерный fingerprint. Используйте инструмент для аналитики, о которой получатели проинформированы. Не передавайте персональные данные или секреты в параметрах ссылок. Предоставляйте доступ к админке и Telegram-чату только тем, кому нужен журнал. Автоматического срока хранения нет. Установите срок хранения и регулярно очищайте данные, которые больше не нужны.

## Тесты

Для локальной проверки нужны PHP с расширениями из `www/composer.json`, Node.js, Bash, `timeout` и `openssl`. На Windows используется Git Bash. Установка зависимостей требует сети, сама проверка работает без сети и БД.

```bash
composer install --working-dir=www
php tests/smoke.php
```

`php -d max_execution_time=30 tests/integration.php` проверяет схему и операции на отдельном экземпляре MariaDB на `127.0.0.1:33999` с тестовым `root` без пароля. Запускайте только в изолированной среде. Тест создаёт собственную базу `iplog_test_*` и удаляет её после завершения.

Тестовые MMDB-файлы опубликованы MaxMind по Apache 2.0. Подробности и текст лицензии находятся в [tests/fixtures](tests/fixtures/README.md).
