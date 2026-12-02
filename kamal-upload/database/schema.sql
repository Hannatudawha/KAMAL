-- =====================================================================
-- EcoCollect - Recyclable Materials Pickup Tracker
-- MySQL 8.0+ / MariaDB 10.6+ schema (InnoDB, utf8mb4)
-- =====================================================================
-- Nine related tables. The five suggested entities (users, material_types,
-- pickup_requests, collection_slots, collections) are kept and extended with:
--   recycling_categories        - groups material types (needed by SPARQL Q2)
--   collection_points           - depots/drop-off points that accept materials
--   collection_point_materials  - M:N "point accepts material" relationship
--   request_status_history      - audit trail of every status transition
-- =====================================================================

DROP DATABASE IF EXISTS ecocollect;
CREATE DATABASE ecocollect CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ecocollect;

-- ---------------------------------------------------------------------
-- 1. users  (contributor | officer | admin)
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name      VARCHAR(100)  NOT NULL,
    email          VARCHAR(150)  NOT NULL,
    password_hash  VARCHAR(255)  NOT NULL,
    role           ENUM('contributor','officer','admin') NOT NULL DEFAULT 'contributor',
    phone          VARCHAR(20)   NULL,
    is_active      TINYINT(1)    NOT NULL DEFAULT 1,
    created_at     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT uq_users_email UNIQUE (email),
    CONSTRAINT chk_users_name CHECK (CHAR_LENGTH(full_name) >= 2)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2. recycling_categories
