<?php

// Set PHP timezone to Philippine time.
date_default_timezone_set('Asia/Manila');

// Load private configuration outside htdocs.
$privateConfigPath = dirname(__DIR__, 3)
    . DIRECTORY_SEPARATOR
    . 'baug_private'
    . DIRECTORY_SEPARATOR
    . 'config.php';

if (!is_file($privateConfigPath)) {
    error_log('BAUG private configuration file not found.');

    http_response_code(500);

    exit('The system is temporarily unavailable. Please try again later.');
}

$config = require $privateConfigPath;

$dbConfig = $config['database'] ?? [];

$host = $dbConfig['host'];
$dbname = $dbConfig['dbname'];
$username = $dbConfig['username'];
$password = $dbConfig['password'];

try {

    $pdo = new PDO(
        "mysql:host={$host};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false
        ]
    );

    // Set MySQL session timezone to Philippine time (UTC+8).
    $pdo->exec("SET time_zone = '+08:00'");

} catch (PDOException $e) {

    error_log(
        "BAUG database connection error: " . $e->getMessage()
    );

    http_response_code(500);

    exit(
        "The system is temporarily unavailable. Please try again later."
    );
}