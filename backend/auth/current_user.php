<?php
// File: restaurent/backend/auth/current_user.php
declare(strict_types=1);

// Always return JSON
header('Content-Type: application/json; charset=utf-8');

// Prevent caching of personalized responses
// no-store নির্দেশনা ক্যাশে রেসপন্স স্টোর হতে বাধা দেয় (ব্রাউজার/প্রক্সি উভয়েই) [MDN] [8]
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    // Start or resume session before accessing $_SESSION [PHP manual] [1]
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start(); // $_SESSION পপুলেট করার জন্য সেশন আগে শুরু/রিজিউম করা আবশ্যক [4]
    }

    $isAuthed = isset($_SESSION['auth']) && $_SESSION['auth'] === true
             && isset($_SESSION['user']) && is_array($_SESSION['user']); // সেশনে অ্যাথ ফ্ল্যাগ ও ইউজার অবজেক্ট চেক [11]

    if (!$isAuthed) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    $u = $_SESSION['user'];

    echo json_encode([
        'success' => true,
        'data' => [
            'user_id' => (int)$u['user_id'],
            'name'    => (string)$u['name'],
            'email'   => (string)$u['email'],
            'phone'   => $u['phone'] !== null ? (string)$u['phone'] : null,
            'role'    => (string)$u['role']
        ]
    ]);
} catch (Throwable $t) {
    error_log('current_user error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