-- ---------------------------------------------------------------------
CREATE TABLE recycling_categories (
    id           SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(60)  NOT NULL,
    slug         VARCHAR(60)  NOT NULL,
    description  VARCHAR(255) NULL,
    CONSTRAINT uq_categories_name UNIQUE (name),
    CONSTRAINT uq_categories_slug UNIQUE (slug)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3. material_types  (the primary searchable directory)
-- ---------------------------------------------------------------------
CREATE TABLE material_types (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id     SMALLINT UNSIGNED NOT NULL,
    name            VARCHAR(80)   NOT NULL,
    unit            ENUM('kg','item') NOT NULL DEFAULT 'kg',
    description     VARCHAR(500)  NULL,
    handling_notes  VARCHAR(500)  NULL,       -- visible to signed-in users only
    min_pickup_qty  DECIMAL(8,2)  NOT NULL DEFAULT 1.00,
    is_active       TINYINT(1)    NOT NULL DEFAULT 1,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT uq_material_name UNIQUE (name),
    CONSTRAINT chk_material_minqty CHECK (min_pickup_qty > 0),
    CONSTRAINT fk_material_category FOREIGN KEY (category_id)
        REFERENCES recycling_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_material_category (category_id),
    FULLTEXT INDEX ft_material_search (name, description)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 4. collection_points
-- ---------------------------------------------------------------------
CREATE TABLE collection_points (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    address    VARCHAR(200) NOT NULL,
    city       VARCHAR(60)  NOT NULL,
    opening_hours VARCHAR(100) NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    CONSTRAINT uq_point_name UNIQUE (name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. collection_point_materials  (M:N  point accepts material)
-- ---------------------------------------------------------------------
CREATE TABLE collection_point_materials (
    point_id          SMALLINT UNSIGNED NOT NULL,
    material_type_id  INT UNSIGNED      NOT NULL,
    PRIMARY KEY (point_id, material_type_id),
    CONSTRAINT fk_cpm_point FOREIGN KEY (point_id)
        REFERENCES collection_points(id) ON DELETE CASCADE,
    CONSTRAINT fk_cpm_material FOREIGN KEY (material_type_id)
        REFERENCES material_types(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. collection_slots  (scheduled collection rounds run by an officer)
-- ---------------------------------------------------------------------
CREATE TABLE collection_slots (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    point_id    SMALLINT UNSIGNED NOT NULL,      -- depot the round delivers to
    officer_id  INT UNSIGNED NOT NULL,
    slot_date   DATE         NOT NULL,
    start_time  TIME         NOT NULL,
    end_time    TIME         NOT NULL,
    capacity    TINYINT UNSIGNED NOT NULL DEFAULT 5,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_slot_time CHECK (end_time > start_time),
    CONSTRAINT chk_slot_capacity CHECK (capacity BETWEEN 1 AND 50),
    CONSTRAINT uq_slot UNIQUE (officer_id, slot_date, start_time),
    CONSTRAINT fk_slot_point FOREIGN KEY (point_id)
        REFERENCES collection_points(id) ON DELETE RESTRICT,
    CONSTRAINT fk_slot_officer FOREIGN KEY (officer_id)
        REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_slot_date (slot_date)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 7. pickup_requests  (contributor offers material for collection)
-- ---------------------------------------------------------------------
CREATE TABLE pickup_requests (
    id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reference         CHAR(10)      NOT NULL,              -- e.g. PR-000123
    contributor_id    INT UNSIGNED  NOT NULL,
    material_type_id  INT UNSIGNED  NOT NULL,
    slot_id           INT UNSIGNED  NULL,                   -- set when scheduled
    estimated_qty     DECIMAL(10,2) NOT NULL,              -- contributor's estimate (never summarised)
    pickup_address    VARCHAR(200)  NOT NULL,
    preferred_date    DATE          NOT NULL,
    notes             VARCHAR(500)  NULL,
    status            ENUM('pending','scheduled','collected','cancelled','rejected')
                      NOT NULL DEFAULT 'pending',
    rejection_reason  VARCHAR(255)  NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT uq_request_reference UNIQUE (reference),
    CONSTRAINT chk_request_qty CHECK (estimated_qty > 0 AND estimated_qty <= 10000),
    CONSTRAINT chk_request_slot CHECK (status NOT IN ('scheduled','collected') OR slot_id IS NOT NULL),
    CONSTRAINT fk_request_contributor FOREIGN KEY (contributor_id)
        REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_request_material FOREIGN KEY (material_type_id)
        REFERENCES material_types(id) ON DELETE RESTRICT,
    CONSTRAINT fk_request_slot FOREIGN KEY (slot_id)
        REFERENCES collection_slots(id) ON DELETE RESTRICT,
    INDEX idx_request_status (status),
    INDEX idx_request_contributor (contributor_id, status)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 8. collections  (officer-confirmed quantity - the ONLY source for summaries)
-- ---------------------------------------------------------------------
CREATE TABLE collections (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id     INT UNSIGNED  NOT NULL,
    officer_id     INT UNSIGNED  NOT NULL,
    collected_qty  DECIMAL(10,2) NOT NULL,
    remarks        VARCHAR(255)  NULL,
    confirmed_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP     NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT uq_collection_request UNIQUE (request_id),        -- one confirmation per request
    CONSTRAINT chk_collection_qty CHECK (collected_qty > 0 AND collected_qty <= 10000),
    CONSTRAINT fk_collection_request FOREIGN KEY (request_id)
        REFERENCES pickup_requests(id) ON DELETE RESTRICT,
    CONSTRAINT fk_collection_officer FOREIGN KEY (officer_id)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 9. request_status_history  (audit trail)
-- ---------------------------------------------------------------------
CREATE TABLE request_status_history (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id   INT UNSIGNED NOT NULL,
    from_status  VARCHAR(20)  NULL,
    to_status    VARCHAR(20)  NOT NULL,
    changed_by   INT UNSIGNED NOT NULL,
    note         VARCHAR(255) NULL,
    changed_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_history_request FOREIGN KEY (request_id)
        REFERENCES pickup_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_history_user FOREIGN KEY (changed_by)
        REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_history_request (request_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Reporting view: confirmed collections only (used by contribution summary)
-- ---------------------------------------------------------------------
CREATE VIEW v_confirmed_contributions AS
SELECT c.id              AS collection_id,
       c.confirmed_at,
       c.collected_qty,
       r.id              AS request_id,
       r.reference,
       r.contributor_id,
       u.full_name       AS contributor_name,
       m.id              AS material_type_id,
       m.name            AS material_name,
       m.unit,
       rc.id             AS category_id,
       rc.name           AS category_name,
       c.officer_id
FROM collections c
JOIN pickup_requests      r  ON r.id  = c.request_id
JOIN users                u  ON u.id  = r.contributor_id
JOIN material_types       m  ON m.id  = r.material_type_id
JOIN recycling_categories rc ON rc.id = m.category_id
WHERE r.status = 'collected';

-- ---------------------------------------------------------------------
-- Least-privilege application account (change the password in production)
-- ---------------------------------------------------------------------
-- CREATE USER IF NOT EXISTS 'ecocollect_app'@'localhost' IDENTIFIED BY 'change-me';
-- GRANT SELECT, INSERT, UPDATE, DELETE ON ecocollect.* TO 'ecocollect_app'@'localhost';
