<?php

try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new Exception('Méthode HTTP non autorisée.');
    }

    // Vérification de l'origine de la requête (protection CSRF complémentaire).
    $originHeader = $_SERVER['HTTP_ORIGIN'] ?? '';
    $refererHeader = $_SERVER['HTTP_REFERER'] ?? '';
    $sourceHeader = ($originHeader !== '') ? $originHeader : $refererHeader;
    $hostHeader = $_SERVER['HTTP_HOST'] ?? '';

    $source = is_string($sourceHeader) ? parse_url($sourceHeader) : false;
    $target = is_string($hostHeader) ? parse_url('//' . $hostHeader) : false;

    $expectedScheme = (
        isset($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== '' &&
        strtolower($_SERVER['HTTPS']) !== 'off'
    ) ? 'https' : 'http';

    if (
        $sourceHeader === '' ||
        !is_array($source) ||
        !is_array($target) ||
        !isset($source['scheme'], $source['host'], $target['host']) ||
        isset($source['user']) ||
        isset($source['pass']) ||
        isset($target['user']) ||
        isset($target['pass']) ||
        isset($target['path']) ||
        isset($target['query']) ||
        isset($target['fragment'])
    ) {
        throw new Exception('Origine de requête invalide.');
    }

    $sourceScheme = strtolower($source['scheme']);
    $sourceHost = strtolower($source['host']);
    $targetHost = strtolower($target['host']);

    $sourcePort = $source['port'] ?? (($sourceScheme === 'https') ? 443 : 80);
    $targetPort = $target['port'] ?? (($expectedScheme === 'https') ? 443 : 80);

    if (
        !in_array($sourceScheme, array('http', 'https'), true) ||
        $sourceScheme !== $expectedScheme ||
        $sourceHost !== $targetHost ||
        $sourcePort !== $targetPort ||
        ($originHeader !== '' && (
            isset($source['path']) ||
            isset($source['query']) ||
            isset($source['fragment'])
        ))
    ) {
        throw new Exception('Origine de requête non autorisée.');
    }

    ajax::init();

    $action = $_POST['action'] ?? null;

    if (!is_string($action) || !in_array($action, array('savePassword', 'getPasswordStatus'), true)) {
        throw new Exception('Aucune méthode correspondante.');
    }

    $eqLogicId = $_POST['eqLogicId'] ?? null;

    if (!is_string($eqLogicId) || !preg_match("~^[0-9]{1,10}$~", $eqLogicId) || (int) $eqLogicId <= 0) {
        throw new Exception('Identifiant équipement invalide.');
    }

    $eqLogic = eqLogic::byId((int) $eqLogicId);

    if (!is_object($eqLogic) || $eqLogic->getEqType_name() !== 'frisquetConnect') {
        throw new Exception('Équipement Frisquet introuvable.');
    }

    // Ne renvoyer que les états du mot de passe et de l'authentification.
    // La valeur du mot de passe n'est jamais transmise.
    if ($action === 'getPasswordStatus') {
        $storedPassword = $eqLogic->getConfiguration('password', '');
        $authCmd = $eqLogic->getCmd(null, 'authentication_status');
        $authStatus = is_object($authCmd) ? $authCmd->execCmd() : '';

        ajax::success(array(
            'configured' => is_string($storedPassword) && $storedPassword !== '',
            'authenticationStatus' => is_string($authStatus) ? $authStatus : ''
        ));
        return;
    }

    $password = $_POST['password'] ?? null;

    // Ne pas conserver le mot de passe dans les tableaux de requête.
    unset($_POST['password'], $_REQUEST['password']);

    if (!is_string($password) || $password === '') {
        throw new Exception('Le mot de passe ne peut pas être vide.');
    }

    // Encodage préalable pour éviter toute confusion avec le préfixe crypt:
    $payload = 'frisquet-password:' . base64_encode($password);

    $encryptedPassword = utils::encrypt($payload);

    if (!is_string($encryptedPassword) || strpos($encryptedPassword, 'crypt:') !== 0) {
        throw new Exception('Le chiffrement du mot de passe a échoué.');
    }

    $eqLogic->setConfiguration('password', $encryptedPassword);
    $eqLogic->save();

    unset($password, $payload, $encryptedPassword);

    ajax::success();

} catch (Throwable $e) {
    ajax::error(displayException($e), $e->getCode());
}
