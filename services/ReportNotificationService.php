<?php
// services/ReportNotificationService.php

require_once __DIR__ . '/../PHPMailer-7.0.0/src/Exception.php';
require_once __DIR__ . '/../PHPMailer-7.0.0/src/PHPMailer.php';
require_once __DIR__ . '/../PHPMailer-7.0.0/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../config/database.php';

class ReportNotificationService {
    private $conn;
    private $mailer;
    private $emailConfig;

    const BCC_BATCH = 50;

    const STATUS_META = [
        'ongoing'          => ['label' => 'Ongoing',          'color' => '#0a8aa3', 'icon' => '🔄', 'heading' => 'Your Report Is Being Handled'],
        'suspected_rabies' => ['label' => 'Suspected Rabies', 'color' => '#dc3545', 'icon' => '⚠️', 'heading' => 'Your Report Has Been Flagged'],
        'positive_rabies'  => ['label' => 'Positive Rabies',  'color' => '#8b0000', 'icon' => '🚨', 'heading' => 'Positive Rabies Confirmed'],
        'resolved'         => ['label' => 'Resolved',         'color' => '#198754', 'icon' => '✅', 'heading' => 'Your Report Has Been Resolved'],
        'declined'         => ['label' => 'Declined',         'color' => '#6b7280', 'icon' => '❌', 'heading' => 'Your Report Was Declined'],
    ];

    const REPORT_TYPE_LABELS = [
        'rabies_case'   => 'Rabies Case',
        'animal_bite'   => 'Animal Bite',
        'animal_rescue' => 'Animal Rescue',
        'others'        => 'Other Concern',
    ];

    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();

        $configFile = __DIR__ . '/../config/email_config.php';
        if (!file_exists($configFile)) throw new \Exception('Email configuration file not found');
        $this->emailConfig = require $configFile;

