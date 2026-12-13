-- ============================================================================
-- Smart Queue - views only (run this AFTER selecting your database)
-- Use when the main import reported "#1046 - No database selected".
-- Open phpMyAdmin, click your database in the left sidebar, open the SQL tab,
-- paste this whole file and press Go. CREATE OR REPLACE makes it safe to re-run.
-- ============================================================================

CREATE OR REPLACE VIEW v_display_board AS
SELECT t.id            AS ticket_id,
       t.ticket_number AS ticket_number,
       COALESCE(t.counter_name, c.name) AS counter_name,
       c.id            AS counter_id,
       s.name          AS service_name,
       t.status        AS status,
       t.called_at     AS called_at
FROM tickets t
JOIN services s ON s.id = t.service_id
LEFT JOIN counters c ON c.id = t.counter_id
WHERE t.called_at IS NOT NULL
  AND t.called_at >= CURDATE()
  AND t.called_at < CURDATE() + INTERVAL 1 DAY
  AND t.status IN ('called', 'served', 'absent')
ORDER BY t.called_at DESC, t.id DESC;

CREATE OR REPLACE VIEW v_waiting_count AS
SELECT s.id   AS service_id,
       s.name AS service_name,
       COUNT(t.id) AS people_waiting
FROM services s
LEFT JOIN tickets t
       ON t.service_id = s.id
      AND t.status = 'waiting'
      AND t.created_at >= CURDATE()
      AND t.created_at < CURDATE() + INTERVAL 1 DAY
WHERE s.active = TRUE
GROUP BY s.id, s.name;

CREATE OR REPLACE VIEW v_counter_overview AS
SELECT c.id     AS counter_id,
       c.name   AS counter_name,
       c.status AS status,
       u.name   AS agent_name,
       c.user_id AS user_id,
       s.name   AS service_name,
       c.service_id AS service_id,
       (SELECT t.ticket_number
          FROM tickets t
         WHERE t.counter_id = c.id
           AND t.status = 'called'
           AND t.created_at >= CURDATE()
           AND t.created_at < CURDATE() + INTERVAL 1 DAY
         ORDER BY t.called_at DESC
         LIMIT 1) AS current_ticket
FROM counters c
LEFT JOIN users u ON u.id = c.user_id
LEFT JOIN services s ON s.id = c.service_id;
