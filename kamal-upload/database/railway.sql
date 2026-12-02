-- EcoCollect: schema + synthetic seed for a hosted MySQL database (Railway etc.)
-- Import into the database you already have (e.g. 'railway'); it does not create or switch databases.
-- Generated from database/schema.sql + database/seed.sql. Seeded password for all accounts: Passw0rd!
SET FOREIGN_KEY_CHECKS = 0;
DROP VIEW IF EXISTS v_confirmed_contributions;
DROP TABLE IF EXISTS request_status_history, collections, pickup_requests, collection_slots, collection_point_materials, collection_points, material_types, recycling_categories, users;
SET FOREIGN_KEY_CHECKS = 1;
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
-- =====================================================================
-- EcoCollect synthetic seed data (all people, addresses and phones are fictional)
-- Every seeded account uses the password:  Passw0rd!
-- =====================================================================
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE request_status_history; TRUNCATE collections; TRUNCATE pickup_requests;
TRUNCATE collection_slots; TRUNCATE collection_point_materials; TRUNCATE collection_points;
TRUNCATE material_types; TRUNCATE recycling_categories; TRUNCATE users;
SET FOREIGN_KEY_CHECKS = 1;

SET @pw = '$2y$10$WoFZoBiT41KkuOigzMCMieOI/zTkvhvA90HRE2gtDye7ns.V8JyBC';

INSERT INTO users (id, full_name, email, password_hash, role, phone) VALUES
 (1, 'Amina Admin',      'admin@ecocollect.test',    @pw, 'admin',       '+234 800 000 0001'),
 (2, 'Musa Officer',     'officer1@ecocollect.test', @pw, 'officer',     '+234 800 000 0002'),
 (3, 'Grace Officer',    'officer2@ecocollect.test', @pw, 'officer',     '+234 800 000 0003'),
 (4, 'Chidi Contributor','chidi@ecocollect.test',    @pw, 'contributor', '+234 800 000 0004'),
 (5, 'Fatima Contributor','fatima@ecocollect.test',  @pw, 'contributor', '+234 800 000 0005'),
 (6, 'Tunde Contributor','tunde@ecocollect.test',    @pw, 'contributor', '+234 800 000 0006'),
 (7, 'Ngozi Contributor','ngozi@ecocollect.test',    @pw, 'contributor', '+234 800 000 0007');

INSERT INTO recycling_categories (id, name, slug, description) VALUES
 (1, 'Plastics',          'plastics', 'Rigid and flexible plastics identified by resin code.'),
 (2, 'Paper & Cardboard', 'paper',    'Clean, dry fibre-based packaging and printed paper.'),
 (3, 'Metals',            'metals',   'Ferrous and non-ferrous scrap and packaging.'),
 (4, 'Glass',             'glass',    'Container glass sorted by colour.'),
 (5, 'E-waste',           'ewaste',   'Electrical and electronic equipment and batteries.'),
 (6, 'Textiles',          'textiles', 'Clothing and fabric offcuts for reuse or fibre recovery.');

