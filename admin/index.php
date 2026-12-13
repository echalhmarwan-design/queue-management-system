<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

/**
 * Admin dashboard: services, counters and agents (create / edit / delete).
 * All POSTs use CSRF + prepared statements and redirect back (PRG pattern).
 */

$user = require_role('admin');

function postInt(string $key): int
{
    $value = filter_input(INPUT_POST, $key, FILTER_VALIDATE_INT);
    return $value !== false && $value !== null ? (int)$value : 0;
}

function getInt(string $key): int
{
    $value = filter_input(INPUT_GET, $key, FILTER_VALIDATE_INT);
    return $value !== false && $value !== null ? (int)$value : 0;
}

function randomPassword(int $length = 10): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $password;
}

// ---------------------------------------------------------------------------
// POST actions (PRG: always redirect after a successful or failed action)
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    try {
        switch ($action) {
            // ---------------------------------------------------------------
            // SERVICES
            // ---------------------------------------------------------------
            case 'service_save':
                $id     = postInt('id');
                $name   = trim((string)($_POST['name'] ?? ''));
                $prefix = strtoupper(trim((string)($_POST['prefix'] ?? '')));
                $active = !empty($_POST['active']) ? 1 : 0;

                if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Service name must be between 2 and 100 characters.');
                }
                if (!preg_match('/^[A-Z0-9]{1,5}$/', $prefix)) {
                    throw new InvalidArgumentException('Prefix must be 1 to 5 letters or digits (A, B, INFO...).');
                }

                if ($id > 0) {
                    $exists = q('SELECT id FROM services WHERE id = ?', [$id])->fetch();
                    if (!$exists) {
                        throw new InvalidArgumentException('Service not found.');
                    }
                    q(
                        'UPDATE services SET name = ?, prefix = ?, active = ? WHERE id = ?',
                        [$name, $prefix, $active, $id]
                    );
                    flash('success', 'Service updated.');
                } else {
                    q(
                        'INSERT INTO services (name, prefix, active) VALUES (?, ?, ?)',
                        [$name, $prefix, $active]
                    );
                    flash('success', 'Service created.');
                }
                break;

            case 'service_delete':
                $id = postInt('id');
                $used = q(
                    'SELECT (SELECT COUNT(*) FROM tickets  WHERE service_id = ?) AS tickets,
                            (SELECT COUNT(*) FROM counters WHERE service_id = ?) AS counters',
                    [$id, $id]
                )->fetch();

                if ((int)$used['tickets'] > 0 || (int)$used['counters'] > 0) {
                    throw new InvalidArgumentException(
                        'This service has tickets or counters. Deactivate it instead of deleting it.'
                    );
                }
                q('DELETE FROM services WHERE id = ?', [$id]);
                flash('success', 'Service deleted.');
                break;

            // ---------------------------------------------------------------
            // COUNTERS
            // ---------------------------------------------------------------
            case 'counter_save':
                $id        = postInt('id');
                $name      = trim((string)($_POST['name'] ?? ''));
                $serviceId = postInt('service_id');
                $agentId   = postInt('user_id');
                $status    = (string)($_POST['status'] ?? 'closed');

                if (mb_strlen($name) < 1 || mb_strlen($name) > 50) {
                    throw new InvalidArgumentException('Counter name must be between 1 and 50 characters.');
                }
                if (!in_array($status, ['open', 'closed'], true)) {
                    throw new InvalidArgumentException('Invalid counter status.');
                }
                if ($serviceId > 0) {
                    $service = q('SELECT id FROM services WHERE id = ?', [$serviceId])->fetch();
                    if (!$service) {
                        throw new InvalidArgumentException('The selected service does not exist.');
                    }
                } else {
                    $serviceId = 0;
                }
                if ($agentId > 0) {
                    $agent = q("SELECT id FROM users WHERE id = ? AND role = 'agent'", [$agentId])->fetch();
                    if (!$agent) {
                        throw new InvalidArgumentException('The selected agent does not exist.');
                    }
                } else {
                    $agentId = 0;
                }

                $serviceValue = $serviceId > 0 ? $serviceId : null;
                $agentValue   = $agentId > 0 ? $agentId : null;

                if ($id > 0) {
                    $exists = q('SELECT id FROM counters WHERE id = ?', [$id])->fetch();
                    if (!$exists) {
                        throw new InvalidArgumentException('Counter not found.');
                    }
                    q(
                        'UPDATE counters SET name = ?, service_id = ?, user_id = ?, status = ? WHERE id = ?',
                        [$name, $serviceValue, $agentValue, $status, $id]
                    );
                    flash('success', 'Counter updated.');
                } else {
                    q(
                        'INSERT INTO counters (name, service_id, user_id, status) VALUES (?, ?, ?, ?)',
                        [$name, $serviceValue, $agentValue, $status]
                    );
                    flash('success', 'Counter created.');
                }
                break;

            case 'counter_delete':
                $id = postInt('id');
                // Never delete a desk that is currently serving somebody.
                $activeCall = q(
                    "SELECT id FROM tickets
                     WHERE counter_id = ? AND status = 'called'
                       AND created_at >= CURDATE()
                       AND created_at < CURDATE() + INTERVAL 1 DAY
                     LIMIT 1",
                    [$id]
                )->fetch();
                if ($activeCall) {
                    throw new InvalidArgumentException(
                        'This counter has a current called ticket. Finish it before deleting the counter.'
                    );
                }
                q('DELETE FROM counters WHERE id = ?', [$id]);
                flash('success', 'Counter deleted. Old tickets keep the counter name.');
                break;

            // ---------------------------------------------------------------
            // AGENTS
            // ---------------------------------------------------------------
            case 'agent_save':
                $id    = postInt('id');
                $name  = trim((string)($_POST['name'] ?? ''));
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $pass  = (string)($_POST['password'] ?? '');

                if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Agent name must be between 2 and 100 characters.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Please enter a valid email address.');
                }

                if ($id > 0) {
                    $target = q("SELECT id FROM users WHERE id = ? AND role = 'agent'", [$id])->fetch();
                    if (!$target) {
                        throw new InvalidArgumentException('Agent not found.');
                    }
                    q("UPDATE users SET name = ?, email = ? WHERE id = ? AND role = 'agent'", [$name, $email, $id]);
                    flash('success', 'Agent updated. Use "Reset password" to set a new password.');
                } else {
                    if (strlen($pass) < 8) {
                        throw new InvalidArgumentException('The password must contain at least 8 characters.');
                    }
                    q(
                        "INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, 'agent')",
                        [$name, $email, password_hash($pass, PASSWORD_DEFAULT)]
                    );
                    flash('success', 'Agent created.');
                }
                break;

            case 'agent_reset':
                $id = postInt('id');
                $target = q(
                    "SELECT id, name FROM users WHERE id = ? AND role = 'agent'",
                    [$id]
                )->fetch();
                if (!$target) {
                    throw new InvalidArgumentException('Agent not found.');
                }
                $plain = randomPassword(10);
                q('UPDATE users SET password = ? WHERE id = ?', [password_hash($plain, PASSWORD_DEFAULT), $id]);
                // Shown once on the next page. Tell the admin to write it down.
                flash(
                    'success',
                    'Password for ' . (string)$target['name'] . ' reset to: ' . $plain
                    . '  (copy it now, it will not be shown again)'
                );
                break;

            case 'agent_delete':
                $id = postInt('id');
                if ($id === (int)$user['id']) {
                    throw new InvalidArgumentException('You cannot delete your own account.');
                }
                q("DELETE FROM users WHERE id = ? AND role = 'agent'", [$id]);
                flash('success', 'Agent deleted. Their counters are now unassigned.');
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    } catch (PDOException $e) {
        error_log('[SmartQueue] admin action failed: ' . $e->getMessage());
        if ((string)$e->getCode() === '23000') {
            flash('error', 'That value is already used (service prefix and email must be unique).');
        } else {
            flash('error', 'The action could not be completed. Check the server log.');
        }
    }

    redirect('index.php');
}

