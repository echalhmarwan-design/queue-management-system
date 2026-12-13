<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Public JSON API used by the visitor page and the waiting-room display.
 *
 * GET  api.php?action=token
 * GET  api.php?action=services
 * GET  api.php?action=board
 * GET  api.php?action=ticket&id=12&token=...
 * POST api.php?action=take     (service_id, csrf_token)
 * POST api.php?action=cancel   (id, token, csrf_token)
 *
 * All SQL uses prepared statements. Database errors are logged, never shown.
 */

header('Cache-Control: no-store');

const API_TICKET_RATE_MAX      = 10;   // tickets...
const API_TICKET_RATE_SECONDS  = 600;  // ...per 10 minutes per IP
const API_DEFAULT_SERVICE_SEC  = 300;  // fallback: 5 minutes per customer

/**
 * Turn a stored-procedure SIGNAL into a safe JSON error.
 */
function handle_db_error(PDOException $e): never
{
    error_log('[SmartQueue] API SQL error: ' . $e->getMessage());

    $known = [
        'Service not found or not active'        => ['Service is not available.', 'service_unavailable'],
        'No counter is open for this service'    => ['No counter is open for this service.', 'no_counter'],
        'This ticket cannot change to that status' => ['This ticket cannot be cancelled now.', 'ticket_state'],
        'Only a called ticket can be recalled'   => ['This ticket cannot be recalled.', 'ticket_state'],
        'Finish the current ticket before calling the next one' => ['Finish the current ticket first.', 'active_call'],
        'Counter is closed or has no service'    => ['This counter is closed.', 'counter_closed'],
    ];

    foreach ($known as $needle => [$message, $code]) {
        if (str_contains($e->getMessage(), $needle)) {
            json_error($message, 409, $code);
        }
    }

    json_error('The action could not be completed. Please try again.', 500, 'server_error');
}

function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        json_error('Method not allowed.', 405, 'method_not_allowed');
    }
}

function ticket_token_from_request(): string
{
    $token = (string)($_REQUEST['token'] ?? '');
    if (strlen($token) !== 64 || !ctype_xdigit($token)) {
        json_error('Invalid ticket reference.', 400, 'invalid_token');
    }
    return $token;
}

/**
 * Load one of today's tickets. The public token acts as the visitor's secret.
 */
function fetch_ticket(int $ticketId, string $token): ?array
{
    $row = q(
        "SELECT t.id,
                t.ticket_number,
                t.status,
                t.counter_name,
                t.created_at,
                t.called_at,
                t.finished_at,
                DATE_FORMAT(t.created_at, '%H:%i') AS created_time,
                DATE_FORMAT(t.called_at, '%H:%i')  AS called_time,
                t.service_id,
                s.name   AS service_name,
                s.prefix AS service_prefix,
                (SELECT COUNT(*)
                   FROM tickets w
                  WHERE w.service_id = t.service_id
                    AND w.status = 'waiting'
                    AND w.created_at >= CURDATE()
                    AND w.created_at < CURDATE() + INTERVAL 1 DAY
                    AND (w.created_at < t.created_at
                         OR (w.created_at = t.created_at AND w.id < t.id))) AS people_ahead,
                (SELECT COUNT(*)
                   FROM tickets w
                  WHERE w.service_id = t.service_id
                    AND w.status = 'waiting'
                    AND w.created_at >= CURDATE()
                    AND w.created_at < CURDATE() + INTERVAL 1 DAY) AS total_waiting,
                (SELECT COUNT(*)
                   FROM counters c
                  WHERE c.service_id = t.service_id AND c.status = 'open') AS open_counters,
                (SELECT AVG(TIMESTAMPDIFF(SECOND, x.called_at, x.finished_at))
                   FROM tickets x
                  WHERE x.service_id = t.service_id
                    AND x.status = 'served'
                    AND x.finished_at >= CURDATE()
                    AND x.finished_at < CURDATE() + INTERVAL 1 DAY) AS avg_service_seconds
         FROM tickets t
         JOIN services s ON s.id = t.service_id
         WHERE t.id = ?
           AND t.public_token = ?
           AND t.created_at >= CURDATE()
           AND t.created_at < CURDATE() + INTERVAL 1 DAY
         LIMIT 1",
        [$ticketId, $token]
    )->fetch();

    // PDO returns false (not null) when the query has no row.
    return $row === false ? null : $row;
}

