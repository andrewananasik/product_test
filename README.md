# EventHub

Локальное демо регистрации на мероприятия с каталогом в 1С-Битрикс, тестовым платёжным шлюзом и Mailpit.

## Запуск на Windows

1. Установите Git и запустите Docker Desktop с Linux-контейнерами.
2. Клонируйте репозиторий вместе с закреплённой версией Docker-окружения Битрикса и создайте настройки тестовых сервисов:

   ```powershell
   git clone --recurse-submodules https://github.com/andrewananasik/product_test.git
   cd product_test
   Copy-Item tz/product-test-main/.env.example tz/product-test-main/.env
   ```

   Если репозиторий уже клонирован, выполните `git submodule update --init` и создайте `.env`, если его ещё нет.

3. [Установите демоверсию Битрикса «Старт» и загрузите тестовые мероприятия](eventhub/README.md#локальное-окружение-битрикса).
4. [Запустите EventHub и тестовые сервисы](eventhub/README.md). Каталог откроется по адресу [localhost:3000](http://localhost:3000/).
