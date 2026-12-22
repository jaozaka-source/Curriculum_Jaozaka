<?php
/**
 * Point de collecte de la mesure d'audience du site public.
 *
 * Mesure anonyme, sans cookie, conforme aux conditions d'exemption de consentement de la CNIL :
 * - l'adresse IP n'est jamais enregistrée ; un identifiant de visiteur est calculé
 *   à partir d'un sel aléatoire qui change chaque jour (aucun suivi d'un jour à l'autre) ;
 * - seules la page, la provenance (nom du site d'origine) et le type d'appareil sont conservés ;
 * - les données de plus de 13 mois sont supprimées ;
 * - les robots et les visites de l'administrateur connecté à l'intranet ne sont pas comptés.
 */

declare(strict_types=1);

define('INTRANET_NO_SESSION', true);
require __DIR__ . '/inc/bootstrap.php';

header('Cache-Control: no-store');

$done = function (): void { http_response_code(204); exit; };

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// Requêtes venant d'un autre site : ignorées.
$host = strtolower(preg_replace(['/^www\./', '/:\d+$/'], '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && strtolower(preg_replace('/^www\./', '', (string)parse_url($origin, PHP_URL_HOST))) !== $host) { $done(); }

// Robots, outils et administrateur connecté : non comptés.
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|monitor|curl|wget|python|headless|lighthouse|pingdom|uptime|facebookexternalhit/i', $ua)) { $done(); }
if (isset($_COOKIE['intranet_sid'])) { $done(); }

$data = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
if (!is_array($data)) { $done(); }

$type = in_array($data['t'] ?? '', ['page', 'cv', 'contact', 'linkedin'], true) ? $data['t'] : null;
$page = (string)parse_url((string)($data['p'] ?? ''), PHP_URL_PATH);
if (!$type || $page === '' || $page[0] !== '/' || str_starts_with($page, '/intranet')) { $done(); }
$page = mb_substr($page, 0, 190);
if ($page === '/index.html') { $page = '/'; }

// Provenance : uniquement le nom du site d'origine.
$refHost = strtolower(preg_replace('/^www\./', '', (string)parse_url((string)($data['r'] ?? ''), PHP_URL_HOST)));
if ($refHost === $host) { $refHost = ''; }
$source = 'Accès direct';
if ($refHost !== '') {
    $source = 'Autres sites';
    if (preg_match('/(^|\.)(google|bing|duckduckgo|qwant|ecosia|yahoo|yandex|baidu|startpage|brave|lilo)\./', $refHost)) {
        $source = 'Moteurs de recherche';
    } elseif (preg_match('/(^|\.)(linkedin\.com|lnkd\.in|facebook\.com|fb\.me|instagram\.com|t\.co|x\.com|twitter\.com|whatsapp\.com|youtube\.com|malt\.fr|free-work\.com)$/', $refHost)) {
        $source = 'Réseaux sociaux et plateformes';
    }
}
$refHost = mb_substr($refHost, 0, 190);

$appareil = preg_match('/ipad|tablet/i', $ua) ? 'Tablette' : (preg_match('/mobi|iphone|android/i', $ua) ? 'Mobile' : 'Ordinateur');

$tz = new DateTimeZone('Europe/Paris');
$now = new DateTimeImmutable('now', $tz);
$jour = $now->format('Y-m-d');

// Sel du jour : renouvelé chaque jour, l'identifiant ne permet pas de suivre un visiteur dans le temps.
if (param('stats_sel_jour') !== $jour) {
    $up = db()->prepare(sql_upsert('parametres', ['cle', 'valeur'], ['cle']));
    $up->execute(['stats_sel', bin2hex(random_bytes(16))]);
    $up->execute(['stats_sel_jour', $jour]);
    $sel = (string)db()->query("SELECT valeur FROM parametres WHERE cle = 'stats_sel'")->fetchColumn();
} else {
    $sel = param('stats_sel');
}
$visiteur = substr(hash('sha256', $sel . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua), 0, 16);

db()->prepare('INSERT INTO visites (ts, jour, type, page, source, referent, visiteur, appareil) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([gmdate('Y-m-d H:i:s'), $jour, $type, $page, $source, $refHost, $visiteur, $appareil]);

// Conservation limitée à 13 mois.
if (random_int(1, 50) === 1) {
    db()->prepare('DELETE FROM visites WHERE jour < ?')->execute([$now->modify('-13 months')->format('Y-m-d')]);
}

$done();
