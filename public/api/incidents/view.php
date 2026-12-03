<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Single incident API
 *
 * GET /api/incidents/view.php?id=123
 */

header('Content-Type: application/json; charset=utf-8');
$allowedOrigin = 'https://mdrrmo-constituents-bmwe.hatchable.site';
if (($_SERVER['HTTP_ORIGIN'] ?? '') === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
}
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentViewResponse(int $statusCode, array $payload): never
{
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentViewResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve an incident.'
    ]);
}

try {
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

    if ($id === false || $id === null || $id < 1) {
        mdrrmoIncidentViewResponse(400, [
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
    }

    $dbHelperPath = dirname(__DIR__, 3) . '/src/db_connect.php';
    if (!is_file($dbHelperPath)) {
        throw new RuntimeException('Database helper file was not found at /var/www/src/db_connect.php.');
    }
    require_once $dbHelperPath;

    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare('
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
            updated_at
        FROM public.emergency_incidents
        WHERE incident_id = :id
    ');

    $stmt->execute([':id' => $id]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        mdrrmoIncidentViewResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    $incident['incident_id'] = (int)$incident['incident_id'];
    $incidentYear = !empty($incident['reported_at'])
        ? date('Y', strtotime((string)$incident['reported_at']))
        : date('Y');
    $incident['reference_number'] = 'MDRRMO-' . $incidentYear . '-' .
        str_pad((string)$incident['incident_id'], 6, '0', STR_PAD_LEFT);

    if (isset($incident['persons_affected']) && is_numeric($incident['persons_affected'])) {
        $incident['persons_affected'] = (int)$incident['persons_affected'];
    }

    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
        if (isset($incident[$field]) && is_numeric($incident[$field])) {
            $incident[$field] = (float)$incident[$field];
        }
    }

    mdrrmoIncidentViewResponse(200, [
        'success' => true,
        'data' => $incident
    ]);

} catch (Throwable $e) {
    // Technical details stay in the Render logs, not the public response.
    error_log('MDRRMO incident view API error: ' . $e->getMessage());

    mdrrmoIncidentViewResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve the incident. Check the Render server logs.'
    ]);
}
