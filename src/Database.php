<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;

class Database
{
    private static ?PDO $instance = null;

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            // Load environment variables
            $dotenv = Dotenv::createImmutable(__DIR__ . '/../');
            $dotenv->safeLoad();

            $databaseUrl = $_ENV['DATABASE_URL'] ?? null;

            if (!$databaseUrl) {
                throw new Exception('DATABASE_URL environment variable is not set');
            }

            // Parse the DATABASE_URL
            $parsed = parse_url($databaseUrl);

            $host = $parsed['host'] ?? '';
            $port = $parsed['port'] ?? 5432;
            $dbname = ltrim($parsed['path'] ?? '', '/');
            $user = $parsed['user'] ?? '';
            $pass = $parsed['pass'] ?? '';

            // Build DSN for PostgreSQL
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";

            // Add SSL mode if present in query string
            if (isset($parsed['query'])) {
                parse_str($parsed['query'], $queryParams);
                if (isset($queryParams['sslmode'])) {
                    $dsn .= ";sslmode={$queryParams['sslmode']}";
                }
            }

            try {
                self::$instance = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                throw new Exception('Database connection failed: ' . $e->getMessage());
            }
        }

        return self::$instance;
    }

    public static function close(): void
    {
        self::$instance = null;
    }
}