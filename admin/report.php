<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

/**
 * Admin reports: average wait/service time per service, tickets per agent.
 * Date filter + CSV export. All times are computed in SQL (seconds) and
 * displayed in minutes.
 */

$user = require_role('admin');

/** Validate a YYYY-MM-DD date from the query string. */
function parse_date_filter(?string $value): ?string
{
    $value = trim((string)$value);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        return null;
    }
    return $date->format('Y-m-d');
}

$from = parse_date_filter($_GET['from'] ?? null) ?? date('Y-m-d');
$to   = parse_date_filter($_GET['to'] ?? null) ?? date('Y-m-d');

if ($from > $to) {
    [$from, $to] = [$to, $from];
}

// SQL range: from 00:00 to the day after "to" (avoids missing 23:59:59).
$rangeParams = [$from, $to];

$summary = q(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'served'), 0)    AS served,
            COALESCE(SUM(status = 'absent'), 0)    AS absent,
            COALESCE(SUM(status = 'cancelled'), 0) AS cancelled,
            COALESCE(SUM(status = 'waiting'), 0)   AS waiting,
            ROUND(AVG(CASE WHEN called_at IS NOT NULL
                           THEN TIMESTAMPDIFF(SECOND, created_at, called_at) END) / 60, 1) AS avg_wait_min,
            ROUND(AVG(CASE WHEN status = 'served' AND finished_at IS NOT NULL
                           THEN TIMESTAMPDIFF(SECOND, called_at, finished_at) END) / 60, 1) AS avg_service_min
     FROM tickets
     WHERE created_at >= ?
       AND created_at < DATE_ADD(?, INTERVAL 1 DAY)",
    $rangeParams
)->fetch();

$serviceRows = q(
    "SELECT s.name AS service_name,
            s.prefix,
            COUNT(t.id) AS total,
            COALESCE(SUM(t.status = 'served'), 0)    AS served,
            COALESCE(SUM(t.status = 'absent'), 0)    AS absent,
            COALESCE(SUM(t.status = 'cancelled'), 0) AS cancelled,
            COALESCE(SUM(t.status = 'waiting'), 0)   AS waiting,
            ROUND(AVG(CASE WHEN t.called_at IS NOT NULL
                           THEN TIMESTAMPDIFF(SECOND, t.created_at, t.called_at) END) / 60, 1) AS avg_wait_min,
            ROUND(AVG(CASE WHEN t.status = 'served' AND t.finished_at IS NOT NULL
                           THEN TIMESTAMPDIFF(SECOND, t.called_at, t.finished_at) END) / 60, 1) AS avg_service_min
     FROM services s
     LEFT JOIN tickets t
            ON t.service_id = s.id
           AND t.created_at >= ?
           AND t.created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY s.id, s.name, s.prefix
     ORDER BY s.name",
    $rangeParams
)->fetchAll();

$agentRows = q(
    "SELECT u.name AS agent_name,
            u.email AS agent_email,
            COUNT(h.id) AS served_tickets,
            ROUND(AVG(CASE WHEN t.called_at IS NOT NULL AND t.finished_at IS NOT NULL
                           THEN TIMESTAMPDIFF(SECOND, t.called_at, t.finished_at) END) / 60, 1) AS avg_service_min
     FROM ticket_history h
     JOIN users u   ON u.id = h.changed_by
     JOIN tickets t ON t.id = h.ticket_id
     WHERE h.new_status = 'served'
       AND h.changed_at >= ?
       AND h.changed_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY u.id, u.name, u.email
     ORDER BY served_tickets DESC, u.name",
    $rangeParams
)->fetchAll();

// ---------------------------------------------------------------------------
// CSV export (before any HTML output)
// ---------------------------------------------------------------------------
$export = (string)($_GET['export'] ?? '');
if ($export !== '') {
    if (!in_array($export, ['services', 'agents'], true)) {
        http_response_code(400);
        exit('Unknown export type.');
    }

    /** Prevent CSV formula injection in spreadsheet programs. */
    function csv_safe(mixed $value): string
    {
        $text = (string)$value;
        if ($text !== '' && preg_match('/^[=+\-@]/', $text)) {
            return "'" . $text;
        }
        return $text;
    }

    $filename = 'report_' . $export . '_' . $from . '_to_' . $to . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM so Excel displays accents correctly.
    fwrite($out, "\xEF\xBB\xBF");

    if ($export === 'services') {
        fputcsv($out, [
            'Service', 'Prefix', 'Tickets', 'Served', 'Absent', 'Cancelled',
            'Still waiting', 'Avg wait (min)', 'Avg service (min)',
        ], ';', '"', '');
        foreach ($serviceRows as $row) {
            fputcsv($out, array_map('csv_safe', [
                $row['service_name'],
                $row['prefix'],
                (int)$row['total'],
                (int)$row['served'],
                (int)$row['absent'],
                (int)$row['cancelled'],
                (int)$row['waiting'],
                $row['avg_wait_min'] ?? '',
                $row['avg_service_min'] ?? '',
            ]), ';', '"', '');
        }
    } else {
        fputcsv($out, ['Agent', 'Email', 'Tickets served', 'Avg service (min)'], ';', '"', '');
        foreach ($agentRows as $row) {
            fputcsv($out, array_map('csv_safe', [
                $row['agent_name'],
                $row['agent_email'],
                (int)$row['served_tickets'],
                $row['avg_service_min'] ?? '',
            ]), ';', '"', '');
        }
    }

    fclose($out);
    exit;
}

