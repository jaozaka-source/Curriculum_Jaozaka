<?php
/**
 * Modèle de configuration de la base MySQL de l'intranet.
 *
 * 1. Copier ce fichier sous le nom « intranet-config.php »
 * 2. Le placer HORS du dossier public, à côté de public_html :
 *      /home/u788005934/domains/jaozaka.com/intranet-config.php
 *    (dans le Gestionnaire de fichiers : remonter d'un niveau depuis public_html)
 * 3. Remplir DB_PASS avec le mot de passe de la base (hPanel › Bases de données).
 *
 * Ce fichier ne doit jamais être ajouté au dépôt Git.
 * Les variables d'environnement DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS,
 * si elles existent sur le serveur, ont priorité sur ce fichier.
 */
return [
    'DB_HOST' => 'localhost',          // si la connexion échoue : 'srv1424.hstgr.io'
    'DB_PORT' => '3306',
    'DB_NAME' => 'u788005934_jaozaka',
    'DB_USER' => 'u788005934_jaozaka',
    'DB_PASS' => 'COLLEZ_ICI_LE_MOT_DE_PASSE',
];
