<?php

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

/**
 * Supprime l'ancienne tâche cron personnalisée.
 * Le plugin utilise désormais le moteur cron natif de Jeedom.
 */
function frisquetConnect_removeLegacyCron() {
    $cron = cron::byClassAndFunction('frisquetConnect', 'cron');

    if (is_object($cron)) {
        $cron->remove();
        log::add('frisquetConnect', 'info', 'Ancienne tâche cron personnalisée supprimée. Utilisation du cron natif Jeedom.');
    }
}

function frisquetConnect_install() {
    frisquetConnect_removeLegacyCron();
}

function frisquetConnect_update() {
    frisquetConnect_removeLegacyCron();
}

function frisquetConnect_remove() {
    frisquetConnect_removeLegacyCron();
}

?>
