<?php
/**
 * Mis sitios - Backend API (PHP + SQLite + Fotos en disco)
 * --------------------------------------------------------
 * Requisitos: PHP 7.4+ o PHP 8.x con extensión PDO_SQLITE (estándar en casi todos los hostings).
 *
 * Instalación:
 * 1. Sube index.html, sw.js, manifest.json y este archivo api.php a la misma carpeta de tu hosting.
 * 2. Al abrir la app por primera vez, api.php creará automáticamente:
 *    - data/mis_sitios.sqlite (base de datos protegida con .htaccess)
 *    - uploads/ (carpeta de fotos protegida con .htaccess)
 * 3. Usuarios creados automáticamente en el primer arranque (cambia sus contraseñas desde el menú de la app):
 *    - Administrador (ve todo): usuario "admin"   | contraseña inicial "admin1234"
 *    - Usuario 2 (solo suyos):  usuario "usuario" | contraseña inicial "usuario1234"
 */

declare(strict_types=1);

// Puedes personalizar las credenciales iniciales antes del primer arranque:
const DEFAULT_ADMIN_USER   = 'admin';
const DEFAULT_ADMIN_NAME   = 'Administrador';
const DEFAULT_ADMIN_PASS   = 'admin1234';

const DEFAULT_USER2_USER   = 'usuario';
const DEFAULT_USER2_NAME   = 'Usuario 2';
const DEFAULT_USER2_PASS   = 'usuario1234';

const SESSION_TTL_SECONDS  = 60 * 60 * 24 * 90; // 90 días
const MAX_PHOTO_BYTES      = 12 * 1024 * 1024;  // 12 MB por foto

define('DATA_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'data');
define('UPLOADS_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'uploads');
define('DB_FILE', DATA_DIR . DIRECTORY_SEPARATOR . 'mis_sitios.sqlite');

$action = isset($_GET['action']) ? trim((string)$_GET['action']) : '';

// Para streaming de fotos no enviamos Content-Type: application/json todavía
if ($action !== 'photo') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

function jsonResponse(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        jsonResponse(['ok' => false, 'error' => 'Cuerpo JSON no válido'], 400);
    }
    return $decoded;
}

function ensureDirectories(): void {
    foreach ([DATA_DIR, UPLOADS_DIR] as $dir) {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                jsonResponse(['ok' => false, 'error' => 'No se pudo crear la carpeta ' . basename($dir) . '. Revisa los permisos del hosting.'], 500);
            }
        }
        $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($ht)) {
            $rules = "# Bloquear acceso directo por HTTP (todo pasa por api.php)\n"
                   . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                   . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
                   . "Options -Indexes\n";
            @file_put_contents($ht, $rules);
        }
    }
}

function getDb(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!extension_loaded('pdo_sqlite')) {
        jsonResponse(['ok' => false, 'error' => 'La extensión PDO_SQLITE no está activada en este servidor PHP.'], 500);
    }
    ensureDirectories();

    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 8000;');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL COLLATE NOCASE,
            display_name TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "user",
            created_at INTEGER NOT NULL
        );

        CREATE TABLE IF NOT EXISTS sessions (
            token TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            created_at INTEGER NOT NULL,
            expires_at INTEGER NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS places (
            id TEXT PRIMARY KEY,
            owner_id INTEGER NOT NULL,
            vehicle_type TEXT NOT NULL DEFAULT "autocaravana",
            data_json TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE INDEX IF NOT EXISTS idx_places_owner ON places(owner_id);
        CREATE INDEX IF NOT EXISTS idx_places_vehicle ON places(vehicle_type);

        CREATE TABLE IF NOT EXISTS place_photos (
            filename TEXT PRIMARY KEY,
            place_id TEXT NOT NULL,
            owner_id INTEGER NOT NULL,
            mime TEXT NOT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL,
            FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
        );

        CREATE INDEX IF NOT EXISTS idx_photos_place ON place_photos(place_id);
    ');

    // Crear usuarios por defecto si la tabla está vacía
    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count === 0) {
        $now = time();
        $stmt = $pdo->prepare('INSERT INTO users (username, display_name, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([
            DEFAULT_ADMIN_USER,
            DEFAULT_ADMIN_NAME,
            password_hash(DEFAULT_ADMIN_PASS, PASSWORD_DEFAULT),
            'admin',
            $now,
        ]);
        $stmt->execute([
            DEFAULT_USER2_USER,
            DEFAULT_USER2_NAME,
            password_hash(DEFAULT_USER2_PASS, PASSWORD_DEFAULT),
            'user',
            $now,
        ]);
    }

    return $pdo;
}

