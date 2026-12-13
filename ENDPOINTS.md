# Smart Queue — HTTP endpoints and testing

Base URL examples:

| Setup | Base URL |
| --- | --- |
| XAMPP, folder `queue-management-system` | `http://localhost/queue-management-system` |
| PHP built-in server on port 8000 | `http://127.0.0.1:8000` |
| Docker Compose (default) | `http://localhost:8080` |

All JSON responses use:

```json
{ "ok": true }
```

Errors use an HTTP status plus:

```json
{ "ok": false, "error": "Human readable message", "code": "machine_code" }
```

CSRF failures return **403** with `"code": "csrf"`. 419 is intentionally not used:
Apache rewrites non-standard 4xx status codes to a 500.

---

## 1. Pages and static files

These are normal HTML/CSS/JS responses, not JSON.

| Method | Path | Access | Notes |
| --- | --- | --- | --- |
| GET | `/login.html` | Public | Staff login form |
| GET | `/setup.php` | Public only while no admin exists | 200 form, 403 `Setup is locked` after the first admin |
| POST | `/setup.php` | Same | Create the first administrator |
| GET | `/index.php` | Logged-in staff | 302 to the admin or agent page, otherwise login |
| GET | `/visitor/index.html` | Public | Visitor ticket page |
| GET | `/display/index.html` | Public | Waiting-room display |
| GET | `/admin/index.php` | Admin | Dashboard, CRUD forms, `?edit_service=ID`, `?edit_counter=ID`, `?edit_agent=ID` |
| GET | `/admin/report.php` | Admin | Reports and CSV export |
| GET | `/agent/index.php` | Agent or admin | Agent desk |
| GET | `/agent/index.php?ajax=state` | Agent or admin | JSON state used by polling |
| GET | `/assets/...`, `/visitor/style.css`, `/display/style.css` | Public | Static assets |

Anonymous access to `/admin/`, `/admin/report.php` and `/agent/` returns **302** to
`login.html`. A logged-in agent opening an admin-only page gets **403**.

---

## 2. Public visitor/display API — `api.php`

No login is required, but `take` and `cancel` need a CSRF token from
`api.php?action=token` in the same session.

If `action` is omitted, `api.php` behaves like `action=services`.

| Method | Endpoint | Body / query | Success |
| --- | --- | --- | --- |
| GET | `api.php?action=token` | — | 200 `{ ok, csrf_token, server_time }` |
| GET | `api.php?action=services` | — | 200 active services with waiting counts and estimates |
| GET | `api.php?action=board` | — | 200 last 5 calls of today |
| GET | `api.php?action=ticket` | `id`, `token` | 200 one ticket |
| POST | `api.php?action=take` | `csrf_token`, `service_id` | 201 `{ ok, ticket, access_token }` |
| POST | `api.php?action=cancel` | `csrf_token`, `id`, `token` | 200 `{ ok, status: "cancelled" }` |

### `GET api.php?action=services`

Returns services that are active. Example shape:

```json
{
  "ok": true,
  "services": [
    {
      "id": 1,
      "name": "Information",
      "prefix": "A",
      "waiting": 3,
      "open_counters": 1,
      "estimated_minutes": 9
    }
  ],
  "server_time": "2026-12-13T10:30:00+01:00"
}
```

### `GET api.php?action=board`

Returns at most five of today's called/served/absent tickets, newest first:

```json
{
  "ok": true,
  "items": [
    {
      "ticket_id": 12,
      "ticket_number": "A004",
      "counter_name": "Counter 1",
      "service_name": "Information",
      "status": "called",
      "called_at": "2026-12-13 10:25:00",
      "called_time": "10:25"
    }
  ],
  "server_time": "2026-12-13T10:30:00+01:00"
}
```

### `GET api.php?action=ticket&id=12&token=<64 hex characters>`

The token is the `access_token` returned when the ticket was created. The API only returns
**today's** ticket; old tickets return 404.

Possible errors: `400 invalid_id`, `400 invalid_token`, `404 not_found`.

### `POST api.php?action=take`

Form fields:

| Field | Required | Notes |
| --- | --- | --- |
| `csrf_token` | Yes | From `api.php?action=token` |
| `service_id` | Yes | Active service with at least one open counter |

Responses:

| Status | Code | Meaning |
| --- | --- | --- |
| 201 | — | Ticket created; response includes `access_token` |
| 409 | `existing_ticket` | This session already has a waiting/called ticket; response also includes its ticket/token |
| 409 | `service_unavailable` | Unknown or inactive service |
| 409 | `no_counter` | No counter is open for that service |
| 422 | `invalid_service` | Missing/non-numeric service id |
| 429 | `rate_limited` | More than 10 tickets from this IP in 10 minutes |
| 403 | `csrf` | Missing/wrong CSRF token |

### `POST api.php?action=cancel`

Fields: `csrf_token`, `id`, `token`.

