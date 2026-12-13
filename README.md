# Smart Queue — Queue Management System

A small, complete queue-management system for a single site (town hall, clinic, student
office…). Visitors take a numbered ticket from a web page, agents call the next ticket from
a desk, and a waiting-room screen shows the last five calls. Administrators manage services,
counters, agents and reports.

The project is written in plain **PHP 8 + MySQL** with **no framework and no build step**.
It is intentionally simple enough for a student project, but it still applies the security
basics expected from a real application.

- **Staff interface:** English, blue theme (`#2455a4`), responsive.
- **Visitor interface:** French by default, with French / English / Arabic and RTL support.
- **Display screen:** French/English, large text for a TV or second monitor.

---

## 1. Pages and access

| Page | URL (inside the project folder) | Who can open it |
| --- | --- | --- |
| Staff login | `login.html` | Everyone |
| First-time setup | `setup.php` | Only while no administrator exists |
| Role redirect | `index.php` | Logged-in staff |
| Admin dashboard | `admin/index.php` | Administrators |
| Reports | `admin/report.php` | Administrators |
| Agent desk | `agent/index.php` | Agents and administrators |
| Visitor page | `visitor/index.html` | Everyone |
| Waiting-room display | `display/index.html` | Everyone |
| Public JSON API | `api.php` | Visitor page and display |

Example with XAMPP, folder name `queue-management-system`:

```
http://localhost/queue-management-system/setup.php
http://localhost/queue-management-system/login.html
http://localhost/queue-management-system/visitor/index.html
http://localhost/queue-management-system/display/index.html
```

If you serve the folder with PHP's built-in server:

```powershell
cd C:\xampp\htdocs\queue-management-system
C:\xampp\php\php.exe -S 127.0.0.1:8000 -t .
```

Then open `http://127.0.0.1:8000/setup.php`.

---

## 2. Requirements

- PHP **8.1 or newer** (tested with PHP 8.5.13), with the `pdo_mysql` and `mbstring`
  extensions enabled (both are on by default in XAMPP).
- MySQL **8.x** or MariaDB **10.4+** (tested with MariaDB 10.11.19 from XAMPP).
- Apache from XAMPP, or PHP's built-in web server.
- A modern browser. JavaScript must be enabled: the login form, visitor page, agent desk
  and display screen all use `fetch()`.
- Optional: **Docker Desktop** (or Docker Engine + Compose v2) if you prefer the provided
  container setup instead of XAMPP.

No Composer, npm or CDN is required. All CSS and JavaScript live in the project.

---

## 3. Installation (XAMPP or Docker)

