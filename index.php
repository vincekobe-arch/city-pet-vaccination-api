<?php
// index.php - Main entry point for the API
// API runs on api.petunity-muntinlupacity.com

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// CORS Headers
$allowed_origins = [
    'http://localhost:3000',
    'https://city-pet-vaccination-frontend.vercel.app',
    'https://petunityph.vercel.app',
    'https://darkgoldenrod-stingray-609676.hostingersite.com',
    'https://www.petunity-muntinlupacity.com'
];

$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';

if (in_array($origin, $allowed_origins)) {
    header("Access-Control-Allow-Origin: $origin");
} else {
    header("Access-Control-Allow-Origin: https://city-pet-vaccination-frontend.vercel.app");
}

header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Max-Age: 86400");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Get the request URI and method
$request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$request_method = $_SERVER['REQUEST_METHOD'];

// Detect base path automatically (works on localhost and Hostinger)
$base_path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$uri = ($base_path !== '' && strpos($request_uri, $base_path) === 0)
    ? substr($request_uri, strlen($base_path))
    : $request_uri;

// Route to appropriate controller
try {
    // Server time (Philippine time, cannot be changed by the user's device)
    if ($uri === '/server-time') {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        date_default_timezone_set('Asia/Manila');
        echo json_encode([
            'success'   => true,
            'timestamp' => (int) round(microtime(true) * 1000),
            'datetime'  => date('Y-m-d H:i:s'),
            'timezone'  => 'Asia/Manila'
        ]);
        exit();
    }

    // Auth routes
    else if (strpos($uri, '/auth/login') === 0) {
        require_once __DIR__ . '/auth/login.php';
    }
    else if (strpos($uri, '/auth/register') === 0) {
        require_once __DIR__ . '/auth/register.php';
    }
    else if (strpos($uri, '/auth/verify-and-complete') === 0) {
        require_once __DIR__ . '/auth/verify-email.php';
    }
    else if (strpos($uri, '/auth/forgot-password') === 0) {
        require_once __DIR__ . '/auth/forgot-password.php';
    }
    else if (strpos($uri, '/auth/profile') === 0) {
        require_once __DIR__ . '/auth/profile.php';
    }
    else if (strpos($uri, '/auth/') === 0) {
        // Other auth routes
        require_once __DIR__ . '/auth/login.php';
    }
    
    // Verification routes
    else if (strpos($uri, '/verification') === 0) {
        require_once __DIR__ . '/routes/verification.php';
    }
    
    // Pet routes
    else if (strpos($uri, '/pets') === 0) {
        require_once __DIR__ . '/routes/pet.php';
    }

    else if (strpos($uri, '/owners/transfer') === 0) {
    require_once __DIR__ . '/routes/account_transfer.php';
    }
    
    // Owner routes
    else if (strpos($uri, '/owners') === 0) {
        require_once __DIR__ . '/routes/owner.php';
    }
    
    // Vaccination routes
    else if (strpos($uri, '/vaccinations') === 0) {
        require_once __DIR__ . '/routes/vaccination.php';
    }
    
    // ✅ DEWORMING ROUTES - ADDED
    else if (strpos($uri, '/dewormings') === 0) {
        require_once __DIR__ . '/routes/deworming.php';
    }
    
    // ✅ STERILIZATION ROUTES - ADDED
    else if (strpos($uri, '/sterilizations') === 0) {
        require_once __DIR__ . '/routes/sterilization.php';
    }
    
    // Vet Card routes
    else if (strpos($uri, '/vetcards') === 0) {
        require_once __DIR__ . '/routes/vetcard.php';
    }
    
    // Schedule routes
    else if (strpos($uri, '/schedules') === 0) {
        require_once __DIR__ . '/routes/schedule.php';
    }
    
    // Barangay routes
    else if (strpos($uri, '/barangays') === 0) {
        require_once __DIR__ . '/routes/barangay.php';
    }
    
    // Official routes
    else if (strpos($uri, '/officials') === 0) {
        require_once __DIR__ . '/routes/official.php';
    }
    
    // Clinic routes
    else if (strpos($uri, '/clinics') === 0 || strpos($uri, '/clinic') === 0) {
        require_once __DIR__ . '/routes/clinic.php';
    }
    
        else if (strpos($uri, '/dashboard/batch') === 0) {
        require_once __DIR__ . '/routes/dashboard_batch.php';
    }
    
    else if (strpos($uri, '/reports') === 0) {
        require_once __DIR__ . '/routes/report.php';
    }

    else if (strpos($uri, '/lost-pets') === 0) {
        require_once __DIR__ . '/routes/lost_pet.php';
    }
    
    else if (strpos($uri, '/inventory') === 0) {
        require_once __DIR__ . '/routes/inventory.php';
    }

    else if (strpos($uri, '/microchips') === 0) {
        require_once __DIR__ . '/routes/microchip.php';
    }

    else if (strpos($uri, '/walk-in-logs') === 0) {
        require_once __DIR__ . '/routes/walkin_log.php';
    }

    else if (strpos($uri, '/activity-logs') === 0) {
        require_once __DIR__ . '/routes/activity_log.php';
    }
    

    else if (strpos($uri, '/clinics') === 0) {
        require_once __DIR__ . '/routes/clinic.php';
    }

    
    else if ($uri === '/' || $uri === '' || $uri === '/index.php') {
    // Redirect browsers to the frontend
    if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'text/html')) {
        header('Location: https://www.petunity-muntinlupacity.com', true, 302);
        exit();
    }
    header('Content-Type: application/json');
    echo json_encode([
            'success' => true,
            'message' => 'City Pet & Vaccination API',
            'version' => '1.0',
            'endpoints' => [
                '/auth/login' => 'Authentication',
                '/auth/register' => 'Registration',
                '/auth/verify-and-complete' => 'Email verification',
                '/verification' => 'Email verification (standalone)',
                '/pets' => 'Pet management',
                '/owners' => 'Owner management',
                '/vaccinations' => 'Vaccination records',
                '/dewormings' => 'Deworming records',
                '/sterilizations' => 'Sterilization records',
                '/vetcards' => 'Vet cards',
                '/schedules' => 'Schedules',
                '/barangays' => 'Barangay management',
                '/officials' => 'Official management'
            ]
        ]);
    }
    
    // 404 - Route not found
    else {
        header('Content-Type: application/json');
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Route not found',
            'requested_uri' => $uri,
            'method' => $request_method,
            'available_routes' => [
                '/auth/*',
                '/verification/*',
                '/pets/*',
                '/owners/*',
                '/vaccinations/*',
                '/dewormings/*',
                '/sterilizations/*',
                '/vetcards/*',
                '/schedules/*',
                '/barangays/*',
                '/officials/*'
            ]
        ]);
    }
    
} catch (Throwable $e) {
    error_log('API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) header('Content-Type: application/json');
    $busy = strpos($e->getMessage(), 'Database connection failed') !== false;
    http_response_code($busy ? 503 : 500);
    $msg = $busy ? 'Server is busy, please try again.' : 'Server error';
    echo json_encode([
        'success' => false,
        'error'   => $msg,
        'message' => $msg
    ]);
}
?>