function ticket_payload(array $row): array
{
    $ahead  = max(0, (int)$row['people_ahead']);
    $status = (string)$row['status'];
    $avg    = (float)($row['avg_service_seconds'] ?? 0);
    if ($avg <= 0) {
        $avg = API_DEFAULT_SERVICE_SEC;
    }

    $position = null;
    $estimate = null;
    if ($status === 'waiting') {
        $position = $ahead + 1;
        $estimate = max(1, (int)ceil($ahead * $avg / 60));
    } elseif ($status === 'called') {
        $position = 0;
        $estimate = 0;
    }

    return [
        'id'              => (int)$row['id'],
        'ticket_number'   => (string)$row['ticket_number'],
        'status'          => $status,
        'service'         => [
            'id'     => (int)$row['service_id'],
            'name'   => (string)$row['service_name'],
            'prefix' => (string)$row['service_prefix'],
        ],
        'counter_name'    => $row['counter_name'] !== null ? (string)$row['counter_name'] : null,
        'position'        => $position,
        'people_ahead'    => $ahead,
        'total_waiting'   => (int)$row['total_waiting'],
        'estimated_minutes' => $estimate,
        'open_counters'   => (int)$row['open_counters'],
        'created_time'    => (string)$row['created_time'],
        'called_time'     => $row['called_time'] !== null ? (string)$row['called_time'] : null,
    ];
}

/**
 * Return the visitor's active ticket from the session, if it exists.
 * This is only an extra anti-spam check on top of the database rate limit.
 */
function session_active_ticket(): ?array
{
    $saved = $_SESSION['visitor_ticket'] ?? null;
    if (!is_array($saved) || empty($saved['id']) || empty($saved['token'])) {
        return null;
    }

    $row = fetch_ticket((int)$saved['id'], (string)$saved['token']);
    if ($row === null || !in_array($row['status'], ['waiting', 'called'], true)) {
        unset($_SESSION['visitor_ticket']);
        return null;
    }
    return [
        'ticket' => ticket_payload($row),
        'token'  => (string)$saved['token'],
    ];
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'services');

