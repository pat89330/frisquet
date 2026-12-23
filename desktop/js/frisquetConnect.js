/* Gestion des équipements Frisquet Connect */

$("#table_cmd").sortable({
    axis: "y",
    cursor: "move",
    items: ".cmd",
    placeholder: "ui-state-highlight",
    tolerance: "intersect",
    forcePlaceholderSize: true
});

/* Affichage des commandes */
function addCmdToTable(_cmd) {
    if (!isset(_cmd)) {
        _cmd = {configuration: {}};
    }

    var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '">';
    tr += '<td><span class="cmdAttr" data-l1key="id"></span></td>';
    tr += '<td><span class="cmdAttr" data-l1key="name"></span></td>';
    tr += '<td>';
    tr += '<span class="type" type="' + init(_cmd.type) + '"></span>';
    tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>';
    tr += '</td>';
    tr += '<td><input type="checkbox" class="cmdAttr" data-l1key="isVisible" /></td>';
    tr += '<td><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" /></td>';
    tr += '<td><input type="checkbox" class="cmdAttr frisquet-invert-binary" data-l1key="configuration" data-l2key="invertBinary" /></td>';
    tr += '<td><input class="form-control input-sm" data-key="value" readonly /></td>';
    tr += '<td><a class="btn btn-default btn-xs cmdAction" data-action="configure" title="{{Configuration avancée}}"><i class="fas fa-cogs"></i></a></td>';
    tr += '</tr>';

    $('#table_cmd tbody').append(tr);

    $('#table_cmd tbody tr:last').setValues(_cmd, '.cmdAttr');

    if (_cmd.subType !== 'binary') {
        $('#table_cmd tbody tr:last .frisquet-invert-binary').closest('td').text('—');
    }

    if (isset(_cmd.type)) {
        $('#table_cmd tbody tr:last .cmdAttr[data-l1key=type]').value(init(_cmd.type));
    }

    jeedom.cmd.changeType($('#table_cmd tbody tr:last'), init(_cmd.subType));

    if (_cmd.id !== undefined && _cmd.type === 'info') {
        jeedom.cmd.execute({
            id: _cmd.id,
            cache: 0,
            notify: false,
            success: function(result) {
                $('.cmd[data-cmd_id=' + _cmd.id + '] [data-key=value]').val(result);
            }
        });

        jeedom.cmd.update[_cmd.id] = function(options) {
            $('.cmd[data-cmd_id=' + _cmd.id + '] [data-key=value]').val(options.display_value);
        };
    }
}
/* Afficher ou masquer le mot de passe */
$(document).off('click.frisquetConnect', '.frisquet_toggle_password').on('click.frisquetConnect', '.frisquet_toggle_password', function(e) {
    e.preventDefault();

    var button = $(this);
    var input = $('#frisquet_password');
    var eqLogicId = $('.eqLogicAttr[data-l1key="id"]').val();
    var revealedSavedPassword = input.data('frisquetSavedPasswordRevealed') === true;

    function updateEye(visible) {
        button.find('i')
            .toggleClass('fa-eye', !visible)
            .toggleClass('fa-eye-slash', visible);

        var label = visible
            ? '{{Masquer le mot de passe}}'
            : '{{Afficher le mot de passe}}';

        button.attr('title', label).attr('aria-label', label);
    }

    if (input.attr('type') === 'text') {
        if (revealedSavedPassword) {
            input.val('********');
            input.data('frisquetSavedPasswordRevealed', false);
        }

        input.attr('type', 'password');
        updateEye(false);
        return;
    }

    var currentValue = input.val();

    // Une saisie personnelle est simplement affichée, sans appel AJAX.
    if (currentValue !== '' && currentValue !== '********') {
        input.attr('type', 'text');
        updateEye(true);
        return;
    }

    if (!eqLogicId || !$.isNumeric(eqLogicId)) {
        setFrisquetPasswordStatus('{{Enregistrez d’abord l’équipement pour afficher le mot de passe.}}', 'text-warning');
        return;
    }

    button.prop('disabled', true);

    $.ajax({
        type: 'POST',
        url: 'plugins/frisquetConnect/core/ajax/frisquetConnect.ajax.php',
        data: {
            action: 'getPassword',
            eqLogicId: eqLogicId
        },
        dataType: 'json',
        global: false,
        success: function(data) {
            if (String($('.eqLogicAttr[data-l1key="id"]').val()) !== String(eqLogicId)) {
                return;
            }

            if (data.state !== 'ok' || !data.result || typeof data.result.password !== 'string') {
                setFrisquetPasswordStatus('{{Impossible de récupérer le mot de passe enregistré.}}', 'text-danger');
                return;
            }

            input.val(data.result.password);
            input.data('frisquetSavedPasswordRevealed', true);
            input.attr('type', 'text');
            updateEye(true);
        },
        error: function() {
            setFrisquetPasswordStatus('{{Impossible de récupérer le mot de passe enregistré.}}', 'text-danger');
        },
        complete: function() {
            button.prop('disabled', false);
        }
    });
});

