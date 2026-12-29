<?php
/**
 * Import de l'organigramme depuis un fichier Excel (.xlsx).
 *
 * Format attendu (une ligne d'en-tête, ordre des colonnes libre) :
 *   Type de ligne | Nom | Fonction | Direction | Département | Service / pôle / équipe |
 *   Rattachement / précision | Type de lien | Page PDF | Statut / information manquante
 *
 * Règles :
 * - Les lignes « PERSONNE » créent ou mettent à jour une personne ; les doublons (même personne
 *   sur plusieurs pages, orthographe légèrement différente) sont fusionnés.
 * - « Rattachement / précision » désigne le responsable : un nom, « Direction … — Prénom NOM »,
 *   ou « A ou B — à confirmer » (le premier nom reconnu est retenu). « Sommet » ou « Racine » = sommet.
 * - Chaque personne qui encadre quelqu'un devient responsable d'une entité : sa direction,
 *   son département, son pôle, son service, ou à défaut « Équipe Prénom NOM ».
 * - Le sommet de l'organigramme devient la racine de l'intranet.
 * - Une personne « Adjoint(e) » sans collaborateur devient adjointe de l'entité de son responsable.
 * - Les lignes « STRUCTURE » créent des entités (même sans membre) sous l'entité indiquée.
 *
 * Mise à jour : ré-importer le fichier modifié. Les personnes absentes du nouveau fichier sont
 * désactivées (pas supprimées) ; les entités issues de l'import qui disparaissent sont supprimées
 * si aucun projet ne les utilise. Les e-mails, rôles, accès et TJM saisis dans l'intranet sont conservés.
 */

declare(strict_types=1);

const ORGA_FICHIER = __DIR__ . '/../data/organigramme.xlsx';
const ORGA_ATTENTE = __DIR__ . '/../data/organigramme-en-attente.xlsx';

// ---------------------------------------------------------------- Lecture .xlsx

/** Lit la première feuille d'un .xlsx : tableau de lignes (valeurs texte), sans dépendance externe. */
function xlsx_rows(string $path): array {
    if (!class_exists('ZipArchive')) { throw new RuntimeException("L'extension PHP zip est nécessaire pour lire un fichier Excel."); }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) { throw new RuntimeException("Le fichier n'est pas un classeur Excel (.xlsx) valide."); }

    $shared = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml);
        foreach ($sx->si as $si) {
            if (isset($si->t)) { $shared[] = (string)$si->t; continue; }
            $txt = '';
            foreach ($si->r as $r) { $txt .= (string)$r->t; }
            $shared[] = $txt;
        }
    }

    // Première feuille déclarée dans le classeur
    $sheet = 'xl/worksheets/sheet1.xml';
    $wb = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb !== false && $rels !== false) {
        $wbx = simplexml_load_string($wb);
        $first = $wbx->sheets->sheet[0] ?? null;
        if ($first) {
            $rid = (string)$first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach (simplexml_load_string($rels)->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $target = ltrim((string)$rel['Target'], '/');
                    $sheet = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                }
            }
        }
    }
    $xml = $zip->getFromName($sheet);
    $zip->close();
    if ($xml === false) { throw new RuntimeException('Feuille introuvable dans le classeur.'); }

    $sx = simplexml_load_string($xml);
    $rows = [];
    foreach ($sx->sheetData->row as $row) {
        $vals = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $col = 0;
            for ($i = 0; $i < strlen($ref) && ctype_alpha($ref[$i]); $i++) { $col = $col * 26 + (ord(strtoupper($ref[$i])) - 64); }
            $t = (string)$c['t'];
            if ($t === 's') { $v = $shared[(int)$c->v] ?? ''; }
            elseif ($t === 'inlineStr') { $v = (string)($c->is->t ?? ''); }
            else { $v = (string)$c->v; }
            $vals[$col - 1] = trim($v);
        }
        if (!$vals) { continue; }
        $line = [];
        for ($i = 0, $n = max(array_keys($vals)); $i <= $n; $i++) { $line[] = $vals[$i] ?? ''; }
        $rows[] = $line;
    }
    return $rows;
}

