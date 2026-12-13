<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * One-time setup: create the first administrator.
 * Once an admin exists the page locks itself (delete it in production).
 */

$adminCount = (int)q("SELECT COUNT(*) AS c FROM users WHERE role = 'admin'")->fetch()['c'];
$created = false;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $adminCount === 0) {
    require_csrf();

    $name    = trim((string)($_POST['name'] ?? ''));
    $email   = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass    = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
        $errors[] = 'The name must be between 2 and 100 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (strlen($pass) < 8) {
        $errors[] = 'The password must contain at least 8 characters.';
    }
    if ($pass !== $confirm) {
        $errors[] = 'The two passwords do not match.';
    }

    if ($errors === []) {
        try {
            q(
                "INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, 'admin')",
                [$name, $email, password_hash($pass, PASSWORD_DEFAULT)]
            );
            $created = true;
            $adminCount = 1;
            // Rotate the CSRF token after a successful state change.
            unset($_SESSION['csrf_token']);
        } catch (PDOException $e) {
            error_log('[SmartQueue] setup failed: ' . $e->getMessage());
            if ((string)$e->getCode() === '23000') {
                $errors[] = 'This email address is already used.';
            } else {
                $errors[] = 'Could not create the administrator. Check the server log.';
            }
        }
    }
}

function setup_header(string $title): void
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($title) ?> · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/css/login.css">
    <style>
        .setup-card { max-width: 520px; }
        .setup-list { margin: 0 0 1.2rem; padding-left: 1.2rem; color: #5b6878; line-height: 1.7; }
        .success-box { padding: 1rem 1.1rem; background: #e7f6ec; border: 1px solid #a8dab5; border-radius: 9px; color: #1c5c2e; }
        .link-button { text-decoration: none; }
    </style>
</head>
<body>
<main class="login-layout">
    <section class="login-card setup-card">
        <div class="brand-row">
            <span class="brand-mark" aria-hidden="true">Q</span>
            <span class="brand-name">Smart Queue</span>
        </div>
    <?php
}

function setup_footer(): void
{
    ?>
    </section>
</main>
<footer class="login-footer"><p>Smart Queue — Queue Management System</p></footer>
</body>
</html>
    <?php
}

if ($adminCount > 0 && !$created) {
    http_response_code(403);
    setup_header('Setup locked');
    ?>
    <h1>Setup is locked</h1>
    <p class="subtitle">An administrator account already exists. Open the login page to continue.</p>
    <p><a class="btn btn-primary btn-block link-button" href="login.html">Go to login</a></p>
    <?php
    setup_footer();
    exit;
}

setup_header($created ? 'Setup complete' : 'First-time setup');

if ($created):
    ?>
    <h1>Setup complete</h1>
    <div class="success-box" role="status">
        The administrator account <strong><?= h($email) ?></strong> was created.
    </div>
    <p><a class="btn btn-primary btn-block link-button" href="login.html">Log in now</a></p>
    <?php
else:
    ?>
    <h1>Create the first administrator</h1>
    <p class="subtitle">This page can only be used while no administrator exists.</p>

    <?php if ($errors !== []): ?>
        <div class="form-error visible" role="alert" style="min-height:auto;margin-bottom:1rem">
            <?= h(implode(' ', $errors)) ?>
        </div>
    <?php endif; ?>

    <form method="post" action="setup.php">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="name">Full name</label>
            <input type="text" id="name" name="name" required minlength="2" maxlength="100"
                   autocomplete="name" value="<?= h((string)($_POST['name'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="email">Email address</label>
            <input type="email" id="email" name="email" required maxlength="150"
                   autocomplete="email" value="<?= h((string)($_POST['email'] ?? '')) ?>">
        </div>

        <div class="form-group">
            <label for="password">Password (minimum 8 characters)</label>
            <input type="password" id="password" name="password" required minlength="8"
                   autocomplete="new-password">
        </div>

        <div class="form-group">
            <label for="password_confirm">Confirm password</label>
            <input type="password" id="password_confirm" name="password_confirm" required minlength="8"
                   autocomplete="new-password">
        </div>

        <button type="submit" class="btn btn-primary btn-block">Create administrator</button>
    </form>

    <p class="login-links">Already set up? <a href="login.html">Go to login</a></p>
    <?php
endif;

setup_footer();