1. **Copy the project**

   Put the `queue-management-system` folder inside `C:\xampp\htdocs\`.

2. **Start Apache and MySQL**

   Open the XAMPP Control Panel and start both services.

3. **Create the database**

   Import `database.sql` with phpMyAdmin (**Import** tab) or from a terminal:

   ```powershell
   cmd /c '"C:\xampp\mysql\bin\mysql.exe" -u root < database.sql'
   ```

   The script creates the `queue_management` database and **drops/recreates its tables**.
   Do not run it over data you want to keep. It also loads three sample services and three
   **closed** counters, and **no user accounts** — the first administrator is created in
   step 5.

4. **Check the settings in `config.php`**

   ```php
   const DB_HOST      = '127.0.0.1';
   const DB_PORT      = 3306;
   const DB_NAME      = 'queue_management';
   const DB_USER      = 'root';
   const DB_PASS      = '';                  // XAMPP default
   const APP_TIMEZONE = 'Europe/Paris';
   const IS_PRODUCTION = false;
   ```

   All database settings live only in this file. Change `APP_TIMEZONE` if you are not in
   the Paris time zone — “today” filters and report dates use it.

5. **Create the first administrator**

   Open `.../setup.php`, fill in the form, and submit. Once one administrator exists the
   page returns **403 Setup is locked** and cannot create another account. Delete
   `setup.php` in production for extra safety.

6. **Create an agent and assign a counter**

   Log in with the administrator account, then on the dashboard:

   - create an agent account under **Agents**;
   - edit a counter under **Counters**, choose its service and the agent, and set it to
     **Open**.

   A counter must be **open** for its service before visitors can take tickets for that
   service.

7. **Try the full flow**

   Open `visitor/index.html` in one browser (or private window), take a ticket, then open
   `agent/index.php` as the agent, press **Call next**, then **Served**. Open
   `display/index.html` on a second screen to see the call appear.

### Demo accounts

The fresh database contains **no accounts** on purpose. Use your own passwords when you go
through setup. For local testing you can create, for example:

| Role | Email | Password |
| --- | --- | --- |
| Administrator | `admin@example.com` | `AdminPass123` |
| Agent | `agent@example.com` | `AgentPass123` |

Passwords must be at least 8 characters. Do not use these examples in production.

### Docker installation (optional)

The repository includes a two-container setup:

- `app`: PHP 8.4 + Apache, with `pdo_mysql` and `mbstring`;
- `db`: MariaDB 10.11, with `database.sql` imported automatically on first start.

`docker-compose.yml` passes the database settings to `config.php` as environment variables,
so the same code works with XAMPP (defaults) and Docker.

**Prerequisites:** Docker Desktop (Windows/macOS) or Docker Engine + Compose v2 (Linux).

1. **Create your local environment file**

   ```powershell
   Copy-Item .env.example .env
   ```

   ```bash
   # macOS / Linux
   cp .env.example .env
   ```

   Open `.env` and change `DB_PASSWORD` and `DB_ROOT_PASSWORD`. The defaults are only for a
   quick local test. Do not expose this stack to the internet with the example passwords.

2. **Build and start**

   ```bash
   docker compose up --build -d
   ```

   The first start creates the MariaDB volume, runs `database.sql`, and starts Apache.

3. **Open the application**

   With the default `APP_PORT=8080`:

   ```
   http://localhost:8080/setup.php
   ```

   Create the first administrator there. The visitor page is
   `http://localhost:8080/visitor/index.html`, and the display is
   `http://localhost:8080/display/index.html`.

4. **Useful commands**

   ```bash
   docker compose ps                 # container status
   docker compose logs -f app        # Apache/PHP logs
   docker compose logs -f db         # MariaDB logs
   docker compose down               # stop, keep the database volume
   docker compose down -v            # stop and DELETE the database volume
   docker compose up --build -d      # rebuild after code changes
   ```

   Code is copied into the image, not bind-mounted. Rebuild the `app` service after changing
   PHP, CSS, JavaScript or HTML files.

5. **Re-import the database**

   `docker-entrypoint-initdb.d` scripts run only when the database volume is empty. To start
   from a clean schema again, run `docker compose down -v` and then
   `docker compose up --build -d`. This deletes all tickets and accounts.

   **The Docker database is separate from your XAMPP database.** It starts empty (apart from
   the sample services/counters) and does not copy existing XAMPP data. To move data, export
   it first and restore it after the containers are running:

   ```bash
   # on the host, with XAMPP MySQL running
   mysqldump -u root --result-file=backup.sql queue_management
   docker compose up -d --wait
   docker compose exec -T db sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD" queue_management' < backup.sql
   ```

   Changing `DB_PASSWORD` in `.env` after the first start does **not** change the password
   already stored in the MariaDB volume. Either recreate the volume (`down -v`, deletes data)
   or change it inside MariaDB with `ALTER USER`.

6. **Back up / restore**

   ```bash
   docker compose exec db sh -c 'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" queue_management' > backup.sql
   docker compose exec -T db sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD" queue_management' < backup.sql
   ```

   On Windows PowerShell, run both commands through `cmd /c`: PowerShell's `>` can write
   UTF-16 and does not support `<` redirection. For example:

   ```powershell
   cmd /c 'docker compose exec db sh -c "mariadb-dump -u root -p$MARIADB_ROOT_PASSWORD queue_management" > backup.sql'
   ```

**Container environment variables**

