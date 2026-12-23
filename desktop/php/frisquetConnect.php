
<?php
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}

sendVarToJS('eqType', 'frisquetConnect');

$eqLogics = eqLogic::byType('frisquetConnect');
?>

<div class="row row-overflow">

    <div class="col-xs-12 eqLogicThumbnailDisplay">

        <legend>
            <i class="fas fa-fire"></i> {{Mes équipements Frisquet}}
        </legend>

        <div class="eqLogicThumbnailContainer">
            <div class="cursor logoPrimary eqLogicAction" data-action="add">
                <i class="fas fa-plus-circle"></i>
                <br />
                <span>{{Ajouter un équipement}}</span>
            </div>

            <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                <i class="fas fa-wrench"></i>
                <br />
                <span>{{Configuration}}</span>
            </div>
        </div>

        <div class="panel">
            <div class="panel-body">
                <div class="eqLogicThumbnailContainer">
                    <?php
                    foreach ($eqLogics as $eqLogic) {
                        $opacity = $eqLogic->getIsEnable() ? '' : ' disableCard';

                        echo '<div class="eqLogicDisplayCard cursor' . $opacity . '" data-eqLogic_id="' . $eqLogic->getId() . '">';
                        echo '<i class="fas fa-fire fa-3x"></i><br />';
                        echo '<span class="name">' . $eqLogic->getHumanName(true, true) . '</span>';
                        echo '</div>';
                    }
                    ?>
                </div>
            </div>
        </div>

    </div>

    <div class="col-lg-12 eqLogic" style="display:none;">

        <div class="input-group pull-right">
            <a class="btn btn-success eqLogicAction" data-action="save">
                <i class="fas fa-check-circle"></i> {{Sauvegarder}}
            </a>
            <a class="btn btn-danger eqLogicAction" data-action="remove">
                <i class="fas fa-minus-circle"></i> {{Supprimer}}
            </a>
        </div>

        <ul class="nav nav-tabs">
            <li class="active">
                <a href="#eqlogictab" data-toggle="tab">{{Équipement}}</a>
            </li>
            <li>
                <a href="#commandtab" data-toggle="tab">{{Commandes}}</a>
            </li>
        </ul>

        <div class="tab-content">

            <div class="tab-pane active" id="eqlogictab">
                <form class="form-horizontal">
                    <fieldset>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Nom de l'équipement}}</label>
                            <div class="col-sm-6">
                                <input type="text" class="eqLogicAttr form-control" data-l1key="id" style="display:none;" />
                                <input type="text" class="eqLogicAttr form-control" data-l1key="name" />
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Objet parent}}</label>
                            <div class="col-sm-6">
                                <select id="sel_object" class="eqLogicAttr form-control" data-l1key="object_id">
                                    <option value="">{{Aucun}}</option>
                                    <?php
                                    foreach (jeeObject::buildTree(null, false) as $object) {
                                        echo '<option value="' . $object->getId() . '">'
                                            . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber'))
                                            . $object->getName()
                                            . '</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Activer}}</label>
                            <div class="col-sm-6">
                                <input type="checkbox" class="eqLogicAttr" data-l1key="isEnable" />
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Visible}}</label>
                            <div class="col-sm-6">
                                <input type="checkbox" class="eqLogicAttr" data-l1key="isVisible" />
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Afficher le widget Frisquet}}</label>
                            <div class="col-sm-6">
                                <input type="checkbox"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="showWidget"
                                       checked="checked" />
                                <span class="help-block">{{Affiche ou masque le thermostat sur le dashboard.}}</span>
                            </div>
                        </div>

                    </fieldset>

                    <fieldset>
                        <legend>{{Connexion Frisquet}}</legend>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Adresse e-mail}}</label>
                            <div class="col-sm-6">
                                <input type="email"
                                       class="eqLogicAttr form-control"
                                       data-l1key="configuration"
                                       data-l2key="email"
                                       autocomplete="off"
                                       placeholder="{{Adresse du compte Frisquet}}" />
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Mot de passe}}</label>
                            <div class="col-sm-6">
                                <div class="input-group">
                                    <input type="password"
                                           class="form-control"
                                           id="frisquet_password"
                                           autocomplete="new-password"
                                           placeholder="{{Laisser vide pour conserver le mot de passe}}" />
                                    <span class="input-group-btn">
                                        <button type="button"
                                                class="btn btn-default frisquet_toggle_password"
                                                title="{{Afficher le mot de passe}}"
                                                aria-label="{{Afficher le mot de passe}}">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    </span>
                                </div>
                                <button type="button"
                                        class="btn btn-primary btn-sm frisquet_btn_save_password"
                                        style="margin-top:8px;">
                                    <i class="fas fa-lock"></i> {{Enregistrer le mot de passe}}
                                </button>
                                <span class="help-block">
                                    {{Le mot de passe sera chiffré avant son stockage.}}
                                </span>
                                <span id="frisquet_password_status" class="help-block">
                                    {{Vérification du mot de passe enregistré...}}
                                </span>
                                <span id="frisquet_auth_status" class="help-block">
                                    {{État de l'authentification Frisquet non encore vérifié.}}
                                </span>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Index du site}}</label>
                            <div class="col-sm-6">
                                <input type="number"
                                       class="eqLogicAttr form-control"
                                       data-l1key="configuration"
                                       data-l2key="siteIndex"
                                       min="0"
                                       step="1"
                                       value="0" />
                                <span class="help-block">
                                    {{Laisser 0 pour sélectionner le premier site du compte.}}
                                </span>
                            </div>
                        </div>

                        <div id="frisquet_connection_status" class="alert alert-info">
                            <i class="fas fa-info-circle"></i>
                            <span>{{Connexion au service Frisquet pas encore vérifiée.}}</span>
                        </div>

                    </fieldset>

                    <fieldset>
                        <legend>{{Visualisation marche brûleur}}</legend>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Commande d'état du brûleur}}</label>
                            <div class="col-sm-6">
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="burnerStatusCmdId"
                                       id="frisquet_burner_status_cmd_id" />
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="burnerStatusCmdName" />
                                <div class="input-group">
                                    <input type="text"
                                           class="form-control"
                                           id="frisquet_burner_status_cmd_name"
                                           placeholder="{{Aucune commande sélectionnée}}" />
                                    <span class="input-group-btn">
                                        <button type="button"
                                                class="btn btn-default frisquet_select_burner_status_cmd">
                                            <i class="fas fa-list"></i> {{Choisir}}
                                        </button>
                                    </span>
                                </div>
                                <span class="help-block">
                                    {{Sélectionnez une commande information binaire (0/1) dans l'arborescence Jeedom.}}
                                    {{La flamme sera affichée uniquement lorsque cette commande vaut 1.}}
                                </span>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset>
                        <legend>{{Capteur local — température extérieure}}</legend>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Commande source de température}}</label>
                            <div class="col-sm-6">
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="outdoorTemperatureCmdId"
                                       id="frisquet_outdoor_temperature_cmd_id" />
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="outdoorTemperatureCmdName" />
                                <div class="input-group">
                                    <input type="text"
                                           class="form-control"
                                           id="frisquet_outdoor_temperature_cmd_name"
                                           placeholder="{{Aucune commande sélectionnée}}" />
                                    <span class="input-group-btn">
                                        <button type="button"
                                                class="btn btn-default frisquet_select_outdoor_temperature_cmd">
                                            <i class="fas fa-list"></i> {{Choisir}}
                                        </button>
                                    </span>
                                </div>
                                <span class="help-block">
                                    {{Sélectionnez une commande information numérique dans l'arborescence Jeedom.}}
                                    {{La valeur API Frisquet reste prioritaire lorsqu'elle est disponible.}}
                                    {{Le capteur local est utilisé en secours, indépendamment de la connexion Frisquet.}}
                                </span>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset>
                        <legend>{{Capteur local — température d'eau de chauffage}}</legend>

                        <div class="form-group">
                            <label class="col-sm-4 control-label">{{Commande source de température}}</label>
                            <div class="col-sm-6">
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="heatingWaterTemperatureCmdId"
                                       id="frisquet_heating_water_temperature_cmd_id" />
                                <input type="hidden"
                                       class="eqLogicAttr"
                                       data-l1key="configuration"
                                       data-l2key="heatingWaterTemperatureCmdName" />
                                <div class="input-group">
                                    <input type="text"
                                           class="form-control"
                                           id="frisquet_heating_water_temperature_cmd_name"
                                           placeholder="{{Aucune commande sélectionnée}}" />
                                    <span class="input-group-btn">
                                        <button type="button"
                                                class="btn btn-default frisquet_select_heating_water_temperature_cmd">
                                            <i class="fas fa-list"></i> {{Choisir}}
                                        </button>
                                    </span>
                                </div>
                                <span class="help-block">
                                    {{Sélectionnez une commande information numérique dans l'arborescence Jeedom.}}
                                </span>
                            </div>
                        </div>
                    </fieldset>

                </form>
            </div>

            <div class="tab-pane" id="commandtab">
                <table id="table_cmd" class="table table-bordered">
                    <thead>
                        <tr>
                            <th>{{ID}}</th>
                            <th>{{Nom}}</th>
                            <th>{{Type}}</th>
                            <th>{{Afficher}}</th>
                            <th>{{Historiser}}</th>
                            <th>{{Inverser}}</th>
                            <th>{{Valeur}}</th>
                            <th>{{Actions}}</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>

        </div>
    </div>
</div>

<?php
include_file('desktop', 'frisquetConnect', 'js', 'frisquetConnect');
include_file('core', 'plugin.template', 'js');
?>
