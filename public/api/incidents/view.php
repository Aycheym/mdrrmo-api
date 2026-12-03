<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: GET /api/incidents/view.php?id=5
 *
 * Retrieves one incident and its photo information.
 * Actual photo bytes are returned separately as Base64.
 */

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
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function viewResponse(int $status, array $data): void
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
// 3. HANDLE OPTIONS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==========================================
// 4. CHECK REQUEST METHOD
// ==========================================

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    viewResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// ==========================================
// 5. VALIDATE INCIDENT ID
// ==========================================

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if ($id === false || $id === null || $id < 1) {
    viewResponse(400, [
        'success' => false,
        'message' => 'A valid incident ID is required.'
    ]);
}

// ==========================================
// 6. DATABASE CONNECTION
// ==========================================

try {

    require_once dirname(_DIR_, 3) . '/src/db_connection.php';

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
    // 7. RETRIEVE INCIDENT AND PHOTO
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
            photo_data
        FROM public.emergency_incidents
        WHERE incident_id = :id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':id' => $id
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        viewResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    // ==========================================
    // 8. PROCESS PHOTO DATA
    // ==========================================

    $photoData = $incident['photo_data'] ?? null;

    $photoStored = $photoData !== null && $photoData !== '';

    // Do not return raw BYTEA data.
    unset($incident['photo_data']);

    $incident['photo_stored'] = $photoStored;

    if ($photoStored) {

        // PostgreSQL PDO BYTEA may be returned as a stream.
        if (is_resource($photoData)) {
            $photoData = stream_get_contents($photoData);
        }

        if (!is_string($photoData)) {
            throw new RuntimeException(
                'Unable to read stored incident photo.'
            );
        }

        // Return image data as Base64 for display.
        $incident['photo_base64'] = base64_encode($photoData);

        $incident['photo_data_url'] =
            'data:' .
            $incident['photo_mime_type'] .
            ';base64,' .
            base64_encode($photoData);

    } else {

        $incident['photo_base64'] = null;
        $incident['photo_data_url'] = null;
    }

    // ==========================================
    // 9. CONVERT NUMERIC FIELDS
    // ==========================================

    $incident['incident_id'] = (int) $incident['incident_id'];

    $incident['persons_affected'] =
        (int) $incident['persons_affected'];

    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {

        if (
            isset($incident[$field]) &&
            is_numeric($incident[$field])
        ) {
            $incident[$field] = (float) $incident[$field];
        }
    }

    // ==========================================
    // 10. SUCCESS RESPONSE
    // ==========================================

    viewResponse(200, [
        'success' => true,
        'message' => 'Incident details retrieved successfully.',
        'data' => $incident
    ]);

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident view API error: ' . $e->getMessage()
    );

    viewResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident details. Check the Render server logs.'
    ]);
}
