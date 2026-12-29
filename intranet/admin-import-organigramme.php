<?php
/**
 * Administration › Import organigramme : met à jour l'organisation, les personnes et les profils projet
 * à partir du fichier Excel de l'organigramme. Aperçu des changements avant application.
 */
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/orga_import.php';

$user = require_admin();

// Télécharger le dernier fichier importé
if (isset($_GET['telecharger'])) {
    if (!is_file(ORGA_FICHIER)) { http_response_code(404); exit('Aucun fichier importé pour l\'instant.'); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="organigramme.xlsx"');
    header('Content-Length: ' . filesize(ORGA_FICHIER));
    readfile(ORGA_FICHIER);
    exit;
}

$erreur = null;
$apercu = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'apercu') {
        $f = $_FILES['fichier'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            $erreur = 'Choisissez le fichier Excel (.xlsx) de l\'organigramme.';
        } elseif ($f['size'] > 10 * 1024 * 1024) {
            $erreur = 'Le fichier dépasse 10 Mo.';
        } elseif (!preg_match('/\.xlsx$/i', (string)$f['name'])) {
            $erreur = 'Le fichier doit être au format Excel .xlsx (Fichier › Enregistrer sous › Classeur Excel).';
        } else {
            move_uploaded_file($f['tmp_name'], ORGA_ATTENTE);
            try {
                $plan = orga_plan(xlsx_rows(ORGA_ATTENTE));
                $apercu = ['plan' => $plan, 'diff' => orga_diff($plan), 'fichier' => (string)$f['name']];
            } catch (Throwable $ex) {
                @unlink(ORGA_ATTENTE);
                $erreur = 'Lecture impossible : ' . $ex->getMessage();
            }
        }
    }

    if ($action === 'appliquer') {
        if (!is_file(ORGA_ATTENTE)) {
            $erreur = 'Le fichier en attente a expiré : importez-le à nouveau.';
        } else {
            try {
                $res = orga_apply(orga_plan(xlsx_rows(ORGA_ATTENTE)));
                rename(ORGA_ATTENTE, ORGA_FICHIER);
                flash("Organigramme mis à jour : {$res['personnes']} personnes, {$res['entites']} entités.");
                redirect('organigramme.php');
            } catch (Throwable $ex) {
                $erreur = 'Import interrompu, rien n\'a été modifié : ' . $ex->getMessage();
            }
        }
    }
}

$liste = function (array $items, int $max = 12): string {
    if (!$items) { return '<span class="muted">Aucun</span>'; }
    $html = e(implode(', ', array_slice($items, 0, $max)));
    if (count($items) > $max) { $html .= ' <span class="muted">et ' . (count($items) - $max) . ' autres</span>'; }
    return $html;
};

