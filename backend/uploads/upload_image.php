<?php
// File: restaurent/backend/uploads/upload_image.php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

try {
    require_once __DIR__ . '/../../config.php';

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
        exit;
    }

    if (!isset($_FILES['uploadfile']) || !is_array($_FILES['uploadfile'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'কোনো ফাইল পাওয়া যায়নি।']);
        exit;
    }

    $file = $_FILES['uploadfile'];
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $err = $file['error'] ?? -1;
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'আপলোড ত্রুটি।', 'code' => $err]);
        exit;
    }

    $maxBytes = 5 * 1024 * 1024;
    $allowedExt  = ['jpg','jpeg','png','gif'];
    $allowedMime = ['image/jpeg','image/png','image/gif'];

    if (!isset($file['size']) || $file['size'] > $maxBytes) {
        http_response_code(413);
        echo json_encode(['success' => false, 'message' => 'ফাইলটি খুব বড় (সর্বোচ্চ 5MB)।']);
        exit;
    }

    $origName = $file['name'] ?? 'file';
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        http_response_code(415);
        echo json_encode(['success' => false, 'message' => 'শুধু JPG, JPEG, PNG, GIF অনুমোদিত।']);
        exit;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) { throw new RuntimeException('finfo_open failed'); }
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if ($mime === false || !in_array($mime, $allowedMime, true)) {
        http_response_code(415);
        echo json_encode(['success' => false, 'message' => 'ভুল ফাইল টাইপ। কেবল ইমেজ ফাইল আপলোড করুন।']);
        exit;
    }

    $imgInfo = @getimagesize($file['tmp_name']);
    if ($imgInfo === false) {
        http_response_code(415);
        echo json_encode(['success' => false, 'message' => 'ইমেজ ভ্যালিডেশন ব্যর্থ।']);
        exit;
    }

    $publicDir = __DIR__ . '/../../uploads';
    if (!is_dir($publicDir)) {
        if (!mkdir($publicDir, 0755, true) && !is_dir($publicDir)) {
            throw new RuntimeException('Failed to create uploads directory');
        }
    }

    $random   = bin2hex(random_bytes(8));
    $safeBase = preg_replace('/[^a-zA-Z0-9-_]/', '_', pathinfo($origName, PATHINFO_FILENAME));
    $newName  = $safeBase . '_' . $random . '.' . $ext;

    $destPath = $publicDir . DIRECTORY_SEPARATOR . $newName;

    if (!is_uploaded_file($file['tmp_name'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'অবৈধ আপলোড সোর্স।']);
        exit;
    }
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'ইমেজ স্থানান্তরে ত্রুটি।']);
        exit;
    }

    $stmt = $conn->prepare('INSERT INTO uploadedimage (imagename) VALUES (?)');
    $stmt->bind_param('s', $newName);
    $stmt->execute();
    $stmt->close();

    // Absolute project-path URL for direct <img src="">
    $publicUrl = '/restaurent/uploads/' . rawurlencode($newName);

    echo json_encode([
        'success' => true,
        'message' => 'ইমেজ সফলভাবে আপলোড হয়েছে।',
        'data' => [
            'imagename' => $newName,
            'mime'      => $mime,
            'width'     => (int)$imgInfo,
            'height'    => (int)$imgInfo,
            'url'       => $publicUrl
        ]
    ]);
} catch (mysqli_sql_exception $e) {
    error_log('Upload DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ডাটাবেস ত্রুটি।']);
} catch (Throwable $t) {
    error_log('Upload error: ' . $t->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'সার্ভার ত্রুটি।']);
}