// ---------------------------------------------------------------------------
// Data for the page + edit forms
// ---------------------------------------------------------------------------
$editService = null;
$editCounter = null;
$editAgent   = null;

if (($id = getInt('edit_service')) > 0) {
    $editService = q('SELECT * FROM services WHERE id = ?', [$id])->fetch() ?: null;
}
if (($id = getInt('edit_counter')) > 0) {
    $editCounter = q('SELECT * FROM counters WHERE id = ?', [$id])->fetch() ?: null;
}
if (($id = getInt('edit_agent')) > 0) {
    $editAgent = q("SELECT * FROM users WHERE id = ? AND role = 'agent'", [$id])->fetch() ?: null;
}

$services = q(
    "SELECT s.*,
            (SELECT COUNT(*) FROM counters c WHERE c.service_id = s.id) AS counter_count,
            (SELECT COUNT(*) FROM tickets t
              WHERE t.service_id = s.id
                AND t.created_at >= CURDATE()
                AND t.created_at < CURDATE() + INTERVAL 1 DAY) AS today_tickets
     FROM services s
     ORDER BY s.name"
)->fetchAll();

$agents = q(
    "SELECT id, name, email, created_at FROM users WHERE role = 'agent' ORDER BY name"
)->fetchAll();

$counters = q(
    "SELECT * FROM v_counter_overview ORDER BY counter_name"
)->fetchAll();