INSERT INTO material_types (id, category_id, name, unit, description, handling_notes, min_pickup_qty) VALUES
 (1, 1, 'PET Bottles',           'kg',   'Clear and green PET (#1) drink bottles.',                 'Rinse, remove caps, flatten.', 2),
 (2, 1, 'HDPE Containers',       'kg',   'Milk jugs, detergent and shampoo bottles (#2).',          'Rinse; labels may stay on.', 2),
 (3, 1, 'Plastic Film & Bags',   'kg',   'Clean LDPE carrier bags and stretch film (#4).',          'Bundle into one bag; no food residue.', 1),
 (4, 2, 'Corrugated Cardboard',  'kg',   'Shipping boxes and brown corrugated packaging.',          'Flatten and keep dry.', 5),
 (5, 2, 'Office Paper',          'kg',   'White and coloured printer paper, envelopes.',            'Shred only if confidential.', 3),
 (6, 2, 'Newspapers & Magazines','kg',   'Newsprint, magazines and catalogues.',                    'Tie in bundles.', 3),
 (7, 3, 'Aluminium Cans',        'kg',   'Beverage and food cans made of aluminium.',               'Crush to save space.', 1),
 (8, 3, 'Steel Tins',            'kg',   'Tinplate food cans and aerosol cans (empty).',            'Aerosols must be completely empty.', 2),
 (9, 3, 'Copper Wire',           'kg',   'Stripped or insulated copper cabling.',                   'Separate from other metals.', 1),
 (10,4, 'Clear Glass Bottles',   'kg',   'Flint glass jars and bottles.',                           'Remove lids; no window glass.', 5),
 (11,4, 'Coloured Glass Bottles','kg',   'Green and amber bottles.',                                'Do not mix with clear glass.', 5),
 (12,5, 'Mobile Phones',         'item', 'Old handsets and smartphones.',                           'Wipe personal data first.', 1),
 (13,5, 'Laptops & Computers',   'item', 'Laptops, desktop towers and monitors.',                   'Remove batteries if swollen.', 1),
 (14,5, 'Household Batteries',   'kg',   'AA/AAA and button cells.',                                'Tape terminals of lithium cells.', 0.5),
 (15,6, 'Used Clothing',         'kg',   'Wearable garments and shoes in pairs.',                   'Bag and keep dry.', 3);

INSERT INTO collection_points (id, name, address, city, opening_hours) VALUES
 (1, 'Wuse Green Depot',        '12 Recycling Way, Wuse II',      'Abuja', 'Mon-Sat 08:00-17:00'),
 (2, 'Garki Materials Hub',     '4 Circular Close, Garki',        'Abuja', 'Mon-Fri 09:00-16:00'),
 (3, 'Gwarinpa E-Waste Centre', '88 Circuit Road, Gwarinpa',      'Abuja', 'Tue-Sat 10:00-18:00'),
 (4, 'Kubwa Community Drop-off','Plot 7 Market Lane, Kubwa',      'Abuja', 'Sat 08:00-14:00'),
 (5, 'Jabi Textile Exchange',   '21 Lakeside Drive, Jabi',        'Abuja', 'Mon-Sat 09:00-17:00');

INSERT INTO collection_point_materials (point_id, material_type_id) VALUES
 (1,1),(1,2),(1,3),(1,4),(1,5),(1,6),(1,7),(1,8),
 (2,4),(2,5),(2,6),(2,7),(2,8),(2,9),(2,10),(2,11),
 (3,9),(3,12),(3,13),(3,14),
 (4,1),(4,2),(4,7),(4,10),(4,11),(4,15),
 (5,15);

INSERT INTO collection_slots (id, point_id, officer_id, slot_date, start_time, end_time, capacity) VALUES
 (1, 1, 2, DATE_SUB(CURDATE(), INTERVAL 10 DAY), '09:00', '12:00', 5),
 (2, 2, 3, DATE_SUB(CURDATE(), INTERVAL 6 DAY),  '13:00', '16:00', 5),
 (3, 3, 2, DATE_SUB(CURDATE(), INTERVAL 3 DAY),  '10:00', '13:00', 4),
 (4, 1, 2, DATE_ADD(CURDATE(), INTERVAL 2 DAY),  '09:00', '12:00', 5),
 (5, 2, 3, DATE_ADD(CURDATE(), INTERVAL 3 DAY),  '13:00', '16:00', 5),
 (6, 4, 3, DATE_ADD(CURDATE(), INTERVAL 5 DAY),  '08:00', '11:00', 6);

