<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Inserts an emergency report into public.emergency_incidents.
 * Builds the PostGIS geom value from longitude/latitude and saves
 * the optional photo, storing its relative path in photo_path.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-bmwe.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// Declared before try so the catch block can remove a saved photo.
$savedPhotoFile = null;

try {
    $dbHelperPath = dirname(__DIR__, 3) . '/src/db_connect.php';
    if (!is_file($dbHelperPath)) {
        throw new RuntimeException('Database helper file was not found at /var/www/src/db_connect.php.');
    }
    require_once $dbHelperPath;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
    }

    // The frontend submits FormData.
    $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, ['success' => false, 'message' => 'Please select a valid emergency type.']);
    }

    if ($description === '') {
        respond(422, ['success' => false, 'message' => 'Please describe the emergency.']);
    }

    if (strlen($description) > 5000) {
        respond(422, ['success' => false, 'message' => 'The description must not exceed 5000 characters.']);
    }

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, ['success' => false, 'message' => 'Enter a valid number of persons affected.']);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, ['success' => false, 'message' => 'Valid GPS latitude and longitude are required.']);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, ['success' => false, 'message' => 'GPS coordinates are outside the valid range.']);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, ['success' => false, 'message' => 'GPS accuracy must be a non-negative number.']);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * Optional photo: validate, then save with a random server-generated
     * name. The relative path is stored in photo_path.
     */
    $photoPath = null;
    $photoMime = null;
    $photoBytes = null;

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, ['success' => false, 'message' => 'The photo upload failed. Please try again.']);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, ['success' => false, 'message' => 'The photo must not exceed 5 MB.']);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif'
        ];

        if (!isset($extensions[$mime])) {
            respond(422, ['success' => false, 'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.']);
        }

        // Keep the original image bytes in PostgreSQL as durable evidence storage.
        // The Render container filesystem is ephemeral, so local files alone are unsafe.
        $photoMime = $mime;
        $photoBytes = file_get_contents($_FILES['photo']['tmp_name']);
        if ($photoBytes === false) {
            throw new RuntimeException('Could not read uploaded photo bytes.');
        }

        // Store a local copy as a best-effort cache; PostgreSQL is the durable source.
        $uploadDir = dirname(__DIR__, 3) . '/uploads/incidents';

        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
            throw new RuntimeException('Could not create upload directory.');
        }

        // Never use the client's filename.
        $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        $target = $uploadDir . '/' . $fileName;

        if (!move_uploaded_file($_FILES['photo']['tmp_name'], $target)) {
            throw new RuntimeException('Could not save uploaded photo.');
        }

        $savedPhotoFile = $target;
        $photoPath = 'uploads/incidents/' . $fileName;
    }

    $pdo = getDatabaseConnection();

    // Durable evidence store. The Render container filesystem is not persistent.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS public.incident_evidence (
            incident_id BIGINT PRIMARY KEY,
            mime_type TEXT NOT NULL,
            file_name TEXT NOT NULL,
            photo_data BYTEA NOT NULL,
            uploaded_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // geom is NOT NULL: ST_MakePoint takes longitude first, then latitude.
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            photo_path,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(
                    CAST(:geom_longitude AS double precision),
                    CAST(:geom_latitude AS double precision)
                ),
                4326
            ),
            :description,
            :persons_affected,
            :photo_path,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':photo_path' => $photoPath
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException('The database did not return the newly created incident.');
    }

    // Store image bytes in PostgreSQL so they survive container restarts and deploys.
    if ($photoBytes !== null && $photoMime !== null && $photoPath !== null) {
        $evidenceStmt = $pdo->prepare(
            "INSERT INTO public.incident_evidence
                (incident_id, mime_type, file_name, photo_data)
             VALUES (:incident_id, :mime_type, :file_name, :photo_data)
             ON CONFLICT (incident_id) DO UPDATE SET
                mime_type = EXCLUDED.mime_type,
                file_name = EXCLUDED.file_name,
                photo_data = EXCLUDED.photo_data,
                uploaded_at = CURRENT_TIMESTAMP"
        );
        $evidenceStmt->bindValue(':incident_id', (int)$incident['incident_id'], PDO::PARAM_INT);
        $evidenceStmt->bindValue(':mime_type', $photoMime, PDO::PARAM_STR);
        $evidenceStmt->bindValue(':file_name', basename($photoPath), PDO::PARAM_STR);
        $evidenceStmt->bindValue(':photo_data', $photoBytes, PDO::PARAM_LOB);
        $evidenceStmt->execute();
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reference_number' => 'MDRRMO-' . date('Y') . '-' . str_pad((string)$incident['incident_id'], 6, '0', STR_PAD_LEFT),
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {
    if ($savedPhotoFile !== null && is_file($savedPhotoFile)) {
        @unlink($savedPhotoFile);
    }

    // Keep detailed errors in Render logs, not in the public response.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
