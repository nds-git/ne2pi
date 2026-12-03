<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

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
    ensureProfileSchema($pdo);
    return $pdo;
}

function input(): array
{
    $data = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($data)) respond(['error' => 'Некорректные данные запроса'], 400);
    return $data;
}

function validateEntry(array $data): array
{
    $child = trim((string)($data['child'] ?? ''));
    $activity = trim((string)($data['activity'] ?? ''));
    $tutor = trim((string)($data['tutor'] ?? ''));
    $date = (string)($data['due_date'] ?? '');
    $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $status = (string)($data['status'] ?? 'unpaid');
    $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($child === '' || $activity === '' || !$dateObj || $dateObj->format('Y-m-d') !== $date || $amount === false || $amount < 0 || !in_array($status, ['paid', 'unpaid'], true)) {
        respond(['error' => 'Проверьте имя ребенка, занятие, дату, сумму и статус платежа'], 422);
    }
    return [
        'child' => mb_substr($child, 0, 80),
        'activity' => mb_substr($activity, 0, 120),
        'tutor' => mb_substr($tutor, 0, 120),
        'amount' => $amount,
        'due_date' => $date,
        'status' => $status,
        'notes' => trim((string)($data['notes'] ?? '')),
    ];
}

try {
    $pdo = database();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $month = (string)($_GET['month'] ?? date('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) respond(['error' => 'Месяц должен быть в формате ГГГГ-ММ'], 400);
        $stmt = $pdo->prepare("SELECT id, child, activity, tutor, amount::float AS amount, to_char(due_date, 'YYYY-MM-DD') AS due_date, status, notes FROM payment_entries WHERE due_date >= CAST(:start AS date) AND due_date < (CAST(:start AS date) + INTERVAL '1 month') ORDER BY due_date, id");
        $stmt->execute(['start' => $month . '-01']);
        $entries = $stmt->fetchAll();
        $children = $pdo->query('SELECT name FROM family_profiles ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        respond(['entries' => $entries, 'children' => $children]);
    }

    if ($method === 'POST' || $method === 'PUT') {
        $rawData = input();
        $data = validateEntry($rawData);
        $profileStmt = $pdo->prepare('INSERT INTO family_profiles(name) VALUES (:name) ON CONFLICT(name) DO UPDATE SET name=EXCLUDED.name RETURNING id');
        $profileStmt->execute(['name' => $data['child']]);
        $profileId = (int)$profileStmt->fetchColumn();
        if ($method === 'POST') {
            $stmt = $pdo->prepare('INSERT INTO payment_entries (child, profile_id, activity, tutor, amount, due_date, status, notes) VALUES (:child, :profile_id, :activity, :tutor, :amount, :due_date, :status, :notes) RETURNING id');
            $stmt->execute($data + ['profile_id' => $profileId]);
            respond(['id' => (int)$stmt->fetchColumn()], 201);
        }
        $id = filter_var($rawData['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) respond(['error' => 'Не указан платеж'], 400);
        $stmt = $pdo->prepare('UPDATE payment_entries SET child=:child, profile_id=:profile_id, activity=:activity, tutor=:tutor, amount=:amount, due_date=:due_date, status=:status, notes=:notes, updated_at=NOW() WHERE id=:id');
        $stmt->execute($data + ['profile_id' => $profileId, 'id' => $id]);
        if ($stmt->rowCount() === 0) respond(['error' => 'Платеж не найден'], 404);
        respond(['ok' => true]);
    }

    if ($method === 'DELETE') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) respond(['error' => 'Не указан платеж'], 400);
        $stmt = $pdo->prepare('DELETE FROM payment_entries WHERE id=:id');
        $stmt->execute(['id' => $id]);
        if ($stmt->rowCount() === 0) respond(['error' => 'Платеж не найден'], 404);
        respond(['ok' => true]);
    }

    header('Allow: GET, POST, PUT, DELETE');
    respond(['error' => 'Метод не поддерживается'], 405);
} catch (Throwable $e) {
    error_log((string)$e);
    respond(['error' => 'Ошибка сервера. Проверьте подключение к базе данных.'], 500);
}