// Une modification manuelle transforme le contenu en nouvelle saisie.
$(document).off('input.frisquetConnect', '#frisquet_password').on('input.frisquetConnect', '#frisquet_password', function() {
    $(this).data('frisquetSavedPasswordRevealed', false);
});

/* Affichage coloré de l'état du mot de passe */
function setFrisquetPasswordStatus(message, colorClass) {
    var colors = {
        'text-success': '#008000',
        'text-warning': '#d98200',
        'text-danger': '#d00000'
    };

    $('#frisquet_password_status')
        .removeClass('text-success text-warning text-danger')
        .css('color', colors[colorClass] || '#d98200')
        .text(message);
}

/* Affichage coloré de l'état de l'authentification Frisquet */
function setFrisquetAuthStatus(message) {
    var color = '#d98200';

    if (message.indexOf('Identifiants acceptés') !== -1) {
        color = '#008000';
    } else if (
        message.indexOf('Identifiants refusés') !== -1 ||
        message.indexOf('Authentification refusée') !== -1
    ) {
        color = '#d00000';
    }

    $('#frisquet_auth_status')
        .css('color', color)
        .text(message || '{{Aucune authentification encore effectuée.}}');
}

/* Affichage de l'état réel de la connexion au service Frisquet */
function setFrisquetConnectionStatus(message) {
    var alert = $('#frisquet_connection_status');
    var icon = '<i class="fas fa-info-circle"></i> ';

    alert.removeClass('alert-info alert-success alert-warning alert-danger');

    if (message && message.indexOf('Identifiants acceptés') !== -1) {
        alert.addClass('alert-success');
        icon = '<i class="fas fa-check-circle"></i> ';
        message = '{{Connexion au service Frisquet opérationnelle.}}';
    } else if (!message) {
        alert.addClass('alert-info');
        message = '{{Connexion au service Frisquet pas encore vérifiée.}}';
    } else if (message.indexOf('Vérification en cours') !== -1) {
        alert.addClass('alert-warning');
        icon = '<i class="fas fa-spinner"></i> ';
    } else {
        alert.addClass('alert-danger');
        icon = '<i class="fas fa-exclamation-triangle"></i> ';
    }

    alert.html(icon + $('<div>').text(message).html());
}

/* Vérification de la présence du mot de passe enregistré */
function refreshFrisquetPasswordStatus() {
    var status = $('#frisquet_password_status');
    var eqLogicId = $('.eqLogicAttr[data-l1key="id"]').val();

    if (!status.length) {
        return;
    }

    if (!eqLogicId || !$.isNumeric(eqLogicId)) {
        setFrisquetPasswordStatus('{{Enregistrez d’abord l’équipement pour vérifier le mot de passe.}}', 'text-warning');
        return;
    }

    setFrisquetPasswordStatus('{{Vérification du mot de passe enregistré...}}', 'text-warning');

    $.ajax({
        type: 'POST',
        url: 'plugins/frisquetConnect/core/ajax/frisquetConnect.ajax.php',
        data: {
            action: 'getPasswordStatus',
            eqLogicId: eqLogicId
        },
        dataType: 'json',
        global: false,
        success: function(data) {
            if (String($('.eqLogicAttr[data-l1key="id"]').val()) !== String(eqLogicId)) {
                return;
            }

            if (data.state != 'ok') {
                setFrisquetPasswordStatus('{{Impossible de vérifier le mot de passe.}}', 'text-danger');
                setFrisquetAuthStatus('{{Impossible de vérifier l’état de l’authentification.}}');
                setFrisquetConnectionStatus('{{Impossible de vérifier l’état de la connexion.}}');
                return;
            }

            if (data.result.configured) {
                setFrisquetPasswordStatus('{{Mot de passe enregistré.}}', 'text-success');
                if (!$('#frisquet_password').is(':focus')) {
                    $('#frisquet_password').val('********');
                }
            } else {
                setFrisquetPasswordStatus('{{Aucun mot de passe enregistré.}}', 'text-warning');
                $('#frisquet_password').val('');
            }

            setFrisquetAuthStatus(data.result.authenticationStatus || '');
            setFrisquetConnectionStatus(data.result.authenticationStatus || '');
        },
        error: function() {
            if (String($('.eqLogicAttr[data-l1key="id"]').val()) === String(eqLogicId)) {
                setFrisquetPasswordStatus('{{Impossible de vérifier le mot de passe.}}', 'text-danger');
                setFrisquetAuthStatus('{{Impossible de vérifier l’état de l’authentification.}}');
                setFrisquetConnectionStatus('{{Impossible de vérifier l’état de la connexion.}}');
            }
        }
    });
}

