<?php
/**
 * Statistiques de fréquentation du site public (jaozaka.com).
 * Données collectées par collect.php : anonymes, sans cookie.
 */

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$user = require_login();
if (!sees_all($user)) {
    http_response_code(403);
    exit('Accès réservé à la direction et aux administrateurs.');
}

$periodes = [7 => '7 derniers jours', 30 => '30 derniers jours', 90 => '3 derniers mois', 365 => '12 derniers mois'];
$jours = (int)($_GET['d'] ?? 30);
if (!isset($periodes[$jours])) { $jours = 30; }

$tz = new DateTimeZone('Europe/Paris');
$today = new DateTimeImmutable('today', $tz);
$debut = $today->modify('-' . ($jours - 1) . ' days')->format('Y-m-d');

$q = function (string $sql, array $params = []): array {
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
};

// Par jour : pages vues et visiteurs (l'identifiant change chaque jour : un visiteur par jour)
$parJour = [];
foreach ($q("SELECT jour, COUNT(*) AS vues, COUNT(DISTINCT visiteur) AS visiteurs
             FROM visites WHERE type = 'page' AND jour >= ? GROUP BY jour", [$debut]) as $r) {
    $parJour[substr((string)$r['jour'], 0, 10)] = ['vues' => (int)$r['vues'], 'visiteurs' => (int)$r['visiteurs']];
}
$totalVues = array_sum(array_column($parJour, 'vues'));
$totalVisites = array_sum(array_column($parJour, 'visiteurs'));

$evenements = array_column($q("SELECT type, COUNT(*) AS n FROM visites WHERE type <> 'page' AND jour >= ? GROUP BY type", [$debut]), 'n', 'type');

$top = fn(string $col, string $where = '') => $q(
    "SELECT $col AS libelle, COUNT(*) AS n FROM visites WHERE type = 'page' AND jour >= ? $where
     GROUP BY $col ORDER BY n DESC LIMIT 10", [$debut]);
$pages     = $top('page');
$sources   = $top('source');
$referents = $top('referent', "AND referent <> ''");
$appareils = $top('appareil');

$dernieres = $q("SELECT ts, page, source, referent, appareil FROM visites WHERE type = 'page' ORDER BY id DESC LIMIT 15");

$nomsPages = [
    '/' => 'Accueil', '/competences.html' => 'Mes compétences', '/experiences.html' => 'Mes expériences', '/contact.html' => 'Contact',
];
$nomPage = fn(string $p): string => $nomsPages[$p] ?? $p;

// Série quotidienne (ou hebdomadaire au-delà de 3 mois) pour le graphique
$serie = [];
for ($d = new DateTimeImmutable($debut, $tz); $d <= $today; $d = $d->modify('+1 day')) {
    $k = $jours > 90 ? $d->modify('monday this week')->format('Y-m-d') : $d->format('Y-m-d');
    $serie[$k] = ($serie[$k] ?? 0) + ($parJour[$d->format('Y-m-d')]['vues'] ?? 0);
}
$max = max(1, ...array_values($serie));

$utc = new DateTimeZone('UTC');
$heure = fn(string $ts): string => (new DateTimeImmutable($ts, $utc))->setTimezone($tz)->format('d/m H:i');

$liste = function (array $rows, callable $label, int $total): string {
    if (!$rows) { return '<p class="muted">Aucune donnée sur la période.</p>'; }
    $html = '<ul class="stat-list">';
    foreach ($rows as $r) {
        $pct = $total > 0 ? round(100 * (int)$r['n'] / $total) : 0;
        $html .= '<li><span class="stat-label">' . e($label((string)$r['libelle'])) . '</span>'
               . '<span class="stat-bar"><span style="width:' . $pct . '%"></span></span>'
               . '<span class="stat-n">' . (int)$r['n'] . '</span></li>';
    }
    return $html . '</ul>';
};

page_header('Statistiques du site', 'statistiques', $user);
?>
      <style>
        .stat-chart { display: flex; align-items: flex-end; gap: 2px; height: 160px; padding-top: 8px; }
        .stat-chart span { flex: 1; background: var(--signal); border-radius: 2px 2px 0 0; min-height: 1px; opacity: .85; }
        .stat-chart span:hover { opacity: 1; }
        .stat-axis { display: flex; justify-content: space-between; color: var(--steel); font-size: .8rem; margin-top: 6px; }
        .stat-list { list-style: none; margin: 0; padding: 0; }
        .stat-list li { display: grid; grid-template-columns: minmax(0, 1fr) 30% 3em; gap: 12px; align-items: center; padding: 7px 0; border-bottom: 1px solid var(--rule); }
        .stat-list li:last-child { border-bottom: 0; }
        .stat-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .stat-bar { height: 8px; background: #eef2f6; border-radius: 4px; overflow: hidden; }
        .stat-bar span { display: block; height: 100%; background: var(--ink, #0f2438); }
        .stat-n { text-align: right; font-weight: 700; font-variant-numeric: tabular-nums; }
        @media (max-width: 900px) { .kpis.stats { grid-template-columns: repeat(2, 1fr); } }
      </style>

      <form method="get" class="filters" style="margin-bottom:16px">
        <label><span class="sr-only">Période</span>
          <select name="d" onchange="this.form.submit()"><?= options($periodes, (string)$jours, true) ?></select>
        </label>
        <noscript><button class="btn btn-ghost" type="submit">Afficher</button></noscript>
      </form>

      <div class="kpis stats">
        <div class="kpi card"><span class="n"><?= $totalVisites ?></span><span class="l">Visites</span></div>
        <div class="kpi card"><span class="n"><?= $totalVues ?></span><span class="l">Pages vues</span></div>
        <div class="kpi card"><span class="n"><?= (int)($evenements['cv'] ?? 0) ?></span><span class="l">CV téléchargés</span></div>
        <div class="kpi card"><span class="n"><?= (int)($evenements['contact'] ?? 0) ?></span><span class="l">Messages envoyés</span></div>
      </div>

      <section class="card">
        <h2>Pages vues <?= $jours > 90 ? 'par semaine' : 'par jour' ?></h2>
        <div class="stat-chart" role="img" aria-label="<?= e($totalVues . ' pages vues sur la période') ?>">
          <?php foreach ($serie as $k => $n): ?>
            <span style="height:<?= round(100 * $n / $max, 1) ?>%" title="<?= e(date_fr($k) . ' : ' . $n . ' page' . ($n > 1 ? 's' : '') . ' vue' . ($n > 1 ? 's' : '')) ?>"></span>
          <?php endforeach; ?>
        </div>
        <div class="stat-axis"><span><?= date_fr(array_key_first($serie)) ?></span><span><?= date_fr($today->format('Y-m-d')) ?></span></div>
      </section>

      <div class="grid-2">
        <section class="card"><h2>Pages les plus consultées</h2><?= $liste($pages, $nomPage, $totalVues) ?></section>
        <section class="card"><h2>Provenance</h2><?= $liste($sources, fn($s) => $s, $totalVues) ?></section>
      </div>
      <div class="grid-2" style="margin-top:20px">
        <section class="card"><h2>Sites d'origine</h2><?= $liste($referents, fn($s) => $s, $totalVues) ?></section>
        <section class="card"><h2>Appareils</h2><?= $liste($appareils, fn($s) => $s, $totalVues) ?>
          <p class="muted" style="margin-top:12px">Clics vers LinkedIn : <strong><?= (int)($evenements['linkedin'] ?? 0) ?></strong></p>
        </section>
      </div>

      <section class="card table-wrap" style="margin-top:20px">
        <h2 style="padding:20px 20px 0">Dernières visites</h2>
        <?php if (!$dernieres): ?>
          <p class="muted" style="padding:0 20px 20px">Aucune visite enregistrée pour l'instant.</p>
        <?php else: ?>
          <table>
            <thead><tr><th>Date</th><th>Page</th><th>Provenance</th><th>Appareil</th></tr></thead>
            <tbody>
              <?php foreach ($dernieres as $v): ?>
                <tr>
                  <td><?= e($heure((string)$v['ts'])) ?></td>
                  <td><?= e($nomPage((string)$v['page'])) ?></td>
                  <td><?= e((string)$v['source']) ?><?php if ($v['referent'] !== ''): ?><div class="sub"><?= e((string)$v['referent']) ?></div><?php endif; ?></td>
                  <td><?= e((string)$v['appareil']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </section>

      <section class="card">
        <h2>Pour aller plus loin</h2>
        <p class="muted">Mesure anonyme et sans cookie : pas d'adresse IP enregistrée, données conservées 13 mois, robots et visites de l'administrateur connecté exclus.
          Une visite correspond à un visiteur distinct sur une journée.</p>
        <ul>
          <li><a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a> : les recherches Google qui affichent le site (mots-clés, positions, clics).</li>
          <li><a href="https://hpanel.hostinger.com/" target="_blank" rel="noopener">hPanel Hostinger › Analyses</a> : trafic brut du serveur.</li>
        </ul>
      </section>
<?php
page_footer($user);
