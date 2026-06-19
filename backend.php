<?php
// backend.php
// REST-style backend for timer + MySQL-based user auth + notifications
// Configure DB connection here:
$dbHost = 'https://cs128-final.netlify.app';
$dbName = 'study_timer';
$dbUser = 'db_user';
$dbPass = 'db_pass';
$dsn = "mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4";

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'DB connection failed', 'details' => $e->getMessage()]);
    exit;
}

$action = $_GET['action'] ?? null;
$input = json_decode(file_get_contents('php://input'), true) ?? [];

function jsonRes($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function getTimerRow($pdo) {
    // ensure a single row exists (id = 1)
    $stmt = $pdo->prepare("SELECT * FROM timer_state WHERE id = 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        // create default
        $stmt = $pdo->prepare("INSERT INTO timer_state (id, timer_left, is_running, is_current_study, affection_xp, affection_level, started_at, last_updated) VALUES (1, ?, 0, 1, 0, 1, NULL, NOW())");
        $stmt->execute([25 * 60]);
        $stmt = $pdo->prepare("SELECT * FROM timer_state WHERE id = 1");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    return $row;
}

function computeCurrentState($row, $pdo) {
    // compute timerLeft taking into account started_at if running
    $timerLeft = (int)$row['timer_left'];
    $isRunning = (bool)$row['is_running'];
    $startedAt = $row['started_at'];
    if ($isRunning && $startedAt) {
        $elapsed = time() - strtotime($startedAt);
        $timerLeft = max(0, $timerLeft - $elapsed);
    }
    // if timer reached zero while running, automatically switch mode
    if ($isRunning && $timerLeft <= 0) {
        // call switch mode in DB and re-fetch
        switchModeInDb($pdo, $row);
        $row = getTimerRow($pdo);
        $timerLeft = (int)$row['timer_left'];
        $isRunning = (bool)$row['is_running'];
    }
    $row['timerLeft'] = $timerLeft;
    $row['isRunning'] = $isRunning;
    // normalize keys for client
    return [
        'timerLeft' => $timerLeft,
        'isRunning' => (bool)$row['is_running'],
        'isCurrentStudySession' => (bool)$row['is_current_study'],
        'affection_xp' => (int)$row['affection_xp'],
        'affection_level' => (int)$row['affection_level']
    ];
}

function persistTimerState($pdo, $data) {
    $stmt = $pdo->prepare("UPDATE timer_state SET timer_left = ?, is_running = ?, is_current_study = ?, affection_xp = ?, affection_level = ?, started_at = ?, last_updated = NOW() WHERE id = 1");
    $stmt->execute([
        $data['timer_left'],
        $data['is_running'],
        $data['is_current_study'],
        $data['affection_xp'],
        $data['affection_level'],
        $data['started_at']
    ]);
}

function switchModeInDb($pdo, $row) {
    // toggles study <-> break and sets timerLeft accordingly, increments xp by 2 on finishing a study session
    $isStudy = (bool)$row['is_current_study'];
    $affectionXp = (int)$row['affection_xp'];
    $affectionLevel = (int)$row['affection_level'];
    if ($isStudy) {
        $affectionXp += 2;
        $affectionLevel = floor($affectionXp / 10) + 1;
        $isCurrentStudy = 0;
        $timerLeft = 5 * 60;
    } else {
        $isCurrentStudy = 1;
        $timerLeft = 25 * 60;
    }
    $startedAt = date('Y-m-d H:i:s'); // start immediately
    $stmt = $pdo->prepare("UPDATE timer_state SET timer_left = ?, is_running = 1, is_current_study = ?, affection_xp = ?, affection_level = ?, started_at = ?, last_updated = NOW() WHERE id = 1");
    $stmt->execute([$timerLeft, $isCurrentStudy, $affectionXp, $affectionLevel, $startedAt]);
}

// authentication helpers (token-based)
function generateToken($len = 32) {
    return bin2hex(random_bytes($len/2));
}

function getUserFromAuth($pdo) {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? null;
    if (!$auth) return null;
    if (preg_match('/Bearer\s+(.*)$/i', $auth, $matches)) {
        $token = $matches[1];
        $stmt = $pdo->prepare("SELECT u.id, u.username FROM user_sessions s JOIN users u ON s.user_id = u.id WHERE s.token = ? AND s.expires_at > NOW()");
        $stmt->execute([$token]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return $user ?: null;
    }
    return null;
}

// Route actions
switch ($action) {
    case 'getState':
        $row = getTimerRow($pdo);
        $state = computeCurrentState($row, $pdo);
        jsonRes(['ok' => true, 'state' => $state]);
        break;

    case 'startTimer':
        $row = getTimerRow($pdo);
        $isRunning = (bool)$row['is_running'];
        if (!$isRunning) {
            // set started_at = now
            $stmt = $pdo->prepare("UPDATE timer_state SET is_running = 1, started_at = NOW(), last_updated = NOW() WHERE id = 1");
            $stmt->execute();
        }
        $row = getTimerRow($pdo);
        $state = computeCurrentState($row, $pdo);
        jsonRes(['ok' => true, 'state' => $state]);
        break;

    case 'pauseTimer':
        $row = getTimerRow($pdo);
        if ((bool)$row['is_running'] && $row['started_at']) {
            $elapsed = time() - strtotime($row['started_at']);
            $newLeft = max(0, (int)$row['timer_left'] - $elapsed);
            $stmt = $pdo->prepare("UPDATE timer_state SET timer_left = ?, is_running = 0, started_at = NULL, last_updated = NOW() WHERE id = 1");
            $stmt->execute([$newLeft]);
            $row = getTimerRow($pdo);
        }
        $state = computeCurrentState($row, $pdo);
        jsonRes(['ok' => true, 'state' => $state]);
        break;

    case 'resetTimer':
        $stmt = $pdo->prepare("UPDATE timer_state SET timer_left = ?, is_running = 0, is_current_study = 1, affection_xp = 0, affection_level = 1, started_at = NULL, last_updated = NOW() WHERE id = 1");
        $stmt->execute([25 * 60]);
        $row = getTimerRow($pdo);
        $state = computeCurrentState($row, $pdo);
        jsonRes(['ok' => true, 'state' => $state]);
        break;

    case 'toggleSession':
        $row = getTimerRow($pdo);
        switchModeInDb($pdo, $row);
        $row = getTimerRow($pdo);
        $state = computeCurrentState($row, $pdo);
        jsonRes(['ok' => true, 'state' => $state]);
        break;

    case 'poke':
        // requires body with "message"
        $body = $input;
        $message = trim($body['message'] ?? '');
        $user = getUserFromAuth($pdo);
        $userId = $user['id'] ?? null;
        if ($message === '') jsonRes(['ok' => false, 'error' => 'empty message'], 400);
        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, message, created_at) VALUES (?, ?, NOW())");
        $stmt->execute([$userId, $message]);
        jsonRes(['ok' => true]);
        break;

    case 'getNotifications':
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $stmt = $pdo->prepare("SELECT n.id, n.message, n.created_at, u.username FROM notifications n LEFT JOIN users u ON n.user_id = u.id ORDER BY n.created_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        jsonRes(['ok' => true, 'notifications' => $rows]);
        break;

    case 'register':
        $username = trim($input['username'] ?? '');
        $password = $input['password'] ?? '';
        if ($username === '' || $password === '') jsonRes(['ok' => false, 'error' => 'username and password required'], 400);
        // check exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([$username]);
        if ($stmt->fetch()) jsonRes(['ok' => false, 'error' => 'username taken'], 400);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, NOW())");
        $stmt->execute([$username, $hash]);
        jsonRes(['ok' => true, 'message' => 'registered']);
        break;

    case 'login':
        $username = trim($input['username'] ?? '');
        $password = $input['password'] ?? '';
        if ($username === '' || $password === '') jsonRes(['ok' => false, 'error' => 'username and password required'], 400);
        $stmt = $pdo->prepare("SELECT id, password_hash FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            jsonRes(['ok' => false, 'error' => 'invalid credentials'], 401);
        }
        $token = generateToken(32);
        $expires = date('Y-m-d H:i:s', time() + 7*24*3600); // 7 days
        $stmt = $pdo->prepare("INSERT INTO user_sessions (user_id, token, expires_at, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute([$user['id'], $token, $expires]);
        jsonRes(['ok' => true, 'token' => $token, 'expires_at' => $expires, 'user' => ['id' => $user['id'], 'username' => $username]]);
        break;

    case 'logout':
        $user = getUserFromAuth($pdo);
        if (!$user) jsonRes(['ok' => false, 'error' => 'not authenticated'], 401);
        // delete all sessions for that user (or use token-based delete with Authorization header)
        $headers = getallheaders();
        $auth = $headers['Authorization'] ?? $headers['authorization'] ?? null;
        if (preg_match('/Bearer\s+(.*)$/i', $auth, $matches)) {
            $token = $matches[1];
            $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE token = ?");
            $stmt->execute([$token]);
            jsonRes(['ok' => true]);
        }
        jsonRes(['ok' => false, 'error' => 'bad token'], 400);
        break;

    default:
        jsonRes(['ok' => false, 'error' => 'unknown action'], 400);
}
?>
