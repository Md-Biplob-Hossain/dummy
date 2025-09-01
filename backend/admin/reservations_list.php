<?php
// File: backend/admin/reservations_list.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Admin only
    require_auth(['admin']);

    // Pagination params
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? 10);
    if ($perPage < 1)  $perPage = 10;
    if ($perPage > 50) $perPage = 50;

    // Filters
    $q          = trim((string)($_GET['q'] ?? ''));              // search in user name/email/phone
    $status     = trim((string)($_GET['status'] ?? ''));         // pending/confirmed/cancelled
    $tableType  = trim((string)($_GET['table_type'] ?? ''));     // family/couple/window
    $dateFrom   = trim((string)($_GET['date_from'] ?? ''));      // YYYY-MM-DD
    $dateTo     = trim((string)($_GET['date_to'] ?? ''));        // YYYY-MM-DD

    // Sort whitelist
    $allowedSort = ['created_at','reservation_date','reservation_time','people_count','status','table_type'];
    $sortBy  = (string)($_GET['sort_by'] ?? 'reservation_date');
    if (!in_array($sortBy, $allowedSort, true)) {
        $sortBy = 'reservation_date';
    }
    $sortDir = strtolower((string)($_GET['sort_dir'] ?? 'desc'));
    if (!in_array($sortDir, ['asc','desc'], true)) {
        $sortDir = 'desc';
    }

    // Validate dates strictly (YYYY-MM-DD)
    $validDate = function (string $d): bool {
        if ($d === '') return false;
        $t = DateTime::createFromFormat('Y-m-d', $d);
        return $t && $t->format('Y-m-d') === $d;
    };

    $where = [];
    $params = [];
    $types  = '';

    if ($q !== '') {
        $like = '%' . $q . '%';
        // Search on users.name/email/phone
        $where[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
        $params[] = $like; $params[] = $like; $params[] = $like;
        $types .= 'sss';
    }

    if ($status !== '') {
        $where[] = 'r.status = ?';
        $params[] = $status;
        $types .= 's';
    }

    if ($tableType !== '') {
        $where[] = 'r.table_type = ?';
        $params[] = $tableType;
        $types .= 's';
    }

    if ($dateFrom !== '' && $validDate($dateFrom)) {
        if ($dateTo !== '' && $validDate($dateTo)) {
            // Inclusive range: BETWEEN
            $where[] = 'r.reservation_date BETWEEN ? AND ?';
            $params[] = $dateFrom;
            $params[] = $dateTo;
            $types .= 'ss';
        } else {
            // Single boundary: >= dateFrom
            $where[] = 'r.reservation_date >= ?';
            $params[] = $dateFrom;
            $types .= 's';
        }
    } elseif ($dateTo !== '' && $validDate($dateTo)) {
        // Only dateTo: <= dateTo
        $where[] = 'r.reservation_date <= ?';
        $params[] = $dateTo;
        $types .= 's';
    }

    $whereSql = '';
    if (!empty($where)) {
        $whereSql = 'WHERE ' . implode(' AND ', $where);
    }

    $offset = ($page - 1) * $perPage;

    // Helper to bind params by reference
    $bindParams = function(mysqli_stmt $stmt, string $types, array &$params): void {
        if ($types === '') return;
        $refs = [];
        $refs[] = &$types;
        foreach ($params as $k => $v) {
            $refs[] = &$params[$k];
        }
        call_user_func_array([$stmt, 'bind_param'], $refs);
    };

    // Count total
    $sqlCount = "
        SELECT COUNT(*) AS total
        FROM reservations r
        INNER JOIN users u ON u.user_id = r.user_id
        $whereSql
    ";
    $stmt = $conn->prepare($sqlCount);
    $bindParams($stmt, $types, $params);
    $stmt->execute();
    $res  = $stmt->get_result();
    $row  = $res->fetch_assoc();
    $total = (int)($row['total'] ?? 0);
    $stmt->close();

    // Fetch page
    $sqlList = "
        SELECT
            r.reservation_id,
            r.user_id,
            u.name AS user_name,
            u.email AS user_email,
            u.phone AS user_phone,
            r.reservation_date,
            r.reservation_time,
            r.people_count,
            r.table_type,
            r.status,
            r.special_request,
            r.created_at
        FROM reservations r
        INNER JOIN users u ON u.user_id = r.user_id
        $whereSql
        ORDER BY $sortBy $sortDir
        LIMIT ? OFFSET ?
    ";

    $stmt = $conn->prepare($sqlList);
    $params2 = $params;
    $types2  = $types . 'ii';
    $params2[] = $perPage;
    $params2[] = $offset;

    $bindParams($stmt, $types2, $params2);
    $stmt->execute();
    $result = $stmt->get_result();

    $items = [];
    while ($r = $result->fetch_assoc()) {
        $items[] = [
            'reservation_id'   => (int)$r['reservation_id'],
            'user' => [
                'user_id'    => (int)$r['user_id'],
                'name'       => (string)$r['user_name'],
                'email'      => (string)$r['user_email'],
                'phone'      => (string)($r['user_phone'] ?? ''),
            ],
            'reservation_date' => (string)$r['reservation_date'],
            'reservation_time' => (string)$r['reservation_time'],
            'people_count'     => (int)$r['people_count'],
            'table_type'       => (string)$r['table_type'],
            'status'           => (string)$r['status'],
            'special_request'  => (string)($r['special_request'] ?? ''),
            'created_at'       => (string)$r['created_at'],
        ];
    }
    $stmt->close();

    $totalPages = (int)max(1, (int)ceil($total / $perPage));

    echo json_encode([
        'success' => true,
        'data' => [
            'items' => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
            'filters' => [
                'q'          => $q,
                'status'     => $status,
                'table_type' => $tableType,
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
            'sort' => [
                'by'  => $sortBy,
                'dir' => strtoupper($sortDir),
            ],
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('reservations_list DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('reservations_list error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
