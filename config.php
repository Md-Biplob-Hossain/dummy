<?php
// File: config.php
// Purpose: Central DB connection for backend (XAMPP/MariaDB)

declare(strict_types=1);

// Ensure MySQLi throws exceptions on errors (works across PHP versions)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Local DB credentials (XAMPP defaults)
$servername = 'localhost';
$username   = 'root';
$password   = '';
$dbname     = 'restaurant_db';

try {
    // Create connection (OOP style)
    $conn = new mysqli($servername, $username, $password, $dbname);

    // Set connection charset to utf8mb4 for full Unicode (emoji) support
    if (!$conn->set_charset('utf8mb4')) {
        throw new mysqli_sql_exception('Failed to set charset to utf8mb4: ' . $conn->error);
    }

    // Optional: Verify charset in logs
    // error_log('DB Charset: ' . $conn->character_set_name());

} catch (mysqli_sql_exception $e) {
    // Log internal error without exposing details
    error_log('Database connection error: ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed.');
}
