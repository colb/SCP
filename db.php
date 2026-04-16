<?php
// SQLite par défaut. Zéro config, zéro excuse pour ne pas l'avoir installé.
// Pour MariaDB : remplir les variables, mettre USE_MYSQL=true comme un champion

define('USE_MYSQL', false);

$MYSQL_HOST = 'localhost';
$MYSQL_DB   = 'dc_capacity';
$MYSQL_USER = 'root';
$MYSQL_PASS = '';

function db() {
    static $pdo = null;
    if ($pdo) return $pdo;

    if (USE_MYSQL) {
        global $MYSQL_HOST, $MYSQL_DB, $MYSQL_USER, $MYSQL_PASS;
        $dsn = "mysql:host=$MYSQL_HOST;dbname=$MYSQL_DB;charset=utf8mb4";
        $pdo = new PDO($dsn, $MYSQL_USER, $MYSQL_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } else {
        $file  = __DIR__ . '/dc.sqlite';
        $fresh = !file_exists($file);
        $pdo   = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE,            PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($fresh) init_sqlite($pdo);
    }
    return $pdo;
}

function init_sqlite(PDO $pdo) {
    $pdo->exec("
    CREATE TABLE sites (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        nom          TEXT NOT NULL,
        localisation TEXT,
        pays         TEXT,
        created_at   TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE cages (
        id                   INTEGER PRIMARY KEY AUTOINCREMENT,
        site_id              INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
        nom                  TEXT NOT NULL,
        positions_total      INTEGER NOT NULL DEFAULT 0,
        power_contracted_kw  REAL NOT NULL DEFAULT 0,
        power_installed_kw   REAL NOT NULL DEFAULT 0,
        note                 TEXT,
        created_at           TEXT DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE racks (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        cage_id       INTEGER NOT NULL REFERENCES cages(id) ON DELETE CASCADE,
        label         TEXT,
        position      TEXT,
        phase         TEXT NOT NULL DEFAULT '3ph',
        tapoff_amps   REAL,
        power_max_kw  REAL NOT NULL DEFAULT 0,
        statut        TEXT DEFAULT 'actif',
        tags          TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE network_types (
        id      INTEGER PRIMARY KEY AUTOINCREMENT,
        nom     TEXT NOT NULL UNIQUE,
        couleur TEXT NOT NULL DEFAULT '#6b7280'
    );
    CREATE TABLE cage_networks (
        cage_id         INTEGER NOT NULL REFERENCES cages(id) ON DELETE CASCADE,
        network_type_id INTEGER NOT NULL REFERENCES network_types(id) ON DELETE CASCADE,
        PRIMARY KEY (cage_id, network_type_id)
    );
    CREATE TABLE readings (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        cage_id     INTEGER NOT NULL REFERENCES cages(id) ON DELETE CASCADE,
        mois        TEXT NOT NULL,
        energie_kwh REAL,
        pic_kw      REAL,
        UNIQUE(cage_id, mois)
    );
    CREATE TABLE logs (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at  TEXT DEFAULT CURRENT_TIMESTAMP,
        action      TEXT NOT NULL,          -- Ajout | Modification | Suppression
        entite      TEXT NOT NULL,          -- Site | Cage | Rack | Relevé | Réseau | Tag
        description TEXT NOT NULL DEFAULT '',
        cage_id     INTEGER REFERENCES cages(id) ON DELETE SET NULL
    );
    ");

    // ── Sites de démo — des DC fictifs qui fonctionnent mieux que les vrais ──────────────────
    $pdo->exec("INSERT INTO sites (nom, localisation, pays) VALUES
        ('PAR-DC5', 'Aubervilliers', 'France'),
        ('SXB',    'Strasbourg',    'France')");

    // ── Cages de démo — déjà bien chargées, comme en prod ──────────────────────────────────
    $cages = [
        [1, 'Cage A1', 20,  50,  42],
        [1, 'Cage A2', 24,  60,  55],
        [1, 'Cage A3', 16,  40,  18],
        [1, 'Cage B1', 30,  80,  72],
        [1, 'Cage B2', 30,  80,  30],
        [2, 'Salle M1', 48, 120,  95],
        [2, 'Salle M2', 32,  90,  88],
        [2, 'Cage M3',  12,  30,  12],
    ];
    $st = $pdo->prepare("INSERT INTO cages (site_id, nom, positions_total, power_contracted_kw, power_installed_kw) VALUES (?,?,?,?,?)");
    foreach ($cages as $c) $st->execute($c);

    // ── Types de réseau de démo — trois suffisent, la réalité est souvent pire ─────────────
    $netTypes = [
        ['EM',  '#2563eb'],
        ['ELT', '#16a34a'],
        ['DDX', '#d97706'],
    ];
    $stNet = $pdo->prepare("INSERT INTO network_types (nom, couleur) VALUES (?,?)");
    foreach ($netTypes as $n) $stNet->execute($n);

    // Affectations démo — une cage avec les trois réseaux, parce que quelqu'un a dit "on met tout"
    $assign = [
        [1,1],[1,2],
        [2,1],[2,3],
        [3,2],
        [4,1],[4,2],[4,3],
        [5,3],
        [6,1],[6,2],[6,3],
        [7,1],[7,3],
        [8,2],
    ];
    $stA = $pdo->prepare("INSERT INTO cage_networks (cage_id, network_type_id) VALUES (?,?)");
    foreach ($assign as $a) $stA->execute($a);

    // ── Racks de démo — générés aléatoirement, comme les plans de cablo en prod ────────────
    $stRack = $pdo->prepare("INSERT INTO racks (cage_id, label, position, phase, tapoff_amps, power_max_kw, statut) VALUES (?,?,?,?,?,?,?)");
    $cagesRows = $pdo->query("SELECT id, positions_total FROM cages")->fetchAll();
    foreach ($cagesRows as $cg) {
        $occ = (int) round($cg['positions_total'] * (0.4 + 0.5 * (mt_rand() / mt_getrandmax())));
        for ($i = 1; $i <= $cg['positions_total']; $i++) {
            $statut = $i <= $occ ? 'actif' : 'libre';
            $phase  = ($i % 5 === 0) ? '1ph' : '3ph';
            $pmax   = $statut === 'actif' ? round(2 + 6 * (mt_rand() / mt_getrandmax()), 1) : 0;
            // Physique de base. Toujours la même formule depuis Maxwell. Au moins ça, ça ne change pas.
            $denom  = ($phase === '3ph') ? (1.732 * 0.4 * 0.9) : (0.23 * 0.9);
            $amps   = $statut === 'actif' ? round($pmax / $denom, 1) : null;
            $stRack->execute([$cg['id'], sprintf('R%02d', $i), (string)$i, $phase, $amps, $pmax, $statut]);
        }
    }

    // ── Relevés mensuels — 12 mois de données fictives, plus fiables que ce que les équipes remontent ──
    $stR = $pdo->prepare("INSERT INTO readings (cage_id, mois, energie_kwh, pic_kw) VALUES (?,?,?,?)");
    foreach ($cagesRows as $cg) {
        $sum  = (float)$pdo->query("SELECT COALESCE(SUM(power_max_kw),0) FROM racks WHERE cage_id={$cg['id']} AND statut='actif'")->fetchColumn();
        $base = $sum * 0.55;
        for ($m = 11; $m >= 0; $m--) {
            $mois  = date('Y-m', strtotime("-{$m} months"));
            $drift = 1 + ($m === 11 ? 0 : 0.08 * (11 - $m) / 11);
            $pic   = round($base * $drift * (0.9 + 0.2 * (mt_rand() / mt_getrandmax())), 2);
            $kwh   = round($pic * 24 * 30 * 0.82, 0);
            $stR->execute([$cg['id'], $mois, $kwh, $pic]);
        }
    }
}