/* Détection fiable de l'ouverture et du changement d'équipement */
var lastFrisquetPasswordStatusEqLogicId = null;

function watchFrisquetPasswordStatus() {
    if (!$('#frisquet_password_status').length) {
        return;
    }

    var eqLogicId = $('.eqLogicAttr[data-l1key="id"]').val() || '';

    if (String(eqLogicId) === String(lastFrisquetPasswordStatusEqLogicId)) {
        return;
    }

    lastFrisquetPasswordStatusEqLogicId = eqLogicId;
    refreshFrisquetPasswordStatus();
}

$(document).ready(function() {
    if (window.frisquetPasswordStatusInterval) {
        window.clearInterval(window.frisquetPasswordStatusInterval);
    }
    window.frisquetPasswordStatusInterval = window.setInterval(watchFrisquetPasswordStatus, 500);
});

/* Effacer les astérisques lorsqu'on veut saisir un nouveau mot de passe */
$(document).off('focus.frisquetConnect', '#frisquet_password').on('focus.frisquetConnect', '#frisquet_password', function() {
    if ($(this).val() === '********') {
        $(this).val('');
    }
});

/* Enregistrement sécurisé du mot de passe */
$(document).off('click.frisquetConnect', '.frisquet_btn_save_password').on('click.frisquetConnect', '.frisquet_btn_save_password', function(e) {

    e.preventDefault();

    var button = $(this);
    var password = $('#frisquet_password').val();
    var eqLogicId = $('.eqLogicAttr[data-l1key="id"]').val();

    if (!password || password.length === 0 || password === '********') {
        $.fn.showAlert({
            message: '{{Saisissez un mot de passe avant de l’enregistrer.}}',
            level: 'warning'
        });
        return;
    }

    if (!eqLogicId || !$.isNumeric(eqLogicId)) {
        $.fn.showAlert({
            message: '{{Enregistrez d’abord l’équipement avec le bouton Sauvegarder.}}',
            level: 'warning'
        });
        return;
    }

    button.prop('disabled', true);

    $.ajax({
        type: 'POST',
        url: 'plugins/frisquetConnect/core/ajax/frisquetConnect.ajax.php',
        data: {
            action: 'savePassword',
            eqLogicId: eqLogicId,
            password: password
        },
        dataType: 'json',
        global: false,

        error: function(request, status, error) {
            password = '';
            button.prop('disabled', false);
            handleAjaxError(request, status, error);
        },

        success: function(data) {

            password = '';
            button.prop('disabled', false);

            if (data.state != 'ok') {
                $.fn.showAlert({
                    message: data.result,
                    level: 'danger'
                });
                return;
            }

            $('#frisquet_password').val('********');
            setFrisquetPasswordStatus('{{Mot de passe enregistré.}}', 'text-success');

            $.fn.showAlert({
                message: '{{Mot de passe enregistré et chiffré avec succès.}}',
                level: 'success'
            });
        }
    });

});


/* Sélection directe d'une commande information binaire Jeedom. */
function updateFrisquetBurnerStatusCommand() {
    jeedom.cmd.getSelectModal({
        cmd: {
            type: 'info',
            subType: 'binary'
        },
        returnCancel: 1
    }, function(result) {
        if (
            !result ||
            !result.cmd ||
            !result.cmd.id ||
            result.cmd.type !== 'info' ||
            result.cmd.subType !== 'binary'
        ) {
            return;
        }

        $('#frisquet_burner_status_cmd_id')
            .val(result.cmd.id)
            .trigger('change');

        $('#frisquet_burner_status_cmd_name').val(result.human || '');
        $('input[data-l1key="configuration"][data-l2key="burnerStatusCmdName"]')
            .val(result.human || '');
    });
}

$(document).off('click.frisquetConnect', '.frisquet_select_burner_status_cmd').on('click.frisquetConnect', '.frisquet_select_burner_status_cmd', function(e) {
    e.preventDefault();
    updateFrisquetBurnerStatusCommand();
});

/* Restaurer le libellé mémorisé lors de l'ouverture d'un équipement. */
function refreshFrisquetBurnerStatusLabels() {
    var cmdName = $('input[data-l1key="configuration"][data-l2key="burnerStatusCmdName"]').val();

    if (!$('#frisquet_burner_status_cmd_name').val()) {
        $('#frisquet_burner_status_cmd_name').val(cmdName || '');
    }
}


