<?php
$page_start = microtime(true);
require __DIR__ . '/db.php';
$pdo = db();

function h($s)    { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cls($r)  { if ($r===null) return 'na'; if ($r>=.9) return 'rouge'; if ($r>=.75) return 'orange'; return 'vert'; }
function pct($r)  { return $r === null ? '—' : number_format($r*100,1).'%'; }

// Physique de base. Non, le stagiaire ne savait pas non plus.
// 3ph 400V cos φ 0.9 : P = √3 × 0.4 × I × 0.9
// 1ph 230V cos φ 0.9 : P = 0.23 × I × 0.9
// Colorie les badges de log. Vert = tout va bien. Rouge = quelqu'un a encore supprimé la prod.
function log_badge(string $action): string {
    return match($action) {
        'Suppression' => 'background:#fef2f2;color:#b91c1c;border:1px solid #b91c1c33',
        'Modification'=> 'background:#fffbeb;color:#d97706;border:1px solid #d9770633',
        default       => 'background:#f0fdf4;color:#16a34a;border:1px solid #16a34a33',
    };
}

// Laisse une trace pour que quelqu'un ait un bouc émissaire plus tard.
function log_event(PDO $pdo, string $action, string $entite, string $description, ?int $cage_id = null): void {
    $pdo->prepare("INSERT INTO logs (action, entite, description, cage_id) VALUES (?,?,?,?)")
        ->execute([$action, $entite, $description, $cage_id]);
}

// CRC32 pour choisir une couleur. Overkill, mais ça évite les disputes en réunion.
function tag_color(string $tag): string {
    $p = ['#2563eb','#7c3aed','#16a34a','#d97706','#0891b2','#db2777','#dc2626','#65a30d','#0d9488'];
    return $p[abs(crc32($tag)) % count($p)];
}

// Virgule comme séparateur. Du CSV dans une colonne. L'élégance n'était pas au budget.
function parse_tags(string $raw): array {
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}

// YYYY-MM → MM-AAAA. Parce que les humains ne lisent pas ISO 8601, paraît-il.
function fmt_mois(string $ym): string {
    if (!$ym || strlen($ym) < 7) return h($ym);
    return substr($ym, 5, 2) . '-' . substr($ym, 0, 4);
}

function a2kw($a, string $phase = '3ph'): ?float {
    if (!$a) return null;
    return $phase === '1ph'
        ? round(0.23 * (float)$a * 0.9, 2)
        : round(1.732 * 0.4 * (float)$a * 0.9, 2);
}

function cage_networks(PDO $pdo, int $cid): array {
    return $pdo->query("SELECT nt.id, nt.nom, nt.couleur
                        FROM cage_networks cn
                        JOIN network_types nt ON nt.id = cn.network_type_id
                        WHERE cn.cage_id = $cid ORDER BY nt.nom")->fetchAll();
}

function render_tags(array $tags, bool $tiny = false): string {
    $out = '';
    foreach ($tags as $t) {
        $bg = h($t['couleur']); $nom = h($t['nom']);
        $pad = $tiny ? 'padding:1px 6px;font-size:11px' : 'padding:3px 10px;font-size:12px';
        $out .= "<span style=\"display:inline-block;$pad;border-radius:10px;font-weight:600;"
              . "background:{$bg}22;color:{$bg};border:1px solid {$bg}55;margin:1px 2px\">$nom</span>";
    }
    return $out ?: '<span style="color:#9ca3af;font-size:12px">—</span>';
}

function cage_kpi(PDO $pdo, array $cage): array {
    $cid    = $cage['id'];
    $sumMax = (float)$pdo->query("SELECT COALESCE(SUM(power_max_kw),0) FROM racks WHERE cage_id=$cid AND statut='actif'")->fetchColumn();
    $occ    = (int)  $pdo->query("SELECT COUNT(*) FROM racks WHERE cage_id=$cid AND statut='actif'")->fetchColumn();
    $lastPic= $pdo->query("SELECT pic_kw FROM readings WHERE cage_id=$cid ORDER BY mois DESC LIMIT 1")->fetchColumn();
    $C = (float)$cage['power_contracted_kw'];
    // Installed recalculé depuis les tapoffs réels, parce que la colonne statique est fausse dès le lendemain de sa saisie.
    // Fallback sur la valeur manuelle si personne n'a renseigné les tapoffs. Ce qui arrive souvent.
    $sumTapoff = (float)$pdo->query(
        "SELECT COALESCE(SUM(CASE WHEN phase='1ph' THEN tapoff_amps*0.23*0.9
                                  ELSE tapoff_amps*1.732*0.4*0.9 END), 0)
         FROM racks WHERE cage_id=$cid AND tapoff_amps IS NOT NULL")->fetchColumn();
    $I = $sumTapoff > 0 ? round($sumTapoff, 2) : (float)$cage['power_installed_kw'];
    return [
        'occ_ratio'        => $cage['positions_total']>0 ? $occ/$cage['positions_total'] : null,
        'tapoff_ratio'     => $C>0 ? $I/$C       : null,
        'max_vs_installed' => $I>0 ? $sumMax/$I   : null,
        'max_vs_contract'  => $C>0 ? $sumMax/$C   : null,
        'real_vs_contract' => ($C>0 && $lastPic) ? (float)$lastPic/$C : null,
        'diversity'        => ($sumMax>0 && $lastPic) ? (float)$lastPic/$sumMax : null,
        'occ_count'        => $occ,
        'sum_max'          => $sumMax,
        'last_pic'         => $lastPic ? (float)$lastPic : null,
        'installed_kw'     => $I,
    ];
}

// ── Ce qui se passe quand quelqu'un appuie sur un bouton sans lire ce qu'il fait ────────────
$action = $_GET['action'] ?? ($_POST['action'] ?? 'dashboard');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    switch ($_POST['action'] ?? '') {

        case 'add_site':
            $nom_site = trim($_POST['nom']); $pays_site = trim($_POST['pays']??'');
            $pdo->prepare("INSERT INTO sites (nom, localisation, pays) VALUES (?,?,?)")
                ->execute([$nom_site, trim($_POST['localisation']??''), $pays_site]);
            log_event($pdo, 'Ajout', 'Site', "Site « $nom_site »" . ($pays_site ? " ($pays_site)" : '') . ' créé.');
            header('Location: ?'); exit;

        case 'add_cage':
            $nom_cage = trim($_POST['nom']); $sid = (int)$_POST['site_id'];
            $site_nom = (string)$pdo->query("SELECT nom FROM sites WHERE id=$sid")->fetchColumn();
            $pdo->prepare("INSERT INTO cages (site_id,nom,positions_total,power_contracted_kw,power_installed_kw,note) VALUES (?,?,?,?,?,?)")
                ->execute([$sid, $nom_cage, (int)$_POST['positions_total'],
                           (float)$_POST['power_contracted_kw'], (float)$_POST['power_installed_kw'],
                           trim($_POST['note']??'')]);
            log_event($pdo, 'Ajout', 'Cage', "Cage « $nom_cage » créée dans $site_nom — {$_POST['positions_total']} pos, {$_POST['power_contracted_kw']} kW contracted.");
            header('Location: ?'); exit;

        // ── Un rack. Pour les gens qui ont encore de la patience. ──
        case 'add_rack':
            $cid   = (int)$_POST['cage_id'];
            $phase = $_POST['phase'] === '1ph' ? '1ph' : '3ph';
            $amps  = $_POST['tapoff_amps']!=='' ? (float)$_POST['tapoff_amps'] : null;
            $pmax  = (float)$_POST['power_max_kw'];
            if ($pmax == 0 && $amps) $pmax = (float)a2kw($amps, $phase);
            $lbl_rack = trim($_POST['label']??'');
            $pdo->prepare("INSERT INTO racks (cage_id,label,position,phase,tapoff_amps,power_max_kw,statut) VALUES (?,?,?,?,?,?,?)")
                ->execute([$cid, $lbl_rack, trim($_POST['position']??''), $phase, $amps, $pmax, $_POST['statut']??'actif']);
            $cage_nom_r = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
            log_event($pdo, 'Ajout', 'Rack', "Rack « $lbl_rack » ajouté dans $cage_nom_r — $phase" . ($amps ? ", {$amps} A" : '') . ($pmax ? ", {$pmax} kW" : '') . ".", $cid);
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        // ── Ajout en masse. Parce que 48 racks un par un c'est vendredi soir garanti. ──
        case 'add_racks_bulk':
            $cid        = (int)$_POST['cage_id'];
            $nb         = max(1, (int)$_POST['nb_racks']);
            $pos_start  = (int)$_POST['position_start'];
            $prefix     = trim($_POST['label_prefix'] ?? 'R');
            $phase      = $_POST['phase'] === '1ph' ? '1ph' : '3ph';
            $amps       = $_POST['tapoff_amps']!=='' ? (float)$_POST['tapoff_amps'] : null;
            $pmax_in    = (float)$_POST['power_max_kw'];
            $statut     = $_POST['statut'] ?? 'actif';
            $st = $pdo->prepare("INSERT INTO racks (cage_id,label,position,phase,tapoff_amps,power_max_kw,statut) VALUES (?,?,?,?,?,?,?)");
            for ($i = 0; $i < $nb; $i++) {
                $pos  = $pos_start + $i;
                $lbl  = $prefix . sprintf('%02d', $pos);
                $pmax = $pmax_in;
                if ($pmax == 0 && $amps) $pmax = (float)a2kw($amps, $phase);
                $st->execute([$cid, $lbl, (string)$pos, $phase, $amps, $pmax, $statut]);
            }
            $cage_nom_b = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
            log_event($pdo, 'Ajout', 'Rack', "$nb rack(s) ajouté(s) dans $cage_nom_b — préfixe « $prefix », pos. $pos_start–".($pos_start+$nb-1).", $phase" . ($amps ? ", {$amps} A" : '') . ".", $cid);
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        // ── La purge. Irréversible. Bonne chance. ──
        case 'delete_racks_bulk':
            $cid = (int)$_POST['cage_id'];
            $ids = array_map('intval', (array)($_POST['rack_ids'] ?? []));
            if ($ids) {
                $ph = implode(',', $ids);
                $labels_del = $pdo->query("SELECT label FROM racks WHERE id IN ($ph)")->fetchAll(PDO::FETCH_COLUMN);
                $pdo->exec("DELETE FROM racks WHERE cage_id=$cid AND id IN ($ph)");
                $cage_nom_bd = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
                log_event($pdo, 'Suppression', 'Rack', count($ids)." rack(s) supprimé(s) dans $cage_nom_bd : ".implode(', ', $labels_del).".", $cid);
            }
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        case 'edit_rack':
            $rid   = (int)$_POST['rack_id'];
            $cid   = (int)$_POST['cage_id'];
            $phase = $_POST['phase'] === '1ph' ? '1ph' : '3ph';
            $amps  = $_POST['tapoff_amps']!=='' ? (float)$_POST['tapoff_amps'] : null;
            $pmax  = (float)$_POST['power_max_kw'];
            if ($pmax == 0 && $amps) $pmax = (float)a2kw($amps, $phase);
            $old_r = $pdo->query("SELECT * FROM racks WHERE id=$rid")->fetch();
            $pdo->prepare("UPDATE racks SET label=?,position=?,phase=?,tapoff_amps=?,power_max_kw=?,statut=? WHERE id=?")
                ->execute([trim($_POST['label']??''), trim($_POST['position']??''), $phase, $amps, $pmax, $_POST['statut']??'actif', $rid]);
            $cage_nom_e = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
            $chg = [];
            if ($old_r['label']    !== trim($_POST['label']??''))         $chg[] = "label : « {$old_r['label']} » → « ".trim($_POST['label'])." »";
            if ($old_r['phase']    !== $phase)                            $chg[] = "phase : {$old_r['phase']} → $phase";
            if ((string)$old_r['statut'] !== ($_POST['statut']??'actif')) $chg[] = "statut : {$old_r['statut']} → {$_POST['statut']}";
            $lbl_e = trim($_POST['label']??'') ?: $old_r['label'];
            log_event($pdo, 'Modification', 'Rack', "Rack « $lbl_e » modifié dans $cage_nom_e" . ($chg ? " — ".implode(', ',$chg) : '') . ".", $cid);
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        case 'delete_site':
            $sid_del = (int)$_POST['site_id'];
            $snom_del = (string)$pdo->query("SELECT nom FROM sites WHERE id=$sid_del")->fetchColumn();
            $pdo->exec("DELETE FROM sites WHERE id=$sid_del");
            log_event($pdo, 'Suppression', 'Site', "Site « $snom_del » supprimé.");
            header('Location: ?'); exit;

        case 'edit_site':
            $sid_e = (int)$_POST['site_id'];
            $pdo->prepare("UPDATE sites SET nom=?,pays=?,localisation=? WHERE id=?")
                ->execute([trim($_POST['nom']), trim($_POST['pays']??''), trim($_POST['localisation']??''), $sid_e]);
            log_event($pdo, 'Modification', 'Site', "Site mis à jour : « ".trim($_POST['nom'])." »" . (trim($_POST['pays']) ? " (".trim($_POST['pays']).")" : '') . ".");
            header('Location: ?'); exit;

        case 'delete_rack':
            $rid = (int)$_POST['rack_id'];
            $rack_row = $pdo->query("SELECT r.label, r.cage_id, c.nom AS cnom, s.nom AS snom FROM racks r JOIN cages c ON c.id=r.cage_id JOIN sites s ON s.id=c.site_id WHERE r.id=$rid")->fetch();
            $cid = (int)($rack_row['cage_id'] ?? 0);
            $pdo->exec("DELETE FROM racks WHERE id=$rid");
            if ($rack_row) log_event($pdo, 'Suppression', 'Rack', "Rack « {$rack_row['label']} » supprimé de {$rack_row['cnom']} ({$rack_row['snom']}).", $cid);
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        case 'import_reading':
            $cid  = (int)$_POST['cage_id'];
            $mois = $_POST['mois'];
            $kwh  = $_POST['energie_kwh']!=='' ? (float)$_POST['energie_kwh'] : null;
            $pic  = $_POST['pic_kw']!==''      ? (float)$_POST['pic_kw']      : null;
            $exists_r = $pdo->query("SELECT 1 FROM readings WHERE cage_id=$cid AND mois='$mois'")->fetchColumn();
            $pdo->prepare("INSERT INTO readings (cage_id,mois,energie_kwh,pic_kw) VALUES (?,?,?,?)
                           ON CONFLICT(cage_id,mois) DO UPDATE SET energie_kwh=excluded.energie_kwh,pic_kw=excluded.pic_kw")
                ->execute([$cid, $mois, $kwh, $pic]);
            $cage_nom_rd = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
            $action_rd = $exists_r ? 'Modification' : 'Ajout';
            log_event($pdo, $action_rd, 'Relevé', "Relevé $mois pour $cage_nom_rd — " . ($kwh!==null?"{$kwh} kWh":"") . ($pic!==null?", pic {$pic} kW":"") . ".", $cid);
            header('Location: ?action=cage&id='.$cid); exit;

        case 'add_network_type':
            $nom = trim($_POST['nom']);
            $col = $_POST['couleur'] ?? '#6b7280';
            if ($nom) {
                $pdo->prepare("INSERT INTO network_types (nom,couleur) VALUES (?,?) ON CONFLICT(nom) DO NOTHING")->execute([$nom, $col]);
                log_event($pdo, 'Ajout', 'Réseau', "Type de réseau « $nom » créé (couleur : $col).");
            }
            header('Location: ?action=networks'); exit;

        case 'delete_network_type':
            $ntid_del = (int)$_POST['nt_id'];
            $nt_nom = (string)$pdo->query("SELECT nom FROM network_types WHERE id=$ntid_del")->fetchColumn();
            $pdo->exec("DELETE FROM network_types WHERE id=$ntid_del");
            log_event($pdo, 'Suppression', 'Réseau', "Type de réseau « $nt_nom » supprimé.");
            header('Location: ?action=networks'); exit;

        case 'update_network_type':
            $ntid_upd = (int)$_POST['nt_id'];
            $nt_old = $pdo->query("SELECT nom, couleur FROM network_types WHERE id=$ntid_upd")->fetch();
            $nt_new_nom = trim($_POST['nom']); $nt_new_col = $_POST['couleur'];
            $pdo->prepare("UPDATE network_types SET nom=?,couleur=? WHERE id=?")->execute([$nt_new_nom, $nt_new_col, $ntid_upd]);
            $changes = [];
            if ($nt_old['nom'] !== $nt_new_nom) $changes[] = "nom : « {$nt_old['nom']} » → « $nt_new_nom »";
            if ($nt_old['couleur'] !== $nt_new_col) $changes[] = "couleur : {$nt_old['couleur']} → $nt_new_col";
            if ($changes) log_event($pdo, 'Modification', 'Réseau', "Réseau « $nt_new_nom » modifié — ".implode(', ', $changes).".");
            header('Location: ?action=networks'); exit;

        case 'delete_log':
            $pdo->exec("DELETE FROM logs WHERE id=".(int)$_POST['log_id']);
            header('Location: ?action=logs'); exit;

        case 'add_rack_tag':
            $rid  = (int)$_POST['rack_id'];
            $tag  = trim($_POST['tag'] ?? '');
            $rack_r = $pdo->query("SELECT r.cage_id, r.label, c.nom AS cnom FROM racks r JOIN cages c ON c.id=r.cage_id WHERE r.id=$rid")->fetch();
            $cid  = (int)($rack_r['cage_id'] ?? 0);
            if ($tag !== '') {
                $raw  = (string)$pdo->query("SELECT tags FROM racks WHERE id=$rid")->fetchColumn();
                $tags = parse_tags($raw);
                if (!in_array($tag, $tags)) { $tags[] = $tag; }
                $pdo->prepare("UPDATE racks SET tags=? WHERE id=?")->execute([implode(',', $tags), $rid]);
                log_event($pdo, 'Modification', 'Tag', "Tag « $tag » ajouté au rack « {$rack_r['label']} » ({$rack_r['cnom']}).", $cid);
            }
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        case 'remove_rack_tag':
            $rid  = (int)$_POST['rack_id'];
            $tag  = trim($_POST['tag'] ?? '');
            $rack_rt = $pdo->query("SELECT r.cage_id, r.label, c.nom AS cnom FROM racks r JOIN cages c ON c.id=r.cage_id WHERE r.id=$rid")->fetch();
            $cid  = (int)($rack_rt['cage_id'] ?? 0);
            $raw  = (string)$pdo->query("SELECT tags FROM racks WHERE id=$rid")->fetchColumn();
            $tags = array_filter(parse_tags($raw), fn($t) => $t !== $tag);
            $pdo->prepare("UPDATE racks SET tags=? WHERE id=?")->execute([implode(',', $tags), $rid]);
            log_event($pdo, 'Suppression', 'Tag', "Tag « $tag » retiré du rack « {$rack_rt['label']} » ({$rack_rt['cnom']}).", $cid);
            header('Location: ?action=cage&id='.$cid.'#racks'); exit;

        case 'toggle_cage_network':
            $cid  = (int)$_POST['cage_id'];
            $ntid = (int)$_POST['nt_id'];
            $nt_nom_t = (string)$pdo->query("SELECT nom FROM network_types WHERE id=$ntid")->fetchColumn();
            $cage_nom_t = (string)$pdo->query("SELECT c.nom||' ('||s.nom||')' FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$cid")->fetchColumn();
            $exists = $pdo->query("SELECT 1 FROM cage_networks WHERE cage_id=$cid AND network_type_id=$ntid")->fetchColumn();
            if ($exists) {
                $pdo->exec("DELETE FROM cage_networks WHERE cage_id=$cid AND network_type_id=$ntid");
                log_event($pdo, 'Suppression', 'Réseau', "Réseau « $nt_nom_t » retiré de $cage_nom_t.", $cid);
            } else {
                $pdo->prepare("INSERT INTO cage_networks (cage_id,network_type_id) VALUES (?,?)")->execute([$cid,$ntid]);
                log_event($pdo, 'Ajout', 'Réseau', "Réseau « $nt_nom_t » ajouté à $cage_nom_t.", $cid);
            }
            header('Location: ?action=cage&id='.$cid); exit;
    }
}

?><!doctype html>
<html lang="fr"><head>
<meta charset="utf-8">
<title>SCP – Simple Capacity Planning</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<style>
 :root{--vert:#1a7f37;--orange:#d97706;--rouge:#b91c1c;--bg:#f7f8fa;--card:#fff;--line:#e5e7eb}
 *{box-sizing:border-box}
 body{font-family:-apple-system,Segoe UI,Roboto,sans-serif;margin:0;background:var(--bg);color:#111827;font-size:14px}
 header{background:#111827;color:#fff;padding:12px 24px;display:flex;align-items:center;gap:28px}
 .brand{font-size:17px;font-weight:700;letter-spacing:-.3px;color:#fff;text-decoration:none}
 .brand span{font-weight:400;font-size:13px;color:#94a3b8;margin-left:6px}
 a.nav{color:#94a3b8;text-decoration:none;font-size:13px}
 a.nav:hover,.nav.active{color:#fff}
 main{padding:24px;max-width:1500px;margin:0 auto}
 h2{font-size:15px;font-weight:600;margin:0 0 14px}
 h3{font-size:13.5px;font-weight:600;margin:20px 0 10px;color:#374151}
 .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:18px}
 .card{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:14px}
 .card .lbl{font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:.5px}
 .card .val{font-size:20px;font-weight:700;margin:4px 0 2px}
 table{width:100%;background:var(--card);border-collapse:collapse;border-radius:8px;overflow:hidden;border:1px solid var(--line)}
 th,td{text-align:left;padding:8px 11px;border-bottom:1px solid var(--line)}
 th{background:#f9fafb;font-weight:600;font-size:11px;text-transform:uppercase;color:#6b7280;white-space:nowrap}
 tr:last-child td{border-bottom:none}
 tr:hover td{background:#fafafa}
 td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
 td.ctr{text-align:center}
 .pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600}
 .pill.vert  {background:#dcfce7;color:var(--vert)}
 .pill.orange{background:#fed7aa;color:var(--orange)}
 .pill.rouge {background:#fecaca;color:var(--rouge)}
 .pill.na    {background:#e5e7eb;color:#6b7280}
 a.cage-link{color:#2563eb;text-decoration:none;font-weight:500}
 a.cage-link:hover{text-decoration:underline}
 .two-col{display:grid;grid-template-columns:3fr 1fr;gap:20px}
 @media(max-width:860px){.two-col{grid-template-columns:1fr}}
 .form-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
 label.fl{font-size:12px;color:#6b7280;display:flex;flex-direction:column;gap:3px}
 input,select{padding:6px 9px;border:1px solid var(--line);border-radius:5px;font-size:13.5px;background:#fff;color:#111}
 input:focus,select:focus{outline:2px solid #2563eb;outline-offset:1px}
 input[type=checkbox]{width:15px;height:15px;cursor:pointer;accent-color:#2563eb}
 button{background:#2563eb;color:#fff;border:none;padding:7px 14px;border-radius:5px;cursor:pointer;font-weight:500;font-size:13.5px}
 button:hover{background:#1d4ed8}
 button.sm{padding:3px 8px;font-size:12px}
 button.danger{background:#dc2626}
 button.danger:hover{background:#b91c1c}
 button.ghost{background:transparent;color:#6b7280;border:1px solid var(--line)}
 button.ghost:hover{background:#f3f4f6;color:#111}
 button.warn{background:#b45309}
 button.warn:hover{background:#92400e}
 .sep{margin-top:24px;border-top:1px solid var(--line);padding-top:20px}
 .hint{font-size:12px;color:#9ca3af;margin:5px 0 0}
 details summary{cursor:pointer;font-size:13.5px;font-weight:600;color:#374151;padding:6px 0;user-select:none}
 details[open] summary{color:#2563eb}
 .box{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:16px}
 .rack-box{background:#f9fafb;border:1px solid var(--line);border-radius:8px;padding:16px;margin-top:4px}
 .tab-btns{display:flex;gap:0;border-bottom:2px solid var(--line);margin-bottom:16px}
 .tab-btn{background:none;border:none;padding:8px 18px;font-size:13.5px;font-weight:500;color:#6b7280;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-2px}
 .tab-btn.active{color:#2563eb;border-bottom-color:#2563eb}
 .tab-pane{display:none}
 .tab-pane.active{display:block}
 .phase-badge{display:inline-block;padding:1px 6px;border-radius:4px;font-size:11px;font-weight:600;background:#e0f2fe;color:#0369a1}
 .phase-badge.mono{background:#fef9c3;color:#854d0e}
</style>
</head><body>

<header>
  <a href="?" class="brand">SCP <span>Simple Capacity Planning</span></a>
  <a href="?"                class="nav<?=$action==='dashboard'||$action===''?' active':''?>">Dashboard</a>
  <a href="?action=simulate" class="nav<?=$action==='simulate'?' active':''?>">Simulateur</a>
  <a href="?action=networks" class="nav<?=$action==='networks'?' active':''?>">Réseaux</a>
  <a href="?action=logs"     class="nav<?=$action==='logs'?' active':''?>">Journal</a>
  <a href="?action=about"    class="nav<?=$action==='about'?' active':''?>">À propos</a>
</header>

<main>

<?php // ═══════════════════════ RÉSEAUX — personne ne met ces infos à jour, mais on leur donne quand même un écran
if ($action === 'networks'):
  $nets = $pdo->query("SELECT nt.*, COUNT(cn.cage_id) AS nb_cages
                       FROM network_types nt
                       LEFT JOIN cage_networks cn ON cn.network_type_id=nt.id
                       GROUP BY nt.id ORDER BY nt.nom")->fetchAll();
  $palette = ['#2563eb','#7c3aed','#16a34a','#d97706','#0891b2','#db2777','#dc2626','#65a30d','#0d9488','#9333ea','#6b7280','#111827'];
?>
<style>
  .nuancier{display:flex;gap:5px;flex-wrap:wrap;align-items:center}
  .sw{width:22px;height:22px;border-radius:50%;cursor:pointer;border:2px solid transparent;flex-shrink:0;transition:transform .1s}
  .sw:hover{transform:scale(1.2)}
  .sw.sel{border-color:#fff;box-shadow:0 0 0 2px #111}
</style>
<h2>Types de réseau</h2>
<table>
  <tr><th>Nom</th><th>Couleur actuelle</th><th>Changer la couleur</th><th class="num">Cages</th><th></th></tr>
  <?php foreach ($nets as $nt):
    $uid = 'c'.$nt['id'];
  ?>
  <tr>
    <td>
      <form method="post" style="display:flex;align-items:center;gap:8px;margin:0" id="form-<?=$uid?>">
        <input type="hidden" name="action"  value="update_network_type">
        <input type="hidden" name="nt_id"   value="<?=$nt['id']?>">
        <input name="nom"    value="<?=h($nt['nom'])?>" style="width:150px">
        <input type="hidden" name="couleur" id="inp-<?=$uid?>" value="<?=h($nt['couleur'])?>">
        <button class="ghost sm">Sauvegarder</button>
      </form>
    </td>
    <td>
      <span id="dot-<?=$uid?>" style="display:inline-block;width:16px;height:16px;border-radius:50%;background:<?=h($nt['couleur'])?>;vertical-align:middle;margin-right:5px"></span>
      <code id="cod-<?=$uid?>" style="font-size:12px"><?=h($nt['couleur'])?></code>
    </td>
    <td>
      <div class="nuancier">
        <?php foreach ($palette as $col):
          $sel = strtolower($col) === strtolower($nt['couleur']) ? ' sel' : '';
        ?>
        <span class="sw<?=$sel?>" style="background:<?=$col?>"
              data-col="<?=$col?>" onclick="pickColor('<?=$uid?>','<?=$col?>')"></span>
        <?php endforeach; ?>
      </div>
    </td>
    <td class="num"><?=$nt['nb_cages']?></td>
    <td>
      <form method="post" onsubmit="return confirm('Supprimer ce type de réseau ?')">
        <input type="hidden" name="action" value="delete_network_type">
        <input type="hidden" name="nt_id"  value="<?=$nt['id']?>">
        <button class="danger sm">Supprimer</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>

<div class="sep">
  <h3>Ajouter un type de réseau</h3>
  <form method="post" class="box" style="max-width:600px">
    <input type="hidden" name="action"  value="add_network_type">
    <input type="hidden" name="couleur" id="inp-new" value="<?=$palette[count($nets) % count($palette)]?>">
    <div class="form-row" style="margin-bottom:12px">
      <label class="fl">Nom <input name="nom" required style="width:180px"></label>
    </div>
    <div style="margin-bottom:12px">
      <div style="font-size:12px;color:#6b7280;margin-bottom:6px">Couleur
        — <span id="dot-new" style="display:inline-block;width:14px;height:14px;border-radius:50%;background:<?=$palette[count($nets) % count($palette)]?>;vertical-align:middle"></span>
        <code id="cod-new" style="font-size:12px"><?=h($palette[count($nets) % count($palette)])?></code>
      </div>
      <div class="nuancier">
        <?php foreach ($palette as $i => $col):
          $sel = $i === (count($nets) % count($palette)) ? ' sel' : '';
        ?>
        <span class="sw<?=$sel?>" style="background:<?=$col?>"
              onclick="pickColor('new','<?=$col?>')"></span>
        <?php endforeach; ?>
      </div>
    </div>
    <button>Ajouter</button>
  </form>
</div>

<script>
function pickColor(uid, col) {
  document.getElementById('inp-'+uid).value = col;
  document.getElementById('dot-'+uid).style.background = col;
  document.getElementById('cod-'+uid).textContent = col;
  // Remonte dans le DOM pour trouver le contexte. Parce que chaque ligne a son propre formulaire, évidemment.
  const inp = document.getElementById('inp-'+uid);
  const ctx = uid === 'new' ? inp.closest('form') : inp.closest('tr');
  if (ctx) ctx.querySelectorAll('.sw').forEach(s => {
    // data-col parce que .style.background retourne du rgb() en douce. Merci les navigateurs.
    s.classList.toggle('sel', s.dataset.col === col);
  });
}
</script>

<?php // ═══════════════════════ SIMULATEUR — répond "insuffisant" la plupart du temps
elseif ($action === 'simulate'):
  $need_racks = (int)  ($_GET['racks']   ?? 0);
  $need_kw    = (float)($_GET['kw']      ?? 0);
  $need_net   = (int)  ($_GET['net_id']  ?? 0);
  $need_pays  = trim(  $_GET['pays']     ?? '');
  $all_nets   = $pdo->query("SELECT * FROM network_types ORDER BY nom")->fetchAll();
  $all_pays   = $pdo->query("SELECT DISTINCT pays FROM sites WHERE pays IS NOT NULL AND pays != '' ORDER BY pays")->fetchAll(PDO::FETCH_COLUMN);
  $all_cages  = $pdo->query("SELECT c.*, s.nom AS site_nom, s.pays AS site_pays FROM cages c JOIN sites s ON s.id=c.site_id ORDER BY s.pays, s.nom, c.nom")->fetchAll();
?>
<h2>Simulateur de placement</h2>
<form class="form-row box" method="get" style="margin-bottom:18px">
  <input type="hidden" name="action" value="simulate">
  <label class="fl">Nb racks à poser
    <input type="number" name="racks" value="<?=h($need_racks)?>" min="1" style="width:80px"></label>
  <label class="fl">kW max / rack
    <input type="number" step="0.1" name="kw" value="<?=h($need_kw)?>" min="0" style="width:90px"></label>
  <label class="fl">Type de réseau requis
    <select name="net_id" style="width:170px">
      <option value="0">— tous —</option>
      <?php foreach ($all_nets as $n): ?>
        <option value="<?=$n['id']?>" <?=$need_net==$n['id']?'selected':''?>><?=h($n['nom'])?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="fl">Pays
    <select name="pays" style="width:140px">
      <option value="">— tous —</option>
      <?php foreach ($all_pays as $p): ?>
        <option value="<?=h($p)?>" <?=$need_pays===$p?'selected':''?>><?=h($p)?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button>Simuler</button>
</form>

<?php if ($need_racks && $need_kw): ?>
  <table>
    <tr><th>Pays</th><th>Site</th><th>Cage</th><th>Réseaux</th>
        <th class="num">Pos. libres</th><th class="num">Marge kW</th><th class="num">Racks faisables</th><th>Verdict</th></tr>
    <?php
    $shown = 0;
    foreach ($all_cages as $c):
      if ($need_pays && ($c['site_pays'] ?? '') !== $need_pays) continue;
      if ($need_net) {
          $has = $pdo->query("SELECT 1 FROM cage_networks WHERE cage_id={$c['id']} AND network_type_id=$need_net")->fetchColumn();
          if (!$has) continue;
      }
      $k       = cage_kpi($pdo, $c);
      $tags    = cage_networks($pdo, (int)$c['id']);
      $libres  = $c['positions_total'] - $k['occ_count'];
      $margeKw = $c['power_contracted_kw'] - $k['sum_max'];
      $capKw   = $need_kw > 0 ? (int)floor($margeKw / $need_kw) : 0;
      $fit     = min($libres, $capKw);
      $ok      = $fit >= $need_racks;
      $shown++;
    ?>
    <tr>
      <td><?=h($c['site_pays'] ?? '—')?></td>
      <td><?=h($c['site_nom'])?></td>
      <td><a class="cage-link" href="?action=cage&id=<?=$c['id']?>"><?=h($c['nom'])?></a></td>
      <td><?=render_tags($tags, true)?></td>
      <td class="num"><?=$libres?></td>
      <td class="num"><?=number_format($margeKw,1)?></td>
      <td class="num"><?=max(0,$fit)?></td>
      <td><?=$ok?'<span class="pill vert">OK</span>':'<span class="pill rouge">Insuffisant</span>'?></td>
    </tr>
    <?php endforeach;
    if (!$shown): ?><tr><td colspan="8" style="color:#9ca3af;text-align:center;padding:16px">Aucune cage ne correspond aux critères.</td></tr><?php endif; ?>
  </table>
<?php endif; ?>

<?php // ═══════════════════════ FICHE CAGE — là où on voit vraiment à quel point c'est plein
elseif ($action === 'cage'):
  $id   = (int)$_GET['id'];
  $cage = $pdo->query("SELECT c.*, s.nom AS site_nom, s.pays AS site_pays FROM cages c JOIN sites s ON s.id=c.site_id WHERE c.id=$id")->fetch();
  if (!$cage) { echo '<p>Cage introuvable.</p>'; exit; }
  $k          = cage_kpi($pdo, $cage);
  $readings   = $pdo->query("SELECT mois,energie_kwh,pic_kw FROM readings WHERE cage_id=$id ORDER BY mois ASC")->fetchAll();
  $racks      = $pdo->query("SELECT * FROM racks WHERE cage_id=$id ORDER BY CAST(position AS INTEGER), label")->fetchAll();
  $cage_nets  = cage_networks($pdo, $id);
  $cage_net_ids = array_column($cage_nets, 'id');
  $all_nets   = $pdo->query("SELECT * FROM network_types ORDER BY nom")->fetchAll();
  // Devine la prochaine position. Se trompe si quelqu'un a supprimé des racks au milieu. Ce qui arrive.
  $next_pos   = (int)($pdo->query("SELECT COALESCE(MAX(CAST(position AS INTEGER)),0)+1 FROM racks WHERE cage_id=$id")->fetchColumn());
?>
  <p style="margin-bottom:12px"><a href="?" style="color:#6b7280;text-decoration:none">← Dashboard</a></p>
  <h2><?=h($cage['site_pays'] ? $cage['site_pays'].' · ' : '')?><?=h($cage['site_nom'])?> / <?=h($cage['nom'])?></h2>

  <!-- KPIs. Les chiffres qui font peur aux managers en réunion. -->
  <div class="cards">
    <div class="card"><div class="lbl">Positions</div><div class="val"><?=$k['occ_count']?>/<?=$cage['positions_total']?></div><span class="pill <?=cls($k['occ_ratio'])?>"><?=pct($k['occ_ratio'])?></span></div>
    <div class="card"><div class="lbl">Power contracted</div><div class="val"><?=$cage['power_contracted_kw']?> kW</div></div>
    <div class="card"><div class="lbl">Installed (tapoff)</div><div class="val"><?=number_format($k['installed_kw'],1)?> kW</div><span class="pill <?=cls($k['tapoff_ratio'])?>"><?=pct($k['tapoff_ratio'])?></span></div>
    <div class="card"><div class="lbl">Σ max racks</div><div class="val"><?=number_format($k['sum_max'],1)?> kW</div><span class="pill <?=cls($k['max_vs_contract'])?>"><?=pct($k['max_vs_contract'])?> contract</span></div>
    <div class="card"><div class="lbl">Dernier pic mesuré</div><div class="val"><?=$k['last_pic']!==null?number_format($k['last_pic'],1).' kW':'—'?></div></div>
    <div class="card"><div class="lbl">Foisonnement</div><div class="val"><?=$k['diversity']!==null?number_format($k['diversity'],2):'—'?></div></div>
  </div>

  <!-- Réseaux. Personne ne sait vraiment ce qu'il y a là-dedans. -->
  <div class="sep">
    <h3>Types de réseau présents</h3>
    <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
      <?php foreach ($all_nets as $nt):
        $active = in_array($nt['id'], $cage_net_ids);
        $col    = h($nt['couleur']);
        $style  = $active
          ? "background:{$col}22;color:{$col};border:1.5px solid {$col};font-weight:700;padding:5px 14px;border-radius:20px;font-size:13px;cursor:pointer"
          : "background:#f3f4f6;color:#9ca3af;border:1.5px dashed #d1d5db;padding:5px 14px;border-radius:20px;font-size:13px;cursor:pointer";
      ?>
      <form method="post" style="margin:0">
        <input type="hidden" name="action"  value="toggle_cage_network">
        <input type="hidden" name="cage_id" value="<?=$id?>">
        <input type="hidden" name="nt_id"   value="<?=$nt['id']?>">
        <button type="submit" style="<?=$style?>;border:1.5px solid <?=$active?$col:'#d1d5db'?>"><?=$active?'✓ ':''?><?=h($nt['nom'])?></button>
      </form>
      <?php endforeach;
      if (!$all_nets): ?><a href="?action=networks" class="hint">Aucun type défini — créer des types de réseau</a><?php endif; ?>
    </div>
  </div>

  <!-- ══ Les racks. Raison d'être de tout cet outil. ══ -->
  <div class="sep" id="racks">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
      <h3 style="margin:0">Racks (<?=count($racks)?>)</h3>
    </div>

    <!-- Form hors table parce que HTML interdit les forms imbriqués depuis 1995. La norme tient bon. -->
    <form method="post" id="form-bulk-del" style="display:none">
      <input type="hidden" name="action"  value="delete_racks_bulk">
      <input type="hidden" name="cage_id" value="<?=$id?>">
      <span id="bulk-ids-container"></span>
    </form>

    <!-- Modal maison. Parce que <dialog> n'est pas fiable partout en 2025. Progress. -->
    <div id="dlg-rack" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:999;align-items:center;justify-content:center" onclick="if(event.target===this)closeDlg('dlg-rack')">
      <div style="background:#fff;border:1px solid var(--line);border-radius:8px;padding:24px;min-width:500px;max-width:96vw;box-shadow:0 8px 32px #0003">
        <h3 style="margin:0 0 14px">Modifier le rack</h3>
        <form method="post">
          <input type="hidden" name="action"  value="edit_rack">
          <input type="hidden" name="cage_id" value="<?=$id?>">
          <input type="hidden" name="rack_id" id="edit-rid">
          <div class="form-row" style="flex-wrap:wrap;margin-bottom:14px">
            <label class="fl">Label <input name="label" id="edit-label" style="width:100px"></label>
            <label class="fl">Position <input name="position" id="edit-pos" style="width:70px"></label>
            <label class="fl">Phase
              <select name="phase" id="edit-phase" onchange="calcKwE()" style="width:110px">
                <option value="3ph">3ph 400V</option>
                <option value="1ph">1ph 230V</option>
              </select>
            </label>
            <label class="fl">Tapoff (A)
              <input type="number" step="0.1" name="tapoff_amps" id="edit-amps" style="width:90px" oninput="calcKwE()"></label>
            <label class="fl">kW max <small id="edit-lbl-kw" style="font-weight:400;color:#9ca3af">ou 0</small>
              <input type="number" step="0.1" name="power_max_kw" id="edit-kw" style="width:90px"></label>
            <label class="fl">Statut
              <select name="statut" id="edit-statut" style="width:110px">
                <option value="actif">actif</option>
                <option value="libre">libre</option>
                <option value="reserve">réservé</option>
              </select>
            </label>
          </div>
          <div style="display:flex;gap:8px">
            <button>Enregistrer</button>
            <button type="button" class="ghost" onclick="closeDlg('dlg-rack')">Annuler</button>
          </div>
        </form>
      </div>
    </div>

    <?php if ($racks): ?>
    <div style="display:flex;gap:8px;margin-bottom:8px;align-items:center">
      <button type="button" class="ghost sm" onclick="toggleAll()">Tout sélectionner / désélectionner</button>
      <button type="button" class="danger sm" onclick="submitBulkDelete()">Supprimer la sélection</button>
      <span id="sel-count" style="font-size:12px;color:#6b7280"></span>
    </div>
    <table>
      <tr>
        <th class="ctr"><input type="checkbox" id="chk-all" onchange="toggleAll(this.checked)"></th>
        <th>Label</th><th>Pos.</th>
        <th>Phase</th>
        <th class="num">Tapoff (A)</th>
        <th class="num">≈ kW tapoff</th>
        <th class="num">kW max rack</th>
        <th>Statut</th>
        <th>Tags</th>
        <th></th>
      </tr>
      <?php foreach ($racks as $r):
        $kw_t  = a2kw($r['tapoff_amps'], $r['phase'] ?? '3ph');
        $scol  = match($r['statut']) { 'actif'=>'#1a7f37','libre'=>'#2563eb','reserve'=>'#7c3aed', default=>'#6b7280' };
        $rtags = parse_tags($r['tags'] ?? '');
      ?>
      <tr>
        <td class="ctr"><input type="checkbox" value="<?=$r['id']?>" class="rack-chk" onchange="updateCount()"></td>
        <td><?=h($r['label'])?></td>
        <td><?=h($r['position'])?></td>
        <td><span class="phase-badge <?=$r['phase']==='1ph'?'mono':''?>"><?=h($r['phase']??'3ph')?></span></td>
        <td class="num"><?=$r['tapoff_amps']!==null?h($r['tapoff_amps']).' A':'—'?></td>
        <td class="num"><?=$kw_t!==null?number_format($kw_t,2).' kW':'—'?></td>
        <td class="num"><?=number_format((float)$r['power_max_kw'],2)?> kW</td>
        <td><span style="display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;background:<?=$scol?>22;color:<?=$scol?>"><?=h($r['statut'])?></span></td>
        <td style="min-width:140px">
          <?php foreach ($rtags as $rt): $tc = tag_color($rt); ?>
          <form method="post" style="display:inline;margin:0 2px 2px 0">
            <input type="hidden" name="action"  value="remove_rack_tag">
            <input type="hidden" name="rack_id" value="<?=$r['id']?>">
            <input type="hidden" name="tag"     value="<?=h($rt)?>">
            <button type="submit" style="display:inline-flex;align-items:center;gap:3px;padding:1px 7px 1px 8px;border-radius:10px;font-size:11px;font-weight:600;background:<?=$tc?>18;color:<?=$tc?>;border:1px solid <?=$tc?>44;cursor:pointer;line-height:1.6"><?=h($rt)?> <span style="font-size:10px;opacity:.7">×</span></button>
          </form>
          <?php endforeach; ?>
          <form method="post" style="display:inline-flex;align-items:center;gap:3px;margin:2px 0 0">
            <input type="hidden" name="action"  value="add_rack_tag">
            <input type="hidden" name="rack_id" value="<?=$r['id']?>">
            <input name="tag" placeholder="+ tag" maxlength="32" style="width:58px;padding:2px 5px;font-size:11px;border-radius:4px;border:1px dashed #d1d5db;background:#fafafa">
            <button type="submit" class="sm" style="padding:2px 7px;font-size:11px;background:#e5e7eb;color:#374151;border:none;border-radius:4px">+</button>
          </form>
        </td>
        <td style="white-space:nowrap">
          <button type="button" class="ghost sm"
                  onclick="openEditRack(<?=$r['id']?>,<?=h(json_encode((string)$r['label']))?>,<?=h(json_encode((string)$r['position']))?>,<?=h(json_encode($r['phase']??'3ph'))?>,<?=h(json_encode($r['tapoff_amps']!==null?(float)$r['tapoff_amps']:''))?>,<?=h(json_encode((float)$r['power_max_kw']))?>,<?=h(json_encode($r['statut']))?>)">
            Éditer
          </button>
          <form method="post" style="display:inline;margin-left:4px" onsubmit="return confirm('Supprimer ce rack ?')">
            <input type="hidden" name="action"  value="delete_rack">
            <input type="hidden" name="rack_id" value="<?=$r['id']?>">
            <button class="danger sm">✕</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php else: ?>
      <p class="hint">Aucun rack dans cette cage.</p>
    <?php endif; ?>

    <!-- Onglets. L'illusion d'une vraie interface applicative. -->
    <div style="margin-top:20px">
      <div class="tab-btns">
        <button class="tab-btn active" onclick="switchTab('single',this)">Ajouter un rack</button>
        <button class="tab-btn"        onclick="switchTab('bulk',  this)">Ajout en masse</button>
      </div>

      <!-- Un rack à la fois. Pour les lève-tôt. -->
      <div class="tab-pane active rack-box" id="tab-single">
        <form method="post">
          <input type="hidden" name="action"  value="add_rack">
          <input type="hidden" name="cage_id" value="<?=$id?>">
          <div class="form-row">
            <label class="fl">Label <input name="label" style="width:100px" placeholder="R<?=sprintf('%02d',$next_pos)?>"></label>
            <label class="fl">Position <input name="position" style="width:70px" value="<?=$next_pos?>"></label>
            <label class="fl">Phase
              <select name="phase" id="s-phase" onchange="calcKwS()" style="width:100px">
                <option value="3ph">3ph 400V</option>
                <option value="1ph">1ph 230V</option>
              </select>
            </label>
            <label class="fl">Tapoff (A) <small style="font-weight:400">facultatif</small>
              <input type="number" step="0.1" name="tapoff_amps" id="s-amps" style="width:90px"
                     oninput="calcKwS()" placeholder="ex : 32"></label>
            <label class="fl">kW max rack <small id="s-lbl-kw" style="font-weight:400;color:#9ca3af">ou 0 si tapoff</small>
              <input type="number" step="0.1" name="power_max_kw" value="0" id="s-kw" style="width:90px"></label>
            <label class="fl">Statut
              <select name="statut" style="width:100px">
                <option value="actif">actif</option>
                <option value="libre">libre</option>
                <option value="reserve">réservé</option>
              </select>
            </label>
            <button style="align-self:flex-end">Ajouter</button>
          </div>
        </form>
      </div>

      <!-- En masse. Dernier recours avant de regretter. -->
      <div class="tab-pane rack-box" id="tab-bulk">
        <form method="post">
          <input type="hidden" name="action"  value="add_racks_bulk">
          <input type="hidden" name="cage_id" value="<?=$id?>">
          <div class="form-row">
            <label class="fl">Nb de racks à créer
              <input type="number" name="nb_racks" value="1" min="1" style="width:80px"></label>
            <label class="fl">Préfixe label <input name="label_prefix" value="R" style="width:70px"></label>
            <label class="fl">Position de départ
              <input type="number" name="position_start" value="<?=$next_pos?>" min="1" style="width:80px"></label>
            <label class="fl">Phase
              <select name="phase" id="b-phase" onchange="calcKwB()" style="width:100px">
                <option value="3ph">3ph 400V</option>
                <option value="1ph">1ph 230V</option>
              </select>
            </label>
            <label class="fl">Tapoff (A) <small style="font-weight:400">facultatif, identique pour tous</small>
              <input type="number" step="0.1" name="tapoff_amps" id="b-amps" style="width:90px"
                     oninput="calcKwB()" placeholder="ex : 32"></label>
            <label class="fl">kW max / rack <small id="b-lbl-kw" style="font-weight:400;color:#9ca3af">ou 0 si tapoff</small>
              <input type="number" step="0.1" name="power_max_kw" value="0" id="b-kw" style="width:90px"></label>
            <label class="fl">Statut
              <select name="statut" style="width:100px">
                <option value="actif">actif</option>
                <option value="libre">libre</option>
                <option value="reserve">réservé</option>
              </select>
            </label>
            <button style="align-self:flex-end" class="warn">Créer les racks</button>
          </div>
          <p class="hint">Les racks seront nommés préfixe+01, préfixe+02 … et positionnés de manière consécutive.</p>
        </form>
      </div>
    </div>
  </div><!-- /racks — merci de fermer ses divs, les adultes le font -->

  <!-- Audit. Les preuves ne mentent pas. Les gens, si. -->
  <?php
  $cage_logs = $pdo->query("SELECT * FROM logs WHERE cage_id=$id ORDER BY id DESC LIMIT 5")->fetchAll();
  $nb_logs   = (int)$pdo->query("SELECT COUNT(*) FROM logs WHERE cage_id=$id")->fetchColumn();
  ?>
  <div class="sep">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
      <h3 style="margin:0">Journal d'audit (<?=$nb_logs?> entrée<?=$nb_logs>1?'s':''?>)</h3>
      <a href="?action=logs&cage_id=<?=$id?>" style="font-size:12px;color:#2563eb">Voir tout →</a>
    </div>
    <?php if ($cage_logs): ?>
    <table>
      <tr><th>Date / heure</th><th>Action</th><th>Entité</th><th>Description</th></tr>
      <?php foreach ($cage_logs as $l): ?>
      <tr>
        <td style="white-space:nowrap;color:#6b7280;font-size:12px"><?=h(str_replace('T',' ', $l['created_at']))?></td>
        <td><span style="display:inline-block;padding:2px 9px;border-radius:10px;font-size:11px;font-weight:700;<?=log_badge($l['action'])?>"><?=h($l['action'])?></span></td>
        <td style="font-size:12px;color:#374151"><?=h($l['entite'])?></td>
        <td style="color:#6b7280;max-width:360px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?=h($l['description'])?>"><?=h($l['description'])?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php else: ?>
      <p class="hint">Aucune entrée dans le journal pour cette cage.</p>
    <?php endif; ?>
  </div>

  <!-- Historique. Pour comparer avec l'époque où les courbes montaient dans le bon sens. -->
  <div class="sep two-col">
    <div>
      <h3>Historique mensuel</h3>
      <?php if ($readings): ?><canvas id="chart" height="100"></canvas><?php endif; ?>
      <table style="margin-top:14px">
        <tr><th>Mois</th><th class="num">Énergie (kWh)</th><th class="num">Pic (kW)</th></tr>
        <?php foreach (array_reverse($readings) as $r): ?>
          <tr>
            <td><?=fmt_mois($r['mois'])?></td>
            <td class="num"><?=$r['energie_kwh']!==null?number_format($r['energie_kwh'],0):'—'?></td>
            <td class="num"><?=$r['pic_kw']!==null?number_format($r['pic_kw'],1):'—'?></td>
          </tr>
        <?php endforeach;
        if (!$readings): ?><tr><td colspan="3" style="color:#9ca3af">Aucun relevé.</td></tr><?php endif; ?>
      </table>
    </div>
    <div>
      <h3>Ajouter / maj un relevé</h3>
      <form method="post" class="box" style="display:flex;flex-direction:column;gap:10px">
        <input type="hidden" name="action"  value="import_reading">
        <input type="hidden" name="cage_id" value="<?=$id?>">
        <label class="fl">Mois (AAAA-MM)
          <input name="mois" required pattern="\d{4}-\d{2}" value="<?=date('Y-m')?>" placeholder="<?=date('Y-m')?>">
          <span style="font-size:11px;color:#9ca3af">Format de saisie : AAAA-MM</span>
        </label>
        <label class="fl">Énergie (kWh) <input type="number" step="1" name="energie_kwh"></label>
        <label class="fl">Pic kW <input type="number" step="0.01" name="pic_kw"></label>
        <button>Enregistrer</button>
      </form>
    </div>
  </div>

  <script>
  <?php if ($readings): ?>
  new Chart(document.getElementById('chart'), {
    type:'line',
    data:{ labels:<?=json_encode(array_column($readings,'mois'))?>, datasets:[
      { label:'Pic kW', data:<?=json_encode(array_map(fn($r)=>$r['pic_kw']!==null?(float)$r['pic_kw']:null,$readings))?>,
        borderColor:'#2563eb', backgroundColor:'rgba(37,99,235,.1)', fill:true, tension:.3, spanGaps:true },
      { label:'Contracted', data:Array(<?=count($readings)?>).fill(<?=$cage['power_contracted_kw']?>), borderColor:'#b91c1c', borderDash:[5,5], pointRadius:0 },
      { label:'Installed',  data:Array(<?=count($readings)?>).fill(<?=$k['installed_kw']?>),  borderColor:'#d97706', borderDash:[5,5], pointRadius:0 },
    ]},
    options:{ plugins:{legend:{position:'bottom'}}, scales:{ y:{beginAtZero:true,title:{display:true,text:'kW'}} } }
  });
  <?php endif; ?>

  function kwFromAmps(amps, phase) {
    if (!amps) return null;
    return phase === '1ph' ? (0.23 * amps * 0.9).toFixed(2) : (1.732 * 0.4 * amps * 0.9).toFixed(2);
  }
  function calcKwS() {
    const kw = kwFromAmps(parseFloat(document.getElementById('s-amps').value), document.getElementById('s-phase').value);
    const lbl = document.getElementById('s-lbl-kw');
    lbl.textContent = kw ? '≈ '+kw+' kW (calculé)' : 'ou 0 si tapoff';
    if (kw && parseFloat(document.getElementById('s-kw').value)==0) document.getElementById('s-kw').placeholder = kw;
  }
  function calcKwB() {
    const kw = kwFromAmps(parseFloat(document.getElementById('b-amps').value), document.getElementById('b-phase').value);
    const lbl = document.getElementById('b-lbl-kw');
    lbl.textContent = kw ? '≈ '+kw+' kW / rack (calculé)' : 'ou 0 si tapoff';
    if (kw && parseFloat(document.getElementById('b-kw').value)==0) document.getElementById('b-kw').placeholder = kw;
  }
  function switchTab(id, btn) {
    document.querySelectorAll('.tab-pane').forEach(p=>p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b=>b.classList.remove('active'));
    document.getElementById('tab-'+id).classList.add('active');
    btn.classList.add('active');
  }
  function selCount() { return document.querySelectorAll('.rack-chk:checked').length; }
  function updateCount() {
    const n = selCount();
    document.getElementById('sel-count').textContent = n ? n+' sélectionné'+(n>1?'s':'') : '';
  }
  function toggleAll(state) {
    const boxes = document.querySelectorAll('.rack-chk');
    const target = (state !== undefined) ? state : !(boxes.length && boxes[0].checked);
    boxes.forEach(c=>c.checked=target);
    if (document.getElementById('chk-all')) document.getElementById('chk-all').checked = target;
    updateCount();
  }
  function submitBulkDelete() {
    const checked = document.querySelectorAll('.rack-chk:checked');
    if (!checked.length) { alert('Sélectionnez au moins un rack.'); return; }
    if (!confirm('Supprimer les '+checked.length+' rack(s) sélectionné(s) ?')) return;
    const container = document.getElementById('bulk-ids-container');
    container.innerHTML = '';
    checked.forEach(c => {
      const inp = document.createElement('input');
      inp.type = 'hidden'; inp.name = 'rack_ids[]'; inp.value = c.value;
      container.appendChild(inp);
    });
    document.getElementById('form-bulk-del').submit();
  }
  function closeDlg(id) { document.getElementById(id).style.display = 'none'; }
  function openDlg(id)  { document.getElementById(id).style.display = 'flex'; }
  function calcKwE() {
    const kw = kwFromAmps(parseFloat(document.getElementById('edit-amps').value), document.getElementById('edit-phase').value);
    document.getElementById('edit-lbl-kw').textContent = kw ? '≈ '+kw+' kW' : 'ou 0';
  }
  function openEditRack(id, label, position, phase, amps, kw, statut) {
    document.getElementById('edit-rid').value    = id;
    document.getElementById('edit-label').value  = label;
    document.getElementById('edit-pos').value    = position;
    document.getElementById('edit-phase').value  = phase;
    document.getElementById('edit-amps').value   = amps !== '' ? amps : '';
    document.getElementById('edit-kw').value     = kw;
    document.getElementById('edit-statut').value = statut;
    calcKwE();
    openDlg('dlg-rack');
  }
  </script>

<?php // ═══════════════════════ JOURNAL D'AUDIT — les crimes restent, les coupables partent
elseif ($action === 'logs'):
  $filter_cage   = (int)($_GET['cage_id'] ?? 0);
  $filter_action = trim($_GET['log_action'] ?? '');
  $where = 'WHERE 1=1';
  if ($filter_cage)   $where .= " AND l.cage_id=$filter_cage";
  if ($filter_action) { $fa = $pdo->quote($filter_action); $where .= " AND l.action=$fa"; }
  $logs = $pdo->query("SELECT l.*, c.nom AS cage_nom, s.nom AS site_nom
                       FROM logs l
                       LEFT JOIN cages c ON c.id=l.cage_id
                       LEFT JOIN sites s ON s.id=c.site_id
                       $where ORDER BY l.id DESC LIMIT 500")->fetchAll();
  $cages_list = $pdo->query("SELECT c.id, s.nom AS snom, c.nom FROM cages c JOIN sites s ON s.id=c.site_id ORDER BY snom,c.nom")->fetchAll();
?>
<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
  <h2 style="margin:0">Journal d'audit (<?=count($logs)?>)</h2>
  <form class="form-row" method="get">
    <input type="hidden" name="action" value="logs">
    <label class="fl">Cage
      <select name="cage_id" style="width:160px" onchange="this.form.submit()">
        <option value="0">— toutes —</option>
        <?php foreach ($cages_list as $cl): ?>
          <option value="<?=$cl['id']?>" <?=$filter_cage==$cl['id']?'selected':''?>><?=h($cl['snom'].' / '.$cl['nom'])?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="fl">Action
      <select name="log_action" style="width:130px" onchange="this.form.submit()">
        <option value="">— toutes —</option>
        <option value="Ajout"        <?=$filter_action==='Ajout'?'selected':''?>>Ajout</option>
        <option value="Modification" <?=$filter_action==='Modification'?'selected':''?>>Modification</option>
        <option value="Suppression"  <?=$filter_action==='Suppression'?'selected':''?>>Suppression</option>
      </select>
    </label>
  </form>
</div>

<table>
  <tr><th>Date / heure</th><th>Action</th><th>Entité</th><th>Description</th><th>Cage</th><th></th></tr>
  <?php foreach ($logs as $l): ?>
  <tr>
    <td style="white-space:nowrap;color:#6b7280;font-size:12px"><?=h(str_replace('T',' ', $l['created_at']))?></td>
    <td><span style="display:inline-block;padding:2px 9px;border-radius:10px;font-size:11px;font-weight:700;<?=log_badge($l['action'])?>"><?=h($l['action'])?></span></td>
    <td style="white-space:nowrap;font-size:12px;color:#374151"><?=h($l['entite'])?></td>
    <td style="color:#374151;max-width:420px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?=h($l['description'])?>"><?=h($l['description'])?></td>
    <td style="white-space:nowrap;font-size:12px"><?=$l['cage_nom']?'<a href="?action=cage&id='.h($l['cage_id']).'" style="color:#2563eb;text-decoration:none">'.h($l['site_nom'].' / '.$l['cage_nom']).'</a>':'<span style="color:#9ca3af">—</span>'?></td>
    <td>
      <form method="post" style="display:inline" onsubmit="return confirm('Supprimer cette entrée du journal ?')">
        <input type="hidden" name="action"  value="delete_log">
        <input type="hidden" name="log_id"  value="<?=$l['id']?>">
        <button class="danger sm">✕</button>
      </form>
    </td>
  </tr>
  <?php endforeach;
  if (!$logs): ?><tr><td colspan="6" style="color:#9ca3af;text-align:center;padding:20px">Aucune entrée dans le journal.</td></tr><?php endif; ?>
</table>

<?php // ═══════════════════════ À PROPOS — la page que personne ne lit
elseif ($action === 'about'): ?>
<h2>À propos</h2>
<div class="box" style="max-width:640px">
  <p><strong>SCP — Simple Capacity Planning</strong> est un outil de suivi de capacité pour datacenters.</p>
  <p><strong>Indicateurs par cage :</strong></p>
  <ul style="line-height:2">
    <li><b>Occupation</b> : racks actifs / positions totales</li>
    <li><b>Tapoff</b> : power installé / power contractualisé</li>
    <li><b>Max vs installé</b> : Σ max racks / power installé — risque de trip</li>
    <li><b>Max vs contracted</b> : oversubscription théorique</li>
    <li><b>Réel vs contracted</b> : dernier pic mesuré / power contractualisé</li>
    <li><b>Foisonnement</b> : pic réel mesuré / Σ max racks — typiquement 0,5–0,75. Indique quelle fraction de la puissance théorique est réellement consommée au pic.</li>
  </ul>
  <p>Code couleur : <span class="pill vert">vert &lt; 75 %</span> <span class="pill orange">orange 75–90 %</span> <span class="pill rouge">rouge ≥ 90 %</span></p>
  <p class="hint">Tapoff 3ph 400V cos φ 0,9 : P(kW) = √3 × 0,4 × I × 0,9<br>
     Tapoff 1ph 230V cos φ 0,9 : P(kW) = 0,23 × I × 0,9</p>
</div>

<?php // ═══════════════════════ DASHBOARD — vue d'ensemble des problèmes à ignorer
else:
  $sites = $pdo->query("SELECT id, nom, localisation, pays FROM sites ORDER BY pays, nom")->fetchAll();
  $cages = $pdo->query("SELECT c.*, s.nom AS site_nom, s.pays AS site_pays FROM cages c JOIN sites s ON s.id=c.site_id ORDER BY s.pays, s.nom, c.nom")->fetchAll();
  $totC=$totI=$totMax=0; $totPos=$totOcc=0;
  foreach ($cages as $c) { $k=cage_kpi($pdo,$c); $totC+=$c['power_contracted_kw']; $totI+=$k['installed_kw']; $totMax+=$k['sum_max']; $totPos+=$c['positions_total']; $totOcc+=$k['occ_count']; }
?>
  <div class="cards">
    <div class="card"><div class="lbl">Sites</div><div class="val"><?=count($sites)?></div></div>
    <div class="card"><div class="lbl">Cages / Salles</div><div class="val"><?=count($cages)?></div></div>
    <div class="card"><div class="lbl">Positions occupées</div><div class="val"><?=$totOcc?>/<?=$totPos?></div></div>
    <div class="card"><div class="lbl">Total contracted</div><div class="val"><?=number_format($totC,0)?> kW</div></div>
    <div class="card"><div class="lbl">Total installed</div><div class="val"><?=number_format($totI,0)?> kW</div></div>
    <div class="card"><div class="lbl">Σ max racks</div><div class="val"><?=number_format($totMax,0)?> kW</div></div>
  </div>

  <h2>Vue par cage</h2>
  <p class="hint" style="margin-bottom:10px">Cliquer sur une cage pour le détail et la gestion des racks.
     Code : <span class="pill vert">vert &lt;75%</span> <span class="pill orange">orange 75–90%</span> <span class="pill rouge">rouge ≥90%</span></p>
  <table>
    <tr>
      <th>Pays</th><th>Site</th><th>Cage</th><th>Réseaux</th>
      <th class="num">Occupation</th>
      <th class="num">Tapoff</th>
      <th class="num">Max/inst</th>
      <th class="num">Max/cont</th>
      <th class="num">Réel/cont</th>
      <th class="num">Foisonnement</th>
    </tr>
    <?php foreach ($cages as $c): $k=cage_kpi($pdo,$c); $tags=cage_networks($pdo,(int)$c['id']); ?>
    <tr>
      <td><?=h($c['site_pays']??'—')?></td>
      <td><?=h($c['site_nom'])?></td>
      <td><a class="cage-link" href="?action=cage&id=<?=$c['id']?>"><?=h($c['nom'])?></a></td>
      <td><?=render_tags($tags,true)?></td>
      <td class="num"><span class="pill <?=cls($k['occ_ratio'])?>"><?=pct($k['occ_ratio'])?></span></td>
      <td class="num"><span class="pill <?=cls($k['tapoff_ratio'])?>"><?=pct($k['tapoff_ratio'])?></span></td>
      <td class="num"><span class="pill <?=cls($k['max_vs_installed'])?>"><?=pct($k['max_vs_installed'])?></span></td>
      <td class="num"><span class="pill <?=cls($k['max_vs_contract'])?>"><?=pct($k['max_vs_contract'])?></span></td>
      <td class="num"><span class="pill <?=cls($k['real_vs_contract'])?>"><?=pct($k['real_vs_contract'])?></span></td>
      <td class="num"><?=$k['diversity']!==null?number_format($k['diversity'],2):'—'?></td>
    </tr>
    <?php endforeach; ?>
  </table>

  <!-- Modal site. Même combat que le rack, même résignation. -->
  <div id="dlg-site" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:999;align-items:center;justify-content:center" onclick="if(event.target===this)closeDlg('dlg-site')">
    <div style="background:#fff;border:1px solid var(--line);border-radius:8px;padding:24px;min-width:420px;max-width:96vw;box-shadow:0 8px 32px #0003">
      <h3 style="margin:0 0 14px">Modifier le site</h3>
      <form method="post">
        <input type="hidden" name="action"  value="edit_site">
        <input type="hidden" name="site_id" id="es-id">
        <div class="form-row" style="flex-wrap:wrap;margin-bottom:14px">
          <label class="fl">Nom <input name="nom" id="es-nom" required style="width:140px"></label>
          <label class="fl">Pays <input name="pays" id="es-pays" style="width:120px"></label>
          <label class="fl">Localisation <input name="localisation" id="es-loc" style="width:200px"></label>
        </div>
        <div style="display:flex;gap:8px">
          <button>Enregistrer</button>
          <button type="button" class="ghost" onclick="closeDlg('dlg-site')">Annuler</button>
        </div>
      </form>
    </div>
  </div>

  <h2 style="margin-top:28px">Sites</h2>
  <table style="margin-bottom:10px">
    <tr><th>Nom</th><th>Pays</th><th>Localisation</th><th class="num">Cages</th><th></th></tr>
    <?php foreach ($sites as $s):
      $nb_cages_s = (int)$pdo->query("SELECT COUNT(*) FROM cages WHERE site_id={$s['id']}")->fetchColumn();
    ?>
    <tr>
      <td style="font-weight:600"><?=h($s['nom'])?></td>
      <td><?=h($s['pays']??'')?:('<span style="color:#9ca3af">—</span>')?></td>
      <td style="color:#6b7280"><?=h($s['localisation']??'')?:('<span style="color:#9ca3af">—</span>')?></td>
      <td class="num"><?=$nb_cages_s?></td>
      <td style="white-space:nowrap">
        <button type="button" class="ghost sm"
                onclick="openEditSite(<?=$s['id']?>,<?=h(json_encode($s['nom']))?>,<?=h(json_encode($s['pays']??''))?>,<?=h(json_encode($s['localisation']??''))?>)">
          Éditer
        </button>
        <form method="post" style="display:inline;margin-left:4px"
              onsubmit="return confirm('Supprimer le site « <?=h($s['nom']) ?> » et toutes ses cages ?')">
          <input type="hidden" name="action"  value="delete_site">
          <input type="hidden" name="site_id" value="<?=$s['id']?>">
          <button class="danger sm">✕</button>
        </form>
      </td>
    </tr>
    <?php endforeach;
    if (!$sites): ?><tr><td colspan="5" style="color:#9ca3af;text-align:center;padding:14px">Aucun site.</td></tr><?php endif; ?>
  </table>
  <script>
  function closeDlg(id) { document.getElementById(id).style.display = 'none'; }
  function openDlg(id)  { document.getElementById(id).style.display = 'flex'; }
  function openEditSite(id, nom, pays, loc) {
    document.getElementById('es-id').value  = id;
    document.getElementById('es-nom').value = nom;
    document.getElementById('es-pays').value= pays;
    document.getElementById('es-loc').value = loc;
    openDlg('dlg-site');
  }
  </script>

  <div class="sep">
    <details>
      <summary>+ Ajouter un site</summary>
      <form method="post" class="box" style="margin-top:10px">
        <input type="hidden" name="action" value="add_site">
        <div class="form-row">
          <label class="fl">Nom <input name="nom" required placeholder="PAR-02"></label>
          <label class="fl">Pays <input name="pays" placeholder="France" style="width:120px"></label>
          <label class="fl">Localisation <input name="localisation" placeholder="ex : Paris La Défense"></label>
          <button>Créer le site</button>
        </div>
      </form>
    </details>
  </div>

  <div class="sep">
    <details>
      <summary>+ Ajouter une cage / salle</summary>
      <form method="post" class="box" style="margin-top:10px">
        <input type="hidden" name="action" value="add_cage">
        <div class="form-row">
          <label class="fl">Site
            <select name="site_id" required>
              <?php foreach ($sites as $s): ?>
                <option value="<?=$s['id']?>"><?=h(($s['pays']?$s['pays'].' · ':''). $s['nom'])?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="fl">Nom <input name="nom" required placeholder="Cage C1"></label>
          <label class="fl">Positions <input type="number" name="positions_total" required min="0" style="width:80px"></label>
          <label class="fl">Contracted kW <input type="number" step="0.1" name="power_contracted_kw" required style="width:100px"></label>
          <label class="fl">Installed kW  <input type="number" step="0.1" name="power_installed_kw"  required style="width:100px"></label>
          <label class="fl">Note <input name="note"></label>
          <button>Créer</button>
        </div>
      </form>
    </details>
  </div>

<?php endif; ?>
</main>

<footer style="margin-top:40px;border-top:1px solid var(--line);padding:12px 24px;display:flex;justify-content:space-between;align-items:center;font-size:11px;color:#9ca3af;background:var(--card)">
  <span>SCP — Simple Capacity Planning</span>
  <span>Rendu en <?=number_format((microtime(true)-$page_start)*1000,1)?> ms · <?=date('d/m/Y H:i:s')?></span>
</footer>
</body></html>
