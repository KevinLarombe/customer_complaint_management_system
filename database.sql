CREATE DATABASE IF NOT EXISTS complaint_resolution_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE complaint_resolution_db;

DROP PROCEDURE IF EXISTS sp_update_ticket_status;
DROP PROCEDURE IF EXISTS sp_add_progress_note;
DROP FUNCTION IF EXISTS fn_ticket_is_active;

DROP TABLE IF EXISTS progress_notes;
DROP TABLE IF EXISTS tickets;
DROP TABLE IF EXISTS user_accounts;
DROP TABLE IF EXISTS roles;
DROP TABLE IF EXISTS ticket_statuses;
DROP TABLE IF EXISTS priorities;
DROP TABLE IF EXISTS issue_categories;
DROP TABLE IF EXISTS technicians;
DROP TABLE IF EXISTS subscribers;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
  user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(50) NULL,
  password_hash VARCHAR(255) NULL,
  role VARCHAR(20) NOT NULL,
  full_name VARCHAR(100) NOT NULL,
  service_address VARCHAR(255) NULL,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_role_name (role, full_name),
  CONSTRAINT chk_users_role
    CHECK (role IN ('subscriber', 'technician', 'support_staff')),
  CONSTRAINT chk_users_role_fields
    CHECK (
      (role = 'subscriber'
        AND username IS NULL
        AND password_hash IS NULL
        AND service_address IS NOT NULL)
      OR
      (role = 'technician'
        AND service_address IS NULL
        AND (
          (username IS NULL AND password_hash IS NULL)
          OR
          (username IS NOT NULL AND password_hash IS NOT NULL)
        ))
      OR
      (role = 'support_staff'
        AND username IS NOT NULL
        AND password_hash IS NOT NULL
        AND service_address IS NULL)
    )
) ENGINE=InnoDB;

