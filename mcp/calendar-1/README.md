# calendar-1

Read-only MCP server for the Elbrus family payment calendar.

## Tools

- `list_month_payments` — просмотра платежей за месяц (`YYYY-MM`).
- `list_children` —  список детей
- `get_monthly_expense_summary` —  и сводки расходов planned, paid, and unpaid totals and counts (`YYYY-MM`).

The server calls the existing read API at `CALENDAR_API_URL` (default `http://127.0.0.1:8079/api.php`). It does not connect to PostgreSQL directly and does not expose write operations.

## Local run

From this directory:

```sh
npm install
npm start
```

The MCP client should start the stdio server from its project configuration. The Elbrus app must be available at the configured API URL.
