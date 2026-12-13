<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

/**
 * Agent desk.
 * GET  agent/index.php                 -> HTML page
 * GET  agent/index.php?ajax=state      -> JSON state for polling
 * POST agent/index.php (action=...)    -> JSON action, returns the new state
 *
 * The agent only sees TODAY's tickets and only the counter assigned to them.
 */

$user = require_role(['agent', 'admin']);

function getUserCounter(int $userId): ?array
{
    $counter = q(
        "SELECT c.id, c.name, c.status, c.service_id, s.name AS service_name
         FROM counters c
         LEFT JOIN services s ON s.id = c.service_id
         WHERE c.user_id = ?
         ORDER BY (c.status = 'open') DESC, c.id
         LIMIT 1",
        [$userId]
    )->fetch();

    return $counter ?: null;
}

function agentState(?array $counter, int $userId): array
{
    if ($counter === null) {
        return [
            'counter'       => null,
            'current'       => null,
            'waiting'       => [],
            'waiting_count' => 0,
            'served_today'  => 0,
            'absent_today'  => 0,
            'server_time'   => date('c'),
        ];
    }

    $counterId = (int)$counter['id'];
    $serviceId = $counter['service_id'] !== null ? (int)$counter['service_id'] : null;

    $current = null;
    if ($serviceId !== null) {
        $current = q(
            "SELECT id, ticket_number, status, called_at,
                    DATE_FORMAT(called_at, '%H:%i') AS called_time,
                    TIMESTAMPDIFF(MINUTE, called_at, NOW()) AS minutes_since_call
             FROM tickets
             WHERE counter_id = ?
               AND status = 'called'
               AND created_at >= CURDATE()
               AND created_at < CURDATE() + INTERVAL 1 DAY
             ORDER BY called_at DESC, id DESC
             LIMIT 1",
            [$counterId]
        )->fetch() ?: null;
    }

    $waiting = [];
    $waitingCount = 0;
    if ($serviceId !== null) {
        $waitingCount = (int)q(
            "SELECT COUNT(*) AS c
             FROM tickets
             WHERE service_id = ?
               AND status = 'waiting'
               AND created_at >= CURDATE()
               AND created_at < CURDATE() + INTERVAL 1 DAY",
            [$serviceId]
        )->fetch()['c'];

        $waiting = q(
            "SELECT id, ticket_number,
                    DATE_FORMAT(created_at, '%H:%i') AS created_time,
                    GREATEST(0, TIMESTAMPDIFF(MINUTE, created_at, NOW())) AS wait_minutes
             FROM tickets
             WHERE service_id = ?
               AND status = 'waiting'
               AND created_at >= CURDATE()
               AND created_at < CURDATE() + INTERVAL 1 DAY
             ORDER BY created_at, id
             LIMIT 12",
            [$serviceId]
        )->fetchAll();
    }

    $servedToday = (int)q(
        "SELECT COUNT(*) AS c
         FROM ticket_history
         WHERE changed_by = ?
           AND new_status = 'served'
           AND changed_at >= CURDATE()
           AND changed_at < CURDATE() + INTERVAL 1 DAY",
        [$userId]
    )->fetch()['c'];

    $absentToday = (int)q(
        "SELECT COUNT(*) AS c
         FROM ticket_history
         WHERE changed_by = ?
           AND new_status = 'absent'
           AND changed_at >= CURDATE()
           AND changed_at < CURDATE() + INTERVAL 1 DAY",
        [$userId]
    )->fetch()['c'];

    return [
        'counter' => [
            'id'           => $counterId,
            'name'         => (string)$counter['name'],
            'status'       => (string)$counter['status'],
            'service_id'   => $serviceId,
            'service_name' => $counter['service_name'] !== null ? (string)$counter['service_name'] : null,
        ],
        'current' => $current ? [
            'id'            => (int)$current['id'],
            'ticket_number' => (string)$current['ticket_number'],
            'called_time'   => (string)$current['called_time'],
            'minutes_since_call' => max(0, (int)$current['minutes_since_call']),
        ] : null,
        'waiting' => array_map(static function (array $row): array {
            return [
                'id'            => (int)$row['id'],
                'ticket_number' => (string)$row['ticket_number'],
                'created_time'  => (string)$row['created_time'],
                'wait_minutes'  => (int)$row['wait_minutes'],
            ];
        }, $waiting),
        'waiting_count' => $waitingCount,
        'served_today'  => $servedToday,
        'absent_today'  => $absentToday,
        'server_time'   => date('c'),
    ];
}

