<?php
// routes/walkin_log.php
// Walk-in Logs: records community members who visit the City Vet office (admins) or a private clinic in person.
//
//   GET    /walk-in-logs?date=YYYY-MM-DD&search=&reason=   list the logs of one day (default: today)
//   GET    /walk-in-logs/export?from=YYYY-MM-DD&to=YYYY-MM-DD   all logs of this logbook for CSV export (dates optional)
//   POST   /walk-in-logs                                   add a log
//   PUT    /walk-in-logs/{id}                              edit a log
//   DELETE /walk-in-logs/{id}                              delete a log
//
// Admins share one logbook (City Vet Muntinlupa). Each private clinic has its own logbook.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/Auth.php';
require_once __DIR__ . '/../helpers/system_log.php';

header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Exception $e) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Server is busy, please try again.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
// $uri comes from index.php (base path already removed)
$path = isset($uri) ? $uri : parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim($path, '/');

$auth = new Auth($pdo);
$user = $auth->authenticate();
$role = $user['role'] ?? '';
$userId = $user['user_id'] ?? null;

if (!in_array($role, ['barangay_official', 'private_clinic'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied']);
    exit;
}

// Whose logbook this user works with
$ownerType = $role === 'private_clinic' ? 'clinic' : 'city_vet';
$clinicId = $role === 'private_clinic' ? (int) $userId : null;

const WALKIN_REASONS = [
    'vaccination', 'deworming', 'sterilization', 'microchip', 'consultation',
    'pet_registration', 'vet_card', 'animal_bite', 'report_follow_up', 'inquiry', 'other',
];

function walkin_scope_sql($ownerType) {
    return $ownerType === 'clinic'
        ? "w.owner_type = 'clinic' AND w.clinic_user_id = :clinic_id"
        : "w.owner_type = 'city_vet'";
}

function walkin_bind_scope($stmt, $ownerType, $clinicId) {
    if ($ownerType === 'clinic') $stmt->bindValue(':clinic_id', $clinicId, PDO::PARAM_INT);
}

function walkin_body() {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

// Validate and clean the form fields; returns [fields, error]
function walkin_clean(array $d, $ownerType = "") {
    $name = trim((string) ($d['visitor_name'] ?? ''));
    $phone = preg_replace('/\D/', '', (string) ($d['contact_number'] ?? ''));
    $reason = (string) ($d['reason'] ?? '');
    $details = trim((string) ($d['reason_details'] ?? ''));
    $date = (string) ($d['visit_date'] ?? date('Y-m-d'));
    $time = (string) ($d['visit_time'] ?? date('H:i'));

    if ($name === '' || mb_strlen($name) > 150) return [null, 'Please enter the visitor\'s name (up to 150 characters).'];
    if (!preg_match("/^[\p{L} .,'-]+$/u", $name)) return [null, 'The name can only contain letters, spaces, periods, commas, hyphens and apostrophes.'];
    if ($phone !== '') {
        if (strlen($phone) === 11 && $phone[0] === '0') $phone = substr($phone, 1);
        if (strlen($phone) === 12 && substr($phone, 0, 2) === '63') $phone = substr($phone, 2);
        if (!preg_match('/^9\d{9}$/', $phone)) return [null, 'Please enter a valid mobile number (e.g. 912 345 6789).'];
    }
    if (!in_array($reason, WALKIN_REASONS, true)) return [null, 'Please choose the reason for the visit.'];
    // Deworming is not a walk-in reason for the City Vet office (admins)
    if ($reason === 'deworming' && $ownerType === 'city_vet') return [null, 'Deworming is not available as a reason for the City Vet office.'];
    if ($reason === 'other' && $details === '') return [null, 'Please describe the reason for the visit.'];
    if (mb_strlen($details) > 255) return [null, 'The details can be up to 255 characters only.'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return [null, 'Please enter a valid date.'];
    if (!preg_match('/^\d{2}:\d{2}$/', $time)) return [null, 'Please enter a valid time.'];
    // A time typed in by staff must be within office hours (8:00 AM to 5:00 PM)
    if (isset($d['visit_time']) && ($time < '08:00' || $time > '17:00')) return [null, 'The time of the visit must be between 8:00 AM and 5:00 PM.'];
    $visitedAt = $date . ' ' . $time . ':00';
    if (strtotime($visitedAt) > time() + 60) return [null, 'The visit date and time cannot be in the future.'];

    return [[
        'visitor_name' => preg_replace('/\s+/', ' ', $name),
        'contact_number' => $phone !== '' ? $phone : null,
        'reason' => $reason,
        'reason_details' => $details !== '' ? $details : null,
        'visited_at' => $visitedAt,
    ], null];
}

function walkin_fetch($pdo, $id, $ownerType, $clinicId) {
    $stmt = $pdo->prepare("SELECT w.*, CONCAT(u.first_name, ' ', u.last_name) AS recorded_by_name
                           FROM walk_in_logs w LEFT JOIN users u ON u.id = w.recorded_by
                           WHERE w.id = :id AND " . walkin_scope_sql($ownerType));
    $stmt->bindValue(':id', (int) $id, PDO::PARAM_INT);
    walkin_bind_scope($stmt, $ownerType, $clinicId);
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

try {
    // ---------------- LIST ----------------
    if ($method === 'GET' && $path === '/walk-in-logs') {
        $date = $_GET['date'] ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

        $sql = "SELECT w.*, CONCAT(u.first_name, ' ', u.last_name) AS recorded_by_name
                FROM walk_in_logs w
                LEFT JOIN users u ON u.id = w.recorded_by
                WHERE " . walkin_scope_sql($ownerType) . "
                  AND w.visited_at >= :day_start AND w.visited_at < :day_end";
        $search = trim($_GET['search'] ?? '');
        $reason = $_GET['reason'] ?? '';
        $digits = preg_replace('/\D/', '', $search);
        $digits = preg_replace('/^(63|0)/', '', $digits);
        if ($search !== '') {
            $sql .= " AND (w.visitor_name LIKE :search OR w.reason_details LIKE :search3"
                  . ($digits !== '' ? " OR w.contact_number LIKE :search2" : '') . ")";
        }
        if (in_array($reason, WALKIN_REASONS, true)) $sql .= " AND w.reason = :reason";
        $sql .= " ORDER BY w.visited_at DESC, w.id DESC";

        $stmt = $pdo->prepare($sql);
        walkin_bind_scope($stmt, $ownerType, $clinicId);
        $stmt->bindValue(':day_start', $date . ' 00:00:00');
        $stmt->bindValue(':day_end', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00');
        if ($search !== '') {
            $like = '%' . $search . '%';
            $stmt->bindValue(':search', $like);
            if ($digits !== '') $stmt->bindValue(':search2', '%' . $digits . '%');
            $stmt->bindValue(':search3', $like);
        }
        if (in_array($reason, WALKIN_REASONS, true)) $stmt->bindValue(':reason', $reason);
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'date' => $date, 'today' => date('Y-m-d'), 'logs' => $logs, 'count' => count($logs)]);
        exit;
    }

    // ---------------- EXPORT (all days) ----------------
    if ($method === 'GET' && $path === '/walk-in-logs/export') {
        $sql = "SELECT w.*, CONCAT(u.first_name, ' ', u.last_name) AS recorded_by_name
                FROM walk_in_logs w
                LEFT JOIN users u ON u.id = w.recorded_by
                WHERE " . walkin_scope_sql($ownerType);
        $from = $_GET['from'] ?? '';
        $to = $_GET['to'] ?? '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $sql .= " AND w.visited_at >= :from";
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $sql .= " AND w.visited_at < :to";
        $sql .= " ORDER BY w.visited_at DESC, w.id DESC LIMIT 20000";

        $stmt = $pdo->prepare($sql);
        walkin_bind_scope($stmt, $ownerType, $clinicId);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $stmt->bindValue(':from', $from . ' 00:00:00');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $stmt->bindValue(':to', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00');
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'today' => date('Y-m-d'), 'logs' => $logs, 'count' => count($logs)]);
        exit;
    }

    // ---------------- CREATE ----------------
    if ($method === 'POST' && $path === '/walk-in-logs') {
        [$f, $err] = walkin_clean(walkin_body(), $ownerType);
        if ($err) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $err]);
            exit;
        }
        $stmt = $pdo->prepare("INSERT INTO walk_in_logs
            (owner_type, clinic_user_id, recorded_by, visitor_name, contact_number, reason, reason_details, visited_at)
            VALUES (:owner_type, :clinic_id, :recorded_by, :name, :phone, :reason, :details, :visited_at)");
        $stmt->bindValue(':owner_type', $ownerType);
        $stmt->bindValue(':clinic_id', $clinicId, $clinicId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':recorded_by', (int) $userId, PDO::PARAM_INT);
        $stmt->bindValue(':name', $f['visitor_name']);
        $stmt->bindValue(':phone', $f['contact_number']);
        $stmt->bindValue(':reason', $f['reason']);
        $stmt->bindValue(':details', $f['reason_details']);
        $stmt->bindValue(':visited_at', $f['visited_at']);
        $stmt->execute();

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => 'Walk-in logged.',
            'log' => walkin_fetch($pdo, $pdo->lastInsertId(), $ownerType, $clinicId),
        ]);
        exit;
    }

    // ---------------- UPDATE ----------------
    if ($method === 'PUT' && preg_match('#^/walk-in-logs/(\d+)$#', $path, $m)) {
        $old = walkin_fetch($pdo, $m[1], $ownerType, $clinicId);
        if (!$old) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Log not found']);
            exit;
        }
        [$f, $err] = walkin_clean(walkin_body(), $ownerType);
        if ($err) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => $err]);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE walk_in_logs
            SET visitor_name = :name, contact_number = :phone, reason = :reason,
                reason_details = :details, visited_at = :visited_at, updated_at = CURRENT_TIMESTAMP
            WHERE id = :id");
        $stmt->bindValue(':name', $f['visitor_name']);
        $stmt->bindValue(':phone', $f['contact_number']);
        $stmt->bindValue(':reason', $f['reason']);
        $stmt->bindValue(':details', $f['reason_details']);
        $stmt->bindValue(':visited_at', $f['visited_at']);
        $stmt->bindValue(':id', (int) $m[1], PDO::PARAM_INT);
        $stmt->execute();

        $changed = [];
        if ($old['visitor_name'] !== $f['visitor_name']) $changed[] = 'name';
        if ((string) $old['contact_number'] !== (string) $f['contact_number']) $changed[] = 'contact number';
        if ($old['reason'] !== $f['reason'] || (string) $old['reason_details'] !== (string) $f['reason_details']) $changed[] = 'reason';
        if (substr($old['visited_at'], 0, 16) !== substr($f['visited_at'], 0, 16)) $changed[] = 'visit time';
        log_system($pdo, $userId, 'walk_in_updated', 'Edited Walk-in Log', $f['visitor_name'],
            $changed ? 'Changed ' . implode(', ', $changed) : 'No changes');

        echo json_encode([
            'success' => true,
            'message' => 'Walk-in log updated.',
            'log' => walkin_fetch($pdo, $m[1], $ownerType, $clinicId),
        ]);
        exit;
    }

    // ---------------- DELETE ----------------
    if ($method === 'DELETE' && preg_match('#^/walk-in-logs/(\d+)$#', $path, $m)) {
        $log = walkin_fetch($pdo, $m[1], $ownerType, $clinicId);
        if (!$log) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Log not found']);
            exit;
        }
        $stmt = $pdo->prepare("DELETE FROM walk_in_logs WHERE id = :id");
        $stmt->bindValue(':id', (int) $m[1], PDO::PARAM_INT);
        $stmt->execute();
        log_system($pdo, $userId, 'walk_in_deleted', 'Deleted Walk-in Log', $log['visitor_name'],
            'Visit on ' . date('M j, Y g:i A', strtotime($log['visited_at'])));
        echo json_encode(['success' => true, 'message' => 'Walk-in log of ' . $log['visitor_name'] . ' deleted.']);
        exit;
    }

    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Route not found']);
} catch (PDOException $e) {
    error_log('walk-in logs: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error. Please try again.']);
}