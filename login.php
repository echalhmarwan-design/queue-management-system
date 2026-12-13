<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Login endpoint (JSON).
 * GET  login.php?action=csrf  -> gives the CSRF token to login.js
 * POST login.php              -> email, password, csrf_token
 *
 * Brute-force protection: 5 failed attempts for the same IP + email lock the
 * pair for 15 minutes. A small delay is added to every failure.
 */

const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCK_MINUTES = 15;

function login_fail(string $message, int $status = 401, int $retryAfter = 0): never
{
    if ($retryAfter > 0) {
        header('Retry-After: ' . $retryAfter);
    }
    json_error($message, $status, $status === 429 ? 'locked' : 'invalid_credentials');
}

// ---------------------------------------------------------------------------
// CSRF token for the static login.html page
// ---------------------------------------------------------------------------
if (($_GET['action'] ?? '') === 'csrf') {
    $user = current_user();
    json_response([
        'ok'         => true,
        'csrf_token' => csrf_token(),
        'logged_in'  => $user !== null,
        'redirect'   => $user !== null ? 'index.php' : null,
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');
    json_error('Method not allowed.', 405, 'method_not_allowed');
}

// Every POST needs a valid CSRF token.
require_csrf(true);

$email    = strtolower(trim((string)($_POST['email'] ?? '')));
$password = (string)($_POST['password'] ?? '');

if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    login_fail('Please enter a valid email address and password.', 422);
}
if (strlen($password) > 200) {
    login_fail('Invalid email or password.', 401);
}

$ipHash = hash('sha256', client_ip());

// Remove very old attempts so the table does not grow forever (cheap query).
if (random_int(1, 20) === 1) {
    q('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
}

// --- Lockout check ---------------------------------------------------------
$lockRow = q(
    'SELECT COUNT(*) AS failures,
            MIN(attempted_at) AS first_attempt
     FROM login_attempts
     WHERE ip_hash = ?
       AND email = ?
       AND success = 0
       AND attempted_at >= NOW() - INTERVAL ' . LOGIN_LOCK_MINUTES . ' MINUTE',
    [$ipHash, $email]
)->fetch();

$failures = (int)($lockRow['failures'] ?? 0);
if ($failures >= LOGIN_MAX_ATTEMPTS) {
    $elapsed = time() - strtotime((string)$lockRow['first_attempt']);
    $retry   = max(60, LOGIN_LOCK_MINUTES * 60 - $elapsed);
    login_fail(
        'Too many failed attempts. Please wait ' . (int)ceil($retry / 60) . ' minute(s) and try again.',
        429,
        $retry
    );
}

// --- Credentials -----------------------------------------------------------
$user = q(
    'SELECT id, name, email, password, role
     FROM users
     WHERE email = ?
     LIMIT 1',
    [$email]
)->fetch();

// Constant-ish time: verify against a dummy hash when the user does not exist.
$dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.'; // "password"
$hashToCheck = $user ? (string)$user['password'] : $dummyHash;
$passwordOk  = password_verify($password, $hashToCheck);

if (!$user || !$passwordOk) {
    // Record the failure for this IP + email.
    q(
        'INSERT INTO login_attempts (ip_hash, email, success) VALUES (?, ?, 0)',
        [$ipHash, $email]
    );

    // Slow down scripted guesses (~0.4 s per attempt).
    usleep(400000);

    $remaining = max(0, LOGIN_MAX_ATTEMPTS - ($failures + 1));
    if ($remaining === 0) {
        login_fail(
            'Too many failed attempts. This account is locked for '
            . LOGIN_LOCK_MINUTES . ' minutes.',
            429,
            LOGIN_LOCK_MINUTES * 60
        );
    }

    login_fail('Invalid email or password.', 401);
}

// --- Success ---------------------------------------------------------------
// Clear failures for this IP + email so a legit user is not locked out.
q('DELETE FROM login_attempts WHERE ip_hash = ? AND email = ?', [$ipHash, $email]);

// The DB stores the email with its original case; make the session consistent.
login_user([
    'id'    => (int)$user['id'],
    'name'  => (string)$user['name'],
    'email' => (string)$user['email'],
    'role'  => (string)$user['role'],
]);

json_response([
    'ok'       => true,
    'redirect' => 'index.php',
]);