function getBearerToken(): string {
    $auth = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = (string)$_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                $auth = (string)$v;
                break;
            }
        }
    }
    if (preg_match('/^Bearer\s+([a-f0-9]{32,128})$/i', trim($auth), $m)) {
        return $m[1];
    }
    if (!empty($_GET['token']) && preg_match('/^[a-f0-9]{32,128}$/i', (string)$_GET['token'])) {
        return (string)$_GET['token'];
    }
    return '';
}

function requireAuth(PDO $pdo): array {
    $token = getBearerToken();
    if ($token === '') {
        jsonResponse(['ok' => false, 'error' => 'Sesión no iniciada', 'code' => 'UNAUTHORIZED'], 401);
    }
    $stmt = $pdo->prepare('
        SELECT s.token, s.expires_at, u.id, u.username, u.display_name, u.role
        FROM sessions s
        JOIN users u ON u.id = s.user_id
        WHERE s.token = ?
        LIMIT 1
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['expires_at'] < time()) {
        if ($row) {
            $pdo->prepare('DELETE FROM sessions WHERE token = ?')->execute([$token]);
        }
        jsonResponse(['ok' => false, 'error' => 'Sesión caducada. Inicia sesión de nuevo.', 'code' => 'UNAUTHORIZED'], 401);
    }
    return [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
        'displayName' => (string)$row['display_name'],
        'role' => (string)$row['role'],
        'token' => (string)$row['token'],
    ];
}

function sanitizePlaceId(string $raw): string {
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw);
    if ($clean === '' || $clean === null) {
        $clean = 'pl_' . round(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3));
    }
    return substr($clean, 0, 80);
}

function normalizeVehicle(string $raw): string {
    $v = strtolower(trim($raw));
    if (in_array($v, ['coche', 'car', 'auto', 'turismo'], true)) {
        return 'coche';
    }
    if (in_array($v, ['pendiente', 'pendientes', 'pending', 'por_visitar', 'por visitar'], true)) {
        return 'pendiente';
    }
    return 'autocaravana';
}

function extractPhotoFilenameFromRef(string $ref): ?string {
    $s = trim($ref);
    if (preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp|gif|heic|heif)$/i', $s)) {
        return $s;
    }
    if (preg_match('/[?&]file=([a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp|gif|heic|heif))/i', $s, $m)) {
        return $m[1];
    }
    return null;
}

function saveBase64PhotoToDisk(string $dataUrl, string $placeId): ?array {
    $s = preg_replace('/\s+/', '', trim($dataUrl));
    $mime = 'image/jpeg';
    $b64 = '';
    if (preg_match('/^data:(image\/(?:jpeg|jpg|png|webp|gif|heic|heif));base64,([A-Za-z0-9+\/=]+)$/i', $s, $m)) {
        $mime = strtolower($m[1]);
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }
        $b64 = $m[2];
    } else {
        return null;
    }

    $binary = base64_decode($b64, true);
    if ($binary === false || strlen($binary) === 0 || strlen($binary) > MAX_PHOTO_BYTES) {
        return null;
    }

    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
    ];
    $ext = $extMap[$mime] ?? 'jpg';
    $safePrefix = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $placeId), 0, 32) ?: 'img';
    $filename = $safePrefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $targetPath = UPLOADS_DIR . DIRECTORY_SEPARATOR . $filename;

    if (@file_put_contents($targetPath, $binary) === false) {
        return null;
    }

    return ['filename' => $filename, 'mime' => $mime];
}

function deletePhotoFilesForPlace(PDO $pdo, string $placeId): void {
    $stmt = $pdo->prepare('SELECT filename FROM place_photos WHERE place_id = ?');
    $stmt->execute([$placeId]);
    $files = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($files as $fn) {
        $path = UPLOADS_DIR . DIRECTORY_SEPARATOR . basename((string)$fn);
        if (is_file($path)) {
            @unlink($path);
        }
    }
    $pdo->prepare('DELETE FROM place_photos WHERE place_id = ?')->execute([$placeId]);
}

