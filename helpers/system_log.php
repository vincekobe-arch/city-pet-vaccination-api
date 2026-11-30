<?php
// helpers/system_log.php
// Writes one row to system_logs. It never throws, so a logging problem can't break the real action.
//
//   log_system($conn, $actor_id, 'password_reset', 'Reset Clinic Password', system_log_name($conn, $id), 'Reset to the default password');

if (!function_exists('system_log_name')) {
    // Display name of an account: clinic name for clinics, full name for everyone else
    function system_log_name($conn, $user_id) {
        try {
            $stmt = $conn->prepare(
                "SELECT COALESCE(NULLIF(pc.clinic_name, ''), NULLIF(TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))), ''), u.username) AS name
                 FROM users u
                 LEFT JOIN private_clinics pc ON pc.user_id = u.id
                 WHERE u.id = :id LIMIT 1"
            );
            $stmt->bindValue(':id', (int) $user_id, PDO::PARAM_INT);
            $stmt->execute();
            $name = $stmt->fetchColumn();
            return $name !== false ? $name : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('log_system')) {
    function log_system($conn, $user_id, $activity_type, $action, $item_name = null, $details = null, $status = 'success') {
        if (!$conn || !$user_id) return false;
        try {
            if ($item_name === null) $item_name = system_log_name($conn, $user_id);
            $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? null);
            if ($ip) $ip = substr(trim(explode(',', $ip)[0]), 0, 45);

            $stmt = $conn->prepare(
                "INSERT INTO system_logs (user_id, activity_type, action, item_name, details, status, ip_address)
                 VALUES (:user_id, :type, :action, :item, :details, :status, :ip)"
            );
            $stmt->bindValue(':user_id', (int) $user_id, PDO::PARAM_INT);
            $stmt->bindValue(':type', substr((string) $activity_type, 0, 50));
            $stmt->bindValue(':action', substr((string) $action, 0, 150));
            $stmt->bindValue(':item', $item_name !== null ? mb_substr((string) $item_name, 0, 255) : null);
            $stmt->bindValue(':details', $details !== null ? mb_substr((string) $details, 0, 500) : null);
            $stmt->bindValue(':status', substr((string) $status, 0, 20));
            $stmt->bindValue(':ip', $ip);
            return $stmt->execute();
        } catch (Throwable $e) {
            error_log('system log failed: ' . $e->getMessage());
            return false;
        }
    }
}