// ---------------------------------------------------------------- Outils texte

function orga_ascii(string $s): string {
    $s = str_replace(['’', '‘'], "'", $s);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return strtolower($t !== false ? $t : $s);
}

/** Clé de comparaison d'un nom : minuscules, sans accents ni ponctuation. */
function orga_key(string $s): string {
    return preg_replace('/[^a-z]/', '', orga_ascii($s));
}

/** Nettoie un nom lu sur un schéma : « MADELPU(E)CH » → « MADELPUECH », « GRID[I ?] » → « GRIDI ». */
function orga_clean_name(string $s): string {
    $s = preg_replace_callback('/[\(\[]([^\)\]]*)[\)\]]/u', fn($m) => preg_replace('/[\s\?]+/u', '', $m[1]), $s);
    return trim(preg_replace('/\s+/u', ' ', str_replace('?', '', $s)));
}

/** Sépare prénom et nom : le nom de famille est la suite de mots en majuscules en fin de chaîne. */
function orga_split_name(string $full): array {
    $words = preg_split('/\s+/u', trim($full));
    $nom = [];
    while (count($words) > 1) {
        $w = end($words);
        $letters = preg_replace('/[^\p{L}]/u', '', $w);
        if ($letters !== '' && mb_strtoupper($letters) === $letters) { array_unshift($nom, array_pop($words)); } else { break; }
    }
    if (!$nom) { $nom = [array_pop($words)]; }
    return [implode(' ', $words), implode(' ', $nom)];
}

function orga_blank(string $v): bool {
    $k = orga_ascii(trim($v));
    return $k === '' || in_array($k, ['non indique', 'a confirmer', 'non applicable', '-', '--'], true) || $k === "\u{2014}" || trim($v) === '—';
}

/** Nom d'entité sans son préfixe (Direction, Département, Pôle…), pour comparer. */
function orga_core(string $s): string {
    return orga_key(preg_replace('/^(direction|departement|pole|service|equipe)\s+(de la |des |du |de l\'|d\'|de )?/i', '', orga_ascii($s)));
}

// ---------------------------------------------------------------- Interprétation du fichier

/**
 * Transforme les lignes Excel en plan d'import : personnes, entités, avertissements.
 * Ne touche pas à la base.
 */