| Variable | Default in compose | Purpose |
| --- | --- | --- |
| `APP_PORT` | `8080` | Host port mapped to Apache port 80 |
| `APP_TIMEZONE` | `Europe/Paris` | Time zone used for “today” filters and reports |
| `APP_PRODUCTION` | `false` | Set `true` behind HTTPS in production |
| `DB_PASSWORD` | `queue_password` | Password for the `queue` application user |
| `DB_ROOT_PASSWORD` | `root_password` | MariaDB root password (never used by the app) |

Inside the app container, `DB_HOST=db`, `DB_PORT=3306`, `DB_NAME=queue_management` and
`DB_USER=queue` are set by compose. `config.php` reads all of them from the environment and
falls back to the XAMPP defaults when they are absent.

**Docker security notes**

- The database port is **not** published; only the web container is reachable.
- `.env` is excluded from the image, blocked by Apache, and ignored by Git (add it to
  `.gitignore` if you use Git).
- Apache denies `.env`, `.sql`, `.md`, `.yml`, `.ini` and other project files, and directory
  listings are disabled. Under XAMPP this uses `.htaccess`; keep `AllowOverride All` on the
  `htdocs` directory (the XAMPP default).
- The image runs Apache as `www-data`. The application only needs read access; it does not
  upload files.
- For production, terminate HTTPS at a reverse proxy or add a TLS-enabled proxy container,
  set `APP_PRODUCTION=true`, and use strong unique passwords.

### Free PHP hosting (InfinityFree, AwardSpace, ...)

Shared PHP hosting is the cheapest way to give the site a public URL (Vercel cannot run
PHP/MySQL). Docker is not involved:

1. In the host's control panel, create a database and note the host, database name, user and
   password.
2. Import `database-hosting.sql` with phpMyAdmin. It is the same schema as `database.sql`
   but without the `CREATE DATABASE` / `USE` lines, which shared hosts reject.
3. Upload the application files into the web root (`htdocs/` or `public_html/`).
4. Copy `config.local.php.example` to `config.local.php` and fill in the four database
   values. `config.local.php` is gitignored, so the password never reaches GitHub;
   `config.php` loads it automatically when present.
5. Open the public URL and run `setup.php` to create the first administrator.

`database-hosting.sql` and the deploy ZIP are produced from the same source; there is no
separate code branch.

---

## 4. What each page does

### Visitor page (`visitor/index.html`)

- Lists active services with today's waiting count, open-counter count and an estimated
  wait. A service with no open counter is shown as unavailable.
- **Take a ticket** creates the next number for that service (`A001`, `A002`, …).
  Numbering restarts at `001` every day for each service.
- Shows ticket number, status, position in the queue, estimated wait, counter name and
  creation time.
- The ticket is kept in `localStorage` (`smartqueue_ticket_v1`) so a page refresh, a browser
  restart or a lost session does not lose it. The visitor can read or cancel the ticket only
  with the secret token returned when the ticket was created.
- Polls the API every few seconds and updates position/status automatically. When the ticket
  is called, the page shows the counter name; when it is served, absent or cancelled, the
  action buttons change.
- **Cancel ticket** works only while the ticket is waiting or called.
- **Print ticket** opens the browser print dialog with a dedicated ticket-only stylesheet
  (`print.css`), useful for a thermal printer or A4.
- If no counter is open for a service, taking a ticket is refused with a clear message.
- Language buttons switch between **FR / EN / AR**. Arabic sets `dir="rtl"`, and the chosen
  language is remembered in `localStorage`.

### Agent desk (`agent/index.php`)

- Shows the agent's assigned counter, its service and its open/closed state.
- **Call next** takes the oldest waiting ticket for that service today. An agent cannot call
  a second ticket while one is still marked **called**; the action returns a clear 409 error.
- **Recall** repeats the current call (updates `called_at`, so the display highlights it
  again).
- **Served** and **Absent** finish the current ticket. Served/absent counters for the day are
  shown on the page.
- Shows the waiting list (next 12 tickets) with how long each visitor has waited.
- **Open/close counter** toggles the desk without leaving the page.
- The page polls its JSON state every 4 seconds and also refreshes when the tab becomes
  visible again. Buttons are disabled while a request is in flight.

### Waiting-room display (`display/index.html`)

