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

    public function confirm() {
        $me = $this->auth->authenticate();
        $newId = $me['user_id'];
                $t = $this->pending($newId);
        if (!$t) return $this->fail('No matching account found. Please scan your ID again.', 404);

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
        try { (new VerificationService())->sendTransferNotice($t['email'], $t['first_name']); }
        catch (\Throwable $e) { error_log('Transfer notice failed: ' . $e->getMessage()); }
        echo json_encode(['success' => true, 'pets' => count($petIds)]);
    }
}