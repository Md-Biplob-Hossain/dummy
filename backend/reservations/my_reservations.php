<?php
// File: backend/reservations/my_reservations.php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=0, no-store');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';
    require_auth();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    $user = $_SESSION['user'] ?? null;
    $uid = (int)($user['user_id'] ?? 0);
    if ($uid <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    $status = trim((string)($_GET['status'] ?? ''));
    $type   = trim((string)($_GET['table_type'] ?? ''));
    $df     = trim((string)($_GET['date_from'] ?? ''));
    $dt     = trim((string)($_GET['date_to'] ?? ''));
    $page   = max(1, (int)($_GET['page'] ?? 1));
    $per    = (int)($_GET['per_page'] ?? 10);
    if ($per < 1 || $per > 50) $per = 10;
    $offset = ($page - 1) * $per;

    $where = ['user_id = ?'];
    $args  = [ &$uid ];
    $types = 'i';

    if ($status !== '') {
        $where[] = 'status = ?';
        $types  .= 's'; $args[] = &$status;
    }
    if ($type !== '') {
        $where[] = 'table_type = ?';
        $types  .= 's'; $args[] = &$type;
    }
    if ($df !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $df)) {
        $where[] = 'reservation_date >= ?';
        $types  .= 's'; $args[] = &$df;
    }
    if ($dt !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) {
        $where[] = 'reservation_date <= ?';
        $types  .= 's'; $args[] = &$dt;
    }
    $whereSql = implode(' AND ', $where);

    // Count
    $sqlCount = "SELECT COUNT(*) AS c FROM reservations WHERE $whereSql";
    $stmtC = $conn->prepare($sqlCount);
    call_user_func_array([$stmtC, 'bind_param'], array_merge([&$types], $args));
    $stmtC->execute();
    $rc = $stmtC->get_result()->fetch_assoc();
    $total = (int)($rc['c'] ?? 0);
    $stmtC->close();

    // Data with pagination (LIMIT/OFFSET)
    $sql = "
      SELECT reservation_id, reservation_date, reservation_time, people_count, table_type, status, special_request
      FROM reservations
      WHERE $whereSql
      ORDER BY reservation_date DESC, reservation_id DESC
      LIMIT ? OFFSET ?
    ";
    $types2 = $types . 'ii';
    $stmt = $conn->prepare($sql);
    $args2 = $args;
    $pp = $per; $of = $offset;
    $args2[] = &$pp; $args2[] = &$of;
    call_user_func_array([$stmt, 'bind_param'], array_merge([&$types2], $args2));
    $stmt->execute();
    $res = $stmt->get_result();

    $items = [];
    while ($r = $res->fetch_assoc()) {
        $items[] = [
            'reservation_id'   => (int)$r['reservation_id'],
            'reservation_date' => (string)$r['reservation_date'],
            'reservation_time' => substr((string)$r['reservation_time'], 0, 5),
            'people_count'     => (int)$r['people_count'],
            'table_type'       => (string)$r['table_type'],
            'status'           => (string)$r['status'],
            'special_request'  => (string)($r['special_request'] ?? '')
        ];
    }
    $stmt->close();

    $totalPages = (int)ceil($total / $per);
    echo json_encode([
        'success' => true,
        'data' => [
            'items' => $items,
            'pagination' => [
                'total' => $total,
                'page'  => $page,
                'per_page' => $per,
                'total_pages' => $totalPages
            ]
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('my_reservations DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('my_reservations error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