function savePlaceRecord(PDO $pdo, array $user, array $placeInput): array {
    $id = sanitizePlaceId((string)($placeInput['id'] ?? ''));
    $name = trim((string)($placeInput['name'] ?? ''));
    if ($name === '') {
        throw new RuntimeException('El nombre del lugar es obligatorio', 400);
    }
    if (!isset($placeInput['lat'], $placeInput['lng']) || !is_numeric($placeInput['lat']) || !is_numeric($placeInput['lng'])) {
        throw new RuntimeException('Coordenadas no válidas', 400);
    }

    $stmtEx = $pdo->prepare('SELECT owner_id, created_at FROM places WHERE id = ? LIMIT 1');
    $stmtEx->execute([$id]);
    $existing = $stmtEx->fetch();

    if ($existing) {
        $ownerId = (int)$existing['owner_id'];
        if ($user['role'] !== 'admin' && $ownerId !== $user['id']) {
            throw new RuntimeException('No tienes permiso para modificar este lugar', 403);
        }
    } else {
        $ownerId = $user['id'];
    }

    // Obtener fotos actuales en BD para este lugar
    $stmtCurPh = $pdo->prepare('SELECT filename, mime FROM place_photos WHERE place_id = ?');
    $stmtCurPh->execute([$id]);
    $existingPhotosMap = [];
    foreach ($stmtCurPh->fetchAll() as $r) {
        $existingPhotosMap[(string)$r['filename']] = (string)$r['mime'];
    }

    $incomingPhotos = isset($placeInput['photos']) && is_array($placeInput['photos']) ? $placeInput['photos'] : [];
    $keptPhotos = []; // [['filename'=>..., 'mime'=>...], ...]
    $keptNames = [];

    foreach ($incomingPhotos as $item) {
        if (!is_string($item) || trim($item) === '') {
            continue;
        }
        $existingFn = extractPhotoFilenameFromRef($item);
        if ($existingFn !== null && isset($existingPhotosMap[$existingFn])) {
            if (!isset($keptNames[$existingFn])) {
                $keptPhotos[] = ['filename' => $existingFn, 'mime' => $existingPhotosMap[$existingFn]];
                $keptNames[$existingFn] = true;
            }
            continue;
        }
        // Nueva foto en base64
        $saved = saveBase64PhotoToDisk($item, $id);
        if ($saved !== null) {
            $keptPhotos[] = $saved;
            $keptNames[$saved['filename']] = true;
        }
    }

    // Eliminar de disco las fotos que ya no están en el lugar
    foreach (array_keys($existingPhotosMap) as $oldFn) {
        if (!isset($keptNames[$oldFn])) {
            $oldPath = UPLOADS_DIR . DIRECTORY_SEPARATOR . basename($oldFn);
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
    }

    $vehicleType = normalizeVehicle((string)($placeInput['vehicleType'] ?? 'autocaravana'));
    $nowMs = (int)round(microtime(true) * 1000);
    $createdAt = isset($placeInput['createdAt']) && is_numeric($placeInput['createdAt'])
        ? (int)$placeInput['createdAt']
        : ($existing ? (int)$existing['created_at'] : $nowMs);

    // Guardar data_json ligero (solo nombres de archivo en photos, nunca base64)
    $cleanPlace = $placeInput;
    $cleanPlace['id'] = $id;
    $cleanPlace['name'] = $name;
    $cleanPlace['lat'] = (float)$placeInput['lat'];
    $cleanPlace['lng'] = (float)$placeInput['lng'];
    $cleanPlace['vehicleType'] = $vehicleType;
    $cleanPlace['createdAt'] = $createdAt;
    $cleanPlace['updatedAt'] = $nowMs;
    $cleanPlace['photos'] = array_map(static function ($ph) {
        return 'api.php?action=photo&file=' . $ph['filename'];
    }, $keptPhotos);
    unset($cleanPlace['ownerId'], $cleanPlace['ownerName'], $cleanPlace['ownerUsername']);

    $json = json_encode($cleanPlace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $stmtUpsert = $pdo->prepare('
        INSERT INTO places (id, owner_id, vehicle_type, data_json, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET
            vehicle_type = excluded.vehicle_type,
            data_json = excluded.data_json,
            updated_at = excluded.updated_at
    ');
    $stmtUpsert->execute([$id, $ownerId, $vehicleType, $json, $createdAt, $nowMs]);

    // Actualizar tabla place_photos
    $pdo->prepare('DELETE FROM place_photos WHERE place_id = ?')->execute([$id]);
    if (!empty($keptPhotos)) {
        $stmtPh = $pdo->prepare('INSERT INTO place_photos (filename, place_id, owner_id, mime, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($keptPhotos as $idx => $ph) {
            $stmtPh->execute([$ph['filename'], $id, $ownerId, $ph['mime'], $idx, $nowMs]);
        }
    }

    // Obtener nombre del propietario para la respuesta
    $uStmt = $pdo->prepare('SELECT username, display_name FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$ownerId]);
    $uRow = $uStmt->fetch();

    $cleanPlace['ownerId'] = $ownerId;
    $cleanPlace['ownerUsername'] = $uRow ? (string)$uRow['username'] : $user['username'];
    $cleanPlace['ownerName'] = $uRow ? (string)$uRow['display_name'] : $user['displayName'];

    return $cleanPlace;
}

try {
    switch ($action) {
        case 'ping': {
            $pdo = getDb();
            jsonResponse([
                'ok' => true,
                'server' => 'mis-sitios-php-sqlite',
                'php' => PHP_VERSION,
            ]);
        }

        case 'login': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $body = readJsonBody();
            $username = trim((string)($body['username'] ?? ''));
            $password = (string)($body['password'] ?? '');
            if ($username === '' || $password === '') {
                jsonResponse(['ok' => false, 'error' => 'Introduce usuario y contraseña'], 400);
            }
            $stmt = $pdo->prepare('SELECT id, username, display_name, password_hash, role FROM users WHERE username = ? LIMIT 1');
            $stmt->execute([$username]);
            $u = $stmt->fetch();
            if (!$u || !password_verify($password, (string)$u['password_hash'])) {
                usleep(250000);
                jsonResponse(['ok' => false, 'error' => 'Usuario o contraseña incorrectos'], 401);
            }

            // Limpiar sesiones caducadas
            $pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);

            $token = bin2hex(random_bytes(32));
            $now = time();
            $expires = $now + SESSION_TTL_SECONDS;
            $pdo->prepare('INSERT INTO sessions (token, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
                ->execute([$token, (int)$u['id'], $now, $expires]);

            jsonResponse([
                'ok' => true,
                'token' => $token,
                'user' => [
                    'id' => (int)$u['id'],
                    'username' => (string)$u['username'],
                    'displayName' => (string)$u['display_name'],
                    'role' => (string)$u['role'],
                ],
            ]);
        }

        case 'me': {
            $pdo = getDb();
            $user = requireAuth($pdo);
            jsonResponse([
                'ok' => true,
                'user' => [
                    'id' => $user['id'],
                    'username' => $user['username'],
                    'displayName' => $user['displayName'],
                    'role' => $user['role'],
                ],
            ]);
        }

        case 'logout': {
            $pdo = getDb();
            $token = getBearerToken();
            if ($token !== '') {
                $pdo->prepare('DELETE FROM sessions WHERE token = ?')->execute([$token]);
            }
            jsonResponse(['ok' => true]);
        }

        case 'users': {
            $pdo = getDb();
            $user = requireAuth($pdo);
            if ($user['role'] !== 'admin') {
                jsonResponse(['ok' => false, 'error' => 'Solo el administrador puede consultar usuarios'], 403);
            }
            $rows = $pdo->query('
                SELECT u.id, u.username, u.display_name, u.role, COUNT(p.id) AS places_count
                FROM users u
                LEFT JOIN places p ON p.owner_id = u.id
                GROUP BY u.id
                ORDER BY u.id ASC
            ')->fetchAll();
            $list = array_map(static function ($r) {
                return [
                    'id' => (int)$r['id'],
                    'username' => (string)$r['username'],
                    'displayName' => (string)$r['display_name'],
                    'role' => (string)$r['role'],
                    'placesCount' => (int)$r['places_count'],
                ];
            }, $rows);
            jsonResponse(['ok' => true, 'users' => $list]);
        }

        case 'change_password': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $user = requireAuth($pdo);
            $body = readJsonBody();
            $newPassword = (string)($body['newPassword'] ?? '');
            $currentPassword = (string)($body['currentPassword'] ?? '');
            $targetUserId = isset($body['targetUserId']) && is_numeric($body['targetUserId'])
                ? (int)$body['targetUserId']
                : $user['id'];

            if (strlen($newPassword) < 6) {
                jsonResponse(['ok' => false, 'error' => 'La nueva contraseña debe tener al menos 6 caracteres'], 400);
            }

            if ($targetUserId !== $user['id']) {
                if ($user['role'] !== 'admin') {
                    jsonResponse(['ok' => false, 'error' => 'No tienes permiso para cambiar la contraseña de otro usuario'], 403);
                }
            } else {
                $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([$user['id']]);
                $hash = (string)$stmt->fetchColumn();
                if (!password_verify($currentPassword, $hash)) {
                    jsonResponse(['ok' => false, 'error' => 'La contraseña actual no es correcta'], 400);
                }
            }

            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$newHash, $targetUserId]);
            jsonResponse(['ok' => true]);
        }

        case 'places': {
            $pdo = getDb();
            $user = requireAuth($pdo);
            if ($user['role'] === 'admin') {
                $stmt = $pdo->query('
                    SELECT p.id, p.owner_id, p.data_json, p.created_at, p.updated_at,
                           u.username AS owner_username, u.display_name AS owner_name
                    FROM places p
                    JOIN users u ON u.id = p.owner_id
                    ORDER BY p.created_at DESC
                ');
                $rows = $stmt->fetchAll();
            } else {
                $stmt = $pdo->prepare('
                    SELECT p.id, p.owner_id, p.data_json, p.created_at, p.updated_at,
                           u.username AS owner_username, u.display_name AS owner_name
                    FROM places p
                    JOIN users u ON u.id = p.owner_id
                    WHERE p.owner_id = ?
                    ORDER BY p.created_at DESC
                ');
                $stmt->execute([$user['id']]);
                $rows = $stmt->fetchAll();
            }

            $places = [];
            foreach ($rows as $row) {
                $data = json_decode((string)$row['data_json'], true);
                if (!is_array($data)) {
                    continue;
                }
                $data['id'] = (string)$row['id'];
                $data['ownerId'] = (int)$row['owner_id'];
                $data['ownerUsername'] = (string)$row['owner_username'];
                $data['ownerName'] = (string)$row['owner_name'];
                $places[] = $data;
            }
            jsonResponse(['ok' => true, 'places' => $places]);
        }

        case 'save_place': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $user = requireAuth($pdo);
            $body = readJsonBody();
            $placeInput = isset($body['place']) && is_array($body['place']) ? $body['place'] : $body;

            $pdo->beginTransaction();
            try {
                $saved = savePlaceRecord($pdo, $user, $placeInput);
                $pdo->commit();
                jsonResponse(['ok' => true, 'place' => $saved]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $code = ($e->getCode() >= 400 && $e->getCode() < 600) ? (int)$e->getCode() : 500;
                jsonResponse(['ok' => false, 'error' => $e->getMessage()], $code);
            }
        }

        case 'bulk_import': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $user = requireAuth($pdo);
            $body = readJsonBody();
            $items = isset($body['places']) && is_array($body['places']) ? $body['places'] : [];
            $replaceAll = !empty($body['replaceAll']);
            $targetVehicle = isset($body['targetVehicle']) && $body['targetVehicle'] !== '' && $body['targetVehicle'] !== null
                ? normalizeVehicle((string)$body['targetVehicle'])
                : null;

            $pdo->beginTransaction();
            try {
                if ($replaceAll) {
                    if ($targetVehicle !== null) {
                        if ($user['role'] === 'admin') {
                            $stIds = $pdo->prepare('SELECT id FROM places WHERE vehicle_type = ? AND owner_id = ?');
                            $stIds->execute([$targetVehicle, $user['id']]);
                        } else {
                            $stIds = $pdo->prepare('SELECT id FROM places WHERE vehicle_type = ? AND owner_id = ?');
                            $stIds->execute([$targetVehicle, $user['id']]);
                        }
                        foreach ($stIds->fetchAll(PDO::FETCH_COLUMN) as $delId) {
                            deletePhotoFilesForPlace($pdo, (string)$delId);
                            $pdo->prepare('DELETE FROM places WHERE id = ?')->execute([(string)$delId]);
                        }
                    } else {
                        $stIds = $pdo->prepare('SELECT id FROM places WHERE owner_id = ?');
                        $stIds->execute([$user['id']]);
                        foreach ($stIds->fetchAll(PDO::FETCH_COLUMN) as $delId) {
                            deletePhotoFilesForPlace($pdo, (string)$delId);
                            $pdo->prepare('DELETE FROM places WHERE id = ?')->execute([(string)$delId]);
                        }
                    }
                }

                $savedPlaces = [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    if ($targetVehicle !== null) {
                        $item['vehicleType'] = $targetVehicle;
                    }
                    $savedPlaces[] = savePlaceRecord($pdo, $user, $item);
                }
                $pdo->commit();
                jsonResponse(['ok' => true, 'saved' => count($savedPlaces), 'places' => $savedPlaces]);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $code = ($e->getCode() >= 400 && $e->getCode() < 600) ? (int)$e->getCode() : 500;
                jsonResponse(['ok' => false, 'error' => $e->getMessage()], $code);
            }
        }

        case 'delete_place': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $user = requireAuth($pdo);
            $body = readJsonBody();
            $id = sanitizePlaceId((string)($body['id'] ?? ''));

            $stmt = $pdo->prepare('SELECT owner_id FROM places WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) {
                jsonResponse(['ok' => true, 'deleted' => false]);
            }
            if ($user['role'] !== 'admin' && (int)$row['owner_id'] !== $user['id']) {
                jsonResponse(['ok' => false, 'error' => 'No tienes permiso para borrar este lugar'], 403);
            }

            $pdo->beginTransaction();
            deletePhotoFilesForPlace($pdo, $id);
            $pdo->prepare('DELETE FROM places WHERE id = ?')->execute([$id]);
            $pdo->commit();

            jsonResponse(['ok' => true, 'deleted' => true]);
        }

        case 'clear_vehicle': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $pdo = getDb();
            $user = requireAuth($pdo);
            $body = readJsonBody();
            $target = (string)($body['vehicleType'] ?? 'all');

            $pdo->beginTransaction();
            if ($target === 'all') {
                if ($user['role'] === 'admin') {
                    $ids = $pdo->query('SELECT id FROM places')->fetchAll(PDO::FETCH_COLUMN);
                } else {
                    $st = $pdo->prepare('SELECT id FROM places WHERE owner_id = ?');
                    $st->execute([$user['id']]);
                    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
                }
            } else {
                $vt = normalizeVehicle($target);
                if ($user['role'] === 'admin') {
                    $st = $pdo->prepare('SELECT id FROM places WHERE vehicle_type = ?');
                    $st->execute([$vt]);
                } else {
                    $st = $pdo->prepare('SELECT id FROM places WHERE vehicle_type = ? AND owner_id = ?');
                    $st->execute([$vt, $user['id']]);
                }
                $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            }

            foreach ($ids as $delId) {
                deletePhotoFilesForPlace($pdo, (string)$delId);
                $pdo->prepare('DELETE FROM places WHERE id = ?')->execute([(string)$delId]);
            }
            $pdo->commit();

            jsonResponse(['ok' => true, 'deletedCount' => count($ids)]);
        }

        case 'photo': {
            $pdo = getDb();
            $user = requireAuth($pdo);
            $file = isset($_GET['file']) ? basename((string)$_GET['file']) : '';
            if (!preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp|gif|heic|heif)$/i', $file)) {
                http_response_code(400);
                exit;
            }
            $stmt = $pdo->prepare('SELECT owner_id, mime FROM place_photos WHERE filename = ? LIMIT 1');
            $stmt->execute([$file]);
            $row = $stmt->fetch();
            if (!$row) {
                http_response_code(404);
                exit;
            }
            if ($user['role'] !== 'admin' && (int)$row['owner_id'] !== $user['id']) {
                http_response_code(403);
                exit;
            }
            $path = UPLOADS_DIR . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                http_response_code(404);
                exit;
            }
            $etag = '"' . md5_file($path) . '"';
            if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
                http_response_code(304);
                exit;
            }
            header('Content-Type: ' . (string)$row['mime']);
            header('Content-Length: ' . (string)filesize($path));
            header('ETag: ' . $etag);
            header('Cache-Control: private, max-age=31536000, immutable');
            readfile($path);
            exit;
        }

        default:
            jsonResponse(['ok' => false, 'error' => 'Acción no reconocida'], 400);
    }
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'Error interno: ' . $e->getMessage()], 500);
}
