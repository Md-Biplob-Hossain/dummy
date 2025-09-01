<?php
// File: backend/auth/register.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

$errors = [];

try {
    // Include DB connection
    require_once __DIR__ . '/../../config.php';

    // Allow only POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // ✅ JSON body থেকে ডেটা আনা
    if (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        $rawData = file_get_contents("php://input");
        $json = json_decode($rawData, true) ?? [];
        $_POST = array_merge($_POST, $json);
    }

    // Collect inputs
    $name     = trim($_POST['name'] ?? '');
    $emailRaw = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    // Validations
    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $errors['name'] = 'নাম 2-100 অক্ষরের মধ্যে দিন।';
    }

    $email = filter_var($emailRaw, FILTER_SANITIZE_EMAIL);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        $errors['email'] = 'ইমেইল ফরম্যাট সঠিক নয় বা খুব বড়।';
    }

    if ($phone !== '' && mb_strlen($phone) > 20) {
        $errors['phone'] = 'ফোন নম্বর খুব বড় (সর্বোচ্চ 20 অক্ষর)।';
    }

    if (mb_strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        $errors['password'] = 'পাসওয়ার্ড কমপক্ষে 8 অক্ষর, অন্তত 1টি বর্ণ এবং 1টি সংখ্যা থাকতে হবে।';
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Check duplicate email
    $stmt = $conn->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->store_result();
    if ($stmt->num_rows > 0) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'এই ইমেইল দিয়ে আগে থেকেই অ্যাকাউন্ট আছে।']);
        exit;
    }
    $stmt->close();

    // Insert user
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('INSERT INTO users (name, email, phone, password) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('ssss', $name, $email, $phone, $passwordHash);
    $stmt->execute();

    echo json_encode([
        'success' => true,
        'message' => 'রেজিস্ট্রেশন সম্পন্ন হয়েছে।',
        'data' => [
            'user_id' => $conn->insert_id,
            'name'    => $name,
            'email'   => $email,
            'role'    => 'user'
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    if (isset($e->errno) && (int)$e->errno === 1062) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'এই ইমেইল দিয়ে আগে থেকেই অ্যাকাউন্ট আছে।']);
        exit;
    }
    error_log('Register error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি। পরে আবার চেষ্টা করুন।']);
}
