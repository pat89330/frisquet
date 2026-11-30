<?php

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');

if (!isConnect()) {
    include_file('desktop', '404', 'php');
    die();
}
?>

<form class="form-horizontal">
    <fieldset>
        <legend>
            <i class="fas fa-key"></i> {{Connexion Frisquet Connect}}
        </legend>

        <div class="alert alert-info">
            <i class="fas fa-info-circle"></i>
            {{Les identifiants de votre compte Frisquet se renseignent directement dans la fiche de chaque équipement Frisquet Connect.}}
        </div>
    </fieldset>
</form>
