# ip_logger · Screenshots · Скриншоты

[English overview](../../README.md) · [Русское описание](../../README.ru.md)

The **Amber Bay** newsletter links to a walking guide, a trail map and tide times. Select a screenshot to open the full-size PNG. Both guides use the same captures because the admin panel is in English.

В рассылке **«Янтарная бухта»** есть ссылки на путеводитель, карту троп и расписание приливов. Нажмите на снимок, чтобы открыть PNG в полном размере. Интерфейс панели на английском, поэтому в обоих описаниях использованы одни и те же снимки.

## Visit log · Журнал визитов

Of the ten requests, four fetched the email image and six followed links. The warning beside two image requests indicates proxy headers.

Из десяти запросов четыре пришлись на картинку в письме и шесть на ссылки. У двух загрузок картинки есть предупреждение о заголовках прокси.

<p align="center">
  <a href="visits.png"><img src="visits.png" width="1000" alt="Visit log · Журнал визитов"></a>
</p>

## Short links · Короткие ссылки

The June draft has an internal label and a public title for the lighthouse walk. The old winter link is disabled.

В черновике июньского выпуска указаны внутренняя метка и публичный заголовок прогулки к маяку. Ссылка на зимний выпуск отключена.

<p align="center">
  <a href="slugs.png"><img src="slugs.png" width="1000" alt="Short links · Короткие ссылки"></a>
</p>

## Route inspection · Проверка маршрута

Disabling `/guide` would break `/may` and, through it, `/weekend`. Selecting the name inspects the route. **Open tracked link** would record a visit.

Если отключить `/guide`, перестанут работать `/may` и зависящая от неё `/weekend`. Нажатие на имя показывает маршрут. Если нажать **Open tracked link**, в журнал попадёт новый визит.

<p align="center">
  <a href="route.png"><img src="route.png" width="1000" alt="Route inspection · Проверка маршрута"></a>
</p>

## Filtered log · Выборка по ссылке

Select **view** beside `guide` to see its three requests across all dates. The global total stays at ten.

Нажмите **view** рядом с `guide`, чтобы увидеть три запроса за всё время. Общий счётчик по-прежнему показывает десять.

<p align="center">
  <a href="filtered.png"><img src="filtered.png" width="1000" alt="Filtered log · Выборка по ссылке"></a>
</p>

## Image request · Запрос изображения

**Visit 421.** The query identifies the May issue. Expand **request headers** to find the `Via` header that triggered the proxy warning.

**Визит 421.** Метка в адресе указывает на майский выпуск. В блоке **request headers** виден заголовок `Via`, из-за которого появилось предупреждение о прокси.

<p align="center">
  <a href="pixel.png"><img src="pixel.png" width="590" alt="Image request · Запрос изображения"></a>
</p>

## Click details · Карточка перехода

**Visit 422.** The browser sent fingerprint 96 for this request. The visit and its fingerprint have separate IDs in the database.

**Визит 422.** Браузер прислал данные, которые сохранились как отпечаток 96. У визита и связанного с ним отпечатка свои номера в базе.

<p align="center">
  <a href="click.png"><img src="click.png" width="870" alt="Click details · Карточка перехода"></a>
</p>

## Capture notes · Как сделаны снимки

Chrome opened the PHP admin pages on a local server with a temporary MariaDB database. All events, IP addresses, network names and browser measurements are examples. The browser could only request local admin pages. The screenshots used no production records or Telegram messages.

Снимки сделаны в Chrome на локальном PHP-сервере с временной базой MariaDB. События, IP-адреса, названия сетей и данные браузеров подготовлены для примера. Браузер мог обращаться только к локальным страницам панели. Рабочие записи и сообщения Telegram не использовались.

To follow the same route in a test installation, create `guide` pointing to an external page, `may` pointing to `/guide` and `weekend` pointing to `/may`. Enter full URLs for all three destinations. In **slugs**, select **guide** to see both dependencies. In **visits**, select an ID to open the request details.

Чтобы повторить пример на тестовом стенде, направьте `guide` на внешнюю страницу, `may` на `/guide`, а `weekend` на `/may`. Для всех трёх адресов назначения укажите полные URL. В разделе **slugs** нажмите **guide**, чтобы увидеть обе зависимости. В разделе **visits** нажмите на номер записи, чтобы открыть подробности.
