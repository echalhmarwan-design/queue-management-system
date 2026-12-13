<?php
declare(strict_types=1);

/* ==========================================================================
   Smart Queue - central configuration and helper functions
   --------------------------------------------------------------------------
   XAMPP: put this folder inside C:\xampp\htdocs\ and open
          http://localhost/queue-management-system/setup.php

   DOCKER: docker-compose.yml passes DB_* and APP_TIMEZONE as environment
           variables. The defaults below keep XAMPP working without changes.

   PRODUCTION CHECKLIST (change these before going live):
   1. DB_* settings below: use a dedicated MySQL user with a strong password
      (do NOT use root with an empty password).
   2. APP_PRODUCTION=true and serve the site over HTTPS. Session cookies
      become "secure" automatically when HTTPS is detected.
   3. Change the timezone if you are not in Europe/Paris.
   4. Delete setup.php after the first admin account exists (or keep it: it
      locks itself automatically).
   5. Make sure PHP's error log is writable; raw errors are never printed.
   ========================================================================== */

/** Read an environment variable, falling back to the XAMPP-friendly default. */
function env_or(string $name, string $default = ''): string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

/* Optional per-deployment credentials that stay out of git.
   Copy config.local.php.example to config.local.php on the server and fill it in;
   it simply calls putenv('DB_...'), which env_or() picks up below. */
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

define('DB_HOST',         env_or('DB_HOST', '127.0.0.1'));
define('DB_PORT',         (int)env_or('DB_PORT', '3306'));
define('DB_NAME',         env_or('DB_NAME', 'queue_management'));
define('DB_USER',         env_or('DB_USER', 'root'));
define('DB_PASS',         env_or('DB_PASS', ''));       // XAMPP default = empty
define('APP_TIMEZONE',    env_or('APP_TIMEZONE', 'Europe/Paris'));
define('APP_NAME',        env_or('APP_NAME', 'Smart Queue'));
define('IS_PRODUCTION',   filter_var(env_or('APP_PRODUCTION', 'false'), FILTER_VALIDATE_BOOLEAN));

date_default_timezone_set(APP_TIMEZONE);

// Never show raw PHP/SQL errors to visitors. They are written to the PHP log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/* --------------------------------------------------------------------------
   SESSION
   -------------------------------------------------------------------------- */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    // Works behind a reverse proxy when the proxy sets this header.
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => is_https(),   // true automatically on HTTPS
        'httponly' => true,         // JavaScript cannot read the cookie
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

// Small, safe HTTP headers for every page.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

/* --------------------------------------------------------------------------
   DATABASE (PDO, prepared statements only)
   -------------------------------------------------------------------------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // Buffered queries avoid "unbuffered query" errors after CALL.
    // PHP 8.4+ renamed the constant, so support both names.
    if (defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')) {
        $options[constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')] = true;
    } else {
        $options[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
    }

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

        // Keep MySQL's CURDATE() in the same timezone as PHP.
        $offset = (new DateTimeImmutable('now'))->format('P'); // e.g. +01:00
        if (preg_match('/^[+-]\d{2}:\d{2}$/', $offset)) {
            $pdo->exec('SET time_zone = ' . $pdo->quote($offset));
        }
    } catch (PDOException $e) {
        error_log('[SmartQueue] DB connection failed: ' . $e->getMessage());
        http_response_code(500);
        exit('Database connection failed. Check config.php and make sure MySQL is running.');
    }

    return $pdo;
}

/**
 * Run a normal prepared query and return the statement.
 * Example: $rows = q('SELECT * FROM services WHERE active = ?', [1])->fetchAll();
 */
function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute(array_values($params));
    return $stmt;
}

/**
 * Call a stored procedure and return the first result set.
 *
 * PDO + MySQL can throw "Cannot execute queries while other unbuffered
 * queries are active" when a CALL returns several result sets. We therefore
 * consume every result set and close the cursor before returning.
 */