/* Sélection directe du capteur local de température extérieure. */
function updateFrisquetOutdoorTemperatureCommand() {
    jeedom.cmd.getSelectModal({
        cmd: {
            type: 'info',
            subType: 'numeric'
        },
        returnCancel: 1
    }, function(result) {
        if (
            !result ||
            !result.cmd ||
            !result.cmd.id ||
            result.cmd.type !== 'info' ||
            result.cmd.subType !== 'numeric'
        ) {
            return;
        }

        $('#frisquet_outdoor_temperature_cmd_id')
            .val(result.cmd.id)
            .trigger('change');

        $('#frisquet_outdoor_temperature_cmd_name').val(result.human || '');
        $('input[data-l1key="configuration"][data-l2key="outdoorTemperatureCmdName"]')
            .val(result.human || '');
    });
}

$(document).off('click.frisquetConnect', '.frisquet_select_outdoor_temperature_cmd').on('click.frisquetConnect', '.frisquet_select_outdoor_temperature_cmd', function(e) {
    e.preventDefault();
    updateFrisquetOutdoorTemperatureCommand();
});

/* Restaurer le libellé mémorisé du capteur extérieur. */
function refreshFrisquetOutdoorTemperatureLabels() {
    var cmdName = $('input[data-l1key="configuration"][data-l2key="outdoorTemperatureCmdName"]').val();

    if (!$('#frisquet_outdoor_temperature_cmd_name').val()) {
        $('#frisquet_outdoor_temperature_cmd_name').val(cmdName || '');
    }
}

/* Sélection directe du capteur local de température d'eau. */
function updateFrisquetHeatingWaterTemperatureCommand() {
    jeedom.cmd.getSelectModal({
        cmd: {
            type: 'info',
            subType: 'numeric'
        },
        returnCancel: 1
    }, function(result) {
        if (
            !result ||
            !result.cmd ||
            !result.cmd.id ||
            result.cmd.type !== 'info' ||
            result.cmd.subType !== 'numeric'
        ) {
            return;
        }

        $('#frisquet_heating_water_temperature_cmd_id')
            .val(result.cmd.id)
            .trigger('change');

        $('#frisquet_heating_water_temperature_cmd_name').val(result.human || '');
        $('input[data-l1key="configuration"][data-l2key="heatingWaterTemperatureCmdName"]')
            .val(result.human || '');
    });
}

$(document).off('click.frisquetConnect', '.frisquet_select_heating_water_temperature_cmd').on('click.frisquetConnect', '.frisquet_select_heating_water_temperature_cmd', function(e) {
    e.preventDefault();
    updateFrisquetHeatingWaterTemperatureCommand();
});

/* Restaurer le libellé mémorisé du capteur d'eau. */
function refreshFrisquetHeatingWaterTemperatureLabels() {
    var cmdName = $('input[data-l1key="configuration"][data-l2key="heatingWaterTemperatureCmdName"]').val();

    if (!$('#frisquet_heating_water_temperature_cmd_name').val()) {
        $('#frisquet_heating_water_temperature_cmd_name').val(cmdName || '');
    }
}


/* Effacer aussi l'association Jeedom lorsqu'un libellé est supprimé. */
[
    {
        input: '#frisquet_burner_status_cmd_name',
        id: '#frisquet_burner_status_cmd_id',
        name: 'input[data-l1key="configuration"][data-l2key="burnerStatusCmdName"]'
    },
    {
        input: '#frisquet_outdoor_temperature_cmd_name',
        id: '#frisquet_outdoor_temperature_cmd_id',
        name: 'input[data-l1key="configuration"][data-l2key="outdoorTemperatureCmdName"]'
    },
    {
        input: '#frisquet_heating_water_temperature_cmd_name',
        id: '#frisquet_heating_water_temperature_cmd_id',
        name: 'input[data-l1key="configuration"][data-l2key="heatingWaterTemperatureCmdName"]'
    }
].forEach(function(field) {
    $(document).off('input.frisquetConnect', field.input).on('input.frisquetConnect', field.input, function() {
        if ($(this).val() === '') {
            $(field.id).val('').trigger('change');
            $(field.name).val('').trigger('change');
        }
    });
});

$(document).ready(function() {
    if (window.frisquetCommandLabelsInterval) {
        window.clearInterval(window.frisquetCommandLabelsInterval);
    }
    window.frisquetCommandLabelsInterval = window.setInterval(function() {
        refreshFrisquetBurnerStatusLabels();
        refreshFrisquetOutdoorTemperatureLabels();
        refreshFrisquetHeatingWaterTemperatureLabels();
    }, 500);
});
