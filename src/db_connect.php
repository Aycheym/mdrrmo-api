<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Shared PostgreSQL connection helper.
 *
 * Location: src/db_connect.php
 * Used by: api/incidents/create.php, list.php, view.php
 *
 * Reads the connection from the DATABASE_URL environment variable
 * (Render provides it), e.g. postgresql://user:pass@host:5432/dbname
 * Falls back to DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD.
 */

function getDatabaseConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $url = getenv('DATABASE_URL');

    if ($url !== false && $url !== '') {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host'])) {
            throw new RuntimeException('DATABASE_URL is not a valid URL.');
        }

        $host = $parts['host'];
        $port = (string)($parts['port'] ?? 5432);
        $name = ltrim($parts['path'] ?? '', '/');
        $user = urldecode($parts['user'] ?? '');
        $pass = urldecode($parts['pass'] ?? '');
    } else {
        $host = (string)getenv('DB_HOST');
        $port = (string)(getenv('DB_PORT') ?: '5432');
        $name = (string)getenv('DB_NAME');
        $user = (string)getenv('DB_USER');
        $pass = (string)getenv('DB_PASSWORD');
    }

    if ($host === '' || $name === '' || $user === '') {
        throw new RuntimeException(
            'Database settings are missing. Set DATABASE_URL on the Render service.'
        );
    }

    // Render's external hostname requires SSL; "prefer" works for both.
    $sslMode = getenv('DB_SSLMODE') ?: 'prefer';

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
        $host,
        $port,
        $name,
        $sslMode
    );

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}
