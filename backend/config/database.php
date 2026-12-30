<?php

declare(strict_types=1);

function loadEnv(string $path): void
{
    if (!file_exists($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $trimmed, 2);
        $key = trim($name);
        $val = trim($value, " \t\n\r\0\x0B\"'");

        // Let real container environment variables take precedence over .env
        if (!array_key_exists($key, $_ENV) && getenv($key) === false) {
            $_ENV[$key] = $val;
        }
    }
}

function dbEnv(string $key, string $default = ''): string
{
    if (array_key_exists($key, $_ENV) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== '') {
        return (string) $_SERVER[$key];
    }
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
}

loadEnv(__DIR__ . '/../.env');

function getDatabaseConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            dbEnv('DB_HOST', '127.0.0.1'),
            dbEnv('DB_PORT', '3306'),
            dbEnv('DB_NAME', 'orpheus_db')
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $sslEnabled = strtolower(dbEnv('DB_SSL', 'false')) === 'true';
        $sslCa = dbEnv('DB_SSL_CA');

        if ($sslEnabled || $sslCa !== '') {
            $caPath = $sslCa !== '' ? $sslCa : '/etc/ssl/certs/ca-certificates.crt';
            $sslCaAttr = defined('Pdo\\Mysql::ATTR_SSL_CA')
                ? constant('Pdo\\Mysql::ATTR_SSL_CA')
                : PDO::MYSQL_ATTR_SSL_CA;
            $sslVerifyAttr = defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
                ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
                : PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;

            $options[$sslCaAttr] = $caPath;
            $options[$sslVerifyAttr] = true;
        }

        $pdo = new PDO($dsn, dbEnv('DB_USER', 'root'), dbEnv('DB_PASS', ''), $options);
    }

    return $pdo;
}