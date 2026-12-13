<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

// Logout must be a POST with a valid CSRF token (prevents forced logout links).
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(current_user() ? 'index.php' : 'login.html');
}

require_csrf();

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
