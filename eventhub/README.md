# EventHub

[Уточнения продукт-оунера](docs/product-decisions.md)

Локальная среда EventHub. Карточка работает на Next.js 16, TypeScript и Tailwind, API — на PHP 8.5, Symfony 8.1 и PostgreSQL. Для запуска нужен работающий Docker с Docker Compose и [подготовленный Битрикс](#локальное-окружение-битрикса).

Выполните в этой папке:

```powershell
docker compose -f ../tz/product-test-main/docker-compose.yml up -d --wait gateway mailpit toxiproxy
docker compose -f compose.yaml -f docker/payments.local.yaml up -d --build --wait
curl.exe -fsS http://localhost:8090/api/health
```

Открой [каталог мероприятий](http://localhost:3000/) и выбери мероприятие. Логотип EventHub возвращает в каталог из карточки и кабинета. Каталог показывает опубликованные мероприятия из Битрикса, цены, даты и свободные места. Без параметра участника сайт открывается в гостевом режиме.

Карточка получает сведения о мероприятии, остаток и активную запись одним запросом к Symfony. Next.js передаёт тестовые токены на сервере; гостевой запрос идёт без токена. Перед выдачей карточки Next.js дополнительно проверяет доступ, чтобы снятая с публикации страница возвращала HTTP 410 ещё до потоковой отправки HTML. Переключатель участников доступен в локальном деморежиме, а Symfony принимает эти токены в `dev` и `test`. Выбор Алисы или Боба в URL — тестовая имитация входа; полноценная авторизация пользователей пока не реализована.

Ответ `{"status":"ok"}` означает, что Symfony обработал запрос и выполнил пробный запрос к PostgreSQL. При сбое подключения API возвращает HTTP 503.

Проверка запроса к API с подключением к локальной PostgreSQL:

```powershell
docker compose exec -T api php bin/phpunit
```

После правок повтори команду запуска EventHub с обоими файлами Compose. Для просмотра статуса используй `docker compose ps`, для логов — `docker compose logs web api`. Команда `docker compose -f compose.yaml -f docker/payments.local.yaml stop` останавливает среду с сохранением данных.

API доступен с этого компьютера на порту 8090. PostgreSQL доступен контейнерам проекта. В этой среде используется встроенный сервер PHP для локальной разработки.

## Обновление и откат локального демо

Перед обновлением сохраните хеш текущего коммита и сделайте резервные копии PostgreSQL и Битрикса, если нужно сохранить свои данные. После переключения на новую ревизию выполните `git submodule update --init` и запустите среду командами выше. API применяет миграции при старте. Проверьте `/api/health`, каталог и нужный сценарий из README.

Если схема базы совместима с предыдущей версией, для отката переключитесь на сохранённую ревизию, обновите подмодуль и пересоберите контейнеры теми же командами. Если миграция несовместима, для отката понадобится резервная копия базы, сделанная до обновления. Восстановление вернёт состояние на момент копирования, поэтому сначала сохраните данные, появившиеся после выпуска.

## Каталог и ссылки на подборки

Открой [каталог](http://localhost:3000/) и укажи запрос, город, тему, диапазон дат или признак «Только со свободными местами». Поиск ищет совпадения по началу слов в названии, теме, городе и площадке. Даты включают обе границы и считаются по местному времени мероприятия. Фильтр свободных мест показывает мероприятия с открытой записью.

После применения фильтров скопируй адрес страницы и открой его в другой вкладке. В адресе сохраняются условия подборки. Для гостевой ссылки убери параметр `participant`. Остаток мест проверяется заново при открытии. Для превью в Telegram сайт и изображение должны быть доступны извне. Перед запуском по публичному адресу укажи его в `EVENTHUB_PUBLIC_URL`; локально метаданные можно проверить запросом `curl.exe -A TelegramBot http://localhost:3000/`.

## Бесплатная запись

При запуске API миграции создают таблицы PostgreSQL. Для демонстрации выполните в PowerShell:

```powershell
$event = 'http://localhost:8090/api/events/demo-one-seat'
curl.exe -fsS "$event/availability"
$alice = curl.exe -fsS -X POST -H 'Authorization: Bearer local-demo-alice' "$event/registrations" | ConvertFrom-Json
curl.exe -i -sS -X POST -H 'Authorization: Bearer local-demo-bob' "$event/registrations"
curl.exe -i -sS -X DELETE -H 'Authorization: Bearer local-demo-alice' "$event/registrations/$($alice.registrationId)"
curl.exe -fsS "$event/availability"
```

На пустом событии первая запись возвращает `201`, попытка Боба возвращает `409 sold_out`, отмена возвращает `204`. Последний запрос показывает `available: 1`. После отмены Боб может записаться с тем же токеном. Повторная запись того же участника возвращает его активную запись, а повторная отмена сохраняет то же состояние.

Токены Алисы и Боба действуют только в окружениях `dev` и `test`. Новая запись доступна с момента «Открытия записи» до «Начала» мероприятия. Если «Открытие записи» в Битриксе не задано, записаться можно сразу после публикации. Время берётся из Битрикса с часовым поясом площадки. Бесплатная отмена доступна строго до начала и сразу освобождает место.

Проверки времени входят в `php bin/phpunit`. Отдельная проверка гонки запускает два параллельных HTTP-запроса за Алису и Боба на временное мероприятие с одним местом:

```powershell
docker compose exec -T api php tests/registration-race.php
```

Ожидается один ответ `201` и один `409 sold_out`. Скрипт также проверяет, что подтверждена одна запись и свободных мест нет.

### Групповая заявка

Открой карточку за [Алису](http://localhost:3000/events/demo-one-seat?participant=alice) или [Боба](http://localhost:3000/events/demo-one-seat?participant=bob), нажми «Пригласить коллег» и укажи от одного до четырёх email. Для записи за себя добавь свой адрес `demo-alice@eventhub.test` или `demo-bob@eventhub.test`. Эти адреса связаны с профилями в локальном демо. После отправки места сразу появятся в «Моих записях», а очередь отправит каждому участнику отдельное письмо с подтверждением.

Для проверки писем запусти тестовую почту командой `docker compose -f ../tz/product-test-main/docker-compose.yml up -d mailpit toxiproxy`. Введи вымышленные адреса, например `colleague-one@example.test` и `colleague-two@example.test`, и открой [Mailpit](http://localhost:8025). Письма останутся в этом ящике. Если тестовая почта временно недоступна, бронь сохраняется, а сервис повторяет отправку. Для просмотра писем, которые исчерпали попытки, выполни `docker compose exec -T registration-mail php bin/console messenger:failed:show`.

При трёх свободных местах оформи за Алису заявку на `demo-bob@eventhub.test` и `colleague@example.test`. Затем попробуй записать за Боба ещё двух участников с другими адресами. Сайт должен показать «Свободных мест: 1», а число записавшихся останется равным двум. В «Моих записях» Алиса увидит оба места, Боб — своё. Отмени место за Боба и проверь в разделе Алисы, что место коллеги осталось. Его можно отменить за Алису как автора заявки.

Для проверки одновременных запросов из любой папки в Windows запусти:

```powershell
docker compose exec -T api php tests/registration-race.php --group
```

Скрипт создаёт временное мероприятие с тремя местами и ждёт, пока обе заявки по два человека дойдут до блокировки в PostgreSQL. Ожидается один `201` и один `409 insufficient_places` с `available: 1`. Для одиночной записи на последнее место запусти эту же команду без `--group`.

Групповая ручка `POST /api/events/{eventId}/registrations/group` принимает JSON `{"emails":["one@example.test","two@example.test"]}`. Активное место уникально по мероприятию и email, регистр и пробелы по краям адреса не учитываются. Отмена одного места выполняется через существующий `DELETE /api/events/{eventId}/registrations/{registrationId}` и доступна до начала мероприятия.

Миграция сохраняет UUID существующих записей и связывает их с адресами демо-профилей. Обратная миграция блокируется после появления мест, оформленных за других участников, поскольку прежняя схема не может их представить.

При записи и отмене Symfony берёт блокировку строки вместимости события до конца транзакции. Каждый запрос записи заново считает активные записи уже под этой блокировкой. База также запрещает две активные записи одного участника на одно событие.

## Платная бронь

В локальном Битриксе повторно запусти [скрипт наполнения](#локальное-окружение-битрикса), чтобы создать `demo-paid-one-seat` с одним местом за 1 500 ₽. В Битриксе цена хранится в копейках в поле «Цена в копейках (0 — бесплатно)».

Запусти шлюз, почту и EventHub из папки проекта.

```powershell
docker compose -f ../tz/product-test-main/docker-compose.yml up -d --wait gateway mailpit toxiproxy
docker compose -f compose.yaml -f docker/payments.local.yaml up -d --build --wait
```

1. Открой [платное демо за Алисой](http://localhost:3000/events/demo-paid-one-seat?participant=alice) и нажми «Забронировать и оплатить».
2. Пока открыта страница шлюза, проверь [карточку Боба](http://localhost:3000/events/demo-paid-one-seat?participant=bob). Свободных мест нет, записавшихся пока 0.
3. На шлюзе нажми «Оплатить». Когда придёт уведомление шлюза, запись появится на карточке и в [«Моих записях» Алисы](http://localhost:3000/my-registrations?participant=alice), а письмо придёт в [Mailpit](http://localhost:8025).
4. Отмени запись до начала мероприятия. Место освободится сразу. При отмене за 24 часа или раньше шлюз возвращает всю сумму и приходит письмо о возврате.

Место удерживается 15 минут с момента бронирования. Кнопка «Отменить бронь» освобождает место сразу. Если оплата по отменённой брони всё-таки поступит, сервис оформит полный возврат. Когда срок брони истекает, место автоматически учитывается как свободное. Страница тестового шлюза может оставаться доступной дольше самой брони. Если уведомление об оплате приходит после истечения брони, Symfony подтверждает запись при наличии места или возвращает оплату и отправляет письмо. Повторное уведомление не создаёт новую запись или возврат. Платная бронь оформляется на одно место за текущего участника.

Границу 15 минут, дубли уведомлений и оба сценария поздней оплаты можно проверить без ожидания через `docker compose exec -T api php bin/phpunit --filter PaymentBookingControllerTest`.

## Локальное окружение Битрикса

Для разработки используется официальная демоверсия «1С-Битрикс: Управление сайтом», редакция «Старт». Docker-окружение берётся из [bitrix-tools/env-docker](https://github.com/bitrix-tools/env-docker/tree/3c38faad93291106812f6b9ab586bdae32aba951) и находится в соседней папке `bitrix-env`.

Из папки EventHub запусти контейнеры и скачай официальный установщик:

```powershell
$bitrix = @('-p', 'eventhub-bitrix', '-f', '../bitrix-env/docker-compose.yml', '-f', 'docker/bitrix.local.yaml')
docker compose @bitrix up -d --wait nginx
docker compose @bitrix exec -T --user bitrix php sh -ec 'cd /opt/www; if [ ! -f index.php ] && [ ! -f bitrixsetup.php ]; then wget -O bitrixsetup.php https://www.1c-bitrix.ru/download/scripts/bitrixsetup.php; fi'
```

Первоначальный загрузчик открывается по адресу [127.0.0.1:8588/bitrixsetup.php](http://127.0.0.1:8588/bitrixsetup.php?lang=ru). После выбора «Старт» и загрузки демоверсии откроется [мастер установки](http://127.0.0.1:8588/index.php). Для мастера подготовлена существующая база `eventhub_bitrix`, сервер `mysql`, пользователь `eventhub_bitrix`, локальный пароль `eventhub-bitrix-local`. Учётную запись администратора Битрикса мастер создаёт отдельно.

После создания администратора для чистой установки убери установочный `index.php` из веб-каталога и открой [админку](http://127.0.0.1:8588/bitrix/admin/).

Из папки EventHub создай инфоблоки и тестовые данные:

```powershell
$OutputEncoding = [System.Text.UTF8Encoding]::new($false)
Get-Content -LiteralPath bitrix/seed.php -Raw -Encoding utf8 | docker compose @bitrix exec -T --user bitrix --workdir /opt/www php php
```

В админке открой **Контент → EventHub → Мероприятия**. В списке появится «Дизайн в работе» с символьным кодом `demo-one-seat`, одним местом, площадкой и спикером. Повторный запуск скрипта добавляет отсутствующие данные и сохраняет сделанные в админке правки.

Контейнер `content-sync` загружает весь инфоблок «Мероприятия» по внутренней Docker-сети сразу после запуска и примерно каждые 15 секунд. Ручка Битрикса защищена токеном `EVENTHUB_CONTENT_TOKEN`. Для локального запуска оба проекта используют одинаковое значение по умолчанию. При настройке своего токена передайте одинаковую переменную окружения обоим проектам перед запуском.

Symfony обновляет содержимое, признак публикации и вместимость в одной строке PostgreSQL. Записи участников сохраняются при синхронизации. При сбое Symfony сохраняет предыдущие данные и повторяет запрос в следующем цикле. Ошибки видны в `docker compose logs content-sync`. Открытая карточка обновляет данные каждые 5 секунд.

Чтобы проверить синхронизацию, запишись за Алису, затем в админке поменяй название и вместимость на 2. После сохранения карточка должна показать новое название, подтверждённую запись Алисы и одно свободное место. Попробуй записаться за Боба. После проверки отмени обе тестовые записи и верни исходные поля в Битриксе.

Для приёмки предстоит автоматизировать установку дистрибутива и вызов скрипта наполнения на чистой машине.

## Гость, мои записи и снятие с публикации

- [Карточка за гостя](http://localhost:3000/events/demo-one-seat?participant=guest).
- [Карточка за Алисой](http://localhost:3000/events/demo-one-seat?participant=alice).
- [Мои записи Алисы](http://localhost:3000/my-registrations?participant=alice).
- [Мои записи Боба](http://localhost:3000/my-registrations?participant=bob).

Гость может просмотреть опубликованное мероприятие. Для записи нужно явно выбрать тестового участника. «Мои записи» показывают только активные записи этого участника, включая мероприятия, снятые с публикации. Отменённая запись не даёт доступа к закрытой карточке.

Проверка через админку:

1. Запишите Алису на опубликованное мероприятие.
2. В Битриксе откройте **Контент → EventHub → Мероприятия → само мероприятие**, снимите «Активность» и сохраните.
3. Подождите синхронизации, обычно 15 секунд, не более минуты.
4. Откройте гостевую ссылку. Появится «Мероприятие снято с публикации». В Network запрос типа **document** возвращает **410**. Открывайте ссылку или перезагружайте страницу после запуска Network.
5. Из «Моих записей» Алисы откройте мероприятие: HTTP **200**, кнопка «Отменить запись» показывает, что запись сохранена. Участник без активной записи получает **410**, как гость.
6. Верните «Активность», дождитесь синхронизации и обновите гостевую страницу: HTTP **200**.

Автоматическая проверка на работающей локальной среде (PowerShell 7):

```powershell
./tests/publication-smoke.ps1
```

Скрипт меняет `ACTIVE` самого мероприятия через API Битрикса, ждёт обычную синхронизацию и проверяет HTTP-статусы HTML, кабинет и сохранение идентификатора записи. Исходная активность восстанавливается в `finally`; существующая запись Алисы сохраняется, а созданная только для теста отменяется. Для запуска мероприятие должно быть опубликовано, и у Алисы должно быть место или существующая запись. Во время проверки не редактируйте активность этого же мероприятия параллельно.

API: `GET /api/events/{eventId}` доступен гостю для опубликованных мероприятий; `GET /api/me/registrations` требует токен участника. Снятое с публикации мероприятие возвращает `410 event_unpublished` посетителю без активной записи; неизвестное — `404 event_not_found`. Новая запись на снятое мероприятие закрыта; владелец существующей записи может её отменить.

## Кабинет организатора и администратора

Открой [«Управление мероприятиями»](http://localhost:3000/staff) и введи ключ доступа из локального набора.

| Ключ для локального демо | Доступ |
| --- | --- |
| `local-demo-staff-organizer-design` | Организатор мероприятия `demo-one-seat` |
| `local-demo-staff-organizer-workshops` | Организатор платного воркшопа в Москве и демомероприятий в Казани и Екатеринбурге |
| `local-demo-staff-admin` | Администратор, все мероприятия, включая снятые с публикации и без организатора |

На существующей локальной среде повторно запусти `bitrix/seed.php` указанным выше способом. Он добавит свойство **Идентификатор организатора EventHub** и заполнит его у исходных московских демомероприятий, если поле пустое. Мероприятия в Казани и Екатеринбурге создаются с назначенным организатором. Для другого мероприятия задай в этом поле идентификатор учётной записи. После очередной синхронизации старая учётная запись теряет доступ, если назначен другой организатор или поле очищено. Изменения контента, вместимости и публикации по-прежнему делаются в Битриксе.

В кабинете учитываются подтверждённые места, включая места из оплаченных броней и групповых заявок. Отменённые записи и неоплаченные брони в список и CSV не входят. Если подтверждённых записей больше, чем текущая вместимость, предупреждение появляется в списке мероприятий и на странице участников. Данные обновляются при открытии или перезагрузке страницы.

Таблица показывает по 50 строк. CSV содержит весь доступный список с email и временем записи в ISO 8601. Формат — UTF-8 с BOM, разделитель — точка с запятой. Email, начинающийся с символа формулы, экранируется для открытия в табличном редакторе.

API кабинета принимает Bearer-ключ на `GET /api/staff/session`, `GET /api/staff/events`, `GET /api/staff/events/{eventId}/participants?page=1` и `GET /api/staff/events/{eventId}/participants.csv`. При обращении к чужому мероприятию API возвращает `404`. Доступ проверяется заново для каждой выгрузки и каждого запроса страницы.

Вне локального демо задай `EVENTHUB_STAFF_DEMO=0` и передай `EVENTHUB_STAFF_ACCOUNTS` как JSON-объект. Ключ объекта — идентификатор из Битрикса, значение — объект с полями `role` (`organizer` или `admin`) и `sha256` (SHA-256 персонального случайного ключа в нижнем регистре). Используй ключи из 32 случайных байт, закодированных в hex. На сайте ключ передаётся только через форму входа и хранится в HttpOnly cookie на восемь часов. Для внешнего адреса нужен HTTPS и корректный `EVENTHUB_PUBLIC_URL`. Удаление или смена хеша отключает старый ключ при следующем запросе после применения конфигурации.

Проверка доступа, переназначения организатора и CSV на 15 000 строк:

```powershell
docker compose exec -T api php bin/phpunit --filter StaffRosterControllerTest
```

## Оформление карточки

Интерфейс использует локальный Medeo Sans Variable, а превью каталога — Medeo Sans Display. Оба файла взяты из [релиза Medeo 1.1.0](https://github.com/DNFDEVS/medeo-font/releases/tag/v1.1.0). Лицензия SIL OFL 1.1 находится в `frontend/assets/fonts/medeo/OFL.txt`.

Обложка `frontend/public/images/workshop.png` создана встроенным ImageGen. Промпт:

> Photorealistic editorial photo for the cover of a UX design workshop event card. Wide landscape photographic composition, intended to be cropped to 2.25:1 across the middle. In a modern product design studio, three adult coworkers seen in candid side and three-quarter profile lean over a dark charcoal desk, collaborating on interface sketches while one hand places a chartreuse sticky note on a sheet. Graphic contrast of a bright electric chartreuse pinboard and very dark moss and charcoal clothing. Warm late afternoon window light, authentic editorial photography, believable hands, subtle grain, sharp tactile paper details, uncluttered scene. The active group and hands should all sit in the middle horizontal strip of the composition. No legible writing, text, logos, overlays or graphic frames.

Обложки каталога и страниц демомероприятий лежат в `frontend/public/images`. Для «Тестового дизайна» используется исходная фотография. Для остальных мероприятий встроенный ImageGen получил следующие промпты.

- `paid-design-workshop.webp` — photorealistic-natural. Wide landscape editorial photo for an EventHub event cover, central 2.6:1 crop must preserve the key scene, camera subjects near the horizontal centerline. A small hands-on product design workshop, close over-the-shoulder view of two adult designers arranging unlabeled wireframe printouts, blue sticky notes and a pencil on a light oak table. Slate blue and warm cream tones, morning light. Realistic photography, natural textures, no logos, no legible text, no overlays, no border.
- `interface-lab-kazan.webp` — photorealistic-natural. Wide landscape editorial photo for an EventHub event cover, central 2.6:1 crop must preserve the key scene, camera subjects near the horizontal centerline. An interface usability testing lab in Kazan, a participant using a smartphone at a bright table while a researcher quietly observes from the side, soft green and off-white interior, candid atmosphere. Realistic photography, natural textures, no logos, no legible text, no overlays, no border.
- `product-data-ekaterinburg.webp` — photorealistic-natural. Wide landscape editorial photo for an EventHub event cover, central 2.6:1 crop must preserve the key scene, camera subjects near the horizontal centerline. A product analytics meetup in Yekaterinburg, a facilitator and seated participants examining large simple abstract charts projected on a wall, dark navy with subtle warm orange, side view at a comfortable distance. Realistic photography, natural textures, no logos, no legible text, no overlays, no border.
- `design-systems-workshop.webp` — photorealistic-natural. Wide landscape editorial photo for an EventHub event cover, central 2.6:1 crop must preserve the key scene, camera subjects near the horizontal centerline. A paid hands-on design systems workshop, overhead three-quarter view of a designer organizing small colored component cards into a precise grid, a laptop showing abstract geometric interface elements, cobalt and rust accents. Realistic photography, natural textures, no logos, no legible text, no overlays, no border.
- `product-discovery-workshop.webp` — photorealistic-natural. Wide landscape editorial photo for an EventHub event cover, central 2.6:1 crop must preserve the key scene, camera subjects near the horizontal centerline. A paid product discovery workshop, small team clustering pale coral and lavender sticky notes on a glass board in a daylight studio, photographed from beside the board, visible hands and silhouettes, purposeful natural gestures. Realistic photography, natural textures, no logos, no legible text, no overlays, no border.
