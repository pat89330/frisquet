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

        <div class="form-group">
            <label class="col-lg-4 control-label">Adresse e-mail Frisquet</label>
            <div class="col-lg-4">
                <input
                    class="configKey form-control"
                    data-l1key="email"
                    type="email"
                    placeholder="Adresse e-mail de votre compte Frisquet"
                    autocomplete="off"
                />
            </div>
        </div>

        <div class="form-group">
            <label class="col-lg-4 control-label">Mot de passe Frisquet</label>
            <div class="col-lg-4">
                <input
                    class="configKey form-control"
                    data-l1key="password"
                    type="password"
                    placeholder="Mot de passe de votre compte Frisquet"
                    autocomplete="new-password"
                />
            </div>
        </div>
    </fieldset>
</form>
