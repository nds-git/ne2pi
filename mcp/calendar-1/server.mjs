import { McpServer } from '@modelcontextprotocol/server';
import { serveStdio } from '@modelcontextprotocol/server/stdio';
import * as z from 'zod/v4';

const apiUrl = process.env.CALENDAR_API_URL ?? 'http://127.0.0.1:8079/api.php';
const monthSchema = z.string().regex(/^\d{4}-(0[1-9]|1[0-2])$/, 'Месяц должен быть в формате YYYY-MM.');

const paymentSchema = z.object({
  id: z.union([z.number(), z.string()]),
  child: z.string(),
  activity: z.string(),
  tutor: z.string(),
  amount: z.number(),
  due_date: z.string(),
  status: z.enum(['paid', 'unpaid']),
  notes: z.string(),
});

async function getMonthData(month) {
  const url = new URL(apiUrl);
  url.searchParams.set('month', month);

  let response;
  try {
    response = await fetch(url, {
      headers: { Accept: 'application/json' },
      signal: AbortSignal.timeout(8000),
    });
  } catch (error) {
    throw new Error(`Не удалось подключиться к календарю по адресу ${url.origin}. Убедитесь, что проект запущен.`, { cause: error });
  }

  if (!response.ok) {
    throw new Error(`API календаря вернул HTTP ${response.status}.`);
  }

  const payload = await response.json();
  if (payload.error) throw new Error(`API календаря: ${payload.error}`);
  if (!Array.isArray(payload.entries) || !Array.isArray(payload.children)) {
    throw new Error('API календаря вернул ответ неожиданного формата.');
  }

  return payload;
}

function toolResult(data) {
  return {
    content: [{ type: 'text', text: JSON.stringify(data, null, 2) }],
    structuredContent: data,
  };
}

const server = new McpServer({ name: 'calendar-1', version: '1.0.0' });

server.registerTool(
  'list_month_payments',
  {
    title: 'Платежи за месяц',
    description: 'Показывает платежи семейного календаря за указанный месяц YYYY-MM, включая ребёнка, занятие, сумму, срок и статус.',
    inputSchema: z.object({ month: monthSchema }),
    outputSchema: z.object({ month: z.string(), count: z.number().int(), payments: z.array(paymentSchema) }),
  },
  async ({ month }) => {
    const { entries } = await getMonthData(month);
    const payments = entries.map((entry) => ({
      id: entry.id,
      child: String(entry.child),
      activity: String(entry.activity),
      tutor: String(entry.tutor ?? ''),
      amount: Number(entry.amount),
      due_date: String(entry.due_date),
      status: entry.status,
      notes: String(entry.notes ?? ''),
    }));
    return toolResult({ month, count: payments.length, payments });
  },
);

server.registerTool(
  'list_persons',
  {
    title: 'Список участников',
    description: 'Возвращает имена всех участников семейного календаря (взрослые и дети).',
    inputSchema: z.object({}),
    outputSchema: z.object({ count: z.number().int(), persons: z.array(z.string()) }),
  },
  async () => {
    const month = new Date().toISOString().slice(0, 7);
    const { children } = await getMonthData(month);
    const names = children.map(String);
    return toolResult({ count: names.length, persons: names });
  },
);

server.registerTool(
  'get_monthly_expense_summary',
  {
    title: 'Сводка расходов за месяц',
    description: 'Считает запланированную сумму, уже оплаченную и оставшуюся к оплате сумму, а также количество платежей за месяц YYYY-MM.',
    inputSchema: z.object({ month: monthSchema }),
    outputSchema: z.object({
      month: z.string(),
      currency: z.literal('RUB'),
      payment_count: z.number().int(),
      paid_count: z.number().int(),
      unpaid_count: z.number().int(),
      planned_total: z.number(),
      paid_total: z.number(),
      unpaid_total: z.number(),
    }),
  },
  async ({ month }) => {
    const { entries } = await getMonthData(month);
    const payments = entries.map((entry) => ({
      amountKopeks: Math.round(Number(entry.amount) * 100),
      status: entry.status,
    }));
    const plannedKopeks = payments.reduce((total, payment) => total + payment.amountKopeks, 0);
    const paid = payments.filter((payment) => payment.status === 'paid');
    const unpaid = payments.filter((payment) => payment.status === 'unpaid');
    const toRubles = (kopeks) => Number((kopeks / 100).toFixed(2));

    return toolResult({
      month,
      currency: 'RUB',
      payment_count: payments.length,
      paid_count: paid.length,
      unpaid_count: unpaid.length,
      planned_total: toRubles(plannedKopeks),
      paid_total: toRubles(paid.reduce((total, payment) => total + payment.amountKopeks, 0)),
      unpaid_total: toRubles(unpaid.reduce((total, payment) => total + payment.amountKopeks, 0)),
    });
  },
);

serveStdio(() => server);