INSERT INTO pickup_requests (id, reference, contributor_id, material_type_id, slot_id, estimated_qty,
                             pickup_address, preferred_date, notes, status, rejection_reason, created_at) VALUES
 (1, 'PR-000001', 4, 1,  1, 12.00, '5 Aminu Kano Cres, Wuse II', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 'Two sacks at the gate', 'collected', NULL, DATE_SUB(NOW(), INTERVAL 14 DAY)),
 (2, 'PR-000002', 4, 4,  1, 20.00, '5 Aminu Kano Cres, Wuse II', DATE_SUB(CURDATE(), INTERVAL 10 DAY), NULL,                    'collected', NULL, DATE_SUB(NOW(), INTERVAL 14 DAY)),
 (3, 'PR-000003', 5, 7,  2,  6.50, '9 Ahmadu Bello Way, Garki',  DATE_SUB(CURDATE(), INTERVAL 6 DAY),  'Call on arrival',       'collected', NULL, DATE_SUB(NOW(), INTERVAL 9 DAY)),
 (4, 'PR-000004', 6, 12, 3,  4.00, '3 Gado Nasko Rd, Kubwa',     DATE_SUB(CURDATE(), INTERVAL 3 DAY),  'Four old handsets',     'collected', NULL, DATE_SUB(NOW(), INTERVAL 6 DAY)),
 (5, 'PR-000005', 5, 10, 2, 15.00, '9 Ahmadu Bello Way, Garki',  DATE_SUB(CURDATE(), INTERVAL 6 DAY),  NULL,                    'collected', NULL, DATE_SUB(NOW(), INTERVAL 9 DAY)),
 (6, 'PR-000006', 4, 5,  4,  8.00, '5 Aminu Kano Cres, Wuse II', DATE_ADD(CURDATE(), INTERVAL 2 DAY),  NULL,                    'scheduled', NULL, DATE_SUB(NOW(), INTERVAL 2 DAY)),
 (7, 'PR-000007', 6, 2,  4, 10.00, '3 Gado Nasko Rd, Kubwa',     DATE_ADD(CURDATE(), INTERVAL 2 DAY),  'Bags by the door',      'scheduled', NULL, DATE_SUB(NOW(), INTERVAL 2 DAY)),
 (8, 'PR-000008', 7, 15, 6, 25.00, '14 Lake Chad Cres, Maitama', DATE_ADD(CURDATE(), INTERVAL 5 DAY),  'Children''s clothes',   'scheduled', NULL, DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (9, 'PR-000009', 5, 13, NULL, 2.00, '9 Ahmadu Bello Way, Garki', DATE_ADD(CURDATE(), INTERVAL 4 DAY), 'One laptop, one monitor','pending',  NULL, DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (10,'PR-000010', 7, 6,  NULL, 9.00, '14 Lake Chad Cres, Maitama',DATE_ADD(CURDATE(), INTERVAL 3 DAY), NULL,                    'pending',   NULL, NOW()),
 (11,'PR-000011', 6, 3,  NULL, 1.50, '3 Gado Nasko Rd, Kubwa',    DATE_SUB(CURDATE(), INTERVAL 4 DAY), NULL,                    'cancelled', NULL, DATE_SUB(NOW(), INTERVAL 8 DAY)),
 (12,'PR-000012', 7, 14, NULL, 0.20, '14 Lake Chad Cres, Maitama',DATE_SUB(CURDATE(), INTERVAL 5 DAY), NULL,                    'rejected', 'Below minimum pickup quantity - please use a drop-off point.', DATE_SUB(NOW(), INTERVAL 7 DAY));

-- Officer-confirmed quantities (note: differ from the estimates on purpose)
INSERT INTO collections (id, request_id, officer_id, collected_qty, remarks, confirmed_at) VALUES
 (1, 1, 2, 11.40, 'Weighed on van scale',     DATE_SUB(NOW(), INTERVAL 10 DAY)),
 (2, 2, 2, 18.75, NULL,                       DATE_SUB(NOW(), INTERVAL 10 DAY)),
 (3, 3, 3,  7.10, 'Slightly more than stated', DATE_SUB(NOW(), INTERVAL 6 DAY)),
 (4, 4, 2,  3.00, 'One handset not included', DATE_SUB(NOW(), INTERVAL 3 DAY)),
 (5, 5, 3, 14.20, NULL,                       DATE_SUB(NOW(), INTERVAL 6 DAY));

INSERT INTO request_status_history (request_id, from_status, to_status, changed_by, note, changed_at) VALUES
 (1, NULL, 'pending', 4, 'Request created', DATE_SUB(NOW(), INTERVAL 14 DAY)),
 (1, 'pending', 'scheduled', 2, 'Assigned to slot #1', DATE_SUB(NOW(), INTERVAL 12 DAY)),
 (1, 'scheduled', 'collected', 2, 'Collected 11.40 kg', DATE_SUB(NOW(), INTERVAL 10 DAY)),
 (2, NULL, 'pending', 4, 'Request created', DATE_SUB(NOW(), INTERVAL 14 DAY)),
 (2, 'pending', 'scheduled', 2, 'Assigned to slot #1', DATE_SUB(NOW(), INTERVAL 12 DAY)),
 (2, 'scheduled', 'collected', 2, 'Collected 18.75 kg', DATE_SUB(NOW(), INTERVAL 10 DAY)),
 (3, NULL, 'pending', 5, 'Request created', DATE_SUB(NOW(), INTERVAL 9 DAY)),
 (3, 'pending', 'scheduled', 3, 'Assigned to slot #2', DATE_SUB(NOW(), INTERVAL 8 DAY)),
 (3, 'scheduled', 'collected', 3, 'Collected 7.10 kg', DATE_SUB(NOW(), INTERVAL 6 DAY)),
 (4, NULL, 'pending', 6, 'Request created', DATE_SUB(NOW(), INTERVAL 6 DAY)),
 (4, 'pending', 'scheduled', 2, 'Assigned to slot #3', DATE_SUB(NOW(), INTERVAL 5 DAY)),
 (4, 'scheduled', 'collected', 2, 'Collected 3 item', DATE_SUB(NOW(), INTERVAL 3 DAY)),
 (5, NULL, 'pending', 5, 'Request created', DATE_SUB(NOW(), INTERVAL 9 DAY)),
 (5, 'pending', 'scheduled', 3, 'Assigned to slot #2', DATE_SUB(NOW(), INTERVAL 8 DAY)),
 (5, 'scheduled', 'collected', 3, 'Collected 14.20 kg', DATE_SUB(NOW(), INTERVAL 6 DAY)),
 (6, NULL, 'pending', 4, 'Request created', DATE_SUB(NOW(), INTERVAL 2 DAY)),
 (6, 'pending', 'scheduled', 2, 'Assigned to slot #4', DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (7, NULL, 'pending', 6, 'Request created', DATE_SUB(NOW(), INTERVAL 2 DAY)),
 (7, 'pending', 'scheduled', 2, 'Assigned to slot #4', DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (8, NULL, 'pending', 7, 'Request created', DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (8, 'pending', 'scheduled', 3, 'Assigned to slot #6', NOW()),
 (9, NULL, 'pending', 5, 'Request created', DATE_SUB(NOW(), INTERVAL 1 DAY)),
 (10, NULL, 'pending', 7, 'Request created', NOW()),
 (11, NULL, 'pending', 6, 'Request created', DATE_SUB(NOW(), INTERVAL 8 DAY)),
 (11, 'pending', 'cancelled', 6, 'Cancelled by contributor', DATE_SUB(NOW(), INTERVAL 7 DAY)),
 (12, NULL, 'pending', 7, 'Request created', DATE_SUB(NOW(), INTERVAL 7 DAY)),
 (12, 'pending', 'rejected', 3, 'Below minimum pickup quantity', DATE_SUB(NOW(), INTERVAL 6 DAY));
