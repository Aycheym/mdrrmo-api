<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * Endpoint:
 * GET /api/incidents/list.php
 *
 * Optional parameters:
 * ?status=Pending
 * ?type=Flood
 * ?limit=100
 *
 * Returns photo_path and photo_mime_type.
 * Does not return photo_data.
 */

// ==========================================
// 1. HEADERS AND CORS
// ==========================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-bmwe.hatchable.site');
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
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
// 4. CHECK REQUEST METHOD
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {

    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// ==========================================
// 5. DATABASE CONNECTION
// ==========================================

try {

    $databaseFile = dirname(_DIR_, 3) . '/src/db_connection.php';

    if (
        !is_file($databaseFile) ||
        !is_readable($databaseFile)
    ) {
        throw new RuntimeException(
            'Database connection file not found.'
        );
    }

    require_once $databaseFile;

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
    // 6. BUILD SQL QUERY
    // ==========================================

    $sql = '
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

            -- Photo information
            photo_path,
            photo_mime_type,

            -- Indicates whether an actual image is stored
            (photo_data IS NOT NULL) AS photo_stored

        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    // ==========================================
    // 7. FILTER BY STATUS
    // ==========================================

    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {

        $sql .= ' AND LOWER(status) = LOWER(:status)';

        $params['status'] = trim(
            (string) $_GET['status']
        );
    }

    // ==========================================
    // 8. FILTER BY EMERGENCY TYPE
    // ==========================================

    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {

        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';

        $params['type'] = trim(
            (string) $_GET['type']
        );
    }

    // ==========================================
    // 9. PAGINATION LIMIT
    // ==========================================

    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if (
        $requestedLimit === false ||
        $requestedLimit === null
    ) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    // ==========================================
    // 10. EXECUTE QUERY
    // ==========================================

    $stmt = $pdo->prepare($sql);

    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ==========================================
    // 11. CONVERT DATABASE VALUES
    // ==========================================

    foreach ($incidents as &$incident) {

        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {

            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }

        // PostgreSQL may return boolean as string.
        $incident['photo_stored'] =
            filter_var(
                $incident['photo_stored'],
                FILTER_VALIDATE_BOOLEAN
            );
    }

    unset($incident);

    // ==========================================
    // 12. SUCCESS RESPONSE
    // ==========================================

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident list API error: ' .
        $e->getMessage()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
