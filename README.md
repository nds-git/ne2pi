# Go2up ai — семейный календарь мероприятий

PHP API и Vue-интерфейс для месячного семейного календаря запланированных мероприятий и платежей за секции и занятия с репетиторами. Календарь фиксирует вообще все запланированные мероприятия и расходы для всех участников семьи (`persons`) — и взрослых, и детей, а не только детей. В календаре можно добавлять, редактировать, удалять и отмечать платежи как оплаченные.

## Запуск

Проект подключается к общему Postgres из `/home/docker-common` по Docker-сети `common-network`; собственный Postgres в Compose приложения не создается.

```bash
cd /home/docker-common && make up
cd /home/elbrus-1
make db-create
make up
```

Откройте `http://localhost:8079`. При первом запросе API создаст таблицу `payment_entries` в базе `elbrus`.

Параметры подключения повторяют схему `/home/sheduler2`: хост `common-postgres`, порт `5432`, пользователь `dima`; имя отдельной базы приложения — `elbrus`. Значения заданы в `config.php`.

## API

- `GET /api.php?month=YYYY-MM` — мероприятия/платежи месяца и список участников (`persons`).
- `POST /api.php` — создать платеж.
- `PUT /api.php` — изменить платеж.
- `DELETE /api.php?id=ID` — удалить платеж.

Для создания/изменения передаются `child`, `activity`, `tutor`, `amount`, `due_date`, `status` (`paid` или `unpaid`) и `notes`.

Temporal пока не включен в жизненный цикл приложения: календарь и CRUD не требуют workflow. Его можно добавить для напоминаний после выбора канала отправки и правил напоминания.

## Профили и аватары

Страница редактирования профилей доступна по `/profiles.html`. Для профиля можно выбрать сгенерированный библиотекой Multiavatar рисунок или загрузить фотографию, переместить её в круглой области, настроить масштаб и сохранить обрезанный вариант. Изображения хранятся в `D:\Sites\Elbrus\ai\share` на Windows (в контейнерах — `/var/www/html/uploads/avatars`).

## MCP-сервер календаря

MCP-сервер `calendar-1` (`mcp/calendar-1/`) даёт доступ только для чтения к семейному календарю: он показывает все запланированные мероприятия и платежи по всем участникам семьи. Он не ходит в Postgres напрямую, а вызывает существующее read-API `GET /api.php?month=YYYY-MM` по адресу `CALENDAR_API_URL` (по умолчанию `http://127.0.0.1:8079/api.php`). Операций записи нет.

### Инструменты

- `list_month_payments` — мероприятия/платежи за месяц `YYYY-MM` (участник, занятие, сумма, срок, статус).
- `list_persons` — имена всех участников семьи (взрослые и дети).
- `get_monthly_expense_summary` — сводка за месяц: запланированная, оплаченная и оставшаяся к оплате суммы и количество мероприятий.

### Подключение в IDE (stdio)

Сервер запускается MCP-клиентом (Cursor/Kilo) автоматически по конфигурации `.cursor/mcp.json` через stdio:

```json
{
  "mcpServers": {
    "calendar-1": {
      "command": "node",
      "args": ["\\\\wsl$\\Ubuntu-22.04\\home\\elbrus-1\\mcp\\calendar-1\\server.mjs"],
      "env": { "CALENDAR_API_URL": "http://127.0.0.1:8079/api.php" }
    }
  }
}
```

После подключения инструменты становятся доступны в чате агента IDE.

### Локальный запуск (stdio)

```sh
cd mcp/calendar-1
npm install
npm start
```

### HTTP-обёртка

Для обращений из браузера/Postman/curl (`http-bridge.mjs`) поверх stdio-сервера поднимается HTTP-мост. Он запускает `server.mjs` дочерним процессом и проксирует MCP-запросы по JSON-RPC.

```sh
cd mcp/calendar-1
CALENDAR_API_URL=http://127.0.0.1:8079/api.php npm run http   # порт 8081 по умолчанию
```

Переменные окружения: `BRIDGE_PORT` (по умолчанию `8081`), `BRIDGE_HOST` (по умолчанию `127.0.0.1`), `CALENDAR_API_URL`.

Эндпоинты:

- `GET /health` — статус моста.
- `GET /tools` — список инструментов и их схем (JSON Schema).
- `POST /tools/<name>` — вызов инструмента, тело запроса — аргументы инструмента.
- `POST /rpc` — произвольный MCP-запрос `{ "method": "...", "params": {...} }`.

Примеры curl:

> В PowerShell встроенный алиас `curl` указывает на `Invoke-WebRequest`, который не понимает `-H`/`-d`. Используйте `curl.exe` (Windows 10+) или запускайте в Git Bash/WSL.

```sh
# список инструментов
curl.exe -s http://127.0.0.1:8081/tools

# платежи за месяц
curl.exe -s -X POST http://127.0.0.1:8081/tools/list_month_payments \
  -H "Content-Type: application/json" -d '{"month":"2025-12"}'

# сводка расходов за месяц  получить_сводку_ежемесячных_расходов
curl.exe -s -X POST http://127.0.0.1:8081/tools/get_monthly_expense_summary \
  -H "Content-Type: application/json" -d '{"month":"2025-12"}'

# список участников семьи (аргументы пустые)
curl.exe -s -X POST http://127.0.0.1:8081/tools/list_persons \
  -H "Content-Type: application/json" -d '{}'

# произвольный MCP-запрос
curl.exe -s -X POST http://127.0.0.1:8081/rpc \
  -H "Content-Type: application/json" -d '{"method":"tools/list","params":{}}'
```

В Postman: метод `POST`, URL вида `http://127.0.0.1:8081/tools/list_persons`, Body → raw → JSON `{}`.

Примечания: для работы инструментов требуется запущенный проект (`http://localhost:8079`) и правильный `CALENDAR_API_URL` при старте моста — если API отвечает `HTTP 500`, проверьте порт (рабочий API слушает `8079`). Браузерные запросы к мосту проходят с CORS `*`. Веб-интерфейс сайта по-прежнему обращается к `/api.php` напрямую, мост нужен только для внешних клиентов.