- Shows the **last five calls of the day**, newest first, with ticket number, counter and
  service.
- Refreshes every **3 seconds**. A new call is highlighted for a few seconds.
- Optional chime: the **Activer le son** button enables Web Audio (browsers require a user
  click before audio can play) and stores the preference in `localStorage`.
- Clock, fullscreen button and a bilingual French/English layout for a public screen.

### Admin dashboard (`admin/index.php`)

- Today's summary: total tickets, waiting now, served today, open counters.
- **Services:** create, edit, activate/deactivate, delete. A service can only be deleted
  when it has no tickets and no counters; otherwise deactivate it.
- **Counters:** create, edit, assign a service and an agent, open/close, delete. A counter
  with a current **called** ticket cannot be deleted. Old tickets keep the counter name
  snapshot after deletion.
- **Agents:** create, edit name/email, reset password (a random 10-character password is
  shown once in a flash message), delete. Deleting an agent unassigns their counters.
- All state-changing actions use POST + CSRF and redirect back with a flash message.
- Destructive buttons ask for confirmation.

### Reports (`admin/report.php`)

- Date filter with quick ranges: **Today**, **Last 7 days**, **This month**.
- Summary: total tickets, served, absent/cancelled, **average wait** (created → called) and
  **average service time** (called → finished).
- **Per service** table: totals, statuses, average wait and average service time.
- **Tickets per agent**: served count and average service time, based on `ticket_history`.
- **CSV export** for both tables. Files are UTF-8 with a BOM, `;`-separated (Excel-friendly
  in French locales), and values that start with `=`, `+`, `-` or `@` are prefixed with `'`
  to prevent spreadsheet formula injection.

---

## 5. Business rules

- All “waiting”, “call next”, display, report-today and visitor queries are limited to the
  **current day** using `created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY`.
  Old waiting tickets from previous days are ignored instead of being called.
- Ticket numbers use the service prefix plus a daily sequence (`A001`, `A002`, …). The
  sequence is calculated inside a transaction in the `take_ticket` procedure.
- A visitor cannot take a second active ticket in the same PHP session. The API returns the
  existing ticket with a `409 existing_ticket` response.
- A ticket can only be taken when the service is active **and** at least one counter for that
  service is open.
- An agent can have only one current **called** ticket. `call_next` refuses to run while one
  exists.
- “Served” and “absent” are final. “Cancelled” is final too. Finishing a ticket writes a row
  to `ticket_history` for reporting.
- MySQL's session time zone is set from PHP's offset, so `CURDATE()` matches the application
  time zone.

---

## 6. Security notes

- **SQL injection:** every query uses PDO prepared statements; emulated prepares are
  disabled. Stored procedures are called through placeholders.
- **XSS:** all dynamic HTML output passes through `h()` (`htmlspecialchars` with
  `ENT_QUOTES`). JSON is encoded with `json_encode`.
- **CSRF:** every state-changing request (login, logout, setup, admin actions, agent actions,
  visitor take/cancel) requires a session CSRF token. Tokens are compared with
  `hash_equals`.
- **Sessions:** `session_regenerate_id(true)` on login, strict mode, cookies-only,
  `HttpOnly`, `SameSite=Lax`, and `Secure` automatically when HTTPS is detected.
- **Password storage:** `password_hash()` / `password_verify()` with PHP's default algorithm.
- **Brute force:** 5 failed logins for the same IP + email lock that pair for 15 minutes.
  Failures are recorded in `login_attempts` (IP is stored as a SHA-256 hash). Failed logins
  also sleep ~0.4 s.
- **Rate limiting:** ticket creation is limited to 10 per IP per 10 minutes; cancellations
  to 15 per IP per 10 minutes. Counters live in the `rate_limits` table, so restarting the
  session does not reset them.
- **Ticket privacy:** each ticket has a 64-character random `public_token`. Reading or
  cancelling a ticket requires both its id and its token, so guessing an id is not enough.
- **Errors:** PHP display errors are off. Raw SQL/PDO messages are written to the PHP error
  log and replaced by generic messages and correct HTTP status codes (400/401/403/404/409/422/
  429/500). SQL is never echoed.