CREATE TABLE tickets (
  ticket_id VARCHAR(20) NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NULL,
  category VARCHAR(30) NOT NULL,
  priority VARCHAR(20) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Open',
  opened_date DATE NOT NULL,
  resolution_summary TEXT NULL,
  PRIMARY KEY (ticket_id),
  KEY idx_tickets_customer_date (customer_id, opened_date),
  KEY idx_tickets_technician_date (technician_id, opened_date),
  KEY idx_tickets_status_date (status, opened_date),
  CONSTRAINT fk_tickets_customer
    FOREIGN KEY (customer_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_tickets_technician
    FOREIGN KEY (technician_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT chk_tickets_category
    CHECK (category IN (
      'No internet',
      'Slow speed',
      'Billing concern',
      'Intermittent',
      'Router issue'
    )),
  CONSTRAINT chk_tickets_priority
    CHECK (priority IN ('High', 'Medium', 'Low')),
  CONSTRAINT chk_tickets_status
    CHECK (status IN ('Open', 'Assigned', 'Resolved', 'Closed')),
  CONSTRAINT chk_assigned_ticket_has_technician
    CHECK (status <> 'Assigned' OR technician_id IS NOT NULL),
  CONSTRAINT chk_closed_ticket_has_summary
    CHECK (
      status <> 'Closed'
      OR (
        resolution_summary IS NOT NULL
        AND CHAR_LENGTH(TRIM(resolution_summary)) > 0
      )
    )
) ENGINE=InnoDB;

CREATE TABLE progress_notes (
  progress_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ticket_id VARCHAR(20) NOT NULL,
  author_user_id INT UNSIGNED NOT NULL,
  progress_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  progress_note TEXT NOT NULL,
  PRIMARY KEY (progress_id),
  KEY idx_progress_ticket_timestamp (ticket_id, progress_timestamp),
  KEY idx_progress_author (author_user_id),
  CONSTRAINT fk_progress_ticket
    FOREIGN KEY (ticket_id) REFERENCES tickets (ticket_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_progress_author
    FOREIGN KEY (author_user_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT chk_progress_note_content
    CHECK (
      CHAR_LENGTH(TRIM(progress_note)) > 0
      AND CHAR_LENGTH(progress_note) <= 5000
    )
) ENGINE=InnoDB;

INSERT INTO users
  (user_id, username, password_hash, role, full_name, service_address)
VALUES
  (1, NULL, NULL, 'subscriber', 'Amy Cruz', 'Block 1'),
  (2, NULL, NULL, 'subscriber', 'Bong Lim', 'Block 4'),
  (3, NULL, NULL, 'subscriber', 'Cia Yu', 'Block 2'),
  (4, NULL, NULL, 'subscriber', 'Dan Paz', 'Block 5'),
  (5, NULL, NULL, 'technician', 'Rai Ong', NULL),
  (6, NULL, NULL, 'technician', 'Kim Tan', NULL);

INSERT INTO tickets
  (ticket_id, customer_id, category, priority, technician_id, status, opened_date)
VALUES
  ('TK-01', 1, 'No internet',  'High',   5, 'Resolved', '2026-10-01'),
  ('TK-02', 2, 'Slow speed',   'Medium', 6, 'Assigned', '2026-10-02'),
  ('TK-03', 1, 'Billing concern', 'Low', 6, 'Open',     '2026-10-04'),
  ('TK-04', 3, 'No internet',  'High',   5, 'Assigned', '2026-10-05'),
  ('TK-05', 4, 'Intermittent','Medium', 6, 'Open',      '2026-10-06'),
  ('TK-06', 2, 'Router issue','Medium', 5, 'Open',      '2026-10-07');

DROP TRIGGER IF EXISTS trg_tickets_validate_insert;
DROP TRIGGER IF EXISTS trg_tickets_validate_update;
DROP TRIGGER IF EXISTS trg_progress_notes_authorized;
DROP TRIGGER IF EXISTS trg_progress_notes_authorized_update;
DROP TRIGGER IF EXISTS trg_users_preserve_referenced_roles;

DELIMITER //

CREATE PROCEDURE sp_update_ticket_status(
  IN p_ticket_id VARCHAR(20),
  IN p_status VARCHAR(20),
  IN p_resolution_summary TEXT
)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM tickets WHERE ticket_id = p_ticket_id
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket does not exist';
  END IF;

  IF p_status IS NULL
     OR p_status NOT IN ('Open', 'Assigned', 'Resolved', 'Closed') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid ticket status';
  END IF;

  IF p_status = 'Closed'
     AND CHAR_LENGTH(TRIM(COALESCE(p_resolution_summary, ''))) = 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'A resolution summary is required to close a ticket';
  END IF;

  UPDATE tickets
  SET status = p_status,
      resolution_summary = CASE
        WHEN CHAR_LENGTH(TRIM(COALESCE(p_resolution_summary, ''))) = 0
          THEN resolution_summary
        ELSE p_resolution_summary
      END
  WHERE ticket_id = p_ticket_id;
END//

CREATE PROCEDURE sp_add_progress_note(
  IN p_ticket_id VARCHAR(20),
  IN p_author_user_id INT UNSIGNED,
  IN p_progress_note TEXT
)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM tickets WHERE ticket_id = p_ticket_id
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket does not exist';
  END IF;

  IF NOT EXISTS (
    SELECT 1
    FROM tickets t
    JOIN users u ON u.user_id = p_author_user_id
    WHERE t.ticket_id = p_ticket_id
      AND t.technician_id = p_author_user_id
      AND u.role = 'technician'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Only the assigned technician can write a progress note';
  END IF;

  IF CHAR_LENGTH(TRIM(COALESCE(p_progress_note, ''))) = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Progress note cannot be empty';
  END IF;

  IF CHAR_LENGTH(p_progress_note) > 5000 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Progress note cannot exceed 5000 characters';
  END IF;

  INSERT INTO progress_notes (ticket_id, author_user_id, progress_note)
  VALUES (p_ticket_id, p_author_user_id, p_progress_note);
END//

CREATE FUNCTION fn_ticket_is_active(p_status VARCHAR(20))
RETURNS TINYINT
DETERMINISTIC
NO SQL
RETURN p_status IS NOT NULL
  AND UPPER(p_status) NOT IN ('RESOLVED', 'CLOSED')//

CREATE TRIGGER trg_tickets_validate_insert
BEFORE INSERT ON tickets
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM users
    WHERE user_id = NEW.customer_id AND role = 'subscriber'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Ticket customer must be a subscriber';
  END IF;

  IF NEW.technician_id IS NOT NULL
     AND NOT EXISTS (
       SELECT 1 FROM users
       WHERE user_id = NEW.technician_id AND role = 'technician'
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Assigned user must have the technician role';
  END IF;

  IF NEW.status = 'Closed'
     AND CHAR_LENGTH(TRIM(COALESCE(NEW.resolution_summary, ''))) = 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'A resolution summary is required to close a ticket';
  END IF;
END//

CREATE TRIGGER trg_tickets_validate_update
BEFORE UPDATE ON tickets
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM users
    WHERE user_id = NEW.customer_id AND role = 'subscriber'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Ticket customer must be a subscriber';
  END IF;

  IF NEW.technician_id IS NOT NULL
     AND NOT EXISTS (
       SELECT 1 FROM users
       WHERE user_id = NEW.technician_id AND role = 'technician'
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Assigned user must have the technician role';
  END IF;

  IF NEW.status = 'Closed'
     AND CHAR_LENGTH(TRIM(COALESCE(NEW.resolution_summary, ''))) = 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'A resolution summary is required to close a ticket';
  END IF;
END//

CREATE TRIGGER trg_progress_notes_authorized
BEFORE INSERT ON progress_notes
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM tickets t
    JOIN users u ON u.user_id = NEW.author_user_id
    WHERE t.ticket_id = NEW.ticket_id
      AND t.technician_id = NEW.author_user_id
      AND u.role = 'technician'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Only the assigned technician can write a progress note';
  END IF;
END//

CREATE TRIGGER trg_progress_notes_authorized_update
BEFORE UPDATE ON progress_notes
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM tickets t
    JOIN users u ON u.user_id = NEW.author_user_id
    WHERE t.ticket_id = NEW.ticket_id
      AND t.technician_id = NEW.author_user_id
      AND u.role = 'technician'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Only the assigned technician can be the progress note author';
  END IF;
END//

CREATE TRIGGER trg_users_preserve_referenced_roles
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
  IF NEW.role <> OLD.role
     AND NEW.role <> 'subscriber'
     AND EXISTS (
       SELECT 1 FROM tickets WHERE customer_id = OLD.user_id
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'A user referenced as a ticket customer must remain a subscriber';
  END IF;

  IF NEW.role <> OLD.role
     AND NEW.role <> 'technician'
     AND (
       EXISTS (
         SELECT 1 FROM tickets WHERE technician_id = OLD.user_id
       )
       OR EXISTS (
         SELECT 1 FROM progress_notes WHERE author_user_id = OLD.user_id
       )
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'A user referenced as a technician must remain a technician';
  END IF;
END//

DELIMITER ;
