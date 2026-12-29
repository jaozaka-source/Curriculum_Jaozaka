<?php
/**
 * Organigramme : arbre des départements et services, avec responsables, adjoints et membres.
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$user = require_login();

$all      = entites();
$children = entites_children();

// Membres de chaque entité (personnes actives)
$membres = [];
$rows = db()->query("SELECT r.entite_id, r.nature, r.date_fin, u.id, u.prenom, u.nom, u.fonction
                     FROM rattachements r JOIN users u ON u.id = r.user_id
                     WHERE u.actif = 1 ORDER BY u.nom" . sql_nocase() . ", u.prenom" . sql_nocase())->fetchAll();
foreach ($rows as $m) { $membres[(int)$m['entite_id']][] = $m; }

/** Effectif total (personnes distinctes) d'une entité et de ses descendantes. */
function effectif_total(int $id, array $membres): int {
    $ids = [];
    foreach (entite_descendants($id) as $eid) {
        foreach ($membres[$eid] ?? [] as $m) { $ids[(int)$m['id']] = true; }
    }
    return count($ids);
}

function render_node(int $id, array $all, array $children, array $membres, int $depth): void {
    $e = $all[$id];
    $kids = $children[$id] ?? [];
    $mem = $membres[$id] ?? [];
    $total = effectif_total($id, $membres);
    $resp = $e['resp_nom'] !== null ? full_name($e, 'resp_') : null;
    $adj  = $e['adj_nom'] !== null ? full_name($e, 'adj_') : null;
    ?>
    <li class="org-item">
      <details class="org-node org-<?= e($e['type']) ?><?= $e['is_root'] ? ' org-root' : '' ?>"<?= $depth < 2 ? ' open' : '' ?>>
        <summary>
          <span class="org-title">
            <span class="org-kind"><?= e(entite_type_label($e['type'])) ?><?= $e['code'] !== '' ? ' · ' . e($e['code']) : '' ?></span>
            <strong><?= e($e['nom']) ?></strong>
          </span>
          <span class="org-meta">
            <?php if ($resp): ?><span class="org-resp"><b>Resp.</b> <a href="personne.php?id=<?= (int)$e['responsable_id'] ?>"><?= e($resp) ?></a></span><?php endif; ?>
            <?php if ($adj): ?><span class="org-resp"><b>Adj.</b> <a href="personne.php?id=<?= (int)$e['adjoint_id'] ?>"><?= e($adj) ?></a></span><?php endif; ?>
            <span class="org-count" title="Effectif, sous-entités comprises"><?= $total ?> pers.</span>
          </span>
        </summary>
        <?php if ($mem): ?>
          <ul class="org-members">
            <?php foreach ($mem as $m): ?>
              <li>
                <a href="personne.php?id=<?= (int)$m['id'] ?>"><?= e(full_name($m)) ?></a>
                <?php if ($m['fonction'] !== ''): ?><span class="sub"><?= e($m['fonction']) ?></span><?php endif; ?>
                <?php if ($m['nature'] === 'interim'): ?><span class="badge badge-pause">Intérim<?= $m['date_fin'] ? ' → ' . date_fr($m['date_fin']) : '' ?></span><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($kids): ?>
          <ul class="org-children">
            <?php foreach ($kids as $k) { render_node($k, $all, $children, $membres, $depth + 1); } ?>
          </ul>
        <?php endif; ?>
      </details>
    </li>
    <?php
}

