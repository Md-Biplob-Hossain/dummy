<?php
// File: backend/admin/orders_update_status.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Admin only
    require_auth(['admin']);

    // Allow POST or PATCH
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['POST', 'PATCH'], true)) {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Read input (form-data or JSON)
    $input = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $input = $json;
        }
    }

    $orderId   = (int)($input['order_id'] ?? 0);
    $newStatus = isset($input['new_status']) ? trim((string)$input['new_status']) : '';

    if ($orderId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'order_id প্রয়োজন।']);
        exit;
    }

    // Validate status against schema enum
    $allowed = ['pending','preparing','ready','completed','cancelled'];
    if (!in_array($newStatus, $allowed, true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'new_status অকার্যকর।']);
        exit;
    }

    // Fetch current order
    $stmt = $conn->prepare('SELECT order_id, status FROM orders WHERE order_id = ? LIMIT 1');
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$order) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'অর্ডার পাওয়া যায়নি।']);
        exit;
    }

    $current = (string)$order['status'];

    // If same status, no-op
    if ($current === $newStatus) {
        echo json_encode([
            'success' => true,
            'message' => 'স্ট্যাটাস আগেই সেট করা ছিল—কোনো পরিবর্তন হয়নি।',
            'data'    => ['order_id' => (int)$orderId, 'status' => $current]
        ]);
        exit;
    }

    // Final states cannot change
    $finalStates = ['completed','cancelled'];
    if (in_array($current, $finalStates, true)) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'completed/‌cancelled অর্ডারের স্ট্যাটাস পরিবর্তন করা যাবে না।']);
        exit;
    }

    // Allowed transitions map
    $transitions = [
        'pending'   => ['preparing','cancelled'],
        'preparing' => ['ready','cancelled'],
        'ready'     => ['completed','cancelled'],
        // 'completed' => [], 'cancelled' => [] handled above
    ];

    $allowedNext = $transitions[$current] ?? [];
    if (!in_array($newStatus, $allowedNext, true)) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => "এই ট্রানজিশন অনুমোদিত নয়: $current → $newStatus"
        ]);
        exit;
    }

    // Update status safely with prepared statement
    $upd = $conn->prepare('UPDATE orders SET status = ? WHERE order_id = ? LIMIT 1');
    $upd->bind_param('si', $newStatus, $orderId);
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    echo json_encode([
        'success' => true,
        'message' => $affected > 0 ? 'অর্ডার স্ট্যাটাস আপডেট হয়েছে।' : 'কোনো রো আপডেট হয়নি।',
        'data'    => [
            'order_id'   => (int)$orderId,
            'old_status' => $current,
            'new_status' => $newStatus
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('orders_update_status DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('orders_update_status error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
