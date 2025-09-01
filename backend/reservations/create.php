<?php
// File: backend/reservations/create.php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    require_auth(); // authenticated user required

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Accept JSON or form
    $input = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $input = $json;
        }
    }

    $date  = trim((string)($input['reservation_date'] ?? '')); // YYYY-MM-DD
    $time  = trim((string)($input['reservation_time'] ?? '')); // HH:MM
    $count = (int)($input['people_count'] ?? 0);
    $type  = trim((string)($input['table_type'] ?? ''));
    $note  = trim((string)($input['special_request'] ?? ''));

    $errors = [];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $errors['reservation_date'] = 'সঠিক তারিখ (YYYY-MM-DD) দিন।';
    }
    if (!preg_match('/^\d{2}:\d{2}$/', $time)) {
        $errors['reservation_time'] = 'সঠিক সময় (HH:MM) দিন।';
    }
    if ($count < 1 || $count > 100) {
        $errors['people_count'] = 'লোকসংখ্যা ১-১০০ এর মধ্যে দিন।';
    }
    if (!in_array($type, ['family','couple','window'], true)) {
        $errors['table_type'] = 'টেবিল টাইপ family/couple/window হতে হবে।';
    }
    if (mb_strlen($note) > 2000) {
        $errors['special_request'] = 'বিশেষ অনুরোধ সর্বোচ্চ ২০০০ অক্ষর।';
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Current user
    $user = $_SESSION['user'] ?? null;
    $uid = (int)($user['user_id'] ?? 0);
    if ($uid <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // Insert reservation (pending)
    $stmt = $conn->prepare('
        INSERT INTO reservations (user_id, reservation_date, reservation_time, people_count, table_type, special_request, status)
        VALUES (?, ?, ?, ?, ?, ?, "pending")
    ');
    $stmt->bind_param('ississ', $uid, $date, $time, $count, $type, $note);
    $stmt->execute();
    $resvId = (int)$conn->insert_id;
    $stmt->close();

    echo json_encode([
        'success' => true,
        'message' => 'রিজার্ভেশন গ্রহণ হয়েছে (pending)।',
        'data' => [
            'reservation_id' => $resvId,
            'status' => 'pending'
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('resv_create DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('resv_create error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
