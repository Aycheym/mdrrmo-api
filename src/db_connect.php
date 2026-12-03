<?php
declare(strict_types=1);

function getDatabaseConnection(): PDO
{
    $databaseUrl = getenv('DATABASE_URL');

    if (!$databaseUrl) {
        throw new RuntimeException(
            'DATABASE_URL environment variable is not configured.'
        );
    }

    $database = parse_url($databaseUrl);

    if ($database === false) {
        throw new RuntimeException('Invalid DATABASE_URL.');
    }

    $host = $database['host'] ?? '';
    $port = $database['port'] ?? 5432;
    $dbname = ltrim($database['path'] ?? '', '/');
    $username = urldecode($database['user'] ?? '');
    $password = urldecode($database['pass'] ?? '');

    if (!$host || !$dbname || !$username) {
        throw new RuntimeException('Incomplete database connection details.');
    }

    $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
}