$stats = q(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'waiting'), 0) AS waiting,
            COALESCE(SUM(status = 'served'), 0) AS served,
            COALESCE(SUM(status = 'absent'), 0) AS absent
     FROM tickets
     WHERE created_at >= CURDATE()
       AND created_at < CURDATE() + INTERVAL 1 DAY"
)->fetch();

$openCounters = (int)q("SELECT COUNT(*) AS c FROM counters WHERE status = 'open'")->fetch()['c'];

page_start('Admin dashboard', '../', 'admin');
?>

<section class="page-head">
    <div>
        <h1>Admin dashboard</h1>
        <p class="muted">Manage services, counters and agents. Data below is for today only.</p>
    </div>
    <div class="head-actions">
        <a class="btn btn-primary" href="report.php">Open reports</a>
        <a class="btn btn-ghost" href="../display/index.html" target="_blank" rel="noopener">Display screen</a>
    </div>
</section>

<section class="stats-grid" aria-label="Today's summary">
    <article class="stat-card">
        <p class="stat-label">Tickets today</p>
        <p class="stat-value"><?= (int)$stats['total'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Waiting now</p>
        <p class="stat-value"><?= (int)$stats['waiting'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Served today</p>
        <p class="stat-value"><?= (int)$stats['served'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Open counters</p>
        <p class="stat-value"><?= $openCounters ?></p>
    </article>
</section>

<!-- ====================================================================== -->
<!-- SERVICES                                                               -->
<!-- ====================================================================== -->
<section class="card" id="services" aria-labelledby="servicesTitle">
    <div class="card-head">
        <h2 id="servicesTitle">Services</h2>
        <span class="pill"><?= count($services) ?></span>
    </div>

    <form method="post" class="inline-form-grid" action="index.php#services">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="service_save">
        <input type="hidden" name="id" value="<?= $editService ? (int)$editService['id'] : 0 ?>">

        <div class="field">
            <label for="service_name">Service name</label>
            <input type="text" id="service_name" name="name" required minlength="2" maxlength="100"
                   value="<?= h((string)($editService['name'] ?? '')) ?>">
        </div>
        <div class="field field-small">
            <label for="service_prefix">Prefix</label>
            <input type="text" id="service_prefix" name="prefix" required maxlength="5"
                   pattern="[A-Za-z0-9]{1,5}" title="1 to 5 letters or digits"
                   value="<?= h((string)($editService['prefix'] ?? '')) ?>">
        </div>
        <div class="field field-check">
            <label for="service_active">
                <input type="checkbox" id="service_active" name="active" value="1"
                    <?= (!$editService || (int)$editService['active'] === 1) ? 'checked' : '' ?>>
                Active (visible to visitors)
            </label>
        </div>
        <div class="field-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editService ? 'Save service' : 'Add service' ?>
            </button>
            <?php if ($editService): ?>
                <a class="btn btn-ghost" href="index.php#services">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Prefix</th>
                    <th scope="col">Status</th>
                    <th scope="col">Counters</th>
                    <th scope="col">Tickets today</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$services): ?>
                <tr><td colspan="6" class="muted">No services yet. Add one above.</td></tr>
            <?php endif; ?>
            <?php foreach ($services as $service): ?>
                <tr>
                    <td><strong><?= h((string)$service['name']) ?></strong></td>
                    <td><code><?= h((string)$service['prefix']) ?></code></td>
                    <td><?= (int)$service['active'] === 1
                        ? '<span class="badge badge-served">Active</span>'
                        : '<span class="badge badge-cancelled">Inactive</span>' ?></td>
                    <td><?= (int)$service['counter_count'] ?></td>
                    <td><?= (int)$service['today_tickets'] ?></td>
                    <td class="row-actions">
                        <a class="btn btn-ghost btn-small" href="index.php?edit_service=<?= (int)$service['id'] ?>#services">Edit</a>
                        <form method="post" action="index.php" class="inline-form"
                              onsubmit="return confirm('Delete this service? This only works if it has no counters or tickets.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="service_delete">
                            <input type="hidden" name="id" value="<?= (int)$service['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-small">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- ====================================================================== -->
<!-- COUNTERS                                                               -->
<!-- ====================================================================== -->
<section class="card" id="counters" aria-labelledby="countersTitle">
    <div class="card-head">
        <h2 id="countersTitle">Counters</h2>
        <span class="pill"><?= count($counters) ?></span>
    </div>

    <form method="post" class="inline-form-grid" action="index.php#counters">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="counter_save">
        <input type="hidden" name="id" value="<?= $editCounter ? (int)$editCounter['id'] : 0 ?>">

        <div class="field">
            <label for="counter_name">Counter name</label>
            <input type="text" id="counter_name" name="name" required maxlength="50"
                   value="<?= h((string)($editCounter['name'] ?? '')) ?>">
        </div>
        <div class="field">
            <label for="counter_service">Service</label>
            <select id="counter_service" name="service_id">
                <option value="">— none —</option>
                <?php foreach ($services as $service): ?>
                    <option value="<?= (int)$service['id'] ?>"
                        <?= $editCounter && (int)$editCounter['service_id'] === (int)$service['id'] ? 'selected' : '' ?>>
                        <?= h((string)$service['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="counter_agent">Agent</label>
            <select id="counter_agent" name="user_id">
                <option value="">— unassigned —</option>
                <?php foreach ($agents as $agent): ?>
                    <option value="<?= (int)$agent['id'] ?>"
                        <?= $editCounter && (int)$editCounter['user_id'] === (int)$agent['id'] ? 'selected' : '' ?>>
                        <?= h((string)$agent['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field field-small">
            <label for="counter_status">Status</label>
            <select id="counter_status" name="status">
                <option value="closed" <?= !$editCounter || $editCounter['status'] === 'closed' ? 'selected' : '' ?>>Closed</option>
                <option value="open" <?= $editCounter && $editCounter['status'] === 'open' ? 'selected' : '' ?>>Open</option>
            </select>
        </div>
        <div class="field-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editCounter ? 'Save counter' : 'Add counter' ?>
            </button>
            <?php if ($editCounter): ?>
                <a class="btn btn-ghost" href="index.php#counters">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Counter</th>
                    <th scope="col">Service</th>
                    <th scope="col">Agent</th>
                    <th scope="col">Status</th>
                    <th scope="col">Now serving</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$counters): ?>
                <tr><td colspan="6" class="muted">No counters yet. Add one above.</td></tr>
            <?php endif; ?>
            <?php foreach ($counters as $counter): ?>
                <tr>
                    <td><strong><?= h((string)$counter['counter_name']) ?></strong></td>
                    <td><?= h((string)($counter['service_name'] ?? '—')) ?></td>
                    <td><?= h((string)($counter['agent_name'] ?? 'Unassigned')) ?></td>
                    <td>
                        <span class="badge <?= $counter['status'] === 'open' ? 'badge-served' : 'badge-cancelled' ?>">
                            <?= $counter['status'] === 'open' ? 'Open' : 'Closed' ?>
                        </span>
                    </td>
                    <td><?= h((string)($counter['current_ticket'] ?? '—')) ?></td>
                    <td class="row-actions">
                        <a class="btn btn-ghost btn-small" href="index.php?edit_counter=<?= (int)$counter['counter_id'] ?>#counters">Edit</a>
                        <form method="post" action="index.php" class="inline-form"
                              onsubmit="return confirm('Delete this counter? Historical tickets keep the counter name.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="counter_delete">
                            <input type="hidden" name="id" value="<?= (int)$counter['counter_id'] ?>">
                            <button type="submit" class="btn btn-danger btn-small">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- ====================================================================== -->
<!-- AGENTS                                                                 -->
<!-- ====================================================================== -->
<section class="card" id="agents" aria-labelledby="agentsTitle">
    <div class="card-head">
        <h2 id="agentsTitle">Agents</h2>
        <span class="pill"><?= count($agents) ?></span>
    </div>

    <form method="post" class="inline-form-grid" action="index.php#agents">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="agent_save">
        <input type="hidden" name="id" value="<?= $editAgent ? (int)$editAgent['id'] : 0 ?>">

        <div class="field">
            <label for="agent_name">Full name</label>
            <input type="text" id="agent_name" name="name" required minlength="2" maxlength="100"
                   value="<?= h((string)($editAgent['name'] ?? '')) ?>">
        </div>
        <div class="field">
            <label for="agent_email">Email address</label>
            <input type="email" id="agent_email" name="email" required maxlength="150"
                   value="<?= h((string)($editAgent['email'] ?? '')) ?>">
        </div>
        <?php if (!$editAgent): ?>
            <div class="field">
                <label for="agent_password">Initial password</label>
                <input type="password" id="agent_password" name="password" required minlength="8"
                       autocomplete="new-password">
            </div>
        <?php endif; ?>
        <div class="field-actions">
            <button type="submit" class="btn btn-primary">
                <?= $editAgent ? 'Save agent' : 'Add agent' ?>
            </button>
            <?php if ($editAgent): ?>
                <a class="btn btn-ghost" href="index.php#agents">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Created</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$agents): ?>
                <tr><td colspan="4" class="muted">No agents yet. Add one above, then assign them to a counter.</td></tr>
            <?php endif; ?>
            <?php foreach ($agents as $agent): ?>
                <tr>
                    <td><strong><?= h((string)$agent['name']) ?></strong></td>
                    <td><?= h((string)$agent['email']) ?></td>
                    <td><?= h(date('Y-m-d', strtotime((string)$agent['created_at']))) ?></td>
                    <td class="row-actions">
                        <a class="btn btn-ghost btn-small" href="index.php?edit_agent=<?= (int)$agent['id'] ?>#agents">Edit</a>
                        <form method="post" action="index.php" class="inline-form"
                              onsubmit="return confirm('Reset this agent\'s password? A new random password will be shown once.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="agent_reset">
                            <input type="hidden" name="id" value="<?= (int)$agent['id'] ?>">
                            <button type="submit" class="btn btn-warning btn-small">Reset password</button>
                        </form>
                        <form method="post" action="index.php" class="inline-form"
                              onsubmit="return confirm('Delete this agent? Their counters become unassigned.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="agent_delete">
                            <input type="hidden" name="id" value="<?= (int)$agent['id'] ?>">
                            <button type="submit" class="btn btn-danger btn-small">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
page_end();