page_header('Import organigramme', 'admin-import-organigramme', $user);
?>
      <?php if ($erreur): ?><div class="notice notice-error card"><?= e($erreur) ?></div><?php endif; ?>

      <?php if ($apercu): $d = $apercu['diff']; $plan = $apercu['plan']; ?>
        <section class="card">
          <h2>Aperçu : <?= e($apercu['fichier']) ?></h2>
          <p><?= count($plan['persons']) ?> personnes et <?= count($plan['entities']) ?> entités lues. Sommet : <strong><?= e($plan['persons'][$plan['root']]['prenom'] . ' ' . $plan['persons'][$plan['root']]['nom']) ?></strong>, racine « <?= e($plan['entities']['racine']['nom']) ?> ».</p>
          <table>
            <tbody>
              <tr><th>Personnes ajoutées</th><td><?= count($d['personnes_creees']) ?></td><td><?= $liste($d['personnes_creees']) ?></td></tr>
              <tr><th>Personnes mises à jour</th><td><?= count($d['personnes_maj']) ?></td><td><?= $liste($d['personnes_maj']) ?></td></tr>
              <tr><th>Personnes désactivées</th><td><?= count($d['personnes_desactivees']) ?></td><td><?= $liste($d['personnes_desactivees']) ?></td></tr>
              <tr><th>Entités ajoutées</th><td><?= count($d['entites_creees']) ?></td><td><?= $liste($d['entites_creees']) ?></td></tr>
              <tr><th>Entités renommées</th><td><?= count($d['entites_maj']) ?></td><td><?= $liste($d['entites_maj']) ?></td></tr>
              <tr><th>Entités retirées</th><td><?= count($d['entites_supprimees']) ?></td><td><?= $liste($d['entites_supprimees']) ?></td></tr>
              <tr><th>Profils projet ajoutés</th><td><?= count($d['profils_crees']) ?></td><td><?= $liste($d['profils_crees']) ?></td></tr>
            </tbody>
          </table>
          <form method="post" class="actions" style="margin-top:16px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="appliquer">
            <button class="btn btn-primary" type="submit">Appliquer l'import</button>
            <a class="btn btn-ghost" href="admin-import-organigramme.php">Annuler</a>
          </form>
        </section>

        <?php if ($plan['warnings']): ?>
          <section class="card">
            <h2>Points à vérifier dans le fichier (<?= count($plan['warnings']) ?>)</h2>
            <ul><?php foreach ($plan['warnings'] as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul>
          </section>
        <?php endif; ?>

        <section class="card">
          <h2>Arbre qui sera créé</h2>
          <?php
          $kids = [];
          foreach ($plan['entities'] as $cle => $en) { if ($en['parent'] !== null) { $kids[$en['parent']][] = $cle; } }
          $membres = [];
          foreach ($plan['persons'] as $k => $p) { $membres[$p['entite']][] = $p; }
          $draw = function (string $cle) use (&$draw, $plan, $kids, $membres): void {
              $en = $plan['entities'][$cle];
              $resp = $en['responsable'] !== null ? $plan['persons'][$en['responsable']] : null;
              echo '<li><strong>' . e($en['nom']) . '</strong> <span class="muted">(' . e(entite_type_label($en['type'])) . ', '
                 . count($membres[$cle] ?? []) . ' pers.' . ($resp ? ', resp. ' . e($resp['prenom'] . ' ' . $resp['nom']) : '') . ')</span>';
              if (!empty($kids[$cle])) { echo '<ul>'; foreach ($kids[$cle] as $c) { $draw($c); } echo '</ul>'; }
              echo '</li>';
          };
          echo '<ul class="tree-preview">'; $draw('racine'); echo '</ul>';
          ?>
        </section>
      <?php else: ?>
        <section class="card">
          <h2>Mettre à jour l'organigramme depuis Excel</h2>
          <p>Importez le fichier Excel de l'organigramme. Un aperçu des changements s'affiche avant toute modification.</p>
          <form method="post" enctype="multipart/form-data" class="actions">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="apercu">
            <input type="file" name="fichier" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
            <button class="btn btn-primary" type="submit">Voir l'aperçu</button>
          </form>
          <?php if (is_file(ORGA_FICHIER)): ?>
            <p class="muted" style="margin-top:12px">Dernier fichier importé le <?= e(date('d/m/Y à H:i', filemtime(ORGA_FICHIER))) ?> :
              <a href="admin-import-organigramme.php?telecharger=1">télécharger pour le modifier</a>.</p>
          <?php endif; ?>
        </section>
        <section class="card">
          <h2>Comment ça marche</h2>
          <ul>
            <li>Une ligne par personne (« PERSONNE ») : Nom, Fonction, Direction, Département, Service / pôle / équipe, et le responsable dans « Rattachement / précision ».</li>
            <li>Chaque personne qui encadre quelqu'un devient responsable de son entité (direction, département, pôle, service ou « Équipe Prénom NOM »).</li>
            <li>Le sommet (« Racine » ou « Sommet de l'organigramme ») devient la racine de l'intranet.</li>
            <li>Pour mettre à jour : modifiez le fichier et importez-le de nouveau. Une personne retirée du fichier est désactivée, pas supprimée.
              Les e-mails, rôles, accès et TJM saisis dans l'intranet sont conservés.</li>
          </ul>
        </section>
      <?php endif; ?>
<?php
page_footer($user);
