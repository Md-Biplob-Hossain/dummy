<?php
// File: backend/admin/menu_delete.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Only admins can delete/disable menu items
    require_auth(['admin']);

    // Allow DELETE or POST (with _method=DELETE)
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST' && isset($_POST['_method']) && strtoupper((string)$_POST['_method']) === 'DELETE') {
        $method = 'DELETE';
    }
    if (!in_array($method, ['DELETE','POST'], true)) {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    // Read item_id
    $itemId = 0;
    if (isset($_GET['item_id'])) {
        $itemId = (int)$_GET['item_id'];
    }
    if ($itemId <= 0 && isset($_POST['item_id'])) {
        $itemId = (int)$_POST['item_id'];
    }
    if ($itemId <= 0 && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            $itemId = (int)($json['item_id'] ?? 0);
        }
    }
    if ($itemId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'সঠিক item_id প্রদান করুন।']);
        exit;
    }

    // Ensure item exists
    $chk = $conn->prepare('SELECT item_id, name, status FROM menu_items WHERE item_id = ? LIMIT 1');
    $chk->bind_param('i', $itemId);
    $chk->execute();
    $res = $chk->get_result();
    $item = $res->fetch_assoc();
    $chk->close();

    if (!$item) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'আইটেম পাওয়া যায়নি।']);
        exit;
    }

    // Check references in order_items
    $ref = $conn->prepare('SELECT COUNT(*) AS cnt FROM order_items WHERE item_id = ?');
    $ref->bind_param('i', $itemId);
    $ref->execute();
    $refRes = $ref->get_result();
    $refRow = $refRes->fetch_assoc();
    $ref->close();

    $refCount = (int)($refRow['cnt'] ?? 0);

    if ($refCount > 0) {
        // Soft-delete: disable instead of hard delete to preserve order history
        $upd = $conn->prepare("UPDATE menu_items SET status = 'unavailable' WHERE item_id = ? LIMIT 1");
        $upd->bind_param('i', $itemId);
        $upd->execute();
        $affected = $upd->affected_rows;
        $upd->close();

        echo json_encode([
            'success' => true,
            'action'  => 'soft_deleted',
            'message' => 'আইটেমটি রেফারেন্সড, তাই ডিলিটের বদলে unavailable করা হয়েছে।',
            'data'    => [
                'item_id'      => $itemId,
                'name'         => (string)$item['name'],
                'ref_count'    => $refCount,
                'new_status'   => 'unavailable',
                'rows_changed' => $affected
            ]
        ]);
        exit;
    }

    // No references: safe hard delete (LIMIT 1)
    $del = $conn->prepare('DELETE FROM menu_items WHERE item_id = ? LIMIT 1');
    $del->bind_param('i', $itemId);
    $del->execute();
    $deleted = $del->affected_rows;
    $del->close();

    echo json_encode([
        'success' => true,
        'action'  => 'hard_deleted',
        'message' => $deleted > 0 ? 'মেনু আইটেম ডিলিট হয়েছে।' : 'কোনো রো ডিলিট হয়নি।',
        'data' => [
            'item_id'      => $itemId,
            'name'         => (string)$item['name'],
            'ref_count'    => $refCount,
            'deleted_rows' => $deleted
        ]
    ]);

} catch (mysqli_sql_exception $e) {
    error_log('menu_delete DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('menu_delete error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
