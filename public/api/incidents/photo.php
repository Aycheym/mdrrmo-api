<?php
declare(strict_types=1);

/**
 * MDRRMO Incident Evidence Photo
 * GET /api/incidents/photo.php?incident_id=123
 *
 * Resolves the stored photo_path from the database and serves the image
 * from the private /var/www/uploads directory. Files are deliberately
 * outside Apache's document root, so they must not be linked directly.
 */

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Accept');

$allowedOrigins = [
    'https://mdrrmo-constituents-bmwe.hatchable.site',
    'https://mdrrmo-command-6r2z.hatchable.site'
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    exit('Method not allowed.');
}

$incidentId = filter_input(INPUT_GET, 'incident_id', FILTER_VALIDATE_INT);
if ($incidentId === false || $incidentId === null || $incidentId < 1) {
    http_response_code(400);
    exit('A valid incident_id is required.');
}

try {
    $dbHelperPath = dirname(__DIR__, 3) . '/src/db_connect.php';
    if (!is_file($dbHelperPath)) {
        throw new RuntimeException('Database helper file is missing.');
    }
    require_once $dbHelperPath;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper is unavailable.');
    }

    $pdo = getDatabaseConnection();

    // Ensure the durable evidence table exists before querying it.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS public.incident_evidence (
            incident_id BIGINT PRIMARY KEY,
            mime_type TEXT NOT NULL,
            file_name TEXT NOT NULL,
            photo_data BYTEA NOT NULL,
            uploaded_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // Preferred source: durable PostgreSQL evidence bytes.
    $evidenceStmt = $pdo->prepare(
        "SELECT mime_type, encode(photo_data, 'base64') AS photo_base64
         FROM public.incident_evidence
         WHERE incident_id = :incident_id
         LIMIT 1"
    );
    $evidenceStmt->execute([':incident_id' => $incidentId]);
    $evidence = $evidenceStmt->fetch(PDO::FETCH_ASSOC);

    if ($evidence && !empty($evidence['photo_base64'])) {
        $bytes = base64_decode((string)$evidence['photo_base64'], true);
        $mime = (string)$evidence['mime_type'];
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

        if ($bytes !== false && in_array($mime, $allowedMimes, true)) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string)strlen($bytes));
            header('Content-Disposition: inline; filename="incident-' . $incidentId . '"');
            echo $bytes;
            exit;
        }
    }
    $stmt = $pdo->prepare(
        "SELECT photo_path
         FROM public.emergency_incidents
         WHERE incident_id = :incident_id
         LIMIT 1"
    );
    $stmt->execute([':incident_id' => $incidentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || empty($row['photo_path'])) {
        http_response_code(404);
        exit('No uploaded evidence was found for this incident.');
    }

    $photoPath = (string)$row['photo_path'];

    // Only accept the exact server-generated upload path format.
    if (!preg_match(
        '~^uploads/incidents/([a-f0-9]{32})\.(jpg|png|webp|gif)$~i',
        $photoPath,
        $matches
    )) {
        http_response_code(404);
        exit('The evidence file path is invalid.');
    }

    $fileName = $matches[1] . '.' . strtolower($matches[2]);
    $filePath = dirname(__DIR__, 3) . '/uploads/incidents/' . $fileName;

    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('The uploaded evidence file is missing from server storage.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($filePath);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(415);
        exit('The evidence file is not a supported image.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($filePath));
    header('Content-Disposition: inline; filename="incident-' . $incidentId . '.' . strtolower($matches[2]) . '"');
    readfile($filePath);
    exit;
} catch (Throwable $e) {
    error_log('MDRRMO evidence photo API error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to retrieve incident evidence.');
}