page_header('Organigramme', 'organigramme', $user);
?>
      <div class="toolbar">
        <p class="muted">Cliquez sur un département ou un service pour le déplier et voir ses membres.</p>
        <span class="actions">
          <button class="btn btn-ghost" type="button" data-org="open">Tout déplier</button>
          <button class="btn btn-ghost" type="button" data-org="close">Tout replier</button>
          <?php if (is_admin($user)): ?><a class="btn btn-primary" href="admin-organisation.php">Gérer l'organisation</a><?php endif; ?>
        </span>
      </div>

      <div class="card org-search">
        <label for="org-q" class="sr-only">Rechercher une personne</label>
        <input id="org-q" type="search" placeholder="Rechercher une personne par nom ou prénom…" autocomplete="off">
        <span class="org-search-count muted" aria-live="polite"></span>
        <ul class="org-results" hidden></ul>
      </div>

      <div class="card org-wrap">
        <ul class="org-tree">
          <?php render_node(entite_root_id(), $all, $children, $membres, 0); ?>
        </ul>
      </div>

      <script>
        (function () {
          var tree = document.querySelector('.org-tree');
          var nodes = Array.prototype.slice.call(tree.querySelectorAll('.org-node'));
          var initial = nodes.map(function (d) { return d.open; });
          var input = document.getElementById('org-q');
          var count = document.querySelector('.org-search-count');
          var results = document.querySelector('.org-results');
          var norm = function (s) { return s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+/g, ' ').trim(); };
          var people = Array.prototype.slice.call(tree.querySelectorAll('a[href^="personne.php"]'));

          // Ouvre toutes les entités qui mènent à ce lien (pas l'entité elle-même si la personne en est responsable)
          var reveal = function (a) {
            var d = a.closest('summary') ? a.closest('details').parentElement.closest('details') : a.closest('details');
            while (d) { d.open = true; d = d.parentElement.closest('details'); }
          };
          var focusOn = function (a) {
            reveal(a);
            a.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            a.classList.remove('org-pulse'); void a.offsetWidth; a.classList.add('org-pulse');
          };
          var entityPath = function (a) {
            var names = [], d = a.closest('summary') ? a.closest('details') : a.closest('details');
            while (d) { var t = d.querySelector(':scope > summary strong'); if (t) { names.unshift(t.textContent); } d = d.parentElement.closest('details'); }
            return names.slice(1).join(' › ') || names.join('');
          };

          var run = function () {
            var q = norm(input.value);
            people.forEach(function (a) { a.classList.remove('org-hit'); });
            results.innerHTML = '';
            if (q.length < 2) {
              nodes.forEach(function (d, i) { d.open = initial[i]; });
              results.hidden = true; count.textContent = '';
              return;
            }
            var words = q.split(' ');
            var hits = people.filter(function (a) {
              var name = norm(a.textContent);
              return words.every(function (w) { return name.indexOf(w) !== -1; });
            });
            if (!hits.length) {
              nodes.forEach(function (d, i) { d.open = initial[i]; });
              count.textContent = 'Aucune personne trouvée'; results.hidden = true;
              return;
            }
            nodes.forEach(function (d) { d.open = false; });
            var seen = {};
            hits.forEach(function (a) {
              a.classList.add('org-hit');
              reveal(a);
              var id = a.getAttribute('href');
              if (seen[id]) { return; }
              seen[id] = true;
              var li = document.createElement('li');
              var b = document.createElement('button');
              b.type = 'button';
              var strong = document.createElement('strong'); strong.textContent = a.textContent;
              var sub = document.createElement('span'); sub.className = 'muted'; sub.textContent = entityPath(a);
              b.appendChild(strong); b.appendChild(sub);
              b.addEventListener('click', function () { focusOn(a); });
              li.appendChild(b); results.appendChild(li);
            });
            var n = Object.keys(seen).length;
            count.textContent = n === 0 ? 'Aucune personne trouvée' : n + (n > 1 ? ' personnes trouvées' : ' personne trouvée');
            results.hidden = n === 0;
            if (hits[0]) { focusOn(hits[0]); }
          };
          var timer;
          input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 150); });
          input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { input.value = ''; run(); }
            if (e.key === 'Enter') { e.preventDefault(); var first = results.querySelector('button'); if (first) { first.click(); } }
          });
        })();

        document.querySelectorAll('[data-org]').forEach(function (b) {
          b.addEventListener('click', function () {
            var open = b.getAttribute('data-org') === 'open';
            document.querySelectorAll('.org-node').forEach(function (d) { d.open = open; });
          });
        });
      </script>
<?php
page_footer($user);
