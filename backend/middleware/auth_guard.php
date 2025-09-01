<?php
// File: restaurent/backend/middleware/auth_guard.php
declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function expects_json(): bool {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $xhr    = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    if (stripos($accept, 'application/json') !== false) return true;
    if (strcasecmp($xhr, 'XMLHttpRequest') === 0) return true;
    $uri  = $_SERVER['REQUEST_URI'] ?? '';
    $path = strtolower(parse_url($uri, PHP_URL_PATH) ?? '');
    return substr($path, -5) === '.json';
}

function require_auth(?array $allowed_roles = null): void
{
    $isAuthed = isset($_SESSION['auth']) && $_SESSION['auth'] === true && isset($_SESSION['user']) && is_array($_SESSION['user']);

    if (!$isAuthed) {
        if (expects_json()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            exit;
        }
        $_SESSION['intended_url'] = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: /restaurent/frontend/auth/login.html');
        exit;
    }

    if (is_array($allowed_roles) && !empty($allowed_roles)) {
        $userRole = $_SESSION['user']['role'] ?? null;
        if (!is_string($userRole) || !in_array($userRole, $allowed_roles, true)) {
            if (expects_json()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Forbidden']);
                exit;
            }
            header('Location: /restaurent/frontend/403.html');
            exit;
        }
    }
}

function current_user(): ?array {
    return (isset($_SESSION['auth']) && $_SESSION['auth'] === true && isset($_SESSION['user']) && is_array($_SESSION['user']))
        ? $_SESSION['user'] : null;
}
