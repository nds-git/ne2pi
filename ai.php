<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

const AI_URL = 'http://172.18.0.1:3000/v1/completions';
const AI_TIMEOUT = 120;

function aiUrl(): string
{
    $url = getenv('AI_URL');
    return ($url !== false && $url !== '') ? $url : AI_URL;
}

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function database(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/profile_schema.php';
    $dsn = 'pgsql:host=' . HOST . ';port=' . PORT . ';dbname=' . DBASE;
    $pdo = new PDO($dsn, USER, PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function input(): array
{
    $data = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($data)) respond(['error' => 'Некорректные данные запроса'], 400);
    return $data;
}

function monthContext(string $month): array
{
    $pdo = database();
    $stmt = $pdo->prepare("SELECT child, activity, tutor, amount::float AS amount, to_char(due_date, 'YYYY-MM-DD') AS due_date, status, notes FROM payment_entries WHERE due_date >= CAST(:start AS date) AND due_date < (CAST(:start AS date) + INTERVAL '1 month') ORDER BY due_date, id");
    $stmt->execute(['start' => $month . '-01']);
    $entries = $stmt->fetchAll();
    $persons = $pdo->query('SELECT name FROM family_profiles ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
    return ['entries' => $entries, 'persons' => $persons];
}

function buildPrompt(string $message, string $month, array $context): string
{
    $lines = [];
    foreach ($context['entries'] as $e) {
        $status = $e['status'] === 'paid' ? 'оплачено' : 'не оплачено';
        $lines[] = sprintf('- %s: %s (%s, %s) — %s ₽, %s%s',
            $e['due_date'], $e['activity'], $e['child'], $e['tutor'] !== '' ? $e['tutor'] : 'без преподавателя',
            number_format((float)$e['amount'], 0, '.', ' '), $status,
            $e['notes'] !== '' ? ', заметка: ' . $e['notes'] : '');
    }
    $entriesText = $lines ? implode("\n", $lines) : 'нет событий';
    $persons = $context['persons'] ? implode(', ', $context['persons']) : 'нет участников';
    $today = date('Y-m-d');

    return <<<PROMPT
Ты — помощник семейного календаря «Go2up AI». Отвечай по-русски, кратко и по делу.
Участники семьи: {$persons}.
Месяц: {$month}.
Сегодня: {$today}.
События и платежи за месяц:
{$entriesText}

Правила:
1. Если просят информацию (что запланировано, сколько оплатить, какие платежи не оплачены, предупреждения о сроках) — ответь текстом на основе данных выше.
2. Если просят СОЗДАТЬ новое событие/платёж — в конце ответа добавь ОДНУ строку строго такого формата (JSON без пояснений):
ACTION: {"activity":"...","child":"...","tutor":"...","amount":0,"due_date":"YYYY-MM-DD","notes":"..."}
Поля child — имя участника из списка участников; сумма числом, без знака валюты; дату в формате YYYY-MM-DD (если не указана — сегодня или ближайшая разумная).
Не меняй сумму, дату и имя, которые пользователь указал явно — переноси их в ACTION как есть.
Если преподаватель/репетитор не указан, поле tutor оставь пустой строкой "".
3. Если данных недостаточно для создания события — не выводи ACTION, а попроси уточнить.
4. Не выдумывай события, которых нет в данных.

Запрос пользователя: {$message}

Обязательное требование к ответу: ответь коротко и одним предложением.
PROMPT;
}

function callModel(string $prompt): string
{
    $ch = curl_init(aiUrl());
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['prompt' => $prompt], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => AI_TIMEOUT,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Локальная модель недоступна: ' . $err);
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) throw new RuntimeException('Модель вернула некорректный ответ.');
    if ($code >= 400) throw new RuntimeException('Модель вернула HTTP ' . $code);
    return trim((string)($data['response'] ?? ''));
}

function reconcileAction(array $action, string $message): array
{
    if (preg_match('/(\d[\d\s]{2,})\s*(₽|руб|р\.?)/iu', $message, $m)) {
        $amount = (float)str_replace([' ', "\xc2\xa0", "\u{00a0}"], '', $m[1]);
        if ($amount > 0) $action['amount'] = $amount;
    } elseif (preg_match('/\b(\d{1,7})\b/u', $message, $m)) {
        $amount = (float)$m[1];
        if ($amount >= 100) $action['amount'] = $amount;
    }
    $months = [1 => 'январ', 2 => 'феврал', 3 => 'март', 4 => 'апрел', 5 => 'ма', 6 => 'июн', 7 => 'июл', 8 => 'август', 9 => 'сентябр', 10 => 'октябр', 11 => 'ноябр', 12 => 'декабр'];
    if (preg_match('/\b(\d{1,2})\s+(январ|феврал|март|апрел|ма|июн|июл|август|сентябр|октябр|ноябр|декабр)\w*(\s+\d{4})?/iu', $message, $m)) {
        $day = (int)$m[1];
        $monthNum = 12;
        foreach ($months as $num => $root) {
            if (mb_strpos(mb_strtolower($m[2]), $root) === 0 || mb_strpos($root, mb_strtolower($m[2])) === 0) { $monthNum = $num; break; }
        }
        $year = isset($m[3]) && trim($m[3]) !== '' ? (int)trim($m[3]) : (int)date('Y');
        $action['due_date'] = sprintf('%04d-%02d-%02d', $year, $monthNum, $day);
    }
    return $action;
}

function extractAction(string $text, string $message = ''): array
{
    $hadAction = (bool)preg_match('/ACTION:\s*(\{.*\})/su', $text, $m);
    $clean = trim((string)preg_replace('/\s*ACTION:\s*\{.*\}/su', '', $text));
    $fallback = $clean !== '' ? $clean : 'Готово, проверьте данные события.';
    if (!$hadAction) return [null, $text];
    $json = preg_replace('/"{3,}/u', '""', $m[1]);
    $json = preg_replace('/,\s*([}\]])/u', '$1', $json);
    $action = json_decode($json, true);
    if (!is_array($action)) return [null, $fallback];
    $result = [
        'activity' => trim((string)($action['activity'] ?? '')),
        'child' => trim((string)($action['child'] ?? '')),
        'tutor' => trim((string)($action['tutor'] ?? '')),
        'amount' => (float)($action['amount'] ?? 0),
        'due_date' => trim((string)($action['due_date'] ?? '')),
        'notes' => trim((string)($action['notes'] ?? '')),
    ];
    if ($result['child'] === '') $result['child'] = 'Я';
    if ($result['activity'] === '') return [null, $fallback];
    if ($message !== '') $result = reconcileAction($result, $message);
    return [$result, $fallback];
}

try {
    $data = input();
    $message = trim((string)($data['message'] ?? ''));
    if ($message === '') respond(['error' => 'Пустой запрос'], 422);
    $month = (string)($data['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');

    $context = monthContext($month);
    $reply = callModel(buildPrompt($message, $month, $context));
    [$action, $cleanReply] = extractAction($reply, $message);

    respond(['reply' => $cleanReply, 'action' => $action]);
} catch (Throwable $e) {
    error_log((string)$e);
    respond(['error' => 'Помощник недоступен: ' . $e->getMessage()], 503);
}
