<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function output(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function db(): PDO
{
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/profile_schema.php';
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO('pgsql:host=' . HOST . ';port=' . PORT . ';dbname=' . DBASE, USER, PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        ensureProfileSchema($pdo);
    }
    return $pdo;
}

function saveAvatar(PDO $pdo, array $data): array
{
    $profileId = filter_var($data['profile_id'] ?? null, FILTER_VALIDATE_INT);
    $imageData = (string)($data['image_data'] ?? '');
    if (!$profileId) output(['error' => 'Профиль не выбран'], 422);
    if (strlen($imageData) > 14 * 1024 * 1024 || !preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=]+)$/D', $imageData, $match)) {
        output(['error' => 'Не удалось обработать изображение. Попробуйте другой файл.'], 422);
    }

    $bytes = base64_decode($match[1], true);
    if ($bytes === false || strlen($bytes) > 10 * 1024 * 1024) output(['error' => 'Изображение слишком большое'], 413);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $dimensions = getimagesizefromstring($bytes);
    if ($mime !== 'image/png' || !$dimensions || $dimensions[0] !== 512 || $dimensions[1] !== 512) {
        output(['error' => 'Ожидалось PNG-изображение аватара размером 512 × 512'], 422);
    }

    $directory = __DIR__ . '/uploads/avatars';
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать папку аватаров');
    }
    $path = 'uploads/avatars/' . bin2hex(random_bytes(16)) . '.png';
    if (file_put_contents(__DIR__ . '/' . $path, $bytes, LOCK_EX) === false) {
        throw new RuntimeException('Не удалось сохранить изображение в общей папке');
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT avatar_path FROM family_profiles WHERE id=:id FOR UPDATE');
        $stmt->execute(['id' => $profileId]);
        $oldAvatar = $stmt->fetchColumn();
        if ($oldAvatar === false) {
            $pdo->rollBack();
            @unlink(__DIR__ . '/' . $path);
            output(['error' => 'Профиль не найден'], 404);
        }
        $pdo->prepare('UPDATE family_profiles SET avatar_path=:path, updated_at=NOW() WHERE id=:id')
            ->execute(['path' => $path, 'id' => $profileId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink(__DIR__ . '/' . $path);
        throw $e;
    }

    if (is_string($oldAvatar) && str_starts_with($oldAvatar, 'uploads/avatars/')) {
        @unlink(__DIR__ . '/' . $oldAvatar);
    }
    return ['ok' => true, 'avatar' => '/' . $path];
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = (string)($_GET['action'] ?? '');

    if ($method === 'GET' && $action === '') {
        $profiles = $pdo->query('SELECT id, name, avatar_path AS avatar FROM family_profiles ORDER BY name')->fetchAll();
        foreach ($profiles as &$profile) {
            if ($profile['avatar']) $profile['avatar'] = '/' . $profile['avatar'];
            $profile['id'] = (int)$profile['id'];
        }
        output(['profiles' => $profiles]);
    }

    if ($method === 'POST' && $action === '') {
        $data = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $name = trim((string)($data['name'] ?? ''));
        $id = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        if ($name === '' || mb_strlen($name) > 80) output(['error' => 'Имя должно содержать от 1 до 80 символов'], 422);

        if ($id) {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE family_profiles SET name=:name, updated_at=NOW() WHERE id=:id RETURNING id');
            $stmt->execute(['name' => $name, 'id' => $id]);
            if (!$stmt->fetchColumn()) { $pdo->rollBack(); output(['error' => 'Профиль не найден'], 404); }
            $pdo->prepare('UPDATE payment_entries SET child=:name, updated_at=NOW() WHERE profile_id=:id')->execute(['name' => $name, 'id' => $id]);
            $pdo->commit();
            output(['id' => (int)$id, 'name' => $name]);
        }

        $stmt = $pdo->prepare('INSERT INTO family_profiles(name) VALUES (:name) RETURNING id');
        $stmt->execute(['name' => $name]);
        output(['id' => (int)$stmt->fetchColumn(), 'name' => $name], 201);
    }

    if ($method === 'POST' && $action === 'save-avatar') {
        $data = json_decode((string)file_get_contents('php://input'), true) ?: [];
        output(saveAvatar($pdo, $data));
    }

    output(['error' => 'Метод или действие не поддерживается'], 405);
} catch (PDOException $e) {
    error_log((string)$e);
    output(['error' => str_contains(strtolower($e->getMessage()), 'unique') ? 'Профиль с таким именем уже существует' : 'Ошибка базы данных'], 500);
} catch (Throwable $e) {
    error_log((string)$e);
    output(['error' => 'Не удалось выполнить операцию с профилем'], 500);
}
