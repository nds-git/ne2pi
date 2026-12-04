<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

$isWeb = PHP_SAPI !== 'cli';

function loadEnv(string $path): void
{
    if (!is_file($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') === false) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\"'");
        if ($key !== '' && getenv($key) === false) putenv("$key=$value");
    }
}

loadEnv(__DIR__ . '/.env');
require_once __DIR__ . '/config.php';

function envOr(string $key): string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        throw new RuntimeException("Не задана переменная окружения $key");
    }
    return $value;
}

function database(): PDO
{
    $dsn = 'pgsql:host=' . HOST . ';port=' . PORT . ';dbname=' . DBASE;
    return new PDO($dsn, USER, PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function todayLabel(DateTimeImmutable $date): string
{
    $months = [1 => 'янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
    return $date->format('d') . '.' . $months[(int)$date->format('n')] . '.' . $date->format('y');
}

function money(float $value): string
{
    return number_format($value, 0, '.', '');
}

function buildMessage(array $entries, DateTimeImmutable $today): string
{
    $lines = [
        'О, мой король королей!🫅',
        '🌟☝️🦾🌈🧞‍♂️🧠⭐️',
        '🧉Сегодня ' . todayLabel($today) . ' запланировано',
        '= = = = = = = = = = = = = =',
    ];
    $total = 0.0;
    $unpaid = 0.0;
    foreach ($entries as $entry) {
        $amount = (float)$entry['amount'];
        $total += $amount;
        if ($entry['status'] === 'paid') {
            $icon = '✅';
            $label = '[оплачено]';
        } else {
            $icon = '💸';
            $label = '[оплатить]';
            $unpaid += $amount;
        }
        $lines[] = sprintf('%s %s %s %s %s', $icon, $entry['activity'], $entry['child'], money($amount), $label);
    }
    if (!$entries) {
        $lines[] = 'Сегодня занятий нет.';
    }
    $lines[] = '- - - - - - - - - - - - - - - - - - - -';
    $tail = '♾️ Итого: ' . money($total);
    if ($unpaid > 0) $tail .= ' (доплатить ' . money($unpaid) . ')';
    $lines[] = $tail;
    return implode("\n", $lines);
}

function fetchTodayEntries(): array
{
    $today = new DateTimeImmutable('today');
    $pdo = database();
    $stmt = $pdo->prepare("SELECT child, activity, tutor, amount::float AS amount, to_char(due_date, 'YYYY-MM-DD') AS due_date, status FROM payment_entries WHERE due_date = CAST(:day AS date) ORDER BY due_date, id");
    $stmt->execute(['day' => $today->format('Y-m-d')]);
    return [$today, $stmt->fetchAll()];
}

function sendTelegram(string $token, string $chatId, string $text): void
{
    $lastError = '';
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => [
                'chat_id' => $chatId,
                'text' => $text,
                'disable_web_page_preview' => 'true',
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response !== false) {
            $data = json_decode((string)$response, true);
            if ($code < 400 && is_array($data) && ($data['ok'] ?? false) === true) return;
            throw new RuntimeException('Telegram ответил HTTP ' . $code . ': ' . (string)$response);
        }
        $lastError = $error;
        sleep(2);
    }
    throw new RuntimeException('Telegram недоступен: ' . $lastError);
}

try {
    if ($isWeb && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Метод не поддерживается'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    [$today, $entries] = fetchTodayEntries();
    $message = buildMessage($entries, $today);
    sendTelegram(envOr('TELEGRAM_BOT_TOKEN'), envOr('TELEGRAM_CHAT_ID'), $message);

    if ($isWeb) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'sent' => true, 'message' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        fwrite(STDOUT, $message . "\n");
    }
} catch (Throwable $e) {
    if ($isWeb) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } else {
        fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