function call_proc(string $procedure, array $args = []): array
{
    if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $procedure)) {
        throw new InvalidArgumentException('Invalid procedure name');
    }

    $placeholders = implode(', ', array_fill(0, count($args), '?'));
    $stmt = db()->prepare("CALL {$procedure}({$placeholders})");
    $stmt->execute(array_values($args));

    // MySQL/MariaDB adds an extra empty result set after the procedure's own
    // SELECT. Keep the FIRST non-empty result set, then drain the rest.
    $rows = [];
    $first = true;
    do {
        try {
            $current = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // A procedure without a SELECT has no result set to fetch.
            $current = [];
        }
        if ($first || ($rows === [] && $current !== [])) {
            $rows = $current;
            $first = false;
        }
    } while ($stmt->nextRowset());

    $stmt->closeCursor();
    return $rows;
}

/* --------------------------------------------------------------------------
   OUTPUT / HTTP HELPERS
   -------------------------------------------------------------------------- */
function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $message, int $status = 400, ?string $code = null): never
{
    $payload = ['ok' => false, 'error' => $message];
    if ($code !== null) {
        $payload['code'] = $code;
    }
    json_response($payload, $status);
}

/* --------------------------------------------------------------------------
   AUTHENTICATION / AUTHORIZATION
   -------------------------------------------------------------------------- */
function current_user(): ?array
{
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        return null;
    }
    return [
        'id'    => (int)$_SESSION['user_id'],
        'name'  => (string)($_SESSION['user_name'] ?? ''),
        'email' => (string)($_SESSION['user_email'] ?? ''),
        'role'  => (string)$_SESSION['role'],
    ];
}

function login_user(array $user): void
{
    session_regenerate_id(true);   // prevent session fixation
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['user_name']  = (string)$user['name'];
    $_SESSION['user_email'] = (string)$user['email'];
    $_SESSION['role']       = (string)$user['role'];
    $_SESSION['logged_in_at'] = time();
}

function require_login(): void
{
    if (current_user() === null) {
        redirect('login.html');
    }
}

/** @param string|string[] $roles */
function require_role(string|array $roles): array
{
    $user = current_user();
    if ($user === null) {
        redirect('login.html');
    }
    $roles = (array)$roles;
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('403 - You do not have permission to open this page.');
    }
    return $user;
}

/* --------------------------------------------------------------------------
   CSRF PROTECTION
   -------------------------------------------------------------------------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '">';
}

function csrf_valid(?string $token = null): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }
    if ($token === null) {
        $token = $_POST['csrf_token']
            ?? $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? '';
    }
    return is_string($token) && $token !== '' && hash_equals($sessionToken, $token);
}

function require_csrf(bool $json = false): void
{
    if (csrf_valid()) {
        return;
    }
    // 403 (not 419): Apache maps non-standard 419 to a 500, which would hide
    // the real cause. The "code" field still identifies CSRF failures.
    if ($json) {
        json_error('Invalid or expired form token. Reload the page and try again.', 403, 'csrf');
    }
    http_response_code(403);
    exit('403 - Invalid or expired form token. Go back, reload the page and try again.');
}

/* --------------------------------------------------------------------------
   FLASH MESSAGES (survive one redirect)
   -------------------------------------------------------------------------- */
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][$type][] = $message;
}

function take_flash(string $type): array
{
    $messages = $_SESSION['_flash'][$type] ?? [];
    unset($_SESSION['_flash'][$type]);
    return is_array($messages) ? $messages : [];
}

/* --------------------------------------------------------------------------
   RATE LIMITING (database backed, works across sessions)
   -------------------------------------------------------------------------- */
