<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/Auth.php';

/**
 * ActivityLogController
 * Read-only activity log built from existing tables.
 * Shows records (vaccination, deworming, sterilization, microchip, walk-ins),
 * scheduled events, and system logs (logins, lockouts, account changes,
 * password resets) by City Vet admins and private clinics,
 * including who did them and when.
 *
 * GET /activity-logs
 *   ?role=admin|clinic               (optional)
 *   ?category=record|event|system    (optional)
 *   ?date_from=YYYY-MM-DD     (optional, based on date added)
 *   ?date_to=YYYY-MM-DD       (optional)
 *   ?search=text              (optional)
 *   ?limit=10                 (optional, omit for all)
 */
class ActivityLogController {
    private $conn;
    private $auth;

    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
        $this->auth = new Auth();
    }

    public function index() {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin'], $user_data);

        try {
            // $base holds FROM/JOIN/WHERE only — reused for the count, the
            // category-chip counts, and the paged list, so filters never drift
            // out of sync between them.
            $base = " FROM (" . $this->unionQuery() . ") l
                      LEFT JOIN users u ON u.id = l.performed_by AND l.performed_by > 0
                      LEFT JOIN private_clinics pc ON pc.user_id = u.id
                      WHERE (u.role IN ('barangay_official', 'private_clinic', 'super_admin', 'pet_owner')
                        OR l.performed_by = 0
                        OR u.id IS NULL)";

            $params = [];

            $role = $_GET['role'] ?? '';
            if ($role === 'admin') {
                $base .= " AND u.role = 'barangay_official'";
            } elseif ($role === 'superadmin') {
                $base .= " AND u.role = 'super_admin'";
            } elseif ($role === 'clinic') {
                $base .= " AND u.role = 'private_clinic'";
            } elseif ($role === 'owner') {
                $base .= " AND u.role = 'pet_owner'";
            }

            // Activity type filter. Scheduled events are stored with a
            // "_event" suffix on activity_type, so a plain type like
            // "vaccination" needs to match either form.
            $type = $_GET['type'] ?? '';
            if ($type !== '') {
                $base .= " AND (l.activity_type = :type OR l.activity_type = :type_event)";
                $params[':type'] = $type;
                $params[':type_event'] = $type . '_event';
            }

            if (!empty($_GET['date_from'])) {
                $base .= " AND DATE(l.created_at) >= :date_from";
                $params[':date_from'] = $_GET['date_from'];
            }
            if (!empty($_GET['date_to'])) {
                $base .= " AND DATE(l.created_at) <= :date_to";
                $params[':date_to'] = $_GET['date_to'];
            }

            if (!empty($_GET['search'])) {
                $base .= " AND (CONCAT(u.first_name, ' ', u.last_name) LIKE :s1
                             OR pc.clinic_name LIKE :s2
                             OR l.item_name LIKE :s3
                             OR l.pet_name LIKE :s4
                             OR l.registration_number LIKE :s5
                             OR l.owner_name LIKE :s6
                             OR l.details LIKE :s7
                             OR l.action LIKE :s8
                             OR u.username LIKE :s9)";
                $term = '%' . $_GET['search'] . '%';
                for ($i = 1; $i <= 9; $i++) {
                    $params[":s$i"] = $term;
                }
            }

            // Category chip counts: reflect every OTHER active filter, but not
            // the category filter itself, so the tabs always show totals the
            // person can switch into.
            $countsStmt = $this->conn->prepare("SELECT l.category, COUNT(*) as cnt" . $base . " GROUP BY l.category");
            $countsStmt->execute($params);
            $category_counts = ['record' => 0, 'event' => 0, 'community' => 0, 'system' => 0, 'report' => 0];
            foreach ($countsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $category_counts[$row['category']] = (int) $row['cnt'];
            }

            // Category filter applies to the list (and its total) only.
            $category = $_GET['category'] ?? '';
            if (in_array($category, ['record', 'event', 'system', 'community', 'report'], true)) {
                $base .= " AND l.category = :category";
                $params[':category'] = $category;
            }

            $totalStmt = $this->conn->prepare("SELECT COUNT(*)" . $base);
            $totalStmt->execute($params);
            $total = (int) $totalStmt->fetchColumn();

            // limit=all is used only by the export modal, which needs the
            // full filtered set rather than one page. Capped so a runaway
            // filter combination can't pull an unbounded result set.
            $rawLimit = $_GET['limit'] ?? 10;
            if ($rawLimit === 'all') {
                $page = 1;
                $limit = min($total, 5000);
                $offset = 0;
            } else {
                $page = max(1, intval($_GET['page'] ?? 1));
                $limit = max(1, min(100, intval($rawLimit)));
                $offset = ($page - 1) * $limit;
            }

            $query = "SELECT l.*,
                        CONCAT(u.first_name, ' ', u.last_name) AS performed_by_name,
                        u.username AS performed_by_username,
                        u.role AS performed_by_role,
                        CASE
                            WHEN u.role = 'private_clinic' THEN COALESCE(pc.clinic_name, 'Private Clinic')
                            WHEN u.role = 'super_admin' THEN 'Super Administrator'
                            WHEN u.role = 'pet_owner' THEN 'Community'
                            ELSE 'City Vet Muntinlupa'
                        END AS organization,
                        pc.clinic_code,
                        (SELECT bo.office_role FROM barangay_officials bo
                          WHERE bo.user_id = u.id ORDER BY bo.id DESC LIMIT 1) AS office_role"
                      . $base . "
                      ORDER BY l.created_at DESC
                      LIMIT {$limit} OFFSET {$offset}";

            $stmt = $this->conn->prepare($query);
            $stmt->execute($params);
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success'         => true,
                'logs'            => $logs,
                'total'           => $total,
                'page'            => $page,
                'limit'           => $limit,
                'total_pages'     => $limit > 0 ? max(1, (int) ceil($total / $limit)) : 1,
                'category_counts' => $category_counts,
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'Failed to get activity logs: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Combines all records and schedules into one list with the same columns.
     */
    private function unionQuery() {
        $parts = [];

        // Vaccination records
        $parts[] = "SELECT CONCAT('vaccination-', vr.id) AS log_id,
                'record' AS category, 'vaccination' AS activity_type,
                'Added Vaccination Record' AS action,
                COALESCE(ci.item_name, vt.name, inv.item_name, 'Vaccine') AS item_name,
                p.name AS pet_name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name) AS owner_name,
                vr.veterinarian_name,
                vr.vaccination_date AS activity_date,
                NULL AS start_time, NULL AS end_time, NULL AS location,
                CASE WHEN vr.deleted_at IS NULL THEN 'active' ELSE 'archived' END AS status,
                vr.administered_by AS performed_by, vr.created_at,
                NULL AS details
            FROM vaccination_records vr
            JOIN pets p ON p.id = vr.pet_id
            LEFT JOIN pet_owners po ON po.id = p.owner_id
            LEFT JOIN vaccination_types vt ON vt.id = vr.vaccination_type_id
            LEFT JOIN clinic_inventory ci ON ci.id = vr.clinic_item_id
            LEFT JOIN inventory inv ON inv.id = vr.inventory_id";

        // Deworming records
        $parts[] = "SELECT CONCAT('deworming-', dr.id),
                'record', 'deworming',
                'Added Deworming Record',
                COALESCE(ci.item_name, dt.name, dr.product_name, 'Deworming'),
                p.name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name),
                dr.veterinarian_name,
                dr.deworming_date,
                NULL, NULL, NULL,
                CASE WHEN dr.deleted_at IS NULL THEN 'active' ELSE 'archived' END,
                dr.administered_by, dr.created_at, NULL
            FROM deworming_records dr
            JOIN pets p ON p.id = dr.pet_id
            LEFT JOIN pet_owners po ON po.id = p.owner_id
            LEFT JOIN deworming_types dt ON dt.id = dr.deworming_type_id
            LEFT JOIN clinic_inventory ci ON ci.id = dr.clinic_item_id";

        // Sterilization records
        $parts[] = "SELECT CONCAT('sterilization-', sr.id),
                'record', 'sterilization',
                'Added Sterilization Record',
                CONCAT(UPPER(LEFT(sr.procedure_type, 1)), SUBSTRING(sr.procedure_type, 2)),
                p.name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name),
                sr.veterinarian_name,
                sr.sterilization_date,
                NULL, NULL, NULL,
                CASE WHEN sr.deleted_at IS NULL THEN 'active' ELSE 'archived' END,
                sr.administered_by, sr.created_at, NULL
            FROM sterilization_records sr
            JOIN pets p ON p.id = sr.pet_id
            LEFT JOIN pet_owners po ON po.id = p.owner_id";

        // Microchip records
        $parts[] = "SELECT CONCAT('microchip-', mr.id),
                'record', 'microchip',
                'Added Microchip Record',
                CONCAT_WS(' - ', CONCAT('Microchip #', mr.microchip_number), mr.microchip_brand),
                p.name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name),
                mr.veterinarian_name,
                mr.implant_date,
                NULL, NULL, NULL,
                CASE WHEN mr.deleted_at IS NULL THEN 'active' ELSE 'archived' END,
                mr.administered_by, mr.created_at, NULL
            FROM microchip_records mr
            JOIN pets p ON p.id = mr.pet_id
            LEFT JOIN pet_owners po ON po.id = p.owner_id";

        // Pet registered (community — pet owner action)
        $parts[] = "SELECT CONCAT('pet-registered-', p.id),
                'community', 'pet_registered',
                'Registered Pet',
                p.name,
                p.name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name),
                NULL,
                p.created_at,
                NULL, NULL, NULL,
                CASE WHEN p.deleted_at IS NULL THEN 'active' ELSE 'archived' END,
                COALESCE(po.user_id, 0), p.created_at, NULL
            FROM pets p
            LEFT JOIN pet_owners po ON po.id = p.owner_id
            WHERE po.user_id IS NOT NULL";

        // Pet updated (community — shows only the most recent edit, no change history)
        $parts[] = "SELECT CONCAT('pet-updated-', p.id),
                'community', 'pet_updated',
                'Updated Pet',
                p.name,
                p.name, p.registration_number, p.species,
                CONCAT(po.first_name, ' ', po.last_name),
                NULL,
                p.updated_at,
                NULL, NULL, NULL,
                CASE WHEN p.deleted_at IS NULL THEN 'active' ELSE 'archived' END,
                COALESCE(po.user_id, 0), p.updated_at, NULL
            FROM pets p
            LEFT JOIN pet_owners po ON po.id = p.owner_id
            WHERE po.user_id IS NOT NULL
              AND p.updated_at > DATE_ADD(p.created_at, INTERVAL 5 SECOND)";

        // (event registration/cancellation and report submission intentionally excluded)

        // Reports submitted by pet owners and clinics
        $parts[] = "SELECT CONCAT('report-', r.id),
                'report', 'report_submitted',
                CASE r.report_type
                    WHEN 'rabies_case'    THEN 'Submitted Rabies Case Report'
                    WHEN 'animal_bite'    THEN 'Submitted Animal Bite Report'
                    WHEN 'animal_rescue'  THEN 'Submitted Animal Rescue Report'
                    ELSE 'Submitted Report'
                END,
                r.report_number,
                NULL, NULL, NULL, NULL, NULL,
                DATE(r.created_at),
                NULL, NULL,
                CONCAT_WS(', ', b.name, r.address),
                r.status,
                r.user_id, r.created_at,
                r.description
            FROM reports r
            LEFT JOIN barangays b ON b.id = r.barangay_id";

        // Scheduled events
        $schedules = [
            'vaccination_schedules'   => ['vaccination',   'Vaccination'],
            'deworming_schedules'     => ['deworming',     'Deworming'],
            'sterilization_schedules' => ['sterilization', 'Sterilization'],
            'microchip_schedules'     => ['microchip',     'Microchip'],
            'seminar_schedules'       => ['seminar',       'Seminar'],
            'other_schedules'         => ['other',         'Other'],
        ];

        foreach ($schedules as $table => [$key, $label]) {
            $parts[] = "SELECT CONCAT('{$key}-event-', s.id),
                    'event', '{$key}_event',
                    'Scheduled {$label} Event',
                    s.title,
                    NULL, NULL, NULL, NULL, NULL,
                    s.scheduled_date,
                    s.start_time, s.end_time,
                    CONCAT_WS(', ', s.venue, COALESCE(b.name, s.custom_place)),
                    s.status,
                    s.created_by, s.created_at, NULL
                FROM {$table} s
                LEFT JOIN barangays b ON b.id = s.barangay_id";
        }

        // (walk-in logs intentionally excluded)

        // System logs — only account and session events; excludes reports, lost pets, walk-ins, etc.
        if ($this->tableExists('system_logs')) {
            $parts[] = "SELECT CONCAT('system-', sl.id),
                    'system', sl.activity_type,
                    sl.action,
                    sl.item_name,
                    NULL, NULL, NULL, NULL, NULL,
                    DATE(sl.created_at),
                    NULL, NULL, NULL,
                    sl.status,
                    sl.user_id, sl.created_at,
                    sl.details
                FROM system_logs sl
                JOIN users su ON su.id = sl.user_id
                WHERE sl.activity_type IN (
                    'login',
                    'account_locked',
                    'account_created',
                    'account_updated',
                    'account_deactivated',
                    'account_restored',
                    'password_reset',
                    'password_changed'
                )
                AND su.role IN ('super_admin', 'barangay_official')";
        }

        return implode("\nUNION ALL\n", $parts);
    }

    private function tableExists($table) {
        try {
            $stmt = $this->conn->prepare(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = :t"
            );
            $stmt->execute([':t' => $table]);
            return (int) $stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
}
?>