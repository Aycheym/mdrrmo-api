<?php
declare(strict_types=1);

// ==========================================
// 1. CORS CONFIGURATION
// ==========================================

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-bmwe.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function jsonResponse(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// ==========================================
// 3. HANDLE OPTIONS REQUEST
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==========================================
// 4. ALLOW GET REQUEST ONLY
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// ==========================================
// 5. DATABASE CONNECTION
// ==========================================

try {

    require_once _DIR_ . '/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // ==========================================
    // 6. PAGINATION
    // ==========================================

    $limit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    $limit = ($limit === false || $limit === null)
        ? 100
        : max(1, min($limit, 500));

    $page = filter_input(
        INPUT_GET,
        'page',
        FILTER_VALIDATE_INT
    );

    $page = ($page === false || $page === null)
        ? 1
        : max(1, $page);

    $offset = ($page - 1) * $limit;

    // ==========================================
    // 7. OPTIONAL FILTERS
    // ==========================================

    $where = [];
    $params = [];

    // Filter by emergency type
    $emergencyType = trim(
        (string) ($_GET['emergency_type'] ?? '')
    );

    if ($emergencyType !== '') {
        $where[] = 'emergency_type = :emergency_type';
        $params[':emergency_type'] = $emergencyType;
    }

    // Filter by status
    $status = trim(
        (string) ($_GET['status'] ?? '')
    );

    if ($status !== '') {
        $where[] = 'status = :status';
        $params[':status'] = $status;
    }

    // Build WHERE clause
    $whereSQL = '';

    if (!empty($where)) {
        $whereSQL = ' WHERE ' . implode(' AND ', $where);
    }

    // ==========================================
    // 8. RETRIEVE INCIDENTS
    // ==========================================

    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at,
            updated_at,
            photo_path,
            photo_mime_type,
            (photo_data IS NOT NULL) AS photo_stored
        FROM public.emergency_incidents
        {$whereSQL}
        ORDER BY reported_at DESC
        LIMIT {$limit}
        OFFSET {$offset}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ==========================================
    // 9. CONVERT DATA TYPES
    // ==========================================

    foreach ($incidents as &$incident) {

        $incident['incident_id'] =
            (int) $incident['incident_id'];

        if ($incident['persons_affected'] !== null) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach ([
            'latitude',
            'longitude',
            'gps_accuracy'
        ] as $field) {

            if (
                isset($incident[$field]) &&
                $incident[$field] !== '' &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] = (float) $incident[$field];
            } else {
                $incident[$field] = null;
            }
        }

        // PostgreSQL may return boolean values as strings.
        $incident['photo_stored'] = filter_var(
            $incident['photo_stored'],
            FILTER_VALIDATE_BOOLEAN
        );
    }

    unset($incident);

    // ==========================================
    // 10. RETURN SUCCESS RESPONSE
    // ==========================================

    jsonResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'page' => $page,
        'limit' => $limit,
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    // Keep technical errors in Render logs.
    error_log(
        'MDRRMO incident list API error: ' . $e->getMessage()
    );

    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
