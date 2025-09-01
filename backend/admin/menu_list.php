<?php
// File: backend/admin/menu_list.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php'; 
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Only admins can list/manage menu
    require_auth(['admin']);

    // Read query params
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $perPage  = (int)($_GET['per_page'] ?? 10);
    if ($perPage < 1)  $perPage = 10;
    if ($perPage > 50) $perPage = 50;

    $q        = trim((string)($_GET['q'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $status   = trim((string)($_GET['status'] ?? ''));

    // Whitelist sorting to prevent SQL injection
    $allowedSort = ['created_at', 'price', 'name', 'status', 'category'];
    $sortBy  = (string)($_GET['sort_by'] ?? 'created_at');
    if (!in_array($sortBy, $allowedSort, true)) {
        $sortBy = 'created_at';
    }
    $sortDir = strtolower((string)($_GET['sort_dir'] ?? 'desc'));
    if (!in_array($sortDir, ['asc','desc'], true)) {
        $sortDir = 'desc';
    }

    $offset = ($page - 1) * $perPage;

    // Build dynamic WHERE with prepared statements
    $whereParts = [];
    $params = [];
    $types  = '';

    if ($q !== '') {
        // LIKE over name or description; add wildcards in the variable, not in SQL
        $qLike = '%' . $q . '%';
        $whereParts[] = '(name LIKE ? OR description LIKE ?)';
        $params[] = $qLike;
        $params[] = $qLike;
        $types   .= 'ss';
    }

    if ($category !== '') {
        $whereParts[] = 'category = ?';
        $params[] = $category;
        $types   .= 's';
    }

    if ($status !== '') {
        $whereParts[] = 'status = ?';
        $params[] = $status;
        $types   .= 's';
    }

    $whereSql = '';
    if (!empty($whereParts)) {
        $whereSql = 'WHERE ' . implode(' AND ', $whereParts);
    }

    // Helper to bind params dynamically by reference
    $bindParams = function(mysqli_stmt $stmt, string $types, array &$params): void {
        if ($types === '') {
            return;
        }
        $refs = [];
        $refs[] = &$types;
        foreach ($params as $k => $v) {
            $refs[] = &$params[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
    };

    // 1) Count total for pagination
    $sqlCount = "SELECT COUNT(*) AS total FROM menu_items $whereSql";
    $stmt = $conn->prepare($sqlCount);
    $bindParams($stmt, $types, $params);
    $stmt->execute();
    $res  = $stmt->get_result();
    $row  = $res->fetch_assoc();
    $total = (int)($row['total'] ?? 0);
    $stmt->close();

    // 2) Fetch page items with ORDER BY + LIMIT/OFFSET
    // LIMIT/OFFSET are bound as integers
    $sqlList = "SELECT item_id, name, description, price, category, image, status, created_at
                FROM menu_items
                $whereSql
                ORDER BY $sortBy $sortDir
                LIMIT ? OFFSET ?";

    $stmt = $conn->prepare($sqlList);
    $params2 = $params; // copy
    $types2  = $types . 'ii';
    $params2[] = $perPage;
    $params2[] = $offset;

    $bindParams($stmt, $types2, $params2);
    $stmt->execute();
    $result = $stmt->get_result();

    $items = [];
    while ($r = $result->fetch_assoc()) {
        $items[] = [
            'item_id'    => (int)$r['item_id'],
            'name'       => (string)$r['name'],
            'description'=> (string)($r['description'] ?? ''),
            'price'      => number_format((float)$r['price'], 2, '.', ''),
            'category'   => $r['category'] !== null ? (string)$r['category'] : null,
            'image'      => $r['image'] !== null ? (string)$r['image'] : null,
            'status'     => (string)$r['status'],
            'created_at' => (string)$r['created_at'],
        ];
    }
    $stmt->close();

    $totalPages = (int)max(1, (int)ceil($total / $perPage));

    echo json_encode([
        'success' => true,
        'data' => [
            'items'        => $items,
            'pagination'   => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
            'filters' => [
                'q'        => $q,
                'category' => $category,
                'status'   => $status,
            ],
            'sort' => [
                'by'   => $sortBy,
                'dir'  => strtoupper($sortDir),
            ],
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('menu_list DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('menu_list error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
