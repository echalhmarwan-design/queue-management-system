<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$user = current_user();

if ($user === null) {
    redirect('login.html');
}

if ($user['role'] === 'admin') {
    redirect('admin/index.php');
}

if ($user['role'] === 'agent') {
    redirect('agent/index.php');
}

// Unknown role: destroy the broken session and go back to login.
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => (bool)$params['secure'],
        'httponly' => (bool)$params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}
session_destroy();
redirect('login.html');
