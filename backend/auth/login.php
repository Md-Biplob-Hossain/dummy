<?php
// File: backend/auth/login.php
// Requires: project-root/config.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    // Include DB connection
    require_once __DIR__ . '/../../config.php';

    // Allow only POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Read inputs
    $emailRaw = trim($_POST['email'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    // Basic validation
    $email = filter_var($emailRaw, FILTER_SANITIZE_EMAIL);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'সঠিক ইমেইল দিন।']);
        exit;
    }
    if ($password === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'পাসওয়ার্ড প্রয়োজন।']);
        exit;
    }

    // Lookup user by email
    $stmt = $conn->prepare('SELECT user_id, name, email, password, role FROM users WHERE email = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $user   = $result->fetch_assoc();
    $stmt->close();

    // Uniform invalid response
    $invalid = function () {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'ইমেইল বা পাসওয়ার্ড সঠিক নয়।']);
        exit;
    };

    if (!$user) {
        $invalid();
    }

    // Verify password securely
    if (!password_verify($password, $user['password'])) {
        $invalid();
    }

    // Optional: Rehash if current algo/cost changed
    if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $upd = $conn->prepare('UPDATE users SET password = ? WHERE user_id = ?');
        $upd->bind_param('si', $newHash, $user['user_id']);
        $upd->execute();
        $upd->close();
    }

    // Secure session cookie params (PHP 7.3+ accepts array options)
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // Start session and prevent fixation
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    // Regenerate ID BEFORE setting auth data, as recommended
    session_regenerate_id(true);

    // Set auth session
    $_SESSION['auth'] = true;
    $_SESSION['user'] = [
        'user_id' => (int)$user['user_id'],
        'name'    => (string)$user['name'],
        'email'   => (string)$user['email'],
        'role'    => (string)$user['role'],
        'login_at'=> time(),
    ];

    // Success response
    echo json_encode([
        'success' => true,
        'message' => 'লগইন সফল হয়েছে।',
        'data' => [
            'user_id' => (int)$user['user_id'],
            'name'    => (string)$user['name'],
            'email'   => (string)$user['email'],
            'role'    => (string)$user['role']
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('Login DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি। পরে আবার চেষ্টা করুন।']);
} catch (Throwable $t) {
    error_log('Login error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি। পরে আবার চেষ্টা করুন।']);
}
