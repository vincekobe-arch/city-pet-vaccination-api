<?php
// routes/lost_pet.php
// Lost & Found: community members post their lost pets so others can help find them.
//
//   GET    /lost-pets?status=lost|found|all     list posts (any logged-in user)
//   POST   /lost-pets/create                    post a lost pet (multipart, optional "photo")
//                                               admins post for a walk-in owner and send "owner_name"
//   PUT    /lost-pets/{id}/found                mark as found (poster or admin)
//   PUT    /lost-pets/{id}/lost                 mark as still lost again (poster or admin)
//   DELETE /lost-pets/{id}                      remove a post (poster or admin)

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/Auth.php';
if (file_exists(__DIR__ . '/../helpers/system_log.php')) require_once __DIR__ . '/../helpers/system_log.php';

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
$userId = (int) ($user['user_id'] ?? 0);
$isAdmin = in_array($role, ['super_admin', 'barangay_official'], true);

function lost_log($pdo, $userId, $type, $action, $item, $details = null) {
    if (function_exists('log_system')) log_system($pdo, $userId, $type, $action, $item, $details);
}

function lost_fail($code, $message) {
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function lost_select_sql() {
    return "SELECT lp.*, b.name AS barangay_name,
                   u.role AS poster_role,
                   CASE WHEN u.role IN ('super_admin', 'barangay_official') THEN 'City Vet Muntinlupa'
                        WHEN u.role = 'private_clinic' THEN COALESCE(pc.clinic_name, 'Private Clinic')
                        ELSE TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', LEFT(COALESCE(u.last_name, ''), 1), IF(COALESCE(u.last_name, '') = '', '', '.'))) END AS posted_by,
                   COALESCE(NULLIF(lp.owner_name, ''),
                            CASE WHEN u.role = 'private_clinic' THEN COALESCE(pc.clinic_name, 'Private Clinic')
                                 ELSE TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) END) AS owner_full_name,
                   u.email AS poster_email
            FROM lost_pets lp
            LEFT JOIN barangays b ON b.id = lp.barangay_id
            LEFT JOIN users u ON u.id = lp.user_id
            LEFT JOIN private_clinics pc ON pc.user_id = u.id";
}

