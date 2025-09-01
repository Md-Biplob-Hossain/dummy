<?php
// File: backend/auth/logout.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

// Always start session before manipulating it
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// 1) Clear all session variables
$_SESSION = [];

// 2) Delete the session cookie if cookies are used
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    // Expire the cookie in the past using the same params
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// 3) Destroy the session data on the server
session_destroy();

// Optionally, prevent caching of this response
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

echo json_encode([
    'success' => true,
    'message' => 'লগআউট সম্পন্ন হয়েছে।'
]);
