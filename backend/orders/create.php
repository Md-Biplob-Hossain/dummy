<?php
// File: backend/orders/create.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php
// Purpose: Create an order with items atomically using a DB transaction.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Any authenticated user can place an order
    require_auth(); // allow ['user','admin']

    // Allow only POST
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Read input as form-data or JSON
    $input = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $input = $json;
        }
    }

    // Validate required fields
    $items = $input['items'] ?? null;
    $deliveryType = isset($input['delivery_type']) ? trim((string)$input['delivery_type']) : 'pickup';
    $deliveryAddress = isset($input['delivery_address']) ? trim((string)$input['delivery_address']) : null;

    $errors = [];

    if (!is_array($items) || empty($items)) {
        $errors['items'] = 'কমপক্ষে ১টি আইটেম দিন।';
    }

    if (!in_array($deliveryType, ['pickup','delivery'], true)) {
        $errors['delivery_type'] = 'delivery_type pickup বা delivery হতে হবে।';
    }

    if ($deliveryType === 'delivery') {
        if ($deliveryAddress === null || $deliveryAddress === '' || mb_strlen($deliveryAddress) > 255) {
            $errors['delivery_address'] = 'ডেলিভারি ঠিকানা প্রয়োজন (সর্বোচ্চ 255 অক্ষর)।';
        }
    } else {
        $deliveryAddress = null; // ensure NULL stored for pickups
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Normalize items: unique by item_id, sum quantities (limit 1..99 each)
    $map = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $iid = isset($it['item_id']) ? (int)$it['item_id'] : 0;
        $qty = isset($it['quantity']) ? (int)$it['quantity'] : 0;
        if ($iid <= 0 || $qty <= 0) continue;
        $qty = max(1, min(99, $qty));
        if (!isset($map[$iid])) $map[$iid] = 0;
        $map[$iid] += $qty;
        $map[$iid] = min(99, $map[$iid]); // cap merged qty
    }

    if (empty($map)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'সঠিক আইটেম/পরিমাণ দিন।']);
        exit;
    }

    if (count($map) > 50) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'এক অর্ডারে সর্বোচ্চ ৫০টি ভিন্ন আইটেম যোগ করা যাবে।']);
        exit;
    }

    // Current user from session
    $user = $_SESSION['user'] ?? null;
    $userId = (int)($user['user_id'] ?? 0);
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // Helper: convert DECIMAL(10,2) string to integer cents safely
    $priceToCents = function (string $p): int {
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $p, $m)) {
            throw new RuntimeException('Invalid price format: ' . $p);
        }
        $int = (int)$m;
        $frac = isset($m) ? str_pad($m, 2, '0', STR_PAD_RIGHT) : '00';
        return ($int * 100) + (int)$frac;
    };

    // Fetch items (id, name, price) from menu_item; only active=1 available
    $itemIds = array_keys($map);
    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $sql = "SELECT item_id, name, price FROM menu_item WHERE active = 1 AND item_id IN ($placeholders)";
    $stmt = $conn->prepare($sql);

    // Bind dynamic params by reference (types string must match param count)
    $types = str_repeat('i', count($itemIds));
    $refs = [ &$types ];
    foreach ($itemIds as $k => $v) { $refs[] = &$itemIds[$k]; }
    call_user_func_array([$stmt, 'bind_param'], $refs); // bind_param requires references with call_user_func_array [docs]
    $stmt->execute();
    $result = $stmt->get_result();

    $catalog = [];
    while ($row = $result->fetch_assoc()) {
        $catalog[(int)$row['item_id']] = [
            'name'  => (string)$row['name'],
            'price' => (string)$row['price'], // DECIMAL as string
        ];
    }
    $stmt->close();

    // Validate existence
    $notFound = [];
    foreach ($itemIds as $iid) {
        if (!isset($catalog[$iid])) {
            $notFound[] = $iid;
        }
    }
    if (!empty($notFound)) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => 'কিছু আইটেম পাওয়া যায়নি বা অনুপলব্ধ।',
            'errors'  => ['not_found' => $notFound]
        ]);
        exit;
    }

    // Compute totals in cents -> strings 'xx.yy'
    $orderItems = [];
    $totalCents = 0;
    foreach ($map as $iid => $qty) {
        $priceStr = $catalog[$iid]['price'];
        $cents = $priceToCents($priceStr);
        $lineCents = $cents * $qty;
        $totalCents += $lineCents;

        $orderItems[] = [
            'item_id'    => (int)$iid,
            'name'       => $catalog[$iid]['name'],
            'quantity'   => (int)$qty,
            'price'      => number_format($cents / 100, 2, '.', ''),      // unit price string for DECIMAL
            'line_total' => number_format($lineCents / 100, 2, '.', '')   // line total string
        ];
    }
    $totalAmount = number_format($totalCents / 100, 2, '.', '');

    // Begin transaction (atomic order + items insert)
    $conn->begin_transaction(); // starts a DB transaction; requires InnoDB [manual]
    try {
        // Insert order header (status defaults 'pending')
        $stmtO = $conn->prepare('
            INSERT INTO orders (user_id, status, total_amount, delivery_type, delivery_address)
            VALUES (?, ?, ?, ?, ?)
        ');
        $status = 'pending';
        // Bind DECIMAL as string to preserve precision: i s s s s (user_id int, others string)
        $stmtO->bind_param('issss', $userId, $status, $totalAmount, $deliveryType, $deliveryAddress); // bind types per manual
        $stmtO->execute();
        $orderId = (int)$conn->insert_id;
        $stmtO->close();

        // Insert order items (expects schema: order_item with line_total column)
        $stmtI = $conn->prepare('
            INSERT INTO order_item (order_id, item_id, quantity, price, line_total)
            VALUES (?, ?, ?, ?, ?)
        ');
        foreach ($orderItems as $oi) {
            $iid = $oi['item_id'];
            $qty = $oi['quantity'];
            $unitPrice = $oi['price'];      // 'xx.yy'
            $lineTotal = $oi['line_total']; // 'xx.yy'
            $stmtI->bind_param('iiiss', $orderId, $iid, $qty, $unitPrice, $lineTotal);
            $stmtI->execute();
        }
        $stmtI->close();

        // Commit
        $conn->commit(); // commit transaction [manual]

        echo json_encode([
            'success' => true,
            'message' => 'অর্ডার সফলভাবে তৈরি হয়েছে।',
            'data' => [
                'order_id'        => $orderId,
                'user_id'         => $userId,
                'status'          => $status,
                'delivery_type'   => $deliveryType,
                'delivery_address'=> $deliveryAddress,
                'total_amount'    => $totalAmount,
                'items'           => $orderItems
            ]
        ]);
    } catch (Throwable $inner) {
        $conn->rollback(); // rollback on error [manual]
        throw $inner;
    }

} catch (mysqli_sql_exception $e) {
    error_log('order_create DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('order_create error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