Possible errors: `400 invalid_id`, `400 invalid_token`, `404 not_found`,
`409 ticket_state` (already served/absent/cancelled), `429 rate_limited` (15 attempts per
10 minutes), `403 csrf`.

### Method and action errors

- Wrong HTTP method on an API action: **405** `method_not_allowed`.
- Unknown action: **404** `unknown_action`.
- Unexpected server/database error: **500** `server_error` with a generic message; details
  go to the PHP error log only.

---

## 3. Login, logout and setup

### `GET login.php?action=csrf`

Returns a JSON token for the static login page:

```json
{ "ok": true, "csrf_token": "64 hex characters", "logged_in": false, "redirect": null }
```

If already logged in, `logged_in` is `true` and `redirect` is `index.php`.

### `POST login.php`

Form fields: `csrf_token`, `email`, `password`.

| Status | Meaning |
| --- | --- |
| 200 | `{ ok: true, redirect: "index.php" }` |
| 401 | Invalid email or password |
| 403 | Missing/invalid CSRF token |
| 422 | Invalid email format or empty fields |
| 429 | 5 failed attempts for this IP + email; locked for 15 minutes |
| 405 | GET without `action=csrf` |

A successful login regenerates the session id.

### `POST logout.php`

Form fields: `csrf_token`. Returns **302** to `login.html`. A GET request also redirects
(302) without destroying the session.

### `POST setup.php`

Only works while no administrator exists. Fields: `csrf_token`, `name`, `email`,
`password`, `password_confirm`. Success shows the “Setup complete” page (200); after that,
`GET setup.php` returns **403 Setup is locked**.

---

## 4. Admin dashboard actions — `admin/index.php`

All POSTs require an **admin session** and a `csrf_token` from the dashboard. They use the
POST/Redirect/GET pattern: success and validation errors both return **302** to
`admin/index.php`, with a flash message shown on the next page.

| `action` | Fields | Result |
| --- | --- | --- |
| `service_save` | `id` (0 = create), `name`, `prefix`, `active` (checkbox) | Create/update a service |
| `service_delete` | `id` | Delete only if no tickets and no counters |
| `counter_save` | `id`, `name`, `service_id`, `user_id`, `status` (`open`/`closed`) | Create/update a counter |
| `counter_delete` | `id` | Refused if a called ticket is still active |
| `agent_save` | `id` (0 = create), `name`, `email`, `password` (create only) | Create/update an agent |
| `agent_reset` | `id` | Reset to a random 10-character password, shown once in a flash |
| `agent_delete` | `id` | Delete an agent; their counters become unassigned |

Validation rules include: service name 2–100 chars, prefix 1–5 letters/digits, counter name
1–50 chars, agent name 2–100 chars, valid unique email, password at least 8 chars on create.

The edit forms are opened with `GET admin/index.php?edit_service=ID`,
`?edit_counter=ID` or `?edit_agent=ID`.

---

## 5. Admin reports — `admin/report.php`

`GET admin/report.php?from=YYYY-MM-DD&to=YYYY-MM-DD`

- Missing/invalid dates default to today.
- If `from` is after `to`, the two dates are swapped.
- The page shows totals, average wait (created → called), average service time
  (called → finished), per-service rows and per-agent served counts.

CSV export:

| Query | File |
| --- | --- |
| `?from=…&to=…&export=services` | Per-service CSV |
| `?from=…&to=…&export=agents` | Per-agent CSV |

CSV format: UTF-8 BOM, `;` separator, quoted values, formula-injection protection. An
unknown `export` value returns **400**.

---

## 6. Agent endpoints — `agent/index.php`

All agent actions require an agent/admin session, an assigned counter, and a CSRF token.
The token is in `<meta name="csrf-token" …>` on the page. Actions return JSON; they do not
redirect.

### `GET agent/index.php?ajax=state`

Returns the state used by the 4-second poll:

```json
{
  "ok": true,
  "state": {
    "counter": { "id": 1, "name": "Counter 1", "status": "open", "service_id": 1, "service_name": "Information" },
    "current": { "id": 12, "ticket_number": "A004", "called_time": "10:25", "minutes_since_call": 2 },
    "waiting": [ { "id": 13, "ticket_number": "A005", "created_time": "10:26", "wait_minutes": 4 } ],
    "waiting_count": 1,
    "served_today": 4,
    "absent_today": 0,
    "server_time": "2026-12-13T10:30:00+01:00"
  }
}
```

`counter` and `current` can be `null`. Anonymous requests get 302 to login.

### `POST agent/index.php`

Common field: `csrf_token`.

| `action` | Extra fields | Success |
| --- | --- | --- |
| `call_next` | — | 200 `{ ok, message, called, state }` |
| `recall` | `ticket_id` | 200 `{ ok, message, state }` |
| `finish` | `ticket_id`, `status` = `served` or `absent` | 200 `{ ok, message, state }` |
| `toggle_counter` | — | 200 `{ ok, message, state }` |

Error codes:

