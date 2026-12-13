# Эфир

Кабинет стримера для ведения расписания Twitch и автоматической публикации анонсов в Telegram. Приложение использует PHP 8.4, Laravel 13, PostgreSQL 16, Blade и Nginx. HTTP-приложение, планировщик и обработчик очереди запускаются из одного образа.

## Локальный запуск

Из каталога `service` скопируйте `.env.example` в `.env`, если файл ещё не создан. Генерация ключей в PowerShell:

```powershell
if (-not (Test-Path .env)) {
    $appKey = [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $dbPassword = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(24))
    $webhookSecret = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    (Get-Content .env.example -Raw) -replace '(?m)^APP_KEY=$', "APP_KEY=base64:$appKey" -replace '(?m)^DB_PASSWORD=$', "DB_PASSWORD=$dbPassword" -replace '(?m)^TWITCH_EVENTSUB_SECRET=$', "TWITCH_EVENTSUB_SECRET=$webhookSecret" | Set-Content .env -Encoding utf8NoBOM
}
```

Для корректной работы Telegram может потребоваться указать SOCKS5 прокси

Зайдите на сайт, зарегистрируйтесь и создайте разовую запись. Миграции выполняются автоматически перед первым запуском приложения. Для выдачи прав администратора существующей учётной записи выполните команду:

```powershell
docker compose exec app php artisan streams:admin user@example.com
```

Ключ `APP_KEY` нужен для чтения сохранённых токенов. Сохраните его вместе с резервной копией базы. Пароль `DB_PASSWORD` задаётся до первого создания тома PostgreSQL. `docker compose down` останавливает сервис и сохраняет том базы.

## Подключение площадок

1. Подключите HTTPS-прокси или туннель к локальному порту. В `.env` задайте публичный адрес в `APP_URL`, а в настройках Twitch Developer Console зарегистрируйте этот адрес с путём `/integrations/twitch/callback`. Заполните `TWITCH_CLIENT_ID` и `TWITCH_CLIENT_SECRET`. Путь EventSub — `/webhooks/twitch/eventsub`. После обновления конфигурации выполните `docker compose up -d` и откройте кабинет по HTTPS.
2. На странице "Интеграции" подключите Twitch и подтвердите доступ к расписанию. Импорт и регистрация двух подписок проходят в фоне. Результаты видны в кабинете и в журнале. При смене публичного адреса удалите подписки со старым callback в Twitch и добавьте новые. В БД приложение хранит ID подписок. Чтобы обновить их, повторно зарегистрируйте подписки кнопкой в кабинете.
3. Создайте отдельного бота Telegram, добавьте его администратором нужного канала с правом публикации и введите токен и `@username` или числовой ID канала. Бот должен оставаться доступен для редактирования собственных публикаций.

### SOCKS5 для Telegram

Укажите в `.env` адрес `TELEGRAM_PROXY=socks5h://HOST:PORT` и отдельно `TELEGRAM_PROXY_USER` и `TELEGRAM_PROXY_PASSWORD`. Значения логина и пароля указываются без URL-кодирования в одинарных кавычках. Используйте адрес, доступный из контейнеров. Предпочтителен доступ по защищённому туннелю, поскольку SOCKS5 передаёт пароль открытым текстом. Пустой TELEGRAM_PROXY отключает эту настройку. При ошибке соединения отображаются метод и доступный код cURL.

После обновления кода выполните `docker compose build app`, затем `docker compose up -d --no-build`.

## Код и данные

| Часть | Назначение |
|---|---|
| `Domain` | Правила выбора выпуска, перевод локального времени и шаблоны для состояний анонса |
| `Application` | Сценарии OAuth, расписания и рассылки, контракты Twitch и Telegram, задачи очереди |
| `Infrastructure` | Eloquent-модели, адаптеры Twitch Helix, OAuth и Telegram Bot API |
| `Http`, `routes`, `resources/views` | Кабинет с сессией, формы, авторизация и отдельный EventSub webhook |

PostgreSQL хранит выпуски, фактические эфиры, связанные с ними анонсы, доставку и журнал. Собственные разовые записи можно редактировать локально. Для связанных записей приложение применяет правки в Twitch и читает результат при импорте. Логика приложения использует Laravel для транзакций, очередей и доступа к PostgreSQL. Правила из `Domain` исполняются без Laravel, а обращения к внешним площадкам идут через интерфейсы.

При повторной доставке одного webhook запись в `inbound_events` и задача очереди создаются только один раз. Для исходного поста и уведомления о старте есть отдельные записи доставки. При тайм-ауте создания сообщения журнал показывает неопределённый результат. Откройте Telegram и проверьте, появился ли пост, прежде чем выбрать повторную отправку. Самостоятельно зарегистрированная учётная запись получает роль стримера.

## Проверки

```powershell
docker compose build app
docker compose -p streams-verification -f compose.yaml -f compose.test.yaml run --rm tests
docker compose -p streams-verification -f compose.yaml -f compose.test.yaml down
```

PHPUnit обращается к отдельному PostgreSQL в памяти и подменяет ответы Twitch и Telegram. Публичный callback, фактическое изменение расписания Twitch и Telegram-публикации проверяются отдельно с тестовыми аккаунтами.