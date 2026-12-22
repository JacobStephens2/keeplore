CREATE TABLE users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    first_name VARCHAR(255) DEFAULT NULL,
    last_name VARCHAR(255) DEFAULT NULL,
    email VARCHAR(255) DEFAULT NULL,
    username VARCHAR(255) DEFAULT NULL,
    hashed_password VARCHAR(255) DEFAULT NULL,
    password_changed_at INT UNSIGNED NULL DEFAULT NULL,
    user_group INT DEFAULT 1,
    default_use_interval DECIMAL(8,2) DEFAULT 90,
    default_snooze_days INT NOT NULL DEFAULT 7,
    default_setting VARCHAR(255) DEFAULT NULL,
    daily_email TINYINT(1) NOT NULL DEFAULT 1,
    daily_email_hour TINYINT UNSIGNED NOT NULL DEFAULT 8,
    native_notify_enabled TINYINT(1) NOT NULL DEFAULT 1,
    native_notify_hour TINYINT UNSIGNED NOT NULL DEFAULT 9,
    native_notify_lead_days TINYINT UNSIGNED NOT NULL DEFAULT 3,
    native_notify_past_due TINYINT(1) NOT NULL DEFAULT 1,
    player_id INT DEFAULT NULL,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;
CREATE TABLE password_reset_temp (
    email VARCHAR(255) NOT NULL,
    `key` VARCHAR(255) NOT NULL,
    expDate DATETIME NOT NULL,
    selector VARCHAR(16) DEFAULT NULL,
    token VARCHAR(64) DEFAULT NULL,
    expires BIGINT DEFAULT NULL,
    KEY idx_password_reset_temp_email (email)
) ENGINE=InnoDB;
CREATE TABLE agent_api_keys (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    agent_name VARCHAR(100) NOT NULL,
    key_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL DEFAULT NULL,
    revoked_at DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_agent_api_keys_hash (key_hash),
    KEY idx_agent_api_keys_user (user_id)
) ENGINE=InnoDB;
CREATE TABLE types (id INT PRIMARY KEY, objectType VARCHAR(100)) ENGINE=InnoDB;
CREATE TABLE games (
    id INT PRIMARY KEY,
    user_id INT NOT NULL,
    Title VARCHAR(255) NOT NULL,
    type_id INT,
    Candidate VARCHAR(255),
    ss VARCHAR(255),
    is_kept TINYINT DEFAULT 1,
    is_in_secondary_collection TINYINT DEFAULT 0,
    is_digital TINYINT DEFAULT NULL,
    is_physical TINYINT DEFAULT NULL,
    mnp INT DEFAULT NULL,
    mxp INT DEFAULT NULL,
    mnt INT DEFAULT NULL,
    mxt INT DEFAULT NULL,
    Age INT DEFAULT NULL,
    UsedRecUserCt INT DEFAULT NULL,
    type VARCHAR(100) DEFAULT NULL,
    to_get_rid_of TINYINT DEFAULT 0,
    snoozed_until DATE DEFAULT NULL,
    Acq DATE DEFAULT '2026-01-01',
    interaction_frequency_days INT DEFAULT 90,
    BGG_Rat VARCHAR(10) DEFAULT NULL
) ENGINE=InnoDB;
CREATE TABLE players (
    id INT PRIMARY KEY,
    user_id INT NOT NULL,
    FirstName VARCHAR(255),
    LastName VARCHAR(255)
) ENGINE=InnoDB;
CREATE TABLE uses (
    id INT PRIMARY KEY AUTO_INCREMENT,
    artifact_id INT NOT NULL,
    user_id INT NOT NULL,
    use_date DATE,
    note TEXT,
    notesTwo TEXT
) ENGINE=InnoDB;
CREATE TABLE responses (
    id INT PRIMARY KEY AUTO_INCREMENT,
    Title INT,
    user_id INT,
    PlayDate DATE
) ENGINE=InnoDB;
INSERT INTO users (id) VALUES (1), (2);
INSERT INTO types VALUES (1, 'board-game'), (2, 'film');
INSERT INTO games (id, user_id, Title, type_id, is_kept, is_in_secondary_collection, is_digital, is_physical, to_get_rid_of) VALUES
    (10, 1, 'Catan', 1, 1, 0, NULL, NULL, 0),
    (11, 1, 'Azul', 1, 1, 0, NULL, NULL, 1),
    (12, 1, 'Arrival', 2, 0, 1, NULL, NULL, 0),
    (13, 1, 'Former possession', 1, 0, 0, NULL, NULL, 0),
    (20, 2, 'Private item', 1, 1, 0, NULL, NULL, 0);
INSERT INTO players VALUES (100, 1, 'Sam', 'Lee'), (101, 1, 'Jo', 'Smith'), (200, 2, 'Other', 'Person');
INSERT INTO uses (artifact_id, user_id, use_date) VALUES (10, 1, '2026-02-01');
