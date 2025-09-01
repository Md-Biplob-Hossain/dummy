<?php
// File: backend/orders/my_orders.php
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

    // If order_id present => detail
    $orderId = (int)($_GET['order_id'] ?? 0);
    if ($orderId > 0) {
        $stmt = $conn->prepare('
          SELECT o.order_id, o.order_date, o.status, o.total_amount, o.delivery_type, o.delivery_address
          FROM orders o
          WHERE o.order_id = ? AND o.user_id = ?
          LIMIT 1
        ');
        $stmt->bind_param('ii', $orderId, $uid);
        $stmt->execute();
        $h = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$h) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'অর্ডার পাওয়া যায়নি।']);
            exit;
        }

        $stmtI = $conn->prepare('
          SELECT oi.item_id, mi.name, oi.quantity, oi.price
          FROM order_item oi
          JOIN menu_item mi ON mi.item_id = oi.item_id
          WHERE oi.order_id = ?
          ORDER BY oi.order_item_id ASC
        ');
        $stmtI->bind_param('i', $orderId);
        $stmtI->execute();
        $resI = $stmtI->get_result();

        $items = [];
        while ($r = $resI->fetch_assoc()) {
            $items[] = [
                'item_id'  => (int)$r['item_id'],
                'name'     => (string)$r['name'],
                'quantity' => (int)$r['quantity'],
                'price'    => (string)$r['price']
            ];
        }
        $stmtI->close();

        echo json_encode([
            'success' => true,
            'data' => [
                'order' => [
                    'order_id'        => (int)$h['order_id'],
                    'order_date'      => (string)$h['order_date'],
                    'status'          => (string)$h['status'],
                    'total_amount'    => (string)$h['total_amount'],
                    'delivery_type'   => (string)($h['delivery_type'] ?? ''),
                    'delivery_address'=> (string)($h['delivery_address'] ?? '')
                ],
                'items' => $items
            ]
        ]);
        exit;
    }

    // List with filters and pagination
    $status = trim((string)($_GET['status'] ?? ''));
    $per    = (int)($_GET['per_page'] ?? 10);
    $per    = ($per < 1 || $per > 50) ? 10 : $per;
    $page   = max(1, (int)($_GET['page'] ?? 1));
    $offset = ($page - 1) * $per;

    $sortBy = strtolower(trim((string)($_GET['sort_by'] ?? 'order_date')));
    $sortDir= strtolower(trim((string)($_GET['sort_dir'] ?? 'desc')));
    $sortMap = ['order_date' => 'o.order_date', 'total_amount' => 'o.total_amount', 'status' => 'o.status'];
    $dirMap  = ['asc' => 'ASC', 'desc' => 'DESC'];
    $orderCol= $sortMap[$sortBy] ?? 'o.order_date';
    $orderDir= $dirMap[$sortDir] ?? 'DESC';

    $where = ['o.user_id = ?'];
    $types = 'i';
    $args  = [ &$uid ];
    if ($status !== '') {
        $where[] = 'o.status = ?';
        $types  .= 's'; $args[] = &$status;
    }
    $whereSql = implode(' AND ', $where);

    // Count
    $stmtC = $conn->prepare("SELECT COUNT(*) AS c FROM orders o WHERE $whereSql");
    call_user_func_array([$stmtC, 'bind_param'], array_merge([&$types], $args));
    $stmtC->execute();
    $total = (int)($stmtC->get_result()->fetch_assoc()['c'] ?? 0);
    $stmtC->close();

    // Data
    $sql = "
      SELECT o.order_id, o.order_date, o.status, o.total_amount, o.delivery_type
      FROM orders o
      WHERE $whereSql
      ORDER BY $orderCol $orderDir, o.order_id $orderDir
      LIMIT ? OFFSET ?
    ";
    $types2 = $types . 'ii';
    $pp = $per; $of = $offset;
    $args2 = array_merge($args, [ &$pp, &$of ]);
    $stmt = $conn->prepare($sql);
    call_user_func_array([$stmt, 'bind_param'], array_merge([&$types2], $args2));
    $stmt->execute();
    $res = $stmt->get_result();

    $orders = [];
    while ($r = $res->fetch_assoc()) {
        $orders[] = [
            'order_id'      => (int)$r['order_id'],
            'order_date'    => (string)$r['order_date'],
            'status'        => (string)$r['status'],
            'total_amount'  => (string)$r['total_amount'],
            'delivery_type' => (string)($r['delivery_type'] ?? '')
        ];
    }
    $stmt->close();

    $totalPages = (int)ceil($total / $per);
    echo json_encode([
        'success' => true,
        'data' => [
            'orders' => $orders,
            'pagination' => [
                'total' => $total,
                'page'  => $page,
                'per_page' => $per,
                'total_pages' => $totalPages
            ]
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('my_orders DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('my_orders error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
