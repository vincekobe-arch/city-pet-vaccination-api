<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/Auth.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'PUT') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }

try {
    $auth = new Auth();
    $user_data = $auth->authenticate();
    $data = json_decode(file_get_contents('php://input'));

    if (!isset($data->secondary_email) || empty(trim($data->secondary_email))) {
        http_response_code(400); echo json_encode(['error' => 'Secondary email is required']); exit;
    }

    $email = strtolower(trim($data->secondary_email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400); echo json_encode(['error' => 'Invalid email format']); exit;
    }

    $db   = new Database();
    $conn = $db->getConnection();

    // Check it's not already used as primary or secondary
    $check = $conn->prepare("SELECT id FROM users WHERE (email = :e OR secondary_email = :e2) AND id != :uid");
    $check->execute([':e' => $email, ':e2' => $email, ':uid' => $user_data['user_id']]);
    if ($check->rowCount() > 0) {
        http_response_code(400); echo json_encode(['error' => 'This email is already in use']); exit;
    }

    $stmt = $conn->prepare("UPDATE users SET secondary_email = :email, updated_at = CURRENT_TIMESTAMP WHERE id = :uid");
    $stmt->execute([':email' => $email, ':uid' => $user_data['user_id']]);

    echo json_encode(['success' => true, 'message' => 'Backup email saved.']);
} catch (Exception $e) {
    http_response_code(500); echo json_encode(['error' => $e->getMessage()]);
}