try {
    switch ($action) {
        // -------------------------------------------------------------------
        // CSRF token for the static visitor page
        // -------------------------------------------------------------------
        case 'token':
            require_method('GET');
            json_response([
                'ok'         => true,
                'csrf_token' => csrf_token(),
                'server_time' => date('c'),
            ]);

        // -------------------------------------------------------------------
        // Active services + today's waiting count + open counters
        // -------------------------------------------------------------------
        case 'services':
            require_method('GET');
            $services = q(
                "SELECT s.id,
                        s.name,
                        s.prefix,
                        COALESCE(w.people_waiting, 0) AS people_waiting,
                        (SELECT COUNT(*) FROM counters c
                          WHERE c.service_id = s.id AND c.status = 'open') AS open_counters,
                        (SELECT AVG(TIMESTAMPDIFF(SECOND, t.called_at, t.finished_at))
                           FROM tickets t
                          WHERE t.service_id = s.id
                            AND t.status = 'served'
                            AND t.finished_at >= CURDATE()
                            AND t.finished_at < CURDATE() + INTERVAL 1 DAY) AS avg_service_seconds
                 FROM services s
                 LEFT JOIN v_waiting_count w ON w.service_id = s.id
                 WHERE s.active = TRUE
                 ORDER BY s.name"
            )->fetchAll();

            $out = [];
            foreach ($services as $service) {
                $avg = (float)($service['avg_service_seconds'] ?? 0);
                if ($avg <= 0) {
                    $avg = API_DEFAULT_SERVICE_SEC;
                }
                $out[] = [
                    'id'             => (int)$service['id'],
                    'name'           => (string)$service['name'],
                    'prefix'         => (string)$service['prefix'],
                    'waiting'        => (int)$service['people_waiting'],
                    'open_counters'  => (int)$service['open_counters'],
                    'estimated_minutes' => (int)ceil(((int)$service['people_waiting']) * $avg / 60),
                ];
            }
            json_response(['ok' => true, 'services' => $out, 'server_time' => date('c')]);

        // -------------------------------------------------------------------
        // Waiting-room display: last 5 calls (today only)
        // -------------------------------------------------------------------
        case 'board':
            require_method('GET');
            $rows = q(
                "SELECT ticket_id, ticket_number, counter_name, service_name,
                        status, called_at, DATE_FORMAT(called_at, '%H:%i') AS called_time
                 FROM v_display_board
                 ORDER BY called_at DESC, ticket_id DESC
                 LIMIT 5"
            )->fetchAll();

            json_response([
                'ok'    => true,
                'items' => array_map(static function (array $row): array {
                    return [
                        'ticket_id'     => (int)$row['ticket_id'],
                        'ticket_number' => (string)$row['ticket_number'],
                        'counter_name'  => (string)($row['counter_name'] ?? '—'),
                        'service_name'  => (string)$row['service_name'],
                        'status'        => (string)$row['status'],
                        'called_at'     => (string)$row['called_at'],
                        'called_time'   => (string)$row['called_time'],
                    ];
                }, $rows),
                'server_time' => date('c'),
            ]);

        // -------------------------------------------------------------------
        // One ticket (used after refresh and for polling)
        // -------------------------------------------------------------------
        case 'ticket':
            require_method('GET');
            $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                json_error('Invalid ticket id.', 400, 'invalid_id');
            }
            $token = ticket_token_from_request();
            $row = fetch_ticket((int)$id, $token);
            if ($row === null) {
                json_error('Ticket not found for today.', 404, 'not_found');
            }
            json_response(['ok' => true, 'ticket' => ticket_payload($row)]);

        // -------------------------------------------------------------------
        // Create a ticket (CSRF + rate limit + one active ticket per session)
        // -------------------------------------------------------------------
        case 'take':
            require_method('POST');
            require_csrf(true);

            $existing = session_active_ticket();
            if ($existing !== null) {
                // Return the existing ticket so the page can restore it even if
                // the browser lost its localStorage copy.
                json_response([
                    'ok'           => false,
                    'error'        => 'You already have a ticket for today.',
                    'code'         => 'existing_ticket',
                    'ticket'       => $existing['ticket'],
                    'access_token' => $existing['token'],
                ], 409);
            }

            $limit = rate_limit('ticket_create', API_TICKET_RATE_MAX, API_TICKET_RATE_SECONDS);
            if (!$limit['allowed']) {
                header('Retry-After: ' . $limit['retry_after']);
                json_error(
                    'Too many tickets requested. Please wait a few minutes.',
                    429,
                    'rate_limited'
                );
            }

            $serviceId = filter_input(INPUT_POST, 'service_id', FILTER_VALIDATE_INT);
            if (!$serviceId || $serviceId < 1) {
                json_error('Please choose a service.', 422, 'invalid_service');
            }

            try {
                $rows = call_proc('take_ticket', [(int)$serviceId]);
            } catch (PDOException $e) {
                handle_db_error($e);
            }

            if (empty($rows[0]['ticket_id'])) {
                json_error('The ticket could not be created.', 500, 'server_error');
            }

            $ticketId = (int)$rows[0]['ticket_id'];
            $token    = (string)$rows[0]['public_token'];

            $_SESSION['visitor_ticket'] = ['id' => $ticketId, 'token' => $token];

            $row = fetch_ticket($ticketId, $token);
            if ($row === null) {
                json_error('The ticket was created but could not be loaded.', 500, 'server_error');
            }

            json_response([
                'ok'           => true,
                'ticket'       => ticket_payload($row),
                'access_token' => $token,
            ], 201);

        // -------------------------------------------------------------------
        // Cancel a waiting/called ticket
        // -------------------------------------------------------------------
        case 'cancel':
            require_method('POST');
            require_csrf(true);

            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                json_error('Invalid ticket id.', 400, 'invalid_id');
            }
            $token = ticket_token_from_request();

            $limit = rate_limit('ticket_cancel', 15, 600);
            if (!$limit['allowed']) {
                json_error('Too many cancellation attempts. Please wait.', 429, 'rate_limited');
            }

            $row = fetch_ticket((int)$id, $token);
            if ($row === null) {
                json_error('Ticket not found for today.', 404, 'not_found');
            }
            if (!in_array($row['status'], ['waiting', 'called'], true)) {
                json_error('This ticket can no longer be cancelled.', 409, 'ticket_state');
            }

            try {
                call_proc('finish_ticket', [(int)$id, 'cancelled', null]);
            } catch (PDOException $e) {
                handle_db_error($e);
            }

            if (isset($_SESSION['visitor_ticket']['id'])
                && (int)$_SESSION['visitor_ticket']['id'] === (int)$id) {
                unset($_SESSION['visitor_ticket']);
            }

            json_response(['ok' => true, 'status' => 'cancelled']);

        default:
            json_error('Unknown action.', 404, 'unknown_action');
    }
} catch (PDOException $e) {
    handle_db_error($e);
} catch (Throwable $e) {
    error_log('[SmartQueue] API error: ' . $e->getMessage());
    json_error('An unexpected error occurred. Please try again.', 500, 'server_error');
}