function client_ip(): string
{
    // REMOTE_ADDR cannot be spoofed by the client (unlike X-Forwarded-For).
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * Count an attempt in a fixed time window.
 *
 * @return array{allowed: bool, hits: int, remaining: int, retry_after: int}
 */
function rate_limit(string $bucket, int $max, int $seconds): array
{
    $ipHash = hash('sha256', $bucket . '|' . client_ip());
    $windowStart = intdiv(time(), $seconds) * $seconds;

    // Atomic increment: the UNIQUE key makes concurrent requests safe.
    q(
        'INSERT INTO rate_limits (bucket, ip_hash, window_start, hits)
         VALUES (?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
            hits = IF(window_start = VALUES(window_start), hits + 1, 1),
            window_start = VALUES(window_start)',
        [$bucket, $ipHash, $windowStart]
    );

    $row = q(
        'SELECT hits, window_start FROM rate_limits WHERE bucket = ? AND ip_hash = ?',
        [$bucket, $ipHash]
    )->fetch();

    $hits = (int)($row['hits'] ?? 1);
    $start = (int)($row['window_start'] ?? $windowStart);
    $retryAfter = max(0, $start + $seconds - time());

    return [
        'allowed'     => $hits <= $max,
        'hits'        => $hits,
        'remaining'   => max(0, $max - $hits),
        'retry_after' => $retryAfter,
    ];
}

/* --------------------------------------------------------------------------
   SMALL PRESENTATION HELPERS
   -------------------------------------------------------------------------- */
function status_label(string $status): string
{
    return match ($status) {
        'waiting'   => 'Waiting',
        'called'    => 'Called',
        'served'    => 'Served',
        'absent'    => 'Absent',
        'cancelled' => 'Cancelled',
        default     => ucfirst($status),
    };
}

function status_badge(string $status): string
{
    $class = preg_match('/^[a-z]+$/', $status) ? $status : 'unknown';
    return '<span class="badge badge-' . h($class) . '">' . h(status_label($status)) . '</span>';
}

function format_minutes(?float $minutes): string
{
    if ($minutes === null || $minutes <= 0) {
        return '—';
    }
    return number_format($minutes, 1) . ' min';
}

/* --------------------------------------------------------------------------
   SHARED STAFF LAYOUT (blue theme, English)
   -------------------------------------------------------------------------- */
function page_start(string $title, string $base = '', string $active = ''): void
{
    $user = current_user();
    $links = [
        'admin'   => ['label' => 'Dashboard', 'href' => $base . 'admin/index.php', 'roles' => ['admin']],
        'agent'   => ['label' => 'Agent desk', 'href' => $base . 'agent/index.php', 'roles' => ['admin', 'agent']],
        'report'  => ['label' => 'Reports',   'href' => $base . 'admin/report.php', 'roles' => ['admin']],
        'display' => ['label' => 'Display',   'href' => $base . 'display/index.html', 'roles' => ['admin', 'agent']],
    ];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <title><?= h($title) ?> · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= h($base) ?>assets/css/app.css">
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" href="<?= h($base) ?>index.php">
            <span class="brand-mark" aria-hidden="true">Q</span>
            <span><?= h(APP_NAME) ?></span>
        </a>
        <?php if ($user !== null): ?>
            <nav class="nav" aria-label="Main navigation">
                <?php foreach ($links as $key => $link): ?>
                    <?php if (in_array($user['role'], $link['roles'], true)): ?>
                        <a href="<?= h($link['href']) ?>"
                           class="<?= $active === $key ? 'active' : '' ?>"
                           <?= $key === 'display' ? 'target="_blank" rel="noopener"' : '' ?>>
                            <?= h($link['label']) ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
            <div class="userbox">
                <span><?= h($user['name']) ?> <small>(<?= h($user['role']) ?>)</small></span>
                <form method="post" action="<?= h($base) ?>logout.php" class="inline-form">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-small">Log out</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</header>
<main id="main" class="container">
    <?php foreach (['success' => 'alert-success', 'error' => 'alert-error', 'info' => 'alert-info'] as $type => $class): ?>
        <?php foreach (take_flash($type) as $message): ?>
            <div class="alert <?= h($class) ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>">
                <?= h($message) ?>
            </div>
        <?php endforeach; ?>
    <?php endforeach; ?>
<?php
}

function page_end(): void
{
    ?>
</main>
<footer class="site-footer">
    <p><?= h(APP_NAME) ?> — Queue Management System</p>
</footer>
</body>
</html>
    <?php
}
