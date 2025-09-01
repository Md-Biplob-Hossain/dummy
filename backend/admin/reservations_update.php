<?php
// File: backend/admin/reservations_update.php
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

    // Read inputs (form-data or JSON)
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
        echo json_encode(['success' => false, 'message' => 'reservation_id প্রয়োজন।']);
        exit;
    }

    // Fetch current reservation
    $stmt = $conn->prepare('SELECT reservation_id, user_id, reservation_date, reservation_time, people_count, table_type, status, special_request, created_at FROM reservations WHERE reservation_id = ? LIMIT 1');
    $stmt->bind_param('i', $reservationId);
    $stmt->execute();
    $res  = $stmt->get_result();
    $curr = $res->fetch_assoc();
    $stmt->close();

    if (!$curr) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'রিজার্ভেশন পাওয়া যায়নি।']);
        exit;
    }

    // If already cancelled, do not allow any changes
    if ($curr['status'] === 'cancelled') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'ইতিমধ্যে বাতিলকৃত রিজার্ভেশন পরিবর্তন করা যাবে না।']);
        exit;
    }

    // Collect optional fields
    $fields = [
        'reservation_date' => array_key_exists('reservation_date', $input) ? trim((string)$input['reservation_date']) : null, // Y-m-d
        'reservation_time' => array_key_exists('reservation_time', $input) ? trim((string)$input['reservation_time']) : null, // H:i
        'people_count'     => array_key_exists('people_count', $input) ? (int)$input['people_count'] : null,
        'table_type'       => array_key_exists('table_type', $input) ? trim((string)$input['table_type']) : null, // family/couple/window
        'status'           => array_key_exists('status', $input) ? trim((string)$input['status']) : null,        // pending/confirmed/cancelled
        'special_request'  => array_key_exists('special_request', $input) ? trim((string)$input['special_request']) : null,
    ];

    $errors = [];

    // Validate date (Y-m-d) within [today, today+1 year]
    if ($fields['reservation_date'] !== null) {
        $d = DateTime::createFromFormat('Y-m-d', $fields['reservation_date']);
        $valid = $d && $d->format('Y-m-d') === $fields['reservation_date'];
        if (!$valid) {
            $errors['reservation_date'] = 'তারিখ Y-m-d ফরম্যাটে দিন।';
        } else {
            $today = new DateTime('today');
            $max   = (new DateTime('today'))->add(new DateInterval('P1Y'));
            if ($d < $today || $d > $max) {
                $errors['reservation_date'] = 'তারিখ আজ থেকে ১ বছরের মধ্যে হতে হবে।';
            }
        }
    }

    // Validate time (H:i)
    if ($fields['reservation_time'] !== null) {
        $t = DateTime::createFromFormat('H:i', $fields['reservation_time']);
        $valid = $t && $t->format('H:i') === $fields['reservation_time'];
        if (!$valid) {
            $errors['reservation_time'] = 'সময় H:i ফরম্যাটে দিন (24-hour)।';
        }
    }

    // Validate people_count
    if ($fields['people_count'] !== null) {
        if ($fields['people_count'] < 1 || $fields['people_count'] > 100) {
            $errors['people_count'] = 'লোকসংখ্যা 1-100 এর মধ্যে দিন।';
        }
    }

    // Validate table_type
    if ($fields['table_type'] !== null) {
        $allowedTypes = ['family','couple','window'];
        if (!in_array($fields['table_type'], $allowedTypes, true)) {
            $errors['table_type'] = 'table_type family/couple/window হতে হবে।';
        }
    }

    // Validate status transitions
    if ($fields['status'] !== null) {
        $allowedStatus = ['pending','confirmed','cancelled'];
        if (!in_array($fields['status'], $allowedStatus, true)) {
            $errors['status'] = 'status pending/confirmed/cancelled হতে হবে।';
        }
    }

    // Validate special_request length (optional)
    if ($fields['special_request'] !== null) {
        if ($fields['special_request'] !== '' && mb_strlen($fields['special_request']) > 2000) {
            $errors['special_request'] = 'special_request সর্বোচ্চ 2000 অক্ষর।';
        }
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Determine prospective values for conflict check
    $newDate = $fields['reservation_date'] !== null ? $fields['reservation_date'] : $curr['reservation_date'];
    $newTime = $fields['reservation_time'] !== null ? $fields['reservation_time'] : $curr['reservation_time'];
    $newType = $fields['table_type']       !== null ? $fields['table_type']       : $curr['table_type'];

    // Simple slot conflict check: same date+time+table_type exists for another reservation
    $conf = $conn->prepare('SELECT COUNT(*) AS cnt FROM reservations WHERE reservation_date = ? AND reservation_time = ? AND table_type = ? AND reservation_id <> ?');
    $conf->bind_param('sssi', $newDate, $newTime, $newType, $reservationId);
    $conf->execute();
    $confRes = $conf->get_result();
    $confRow = $confRes->fetch_assoc();
    $conf->close();

    if ((int)($confRow['cnt'] ?? 0) > 0) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'একই তারিখ/সময়/টেবিল টাইপ ইতিমধ্যে বুক করা আছে।']);
        exit;
    }

    // Build dynamic UPDATE
    $updates = [];
    $params  = [];
    $types   = '';

    $whitelist = ['reservation_date','reservation_time','people_count','table_type','status','special_request'];
    foreach ($fields as $col => $val) {
        if (!in_array($col, $whitelist, true)) continue;
        if ($val === null) continue;

        if ($col === 'people_count') {
            $updates[] = 'people_count = ?';
            $params[]  = (int)$val;
            $types    .= 'i';
        } else {
            $updates[] = "$col = ?";
            $params[]  = $val === '' ? null : $val;
            $types    .= 's';
        }
    }

    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'আপডেটের জন্য কোনো ফিল্ড প্রদান করা হয়নি।']);
        exit;
    }

    // Execute UPDATE safely (LIMIT 1 as safety)
    $sql = 'UPDATE reservations SET ' . implode(', ', $updates) . ' WHERE reservation_id = ? LIMIT 1';
    $stmtU = $conn->prepare($sql);
    $types .= 'i';
    $params[] = $reservationId;

    // Dynamic bind by reference
    $refs = [];
    $refs[] = &$types;
    foreach ($params as $k => $v) {
        $refs[] = &$params[$k];
    }
    call_user_func_array([$stmtU, 'bind_param'], $refs);

    $stmtU->execute();
    $affected = $stmtU->affected_rows;
    $stmtU->close();

    // Return updated row
    $stmtR = $conn->prepare('
        SELECT r.reservation_id, r.user_id, u.name AS user_name, u.email AS user_email, u.phone AS user_phone,
               r.reservation_date, r.reservation_time, r.people_count, r.table_type, r.status, r.special_request, r.created_at
        FROM reservations r
        INNER JOIN users u ON u.user_id = r.user_id
        WHERE r.reservation_id = ? LIMIT 1
    ');
    $stmtR->bind_param('i', $reservationId);
    $stmtR->execute();
    $out = $stmtR->get_result()->fetch_assoc();
    $stmtR->close();

    echo json_encode([
        'success' => true,
        'message' => $affected > 0 ? 'রিজার্ভেশন আপডেট হয়েছে।' : 'কোনো পরিবর্তন হয়নি (ডেটা একই ছিল)।',
        'data' => [
            'reservation_id'   => (int)$out['reservation_id'],
            'user' => [
                'user_id'  => (int)$out['user_id'],
                'name'     => (string)$out['user_name'],
                'email'    => (string)$out['user_email'],
                'phone'    => (string)($out['user_phone'] ?? ''),
            ],
            'reservation_date' => (string)$out['reservation_date'],
            'reservation_time' => (string)$out['reservation_time'],
            'people_count'     => (int)$out['people_count'],
            'table_type'       => (string)$out['table_type'],
            'status'           => (string)$out['status'],
            'special_request'  => (string)($out['special_request'] ?? ''),
            'created_at'       => (string)$out['created_at'],
        ]
    ]);

} catch (mysqli_sql_exception $e) {
    error_log('reservations_update DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('reservations_update error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