        $this->mailer = new PHPMailer(true);
        $this->mailer->isSMTP();
        $this->mailer->Host          = $this->emailConfig['smtp']['host'];
        $this->mailer->SMTPAuth      = true;
        $this->mailer->Username      = $this->emailConfig['smtp']['username'];
        $this->mailer->Password      = $this->emailConfig['smtp']['password'];
        $this->mailer->SMTPSecure    = PHPMailer::ENCRYPTION_STARTTLS;
        $this->mailer->Port          = $this->emailConfig['smtp']['port'];
        $this->mailer->CharSet       = 'UTF-8';
        $this->mailer->SMTPKeepAlive = true;
        $this->mailer->SMTPDebug     = 0;
        $this->mailer->setFrom(
            $this->emailConfig['from']['email'],
            $this->emailConfig['from']['name']
        );
    }

    public function __destruct() {
        try { if ($this->mailer) $this->mailer->smtpClose(); } catch (\Throwable $e) {}
    }

    // ─── Main entry point called from ReportController ───────────────────────
    // $old_status: status BEFORE the update
    // $new_status: status AFTER the update
    public function onStatusChanged($report_id, $old_status, $new_status) {
        if ($old_status === $new_status) return;
        if (!isset(self::STATUS_META[$new_status])) return;

        // 1. Always email the report owner
        $this->sendOwnerStatusEmail($report_id, $new_status);

        // 2. Community-wide alert for rabies statuses
        if (in_array($new_status, ['suspected_rabies', 'positive_rabies'])) {
            $this->sendCommunityRabiesAlert($report_id, $new_status);
        }
    }

    // ─── 1. Email to the report owner ────────────────────────────────────────
    private function sendOwnerStatusEmail($report_id, $new_status) {
        try {
            $stmt = $this->conn->prepare(
                "SELECT r.*, b.name AS barangay_name,
                        u.email AS owner_email,
                        CONCAT(u.first_name, ' ', u.last_name) AS owner_name
                 FROM reports r
                 LEFT JOIN barangays b ON b.id = r.barangay_id
                 LEFT JOIN users u ON u.id = r.user_id
                 WHERE r.id = :id"
            );
            $stmt->execute([':id' => $report_id]);
            $report = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$report || empty($report['owner_email'])) {
                error_log("ReportNotification: No owner email for report #$report_id");
                return;
            }

            $meta        = self::STATUS_META[$new_status];
            $ownerName   = trim($report['owner_name']) ?: 'Pet Owner';
            $reportLabel = self::REPORT_TYPE_LABELS[$report['report_type']] ?? ucfirst(str_replace('_', ' ', $report['report_type']));
            $subject     = "{$meta['icon']} Report Update: {$report['report_number']} is now {$meta['label']} - PetUnity";

            $statusBadge = "
                <div style='display:inline-block;padding:6px 16px;border-radius:999px;background:" . htmlspecialchars($meta['color']) . ";color:#fff;font-weight:700;font-size:14px;margin:4px 0 20px;'>
                    {$meta['icon']} {$meta['label']}
                </div>";

            $rows  = "<tr><td class='label'>Report No.</td><td class='value'>" . htmlspecialchars($report['report_number']) . "</td></tr>";
            $rows .= "<tr><td class='label'>Type</td><td class='value'>" . htmlspecialchars($reportLabel) . "</td></tr>";
            $rows .= "<tr><td class='label'>Location</td><td class='value'>" . htmlspecialchars($report['address']) . ", Brgy. " . htmlspecialchars($report['barangay_name']) . "</td></tr>";
            $rows .= "<tr><td class='label'>Submitted</td><td class='value'>" . $this->fmtDate($report['created_at']) . "</td></tr>";
            $rows .= "<tr><td class='label'>New Status</td><td class='value'><strong style='color:" . htmlspecialchars($meta['color']) . "'>{$meta['label']}</strong></td></tr>";

            // Status-specific message
            $statusMessages = [
                'ongoing'          => "Our team has received your report and is now actively investigating the situation. We'll keep you updated.",
                'suspected_rabies' => "Based on the information provided, this case has been flagged as <strong>Suspected Rabies</strong>. Our team will conduct further assessment. Please avoid contact with the animal and inform those nearby.",
                'positive_rabies'  => "This case has been confirmed as <strong>Positive Rabies</strong>. Please take immediate precautions — avoid contact with the animal and seek medical attention if you or anyone has been exposed.",
                'resolved'         => "Your report has been resolved. Thank you for helping keep our community safe. If the issue recurs, please don't hesitate to submit a new report.",
                'declined'         => "After review, your report has been declined. This may be due to insufficient information or because the case does not meet the criteria. You may submit a new report with additional details if needed.",
            ];

            $message = $statusMessages[$new_status] ?? "Your report status has been updated.";

            $inner = "
                <h2>Dear " . htmlspecialchars($ownerName) . ",</h2>
                <p>Your report has been updated. Here is the current status:</p>
                $statusBadge
                <table class='details' role='presentation'>$rows</table>
                <p>$message</p>
                <p>You can view the full details of your report anytime in your PetUnity account.</p>";

            $html = $this->wrapEmail($meta['heading'], $inner, $meta['color']);
            $text = "Report Update: {$report['report_number']}\nStatus: {$meta['label']}\n$message\nLocation: {$report['address']}, Brgy. {$report['barangay_name']}";

            $this->send([[$report['owner_email'], $ownerName]], [], $subject, $html, $text);
            error_log("ReportNotification: Owner email sent for report #{$report['report_number']} → $new_status");

        } catch (\Throwable $e) {
            error_log("ReportNotification: Owner email error - " . $e->getMessage());
        }
    }

    // ─── 2. Community-wide rabies alert ──────────────────────────────────────
    private function sendCommunityRabiesAlert($report_id, $status) {
        try {
            $stmt = $this->conn->prepare(
                "SELECT r.*, b.name AS barangay_name
                 FROM reports r
                 LEFT JOIN barangays b ON b.id = r.barangay_id
                 WHERE r.id = :id"
            );
            $stmt->execute([':id' => $report_id]);
            $report = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$report) return;

            // Get all active pet_owner emails (excluding the report owner — they already got the owner email)
            $emailStmt = $this->conn->prepare(
                "SELECT DISTINCT u.email
                 FROM users u
                 WHERE u.role = 'pet_owner'
                   AND u.is_active = 1
                   AND u.email IS NOT NULL AND u.email <> ''
                   AND u.id <> :owner_id"
            );
            $emailStmt->execute([':owner_id' => $report['user_id']]);
            $emails = $emailStmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($emails)) return;

            $isSuspected = $status === 'suspected_rabies';
            $alertLevel  = $isSuspected ? 'SUSPECTED RABIES ALERT' : '🚨 POSITIVE RABIES ALERT';
            $color       = $isSuspected ? '#dc3545' : '#8b0000';
            $subject     = ($isSuspected ? '⚠️ Suspected Rabies' : '🚨 Positive Rabies') .
                           " Reported in Brgy. {$report['barangay_name']} - PetUnity";

            $urgencyNote = $isSuspected
                ? "A case of <strong>suspected rabies</strong> has been reported in your area. Authorities are currently investigating."
                : "A case of <strong>positive rabies</strong> has been confirmed in your area. Please take immediate precautions to protect your family and pets.";

            $rows  = "<tr><td class='label'>Status</td><td class='value'><strong style='color:$color'>" . ($isSuspected ? 'Suspected Rabies' : 'Positive Rabies (Confirmed)') . "</strong></td></tr>";
            $rows .= "<tr><td class='label'>Barangay</td><td class='value'><strong>Brgy. " . htmlspecialchars($report['barangay_name']) . "</strong></td></tr>";
            $rows .= "<tr><td class='label'>Area</td><td class='value'>" . htmlspecialchars($report['address']) . "</td></tr>";
            $rows .= "<tr><td class='label'>Report Date</td><td class='value'>" . $this->fmtDate($report['created_at']) . "</td></tr>";

            $safetyTips = "
                <div style='background:#fff9e6;border-left:4px solid #f39c12;padding:16px 20px;margin:20px 0;'>
                    <strong style='color:#e67e22;display:block;margin-bottom:8px;'>🐾 Safety Reminders</strong>
                    <ul style='margin:0;padding-left:1.2rem;color:#555;font-size:14px;line-height:1.8;'>
                        <li>Keep your pets indoors or on a leash</li>
                        <li>Avoid contact with stray or unfamiliar animals</li>
                        <li>Ensure your pets are up to date on their rabies vaccinations</li>
                        <li>If bitten or scratched, wash the wound immediately with soap and water for 15 minutes and seek medical attention</li>
                        <li>Report stray animals to your local barangay or City Vet office</li>
                    </ul>
                </div>";

            $inner = "
                <h2>Community Health Alert</h2>
                <p>$urgencyNote</p>
                <table class='details' role='presentation'>$rows</table>
                $safetyTips
                <p>Our team is working to address the situation. Stay vigilant and help keep your community safe by sharing this information with your neighbors.</p>
                <p>For more details, log in to your PetUnity account and check the Map Status page.</p>";

            $html = $this->wrapEmail($alertLevel, $inner, $color);
            $text = "$alertLevel\n{$urgencyNote}\nBarangay: {$report['barangay_name']}\nArea: {$report['address']}\n\nStay safe and keep your pets vaccinated.";

            $sent = 0; $failed = 0;
            foreach (array_chunk($emails, self::BCC_BATCH) as $batch) {
                $ok = $this->send([], $batch, $subject, $html, $text);
                $ok ? $sent += count($batch) : $failed += count($batch);
            }
            error_log("ReportNotification: Community alert ($status) for report #{$report['report_number']} — sent $sent, failed $failed");

        } catch (\Throwable $e) {
            error_log("ReportNotification: Community alert error - " . $e->getMessage());
        }
    }

    // ─── Sending helpers ─────────────────────────────────────────────────────
    private function send($to, $bcc, $subject, $html, $text) {
        try {
            $this->mailer->clearAllRecipients();
            if (empty($to)) {
                $this->mailer->addAddress($this->emailConfig['from']['email'], $this->emailConfig['from']['name']);
            }
            foreach ($to as [$email, $name]) $this->mailer->addAddress($email, $name);
            foreach ($bcc as $email) $this->mailer->addBCC($email);
            $this->mailer->isHTML(true);
            $this->mailer->Subject = $subject;
            $this->mailer->Body    = $html;
            $this->mailer->AltBody = $text;
            $this->mailer->send();
            return true;
        } catch (\Throwable $e) {
            error_log("ReportNotification: send failed (\"$subject\") - " . $e->getMessage());
            return false;
        }
    }

    // ─── Formatting ──────────────────────────────────────────────────────────
    private function fmtDate($d) {
        return $d ? date('F j, Y', strtotime($d)) : '';
    }

    private function wrapEmail($headerLabel, $inner, $accentColor = '#ffc107') {
        $year = date('Y');
        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #333; background-color: #ffffff; margin: 0; padding: 0; }
                .container { max-width: 600px; margin: 40px auto; background-color: #ffffff; }
                .header { background-color: #ffffff; padding: 40px 30px 20px; text-align: center; border-bottom: 3px solid $accentColor; }
                .header h1 { margin: 0; font-size: 28px; font-weight: 600; color: #2c3e50; }
                .header p { margin: 8px 0 0; font-size: 13px; color: #7f8c8d; letter-spacing: 0.5px; text-transform: uppercase; font-weight: 700; }
                .content { padding: 40px 30px; }
                .content h2 { color: #2c3e50; font-size: 20px; font-weight: 600; margin: 0 0 20px; }
                .content p { margin: 15px 0; color: #555; font-size: 15px; }
                .details { width: 100%; border-collapse: collapse; margin: 20px 0; background: #f8f9fa; border: 2px solid #dee2e6; }
                .details td { padding: 12px 18px; font-size: 15px; border-bottom: 1px solid #e9ecef; vertical-align: top; }
                .details tr:last-child td { border-bottom: none; }
                .details td.label { color: #7f8c8d; width: 35%; }
                .details td.value { color: #2c3e50; font-weight: 600; }
                .footer { text-align: center; padding: 30px; border-top: 1px solid #e0e0e0; color: #95a5a6; font-size: 13px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1>PetUnity</h1>
                    <p>$headerLabel</p>
                </div>
                <div class='content'>
                    $inner
                    <p>Respectfully,<br><strong>The PetUnity Team</strong></p>
                </div>
                <div class='footer'>
                    <p>This is an automated message. Please do not reply to this email.</p>
                    <p>&copy; $year PetUnity. All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>";
    }
}
?>