-- Schéma MariaDB pour l'outil de capacity planning DC
-- Utilisable aussi en SQLite (le proto utilise SQLite par défaut)

CREATE TABLE IF NOT EXISTS sites (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    nom             VARCHAR(120) NOT NULL,
    localisation    VARCHAR(255),
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cages (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    site_id                 INT NOT NULL,
    nom                     VARCHAR(120) NOT NULL,
    positions_total         INT NOT NULL DEFAULT 0,
    power_contracted_kw     DECIMAL(10,2) NOT NULL DEFAULT 0,
    power_installed_kw      DECIMAL(10,2) NOT NULL DEFAULT 0,
    note                    TEXT,
    created_at              TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS racks (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    cage_id         INT NOT NULL,
    label           VARCHAR(64),
    position        VARCHAR(32),
    tapoff_amps     DECIMAL(10,2) DEFAULT NULL,  -- intensité tapoff en ampères (3ph 400V)
    power_max_kw    DECIMAL(10,2) NOT NULL DEFAULT 0,
    statut          ENUM('actif','libre','reserve') DEFAULT 'actif',
    FOREIGN KEY (cage_id) REFERENCES cages(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS readings (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    cage_id         INT NOT NULL,
    mois            CHAR(7) NOT NULL,         -- format YYYY-MM
    energie_kwh     DECIMAL(12,2),
    pic_kw          DECIMAL(10,2),
    FOREIGN KEY (cage_id) REFERENCES cages(id) ON DELETE CASCADE,
    UNIQUE KEY uq_cage_mois (cage_id, mois)
) ENGINE=InnoDB;