function orga_plan(array $rows): array {
    $warn = [];
    if (!$rows) { throw new RuntimeException('Le fichier est vide.'); }

    // En-têtes
    $want = [
        'type' => 'typedeligne', 'nom' => 'nom', 'fonction' => 'fonction', 'direction' => 'direction',
        'departement' => 'departement', 'service' => 'servicepoleequipe', 'rattachement' => 'rattachementprecision',
        'lien' => 'typedelien', 'statut' => 'statutinformationmanquante',
    ];
    $head = array_map('orga_key', $rows[0]);
    $col = [];
    foreach ($want as $k => $label) {
        $i = array_search($label, $head, true);
        if ($i === false) { $i = array_search(true, array_map(fn($h) => $h !== '' && str_starts_with($h, $label), $head), true); }
        $col[$k] = $i === false ? null : $i;
    }
    foreach (['type', 'nom', 'fonction', 'rattachement'] as $k) {
        if ($col[$k] === null) { throw new RuntimeException("Colonne obligatoire introuvable : « " . ['type' => 'Type de ligne', 'nom' => 'Nom', 'fonction' => 'Fonction', 'rattachement' => 'Rattachement / précision'][$k] . " »."); }
    }
    $get = fn(array $r, string $k) => $col[$k] === null ? '' : trim((string)($r[$col[$k]] ?? ''));

    // 1. Personnes (fusion des doublons)
    $persons = [];   // key => person
    $alias = [];     // orga_key(nom complet tel qu'écrit) => key
    $structures = [];
    $findFuzzy = function (string $prenom, string $nom) use (&$persons): ?string {
        $kp = orga_key($prenom); $kn = orga_key($nom);
        foreach ($persons as $k => $p) {
            if (orga_key($p['prenom']) === $kp && strlen($kn) >= 6 && levenshtein(orga_key($p['nom']), $kn) <= 2) { return $k; }
        }
        return null;
    };

    foreach (array_slice($rows, 1) as $n => $r) {
        $ligne = $n + 2;
        $type = orga_key($get($r, 'type'));
        if ($type === 'structure') {
            $structures[] = ['ligne' => $ligne, 'nom' => $get($r, 'departement') ?: $get($r, 'fonction'), 'parent' => $get($r, 'rattachement')];
            continue;
        }
        if ($type !== 'personne') { continue; }
        $brut = $get($r, 'nom');
        if (orga_blank($brut)) { continue; }
        $propre = orga_clean_name($brut);
        if ($propre !== $brut) { $warn[] = "Ligne $ligne : nom « $brut » lu comme « $propre » (à vérifier)."; }
        [$prenom, $nom] = orga_split_name($propre);
        $key = orga_key($prenom . ' ' . $nom);
        if (!isset($persons[$key])) {
            $fz = $findFuzzy($prenom, $nom);
            if ($fz !== null) {
                $warn[] = "Ligne $ligne : « $propre » considéré comme la même personne que « {$persons[$fz]['prenom']} {$persons[$fz]['nom']} » (orthographe différente).";
                $key = $fz;
            }
        }
        $row = [
            'ligne' => $ligne, 'fonction' => $get($r, 'fonction'), 'direction' => $get($r, 'direction'),
            'departement' => $get($r, 'departement'), 'service' => $get($r, 'service'),
            'rattachement' => $get($r, 'rattachement'), 'lien' => $get($r, 'lien'),
        ];
        if (!isset($persons[$key])) {
            $persons[$key] = ['key' => $key, 'prenom' => $prenom, 'nom' => $nom, 'rows' => []];
        }
        $persons[$key]['rows'][] = $row;
        $alias[orga_key($propre)] = $key;
        $alias[orga_key($brut)] = $key;
    }
    if (!$persons) { throw new RuntimeException('Aucune ligne « PERSONNE » trouvée dans le fichier.'); }

    // Valeurs retenues : la ligne la plus précise
    foreach ($persons as &$p) {
        $best = $p['rows'][0];
        foreach ($p['rows'] as $row) {
            $score = fn($x) => (orga_blank($x['departement']) ? 0 : 2) + (orga_blank($x['service']) ? 0 : 1);
            if ($score($row) > $score($best)) { $best = $row; }
        }
        $p['fonction'] = $best['fonction'];
        $p['direction'] = $best['direction'];
        $p['departement'] = orga_blank($best['departement']) ? '' : $best['departement'];
        $p['service'] = orga_blank($best['service']) ? '' : $best['service'];
        $p['ligne'] = $best['ligne'];
    }
    unset($p);

    // 2. Responsables
    $resolve = function (string $txt) use (&$alias, &$persons, $findFuzzy): ?string {
        foreach (preg_split('/\s+[—–-]\s+/u', $txt) as $part) {
            foreach (preg_split('/\s+ou\s+/iu', $part) as $cand) {
                $cand = orga_clean_name($cand);
                if ($cand === '') { continue; }
                if (isset($alias[orga_key($cand)])) { return $alias[orga_key($cand)]; }
                [$pr, $no] = orga_split_name($cand);
                if (isset($persons[orga_key($pr . ' ' . $no)])) { return orga_key($pr . ' ' . $no); }
                if (($fz = $findFuzzy($pr, $no)) !== null) { return $fz; }
            }
        }
        return null;
    };

    $rootKey = null;
    foreach ($persons as $k => $p) {
        foreach ($p['rows'] as $row) {
            if (orga_key($row['lien']) === 'racine' || str_contains(orga_ascii($row['rattachement']), 'sommet')) { $rootKey = $k; break 2; }
        }
    }
    foreach ($persons as $k => &$p) {
        $p['manager'] = null;
        if ($k === $rootKey) { continue; }
        foreach ($p['rows'] as $row) {
            $m = $resolve($row['rattachement']);
            if ($m !== null && $m !== $k) {
                $p['manager'] = $m;
                if (preg_match('/\s+ou\s+/iu', $row['rattachement'])) {
                    $warn[] = "Ligne {$row['ligne']} : rattachement « {$row['rattachement']} » ; retenu : {$persons[$m]['prenom']} {$persons[$m]['nom']} (à vérifier).";
                }
                break;
            }
        }
    }
    unset($p);
    if ($rootKey === null) {
        // Sommet = personne sans responsable qui encadre le plus de monde
        $count = array_count_values(array_filter(array_column($persons, 'manager')));
        arsort($count);
        $rootKey = (string)array_key_first($count);
        $warn[] = "Aucun « Sommet / Racine » indiqué : {$persons[$rootKey]['prenom']} {$persons[$rootKey]['nom']} est placé(e) au sommet.";
    }
    foreach ($persons as $k => &$p) {
        if ($k !== $rootKey && $p['manager'] === null) {
            $p['manager'] = $rootKey;
            $warn[] = "Ligne {$p['ligne']} : responsable « {$p['rows'][0]['rattachement']} » non reconnu ; {$p['prenom']} {$p['nom']} est rattaché(e) au sommet.";
        }
    }
    unset($p);
    // Boucles éventuelles
    foreach ($persons as $k => &$p) {
        $seen = [$k => true]; $m = $p['manager'];
        while ($m !== null && $m !== $rootKey) {
            if (isset($seen[$m])) { $p['manager'] = $rootKey; $warn[] = "Boucle de rattachement autour de {$p['prenom']} {$p['nom']} : rattaché(e) au sommet."; break; }
            $seen[$m] = true; $m = $persons[$m]['manager'];
        }
    }
    unset($p);

    $subs = [];
    foreach ($persons as $k => $p) { if ($p['manager'] !== null) { $subs[$p['manager']][] = $k; } }

    // 3. Entités : une par personne qui encadre (et la racine)
    $entities = [];
    $fonctionResp = [];
    foreach ($persons as $k => $p) {
        if (isset($subs[$k]) && preg_match('/^responsable\s+(?!adjoint|du\s|de\s|d\')(.+)$/i', orga_ascii($p['fonction']))) {
            $fonctionResp[$k] = trim(preg_replace('/^Responsable\s+/iu', '', $p['fonction']));
        }
    }
    $fonctionCount = array_count_values(array_map('orga_key', $fonctionResp));

    $entityName = function (string $k) use (&$persons, &$entities, $rootKey, $fonctionResp, $fonctionCount): array {
        $p = $persons[$k];
        if ($k === $rootKey) {
            $nom = !orga_blank($p['direction']) ? $p['direction'] : ($p['service'] ?: 'Organisation');
            return [$nom, 'departement'];
        }
        $parentName = $entities['p:' . $p['manager']]['nom'] ?? '';
        $dirige = (bool)preg_match('/^direct(eur|rice)\b/i', orga_ascii($p['fonction']));
        $respDep = (bool)preg_match('/^responsable\s+(du\s+)?departement/i', orga_ascii($p['fonction']));
        $respPole = (bool)preg_match('/^responsable\s+(du\s+)?pole/i', orga_ascii($p['fonction']));
        $cands = [];
        if ($respDep && $p['departement'] !== '') { $cands[] = $p['departement']; }
        if ($p['service'] !== '' && preg_match('/^(direction|pole)\b/i', orga_ascii($p['service']))) { $cands[] = $p['service']; }
        if ($respPole && $p['service'] !== '') { $cands[] = $p['service']; }
        if (($dirige || preg_match('/responsable/i', $p['fonction'])) && $p['service'] !== '') { $cands[] = $p['service']; }
        if (isset($fonctionResp[$k]) && $fonctionCount[orga_key($fonctionResp[$k])] === 1) { $cands[] = $fonctionResp[$k]; }
        foreach ($cands as $c) {
            if (orga_core($c) !== '' && orga_core($c) !== orga_core($parentName) && !in_array(orga_core($c), array_map(fn($e) => orga_core($e['nom']), $entities), true)) {
                $type = ($dirige || $respDep || preg_match('/^(direction|departement)\b/i', orga_ascii($c))) ? 'departement' : 'service';
                return [$c, $type];
            }
        }
        return ['Équipe ' . $p['prenom'] . ' ' . $p['nom'], 'service'];
    };

    // Parcours du sommet vers le bas, pour connaître le nom du parent
    $queue = [$rootKey];
    while ($queue) {
        $k = array_shift($queue);
        if ($k === $rootKey || isset($subs[$k])) {
            [$nom, $type] = $entityName($k);
            $entities['p:' . $k] = [
                'cle' => $k === $rootKey ? 'racine' : 'p:' . $k,
                'nom' => $nom, 'type' => $type,
                'parent' => $k === $rootKey ? null : 'p:' . $persons[$k]['manager'],
                'responsable' => $k, 'adjoint' => null,
            ];
        }
        foreach ($subs[$k] ?? [] as $s) { $queue[] = $s; }
    }
    $racine = $entities['p:' . $rootKey];
    unset($entities['p:' . $rootKey]);
    $entities = ['racine' => $racine] + $entities;
    $entOf = fn(string $k) => $k === $rootKey ? 'racine' : 'p:' . $k;
    foreach ($entities as $id => &$e) {
        if ($e['parent'] !== null) { $e['parent'] = $entOf(substr($e['parent'], 2)); }
    }
    unset($e);
    if (orga_ascii($entities['racine']['nom']) !== '') {
        $mots = array_filter(preg_split('/[\s\']+/', orga_ascii($entities['racine']['nom'])), fn($w) => strlen($w) > 3 || $w === 'si');
        $entities['racine']['code'] = strtoupper(implode('', array_map(fn($w) => $w[0], $mots)));
    }

    // 4. Rattachement de chaque personne
    foreach ($persons as $k => &$p) {
        $p['entite'] = ($k === $rootKey || isset($subs[$k])) ? $entOf($k) : $entOf($p['manager']);
        $p['profil'] = orga_profil($p['fonction']);
        // Adjoint(e) sans collaborateur : adjoint(e) de l'entité de son responsable
        if (!isset($subs[$k]) && $k !== $rootKey && preg_match('/adjoint/i', orga_ascii($p['fonction']))) {
            $eid = $entOf($p['manager']);
            if ($entities[$eid]['adjoint'] === null) { $entities[$eid]['adjoint'] = $k; }
        }
    }
    unset($p);

    // 5. Structures décrites sans personne
    foreach ($structures as $s) {
        if (orga_blank($s['nom'])) { continue; }
        if (in_array(orga_core($s['nom']), array_map(fn($e) => orga_core($e['nom']), $entities), true)) { continue; }
        $parent = 'racine';
        foreach ($entities as $id => $e) {
            if (orga_core($e['nom']) !== '' && str_contains(orga_key($s['parent']), orga_core($e['nom']))) { $parent = $id; }
        }
        $id = 's:' . orga_key($s['nom']);
        $entities[$id] = ['cle' => $id, 'nom' => $s['nom'], 'type' => preg_match('/^(direction|departement)/i', orga_ascii($s['nom'])) ? 'departement' : 'service',
                          'parent' => $parent, 'responsable' => null, 'adjoint' => null];
        $warn[] = "Ligne {$s['ligne']} : structure « {$s['nom']} » créée sans membre sous « {$entities[$parent]['nom']} ».";
    }

    return ['persons' => $persons, 'entities' => $entities, 'root' => $rootKey, 'warnings' => $warn];
}

