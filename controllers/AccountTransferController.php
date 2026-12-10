<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/Auth.php';
require_once __DIR__ . '/../services/VerificationService.php';
require_once __DIR__ . '/../helpers/pet_qr.php';

class AccountTransferController {
    private $conn;
    private $auth;

    public function __construct() {
        $this->conn = (new Database())->getConnection();
        $this->auth = new Auth();
    }

    private function fail($msg, $status = 400) {
        http_response_code($status);
        echo json_encode(['success' => false, 'error' => $msg]);
    }

    private function run($sql, $params) {
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function pending($newId) {
        return $this->run(
            "SELECT t.*, u.email, u.secondary_email, u.first_name,
                    TIMESTAMPDIFF(SECOND, t.last_sent_at, NOW()) AS age
             FROM account_transfers t
             JOIN users u ON u.id = t.old_user_id AND u.is_active = 1 AND u.role = 'pet_owner'
             WHERE t.new_user_id = ?", [$newId])->fetch(PDO::FETCH_ASSOC);
    }

    public function sendCode() {
        $me = $this->auth->authenticate();
        $data = json_decode(file_get_contents('php://input'), true);
        $t = $this->pending($me['user_id']);
        if (!$t) return $this->fail('No matching account found. Please scan your ID again.', 404);

        $age = $t['age'] === null ? null : (int)$t['age'];
        $sends = ($age === null || $age > 86400) ? 0 : (int)$t['sends'];
        if ($age !== null && $age < 60) return $this->fail('Please wait a minute before requesting another code.', 429);
        if ($sends >= 3) return $this->fail('Too many codes requested. Try again tomorrow.', 429);

        $email = ($data['to'] ?? '') === 'backup' ? $t['secondary_email'] : $t['email'];
        if (!$email) return $this->fail('No backup email on that account.');

        $code = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->run(
            "UPDATE account_transfers SET code_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE),
                    attempts = 0, sends = ?, last_sent_at = NOW() WHERE new_user_id = ?",
            [password_hash($code, PASSWORD_DEFAULT), $sends + 1, $me['user_id']]);

        $result = (new VerificationService())->sendTransferCode($email, $t['first_name'], $code);
        if (!$result['success']) return $this->fail('Could not send the code. Please try again.', 500);
        echo json_encode(['success' => true]);
    }

    public function confirm() {
        $me = $this->auth->authenticate();
        $newId = $me['user_id'];
        $data = json_decode(file_get_contents('php://input'), true);

        // Count the attempt first so the 5-try limit can't be skipped
        $try = $this->run(
            "UPDATE account_transfers SET attempts = attempts + 1
             WHERE new_user_id = ? AND attempts < 5 AND expires_at > NOW()", [$newId]);
        $t = $this->pending($newId);
        if (!$try->rowCount() || !$t) return $this->fail('Code expired or too many tries. Request a new one.');
        if (!password_verify((string)($data['code'] ?? ''), $t['code_hash'] ?? '')) return $this->fail('Incorrect code.');

        $oldId = $t['old_user_id'];
        $ownerSql = "SELECT id FROM pet_owners WHERE user_id = ?";
        $oldOwner = $this->run($ownerSql, [$oldId])->fetchColumn();
        $newOwner = $this->run($ownerSql, [$newId])->fetchColumn();
        if (!$oldOwner || !$newOwner || $oldId == $newId) return $this->fail('Transfer not possible.');

        try {
            $this->conn->beginTransaction();
            $petIds = $this->run("SELECT id FROM pets WHERE owner_id = ?", [$oldOwner])->fetchAll(PDO::FETCH_COLUMN);
            $this->run("UPDATE pets SET owner_id = ? WHERE owner_id = ?", [$newOwner, $oldOwner]);
            foreach (['reports', 'report_archives', 'lost_pets', 'schedule_registrations'] as $table) {
                $this->run("UPDATE $table SET user_id = ? WHERE user_id = ?", [$newId, $oldId]);
            }
            // Deactivate (not delete) and end the old session
            $this->run("UPDATE users SET is_active = 0, session_token = 'transferred' WHERE id = ?", [$oldId]);
            $this->run("DELETE FROM account_transfers WHERE old_user_id = ?", [$oldId]);
            $this->conn->commit();
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            error_log('Account transfer failed: ' . $e->getMessage());
            return $this->fail('Transfer failed. Nothing was changed.', 500);
        }

        foreach ($petIds as $petId) refresh_pet_qr($this->conn, $petId);
        echo json_encode(['success' => true, 'pets' => count($petIds)]);
    }
}