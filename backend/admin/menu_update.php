<?php
// File: backend/admin/menu_update.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Only admins can update menu items
    require_auth(['admin']);

    // Allow POST or PATCH semantics
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['POST', 'PATCH'], true)) {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Support form-data or JSON body
    $input = $_POST;
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $input = $json;
        }
    }

    // Required: item_id
    $itemId = (int)($input['item_id'] ?? 0);
    if ($itemId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'item_id প্রয়োজন।']);
        exit;
    }

    // Collect updatable fields (all optional)
    $fields = [
        'name'        => isset($input['name']) ? trim((string)$input['name']) : null,
        'description' => array_key_exists('description', $input) ? trim((string)$input['description']) : null,
        'price'       => isset($input['price']) ? trim((string)$input['price']) : null,
        'category'    => array_key_exists('category', $input) ? trim((string)$input['category']) : null,
        'status'      => isset($input['status']) ? trim((string)$input['status']) : null,
        'image'       => array_key_exists('image', $input) ? trim((string)$input['image']) : null,
    ];

    // Validate inputs similar to create
    $errors = [];

    if ($fields['name'] !== null) {
        if ($fields['name'] === '' || mb_strlen($fields['name']) < 2 || mb_strlen($fields['name']) > 100) {
            $errors['name'] = 'নাম 2-100 অক্ষরের মধ্যে দিন।';
        }
    }

    if ($fields['description'] !== null) {
        if ($fields['description'] !== '' && mb_strlen($fields['description']) > 5000) {
            $errors['description'] = 'বর্ণনা খুব বড় (সর্বোচ্চ 5000 অক্ষর)।';
        }
    }

    $priceFloat = null;
    if ($fields['price'] !== null) {
        $priceStr = $fields['price'];
        if ($priceStr === '' || !preg_match('/^\d{1,8}(\.\d{1,2})?$/', $priceStr)) {
            $errors['price'] = 'দাম সঠিক ফরম্যাটে দিন (উদা: 199.99)।';
        } else {
            $priceFloat = (float)$priceStr;
        }
    }

    if ($fields['category'] !== null) {
        if ($fields['category'] !== '' && mb_strlen($fields['category']) > 50) {
            $errors['category'] = 'ক্যাটাগরি সর্বোচ্চ 50 অক্ষর।';
        }
    }

    if ($fields['status'] !== null) {
        $allowedStatus = ['available', 'unavailable'];
        if ($fields['status'] === '' || !in_array($fields['status'], $allowedStatus, true)) {
            $errors['status'] = 'স্ট্যাটাস available/unavailable হতে হবে।';
        }
    }

    if ($fields['image'] !== null) {
        if ($fields['image'] !== '') {
            if (!preg_match('/^[A-Za-z0-9._-]{1,255}$/', $fields['image'])) {
                $errors['image'] = 'ইমেজ ফাইলনাম সঠিক নয়।';
            } else {
                $uploadsDir = realpath(__DIR__ . '/../../uploads');
                if ($uploadsDir === false) {
                    $errors['image'] = 'আপলোডস ডিরেক্টরি পাওয়া যায়নি।';
                } else {
                    $fullPath = $uploadsDir . DIRECTORY_SEPARATOR . $fields['image'];
                    if (!is_file($fullPath)) {
                        $errors['image'] = 'উল্লিখিত ইমেজ ফাইলটি uploads ফোল্ডারে নেই।';
                    }
                }
            }
        }
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Build dynamic UPDATE SET only for provided fields
    $updates = [];
    $params  = [];
    $types   = '';

    // Whitelist columns to update
    $whitelist = ['name','description','price','category','status','image'];

    foreach ($fields as $col => $val) {
        if (!in_array($col, $whitelist, true)) {
            continue;
        }
        if ($val === null) {
            continue; // field not provided; skip
        }

        if ($col === 'price') {
            // Use float binding for DECIMAL, mindful of rounding; alternatively bind as string
            $updates[] = 'price = ?';
            $params[]  = $priceFloat;
            $types    .= 'd';
        } elseif ($col === 'description' || $col === 'category' || $col === 'image') {
            // Allow NULL for empty string on these optional fields
            $updates[] = "$col = ?";
            $params[]  = ($val === '') ? null : $val;
            $types    .= 's';
        } else {
            // name, status
            $updates[] = "$col = ?";
            $params[]  = $val;
            $types    .= 's';
        }
    }

    if (empty($updates)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'আপডেটের জন্য কোনো ফিল্ড প্রদান করা হয়নি।']);
        exit;
    }

    // Finalize UPDATE with WHERE clause (never update all rows)
    $sql = 'UPDATE menu_items SET ' . implode(', ', $updates) . ' WHERE item_id = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    $types .= 'i';
    $params[] = $itemId;

    // Dynamic bind_param by reference
    $refs = [];
    $refs[] = &$types;
    foreach ($params as $k => $v) {
        $refs[] = &$params[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);

    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    // Fetch updated row to return
    $stmt2 = $conn->prepare('SELECT item_id, name, description, price, category, image, status, created_at FROM menu_items WHERE item_id = ? LIMIT 1');
    $stmt2->bind_param('i', $itemId);
    $stmt2->execute();
    $res = $stmt2->get_result();
    $row = $res->fetch_assoc();
    $stmt2->close();

    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'আইটেম পাওয়া যায়নি।']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => $affected > 0 ? 'মেনু আইটেম আপডেট হয়েছে।' : 'কোনো পরিবর্তন হয়নি (ডেটা একই ছিল)।',
        'data' => [
            'item_id'    => (int)$row['item_id'],
            'name'       => (string)$row['name'],
            'description'=> (string)($row['description'] ?? ''),
            'price'      => number_format((float)$row['price'], 2, '.', ''),
            'category'   => $row['category'] !== null ? (string)$row['category'] : null,
            'image'      => $row['image'] !== null ? (string)$row['image'] : null,
            'status'     => (string)$row['status'],
            'created_at' => (string)$row['created_at'],
        ]
    ]);

} catch (mysqli_sql_exception $e) {
    error_log('menu_update DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('menu_update error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