- **Authorization:** `require_role()` protects the admin pages, the report page and agent
  actions. An agent cannot act on another counter's ticket.
- **Headers:** `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and
  `Cache-Control: no-store` on JSON responses.
- **No secrets in the repo:** database credentials are only in `config.php`; adjust them for
  each environment.

### Production checklist

1. Create a dedicated MySQL user with a strong password; do not use `root` with an empty
   password.
2. Set `IS_PRODUCTION = true` in `config.php` and serve the site over **HTTPS**. Secure
   cookies turn on automatically when HTTPS is detected (or `X-Forwarded-Proto: https` is
   present behind a trusted proxy).
3. Change `APP_TIMEZONE` to your real time zone.
4. Delete `setup.php` after the first administrator exists (it already locks itself).
5. Make sure PHP's error log is writable and monitor it.
6. Back up the database regularly (`mysqldump`).
7. If you use a reverse proxy, make sure it overwrites `X-Forwarded-Proto`; the application
   trusts that header only for cookie security, not for rate limiting.
8. Review the sample services/counters and remove anything you do not need.

---

## 7. Database

### Tables

| Table | Purpose |
| --- | --- |
| `users` | Administrators and agents (role `admin` / `agent`), hashed passwords |
| `services` | Ticket categories with a short prefix (`A`, `B`, `INFO`) and active flag |
| `counters` | Desks, optional agent and service, open/closed state |
| `tickets` | Ticket number, service, counter snapshot, status, timestamps, secret token |
| `ticket_history` | One row per status change, used by reports |
| `login_attempts` | Hashed IP + email + success flag, for brute-force lockout |
| `rate_limits` | Fixed-window counters per bucket + hashed IP |

### Stored procedures

| Procedure | Purpose |
| --- | --- |
| `take_ticket(service_id)` | Creates the next daily number, checks active service and open counter |
| `call_next(counter_id, user_id)` | Calls the oldest waiting ticket, refuses a second current call |
| `finish_ticket(ticket_id, status, user_id)` | Marks served/absent/cancelled and writes history |
| `recall_ticket(ticket_id, user_id)` | Updates `called_at` and history for a recall |

### Views

| View | Purpose |
| --- | --- |
| `v_waiting_count` | Today's waiting count per active service |
| `v_display_board` | Today's called/served/absent tickets for the display |
| `v_counter_overview` | Counters with agent, service and current ticket |

### Migration from the old schema

`database.sql` is a **fresh-install** script: it drops and recreates the database. If you
already have an older installation with data, do **not** import the whole file. Back up
first, then follow the migration notes at the very bottom of `database.sql`; they add
`tickets.public_token`, `tickets.counter_name`, `login_attempts` and `rate_limits`, change
the counter foreign key to `ON DELETE SET NULL`, and ask you to re-run the procedure/view
definitions. Old waiting tickets from previous days are intentionally ignored by the new
date filters.

---

## 8. Public API

All responses are JSON. Errors use `{ "ok": false, "error": "...", "code": "..." }` and an
appropriate HTTP status.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `api.php?action=token` | CSRF token for the visitor page |
| GET | `api.php?action=services` | Active services, waiting counts, open counters, estimates |
| GET | `api.php?action=board` | Last 5 calls of the day for the display |
| GET | `api.php?action=ticket&id=…&token=…` | One ticket (requires its secret token) |
| POST | `api.php?action=take` | Create a ticket (`service_id`, `csrf_token`) |
| POST | `api.php?action=cancel` | Cancel a ticket (`id`, `token`, `csrf_token`) |

Common error codes: `invalid_service`, `service_unavailable`, `no_counter`,
`existing_ticket`, `rate_limited`, `invalid_token`, `invalid_id`, `not_found`,
`ticket_state`, `csrf`, `method_not_allowed`.

The agent desk has its own endpoint: `agent/index.php?ajax=state` (GET) and
`agent/index.php` with POST `action=call_next|recall|finish|toggle_counter`. It requires an
agent session and CSRF token.

See `ENDPOINTS.md` for every page, API endpoint, POST action, field name and status code.

---

## 9. Project structure

```
queue-management-system/
├── config.php              Database, session, CSRF, auth, rate-limit and layout helpers
├── database.sql            Full schema, sample data, procedures, views, migration notes
├── ENDPOINTS.md            Every HTTP endpoint, request fields and test commands
├── Dockerfile              PHP 8.4 + Apache image with pdo_mysql and mbstring
├── docker-compose.yml      App + MariaDB 10.11, healthcheck and first-run SQL import
├── .dockerignore           Keeps secrets/docs/SQL dumps out of the image
├── .env.example            Template for Docker ports, time zone and passwords
├── .gitignore              Ignores .env, archives and editor files
├── .htaccess               Blocks dotfiles/docs in Apache (XAMPP) and disables listings
├── docker/
│   ├── apache-security.conf  Blocks dotfiles, .sql, .md, .yml and directory listings
│   └── php.ini               Production-friendly PHP defaults for the container
├── tests/
│   └── smoke.ps1             Read-only HTTP smoke test (public API, CSRF, redirects)
├── setup.php               One-time first administrator creation
├── login.html              Staff login form (static)
├── login.php               Login JSON endpoint + CSRF token endpoint
├── logout.php              Logout (POST + CSRF)
├── index.php               Redirects logged-in users by role
├── api.php                 Public JSON API for visitors and the display
├── admin/
│   ├── index.php           Admin dashboard and CRUD
│   └── report.php          Reports, date filter and CSV export
├── agent/
│   ├── index.php           Agent page, state JSON and action endpoint
│   └── script.js           Polling and button handling
├── visitor/
│   ├── index.html          Visitor page (FR default, EN/AR, RTL)
│   ├── script.js           Services, ticket, persistence, polling, printing
│   ├── style.css           Visitor theme and responsive/RTL layout
│   └── print.css           Ticket-only print stylesheet
├── display/
│   ├── index.html          Waiting-room board
│   ├── script.js           3-second polling, highlight and chime
│   └── style.css           Large-screen board theme
└── assets/
    ├── css/app.css         Shared staff theme
    ├── css/login.css       Login/setup theme
    └── js/login.js         Login form AJAX + CSRF token loading
