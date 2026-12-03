<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 * ?status=reported
 * ?type=Flood
 * ?limit=100
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(int $statusCode, array $payload): never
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

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve incidents.'
    ]);
}

try {
    require_once __DIR__ . '/../../src/db_connect.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('getDatabaseConnection() is not defined in db_connect.php.');
    }

    $pdo = getDatabaseConnection();

    $sql = '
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
        WHERE 1 = 1
    ';

    $params = [];

    if (isset($_GET['status']) && trim((string)$_GET['status']) !== '') {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string)$_GET['status']);
    }

    if (isset($_GET['type']) && trim((string)$_GET['type']) !== '') {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string)$_GET['type']);
    }

    // Default 100, minimum 1, maximum 500.
    $requestedLimit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Return numeric fields as JSON numbers for the map and dashboard.
    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int)$incident['incident_id'];

        if (isset($incident['persons_affected']) && is_numeric($incident['persons_affected'])) {
            $incident['persons_affected'] = (int)$incident['persons_affected'];
        }

        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) {
                $incident[$field] = (float)$incident[$field];
            }
        }
    }

    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
