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
    tr += '<td><input type="checkbox" class="cmdAttr frisquet-invert-binary" data-l1key="display" data-l2key="invertBinary" /></td>';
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
/* Ajout du bouton d'enregistrement du mot de passe */
$(document).ready(function() {

    if ($('#frisquet_password').length && $('.frisquet_btn_save_password').length === 0) {

        $('#frisquet_password').after(
            '<button type="button" class="btn btn-primary btn-sm frisquet_btn_save_password" style="margin-top:8px;">' +
            '<i class="fas fa-lock"></i> {{Enregistrer le mot de passe}}' +
            '</button>'
        );
    }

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
        },
        error: function() {
            if (String($('.eqLogicAttr[data-l1key="id"]').val()) === String(eqLogicId)) {
                setFrisquetPasswordStatus('{{Impossible de vérifier le mot de passe.}}', 'text-danger');
                setFrisquetAuthStatus('{{Impossible de vérifier l’état de l’authentification.}}');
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
    window.setInterval(watchFrisquetPasswordStatus, 500);
});

/* Effacer les astérisques lorsqu'on veut saisir un nouveau mot de passe */
$(document).on('focus', '#frisquet_password', function() {
    if ($(this).val() === '********') {
        $(this).val('');
    }
});

/* Enregistrement sécurisé du mot de passe */
$(document).on('click', '.frisquet_btn_save_password', function(e) {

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
