<?php

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/middleware/Auth.php';
require_once dirname(__DIR__) . '/helpers/record_status.php';
require_once dirname(__DIR__) . '/helpers/system_log.php';

class ClinicController {
    private $conn;
    private $auth;

    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
        $this->auth = new Auth();
    }
        // Default clinic password: Clinicname@number from the username
    // e.g. abcbite.2026003 → Abcbite@2026003 (no number → year the clinic was added)
    private function defaultPassword($username, $created_at = null) {
        $parts = explode('.', strtolower((string) $username), 2);
        $name  = preg_replace('/[^a-z]/', '', $parts[0]);
        if (strlen($name) < 2) $name = 'clinic';
        $num = isset($parts[1]) ? preg_replace('/\D/', '', $parts[1]) : '';
        if ($num === '') $num = date('Y', $created_at ? strtotime($created_at) : time());
        return ucfirst($name) . '@' . $num;
    }

    // ─── GET /clinics ─────────────────────────────────────────────────────────
    public function index() {

        try {
            $query = "SELECT u.id, u.username, u.email, u.phone, u.is_active, u.created_at, u.updated_at,
                             pc.id as clinic_id, pc.clinic_name, pc.clinic_code, pc.owner_name,
                             pc.address, pc.latitude, pc.longitude, pc.license_number, pc.specialization,
                             COUNT(DISTINCT vr.id) as vaccinations_administered
                      FROM users u
                      JOIN private_clinics pc ON u.id = pc.user_id
                      LEFT JOIN vaccination_records vr ON u.id = vr.administered_by
                      WHERE u.role = 'private_clinic'
                      GROUP BY u.id, pc.id
                      ORDER BY pc.clinic_name ASC";

            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $clinics = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($clinics as &$clinic) {
                unset($clinic['password']);
            }

            echo json_encode([
                'success' => true,
                'clinics' => $clinics,
                'total' => count($clinics)
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to get clinics: ' . $e->getMessage()]);
        }
    }

    // ─── GET /clinics/show/:id ────────────────────────────────────────────────
    public function show($id) {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        try {
            $query = "SELECT u.id, u.username, u.email, u.phone, u.is_active, u.created_at, u.updated_at,
                             pc.id as clinic_id, pc.clinic_name, pc.clinic_code, pc.owner_name,
                             pc.address, pc.latitude, pc.longitude, pc.license_number, pc.specialization,
                             COUNT(DISTINCT vr.id) as vaccinations_administered
                      FROM users u
                      JOIN private_clinics pc ON u.id = pc.user_id
                      LEFT JOIN vaccination_records vr ON u.id = vr.administered_by
                      WHERE u.id = :clinic_user_id AND u.role = 'private_clinic'
                      GROUP BY u.id, pc.id";

            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':clinic_user_id', $id);
            $stmt->execute();

            if ($stmt->rowCount() > 0) {
                $clinic = $stmt->fetch(PDO::FETCH_ASSOC);
                unset($clinic['password']);

                echo json_encode([
                    'success' => true,
                    'clinic' => $clinic
                ]);
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Clinic not found']);
            }

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to get clinic details: ' . $e->getMessage()]);
        }
    }

    // ─── POST /clinics/create ─────────────────────────────────────────────────
    public function create() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        $data = json_decode(file_get_contents("php://input"));

        error_log("=== CLINIC CREATE DEBUG ===");
        error_log("Received data: " . json_encode($data));

        // Required fields
        $required_fields = ['clinic_name', 'owner_name', 'email', 'username'];
        foreach ($required_fields as $field) {
            if (!isset($data->$field) || empty(trim($data->$field))) {
                http_response_code(400);
                echo json_encode(['error' => ucfirst(str_replace('_', ' ', $field)) . ' is required']);
                return;
            }
        }

        if (!$this->auth->validateEmail($data->email)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid email format']);
            return;
        }

        try {
            // Check username/email uniqueness
            $check_query = "SELECT id FROM users WHERE username = :username OR email = :email";
            $check_stmt = $this->conn->prepare($check_query);
            $check_stmt->bindParam(':username', $data->username);
            $check_stmt->bindParam(':email', $data->email);
            $check_stmt->execute();

            if ($check_stmt->rowCount() > 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Username or email already exists']);
                return;
            }

            $this->conn->beginTransaction();

            $raw_password = $this->defaultPassword($data->username);
            $hashed_password = $this->auth->hashPassword($raw_password);

            // Split owner_name into first/last for users table
            $name_parts = explode(' ', trim($data->owner_name), 2);
            $first_name = !empty($name_parts[0]) ? substr($name_parts[0], 0, 50) : 'Clinic';
            $last_name = !empty($name_parts[1]) ? substr($name_parts[1], 0, 50) : 'Owner';

            // Insert into users table with role 'private_clinic'
            $user_query = "INSERT INTO users (username, email, password, first_name, last_name, role, phone, address, is_active)
                           VALUES (:username, :email, :password, :first_name, :last_name, 'private_clinic', :phone, :address, 1)";

            $user_stmt = $this->conn->prepare($user_query);
            $user_stmt->bindParam(':username', $data->username);
            $user_stmt->bindParam(':email', $data->email);
            $user_stmt->bindParam(':password', $hashed_password);
            $user_stmt->bindParam(':first_name', $first_name);
            $user_stmt->bindParam(':last_name', $last_name);
            $phone = !empty($data->phone) ? $data->phone : null;
            $address = !empty($data->address) ? $data->address : null;
            $user_stmt->bindParam(':phone', $phone);
            $user_stmt->bindParam(':address', $address);

            if (!$user_stmt->execute()) {
                $this->conn->rollback();
                error_log("User insert failed: " . print_r($user_stmt->errorInfo(), true));
                http_response_code(500);
                echo json_encode(['error' => 'Failed to create user account']);
                return;
            }

            $user_id = $this->conn->lastInsertId();
            error_log("Clinic user created with ID: " . $user_id);

            // Generate clinic code: CLIN-YYYY-###
            $current_year = date('Y');
            $count_query = "SELECT COALESCE(MAX(id), 0) + 1 as next_num FROM private_clinics";
            $count_stmt = $this->conn->prepare($count_query);
            $count_stmt->execute();
            $count_row = $count_stmt->fetch(PDO::FETCH_ASSOC);
            $clinic_code = 'CLIN-' . $current_year . '-' . str_pad($count_row['next_num'], 3, '0', STR_PAD_LEFT);
            // Insert into private_clinics table
            $clinic_query = "INSERT INTO private_clinics (user_id, clinic_name, clinic_code, owner_name, address, latitude, longitude, phone, email, license_number, specialization, is_active)
                             VALUES (:user_id, :clinic_name, :clinic_code, :owner_name, :address, :latitude, :longitude, :phone, :email, :license_number, :specialization, 1)";

            $clinic_stmt = $this->conn->prepare($clinic_query);
            $clinic_stmt->bindParam(':user_id', $user_id);
            $clinic_stmt->bindParam(':clinic_name', $data->clinic_name);
            $clinic_stmt->bindParam(':clinic_code', $clinic_code);
            $clinic_stmt->bindParam(':owner_name', $data->owner_name);
            $clinic_stmt->bindParam(':address', $address);
            $latitude  = !empty($data->latitude)  ? $data->latitude  : null;
            $longitude = !empty($data->longitude) ? $data->longitude : null;
            $clinic_stmt->bindParam(':latitude',  $latitude);
            $clinic_stmt->bindParam(':longitude', $longitude);
            $clinic_stmt->bindParam(':phone', $phone);
            $clinic_stmt->bindParam(':email', $data->email);
            $license = !empty($data->license_number) ? $data->license_number : null;
            $specialization = !empty($data->specialization) ? $data->specialization : null;
            $clinic_stmt->bindParam(':license_number', $license);
            $clinic_stmt->bindParam(':specialization', $specialization);

            error_log("=== ATTEMPTING CLINIC INSERT ===");
            error_log("clinic_code: " . $clinic_code);
            error_log("user_id: " . $user_id);
            error_log("clinic_name: " . $data->clinic_name);

            try {
                $clinic_stmt->execute();
                error_log("Clinic insert rowCount: " . $clinic_stmt->rowCount());
            } catch (Exception $clinicEx) {
                $this->conn->rollback();
                error_log("=== CLINIC INSERT EXCEPTION: " . $clinicEx->getMessage() . " ===");
                http_response_code(500);
                echo json_encode(['error' => 'Failed to create clinic details: ' . $clinicEx->getMessage()]);
                return;
            }

            $this->conn->commit();
            error_log("Clinic transaction committed successfully!");

            // Return created clinic
            $get_query = "SELECT u.id, u.username, u.email, u.phone, u.is_active, u.created_at,
                                 pc.id as clinic_id, pc.clinic_name, pc.clinic_code, pc.owner_name,
                                 pc.address, pc.license_number, pc.specialization
                          FROM users u
                          JOIN private_clinics pc ON u.id = pc.user_id
                          WHERE u.id = :user_id";
            $get_stmt = $this->conn->prepare($get_query);
            $get_stmt->bindParam(':user_id', $user_id);
            $get_stmt->execute();
            $clinic = $get_stmt->fetch(PDO::FETCH_ASSOC);

            log_system($this->conn, $user_data['user_id'], 'account_created', 'Created Clinic Account', $data->clinic_name, 'Clinic code: ' . $clinic_code);

            echo json_encode([
                'success' => true,
                'message' => 'Private clinic created successfully',
                'clinic' => $clinic,
                'password' => $raw_password
            ]);

        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollback();
            }
            $pdo_error = $this->conn->errorInfo();
            error_log("Exception in clinic create: " . $e->getMessage());
            error_log("PDO errorInfo: " . print_r($pdo_error, true));
            http_response_code(500);
            echo json_encode([
                'error' => 'Clinic creation failed: ' . $e->getMessage(),
                'debug' => $e->getMessage()
            ]);
        }
    }

    // ─── GET /clinics/dashboard ───────────────────────────────────────────────
    public function dashboard() {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);

        $clinic_user_id = $user_data['user_id'];

        try {
            $clinic_query = "SELECT clinic_name FROM private_clinics WHERE user_id = :user_id";
            $clinic_stmt = $this->conn->prepare($clinic_query);
            $clinic_stmt->bindParam(':user_id', $clinic_user_id);
            $clinic_stmt->execute();
            $clinic = $clinic_stmt->fetch(PDO::FETCH_ASSOC);
            $clinic_name = $clinic ? $clinic['clinic_name'] : 'City Vet Muntinlupa';

            $vac_query = "SELECT vr.*, p.name as pet_name, p.registration_number, p.species,
                                 vt.name as vaccine_name, :clinic_name as recorded_by
                          FROM vaccination_records vr
                          JOIN pets p ON vr.pet_id = p.id
                          LEFT JOIN vaccination_types vt ON vr.vaccination_type_id = vt.id
                          WHERE vr.administered_by = :user_id
                          ORDER BY vr.vaccination_date DESC";
            $vac_stmt = $this->conn->prepare($vac_query);
            $vac_stmt->bindParam(':user_id', $clinic_user_id);
            $vac_stmt->bindParam(':clinic_name', $clinic_name);
            $vac_stmt->execute();
            $vaccinations = $vac_stmt->fetchAll(PDO::FETCH_ASSOC);

            $dew_query = "SELECT dr.*, p.name as pet_name, p.registration_number, p.species,
                                 dt.name as deworming_name, :clinic_name as recorded_by
                          FROM deworming_records dr
                          JOIN pets p ON dr.pet_id = p.id
                          LEFT JOIN deworming_types dt ON dr.deworming_type_id = dt.id
                          WHERE dr.administered_by = :user_id
                          ORDER BY dr.deworming_date DESC";
            $dew_stmt = $this->conn->prepare($dew_query);
            $dew_stmt->bindParam(':user_id', $clinic_user_id);
            $dew_stmt->bindParam(':clinic_name', $clinic_name);
            $dew_stmt->execute();
            $dewormings = $dew_stmt->fetchAll(PDO::FETCH_ASSOC);

            $ster_query = "SELECT sr.*, p.name as pet_name, p.registration_number, p.species,
                                  :clinic_name as recorded_by
                           FROM sterilization_records sr
                           JOIN pets p ON sr.pet_id = p.id
                           WHERE sr.administered_by = :user_id
                           ORDER BY sr.sterilization_date DESC";
            $ster_stmt = $this->conn->prepare($ster_query);
            $ster_stmt->bindParam(':user_id', $clinic_user_id);
            $ster_stmt->bindParam(':clinic_name', $clinic_name);
            $ster_stmt->execute();
            $sterilizations = $ster_stmt->fetchAll(PDO::FETCH_ASSOC);

            $pets_query = "SELECT p.*, COUNT(DISTINCT vr.id) as vaccination_count
                           FROM pets p
                           LEFT JOIN vaccination_records vr ON p.id = vr.pet_id 
                               AND vr.administered_by = :user_id
                           WHERE p.is_active = 1
                           GROUP BY p.id";
            $pets_stmt = $this->conn->prepare($pets_query);
            $pets_stmt->bindParam(':user_id', $clinic_user_id);
            $pets_stmt->execute();
            $pets = $pets_stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'clinic_name' => $clinic_name,
                'vaccination_records' => $vaccinations,
                'deworming_records' => $dewormings,
                'sterilization_records' => $sterilizations,
                'pets' => $pets
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load dashboard: ' . $e->getMessage()]);
        }
    }

    // ─── GET /clinics/records ─────────────────────────────────────────────────
    public function records() {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);
        $clinic_user_id = $user_data['user_id'];

        try {
            $clinic_query = "SELECT clinic_name FROM private_clinics WHERE user_id = :user_id";
            $clinic_stmt = $this->conn->prepare($clinic_query);
            $clinic_stmt->bindParam(':user_id', $clinic_user_id);
            $clinic_stmt->execute();
            $clinic = $clinic_stmt->fetch(PDO::FETCH_ASSOC);
            $clinic_name = $clinic ? $clinic['clinic_name'] : 'City Vet Muntinlupa';

            $show_trash = isset($_GET['trash']) && $_GET['trash'] === '1';
            $trash_filter_vr = $show_trash ? "AND vr.deleted_at IS NOT NULL" : "AND vr.deleted_at IS NULL";
            $trash_filter_dr = $show_trash ? "AND dr.deleted_at IS NOT NULL" : "AND dr.deleted_at IS NULL";
            $trash_filter_sr = $show_trash ? "AND sr.deleted_at IS NOT NULL" : "AND sr.deleted_at IS NULL";

            // ?with_inactive=1 → return all records; the page filters by record_status
            if (isset($_GET['with_inactive']) && $_GET['with_inactive'] === '1') {
                $trash_filter_vr = $trash_filter_dr = $trash_filter_sr = '';
            }

            $vac_stmt = $this->conn->prepare("
                SELECT vr.*, p.name as pet_name, p.registration_number, p.species,
                       COALESCE(ci.item_name, vt.name) as vaccine_name, " . vaccination_status_sql('vr') . " as record_status,
                       CASE WHEN u.role = 'private_clinic' THEN pc.clinic_name
                            ELSE 'City Vet Muntinlupa' END as recorded_by,
                       CASE WHEN vr.administered_by = :user_id THEN 1 ELSE 0 END as is_mine
                FROM vaccination_records vr
                JOIN pets p ON vr.pet_id = p.id
                LEFT JOIN vaccination_types vt ON vr.vaccination_type_id = vt.id
                LEFT JOIN clinic_inventory ci ON vr.clinic_item_id = ci.id
                JOIN users u ON vr.administered_by = u.id
                LEFT JOIN private_clinics pc ON u.id = pc.user_id
                WHERE 1=1 $trash_filter_vr
                ORDER BY vr.vaccination_date DESC
            ");
            $vac_stmt->bindParam(':user_id', $clinic_user_id, PDO::PARAM_INT);
            $vac_stmt->execute();
            $vaccinations = $vac_stmt->fetchAll(PDO::FETCH_ASSOC);

            $dew_stmt = $this->conn->prepare("
                SELECT dr.*, p.name as pet_name, p.registration_number, p.species,
                       COALESCE(ci.item_name, dt.name) as deworming_name, " . deworming_status_sql('dr') . " as record_status,
                       CASE WHEN u.role = 'private_clinic' THEN pc.clinic_name
                            ELSE 'City Vet Muntinlupa' END as recorded_by,
                       CASE WHEN dr.administered_by = :user_id THEN 1 ELSE 0 END as is_mine
                FROM deworming_records dr
                JOIN pets p ON dr.pet_id = p.id
                LEFT JOIN deworming_types dt ON dr.deworming_type_id = dt.id
                LEFT JOIN clinic_inventory ci ON dr.clinic_item_id = ci.id
                JOIN users u ON dr.administered_by = u.id
                LEFT JOIN private_clinics pc ON u.id = pc.user_id
                WHERE 1=1 $trash_filter_dr
                ORDER BY dr.deworming_date DESC
            ");
            $dew_stmt->bindParam(':user_id', $clinic_user_id, PDO::PARAM_INT);
            $dew_stmt->execute();
            $dewormings = $dew_stmt->fetchAll(PDO::FETCH_ASSOC);

            $ster_stmt = $this->conn->prepare("
                SELECT sr.*, p.name as pet_name, p.registration_number, p.species,
                       CASE WHEN u.role = 'private_clinic' THEN pc.clinic_name
                            ELSE 'City Vet Muntinlupa' END as recorded_by,
                       CASE WHEN sr.administered_by = :user_id THEN 1 ELSE 0 END as is_mine,
                       CASE WHEN sr.deleted_at IS NULL THEN 'active' ELSE 'archived' END as record_status
                FROM sterilization_records sr
                JOIN pets p ON sr.pet_id = p.id
                JOIN users u ON sr.administered_by = u.id
                LEFT JOIN private_clinics pc ON u.id = pc.user_id
                WHERE 1=1 $trash_filter_sr
                ORDER BY sr.sterilization_date DESC
            ");
            $ster_stmt->bindParam(':user_id', $clinic_user_id, PDO::PARAM_INT);
            $ster_stmt->execute();
            $sterilizations = $ster_stmt->fetchAll(PDO::FETCH_ASSOC);

            $vac_types_query = "SELECT * FROM vaccination_types ORDER BY name ASC";
            $vac_types_stmt = $this->conn->prepare($vac_types_query);
            $vac_types_stmt->execute();
            $vaccination_types = $vac_types_stmt->fetchAll(PDO::FETCH_ASSOC);

            $dew_types_query = "SELECT * FROM deworming_types WHERE is_active = 1 ORDER BY name ASC";
            $dew_types_stmt = $this->conn->prepare($dew_types_query);
            $dew_types_stmt->execute();
            $deworming_types = $dew_types_stmt->fetchAll(PDO::FETCH_ASSOC);

            $pets_query = "SELECT p.*, CONCAT(po.first_name, ' ', po.last_name) as owner_name
                           FROM pets p
                           JOIN pet_owners po ON p.owner_id = po.id
                           WHERE p.is_active = 1
                           ORDER BY p.name ASC";
            $pets_stmt = $this->conn->prepare($pets_query);
            $pets_stmt->execute();
            $pets = $pets_stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'clinic_name' => $clinic_name,
                'vaccination_records' => $vaccinations,
                'deworming_records' => $dewormings,
                'sterilization_records' => $sterilizations,
                'vaccination_types' => $vaccination_types,
                'deworming_types' => $deworming_types,
                'pets' => $pets
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load records: ' . $e->getMessage()]);
        }
    }

    // ─── PUT /clinics/records/update/:id ─────────────────────────────────────
    public function updateRecord($id, $type) {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);
        $clinic_user_id = $user_data['user_id'];

        $data = json_decode(file_get_contents("php://input"), true);

        try {
            if ($type === 'vaccination') {
                $check = $this->conn->prepare("SELECT administered_by, clinic_batch_id, next_due_date FROM vaccination_records WHERE id = :id");
                $check->bindParam(':id', $id);
                $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only edit your own clinic records.']);
                    return;
                }

                $new_batch_id  = isset($data['clinic_batch_id']) && $data['clinic_batch_id'] !== '' ? intval($data['clinic_batch_id']) : null;
                $old_batch_id  = $record['clinic_batch_id'] ? intval($record['clinic_batch_id']) : null;
                $clinic_item_id = isset($data['clinic_item_id']) && $data['clinic_item_id'] !== '' ? intval($data['clinic_item_id']) : null;

                // Restore old batch stock if batch changed
                if ($old_batch_id && $new_batch_id && $old_batch_id !== $new_batch_id) {
                    $this->conn->prepare(
                        "UPDATE clinic_inventory_batches SET quantity = quantity + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
                    )->execute([':id' => $old_batch_id]);
                }

                $next_due  = isset($data['next_due_date'])     && $data['next_due_date']     !== '' ? $data['next_due_date']     : null;
                $vet_name  = isset($data['veterinarian_name']) && $data['veterinarian_name'] !== '' ? $data['veterinarian_name'] : null;
                $weight    = isset($data['weight'])            && $data['weight']            !== '' ? $data['weight']            : null;
                $notes     = isset($data['notes'])             && $data['notes']             !== '' ? $data['notes']             : null;

                $stmt = $this->conn->prepare(
                    "UPDATE vaccination_records
                     SET clinic_item_id = :ci, clinic_batch_id = :cb,
                         vaccination_date = :vd, next_due_date = :ndd,
                         veterinarian_name = :vn, weight = :w, dosage = :dos, notes = :n,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND administered_by = :user_id"
                );
                $stmt->bindValue(':ci',  $clinic_item_id, PDO::PARAM_INT);
                $stmt->bindValue(':cb',  $new_batch_id,   PDO::PARAM_INT);
                $stmt->bindValue(':vd',  $data['vaccination_date']);
                $stmt->bindValue(':dos', !empty($data['dosage']) ? $data['dosage'] : null);
                $stmt->bindValue(':ndd', $next_due);
                $stmt->bindValue(':vn',  $vet_name);
                $stmt->bindValue(':w',   $weight);
                $stmt->bindValue(':n',   $notes);
                $stmt->bindValue(':id',  $id, PDO::PARAM_INT);
                $stmt->bindValue(':user_id', $clinic_user_id, PDO::PARAM_INT);
                $stmt->execute();

            } elseif ($type === 'deworming') {
                $check = $this->conn->prepare("SELECT administered_by, batch_id, next_due_date FROM deworming_records WHERE id = :id");
                $check->bindParam(':id', $id);
                $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only edit your own clinic records.']);
                    return;
                }

                $new_batch_id  = isset($data['batch_id']) && $data['batch_id'] !== '' ? intval($data['batch_id']) : null;
                $old_batch_id  = $record['batch_id'] ? intval($record['batch_id']) : null;
                $clinic_item_id = isset($data['clinic_item_id']) && $data['clinic_item_id'] !== '' ? intval($data['clinic_item_id']) : null;

                // Restore old batch stock if batch changed
                if ($old_batch_id && $new_batch_id && $old_batch_id !== $new_batch_id) {
                    $this->conn->prepare(
                        "UPDATE clinic_inventory_batches SET quantity = quantity + 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
                    )->execute([':id' => $old_batch_id]);
                }

                $next_due  = isset($data['next_due_date'])     && $data['next_due_date']     !== '' ? $data['next_due_date']     : null;
                $vet_name  = isset($data['veterinarian_name']) && $data['veterinarian_name'] !== '' ? $data['veterinarian_name'] : null;
                $weight    = isset($data['weight'])            && $data['weight']            !== '' ? $data['weight']            : null;
                $dosage    = isset($data['dosage'])            && $data['dosage']            !== '' ? $data['dosage']            : null;
                $notes     = isset($data['notes'])             && $data['notes']             !== '' ? $data['notes']             : null;

                $stmt = $this->conn->prepare(
                    "UPDATE deworming_records
                     SET clinic_item_id = :ci, batch_id = :cb,
                         deworming_date = :dd, next_due_date = :ndd,
                         veterinarian_name = :vn, weight = :w, dosage = :dos, notes = :n,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND administered_by = :user_id"
                );
                $stmt->bindValue(':ci',  $clinic_item_id, PDO::PARAM_INT);
                $stmt->bindValue(':cb',  $new_batch_id,   PDO::PARAM_INT);
                $stmt->bindValue(':dd',  $data['deworming_date']);
                $stmt->bindValue(':ndd', $next_due);
                $stmt->bindValue(':vn',  $vet_name);
                $stmt->bindValue(':w',   $weight);
                $stmt->bindValue(':dos', $dosage);
                $stmt->bindValue(':n',   $notes);
                $stmt->bindValue(':id',  $id, PDO::PARAM_INT);
                $stmt->bindValue(':user_id', $clinic_user_id, PDO::PARAM_INT);
                $stmt->execute();

            } elseif ($type === 'sterilization') {
                $check = $this->conn->prepare("SELECT administered_by FROM sterilization_records WHERE id = :id");
                $check->bindParam(':id', $id);
                $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only edit your own clinic records.']);
                    return;
                }

                $vet_name = isset($data['veterinarian_name']) && $data['veterinarian_name'] !== '' ? $data['veterinarian_name'] : null;
                $weight   = isset($data['weight'])            && $data['weight']            !== '' ? $data['weight']            : null;

                $stmt = $this->conn->prepare(
                    "UPDATE sterilization_records
                     SET sterilization_date = :sd, veterinarian_name = :vn, weight = :w,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND administered_by = :user_id"
                );
                $stmt->bindValue(':sd', $data['sterilization_date']);
                $stmt->bindValue(':vn', $vet_name);
                $stmt->bindValue(':w',  $weight);
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->bindValue(':user_id', $clinic_user_id, PDO::PARAM_INT);
                $stmt->execute();
            }

            echo json_encode(['success' => true, 'message' => 'Record updated successfully.']);
            
            // Email the owner if the next session date changed
            if (in_array($type, ['vaccination', 'deworming'], true)) {
                try {
                    require_once dirname(__DIR__) . '/services/ReminderService.php';
                    (new ReminderService())->sendNextSessionRescheduled($type, $id, $record['next_due_date'] ?? null);
                } catch (Exception $e) {
                    error_log("ClinicController: next-session email error - " . $e->getMessage());
                }
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Update failed: ' . $e->getMessage()]);
        }
    }
    // ─── DELETE /clinics/records/delete/:id/:type ─────────────────────────────
    public function deleteRecord($id, $type) {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);
        $clinic_user_id = $user_data['user_id'];

        try {
            if ($type === 'vaccination') {
                $check = $this->conn->prepare("SELECT administered_by, clinic_batch_id FROM vaccination_records WHERE id = :id");
                $check->bindParam(':id', $id); $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only delete your own clinic records.']);
                    return;
                }
                $stmt = $this->conn->prepare("DELETE FROM vaccination_records WHERE id = :id AND administered_by = :user_id");
                $stmt->bindParam(':id', $id);
                $stmt->bindParam(':user_id', $clinic_user_id);
                $stmt->execute();

                // Restore clinic vaccine batch stock
                if (!empty($record['clinic_batch_id'])) {
                    $this->conn->prepare(
                        "UPDATE clinic_inventory_batches SET quantity = quantity + 1,
                         updated_at = CURRENT_TIMESTAMP WHERE id = :batch_id"
                    )->execute([':batch_id' => $record['clinic_batch_id']]);
                }
            } elseif ($type === 'deworming') {
                $check = $this->conn->prepare("SELECT administered_by, batch_id FROM deworming_records WHERE id = :id");
                $check->bindParam(':id', $id); $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only delete your own clinic records.']);
                    return;
                }
                $stmt = $this->conn->prepare("DELETE FROM deworming_records WHERE id = :id AND administered_by = :user_id");
                $stmt->bindParam(':id', $id);
                $stmt->bindParam(':user_id', $clinic_user_id);
                $stmt->execute();

                // Restore clinic dewormer batch stock
                if (!empty($record['batch_id'])) {
                    $this->conn->prepare(
                        "UPDATE clinic_inventory_batches SET quantity = quantity + 1,
                         updated_at = CURRENT_TIMESTAMP WHERE id = :batch_id"
                    )->execute([':batch_id' => $record['batch_id']]);
                }
            } elseif ($type === 'sterilization') {
                $check = $this->conn->prepare("SELECT administered_by FROM sterilization_records WHERE id = :id");
                $check->bindParam(':id', $id); $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only delete your own clinic records.']);
                    return;
                }
                // Also un-mark pet as sterilized
                $pet_stmt = $this->conn->prepare("SELECT pet_id FROM sterilization_records WHERE id = :id");
                $pet_stmt->bindParam(':id', $id); $pet_stmt->execute();
                $pet_data = $pet_stmt->fetch(PDO::FETCH_ASSOC);

                $stmt = $this->conn->prepare("DELETE FROM sterilization_records WHERE id = :id AND administered_by = :user_id");
                $stmt->bindParam(':id', $id);
                $stmt->bindParam(':user_id', $clinic_user_id);
                $stmt->execute();

                if ($pet_data) {
                    $up = $this->conn->prepare("UPDATE pets SET sterilized = 0, sterilized_by = NULL, sterilization_date = NULL WHERE id = :pet_id");
                    $up->bindParam(':pet_id', $pet_data['pet_id']);
                    $up->execute();
                }
            } elseif ($type === 'microchip') {
                $check = $this->conn->prepare("SELECT administered_by, pet_id, clinic_batch_id FROM microchip_records WHERE id = :id");
                $check->bindParam(':id', $id); $check->execute();
                $record = $check->fetch(PDO::FETCH_ASSOC);
                if (!$record || $record['administered_by'] != $clinic_user_id) {
                    http_response_code(403);
                    echo json_encode(['error' => 'You can only delete your own clinic records.']);
                    return;
                }
                $stmt = $this->conn->prepare("DELETE FROM microchip_records WHERE id = :id AND administered_by = :user_id");
                $stmt->bindParam(':id', $id);
                $stmt->bindParam(':user_id', $clinic_user_id);
                $stmt->execute();

                // Restore clinic microchip batch stock
                if (!empty($record['clinic_batch_id'])) {
                    $this->conn->prepare(
                        "UPDATE clinic_inventory_batches SET quantity = quantity + 1,
                         updated_at = CURRENT_TIMESTAMP WHERE id = :batch_id"
                    )->execute([':batch_id' => $record['clinic_batch_id']]);
                }

                $up = $this->conn->prepare("UPDATE pets SET microchip_number = NULL WHERE id = :pet_id");
                $up->bindParam(':pet_id', $record['pet_id']);
                $up->execute();
            }

            echo json_encode(['success' => true, 'message' => 'Record deleted successfully.']);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Delete failed: ' . $e->getMessage()]);
        }
    }

    public function softDeleteRecord($id, $type) {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);
        $clinic_user_id = $user_data['user_id'];

        try {
            $tables = [
                'vaccination'   => 'vaccination_records',
                'deworming'     => 'deworming_records',
                'sterilization' => 'sterilization_records',
                'microchip'     => 'microchip_records',
            ];

            if (!isset($tables[$type])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid record type']);
                return;
            }

            $table = $tables[$type];

            $check = $this->conn->prepare("SELECT administered_by FROM `$table` WHERE id = :id");
            $check->bindParam(':id', $id);
            $check->execute();
            $record = $check->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                http_response_code(404);
                echo json_encode(['error' => 'Record not found.']);
                return;
            }

            if ((int)$record['administered_by'] !== (int)$clinic_user_id) {
                http_response_code(403);
                echo json_encode(['error' => 'You can only trash your own clinic records.']);
                return;
            }

            // Fetch pet_id separately only when needed
            $pet_id = null;
            if ($type === 'sterilization') {
                $pet_check = $this->conn->prepare("SELECT pet_id FROM sterilization_records WHERE id = :id");
                $pet_check->bindParam(':id', $id);
                $pet_check->execute();
                $pet_row = $pet_check->fetch(PDO::FETCH_ASSOC);
                $pet_id = $pet_row ? $pet_row['pet_id'] : null;
            }

            $stmt = $this->conn->prepare(
                "UPDATE `$table` SET deleted_at = CURRENT_TIMESTAMP, deleted_by = :deleted_by WHERE id = :id"
            );
            $stmt->bindParam(':deleted_by', $clinic_user_id);
            $stmt->bindParam(':id', $id);
            $stmt->execute();

            // For sterilization, un-mark pet as sterilized
            if ($type === 'sterilization' && $pet_id) {
                $up = $this->conn->prepare(
                    "UPDATE pets SET sterilized = 0, sterilized_by = NULL, sterilization_date = NULL WHERE id = :pet_id"
                );
                $up->bindParam(':pet_id', $pet_id);
                $up->execute();
            }

            echo json_encode(['success' => true, 'message' => 'Record moved to trash successfully.']);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to trash record: ' . $e->getMessage()]);
        }
    }

    // ─── PUT /clinics/records/restore/:id/:type ───────────────────────────────
    public function restoreRecord($id, $type) {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);
        $clinic_user_id = $user_data['user_id'];

        try {
            $tables = [
                'vaccination'   => 'vaccination_records',
                'deworming'     => 'deworming_records',
                'sterilization' => 'sterilization_records',
                'microchip'     => 'microchip_records',
            ];

            if (!isset($tables[$type])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid record type']);
                return;
            }

            $table = $tables[$type];

            // Only fetch sterilization-specific columns when needed
            $selectCols = $type === 'sterilization'
                ? 'administered_by, pet_id, sterilization_date, veterinarian_name'
                : 'administered_by';

            $check = $this->conn->prepare("SELECT $selectCols FROM `$table` WHERE id = :id");
            $check->bindParam(':id', $id);
            $check->execute();
            $record = $check->fetch(PDO::FETCH_ASSOC);

            if (!$record || $record['administered_by'] != $clinic_user_id) {
                http_response_code(403);
                echo json_encode(['error' => 'You can only restore your own clinic records.']);
                return;
            }

            if ($type === 'vaccination' || $type === 'deworming') {
                // Archived or missed — a missed record needs a new next due date
                $data = json_decode(file_get_contents("php://input")) ?: new stdClass();
                $plan = build_restore_update($this->conn, $type, (int) $id, $data);
                if ($plan['error']) {
                    http_response_code($plan['code']);
                    echo json_encode(['error' => $plan['error'], 'needs_new_due_date' => !empty($plan['needs_new_due_date'])]);
                    return;
                }
                $this->conn->prepare("UPDATE `$table` SET " . implode(', ', $plan['set']) . " WHERE id = :id")
                           ->execute($plan['params']);
            } else {
                $stmt = $this->conn->prepare(
                    "UPDATE `$table` SET deleted_at = NULL, deleted_by = NULL WHERE id = :id"
                );
                $stmt->bindParam(':id', $id);
                $stmt->execute();
            }

            // For sterilization, re-mark pet as sterilized
            if ($type === 'sterilization') {
                $up = $this->conn->prepare(
                    "UPDATE pets SET sterilized = 1, sterilized_by = :vet, sterilization_date = :sdate WHERE id = :pet_id"
                );
                $up->bindParam(':vet', $record['veterinarian_name']);
                $up->bindParam(':sdate', $record['sterilization_date']);
                $up->bindParam(':pet_id', $record['pet_id']);
                $up->execute();
            }

            echo json_encode(['success' => true, 'message' => 'Record restored successfully.']);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to restore record: ' . $e->getMessage()]);
        }
    }

    // ─── PUT /clinics/update/:id ──────────────────────────────────────────────
    public function update($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        $data = json_decode(file_get_contents("php://input"));

        error_log("=== CLINIC UPDATE DEBUG ===");
        error_log("ID: " . $id);
        error_log("Data: " . json_encode($data));

        try {
            // Check clinic exists
            $check_query = "SELECT u.id FROM users u
                            JOIN private_clinics pc ON u.id = pc.user_id
                            WHERE u.id = :clinic_user_id AND u.role = 'private_clinic'";
            $check_stmt = $this->conn->prepare($check_query);
            $check_stmt->bindParam(':clinic_user_id', $id);
            $check_stmt->execute();

            if ($check_stmt->rowCount() === 0) {
                http_response_code(404);
                echo json_encode(['error' => 'Clinic not found']);
                return;
            }

            $this->conn->beginTransaction();

            // ── 1. Update users table ──────────────────────────────────────
            $user_fields  = [];
            $user_params  = [':user_id' => $id];

            if (property_exists($data, 'phone')) {
                $user_fields[] = "phone = :phone";
                $user_params[':phone'] = $data->phone !== '' ? $data->phone : null;
            }
            if (property_exists($data, 'email') && !empty($data->email)) {
                $user_fields[] = "email = :email";
                $user_params[':email'] = $data->email;
            }
            if (property_exists($data, 'address')) {
                $user_fields[] = "address = :address";
                $user_params[':address'] = $data->address !== '' ? $data->address : null;
            }

            if (!empty($user_fields)) {
                $user_query = "UPDATE users SET " . implode(', ', $user_fields) . ", updated_at = CURRENT_TIMESTAMP WHERE id = :user_id";
                $user_stmt  = $this->conn->prepare($user_query);
                $user_stmt->execute($user_params);
                error_log("Users updated: " . $user_stmt->rowCount() . " rows");
            }

            // ── 2. Update private_clinics table ────────────────────────────
            $clinic_fields = [];
            $clinic_params = [':user_id' => $id];

            $string_fields = ['clinic_name', 'owner_name', 'address', 'phone', 'email', 'license_number', 'specialization'];
            foreach ($string_fields as $field) {
                if (property_exists($data, $field)) {
                    $clinic_fields[] = "$field = :$field";
                    $clinic_params[":$field"] = $data->$field !== '' ? $data->$field : null;
                }
            }

            // Handle lat/lng separately (must be numeric or null)
            if (property_exists($data, 'latitude')) {
                $clinic_fields[] = "latitude = :latitude";
                $clinic_params[':latitude'] = ($data->latitude !== null && $data->latitude !== '') ? floatval($data->latitude) : null;
            }
            if (property_exists($data, 'longitude')) {
                $clinic_fields[] = "longitude = :longitude";
                $clinic_params[':longitude'] = ($data->longitude !== null && $data->longitude !== '') ? floatval($data->longitude) : null;
            }

            if (!empty($clinic_fields)) {
                $clinic_query = "UPDATE private_clinics SET " . implode(', ', $clinic_fields) . ", updated_at = CURRENT_TIMESTAMP WHERE user_id = :user_id";
                $clinic_stmt  = $this->conn->prepare($clinic_query);
                $clinic_stmt->execute($clinic_params);
                error_log("private_clinics updated: " . $clinic_stmt->rowCount() . " rows");
            }

            $this->conn->commit();

            log_system($this->conn, $user_data['user_id'], 'account_updated', 'Updated Clinic Account', system_log_name($this->conn, $id));

            echo json_encode([
                'success' => true,
                'message' => 'Clinic updated successfully'
            ]);

        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollback();
            }
            error_log("Clinic update exception: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Clinic update failed: ' . $e->getMessage()]);
        }
    }

    // ─── DELETE /clinics/delete/:id  (soft deactivate) ───────────────────────
    public function delete($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        try {
            $this->conn->beginTransaction();

            $user_query = "UPDATE users SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND role = 'private_clinic'";
            $user_stmt = $this->conn->prepare($user_query);
            $user_stmt->bindParam(':id', $id);

            $clinic_query = "UPDATE private_clinics SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE user_id = :id";
            $clinic_stmt = $this->conn->prepare($clinic_query);
            $clinic_stmt->bindParam(':id', $id);

            if ($user_stmt->execute() && $clinic_stmt->execute() && $user_stmt->rowCount() > 0) {
                $this->conn->commit();
                log_system($this->conn, $user_data['user_id'], 'account_deactivated', 'Deactivated Clinic Account', system_log_name($this->conn, $id));
                echo json_encode([
                    'success' => true,
                    'message' => 'Clinic deactivated successfully'
                ]);
            } else {
                $this->conn->rollback();
                http_response_code(404);
                echo json_encode(['error' => 'Clinic not found']);
            }

        } catch (Exception $e) {
            $this->conn->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Clinic deactivation failed: ' . $e->getMessage()]);
        }
    }

    // ─── PUT /clinics/restore/:id ─────────────────────────────────────────────
    public function restore($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        try {
            $this->conn->beginTransaction();

            $user_query = "UPDATE users SET is_active = 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND role = 'private_clinic'";
            $user_stmt = $this->conn->prepare($user_query);
            $user_stmt->bindParam(':id', $id);

            $clinic_query = "UPDATE private_clinics SET is_active = 1, updated_at = CURRENT_TIMESTAMP WHERE user_id = :id";
            $clinic_stmt = $this->conn->prepare($clinic_query);
            $clinic_stmt->bindParam(':id', $id);

            if ($user_stmt->execute() && $clinic_stmt->execute() && $user_stmt->rowCount() > 0) {
                $this->conn->commit();
                log_system($this->conn, $user_data['user_id'], 'account_restored', 'Restored Clinic Account', system_log_name($this->conn, $id));
                echo json_encode([
                    'success' => true,
                    'message' => 'Clinic restored successfully'
                ]);
            } else {
                $this->conn->rollback();
                http_response_code(404);
                echo json_encode(['error' => 'Clinic not found']);
            }

        } catch (Exception $e) {
            $this->conn->rollback();
            http_response_code(500);
            echo json_encode(['error' => 'Clinic restoration failed: ' . $e->getMessage()]);
        }
    }

        // ─── PUT /clinics/reset-password/:id ─────────────────────────────────────
    // Resets a clinic account's password to its default (Clinicname@number)
    public function resetPassword($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }

        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        try {
            $get = $this->conn->prepare("SELECT username, created_at FROM users WHERE id = :id AND role = 'private_clinic'");
            $get->execute([':id' => $id]);
            $clinic = $get->fetch(PDO::FETCH_ASSOC);

            if (!$clinic) {
                http_response_code(404);
                echo json_encode(['error' => 'Clinic not found']);
                return;
            }

            $new_password = $this->defaultPassword($clinic['username'], $clinic['created_at']);
            $stmt = $this->conn->prepare(
                "UPDATE users SET password = :password, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND role = 'private_clinic'"
            );
            $stmt->execute([':password' => $this->auth->hashPassword($new_password), ':id' => $id]);

            log_system($this->conn, $user_data['user_id'], 'password_reset', 'Reset Clinic Password', system_log_name($this->conn, $id), 'Reset to the default password');

            echo json_encode([
                'success'  => true,
                'message'  => "Clinic password reset to $new_password",
                'password' => $new_password,
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Password reset failed: ' . $e->getMessage()]);
        }
    }

    // ─── PUT /clinics/change-password ────────────────────────────────────────────
    public function changePassword() {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['private_clinic'], $user_data);

        $data = json_decode(file_get_contents("php://input"));

        if (empty($data->current_password)) {
            http_response_code(400);
            echo json_encode(['error' => 'Current password is required']);
            return;
        }
        if (empty($data->password)) {
            http_response_code(400);
            echo json_encode(['error' => 'New password is required']);
            return;
        }

        try {
            $stmt = $this->conn->prepare("SELECT password FROM users WHERE id = :id");
            $stmt->bindParam(':id', $user_data['user_id']);
            $stmt->execute();
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !$this->auth->verifyPassword($data->current_password, $user['password'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Current password is incorrect']);
                return;
            }

            $pv = $this->auth->validatePassword($data->password);
            if (!$pv['is_valid']) {
                http_response_code(400);
                echo json_encode(['error' => 'Password does not meet requirements', 'details' => $pv['errors']]);
                return;
            }

            $hashed = $this->auth->hashPassword($data->password);
            $update = $this->conn->prepare(
                "UPDATE users SET password = :password, updated_at = CURRENT_TIMESTAMP WHERE id = :id"
            );
            $update->bindParam(':password', $hashed);
            $update->bindParam(':id', $user_data['user_id']);
            $update->execute();

            log_system($this->conn, $user_data['user_id'], 'password_changed', 'Changed Own Password');

            echo json_encode(['success' => true, 'message' => 'Password changed successfully']);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Password change failed: ' . $e->getMessage()]);
        }
    }

    // ─── GET /clinics/statistics ──────────────────────────────────────────────
    public function statistics() {
        $user_data = $this->auth->authenticate();
        $this->auth->checkRole(['super_admin', 'barangay_official'], $user_data);

        try {
            $query = "SELECT
                        COUNT(*) as total,
                        SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) as active,
                        SUM(CASE WHEN u.is_active = 0 THEN 1 ELSE 0 END) as inactive
                      FROM users u
                      JOIN private_clinics pc ON u.id = pc.user_id
                      WHERE u.role = 'private_clinic'";

            $stmt = $this->conn->prepare($query);
            $stmt->execute();
            $stats = $stmt->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'statistics' => $stats
            ]);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to get statistics: ' . $e->getMessage()]);
        }
    }
}
?>