```

---

## 10. Manual test checklist

The PHP files pass `php -l`, a fresh `database.sql` imports cleanly, and an automated
HTTP/integration suite covering the main flows passes. You can repeat the important checks
by hand:

For a quick read-only check of a running site, use the included smoke test:

```powershell
powershell -ExecutionPolicy Bypass -File .\tests\smoke.ps1 `
  -BaseUrl http://localhost/queue-management-system
```

Add `-AdminEmail admin@example.com -AdminPassword 'YourPassword'` to also verify the
authenticated admin/report/agent pages and logout. The script creates no data. Full details
are in `ENDPOINTS.md`.

1. `setup.php` creates the first admin, then shows **403 Setup is locked** on reload.
2. Login with a wrong password shows an error; 5 failures lock the account for 15 minutes.
3. Login succeeds, session cookie is `HttpOnly`, and logout requires POST + CSRF.
4. Admin creates a service, edits it, deactivates it, and cannot delete a service that has
   tickets or counters.
5. Admin creates an agent, edits name/email, resets the password (shown once), logs in with
   it, and deletes the agent.
6. Admin creates a counter, assigns service + agent, opens it, and cannot delete it while a
   ticket is called.
7. Visitor page lists services; taking a ticket for a service with no open counter is refused.
8. Visitor takes `A001`; refreshing the page restores the same ticket.
9. Another take in the same session returns `existing_ticket` instead of a second ticket.
10. Agent calls `A001`, sees it on the display with the counter name, and cannot call a
    second ticket until the first is finished.
11. Agent recalls, then marks the ticket served; visitor sees **Served**; served count is 1.
12. Agent marks a ticket absent; absent count increments.
13. Visitor cancels a waiting ticket; it disappears from the waiting count and cannot be
    cancelled again.
14. Old tickets inserted with yesterday's date do not appear in waiting counts, the display
    or “call next”.
