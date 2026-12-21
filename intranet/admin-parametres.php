<?php
/**
 * Administration › Paramètres : TJM par défaut (interne et externe).
 * Ils s'appliquent aux personnes sans TJM propre et aux services « à nommer » (TJM interne).
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';

$user = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $st = db()->prepare(sql_upsert('parametres', ['cle', 'valeur'], ['cle']));
    foreach (['tjm_interne', 'tjm_externe'] as $cle) {
        $st->execute([$cle, (string)(post_decimal($cle, 2) ?? 0)]);
    }
    flash('Paramètres enregistrés.');
    redirect('admin-parametres.php');
}

page_header('Paramètres', 'admin-parametres', $user);
?>
      <form method="post" class="form card">
        <?= csrf_field() ?>
        <h2>TJM par défaut</h2>
        <p class="muted">Utilisés pour valoriser les affectations des personnes sans TJM propre.
          Le TJM interne s'applique aussi aux services affectés en « ressource à nommer ».</p>
        <div class="row">
          <label>TJM interne (€)
            <input name="tjm_interne" type="number" min="0" step="0.01" inputmode="decimal" value="<?= e(num_value((float)param('tjm_interne'))) ?>">
          </label>
          <label>TJM externe (€)
            <input name="tjm_externe" type="number" min="0" step="0.01" inputmode="decimal" value="<?= e(num_value((float)param('tjm_externe'))) ?>">
          </label>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Enregistrer</button></div>
      </form>

<?php
$info = db_config_info();
$cfg = db_config();
if (db_driver() === 'mysql') {
    $nbTables = (int)db()->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    $version = (string)db()->query('SELECT VERSION()')->fetchColumn();
}
?>
      <section class="card" id="base">
        <h2>Base de données</h2>
        <?php if (db_driver() === 'mysql'): ?>
          <p><strong>MySQL / MariaDB</strong> : base <code><?= e($cfg['DB_NAME']) ?></code> sur <code><?= e($cfg['DB_HOST'] ?: 'localhost') ?></code>,
            <?= $nbTables ?> tables (serveur <?= e($version) ?>).</p>
          <p class="muted">Accès lus <?= $info['env'] ? 'dans les variables d\'environnement' : 'dans ' . e((string)$info['fichier']) ?>.</p>
        <?php else: ?>
          <p><strong>SQLite (fichier local)</strong> : aucune configuration MySQL n'a été trouvée.</p>
          <?php if ($info['fichier_invalide'] ?? false): ?>
            <p>Le fichier <code><?= e((string)$info['fichier']) ?></code> existe mais ne renvoie pas de tableau : vérifiez qu'il commence par <code>&lt;?php</code> et contient <code>return [ … ];</code></p>
          <?php elseif (!empty($info['fichier'])): ?>
            <p>Le fichier <code><?= e((string)$info['fichier']) ?></code> a été lu, mais <code>DB_NAME</code> ou <code>DB_USER</code> est vide.</p>
          <?php endif; ?>
          <p class="muted">Emplacements où le fichier <code>intranet-config.php</code> est cherché :</p>
          <ul>
            <?php foreach (($info['chemins'] ?? []) as $chemin => $trouve): ?>
              <li><code><?= e($chemin) ?></code> : <?= $trouve ? 'trouvé' : 'absent' ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
<?php
page_footer($user);
