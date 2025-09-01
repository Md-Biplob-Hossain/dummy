<?php
// File: backend/reservations/cancel.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Require any authenticated user
    require_auth();

    // Allow only POST
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Read body (form-data or JSON)
    $input = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $input = $json;
        }
    }

    $reservationId = (int)($input['reservation_id'] ?? 0);
    if ($reservationId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'সঠিক reservation_id প্রদান করুন।']);
        exit;
    }

    // Current user
    $user = $_SESSION['user'] ?? null;
    $userId = (int)($user['user_id'] ?? 0);
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // Fetch reservation to confirm ownership and current status/time
    $stmt = $conn->prepare('
        SELECT reservation_id, user_id, status,
               TIMESTAMP(reservation_date, reservation_time) AS starts_at
        FROM reservations
        WHERE reservation_id = ? AND user_id = ?
        LIMIT 1
    ');
    $stmt->bind_param('ii', $reservationId, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'রিজার্ভেশন পাওয়া যায়নি।']);
        exit;
    }

    $currentStatus = (string)$row['status'];
    $startsAt = (string)$row['starts_at'];

    // Prevent cancelling past reservations
    $stmtNow = $conn->prepare('SELECT NOW() AS now_ts');
    $stmtNow->execute();
    $nowRow = $stmtNow->get_result()->fetch_assoc();
    $stmtNow->close();
    $nowTs = (string)$nowRow['now_ts'];

    if ($startsAt <= $nowTs) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'অতীত বা চলমান স্লট বাতিল করা যাবে না।']);
        exit;
    }

    // Only pending/confirmed can be cancelled
    if (!in_array($currentStatus, ['pending','confirmed'], true)) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'এই স্ট্যাটাস বাতিল করা যাবে না।']);
        exit;
    }

    // Update with precise conditions and LIMIT 1
    $upd = $conn->prepare("
        UPDATE reservations
        SET status = 'cancelled'
        WHERE reservation_id = ? AND user_id = ?
          AND status IN ('pending','confirmed')
          AND TIMESTAMP(reservation_date, reservation_time) > NOW()
        LIMIT 1
    ");
    $upd->bind_param('ii', $reservationId, $userId);
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    if ($affected <= 0) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'বাতিল করা যায়নি (সম্ভবত শর্ত পূরণ হয়নি)।']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'রিজার্ভেশন বাতিল হয়েছে।',
        'data' => [
            'reservation_id' => $reservationId,
            'old_status'     => $currentStatus,
            'new_status'     => 'cancelled'
        ]
    ]);

} catch (mysqli_sql_exception $e) {
    error_log('reservation_cancel DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('reservation_cancel error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
