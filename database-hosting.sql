-- ============================================================================
-- Smart Queue - schema for shared hosting (InfinityFree, AwardSpace, ...)
-- Import this file with phpMyAdmin into the database created in your panel.
-- Differences from database.sql: the CREATE DATABASE and USE statements are
-- removed because shared hosts only allow you to use the database they created.
-- ============================================================================

-- ============================================================================
-- Smart Queue - complete database schema, procedures and views
-- MySQL 8.x / MariaDB 10.4+ (tested on MariaDB 10.11 included with XAMPP)
--
-- FRESH INSTALL: import this whole file (phpMyAdmin or mysql CLI).
-- It DROPS and recreates the queue_management database, so do not run it on
-- a database that contains data you want to keep.
--
-- MIGRATION FROM THE OLD SCHEMA: see the migration notes at the very bottom.
-- ============================================================================


SET FOREIGN_KEY_CHECKS = 0;
DROP VIEW  IF EXISTS v_display_board;
DROP VIEW  IF EXISTS v_waiting_count;
DROP VIEW  IF EXISTS v_counter_overview;
DROP TABLE IF EXISTS ticket_history;
DROP TABLE IF EXISTS tickets;
DROP TABLE IF EXISTS rate_limits;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS counters;
DROP TABLE IF EXISTS services;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 1. USERS (admins and agents; visitors never log in)
-- ----------------------------------------------------------------------------
CREATE TABLE users (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    email      VARCHAR(150) NOT NULL UNIQUE,
    password   VARCHAR(255) NOT NULL,              -- password_hash() output
    role       ENUM('admin', 'agent') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 2. SERVICES (ticket categories, e.g. Information = prefix A)
-- ----------------------------------------------------------------------------
CREATE TABLE services (
    id     INT AUTO_INCREMENT PRIMARY KEY,
    name   VARCHAR(100) NOT NULL,
    prefix VARCHAR(5) NOT NULL UNIQUE,             -- A, B, INFO...
    active BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 3. COUNTERS (desks). An agent is assigned to one or more counters.
-- ----------------------------------------------------------------------------
CREATE TABLE counters (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(50) NOT NULL,
    user_id    INT NULL,
    service_id INT NULL,
    status     ENUM('open', 'closed') NOT NULL DEFAULT 'closed',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_counter_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_counter_service
        FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE SET NULL,
    INDEX idx_counter_service (service_id, status),
    INDEX idx_counter_user (user_id)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 4. TICKETS
-- public_token is a secret given to the visitor page so a ticket can only
-- be viewed/cancelled by the browser that created it.
-- counter_name is a snapshot: history stays readable if a counter is deleted.
-- ----------------------------------------------------------------------------
CREATE TABLE tickets (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    public_token  CHAR(64) NOT NULL,
    ticket_number VARCHAR(20) NOT NULL,
    service_id    INT NOT NULL,
    counter_id    INT NULL,
    counter_name  VARCHAR(50) NULL,
    status        ENUM('waiting', 'called', 'served', 'absent', 'cancelled')
                  NOT NULL DEFAULT 'waiting',
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    called_at     DATETIME NULL,
    finished_at   DATETIME NULL,
    CONSTRAINT uq_ticket_token UNIQUE (public_token),
    CONSTRAINT fk_ticket_service
        FOREIGN KEY (service_id) REFERENCES services(id),
    CONSTRAINT fk_ticket_counter
        FOREIGN KEY (counter_id) REFERENCES counters(id) ON DELETE SET NULL,
    INDEX idx_queue (service_id, status, created_at),
    INDEX idx_status_called (status, called_at),
    INDEX idx_counter_called (counter_id, status, called_at),
    INDEX idx_ticket_number (ticket_number, created_at)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 5. TICKET HISTORY (audit trail; one row per status change)
-- ----------------------------------------------------------------------------
CREATE TABLE ticket_history (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id  INT NOT NULL,
    old_status VARCHAR(20) NULL,
    new_status VARCHAR(20) NOT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    changed_by INT NULL,
    CONSTRAINT fk_history_ticket
        FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_history_user
        FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_history_ticket (ticket_id),
    INDEX idx_history_status (new_status, changed_at),
    INDEX idx_history_user (changed_by, changed_at)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 6. LOGIN ATTEMPTS (brute-force protection)
-- ----------------------------------------------------------------------------
CREATE TABLE login_attempts (
    id           BIGINT AUTO_INCREMENT PRIMARY KEY,
    ip_hash      CHAR(64) NOT NULL,                -- SHA-256, no raw IP stored
    email        VARCHAR(150) NOT NULL,
    success      TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_lookup (ip_hash, email, attempted_at)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- 7. RATE LIMITS (API ticket creation etc., survives session restarts)
-- ----------------------------------------------------------------------------
CREATE TABLE rate_limits (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    bucket       VARCHAR(64) NOT NULL,
    ip_hash      CHAR(64) NOT NULL,
    window_start BIGINT NOT NULL,                  -- unix timestamp of window
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT uq_rate_bucket_ip UNIQUE (bucket, ip_hash)
) ENGINE=InnoDB;

-- ----------------------------------------------------------------------------
-- SAMPLE DATA (safe to edit)
-- ----------------------------------------------------------------------------
INSERT INTO services (name, prefix, active) VALUES
    ('Information',  'A', TRUE),
    ('Payment',      'B', TRUE),
    ('Registration', 'C', TRUE);

-- Counters start closed: assign an agent and open them from the dashboard.
INSERT INTO counters (name, service_id, status) VALUES
    ('Counter 1', 1, 'closed'),
    ('Counter 2', 2, 'closed'),
    ('Counter 3', 3, 'closed');

-- No default user: open setup.php to create the first administrator.

-- ============================================================================
-- STORED PROCEDURES
-- ============================================================================
DELIMITER $$

-- ----------------------------------------------------------------------------
-- TAKE A TICKET
-- Creates A001, A002... for the service. Numbers restart at 001 each day.
-- Only allowed when the service is active AND at least one counter is open.
-- Returns one row: ticket_id, ticket_number, public_token, created_at.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS take_ticket$$
CREATE PROCEDURE take_ticket(IN p_service_id INT)
BEGIN
    DECLARE v_prefix       VARCHAR(5) DEFAULT NULL;
    DECLARE v_next         INT DEFAULT 1;
    DECLARE v_number       VARCHAR(20);
    DECLARE v_ticket_id    INT;
    DECLARE v_token        CHAR(64);
    DECLARE v_open_counter INT DEFAULT 0;

    -- Any SQL error rolls back the transaction before being re-thrown.
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    -- Lock the service row so two visitors cannot receive the same number.
    SELECT prefix INTO v_prefix
    FROM services
    WHERE id = p_service_id AND active = TRUE
    FOR UPDATE;

    IF v_prefix IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Service not found or not active';
    END IF;

    -- Do not hand out tickets if nobody can serve them.
    SELECT COUNT(*) INTO v_open_counter
    FROM counters
    WHERE service_id = p_service_id AND status = 'open';

    IF v_open_counter = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No counter is open for this service';
    END IF;

    -- Today's tickets only. The service row lock serialises this count.
    SELECT COUNT(*) + 1 INTO v_next
    FROM tickets
    WHERE service_id = p_service_id
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY;

    SET v_number = CONCAT(v_prefix, LPAD(v_next, 3, '0'));

    -- Random secret used by the visitor page (never shown in the URL).
    SET v_token = SHA2(CONCAT(UUID(), RAND(), NOW(6)), 256);

    INSERT INTO tickets (public_token, ticket_number, service_id)
    VALUES (v_token, v_number, p_service_id);

    SET v_ticket_id = LAST_INSERT_ID();

    INSERT INTO ticket_history (ticket_id, old_status, new_status)
    VALUES (v_ticket_id, NULL, 'waiting');

    COMMIT;

    SELECT v_ticket_id AS ticket_id,
           v_number    AS ticket_number,
           v_token     AS public_token,
           NOW()       AS created_at;
END$$

-- ----------------------------------------------------------------------------
-- CALL THE NEXT TICKET
-- Refuses to call a second ticket while this counter still has a called one.
-- Only today's waiting tickets are considered.
-- Returns one row (ticket_id is NULL when nobody is waiting).
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS call_next$$
CREATE PROCEDURE call_next(IN p_counter_id INT, IN p_user_id INT)
BEGIN
    DECLARE v_service_id   INT DEFAULT NULL;
    DECLARE v_counter_name VARCHAR(50) DEFAULT NULL;
    DECLARE v_active_ticket INT DEFAULT NULL;
    DECLARE v_ticket_id    INT DEFAULT NULL;
    DECLARE v_number       VARCHAR(20) DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    -- Lock the counter; it must be open and have a service.
    SELECT service_id, name INTO v_service_id, v_counter_name
    FROM counters
    WHERE id = p_counter_id AND status = 'open'
    FOR UPDATE;

    IF v_service_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Counter is closed or has no service';
    END IF;

    -- One active call per counter: finish/recall it first.
    SELECT id INTO v_active_ticket
    FROM tickets
    WHERE counter_id = p_counter_id
      AND status = 'called'
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
    LIMIT 1
    FOR UPDATE;

    IF v_active_ticket IS NOT NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Finish the current ticket before calling the next one';
    END IF;

    -- Oldest waiting ticket, today only. FOR UPDATE prevents two counters
    -- from calling the same ticket at the same time.
    SELECT id, ticket_number INTO v_ticket_id, v_number
    FROM tickets
    WHERE service_id = v_service_id
      AND status = 'waiting'
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
    ORDER BY created_at, id
    LIMIT 1
    FOR UPDATE;

    IF v_ticket_id IS NULL THEN
        COMMIT;
        SELECT NULL AS ticket_id, 'No customers waiting' AS message;
    ELSE
        UPDATE tickets
        SET status       = 'called',
            counter_id   = p_counter_id,
            counter_name = v_counter_name,
            called_at    = NOW(),
            finished_at  = NULL
        WHERE id = v_ticket_id;

        INSERT INTO ticket_history (ticket_id, old_status, new_status, changed_by)
        VALUES (v_ticket_id, 'waiting', 'called', p_user_id);

        COMMIT;

        SELECT t.id            AS ticket_id,
               t.ticket_number AS ticket_number,
               t.counter_name  AS counter_name,
               t.called_at     AS called_at
        FROM tickets t
        WHERE t.id = v_ticket_id;
    END IF;
END$$

-- ----------------------------------------------------------------------------
-- FINISH A TICKET (served / absent / cancelled)
-- Served and absent require a called ticket; cancellation is allowed while
-- waiting or called. Only today's tickets can be changed.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS finish_ticket$$
CREATE PROCEDURE finish_ticket(
    IN p_ticket_id INT,
    IN p_new_status VARCHAR(20),
    IN p_user_id INT
)
BEGIN
    DECLARE v_old_status VARCHAR(20) DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_new_status NOT IN ('served', 'absent', 'cancelled') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Status must be served, absent or cancelled';
    END IF;

    START TRANSACTION;

    SELECT status INTO v_old_status
    FROM tickets
    WHERE id = p_ticket_id
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
    FOR UPDATE;

    IF v_old_status IS NULL
       OR (p_new_status IN ('served', 'absent') AND v_old_status <> 'called')
       OR (p_new_status = 'cancelled' AND v_old_status NOT IN ('waiting', 'called')) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'This ticket cannot change to that status';
    END IF;

    UPDATE tickets
    SET status      = p_new_status,
        finished_at = NOW()
    WHERE id = p_ticket_id;

    INSERT INTO ticket_history (ticket_id, old_status, new_status, changed_by)
    VALUES (p_ticket_id, v_old_status, p_new_status, p_user_id);

    COMMIT;
END$$

-- ----------------------------------------------------------------------------
-- RECALL A TICKET (customer did not show up, call the same number again)
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS recall_ticket$$
CREATE PROCEDURE recall_ticket(IN p_ticket_id INT, IN p_user_id INT)
BEGIN
    DECLARE v_old_status VARCHAR(20) DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT status INTO v_old_status
    FROM tickets
    WHERE id = p_ticket_id
      AND status = 'called'
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
    FOR UPDATE;

    IF v_old_status IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Only a called ticket can be recalled';
    END IF;

    UPDATE tickets SET called_at = NOW() WHERE id = p_ticket_id;

    INSERT INTO ticket_history (ticket_id, old_status, new_status, changed_by)
    VALUES (p_ticket_id, 'called', 'called', p_user_id);

    COMMIT;
END$$

DELIMITER ;

-- ============================================================================
-- VIEWS (all limited to today where it makes sense)
-- ============================================================================

-- Recent calls for the waiting-room screen (API returns the first 5).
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

-- Number of people waiting right now, today only.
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

-- Counters with their agent, service and current ticket (admin overview).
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

-- ============================================================================
-- MIGRATION NOTES (only for an existing installation)
-- ============================================================================
-- 1. Back up first:    mysqldump -u root queue_management > backup.sql
-- 2. New tables:
--      CREATE TABLE login_attempts (...);   -- copy definitions above
--      CREATE TABLE rate_limits (...);
-- 3. New columns on tickets:
--      ALTER TABLE tickets
--        ADD COLUMN public_token CHAR(64) NULL AFTER id,
--        ADD COLUMN counter_name VARCHAR(50) NULL AFTER counter_id;
--      -- fill tokens for old rows, then make the column mandatory
--      UPDATE tickets SET public_token = SHA2(CONCAT(id, UUID()), 256)
--       WHERE public_token IS NULL;
--      ALTER TABLE tickets MODIFY public_token CHAR(64) NOT NULL,
--        ADD CONSTRAINT uq_ticket_token UNIQUE (public_token);
--      -- optional snapshot for old calls
--      UPDATE tickets t JOIN counters c ON c.id = t.counter_id
--         SET t.counter_name = c.name WHERE t.counter_name IS NULL;
-- 4. Allow counter deletion without losing ticket history:
--      ALTER TABLE tickets DROP FOREIGN KEY fk_ticket_counter;
--      ALTER TABLE tickets ADD CONSTRAINT fk_ticket_counter
--        FOREIGN KEY (counter_id) REFERENCES counters(id) ON DELETE SET NULL;
-- 5. Re-run the PROCEDURE and VIEW definitions from this file (they now
--    filter on CURDATE(), block a second call per counter and generate tokens).
-- 6. Existing "today" data is kept; old waiting tickets from previous days
--    are intentionally ignored by the new date filters.
-- ============================================================================
