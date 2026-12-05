<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Incident List API
 *
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 * ?emergency_type=Flood   (or ?type=Flood)
 * ?status=reported
 * ?limit=100              (1-500)
 * ?page=1
 */

// ==========================================
// 1. CORS CONFIGURATION
// ==========================================

header('Content-Type: application/json; charset=utf-8');

// Add your Command Center's origin here if it is hosted elsewhere.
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

function jsonResponse(int $status, array $data): never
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
    header('Allow: GET, OPTIONS');

    jsonResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// ==========================================
// 5. DATABASE CONNECTION
// ==========================================

try {

    // Shared helper: src/db_connect.php (two levels up from api/incidents).
    $dbHelperPath = dirname(__DIR__, 3) . '/src/db_connect.php';
    if (!is_file($dbHelperPath)) {
        throw new RuntimeException('Database helper file was not found at /var/www/src/db_connect.php.');
    }
    require_once $dbHelperPath;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function not found.'
        );
    }

    $pdo = getDatabaseConnection();

    // Create durable evidence metadata storage before calculating photo availability.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS public.incident_evidence (
            incident_id BIGINT PRIMARY KEY,
            mime_type TEXT NOT NULL,
            file_name TEXT NOT NULL,
            photo_data BYTEA NOT NULL,
            uploaded_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    // ==========================================
    // 6. PAGINATION
    // ==========================================

    $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);

    $limit = ($limit === false || $limit === null)
        ? 100
        : max(1, min($limit, 500));

    $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);

    $page = ($page === false || $page === null)
        ? 1
        : max(1, $page);

    $offset = ($page - 1) * $limit;

    // ==========================================
    // 7. OPTIONAL FILTERS
    // ==========================================

    $where = [];
    $params = [];

    // Filter by emergency type (accepts emergency_type or type).
    $emergencyType = trim(
        (string)($_GET['emergency_type'] ?? $_GET['type'] ?? '')
    );

    if ($emergencyType !== '') {
        $where[] = 'LOWER(emergency_type) = LOWER(:emergency_type)';
        $params[':emergency_type'] = $emergencyType;
    }

    // Filter by status.
    $status = trim((string)($_GET['status'] ?? ''));

    if ($status !== '') {
        $where[] = 'LOWER(status) = LOWER(:status)';
        $params[':status'] = $status;
    }

    $whereSQL = '';

    if (!empty($where)) {
        $whereSQL = ' WHERE ' . implode(' AND ', $where);
    }

    // ==========================================
    // 8. RETRIEVE INCIDENTS
    // ==========================================

    // photo_stored must reflect durable evidence bytes, not merely a stale path.
    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            photo_path,
            status,
            reported_at,
            updated_at,
            EXISTS (
                SELECT 1
                FROM public.incident_evidence evidence
                WHERE evidence.incident_id = emergency_incidents.incident_id
            ) AS photo_stored
        FROM public.emergency_incidents
        {$whereSQL}
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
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

        $incident['incident_id'] = (int)$incident['incident_id'];
        $incidentYear = !empty($incident['reported_at'])
            ? date('Y', strtotime((string)$incident['reported_at']))
            : date('Y');
        $incident['reference_number'] = 'MDRRMO-' . $incidentYear . '-' .
            str_pad((string)$incident['incident_id'], 6, '0', STR_PAD_LEFT);

        if ($incident['persons_affected'] !== null) {
            $incident['persons_affected'] =
                (int)$incident['persons_affected'];
        }

        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (
                isset($incident[$field]) &&
                $incident[$field] !== '' &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] = (float)$incident[$field];
            } else {
                $incident[$field] = null;
            }
        }

        // PostgreSQL may return booleans as strings or as real booleans.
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