/** Profil projet correspondant à une fonction : [catégorie, nom] ou null. */
function orga_profil(string $fonction): ?array {
    $f = orga_ascii($fonction);
    $rules = [
        ['/contract manager/', 'Finances & achats', 'Contract manager'],
        ['/inventaire/', 'Exploitation', "Gestionnaire d'inventaire"],
        ['/project management office|\bpmo\b/', 'Gouvernance', 'PMO'],
        ['/programme/', 'Gouvernance', 'Directeur de programme'],
        ['/^direct(eur|rice)|^responsable (du )?(departement|pole)|^responsable software/', 'Gouvernance', 'Sponsor'],
        ['/product owner/', 'Pilotage', 'Product Owner'],
        ['/chef(fe)? de projets?|project manager/', 'Pilotage', 'Chef de projet'],
        ['/pilote d.?applications?|pilote applicatif/', 'Exploitation', "Pilote d'applications"],
        ['/urbaniste/', 'Conception', 'Urbaniste SI'],
        ["/architecte d.?entreprise/", 'Conception', "Architecte d'entreprise"],
        ['/architecte (technique|infrastructure)/', 'Conception', 'Architecte technique'],
        ['/architecte/', 'Conception', 'Architecte solution'],
        ['/analyste.*cyber/', 'Sécurité & conformité', 'Analyste cybersécurité'],
        ['/cyber|securite des systemes/', 'Sécurité & conformité', 'Expert cybersécurité'],
        ['/data manager|gouvernance des donnees|data gouvernance|data governance/', 'Conception', 'Data manager'],
        ['/cloud/', 'Technique', 'Ingénieur cloud'],
        ['/data/', 'Technique', 'Ingénieur data'],
        ['/reseau/', 'Technique', 'Ingénieur réseau'],
        ['/administrateur systemes?/', 'Exploitation', 'Administrateur systèmes'],
        ['/ingenieure? systemes?/', 'Technique', 'Ingénieur système'],
        ['/poste de travail|o365|microsoft|workplace/', 'Technique', 'Ingénieur poste de travail'],
        ['/developp|programmeur|ihm/', 'Technique', 'Développeur'],
        ['/support/', 'Exploitation', 'Support N2'],
        ['/qualite|quality/', 'Qualité', 'Responsable qualité'],
        ['/conduite du changement|transformation digitale|digital transformation|experience collaborateur/', 'Métier', 'Responsable conduite du changement'],
        ['/communication/', 'Métier', 'Chargé de communication'],
    ];
    foreach ($rules as [$re, $cat, $nom]) {
        if (preg_match($re, $f)) { return [$cat, $nom]; }
    }
    return null;
}

