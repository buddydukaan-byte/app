<?php
require_once __DIR__ . '/../vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();

$databaseUrl = $_ENV['DATABASE_URL'];
$parsed = parse_url($databaseUrl);
$host = $parsed['host'] ?? '';
$port = $parsed['port'] ?? 5432;
$dbname = ltrim($parsed['path'] ?? '', '/');
$user = $parsed['user'] ?? '';
$pass = $parsed['pass'] ?? '';

$dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
if (isset($parsed['query'])) {
    parse_str($parsed['query'], $queryParams);
    if (isset($queryParams['sslmode'])) {
        $dsn .= ";sslmode={$queryParams['sslmode']}";
    }
}

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Check if users table exists
$stmt = $pdo->query("SELECT EXISTS (SELECT FROM information_schema.tables WHERE table_name = 'users')");
$exists = $stmt->fetchColumn();
echo "Users table exists: " . ($exists ? 'YES' : 'NO') . "\n";

if (!$exists) {
    echo "Creating tables...\n";
    $sql = file_get_contents(__DIR__ . '/../database/schema.sql');
    $pdo->exec($sql);
    echo "Tables created!\n";
}