$queryBase = ['from' => $from, 'to' => $to];
$todayUrl  = 'report.php?' . http_build_query(['from' => date('Y-m-d'), 'to' => date('Y-m-d')]);
$weekUrl   = 'report.php?' . http_build_query(['from' => date('Y-m-d', strtotime('-6 days')), 'to' => date('Y-m-d')]);
$monthUrl  = 'report.php?' . http_build_query(['from' => date('Y-m-01'), 'to' => date('Y-m-d')]);
$csvServices = 'report.php?' . http_build_query($queryBase + ['export' => 'services']);
$csvAgents   = 'report.php?' . http_build_query($queryBase + ['export' => 'agents']);

page_start('Reports', '../', 'report');
?>

<section class="page-head">
    <div>
        <h1>Reports</h1>
        <p class="muted">
            Period: <strong><?= h($from) ?></strong> to <strong><?= h($to) ?></strong>.
            Wait time = ticket created → called. Service time = called → finished.
        </p>
    </div>
    <div class="head-actions">
        <a class="btn btn-ghost" href="index.php">Back to dashboard</a>
    </div>
</section>

<section class="card">
    <form method="get" action="report.php" class="filter-bar">
        <div class="field field-small">
            <label for="from">From</label>
            <input type="date" id="from" name="from" value="<?= h($from) ?>" required>
        </div>
        <div class="field field-small">
            <label for="to">To</label>
            <input type="date" id="to" name="to" value="<?= h($to) ?>" required>
        </div>
        <div class="field-actions">
            <button type="submit" class="btn btn-primary">Apply filter</button>
        </div>
        <div class="quick-ranges" aria-label="Quick date ranges">
            <a href="<?= h($todayUrl) ?>">Today</a>
            <a href="<?= h($weekUrl) ?>">Last 7 days</a>
            <a href="<?= h($monthUrl) ?>">This month</a>
        </div>
    </form>
</section>

<section class="stats-grid" aria-label="Summary for the selected period">
    <article class="stat-card">
        <p class="stat-label">Tickets</p>
        <p class="stat-value"><?= (int)$summary['total'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Served</p>
        <p class="stat-value"><?= (int)$summary['served'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Absent / cancelled</p>
        <p class="stat-value"><?= (int)$summary['absent'] ?> / <?= (int)$summary['cancelled'] ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Average wait</p>
        <p class="stat-value"><?= h(format_minutes($summary['avg_wait_min'] !== null ? (float)$summary['avg_wait_min'] : null)) ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-label">Average service</p>
        <p class="stat-value"><?= h(format_minutes($summary['avg_service_min'] !== null ? (float)$summary['avg_service_min'] : null)) ?></p>
    </article>
</section>

<section class="card" aria-labelledby="serviceReportTitle">
    <div class="card-head">
        <h2 id="serviceReportTitle">Per service</h2>
        <a class="btn btn-primary btn-small" href="<?= h($csvServices) ?>">Export CSV</a>
    </div>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Service</th>
                    <th scope="col">Tickets</th>
                    <th scope="col">Served</th>
                    <th scope="col">Absent</th>
                    <th scope="col">Cancelled</th>
                    <th scope="col">Waiting</th>
                    <th scope="col">Avg wait</th>
                    <th scope="col">Avg service</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($serviceRows as $row): ?>
                <tr>
                    <td>
                        <strong><?= h((string)$row['service_name']) ?></strong>
                        <span class="muted">(<?= h((string)$row['prefix']) ?>)</span>
                    </td>
                    <td><?= (int)$row['total'] ?></td>
                    <td><?= (int)$row['served'] ?></td>
                    <td><?= (int)$row['absent'] ?></td>
                    <td><?= (int)$row['cancelled'] ?></td>
                    <td><?= (int)$row['waiting'] ?></td>
                    <td><?= h(format_minutes($row['avg_wait_min'] !== null ? (float)$row['avg_wait_min'] : null)) ?></td>
                    <td><?= h(format_minutes($row['avg_service_min'] !== null ? (float)$row['avg_service_min'] : null)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card" aria-labelledby="agentReportTitle">
    <div class="card-head">
        <h2 id="agentReportTitle">Tickets per agent</h2>
        <a class="btn btn-primary btn-small" href="<?= h($csvAgents) ?>">Export CSV</a>
    </div>
    <p class="muted small">Based on the ticket history: who marked tickets as served during the period.</p>

    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th scope="col">Agent</th>
                    <th scope="col">Email</th>
                    <th scope="col">Tickets served</th>
                    <th scope="col">Avg service</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$agentRows): ?>
                <tr><td colspan="4" class="muted">No served tickets in this period.</td></tr>
            <?php endif; ?>
            <?php foreach ($agentRows as $row): ?>
                <tr>
                    <td><strong><?= h((string)$row['agent_name']) ?></strong></td>
                    <td><?= h((string)$row['agent_email']) ?></td>
                    <td><?= (int)$row['served_tickets'] ?></td>
                    <td><?= h(format_minutes($row['avg_service_min'] !== null ? (float)$row['avg_service_min'] : null)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
page_end();