15. Reports show today's totals, average wait/service times, per-service rows and
    per-agent rows; date filter changes the period; both CSV files download with a BOM.
16. Display refreshes every 3 seconds, highlights a new call, and the sound toggle plays a
    chime after a user click.
17. Visitor language switch updates all text; Arabic flips the layout to RTL; the choice is
    remembered after refresh.
18. Print button opens the browser print dialog with only the ticket visible.
19. Taking more than 10 tickets from one IP in 10 minutes returns `429`.
20. Phone/tablet widths have no horizontal scroll on visitor, login, admin or agent pages.

---

## 11. Troubleshooting

| Problem | Fix |
| --- | --- |
| `Database connection failed` | Start MySQL, check `DB_*` in `config.php`, make sure `queue_management` exists. |
| `403 Invalid or expired form token` | Reload the page; cookies must be enabled and the session must not have expired. |
| “No counter is open for this service” | In **Admin → Counters**, assign the service and set the counter to **Open**. |
| Admin sees “No counter is assigned” | Edit a counter, choose the agent, save, then open it. |
| Display does not make a sound | Browsers block audio until a click: press **Activer le son** once. |
| `database.sql` fails in phpMyAdmin | Import the whole file (it contains `DELIMITER` blocks); do not paste only part of it. |
| Times or “today” look wrong | Set `APP_TIMEZONE` in `config.php`; MySQL’s session time zone follows PHP. |
| Stored procedure call gives an unbuffered-query error | Already handled in `call_proc()` with buffered queries; make sure you use the provided PHP files, not an older copy. |
| Setup page says locked | An admin already exists; use `login.html`. To start over, re-import `database.sql` (this deletes data). |
| Docker: port 8080 already in use | Change `APP_PORT` in `.env`, then run `docker compose up -d` again. |
| Docker: database changes are ignored | `docker-entrypoint-initdb.d` runs only on an empty volume. Run `docker compose down -v` and start again. |
| Docker: app cannot connect to the database | Check `docker compose ps` and `docker compose logs db`; the app waits for the database healthcheck. Verify `DB_PASSWORD` in `.env` matches `MARIADB_PASSWORD`. |
| Docker: changed `DB_PASSWORD` but login fails | The password is set only when the volume is created. Recreate the volume (`down -v`, deletes data) or run `ALTER USER` inside MariaDB. |
| Docker: code changes do not appear | The image copies the code. Rebuild with `docker compose up --build -d`. |
| Display/API board returns 500 | The database schema is older than the code. The current `v_display_board` uses `called_at` and `tickets.counter_name`; import the current `database.sql` on a disposable DB or apply the migration notes at its bottom. |

---

## 12. Known limitations

- Polling (3–4 s), not WebSockets or server-sent events. Fine for one site and a few desks.
- An agent is assigned to one counter at a time: the desk uses the agent's first open
  counter (or first counter if none is open). Multi-counter switching would need a selector.
- No appointments, email/SMS notifications, or public API authentication beyond the visitor
  ticket token.
- The visitor ticket token is stored in `localStorage`; clearing site data loses access to
  the ticket (the visitor can still ask staff, and the queue itself is unaffected).
- Reports are day-based, not paginated, and CSV export is generated in memory. For very
  large installations, add indexes/archiving and stream the export.
- `setup.php` locks itself but is still present; delete it in production.
- The UI is intentionally plain PHP/HTML/CSS/JS with no framework, so there is no automated
  unit-test suite in the repository. The manual checklist above is the acceptance test.
- Tested on XAMPP (Apache, PHP 8.5.13, MariaDB 10.11.19). PHP 8.1–8.4 and MySQL 8 should
  work but were not all exercised.
- The Docker stack was built and run with Docker Desktop (PHP 8.4.28, MariaDB 10.11).
  On a fresh volume the smoke test passed 29/29, and a full setup → agent → ticket → call →
  serve → report → logout flow passed 24/24. If your platform needs different image tags or
  a TLS reverse proxy, adjust `Dockerfile` / `docker-compose.yml` accordingly.

---

## 13. License / use

This is a student/learning project. Add your school's or team's license before distributing
it publicly.