/** Safe messages for procedure SIGNALs; raw SQL is only logged. */
function fail_action(PDOException $e): never
{
    error_log('[SmartQueue] agent action SQL error: ' . $e->getMessage());

    $known = [
        'Counter is closed or has no service'               => ['The counter is closed or has no service assigned.', 'no_service'],
        'Finish the current ticket before calling the next one' => ['Finish the current ticket first.', 'active_call'],
        'Only a called ticket can be recalled'              => ['Only the current called ticket can be recalled.', 'not_current'],
        'Status must be served, absent or cancelled'         => ['This ticket cannot be updated.', 'invalid_status'],
        'This ticket cannot change to that status'          => ['This ticket cannot be updated.', 'ticket_state'],
    ];
    foreach ($known as $needle => [$message, $code]) {
        if (str_contains($e->getMessage(), $needle)) {
            json_error($message, 409, $code);
        }
    }
    json_error('The action could not be completed. Please try again.', 500, 'server_error');
}

$counter = getUserCounter((int)$user['id']);

// ---------------------------------------------------------------------------
// JSON state for polling
// ---------------------------------------------------------------------------
if (($_GET['ajax'] ?? '') === 'state') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        json_error('Method not allowed.', 405, 'method_not_allowed');
    }
    json_response(['ok' => true, 'state' => agentState($counter, (int)$user['id'])]);
}

// ---------------------------------------------------------------------------
// JSON actions
// ---------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action'])) {
    require_csrf(true);

    if ($counter === null) {
        json_error('No counter is assigned to your account. Ask an administrator.', 409, 'no_counter');
    }
    if ($counter['service_id'] === null) {
        json_error('Your counter has no service assigned. Ask an administrator.', 409, 'no_service');
    }

    $action    = (string)$_POST['action'];
    $counterId = (int)$counter['id'];
    $ticketId  = filter_input(INPUT_POST, 'ticket_id', FILTER_VALIDATE_INT) ?: 0;

    try {
        switch ($action) {
            case 'call_next':
                if ($counter['status'] !== 'open') {
                    json_error('Open the counter before calling a ticket.', 409, 'counter_closed');
                }
                $rows = call_proc('call_next', [$counterId, (int)$user['id']]);
                $ticketId = isset($rows[0]['ticket_id']) ? (int)$rows[0]['ticket_id'] : 0;
                json_response([
                    'ok'      => true,
                    'message' => $ticketId > 0
                        ? 'Ticket ' . (string)$rows[0]['ticket_number'] . ' called.'
                        : 'No customers are waiting.',
                    'called'  => $ticketId > 0,
                    'state'   => agentState($counter, (int)$user['id']),
                ]);

            case 'recall':
                $owned = q(
                    "SELECT id FROM tickets
                     WHERE id = ? AND counter_id = ? AND status = 'called'
                       AND created_at >= CURDATE()
                       AND created_at < CURDATE() + INTERVAL 1 DAY",
                    [$ticketId, $counterId]
                )->fetch();
                if (!$owned) {
                    json_error('This ticket is not the current call for your counter.', 409, 'not_current');
                }
                call_proc('recall_ticket', [$ticketId, (int)$user['id']]);
                json_response([
                    'ok'      => true,
                    'message' => 'Ticket recalled.',
                    'state'   => agentState($counter, (int)$user['id']),
                ]);

            case 'finish':
                $newStatus = (string)($_POST['status'] ?? '');
                if (!in_array($newStatus, ['served', 'absent'], true)) {
                    json_error('Invalid ticket status.', 422, 'invalid_status');
                }
                $owned = q(
                    "SELECT id FROM tickets
                     WHERE id = ? AND counter_id = ? AND status = 'called'
                       AND created_at >= CURDATE()
                       AND created_at < CURDATE() + INTERVAL 1 DAY",
                    [$ticketId, $counterId]
                )->fetch();
                if (!$owned) {
                    json_error('This ticket is not the current call for your counter.', 409, 'not_current');
                }
                call_proc('finish_ticket', [$ticketId, $newStatus, (int)$user['id']]);
                json_response([
                    'ok'      => true,
                    'message' => $newStatus === 'served' ? 'Ticket marked as served.' : 'Ticket marked as absent.',
                    'state'   => agentState($counter, (int)$user['id']),
                ]);

            case 'toggle_counter':
                if ($counter['status'] === 'open') {
                    // Do not close the desk with a customer still called.
                    $called = q(
                        "SELECT id FROM tickets
                         WHERE counter_id = ? AND status = 'called'
                           AND created_at >= CURDATE()
                           AND created_at < CURDATE() + INTERVAL 1 DAY
                         LIMIT 1",
                        [$counterId]
                    )->fetch();
                    if ($called) {
                        json_error('Finish the current ticket before closing the counter.', 409, 'active_call');
                    }
                    q("UPDATE counters SET status = 'closed' WHERE id = ?", [$counterId]);
                    $message = 'Counter closed.';
                } else {
                    q("UPDATE counters SET status = 'open' WHERE id = ?", [$counterId]);
                    $message = 'Counter opened.';
                }
                $counter = getUserCounter((int)$user['id']);
                json_response([
                    'ok'      => true,
                    'message' => $message,
                    'state'   => agentState($counter, (int)$user['id']),
                ]);

            default:
                json_error('Unknown action.', 404, 'unknown_action');
        }
    } catch (PDOException $e) {
        fail_action($e);
    }
}

