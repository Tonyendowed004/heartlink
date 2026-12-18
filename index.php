
<?php
declare(strict_types=1);

session_name('heartlink_session');

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']),
    'samesite' => 'Lax'
]);

session_start();

/*
|--------------------------------------------------------------------------
| HEARTLINK DATABASE CONFIGURATION
|--------------------------------------------------------------------------
| TiDB Cloud MySQL-compatible connection.
| All credentials are supplied through Render environment variables.
*/

const APP_NAME = 'HeartLink';
const AI_LABEL = 'AI personality';

$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbPort = (int)(getenv('DB_PORT') ?: 4000);
$dbName = getenv('DB_NAME') ?: 'heartlink';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,

        // Secure TLS connection to TiDB Cloud
        PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt',
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ]);

} catch (Throwable $e) {

    // Keep detailed errors in Render logs, not on the public website
    error_log('HeartLink database connection error: ' . $e->getMessage());

    http_response_code(500);

    exit('Database connection failed. Please check the server configuration.');
}
