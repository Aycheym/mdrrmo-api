<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 *
 * Stores emergency reports and uploaded photos
 * directly in PostgreSQL using BYTEA.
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
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Accept');
header('Access-Control-Max-Age: 86400');

// ==========================================
// 2. JSON RESPONSE FUNCTION
// ==========================================

function respond(int $status, array $data): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

// ==========================================
// 5. DATABASE CONNECTION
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

} catch (Throwable $e) {

    error_log(
        'MDRRMO database connection error: ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to connect to the database.'
    ]);
}

// ==========================================
// 6. GET FORM DATA
// ==========================================

$emergencyType = trim($_POST['emergency_type'] ?? '');
$description = trim($_POST['description'] ?? '');

$personsAffected = $_POST['persons_affected'] ?? null;

$latitude = $_POST['latitude'] ?? null;
$longitude = $_POST['longitude'] ?? null;
$gpsAccuracy = $_POST['gps_accuracy'] ?? null;

// ==========================================
// 7. VALIDATE REQUIRED FIELDS
// ==========================================

if ($emergencyType === '') {
    respond(422, [
        'success' => false,
        'message' => 'Emergency type is required.'
    ]);
}

if ($description === '') {
    respond(422, [
        'success' => false,
        'message' => 'Description is required.'
    ]);
}

if (
    $personsAffected === null ||
    $personsAffected === '' ||
    !is_numeric($personsAffected) ||
    (int)$personsAffected < 0
) {
    respond(422, [
        'success' => false,
        'message' => 'Please enter a valid number of persons affected.'
    ]);
}

if (!is_numeric($latitude) || !is_numeric($longitude)) {
    respond(422, [
        'success' => false,
        'message' => 'Valid GPS latitude and longitude are required.'
    ]);
}

$latitude = (float)$latitude;
$longitude = (float)$longitude;

if ($latitude < -90 || $latitude > 90) {
    respond(422, [
        'success' => false,
        'message' => 'Latitude must be between -90 and 90.'
    ]);
}

if ($longitude < -180 || $longitude > 180) {
    respond(422, [
        'success' => false,
        'message' => 'Longitude must be between -180 and 180.'
    ]);
}

$personsAffected = (int)$personsAffected;

// Validate GPS accuracy

if ($gpsAccuracy !== null && $gpsAccuracy !== '') {

    if (!is_numeric($gpsAccuracy) || (float)$gpsAccuracy < 0) {
        respond(422, [
            'success' => false,
            'message' => 'GPS accuracy must be a valid non-negative number.'
        ]);
    }

    $gpsAccuracy = (float)$gpsAccuracy;

} else {
    $gpsAccuracy = null;
}

// ==========================================
// 8. PREPARE OPTIONAL PHOTO
// ==========================================

$photoReceived = false;
$photoStored = false;

$photoData = null;
$photoPath = null;
$photoMimeType = null;

if (
    isset($_FILES['photo']) &&
    $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
) {

    $photo = $_FILES['photo'];

    if ($photo['error'] !== UPLOAD_ERR_OK) {
        respond(400, [
            'success' => false,
            'message' => 'Photo upload failed.'
        ]);
    }

    // Maximum size: 5 MB
    $maxFileSize = 5 * 1024 * 1024;

    if (
        !isset($photo['size']) ||
        $photo['size'] <= 0 ||
        $photo['size'] > $maxFileSize
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Photo must be greater than 0 bytes and must not exceed 5 MB.'
        ]);
    }

    if (
        !is_uploaded_file($photo['tmp_name']) ||
        !is_readable($photo['tmp_name'])
    ) {
        respond(400, [
            'success' => false,
            'message' => 'Uploaded photo could not be read.'
        ]);
    }

    // Detect actual MIME type
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);

    $mimeType = $fileInfo->file($photo['tmp_name']);

    $allowedMimeTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($allowedMimeTypes[$mimeType])) {
        respond(422, [
            'success' => false,
            'message' => 'Only JPG, PNG, and WEBP photos are allowed.'
        ]);
    }

    // Verify that the uploaded file is a valid image
    $imageInfo = @getimagesize($photo['tmp_name']);

    if (
        $imageInfo === false ||
        ($imageInfo['mime'] ?? '') !== $mimeType
    ) {
        respond(422, [
            'success' => false,
            'message' => 'The uploaded file is not a valid image.'
        ]);
    }

    // Read actual image contents
    $photoData = file_get_contents($photo['tmp_name']);

    if ($photoData === false) {
        respond(500, [
            'success' => false,
            'message' => 'Unable to read the uploaded photo.'
        ]);
    }

    // Generate unique photo filename
    $extension = $allowedMimeTypes[$mimeType];

    $uniqueName = bin2hex(random_bytes(16));

    $photoPath = 'incident_' . $uniqueName . '.' . $extension;

    $photoMimeType = $mimeType;

    $photoReceived = true;
}

// ==========================================
// 9. SAVE INCIDENT AND PHOTO TO POSTGRESQL
// ==========================================

try {

    $pdo->beginTransaction();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at,
            photo_path,
            photo_data,
            photo_mime_type
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(
                    :longitude_geom,
                    :latitude_geom
                ),
                4326
            ),
            :description,
            :persons_affected,
            :status,
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP,
            :photo_path,
            :photo_data,
            :photo_mime_type
        )
        RETURNING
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
            photo_mime_type
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(':emergency_type', $emergencyType);
    $stmt->bindValue(':latitude', $latitude);
    $stmt->bindValue(':longitude', $longitude);

    $stmt->bindValue(
        ':gps_accuracy',
        $gpsAccuracy,
        $gpsAccuracy === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(':longitude_geom', $longitude);
    $stmt->bindValue(':latitude_geom', $latitude);

    $stmt->bindValue(':description', $description);
    $stmt->bindValue(':persons_affected', $personsAffected, PDO::PARAM_INT);
    $stmt->bindValue(':status', 'Pending');

    $stmt->bindValue(
        ':photo_path',
        $photoPath,
        $photoPath === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':photo_data',
        $photoData,
        $photoData === null ? PDO::PARAM_NULL : PDO::PARAM_LOB
    );

    $stmt->bindValue(
        ':photo_mime_type',
        $photoMimeType,
        $photoMimeType === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Incident record was not returned after insertion.'
        );
    }

    $pdo->commit();

    $photoStored = $photoReceived && $photoPath !== null;

    // ==========================================
    // 10. SUCCESS RESPONSE
    // ==========================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully!'
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO incident submission error: ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'An error occurred while saving the emergency report.'
    ]);
}