function lost_fetch($pdo, $id) {
    $stmt = $pdo->prepare(lost_select_sql() . " WHERE lp.id = :id");
    $stmt->execute([':id' => (int) $id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function lost_shape($row, $userId, $isAdmin = false) {
    $row['is_mine'] = (int) $row['user_id'] === $userId;
    $row['added_by_office'] = in_array($row['poster_role'], ['super_admin', 'barangay_official'], true);
    // Once the pet is found, the number is no longer shown to other people (admins still see it)
    if ($row['status'] === 'found' && !$row['is_mine'] && !$isAdmin) $row['contact_number'] = null;
    // Full owner name and e-mail are for admins only
    if (!$isAdmin) unset($row['owner_full_name'], $row['poster_email'], $row['owner_name']);
    unset($row['terms_accepted_at'], $row['poster_role']);
    return $row;
}

try {
    // ---------------- LIST ----------------
    if ($method === 'GET' && $path === '/lost-pets') {
        $status = $_GET['status'] ?? 'all';
        $sql = lost_select_sql();
        $params = [];
        if (in_array($status, ['lost', 'found'], true)) {
            $sql .= " WHERE lp.status = :status";
            $params[':status'] = $status;
        }
        $sql .= " ORDER BY lp.status = 'found', lp.created_at DESC LIMIT 300";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(function ($r) use ($userId, $isAdmin) { return lost_shape($r, $userId, $isAdmin); }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        echo json_encode(['success' => true, 'lost_pets' => $rows]);
        exit;
    }

    // ---------------- CREATE ----------------
    if ($method === 'POST' && $path === '/lost-pets/create') {
        if (!in_array($role, ['pet_owner', 'private_clinic', 'super_admin', 'barangay_official'], true)) lost_fail(403, 'You cannot post lost pets.');
        $ownerName = $isAdmin ? trim(preg_replace('/\s+/', ' ', $_POST['owner_name'] ?? '')) : '';
        if ($isAdmin && ($ownerName === '' || mb_strlen($ownerName) > 150)) lost_fail(422, "Please enter the owner's name (up to 150 characters).");

        if ($role === 'pet_owner') {
            $v = $pdo->prepare("SELECT verification_status FROM pet_owners WHERE user_id = :id LIMIT 1");
            $v->execute([':id' => $userId]);
            if ($v->fetchColumn() !== 'fully_verified') lost_fail(403, 'Please verify your account before posting.');
        }

        $species = $_POST['species'] ?? '';
        $speciesOther = trim(preg_replace('/\s+/', ' ', $_POST['species_other'] ?? ''));
        $name    = trim($_POST['pet_name'] ?? '');
        $breed   = trim($_POST['breed'] ?? '');
        $color   = trim($_POST['color'] ?? '');
        $phone   = preg_replace('/\D/', '', $_POST['contact_number'] ?? '');
        $desc    = trim($_POST['description'] ?? '');
        $date    = $_POST['last_seen_date'] ?? date('Y-m-d');
        $address = trim($_POST['last_seen_address'] ?? '');
        $brgy    = isset($_POST['barangay_id']) && $_POST['barangay_id'] !== '' ? (int) $_POST['barangay_id'] : null;
        $lat     = isset($_POST['latitude']) && $_POST['latitude'] !== '' ? (float) $_POST['latitude'] : null;
        $lng     = isset($_POST['longitude']) && $_POST['longitude'] !== '' ? (float) $_POST['longitude'] : null;

        if (!in_array($species, ['dog', 'cat', 'other'], true)) lost_fail(422, 'Please choose the type of pet.');
        if ($species === 'other' && ($speciesOther === '' || mb_strlen($speciesOther) > 50)) lost_fail(422, 'Please specify what kind of pet it is (up to 50 characters).');
        if ($species !== 'other') $speciesOther = '';
        if (in_array(strtolower($breed), ['other'], true)) lost_fail(422, 'Please specify the breed.');
        if ($name === '' || mb_strlen($name) > 100) lost_fail(422, "Please enter the pet's name (up to 100 characters).");
        if (mb_strlen($breed) > 100) lost_fail(422, 'The breed can be up to 100 characters only.');
        if ($color === '' || mb_strlen($color) > 100) lost_fail(422, "Please enter the pet's color (up to 100 characters).");
        if (!preg_match('/^09\d{9}$/', $phone)) lost_fail(422, 'Contact number must be 11 digits starting with 09.');
        if ($desc === '') lost_fail(422, 'Please add a short description of your pet.');
        if (mb_strlen($desc) > 1000) lost_fail(422, 'The description can be up to 1000 characters only.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) lost_fail(422, 'Please enter a valid last seen date.');
        if ($date > date('Y-m-d')) lost_fail(422, 'The last seen date cannot be in the future.');
        if ($lat === null || $lng === null) lost_fail(422, 'Please pin where your pet was last seen.');
        if (!$brgy) lost_fail(422, "The barangay of the pin wasn't found. Please move the pin a little.");
        if ($address === '') lost_fail(422, 'Please enter where your pet was last seen.');
        if (($_POST['terms_accepted'] ?? '') !== '1') lost_fail(422, 'Please agree that your contact number will be posted publicly.');

        // Optional photo (one)
        $photo = null;
        if (!empty($_FILES['photo']['tmp_name']) && ($_FILES['photo']['error'] ?? 1) === UPLOAD_ERR_OK) {
            if ($_FILES['photo']['size'] > 5 * 1024 * 1024) lost_fail(422, 'The photo must be 5 MB or smaller.');
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || @getimagesize($_FILES['photo']['tmp_name']) === false) {
                lost_fail(422, 'The photo must be a JPG, PNG or WEBP image.');
            }
            $dir = __DIR__ . '/../uploads/lost_pets/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $file = 'lost_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES['photo']['tmp_name'], $dir . $file)) $photo = 'uploads/lost_pets/' . $file;
        }

        $stmt = $pdo->prepare("INSERT INTO lost_pets
            (user_id, owner_name, species, species_other, pet_name, breed, color, contact_number, description, photo,
             last_seen_date, last_seen_address, barangay_id, latitude, longitude, status, terms_accepted_at)
            VALUES (:uid, :owner, :species, :species_other, :name, :breed, :color, :phone, :descr, :photo,
             :date, :address, :brgy, :lat, :lng, 'lost', NOW())");
        $stmt->execute([
            ':uid' => $userId, ':owner' => $ownerName !== '' ? $ownerName : null, ':species' => $species, ':species_other' => $speciesOther !== '' ? $speciesOther : null, ':name' => $name,
            ':breed' => $breed !== '' ? $breed : null, ':color' => $color, ':phone' => $phone,
            ':descr' => $desc, ':photo' => $photo, ':date' => $date, ':address' => $address,
            ':brgy' => $brgy, ':lat' => $lat, ':lng' => $lng,
        ]);

        $newId = $pdo->lastInsertId();
        if ($isAdmin) lost_log($pdo, $userId, 'lost_pet_added', 'Added Missing Pet', $name, 'Owner: ' . $ownerName);

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => $isAdmin ? "$name is now posted in Lost & Found." : 'Your lost pet is now posted in Lost & Found.',
            'lost_pet' => lost_shape(lost_fetch($pdo, $newId), $userId, $isAdmin),
        ]);
        exit;
    }

    // ---------------- MARK AS FOUND / STILL LOST ----------------
    if ($method === 'PUT' && preg_match('#^/lost-pets/(\d+)/(found|lost)$#', $path, $m)) {
        $row = lost_fetch($pdo, $m[1]);
        if (!$row) lost_fail(404, 'Post not found.');
        if ((int) $row['user_id'] !== $userId && !$isAdmin) lost_fail(403, 'You can only update your own post.');
        $found = $m[2] === 'found';
        $pdo->prepare($found
                ? "UPDATE lost_pets SET status = 'found', found_at = NOW(), updated_at = NOW() WHERE id = :id"
                : "UPDATE lost_pets SET status = 'lost', found_at = NULL, updated_at = NOW() WHERE id = :id")
            ->execute([':id' => (int) $m[1]]);
        if ($isAdmin) lost_log($pdo, $userId, $found ? 'lost_pet_found' : 'lost_pet_reopened',
            $found ? 'Marked Missing Pet as Found' : 'Marked Missing Pet as Still Lost', $row['pet_name']);
        echo json_encode([
            'success' => true,
            'message' => $found ? $row['pet_name'] . ' is marked as found. We\'re glad they\'re home!'
                                : $row['pet_name'] . ' is marked as still lost.',
            'lost_pet' => lost_shape(lost_fetch($pdo, $m[1]), $userId, $isAdmin),
        ]);
        exit;
    }

    // ---------------- DELETE ----------------
    if ($method === 'DELETE' && preg_match('#^/lost-pets/(\d+)$#', $path, $m)) {
        $row = lost_fetch($pdo, $m[1]);
        if (!$row) lost_fail(404, 'Post not found.');
        if ((int) $row['user_id'] !== $userId && !$isAdmin) lost_fail(403, 'You can only remove your own post.');
        $pdo->prepare("DELETE FROM lost_pets WHERE id = :id")->execute([':id' => (int) $m[1]]);
        if ($isAdmin) lost_log($pdo, $userId, 'lost_pet_removed', 'Removed Missing Pet Post', $row['pet_name']);
        if (!empty($row['photo'])) {
            $file = __DIR__ . '/../' . $row['photo'];
            if (strpos(realpath(dirname($file)) ?: '', 'lost_pets') !== false && is_file($file)) @unlink($file);
        }
        echo json_encode(['success' => true, 'message' => 'The post for ' . $row['pet_name'] . ' was removed.']);
        exit;
    }

    lost_fail(404, 'Route not found');
} catch (PDOException $e) {
    error_log('lost pets: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error. Please try again.']);
}