<?php
// File: backend/admin/menu_create.php
// Requires: project-root/config.php, project-root/backend/middleware/auth_guard.php

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    // Include DB and auth guard
    require_once __DIR__ . '/../../config.php';
    require_once __DIR__ . '/../middleware/auth_guard.php';

    // Require admin role
    require_auth(['admin']);

    // Allow only POST
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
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

    // Collect inputs
    $name        = trim((string)($input['name'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));
    $priceStr    = trim((string)($input['price'] ?? ''));
    $category    = trim((string)($input['category'] ?? ''));
    $status      = trim((string)($input['status'] ?? 'available'));
    $image       = trim((string)($input['image'] ?? '')); // expected: filename from uploads

    $errors = [];

    // Validate name (required, 2-100)
    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $errors['name'] = 'নাম 2-100 অক্ষরের মধ্যে দিন।';
    }

    // Validate description (optional; TEXT কলাম, তবে এখানে 5000 অক্ষর সীমা)
    if ($description !== '' && mb_strlen($description) > 5000) {
        $errors['description'] = 'বর্ণনা খুব বড় (সর্বোচ্চ 5000 অক্ষর)।';
    }

    // Validate price as DECIMAL(10,2): up to 8 digits + optional .2
    if ($priceStr === '' || !preg_match('/^\d{1,8}(\.\d{1,2})?$/', $priceStr)) {
        $errors['price'] = 'দাম সঠিক ফরম্যাটে দিন (উদা: 199.99)।';
    }

    // Validate category (optional, <= 50)
    if ($category !== '' && mb_strlen($category) > 50) {
        $errors['category'] = 'ক্যাটাগরি সর্বোচ্চ 50 অক্ষর।';
    }

    // Validate status (enum)
    $allowedStatus = ['available', 'unavailable'];
    if ($status === '' || !in_array($status, $allowedStatus, true)) {
        $errors['status'] = 'স্ট্যাটাস available/unavailable হতে হবে।';
    }

    // Validate image filename (optional)
    if ($image !== '') {
        // Very basic filename safety: allow only [A-Za-z0-9-_.]
        if (!preg_match('/^[A-Za-z0-9._-]{1,255}$/', $image)) {
            $errors['image'] = 'ইমেজ ফাইলনাম সঠিক নয়।';
        } else {
            // Ensure file exists under public uploads
            $uploadsDir = realpath(__DIR__ . '/../../uploads');
            if ($uploadsDir === false) {
                $errors['image'] = 'আপলোডস ডিরেক্টরি পাওয়া যায়নি।';
            } else {
                $fullPath = $uploadsDir . DIRECTORY_SEPARATOR . $image;
                if (!is_file($fullPath)) {
                    $errors['image'] = 'উল্লিখিত ইমেজ ফাইলটি uploads ফোল্ডারে নেই।';
                }
            }
        }
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $errors]);
        exit;
    }

    // Normalize nullable fields
    $description = $description !== '' ? $description : null;
    $category    = $category !== '' ? $category : null;
    $image       = $image !== '' ? $image : null;

    // Insert with prepared statement
    $sql  = 'INSERT INTO menu_items (name, description, price, category, image, status) VALUES (?, ?, ?, ?, ?, ?)';
    $stmt = $conn->prepare($sql);
    // price as string is fine for DECIMAL; bind as string to avoid float rounding
    $stmt->bind_param('ssdsss', $name, $description, $price, $category, $image, $status);

    // Convert price string to proper numeric type for 'd' binding
    $price = (float)$priceStr;

    $stmt->execute();
    $newId = $conn->insert_id;
    $stmt->close();

    echo json_encode([
        'success' => true,
        'message' => 'নতুন মেনু আইটেম যোগ হয়েছে।',
        'data' => [
            'item_id'    => (int)$newId,
            'name'       => $name,
            'price'      => number_format($price, 2, '.', ''),
            'category'   => $category,
            'status'     => $status,
            'image'      => $image
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('menu_create DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('menu_create error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