// ---------------------------------------------------------------------------
// HTML page
// ---------------------------------------------------------------------------
page_start('Agent desk', '../', 'agent');
?>

<section class="page-head">
    <div>
        <h1>Agent desk</h1>
        <p class="muted" id="deskSubtitle">
            Loading today's queue...
        </p>
    </div>
    <div class="counter-chip" id="counterChip" hidden>
        <span class="dot" id="counterDot" aria-hidden="true"></span>
        <span id="counterStatusText">Closed</span>
        <button type="button" class="btn btn-ghost btn-small" id="toggleCounterBtn">Open counter</button>
    </div>
</section>

<noscript>
    <div class="alert alert-error">JavaScript is required for automatic refresh and ticket actions.</div>
</noscript>

<div id="globalMessage" class="alert" role="status" aria-live="polite" hidden></div>

<!-- State shown when no counter is assigned -->
<section class="card empty-state" id="noCounterPanel" hidden>
    <h2>No counter assigned</h2>
    <p>Your account is not linked to a counter yet. An administrator must assign you to a counter on the dashboard, and give that counter a service.</p>
    <a class="btn btn-primary" href="../login.html">Back to login</a>
</section>

<div id="deskPanel" hidden>
    <section class="stats-grid" aria-label="Today's statistics">
        <article class="stat-card">
            <p class="stat-label">Now serving</p>
            <p class="stat-value" id="statCurrent">—</p>
        </article>
        <article class="stat-card">
            <p class="stat-label">Waiting for your service</p>
            <p class="stat-value" id="statWaiting">0</p>
        </article>
        <article class="stat-card">
            <p class="stat-label">Served by you today</p>
            <p class="stat-value" id="statServed">0</p>
        </article>
        <article class="stat-card">
            <p class="stat-label">Absent today</p>
            <p class="stat-value" id="statAbsent">0</p>
        </article>
    </section>

    <div class="agent-grid">
        <section class="card current-card" aria-labelledby="currentTitle">
            <h2 id="currentTitle">Current ticket</h2>

            <div id="noCurrent" class="empty-call">
                <p class="big-placeholder" aria-hidden="true">—</p>
                <p>No ticket is currently called.</p>
            </div>

            <div id="currentTicket" hidden>
                <p class="current-number" id="currentNumber">—</p>
                <p class="muted">
                    Called at <strong id="currentTime">—</strong>
                    · <span id="currentWait">0</span> min ago
                </p>

                <div class="action-row">
                    <button type="button" class="btn btn-warning" data-action="recall">Recall</button>
                    <button type="button" class="btn btn-success" data-action="finish" data-status="served">Served</button>
                    <button type="button" class="btn btn-danger" data-action="finish" data-status="absent">Absent</button>
                </div>
            </div>

            <div class="call-row">
                <button type="button" class="btn btn-primary btn-large" id="callNextBtn">
                    Call next ticket
                </button>
                <p class="hint" id="callHint">Finish the current ticket before calling the next one.</p>
            </div>
        </section>

        <section class="card" aria-labelledby="waitingTitle">
            <div class="card-head">
                <h2 id="waitingTitle">Waiting list</h2>
                <span class="pill" id="waitingPill">0</span>
            </div>
            <p class="muted small">First 12 customers for your service, today only.</p>

            <div class="table-wrap">
                <table class="data-table compact">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Ticket</th>
                            <th scope="col">Taken</th>
                            <th scope="col">Waiting</th>
                        </tr>
                    </thead>
                    <tbody id="waitingBody">
                        <tr><td colspan="4" class="muted">Loading...</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>

<script src="script.js" defer></script>
<?php
page_end();