| Status | Code | Meaning |
| --- | --- | --- |
| 409 | `no_counter` | Agent has no assigned counter |
| 409 | `no_service` | Counter has no service |
| 409 | `counter_closed` | Cannot call while the counter is closed |
| 409 | `active_call` | Cannot close a counter with a current called ticket |
| 409 | `not_current` | Ticket is not this counter's current call |
| 409 | `ticket_state` | Stored procedure refused the status change |
| 422 | `invalid_status` | `finish` status is not `served`/`absent` |
| 403 | `csrf` | Missing/wrong CSRF token |
| 404 | `unknown_action` | Unknown action |
| 500 | `server_error` | Unexpected database error (details logged only) |

A counter can only have one current `called` ticket. `call_next` returns 409 until that
ticket is finished. Closing a counter with a current call is also refused.

---

## 7. Quick public API test

### PowerShell

```powershell
$base = 'http://localhost:8080'

Invoke-RestMethod "$base/api.php?action=services" | ConvertTo-Json -Depth 5
Invoke-RestMethod "$base/api.php?action=board"    | ConvertTo-Json -Depth 5

# Keep the session cookie so the CSRF token and ticket belong together.
$session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$token = (Invoke-RestMethod -WebSession $session "$base/api.php?action=token").csrf_token

$ticket = Invoke-RestMethod -WebSession $session -Method Post -Body @{
    csrf_token = $token
    service_id = 1
} "$base/api.php?action=take"

$ticket | ConvertTo-Json -Depth 5
Invoke-RestMethod -WebSession $session `
    "$base/api.php?action=ticket&id=$($ticket.ticket.id)&token=$($ticket.access_token)" |
    ConvertTo-Json -Depth 5
```

### curl

```bash
BASE=http://localhost:8080

curl -s "$BASE/api.php?action=services" | jq
curl -s "$BASE/api.php?action=board" | jq

TOKEN=$(curl -s -c cookies.txt "$BASE/api.php?action=token" | jq -r .csrf_token)
curl -s -b cookies.txt -c cookies.txt -X POST \
  -d "csrf_token=$TOKEN&service_id=1" \
  "$BASE/api.php?action=take" | jq
```

A `take` call returns `201` the first time. Calling it again in the same session returns
`409 existing_ticket` with the same ticket, which is expected.

---

## 8. Automated smoke test

The project includes a read-only PowerShell test:

```powershell
# Docker default
powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1

# XAMPP under htdocs
powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1 `
  -BaseUrl http://localhost/queue-management-system

# With authenticated admin page checks (no data is created)
powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1 `
  -BaseUrl http://localhost/queue-management-system `
  -AdminEmail admin@example.com -AdminPassword 'YourPassword'
```

It checks static pages/assets, public API responses, CSRF rejection, anonymous redirects,
login token endpoints, and optionally logs in to read the admin dashboard, report and agent
pages, then logs out. It does **not** create tickets, users, services or counters, so it is
safe on a database with real data. Exit code `0` means every check passed.

> If the board check returns **500**, the database is probably an older schema. The current
> `database.sql` needs `tickets.counter_name`, `tickets.public_token CHAR(64)`,
> `login_attempts`, and the current `v_display_board` view (which uses `called_at`, not
> `announced_at`). Import the current `database.sql` on a disposable database, or apply the
> migration notes at the bottom of that file.

For the full create → call → serve/cancel flow, use a **disposable database** and the manual
checklist in `README.md` (section 10), or the browser flow below.

---

## 9. Manual browser flow

1. Open `setup.php` and create the first admin (fresh database only).
2. Log in at `login.html`.
3. In the dashboard, create an agent under **Agents**.
4. Edit **Counter 1**, choose a service and the agent, save, then set it **Open**.
5. Open `visitor/index.html` in a private window, choose the service, take a ticket.
6. Refresh the visitor page: the same ticket must come back.
7. Log in as the agent in another browser/private window, open `agent/index.php`.
8. Press **Call next**; the ticket appears on `display/index.html`.
9. Try **Call next** again: it must be refused until the current ticket is finished.
10. Press **Served** or **Absent**; the visitor page updates on its next poll.
11. Check `admin/report.php` for today’s totals and download both CSV files.
12. Log out; admin/agent pages must redirect to login again.

---

## 10. Common status codes

| Status | Used for |
| --- | --- |
| 200 | Normal page/JSON success |
| 201 | Visitor ticket created |
| 302 | Login redirect, POST/Redirect/GET, logout, anonymous protected page |
| 400 | Bad date/export, invalid ticket id/token |
| 401 | Wrong login credentials |
| 403 | Setup locked, role not allowed, missing/expired CSRF token |
| 404 | Unknown action, ticket not found |
| 405 | Wrong HTTP method |
| 409 | Business-rule conflict (existing ticket, no counter, active call, wrong ticket state) |
| 422 | Invalid form value |
| 429 | Login lockout or API rate limit |
| 500 | Unexpected server/database error (generic message, details in the log) |