// ---------------------------------------------------------------- Comparaison avec la base et application

/** Ce que l'import va changer, sans rien écrire. */
function orga_diff(array $plan): array {
    $pdo = db();
    $users = [];
    foreach ($pdo->query('SELECT id, prenom, nom, fonction, actif, import_cle FROM users')->fetchAll() as $u) {
        $users[$u['import_cle'] ?: ('nom:' . orga_key($u['prenom'] . ' ' . $u['nom']))] = $u;
        $users['nom:' . orga_key($u['prenom'] . ' ' . $u['nom'])] ??= $u;
    }
    $d = ['personnes_creees' => [], 'personnes_maj' => [], 'personnes_desactivees' => [], 'entites_creees' => [], 'entites_maj' => [], 'entites_supprimees' => [], 'profils_crees' => []];
    $vus = [];
    foreach ($plan['persons'] as $k => $p) {
        $u = $users['imp:' . $k] ?? $users['nom:' . $k] ?? null;
        if (!$u) { $d['personnes_creees'][] = $p['prenom'] . ' ' . $p['nom']; continue; }
        $vus[(int)$u['id']] = true;
        if ($u['fonction'] !== $p['fonction'] || (int)$u['actif'] !== 1 || $u['prenom'] !== $p['prenom'] || $u['nom'] !== $p['nom']) { $d['personnes_maj'][] = $p['prenom'] . ' ' . $p['nom']; }
    }
    foreach ($pdo->query("SELECT id, prenom, nom FROM users WHERE import_cle IS NOT NULL AND actif = 1")->fetchAll() as $u) {
        if (!isset($vus[(int)$u['id']])) { $d['personnes_desactivees'][] = $u['prenom'] . ' ' . $u['nom']; }
    }
    $ents = [];
    foreach ($pdo->query('SELECT id, nom, import_cle, is_root FROM entites')->fetchAll() as $e) {
        if ($e['import_cle']) { $ents[$e['import_cle']] = $e; }
        if ((int)$e['is_root'] === 1) { $ents['racine'] ??= $e; }
    }
    foreach ($plan['entities'] as $cle => $e) {
        if (!isset($ents[$cle])) { $d['entites_creees'][] = $e['nom']; }
        elseif ($ents[$cle]['nom'] !== $e['nom']) { $d['entites_maj'][] = $ents[$cle]['nom'] . ' → ' . $e['nom']; }
    }
    foreach ($ents as $cle => $e) {
        if ($cle !== 'racine' && !isset($plan['entities'][$cle])) { $d['entites_supprimees'][] = $e['nom']; }
    }
    $existants = array_map(fn($r) => orga_key($r), $pdo->query('SELECT nom FROM profils')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($plan['persons'] as $p) {
        if ($p['profil'] && !in_array(orga_key($p['profil'][1]), $existants, true)) { $d['profils_crees'][] = $p['profil'][0] . ' › ' . $p['profil'][1]; $existants[] = orga_key($p['profil'][1]); }
    }
    return $d;
}

/** Applique le plan dans une transaction. Retourne le nombre de personnes et d'entités importées. */
function orga_apply(array $plan): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Profils projet manquants
        $existants = array_map(fn($r) => orga_key($r), $pdo->query('SELECT nom FROM profils')->fetchAll(PDO::FETCH_COLUMN));
        $insProfil = $pdo->prepare('INSERT INTO profils (categorie, nom) VALUES (?, ?)');
        foreach ($plan['persons'] as $p) {
            if ($p['profil'] && !in_array(orga_key($p['profil'][1]), $existants, true)) {
                $insProfil->execute($p['profil']);
                $existants[] = orga_key($p['profil'][1]);
            }
        }

        // Personnes
        $byKey = []; $byName = [];
        foreach ($pdo->query('SELECT id, prenom, nom, import_cle FROM users')->fetchAll() as $u) {
            if ($u['import_cle']) { $byKey[$u['import_cle']] = (int)$u['id']; }
            $byName[orga_key($u['prenom'] . ' ' . $u['nom'])] ??= (int)$u['id'];
        }
        $uid = [];
        $upd = $pdo->prepare('UPDATE users SET prenom = ?, nom = ?, fonction = ?, actif = 1, import_cle = ? WHERE id = ?');
        $ins = $pdo->prepare("INSERT INTO users (prenom, nom, fonction, type, role, acces, actif, import_cle) VALUES (?, ?, ?, 'interne', 'contributeur', 0, 1, ?)");
        foreach ($plan['persons'] as $k => $p) {
            $cle = 'imp:' . $k;
            $id = $byKey[$cle] ?? $byName[$k] ?? null;
            if ($id) { $upd->execute([$p['prenom'], $p['nom'], mb_substr($p['fonction'], 0, 190), $cle, $id]); }
            else { $ins->execute([$p['prenom'], $p['nom'], mb_substr($p['fonction'], 0, 190), $cle]); $id = (int)$pdo->lastInsertId(); }
            $uid[$k] = $id;
        }
        $garder = array_values($uid);
        $st = $pdo->query("SELECT id FROM users WHERE import_cle IS NOT NULL AND actif = 1");
        $desact = $pdo->prepare('UPDATE users SET actif = 0 WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { if (!in_array((int)$id, $garder, true)) { $desact->execute([(int)$id]); } }

        // Entités (parents avant enfants : le plan est déjà dans cet ordre)
        $ents = [];
        foreach ($pdo->query('SELECT id, import_cle, is_root FROM entites')->fetchAll() as $e) {
            if ($e['import_cle']) { $ents[$e['import_cle']] = (int)$e['id']; }
            if ((int)$e['is_root'] === 1) { $ents['racine'] ??= (int)$e['id']; }
        }
        $eid = [];
        $updE = $pdo->prepare('UPDATE entites SET nom = ?, type = ?, parent_id = ?, responsable_id = ?, adjoint_id = COALESCE(?, adjoint_id), import_cle = ?, code = CASE WHEN ? <> \'\' THEN ? ELSE code END WHERE id = ?');
        $insE = $pdo->prepare('INSERT INTO entites (type, parent_id, nom, code, responsable_id, adjoint_id, is_root, import_cle) VALUES (?, ?, ?, ?, ?, ?, 0, ?)');
        foreach ($plan['entities'] as $cle => $e) {
            $parent = $e['parent'] === null ? null : ($eid[$e['parent']] ?? null);
            $resp = $e['responsable'] !== null ? $uid[$e['responsable']] : null;
            $adj = $e['adjoint'] !== null ? $uid[$e['adjoint']] : null;
            $code = $e['code'] ?? '';
            if (isset($ents[$cle])) {
                $updE->execute([mb_substr($e['nom'], 0, 190), $e['type'], $parent, $resp, $adj, $cle, $code, $code, $ents[$cle]]);
                $eid[$cle] = $ents[$cle];
            } else {
                $insE->execute([$e['type'], $parent ?? $ents['racine'], mb_substr($e['nom'], 0, 190), $code, $resp, $adj, $cle]);
                $eid[$cle] = (int)$pdo->lastInsertId();
            }
        }
        $pdo->prepare("UPDATE entites SET type = 'departement', parent_id = NULL WHERE id = ?")->execute([$eid['racine']]);

        // Entités importées qui ont disparu du fichier
        $utilise = $pdo->prepare('SELECT COUNT(*) FROM affectations WHERE entite_id = ?');
        foreach ($ents as $cle => $id) {
            if ($cle === 'racine' || isset($plan['entities'][$cle])) { continue; }
            $pdo->prepare('UPDATE entites SET parent_id = ? WHERE parent_id = ?')->execute([$eid['racine'], $id]);
            $pdo->prepare('UPDATE ressources SET entite_id = NULL WHERE entite_id = ?')->execute([$id]);
            $utilise->execute([$id]);
            if ((int)$utilise->fetchColumn() === 0) {
                $pdo->prepare('DELETE FROM entites WHERE id = ?')->execute([$id]);
            } else {
                $pdo->prepare("UPDATE entites SET parent_id = ?, import_cle = NULL, nom = " . sql_concat('nom', "'(hors organigramme)'") . " WHERE id = ?")->execute([$eid['racine'], $id]);
            }
        }

        // Rattachements : chaque personne importée appartient à une seule entité issue de l'import
        $importees = array_values($eid);
        $in = implode(',', array_fill(0, count($importees), '?'));
        $delR = $pdo->prepare("DELETE FROM rattachements WHERE user_id = ? AND entite_id IN ($in)");
        $hasPrincipal = $pdo->prepare('SELECT COUNT(*) FROM rattachements WHERE user_id = ? AND principal = 1');
        $insR = $pdo->prepare("INSERT INTO rattachements (user_id, entite_id, nature, principal) VALUES (?, ?, 'titulaire', ?)");
        foreach ($plan['persons'] as $k => $p) {
            $delR->execute(array_merge([$uid[$k]], $importees));
            $hasPrincipal->execute([$uid[$k]]);
            $insR->execute([$uid[$k], $eid[$p['entite']], (int)$hasPrincipal->fetchColumn() === 0 ? 1 : 0]);
        }

        $pdo->commit();
        return ['personnes' => count($uid), 'entites' => count($eid)];
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}
