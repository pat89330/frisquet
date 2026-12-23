<?php

require_once dirname(__FILE__) . '/../php/frisquetConnectApi.php';

class frisquetConnect extends eqLogic {

    /**
     * Déclaration du widget thermostat fourni par le plugin.
     */
    public static function templateWidget() {
        return array(
            'info' => array(
                'numeric' => array(
                    'frisquet' => array(
                        'template' => 'frisquet',
                        'replace' => array(),
                        'test' => array()
                    )
                )
            )
        );
    }

    /**
     * Affectation du thermostat aux deux commandes de température de la zone 1.
     */
    public function applyWidgetTemplates() {
        $showWidget = (int) $this->getConfiguration('showWidget', 1) === 1;

        foreach (array('zone_1_temperature', 'zone_1_consigne_regulation') as $logicalId) {
            $cmd = $this->getCmd(null, $logicalId);
            if (is_object($cmd)) {
                $template = $showWidget
                    ? 'frisquetConnect::frisquet'
                    : 'core::default';

                $cmd->setTemplate('dashboard', $template);
                $cmd->save();
            }
        }
    }

    public static $_encryptConfigKey = array('password');

    public static function preConfig_password($_value) {
        return $_value;
    }
    /**
     * Récupération sécurisée du mot de passe Frisquet.
     * Le mot de passe est déchiffré uniquement en mémoire.
     */
    public function getFrisquetPassword() {

        $encryptedPassword = $this->getConfiguration('password');

        if (!is_string($encryptedPassword) || $encryptedPassword === '') {
            throw new Exception('Mot de passe Frisquet non renseigné.');
        }

        $decryptedPayload = utils::decrypt($encryptedPassword);

        if (
            !is_string($decryptedPayload) ||
            strpos($decryptedPayload, 'frisquet-password:') !== 0
        ) {
            throw new Exception('Format du mot de passe Frisquet invalide.');
        }

        $encodedPassword = substr(
            $decryptedPayload,
            strlen('frisquet-password:')
        );

        $password = base64_decode($encodedPassword, true);

        if ($password === false || $password === '') {
            throw new Exception('Impossible de décoder le mot de passe Frisquet.');
        }

        unset($encryptedPassword, $decryptedPayload, $encodedPassword);

        return $password;
    }
    /**
     * Dimension initiale du widget Frisquet à la création.
     */
    public function preInsert() {
        if ($this->getDisplay('width', 'auto') === 'auto') {
            $this->setDisplay('width', '640px');
        }
        if ($this->getDisplay('height', 'auto') === 'auto') {
            $this->setDisplay('height', '410px');
        }
    }

    /**
     * Création des commandes de base à l'enregistrement.
     */
    public function postSave() {

        log::add('frisquetConnect', 'info',
            'Équipement Frisquet enregistré : ' . $this->getName()
        );

        $this->createBaseCommands();
        $this->createZoneCommands(1);
        $this->configureBurnerStatusListener();

        if ($this->getIsEnable()) {
            $this->updateBurnerStatus();
            $this->updateOutdoorTemperature();
            $this->updateHeatingWaterTemperature();
        }

        $id = $this->getId();
        $nextRefreshKey = 'cron_next_refresh_' . $id;
        $enabledStateKey = 'cron_was_enabled_' . $id;
        $fingerprintKey = 'api_success_fingerprint_' . $id;

        if (!$this->getIsEnable()) {
            config::save($nextRefreshKey, 0, 'frisquetConnect');
            config::save($enabledStateKey, 0, 'frisquetConnect');
            return;
        }

        $email = trim((string) $this->getConfiguration('email', ''));
        $storedPassword = $this->getConfiguration('password', '');
        $fingerprint = null;

        // Empreinte calculée à partir du mot de passe déjà chiffré par Jeedom.
        if (
            $email !== '' &&
            filter_var($email, FILTER_VALIDATE_EMAIL) &&
            is_string($storedPassword) &&
            $storedPassword !== ''
        ) {
            $siteIndex = $this->getConfiguration('siteIndex', 0);

            $fingerprint = hash(
                'sha256',
                strtolower($email) . "\0" .
                $storedPassword . "\0" .
                (string) $siteIndex
            );
        }

        $lastFingerprint = (string) config::byKey(
            $fingerprintKey,
            'frisquetConnect',
            ''
        );

        $authenticationStatusCmd = $this->getCmd(null, 'authentication_status');
        $lastAuthenticationStatus = $authenticationStatusCmd
            ? (string) $authenticationStatusCmd->execCmd()
            : '';

        // Première connexion, identifiants modifiés ou dernière authentification en échec.
        if (
            $fingerprint === null ||
            $lastFingerprint === '' ||
            !hash_equals($lastFingerprint, $fingerprint) ||
            $lastAuthenticationStatus !== 'Identifiants acceptés — actualisation réussie.'
        ) {
            try {
                $this->refreshFromApi();

                if ($fingerprint !== null) {
                    config::save($fingerprintKey, $fingerprint, 'frisquetConnect');
                }

                log::add('frisquetConnect', 'info',
                    'Connexion initiale Frisquet réussie pour ' . $this->getName()
                );

            } catch (Throwable $e) {
                // Aucun succès mémorisé : une prochaine sauvegarde réessaiera.
                log::add('frisquetConnect', 'error',
                    'Échec de la connexion initiale Frisquet pour ' .
                    $this->getName() . ' : ' . $e->getMessage()
                );
            }
        }

        // On conserve le comportement actuel du cycle automatique.
        if (
            $email === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !is_string($storedPassword) ||
            $storedPassword === ''
        ) {
            config::save($nextRefreshKey, 0, 'frisquetConnect');
            config::save($enabledStateKey, 0, 'frisquetConnect');
            return;
        }

        $wasEnabled = (int) config::byKey($enabledStateKey, 'frisquetConnect', 0);
        $nextRefresh = (int) config::byKey($nextRefreshKey, 'frisquetConnect', 0);

        if ($wasEnabled !== 1 || $nextRefresh === 0) {
            config::save($nextRefreshKey, time() + 900, 'frisquetConnect');

            log::add('frisquetConnect', 'info',
                'Cycle automatique démarré pour ' . $this->getName() .
                ' : première actualisation dans 15 minutes.'
            );
        }

        config::save($enabledStateKey, 1, 'frisquetConnect');
    }

    /**
     * Création ou mise à jour du listener de l'état du brûleur.
     */
    public function configureBurnerStatusListener() {

        $option = array(
            'eqLogic_id' => (int) $this->getId(),
            'background' => false
        );

        $listener = listener::byClassAndFunction(
            __CLASS__,
            'eventBurnerStatusChanged',
            $option
        );

        $sourceCmdId = (int) $this->getConfiguration('burnerStatusCmdId', 0);
        $sourceCmd = $sourceCmdId > 0 ? cmd::byId($sourceCmdId) : null;

        $sourceEqLogic = is_object($sourceCmd)
            ? eqLogic::byId($sourceCmd->getEqLogic_id())
            : null;

        $valid = (
            $this->getIsEnable() &&
            is_object($sourceCmd) &&
            $sourceCmd->getType() === 'info' &&
            $sourceCmd->getSubType() === 'binary' &&
            is_object($sourceEqLogic) &&
            $sourceEqLogic->getIsEnable()
        );

        if (!$valid) {
            if (is_object($listener)) {
                $listener->remove();
            }
            return false;
        }

        if (!is_object($listener)) {
            $listener = new listener();
        }

        $listener->setClass(__CLASS__);
        $listener->setFunction('eventBurnerStatusChanged');
        $listener->setOption($option);
        $listener->emptyEvent();
        $listener->addEvent($sourceCmdId);
        $listener->save();

        return true;
    }

    /**
     * Appelée par Jeedom à chaque événement de la commande source.
     */
    public static function eventBurnerStatusChanged($_options) {

        $eqLogicId = isset($_options['eqLogic_id'])
            ? (int) $_options['eqLogic_id']
            : 0;

        if ($eqLogicId <= 0) {
            return;
        }

        $eq = eqLogic::byId($eqLogicId);

        if (!is_object($eq) || !$eq->getIsEnable()) {
            return;
        }

        $eq->updateBurnerStatus();
    }

    /**
     * Suppression du listener lorsque l'équipement Frisquet est supprimé.
     */
    public function preRemove() {

        $option = array(
            'eqLogic_id' => (int) $this->getId(),
            'background' => false
        );

        $listener = listener::byClassAndFunction(
            __CLASS__,
            'eventBurnerStatusChanged',
            $option
        );

        if (is_object($listener)) {
            $listener->remove();
        }
    }

    /**
     * Création ou récupération d'une commande information.
     */
    public function createInfoCmd(
        $logicalId,
        $name,
        $subType = 'string',
        $unit = '',
        $historized = 0
    ) {

        $cmd = $this->getCmd(null, $logicalId);

        $isNew = !is_object($cmd);

        if ($isNew) {
            $cmd = new frisquetConnectCmd();
            $cmd->setLogicalId($logicalId);
            $cmd->setEqLogic_id($this->getId());
            $cmd->setType('info');
            $cmd->setIsVisible(in_array(
                $logicalId,
                array('zone_1_temperature', 'zone_1_consigne_regulation'),
                true
            ) ? 1 : 0);
        }

        $cmd->setName($name);
        $cmd->setSubType($subType);

        if ($isNew) {
            $cmd->setIsHistorized($historized);
        }

        if ($unit !== '') {
            $cmd->setUnite($unit);
        }

        $cmd->save();

        return $cmd;
    }

    /**
     * Création ou récupération d'une commande d'action.
     * Les actions restent masquées tant que leur exécution sécurisée
     * n'est pas entièrement implémentée.
     */
    public function createActionCmd($logicalId, $name, $subType = 'other') {

        $cmd = $this->getCmd(null, $logicalId);
        $isNew = !is_object($cmd);

        if ($isNew) {
            $cmd = new frisquetConnectCmd();
            $cmd->setLogicalId($logicalId);
            $cmd->setEqLogic_id($this->getId());
            $cmd->setType('action');
            $cmd->setIsVisible(0);
        }

        $cmd->setSubType($subType);
        $cmd->setName($name);

        // Les actions Boost sont réservées aux scénarios : elles restent masquées.
        if (preg_match('/^zone_[1-9][0-9]*_boost_(activer|desactiver)$/D', $logicalId)) {
            $cmd->setIsVisible(0);
        }

        $cmd->save();

        return $cmd;
    }

    /**
     * Commandes générales de l'installation.
     */
    public function createBaseCommands() {

        $commands = array(
            array('site_name', 'Nom de l’installation', 'string', '', 0),
            array('boiler_id', 'Identifiant chaudière', 'string', '', 0),
            array('boiler_model', 'Modèle chaudière', 'string', '', 0),
            array('boiler_range', 'Gamme chaudière', 'string', '', 0),
            array('boiler_power', 'Puissance chaudière', 'numeric', 'kW', 0),
            array('visualisation_marche_bruleur', 'Visualisation marche brûleur', 'binary', '', 0),
            array('outdoor_temperature', 'Température extérieure', 'numeric', '°C', 1),
            array('heating_water_temperature', 'Température eau de chauffage', 'numeric', '°C', 1),
            array('boiler_standby', 'Chaudière en veille', 'binary', '', 0),
            array('boiler_auto_mode', 'Fonctionnement automatique', 'binary', '', 0),
            array('timezone', 'Fuseau horaire', 'string', '', 0),
            array('holidays', 'Mode vacances', 'binary', '', 0),
            array('alarms_present', 'Alerte chaudière présente', 'binary', '', 0),
            array('alarms_json', 'Liste des alertes', 'string', '', 0),
            array('ecs_mode', 'Mode eau chaude sanitaire', 'string', '', 0),
            array('consumption_heating', 'Consommation chauffage - cumul historique', 'numeric', 'kWh', 1),
            array('consumption_dhw', 'Consommation eau chaude - cumul historique', 'numeric', 'kWh', 1),
            array('consumption_heating_monthly', 'Consommation chauffage mensuelle', 'numeric', 'kWh', 1),
            array('consumption_heating_yearly', 'Consommation chauffage annuelle', 'numeric', 'kWh', 1),
            array('consumption_dhw_monthly', 'Consommation eau chaude mensuelle', 'numeric', 'kWh', 1),
            array('consumption_dhw_yearly', 'Consommation eau chaude annuelle', 'numeric', 'kWh', 1),
            array('last_update', 'Dernière remontée chaudière', 'string', '', 0),
            array('last_connection', 'Dernière connexion au site Frisquet', 'string', '', 0),
            array('authentication_status', 'État authentification Frisquet', 'string', '', 0),
            array('installation_json', 'Données générales chaudière JSON', 'string', '', 0),
            array('consumption_json', 'Données consommations JSON', 'string', '', 0)
        );

        foreach ($commands as $command) {
            $this->createInfoCmd(
                $command[0],
                $command[1],
                $command[2],
                $command[3],
                $command[4]
            );
        }

        // Suppression de l'ancienne commande devenue inutile.
        $ancienneCommande = $this->getCmd(null, 'temperature_eau_chauffage');
        if (is_object($ancienneCommande)) {
            $ancienneCommande->remove();
        }
    }

    /**
     * Création des commandes d'une zone de chauffage.
     */
    public function createZoneCommands($zoneNumber, $zoneName = '') {

        $prefix = 'zone_' . intval($zoneNumber) . '_';

        if ($zoneName === '') {
            $zoneName = 'Zone ' . intval($zoneNumber);
        }

        $commands = array(
            array('temperature', 'Température ambiante', 'numeric', '°C', 1),
            array('consigne_confort', 'Consigne confort', 'numeric', '°C', 1),
            array('consigne_reduit', 'Consigne réduit', 'numeric', '°C', 1),
            array('consigne_hors_gel', 'Consigne hors-gel', 'numeric', '°C', 1),
            array('consigne_regulation', 'Température cible appliquée (CAMB)', 'numeric', '°C', 1),
            array('consigne_actuelle', 'Consigne actuelle', 'numeric', '°C', 1),
            array('mode', 'Mode de fonctionnement', 'numeric', '', 0),
            array('selecteur', 'Sélecteur de fonctionnement', 'numeric', '', 0),
            array('mode_chauffage', 'Mode de chauffage', 'string', '', 0),
            array('derogation', 'Dérogation active', 'binary', '', 0),
            array('boost', 'Boost actif', 'binary', '', 0),
            array('boost_disponible', 'Boost disponible', 'binary', '', 0),
            array('nom', 'Nom de la zone', 'string', '', 0),
            array('programmation_json', 'Programmation de la zone JSON', 'string', '', 0),
            array('programmation_horaires', 'Programmation hebdomadaire Confort', 'string', '', 0),
            array('caracteristiques_json', 'Caractéristiques de la zone JSON', 'string', '', 0),
            array('zone_json', 'Données complètes de la zone JSON', 'string', '', 0)
        );

        foreach ($commands as $command) {
            $this->createInfoCmd(
                $prefix . $command[0],
                $zoneName . ' - ' . $command[1],
                $command[2],
                $command[3],
                $command[4]
            );
        }

        // Commandes d'action par zone.
        $actions = array(
            array('mode_auto', 'Automatique'),
            array('mode_confort', 'Confort permanent'),
            array('mode_reduit', 'Réduit permanent'),
            array('mode_hors_gel', 'Hors gel permanent'),
            array('derogation_confort', 'Dérogation Confort'),
            array('derogation_reduit', 'Dérogation Réduit'),
            array('derogation_annuler', 'Annuler la dérogation'),
            array('boost_activer', 'Activer le Boost'),
            array('boost_desactiver', 'Désactiver le Boost'),
            array('confort_plus', 'Consigne Confort +'),
            array('confort_moins', 'Consigne Confort -'),
            array('reduit_plus', 'Consigne Réduit +'),
            array('reduit_moins', 'Consigne Réduit -'),
            array('hors_gel_plus', 'Consigne Hors gel +'),
            array('hors_gel_moins', 'Consigne Hors gel -'),
            array('valider', 'Valider la modification'),
            array('programmation_jour', 'Envoyer une journée', 'message')
        );

        foreach ($actions as $action) {
            $this->createActionCmd(
                $prefix . $action[0],
                $zoneName . ' - ' . $action[1],
                $action[2] ?? 'other'
            );
        }

        // Suppression des anciennes commandes Boost et ECS secondaires.
        foreach (array(
            'ecs_modes_json',
            'ecs_json'
        ) as $obsolete) {
            $ancienneCommande = $this->getCmd(null, $prefix . $obsolete);
            if (is_object($ancienneCommande)) {
                $ancienneCommande->remove();
            }
        }

        if (intval($zoneNumber) === 1) {
            // Suppression des anciennes commandes ECS secondaires.
            foreach (array('ecs_modes_json', 'ecs_json') as $obsolete) {
                $ancienneCommande = $this->getCmd(null, $obsolete);
                if (is_object($ancienneCommande)) {
                    $ancienneCommande->remove();
                }
            }

            $this->applyWidgetTemplates();
        }
    }

    /**
     * Conversion des températures Frisquet en degrés Celsius.
     * Les valeurs API sont exprimées en dixièmes de degré.
     */
    private function convertTemperature($value) {

        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return floatval($value) / 10;
    }

    /**
     * Suppression récursive des informations sensibles
     * avant conservation des données JSON.
     */
    private function cleanSensitiveData($data) {

        if (!is_array($data)) {
            return $data;
        }

        $clean = array();

        $forbidden = array(
            'token',
            'password',
            'mot_de_passe',
            'email',
            'emails_alerte',
            'telephones_alerte',
            'code_postal'
        );

        foreach ($data as $key => $value) {

            if (in_array(strtolower((string) $key), $forbidden, true)) {
                continue;
            }

            $clean[$key] = $this->cleanSensitiveData($value);
        }

        return $clean;
    }

    /**
     * Conversion en JSON lisible.
     */
    private function toJson($data) {

        $data = $this->cleanSensitiveData($data);

        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return ($json !== false) ? $json : '{}';
    }

    /**
     * Mise à jour d'une commande si une valeur est disponible.
     */
    private function updateInfo($logicalId, $value) {

        if ($value === null) {
            return;
        }

        $this->checkAndUpdateCmd($logicalId, $value);
    }

    /**
     * Conversion de la programmation hebdomadaire en horaires Confort.
     */

    /**
     * Lecture locale de l'état du brûleur depuis une commande Jeedom binaire.
     * Cette lecture est indépendante de la connexion Frisquet.
     */
    public function updateBurnerStatus() {

        $state = 0;

        try {
            $sourceCmdId = (int) $this->getConfiguration('burnerStatusCmdId', 0);

            if ($sourceCmdId > 0) {
                $sourceCmd = cmd::byId($sourceCmdId);

                if (
                    is_object($sourceCmd) &&
                    $sourceCmd->getType() === 'info' &&
                    $sourceCmd->getSubType() === 'binary'
                ) {
                    $sourceEqLogic = eqLogic::byId($sourceCmd->getEqLogic_id());

                    if (is_object($sourceEqLogic) && $sourceEqLogic->getIsEnable()) {
                        $value = $sourceCmd->execCmd();

                        if (is_numeric($value) && ((float) $value === 0.0 || (float) $value === 1.0)) {
                            $state = (int) $value;
                        }
                    }
                }
            }

            $this->updateInfo('visualisation_marche_bruleur', $state);
            return true;

        } catch (Throwable $e) {
            $this->updateInfo('visualisation_marche_bruleur', 0);

            log::add(
                'frisquetConnect',
                'warning',
                'Lecture de la commande de visualisation du brûleur impossible pour ' .
                $this->getName() . ' : ' . $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Lecture locale de la température extérieure.
     * Cette méthode ne réalise aucune connexion au service Frisquet.
     */
    public function updateOutdoorTemperature() {

        try {
            $sourceCmdId = (int) $this->getConfiguration('outdoorTemperatureCmdId', 0);

            if ($sourceCmdId <= 0) {
                return false;
            }

            $sourceCmd = cmd::byId($sourceCmdId);

            if (
                !is_object($sourceCmd) ||
                $sourceCmd->getType() !== 'info' ||
                $sourceCmd->getSubType() !== 'numeric'
            ) {
                return false;
            }

            $sourceEqLogic = eqLogic::byId($sourceCmd->getEqLogic_id());

            if (
                !is_object($sourceEqLogic) ||
                !$sourceEqLogic->getIsEnable()
            ) {
                return false;
            }

            $value = $sourceCmd->execCmd();

            if (!is_numeric($value) || !is_finite((float) $value)) {
                return false;
            }

            $this->updateInfo(
                'outdoor_temperature',
                (float) $value
            );

            return true;

        } catch (Throwable $e) {
            log::add(
                'frisquetConnect',
                'warning',
                'Lecture du capteur local de température extérieure impossible pour ' .
                $this->getName() . ' : ' . $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Lecture locale de la température d'eau de chauffage.
     * Cette méthode ne réalise aucune connexion au service Frisquet.
     */
    public function updateHeatingWaterTemperature() {

        try {
            $sourceCmdId = (int) $this->getConfiguration('heatingWaterTemperatureCmdId', 0);

            if ($sourceCmdId <= 0) {
                return false;
            }

            $sourceCmd = cmd::byId($sourceCmdId);

            if (
                !is_object($sourceCmd) ||
                $sourceCmd->getType() !== 'info' ||
                $sourceCmd->getSubType() !== 'numeric'
            ) {
                return false;
            }

            $sourceEqLogic = eqLogic::byId($sourceCmd->getEqLogic_id());

            if (
                !is_object($sourceEqLogic) ||
                !$sourceEqLogic->getIsEnable()
            ) {
                return false;
            }

            $value = $sourceCmd->execCmd();

            if (!is_numeric($value) || !is_finite((float) $value)) {
                return false;
            }

            $this->updateInfo(
                'heating_water_temperature',
                (float) $value
            );

            return true;

        } catch (Throwable $e) {
            log::add(
                'frisquetConnect',
                'warning',
                'Lecture du capteur local de température d’eau impossible pour ' .
                $this->getName() . ' : ' . $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Récupération complète des données Frisquet en lecture seule.
     *
     * Cette méthode est appelée lors de la première configuration
     * de l'équipement et périodiquement par cron15().
     */
    /**
     * Conversion de la programmation hebdomadaire en horaires Confort.
     */
    private function formatWeeklySchedule($programming) {

        $days = array(
            0 => 'Dimanche',
            1 => 'Lundi',
            2 => 'Mardi',
            3 => 'Mercredi',
            4 => 'Jeudi',
            5 => 'Vendredi',
            6 => 'Samedi'
        );

        if (!is_array($programming)) {
            return '';
        }

        $result = array();

        foreach ($programming as $dayData) {
            if (!is_array($dayData) || !isset($dayData['jour']) || !isset($dayData['plages']) || !is_array($dayData['plages'])) {
                continue;
            }

            $day = (int) $dayData['jour'];
            if (!isset($days[$day])) {
                continue;
            }

            $slots = $dayData['plages'];
            $start = null;
            $periods = array();

            for ($n = 0; $n <= 48; $n++) {
                $state = ($n < 48 && isset($slots[$n])) ? (int) $slots[$n] : 0;

                if ($state === 1 && $start === null) {
                    $start = $n;
                }

                if ($state !== 1 && $start !== null) {
                    $periods[] = sprintf(
                        '%02d:%02d-%02d:%02d',
                        intdiv($start, 2),
                        ($start % 2) * 30,
                        intdiv($n, 2),
                        ($n % 2) * 30
                    );
                    $start = null;
                }
            }

            $horaires = empty($periods) ? 'Aucune plage Confort' : implode(', ', $periods);
            $result[] = $days[$day] . ' : ' . $horaires;
        }

        return implode("\n", $result);
    }

    /**
     * Authentifie le compte et transmet un ordre Frisquet.
     * Cette méthode n'est appelée par aucune commande pour le moment.
     */
    public function sendFrisquetOrder($key, $value) {

        if (!$this->getIsEnable()) {
            throw new Exception('Équipement Frisquet désactivé.');
        }

        if (!is_string($key) || trim($key) !== $key) {
            throw new Exception('Clé Frisquet invalide.');
        }

        $isProgrammeOrder = preg_match('/^PROGRAMME_Z[1-9][0-9]*$/D', $key) === 1;
        $orderValue = null;

        if ($isProgrammeOrder) {
            if (!is_string($value) || trim($value) === '') {
                throw new Exception('Planning hebdomadaire invalide.');
            }

            $programme = json_decode($value, true);

            if (
                json_last_error() !== JSON_ERROR_NONE ||
                !is_array($programme) ||
                !array_is_list($programme) ||
                count($programme) !== 7
            ) {
                throw new Exception('Le planning doit contenir exactement 7 jours.');
            }

            $joursValides = array();

            foreach ($programme as $jour) {
                if (
                    !is_array($jour) ||
                    count($jour) !== 2 ||
                    !array_key_exists('jour', $jour) ||
                    !array_key_exists('plages', $jour) ||
                    !is_int($jour['jour']) ||
                    $jour['jour'] < 0 ||
                    $jour['jour'] > 6 ||
                    !is_array($jour['plages']) ||
                    !array_is_list($jour['plages']) ||
                    count($jour['plages']) !== 48
                ) {
                    throw new Exception('Structure ou nombre de créneaux invalide.');
                }

                if (array_key_exists($jour['jour'], $joursValides)) {
                    throw new Exception('Jour présent plusieurs fois dans le planning.');
                }

                foreach ($jour['plages'] as $creneau) {
                    if (!is_int($creneau) || !in_array($creneau, array(0, 1), true)) {
                        throw new Exception('Créneau invalide : seules les valeurs 0 et 1 sont autorisées.');
                    }
                }

                $joursValides[$jour['jour']] = array(
                    'jour' => $jour['jour'],
                    'plages' => $jour['plages']
                );
            }

            if (count($joursValides) !== 7) {
                throw new Exception('Un ou plusieurs jours sont absents du planning.');
            }

            ksort($joursValides);
            $orderValue = json_encode(
                array_values($joursValides),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            if (!is_string($orderValue)) {
                throw new Exception('Impossible de préparer le planning JSON.');
            }

        } else {
            if (is_int($value)) {
                $numericValue = $value;
            } elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value)) {
                $numericValue = (int) $value;
            } else {
                throw new Exception('Valeur d’ordre invalide.');
            }

            if ($key === 'MODE_DERO') {
                if (!in_array($numericValue, array(0, 6, 7), true)) {
                    throw new Exception('Valeur de dérogation interdite.');
                }
            } elseif (preg_match('/^SELECTEUR_Z[1-9][0-9]*$/D', $key)) {
                if (!in_array($numericValue, array(5, 6, 7, 8), true)) {
                    throw new Exception('Valeur de mode chauffage interdite.');
                }
            } elseif (preg_match('/^ACTIVITE_BOOST_Z[1-9][0-9]*$/D', $key)) {
                if (!in_array($numericValue, array(0, 1), true)) {
                    throw new Exception('Valeur Boost interdite.');
                }
            } elseif (preg_match('/^CONS_(CONF|RED|HG)_Z[1-9][0-9]*$/D', $key)) {
                if ($numericValue < 50 || $numericValue > 300) {
                    throw new Exception('Consigne hors limites (5 à 30 °C).');
                }
            } else {
                throw new Exception('Clé d’ordre Frisquet non autorisée.');
            }

            $orderValue = $numericValue;
        }

        $email = null;
        $password = null;
        $authData = null;
        $authInfo = null;
        $token = null;
        $boilerId = null;

        try {
            $email = trim((string) $this->getConfiguration('email'));
            $siteIndex = $this->getConfiguration('siteIndex', 0);

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Adresse e-mail Frisquet absente ou invalide.');
            }

            if (is_string($siteIndex) && ctype_digit($siteIndex)) {
                $siteIndex = (int) $siteIndex;
            }
            if (!is_int($siteIndex) || $siteIndex < 0) {
                throw new Exception('Index du site Frisquet invalide.');
            }

            $password = $this->getFrisquetPassword();
            if (!is_string($password) || $password === '') {
                throw new Exception('Mot de passe Frisquet absent.');
            }

            $authData = frisquetConnectApi::authenticate($email, $password);
            $authInfo = frisquetConnectApi::getAuthenticationInfo(
                $authData,
                $siteIndex
            );

            $token = $authInfo['token'];
            $boilerId = $authInfo['identifiant_chaudiere'];

            $result = frisquetConnectApi::sendOrderAndConfirm(
                $boilerId,
                $token,
                $key,
                $orderValue,
                20
            );

            if (
                $isProgrammeOrder &&
                is_array($result) &&
                ($result['api_accepted'] ?? false) === true
            ) {
                preg_match('/^PROGRAMME_Z([1-9][0-9]*)$/D', $key, $matches);

                $this->updateInfo(
                    'zone_' . $matches[1] . '_programmation_json',
                    $orderValue
                );
            }

            return $result;

        } finally {
            unset(
                $password,
                $authData,
                $authInfo,
                $token,
                $boilerId,
                $email
            );
        }
    }
    public function refreshFromApi() {

        // Les températures locales sont lues même si l'API Frisquet est indisponible.
        $this->updateBurnerStatus();
        $this->updateOutdoorTemperature();
        $this->updateHeatingWaterTemperature();

        $email = '';
        $password = null;
        $authData = null;
        $authInfo = null;
        $token = null;
        $boilerId = null;
        $boilerData = null;
        $consumptionData = null;

        try {
            $this->updateInfo('authentication_status', 'Vérification en cours...');

            $email = trim((string) $this->getConfiguration('email', ''));

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Adresse e-mail Frisquet absente ou invalide.');
            }

            $siteIndex = $this->getConfiguration('siteIndex', 0);

            if (
                !is_scalar($siteIndex) ||
                filter_var($siteIndex, FILTER_VALIDATE_INT) === false ||
                (int) $siteIndex < 0
            ) {
                throw new Exception('Index du site Frisquet invalide.');
            }

            $password = $this->getFrisquetPassword();

            $authData = frisquetConnectApi::authenticate($email, $password);

            $authInfo = frisquetConnectApi::getAuthenticationInfo(
                $authData,
                (int) $siteIndex
            );

            $token = $authInfo['token'];
            $boilerId = $authInfo['identifiant_chaudiere'];

            $boilerData = frisquetConnectApi::getBoilerState(
                $boilerId,
                $token
            );

            $consumptionData = frisquetConnectApi::getConsumption(
                $boilerId,
                $token
            );

            $this->updateFromApiData($boilerData, $consumptionData);

            $this->updateInfo(
                'last_connection',
                date('d/m/Y à H:i:s')
            );

            $this->updateInfo(
                'authentication_status',
                'Identifiants acceptés — actualisation réussie.'
            );

        } catch (Throwable $e) {

            $error = $e->getMessage();

            if (
                strpos($error, 'Authentification Frisquet') !== false &&
                strpos($error, 'HTTP 403') !== false
            ) {
                $status = 'Identifiants refusés — HTTP 403.';
            } elseif (
                strpos($error, 'Authentification Frisquet') !== false &&
                strpos($error, 'HTTP 401') !== false
            ) {
                $status = 'Authentification refusée — HTTP 401.';
            } elseif (strpos($error, 'Adresse e-mail Frisquet') !== false) {
                $status = 'Adresse e-mail absente ou invalide.';
            } elseif (strpos($error, 'Index du site Frisquet') !== false) {
                $status = 'Configuration de site invalide.';
            } else {
                $status = 'Erreur de connexion ou de récupération des données.';
            }

            $this->updateInfo('authentication_status', $status);

            throw $e;

        } finally {
            unset(
                $password,
                $authData,
                $authInfo,
                $token,
                $boilerId,
                $boilerData,
                $consumptionData,
                $email
            );
        }
    }

    /**
     * Intégration locale des données reçues de l'API.
     *
     * Cette méthode ne réalise aucune connexion réseau.
     */
    public function updateFromApiData($data, $consumption = null) {

        if (!is_array($data)) {
            throw new Exception('Données Frisquet invalides.');
        }

        // Informations générales
        $this->updateInfo('site_name', $data['nom'] ?? null);
        $this->updateInfo(
            'boiler_id',
            $data['identifiant_chaudiere'] ?? null
        );
        $this->updateInfo('timezone', $data['timezone'] ?? null);

        // Température extérieure API : priorité à la valeur Frisquet valide.
        // T_EXT est exprimé en dixièmes de degré Celsius.
        $environment = $data['environnement'] ?? array();
        if (
            is_array($environment) &&
            array_key_exists('T_EXT', $environment) &&
            is_numeric($environment['T_EXT']) &&
            is_finite((float) $environment['T_EXT'])
        ) {
            $this->updateInfo(
                'outdoor_temperature',
                (float) $environment['T_EXT'] / 10
            );
        }

        // État général de la chaudière
        $siteCharacteristics = $data['carac_site'] ?? array();

        if (is_array($siteCharacteristics)) {
            if (array_key_exists('CHAUDIERE_EN_VEILLE', $siteCharacteristics)) {
                $this->updateInfo(
                    'boiler_standby',
                    (int) (bool) $siteCharacteristics['CHAUDIERE_EN_VEILLE']
                );
            }

            if (array_key_exists('AUTO_MANU', $siteCharacteristics)) {
                $this->updateInfo(
                    'boiler_auto_mode',
                    (int) (bool) $siteCharacteristics['AUTO_MANU']
                );
            }
        }

        // Informations produit
        if (isset($data['produit']) && is_array($data['produit'])) {

            $product = $data['produit'];

            $this->updateInfo('boiler_model', $product['chaudiere'] ?? null);
            $this->updateInfo('boiler_range', $product['gamme'] ?? null);

            if (isset($product['puissance'])) {
                $this->updateInfo(
                    'boiler_power',
                    $product['puissance']
                );
            }
        }

        // Vacances
        if (isset($data['vacances']['MODE_VACANCES'])) {
            $this->updateInfo(
                'holidays',
                (int) (bool) $data['vacances']['MODE_VACANCES']
            );
        }

        // Alertes : ne mettre à jour que si l'API fournit explicitement le champ.
        if (array_key_exists('alarmes', $data) && is_array($data['alarmes'])) {
            $alarms = $data['alarmes'];

            $this->updateInfo(
                'alarms_present',
                count($alarms) > 0 ? 1 : 0
            );

            $this->updateInfo(
                'alarms_json',
                $this->toJson($alarms)
            );
        }

        // Informations ECS : conserver les dernières valeurs si les champs sont absents.
        if (isset($data['ecs']) && is_array($data['ecs'])) {
            $ecs = $data['ecs'];

            $ecsMode = $ecs['MODE_ECS'] ?? $ecs['MODE_ECS_PAC'] ?? null;

            // L'API peut fournir MODE_ECS sous forme de tableau ou d'objet.
            if (is_object($ecsMode)) {
                $ecsMode = (array) $ecsMode;
            }

            if (is_array($ecsMode)) {
                $ecsModeId = isset($ecsMode['id']) ? (int) $ecsMode['id'] : null;

                switch ($ecsModeId) {
                    case 0:
                        $ecsModeLabel = 'Max';
                        break;
                    case 1:
                        $ecsModeLabel = 'Eco';
                        break;
                    case 2:
                        $ecsModeLabel = 'Eco Timer';
                        break;
                    case 5:
                        $ecsModeLabel = 'Stop';
                        break;
                    default:
                        $ecsModeLabel = $ecsMode['nom'] ?? null;
                        break;
                }

                $ecsMode = $ecsModeLabel;
            }

            if (is_scalar($ecsMode) && $ecsMode !== '') {
                $this->updateInfo('ecs_mode', $ecsMode);
            }

        }


        // Date de dernière remontée : conversion du timestamp en date lisible.
        $lastUpdate = $data['date_derniere_remontee'] ?? null;

        if (is_numeric($lastUpdate) && (int) $lastUpdate > 0) {
            $date = new DateTimeImmutable('@' . (int) $lastUpdate);
            $timezone = new DateTimeZone(config::byKey('timezone', 'core', 'Europe/Paris'));
            $lastUpdate = $date->setTimezone($timezone)->format('d/m/Y à H:i:s');
        }

        $this->updateInfo('last_update', $lastUpdate);

        // Zones de chauffage
        $zones = $data['zones'] ?? array();

        if (is_array($zones)) {

            foreach ($zones as $index => $zone) {

                if (!is_array($zone)) {
                    continue;
                }
// Fusion des caractéristiques de chauffage dans les données de la zone
if (isset($zone['carac_zone']) && is_array($zone['carac_zone'])) {
    $zone = array_merge($zone['carac_zone'], $zone);
}

                $zoneNumber = intval($zone['numero'] ?? ($index + 1));

                if ($zoneNumber < 1) {
                    continue;
                }

                $zoneName = $zone['nom'] ?? ('Zone ' . $zoneNumber);

                $this->createZoneCommands($zoneNumber, $zoneName);

                $prefix = 'zone_' . $zoneNumber . '_';

                $this->updateInfo(
                    $prefix . 'nom',
                    $zoneName
                );

                $this->updateInfo(
                    $prefix . 'temperature',
                    $this->convertTemperature($zone['TAMB'] ?? null)
                );

                $this->updateInfo(
                    $prefix . 'consigne_confort',
                    $this->convertTemperature($zone['CONS_CONF'] ?? null)
                );

                $this->updateInfo(
                    $prefix . 'consigne_reduit',
                    $this->convertTemperature($zone['CONS_RED'] ?? null)
                );

                $this->updateInfo(
                    $prefix . 'consigne_hors_gel',
                    $this->convertTemperature($zone['CONS_HG'] ?? null)
                );

                // CAMB : température cible appliquée par la chaudière (dixièmes de degré).
                $this->updateInfo(
                    $prefix . 'consigne_regulation',
                    $this->convertTemperature($zone['CAMB'] ?? null)
                );

                $this->updateInfo(
                    $prefix . 'mode',
                    $zone['MODE'] ?? null
                );

                $this->updateInfo(
                    $prefix . 'selecteur',
                    $zone['SELECTEUR'] ?? null
                );

                // Mode de chauffage lisible : automatique ou permanent.
                $modeChauffage = null;
                $mode = isset($zone['MODE']) ? (int) $zone['MODE'] : null;
                $selecteur = isset($zone['SELECTEUR']) ? (int) $zone['SELECTEUR'] : null;

                if ($selecteur === 5) {
                    if ($mode === 6) {
                        $modeChauffage = 'Confort';
                    } elseif ($mode === 7) {
                        $modeChauffage = 'Réduit';
                    }
                } elseif ($selecteur === 6) {
                    $modeChauffage = 'Confort permanent';
                } elseif ($selecteur === 7) {
                    $modeChauffage = 'Réduit permanent';
                } elseif ($selecteur === 8) {
                    $modeChauffage = 'Hors gel';
                }

                $this->updateInfo(
                    $prefix . 'mode_chauffage',
                    $modeChauffage
                );

                $this->updateInfo(
                    $prefix . 'derogation',
                    isset($zone['DERO'])
                        ? (int) (bool) $zone['DERO']
                        : null
                );

                $this->updateInfo(
                    $prefix . 'boost',
                    isset($zone['ACTIVITE_BOOST'])
                        ? (int) (bool) $zone['ACTIVITE_BOOST']
                        : null
                );

                $this->updateInfo(
                    $prefix . 'boost_disponible',
                    isset($zone['boost_disponible'])
                        ? (int) (bool) $zone['boost_disponible']
                        : null
                );

                // Programmation : conserver les dernières valeurs si elle est absente ou invalide.
                if (isset($zone['programmation']) && is_array($zone['programmation'])) {
                    $this->updateInfo(
                        $prefix . 'programmation_json',
                        $this->toJson($zone['programmation'])
                    );

                    $horaires = $this->formatWeeklySchedule($zone['programmation']);
                    if ($horaires !== '') {
                        $this->updateInfo(
                            $prefix . 'programmation_horaires',
                            $horaires
                        );
                    }
                }

                // Consigne actuelle : valeur correspondant au mode réellement demandé.
                $modeConsigne = null;
                $consigneActuelle = null;

                if ($selecteur === 6) {
                    $modeConsigne = 'confort';
                } elseif ($selecteur === 7) {
                    $modeConsigne = 'reduit';
                } elseif ($selecteur === 8) {
                    $modeConsigne = 'hors_gel';
                } elseif ($selecteur === 5) {
                    $derogationActive = isset($zone['DERO'])
                        && in_array($zone['DERO'], array(true, 1, '1', 'true', 'TRUE'), true);

                    if ($derogationActive) {
                        if ($mode === 6) {
                            $modeConsigne = 'confort';
                        } elseif ($mode === 7) {
                            $modeConsigne = 'reduit';
                        }
                    } elseif (isset($zone['programmation']) && is_array($zone['programmation'])) {
                        $jourActuel = (int) date('w');
                        $creneauActuel = ((int) date('G') * 2)
                            + ((int) date('i') >= 30 ? 1 : 0);

                        foreach ($zone['programmation'] as $jourProgramme) {
                            if (
                                is_array($jourProgramme)
                                && isset($jourProgramme['jour'], $jourProgramme['plages'])
                                && (int) $jourProgramme['jour'] === $jourActuel
                                && is_array($jourProgramme['plages'])
                                && array_key_exists($creneauActuel, $jourProgramme['plages'])
                            ) {
                                $modeConsigne = ((int) $jourProgramme['plages'][$creneauActuel] === 1)
                                    ? 'confort'
                                    : 'reduit';
                                break;
                            }
                        }
                    }
                }

                if ($modeConsigne === 'confort') {
                    $consigneActuelle = $this->convertTemperature($zone['CONS_CONF'] ?? null);
                } elseif ($modeConsigne === 'reduit') {
                    $consigneActuelle = $this->convertTemperature($zone['CONS_RED'] ?? null);
                } elseif ($modeConsigne === 'hors_gel') {
                    $consigneActuelle = $this->convertTemperature($zone['CONS_HG'] ?? null);
                }

                if ($consigneActuelle !== null) {
                    $this->updateInfo($prefix . 'consigne_actuelle', $consigneActuelle);
                }

                // Caractéristiques : ne mettre à jour que si elles sont présentes et valides.
                if (isset($zone['carac_zone']) && is_array($zone['carac_zone'])) {
                    $this->updateInfo(
                        $prefix . 'caracteristiques_json',
                        $this->toJson($zone['carac_zone'])
                    );
                }

                $this->updateInfo(
                    $prefix . 'zone_json',
                    $this->toJson($zone)
                );
            }
        }

        // Données générales conservées sans identifiants sensibles
        $this->updateInfo(
            'installation_json',
            $this->toJson($data)
        );

        // Consommations en kWh : cumul historique, mois courant et année courante.
        if (is_array($consumption)) {

            $now = new DateTime('now', new DateTimeZone('Europe/Paris'));
            $currentYear = (int) $now->format('Y');
            $currentMonth = (int) $now->format('n');

            $consumptionTypes = array(
                'CHF' => array(
                    'total' => 'consumption_heating',
                    'monthly' => 'consumption_heating_monthly',
                    'yearly' => 'consumption_heating_yearly'
                ),
                'SAN' => array(
                    'total' => 'consumption_dhw',
                    'monthly' => 'consumption_dhw_monthly',
                    'yearly' => 'consumption_dhw_yearly'
                )
            );

            foreach ($consumptionTypes as $type => $commands) {

                if (!isset($consumption[$type]) || !is_array($consumption[$type])) {
                    continue;
                }

                $total = 0;
                $monthly = 0;
                $yearly = 0;
                $hasValue = false;
                $hasMonthly = false;
                $hasYearly = false;

                foreach ($consumption[$type] as $entry) {

                    if (!isset($entry['valeur']) || !is_numeric($entry['valeur'])) {
                        continue;
                    }

                    $value = (float) $entry['valeur'];
                    $total += $value;
                    $hasValue = true;

                    if (!isset($entry['mois'], $entry['annee'])
                        || !is_numeric($entry['mois'])
                        || !is_numeric($entry['annee'])) {
                        continue;
                    }

                    $month = (int) $entry['mois'];
                    $year = (int) $entry['annee'];

                    if ($year === $currentYear && $month === $currentMonth) {
                        $monthly += $value;
                        $hasMonthly = true;
                    }

                    if ($year === $currentYear && $month >= 1 && $month <= $currentMonth) {
                        $yearly += $value;
                        $hasYearly = true;
                    }
                }

                if ($hasValue) {
                    $this->updateInfo($commands['total'], $total);
                }

                if ($hasMonthly) {
                    $this->updateInfo($commands['monthly'], $monthly);
                }

                if ($hasYearly) {
                    $this->updateInfo($commands['yearly'], $yearly);
                }
            }

            $this->updateInfo(
                'consumption_json',
                $this->toJson($consumption)
            );
        }
    }

    /**
     * Vérifie les échéances individuelles et actualise chaque équipement
     * toutes les 15 minutes à partir de son propre démarrage de cycle.
     */

    /**
     * Recalcule localement les consignes selon le planning mémorisé.
     * Aucune connexion au serveur Frisquet.
     */
    public function updateCurrentSetpoints() {

        $now = new DateTimeImmutable(
            'now',
            new DateTimeZone('Europe/Paris')
        );

        $jourActuel = (int) $now->format('w');
        $creneauActuel = ((int) $now->format('G') * 2)
            + ((int) $now->format('i') >= 30 ? 1 : 0);

        $commands = $this->getCmd('info');

        if (!is_array($commands)) {
            return;
        }

        foreach ($commands as $command) {

            if (!is_object($command)) {
                continue;
            }

            if (!preg_match(
                '/^zone_([1-9][0-9]*)_programmation_json$/D',
                $command->getLogicalId(),
                $matches
            )) {
                continue;
            }

            $zone = (int) $matches[1];
            $prefix = 'zone_' . $zone . '_';

            $selectorCmd = $this->getCmd('info', $prefix . 'selecteur');

            if (!is_object($selectorCmd)) {
                continue;
            }

            $selectorValue = $selectorCmd->execCmd();

            if (!is_numeric($selectorValue)) {
                continue;
            }

            $selector = (int) $selectorValue;
            $modeConsigne = null;

            if ($selector === 6) {
                $modeConsigne = 'confort';

            } elseif ($selector === 7) {
                $modeConsigne = 'reduit';

            } elseif ($selector === 8) {
                $modeConsigne = 'hors_gel';

            } elseif ($selector === 5) {

                $derogationCmd = $this->getCmd(
                    'info',
                    $prefix . 'derogation'
                );

                if (!is_object($derogationCmd)) {
                    continue;
                }

                $derogation = $derogationCmd->execCmd();

                if (!is_numeric($derogation)) {
                    continue;
                }

                if ((int) $derogation === 1) {

                    $modeCmd = $this->getCmd(
                        'info',
                        $prefix . 'mode'
                    );

                    if (!is_object($modeCmd)) {
                        continue;
                    }

                    $mode = $modeCmd->execCmd();

                    if ((int) $mode === 6) {
                        $modeConsigne = 'confort';
                    } elseif ((int) $mode === 7) {
                        $modeConsigne = 'reduit';
                    }

                } elseif ((int) $derogation === 0) {

                    $planning = json_decode(
                        $command->execCmd(),
                        true
                    );

                    if (!is_array($planning)) {
                        continue;
                    }

                    foreach ($planning as $journee) {

                        if (
                            !is_array($journee)
                            || !isset($journee['jour'], $journee['plages'])
                            || (int) $journee['jour'] !== $jourActuel
                            || !is_array($journee['plages'])
                            || !array_key_exists(
                                $creneauActuel,
                                $journee['plages']
                            )
                        ) {
                            continue;
                        }

                        $etat = $journee['plages'][$creneauActuel];

                        if (!is_numeric($etat)) {
                            break;
                        }

                        if ((int) $etat === 1) {
                            $modeConsigne = 'confort';
                        } elseif ((int) $etat === 0) {
                            $modeConsigne = 'reduit';
                        }

                        break;
                    }
                }
            }

            if ($modeConsigne === null) {
                continue;
            }

            $logicalId = $prefix . 'consigne_' . $modeConsigne;
            $consigneCmd = $this->getCmd('info', $logicalId);

            if (!is_object($consigneCmd)) {
                continue;
            }

            $consigne = $consigneCmd->execCmd();

            if (!is_numeric($consigne)) {
                continue;
            }

            $this->checkAndUpdateCmd(
                $prefix . 'consigne_actuelle',
                (float) $consigne
            );
        }
    }

    public static function cron() {

        $now = time();

        foreach (eqLogic::byType('frisquetConnect') as $eq) {

            $id = $eq->getId();
            $nextRefreshKey = 'cron_next_refresh_' . $id;

            $enabledStateKey = 'cron_was_enabled_' . $id;

            if (!$eq->getIsEnable()) {
                config::save($nextRefreshKey, 0, 'frisquetConnect');
                config::save($enabledStateKey, 0, 'frisquetConnect');
                continue;
            }

            // Lectures locales indépendantes des identifiants Frisquet.
            $eq->updateBurnerStatus();
            $eq->updateOutdoorTemperature();
            $eq->updateHeatingWaterTemperature();

            // Recalcul local de la consigne selon le planning mémorisé.
            try {
                $eq->updateCurrentSetpoints();
            } catch (Throwable $e) {
                log::add('frisquetConnect', 'warning',
                    'Échec du recalcul local des consignes pour ' .
                    $eq->getName() . ' : ' . $e->getMessage()
                );
            }

            $email = trim((string) $eq->getConfiguration('email', ''));
            $password = $eq->getConfiguration('password', '');

            if (
                $email === '' ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                !is_string($password) ||
                $password === ''
            ) {
                config::save($nextRefreshKey, 0, 'frisquetConnect');
                config::save($enabledStateKey, 0, 'frisquetConnect');
                continue;
            }

            $wasEnabled = (int) config::byKey($enabledStateKey, 'frisquetConnect', 0);
            $nextRefresh = (int) config::byKey($nextRefreshKey, 'frisquetConnect', 0);

            // Une première activation ou une réactivation démarre un nouveau délai.
            if ($wasEnabled !== 1 || $nextRefresh === 0) {
                config::save($nextRefreshKey, $now + 900, 'frisquetConnect');
                config::save($enabledStateKey, 1, 'frisquetConnect');

                log::add('frisquetConnect', 'info',
                    'Cycle automatique démarré pour ' . $eq->getName() .
                    ' : première actualisation dans 15 minutes.'
                );

                continue;
            }

            // L'échéance est conservée, même après une interruption du cron général.
            if ($now < $nextRefresh) {
                continue;
            }

            // Programme la prochaine échéance, même en cas d'échec API.
            config::save($nextRefreshKey, $now + 900, 'frisquetConnect');

            try {
                $eq->refreshFromApi();

                log::add('frisquetConnect', 'info',
                    'Actualisation automatique réussie pour ' . $eq->getName()
                );

            } catch (Throwable $e) {

                log::add('frisquetConnect', 'error',
                    'Échec de l’actualisation automatique pour ' .
                    $eq->getName() . ' : ' . $e->getMessage()
                );
            }
        }
    }
}

class frisquetConnectCmd extends cmd {

    /**
     * Actualise immédiatement la valeur lors d'un changement d'inversion binaire.
     */
    public function save($_direct = false) {
        $ancienneCommande = null;
        $ancienneInversion = false;
        $ancienneValeur = null;

        if ($this->getId() !== '') {
            $ancienneCommande = cmd::byId($this->getId());

            if (is_object($ancienneCommande)
                && $ancienneCommande->getType() === 'info'
                && $ancienneCommande->getSubType() === 'binary') {
                $ancienneInversion = (bool) $ancienneCommande->getConfiguration('invertBinary', 0);
                $ancienneValeur = $ancienneCommande->getCache('value', null);
            }
        }

        $nouvelleInversion = (bool) $this->getConfiguration('invertBinary', 0);

        $result = parent::save($_direct);

        if (is_object($ancienneCommande)
            && $ancienneValeur !== null
            && $ancienneInversion !== $nouvelleInversion
            && $this->getType() === 'info'
            && $this->getSubType() === 'binary') {

            $valeurBrute = ((int) $ancienneValeur) ^ ((int) $ancienneInversion);
            $this->event($valeurBrute);
        }

        return $result;
    }

    public function execute($_options = array()) {

        $logicalId = $this->getLogicalId();

        log::add('frisquetConnect', 'info',
            '[DIAGNOSTIC] Entrée execute() : commande ' . $logicalId .
            ' (ID ' . $this->getId() . ')'
        );

        if (!preg_match(
            '/^zone_([1-9][0-9]*)_(valider|programmation_jour|boost_activer|boost_desactiver|mode_auto|mode_confort|mode_reduit|mode_hors_gel)$/D',
            $logicalId,
            $matches
        )) {
            throw new Exception('Commande de programmation non autorisée.');
        }

        if (!is_array($_options)) {
            throw new Exception('Paramètres de commande invalides.');
        }

        $zone = (int) $matches[1];
        $action = $matches[2];

        $eqLogic = $this->getEqLogic();

        if (!is_object($eqLogic) || !$eqLogic->getIsEnable()) {
            throw new Exception('Équipement Frisquet absent ou désactivé.');
        }

        if (in_array($action, array('mode_auto', 'mode_confort', 'mode_reduit', 'mode_hors_gel'), true)) {
            $key = 'SELECTEUR_Z' . $zone;
            $modes = array(
                'mode_auto' => 5,
                'mode_confort' => 6,
                'mode_reduit' => 7,
                'mode_hors_gel' => 8
            );
            $value = $modes[$action];

        } elseif ($action === 'boost_activer' || $action === 'boost_desactiver') {
            $key = 'ACTIVITE_BOOST_Z' . $zone;
            $value = ($action === 'boost_activer') ? 1 : 0;

            if ($value === 1) {
                $disponibiliteCmd = $eqLogic->getCmd(
                    null,
                    'zone_' . $zone . '_boost_disponible'
                );

                if (!is_object($disponibiliteCmd)) {
                    throw new Exception('Information de disponibilité du Boost absente.');
                }

                $disponibilite = $disponibiliteCmd->execCmd();

                if (!in_array($disponibilite, array(1, '1', true), true)) {
                    throw new Exception('Boost indisponible ou disponibilité inconnue.');
                }
            }

        } elseif ($action === 'valider') {
            if (
                !array_key_exists('key', $_options) ||
                !array_key_exists('value', $_options)
            ) {
                throw new Exception('Clé ou valeur de validation absente.');
            }

            $key = $_options['key'];
            $value = $_options['value'];

            if (
                $key !== 'MODE_DERO' &&
                (
                    !is_string($key) ||
                    !preg_match(
                        '/^(SELECTEUR|CONS_(CONF|RED|HG)|PROGRAMME)_Z' . $zone . '$/D',
                        $key
                    )
                )
            ) {
                throw new Exception('La clé ne correspond pas à la zone validée.');
            }

        } else {
            if (
                !array_key_exists('title', $_options) ||
                !array_key_exists('message', $_options)
            ) {
                throw new Exception('Jour ou créneaux absents.');
            }

            $jourSaisi = trim((string) $_options['title']);
            $jourNormalise = strtolower(strtr($jourSaisi, array(
                'À'=>'a', 'Â'=>'a', 'Ä'=>'a', 'à'=>'a', 'â'=>'a', 'ä'=>'a',
                'É'=>'e', 'È'=>'e', 'Ê'=>'e', 'Ë'=>'e',
                'é'=>'e', 'è'=>'e', 'ê'=>'e', 'ë'=>'e',
                'Î'=>'i', 'Ï'=>'i', 'î'=>'i', 'ï'=>'i',
                'Ô'=>'o', 'Ö'=>'o', 'ô'=>'o', 'ö'=>'o',
                'Ù'=>'u', 'Û'=>'u', 'Ü'=>'u', 'ù'=>'u', 'û'=>'u', 'ü'=>'u'
            )));

            $nomsJours = array(
                'dimanche' => 0, 'lundi' => 1, 'mardi' => 2,
                'mercredi' => 3, 'jeudi' => 4, 'vendredi' => 5,
                'samedi' => 6
            );

            if (ctype_digit($jourNormalise)) {
                $jour = (int) $jourNormalise;
            } elseif (array_key_exists($jourNormalise, $nomsJours)) {
                $jour = $nomsJours[$jourNormalise];
            } else {
                throw new Exception('Jour invalide : utiliser un nom de jour français.');
            }

            if ($jour < 0 || $jour > 6) {
                throw new Exception('Jour invalide : utiliser une valeur de 0 à 6.');
            }

            $plages = $_options['message'];

            if (!is_string($plages) || trim($plages) === '') {
                throw new Exception('Aucune plage horaire indiquée.');
            }

            $nouveauxCreneaux = array_fill(0, 48, 0);
            $finPrecedente = 0;
            $lignes = preg_split('/\\R/u', trim($plages), -1, PREG_SPLIT_NO_EMPTY);

            foreach ($lignes as $ligne) {
                if (!preg_match(
                    '/^(\\d{1,2}):(\\d{2})\\s*-\\s*(\\d{1,2}):(\\d{2})\\s+(CONFORT|R[ÉE]DUIT)$/iu',
                    trim($ligne),
                    $correspondance
                )) {
                    throw new Exception('Plage invalide : utiliser HH:MM-HH:MM CONFORT ou REDUIT.');
                }

                $debut = ((int) $correspondance[1] * 60) + (int) $correspondance[2];
                $fin = ((int) $correspondance[3] * 60) + (int) $correspondance[4];

                if (
                    (int) $correspondance[2] >= 60 ||
                    (int) $correspondance[4] >= 60 ||
                    $debut >= 1440 ||
                    $fin > 1440 ||
                    $debut >= $fin ||
                    $debut % 30 !== 0 ||
                    $fin % 30 !== 0
                ) {
                    throw new Exception('Horaires invalides : utiliser des demi-heures dans la même journée.');
                }

                if ($debut < $finPrecedente) {
                    throw new Exception('Les plages doivent être dans l’ordre et ne pas se chevaucher.');
                }

                $etat = strtoupper(strtr($correspondance[5], array('É'=>'E', 'é'=>'e')));
                $valeur = ($etat === 'CONFORT') ? 1 : 0;

                for ($i = intdiv($debut, 30); $i < intdiv($fin, 30); $i++) {
                    $nouveauxCreneaux[$i] = $valeur;
                }

                $finPrecedente = $fin;
            }

            $planningCmd = $eqLogic->getCmd(
                null,
                'zone_' . $zone . '_programmation_json'
            );

            if (!is_object($planningCmd)) {
                throw new Exception('Programmation enregistrée introuvable.');
            }

            $planningBrut = $planningCmd->execCmd();

            if (!is_string($planningBrut) || $planningBrut === '') {
                throw new Exception('Programmation enregistrée absente ou invalide.');
            }

            $planningActuel = json_decode($planningBrut, true);

            if (
                json_last_error() !== JSON_ERROR_NONE ||
                !is_array($planningActuel) ||
                !array_is_list($planningActuel) ||
                count($planningActuel) !== 7
            ) {
                throw new Exception('Programmation enregistrée absente ou invalide.');
            }

            $joursValides = array();

            foreach ($planningActuel as $jourActuel) {
                if (
                    !is_array($jourActuel) ||
                    count($jourActuel) !== 2 ||
                    !isset($jourActuel['jour'], $jourActuel['plages']) ||
                    !is_int($jourActuel['jour']) ||
                    $jourActuel['jour'] < 0 ||
                    $jourActuel['jour'] > 6 ||
                    !is_array($jourActuel['plages']) ||
                    !array_is_list($jourActuel['plages']) ||
                    count($jourActuel['plages']) !== 48 ||
                    array_key_exists($jourActuel['jour'], $joursValides)
                ) {
                    throw new Exception('Programmation enregistrée invalide.');
                }

                foreach ($jourActuel['plages'] as $creneau) {
                    if (!is_int($creneau) || !in_array($creneau, array(0, 1), true)) {
                        throw new Exception('Programmation enregistrée invalide.');
                    }
                }

                $joursValides[$jourActuel['jour']] = $jourActuel;
            }

            if (count($joursValides) !== 7) {
                throw new Exception('La programmation enregistrée est incomplète.');
            }

            $joursValides[$jour] = array(
                'jour' => $jour,
                'plages' => $nouveauxCreneaux
            );

            ksort($joursValides);

            $value = json_encode(
                array_values($joursValides),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            if (!is_string($value)) {
                throw new Exception('Impossible de préparer le planning hebdomadaire.');
            }

            $key = 'PROGRAMME_Z' . $zone;
        }

        $diagnosticValue = (
            is_string($key) &&
            preg_match('/^PROGRAMME_Z[1-9][0-9]*$/D', $key)
        )
            ? 'planning hebdomadaire (7 jours, 336 créneaux)'
            : (is_scalar($value) ? (string) $value : '[valeur non scalaire]');

        log::add('frisquetConnect', 'info',
            '[DIAGNOSTIC] Paramètres validés : ' . $key . ' = ' . $diagnosticValue .
            ' ; équipement ' . $eqLogic->getId()
        );

        try {
            $result = $eqLogic->sendFrisquetOrder($key, $value);

            $diagnosticLog = is_array($result)
                ? array(
                    'api_accepted' => $result['api_accepted'] ?? null,
                    'http_code' => $result['http_code'] ?? null,
                    'confirmation' => $result['confirmation'] ?? 'absente',
                    'message' => $result['message'] ?? null
                )
                : 'résultat non-tableau';

            log::add('frisquetConnect', 'info',
                '[DIAGNOSTIC] Retour sendFrisquetOrder : ' .
                json_encode($diagnosticLog, JSON_UNESCAPED_UNICODE)
            );
        } catch (Throwable $e) {
            log::add('frisquetConnect', 'error',
                '[DIAGNOSTIC] Exception sendFrisquetOrder : ' . $e->getMessage()
            );
            throw $e;
        }

        if (!is_array($result) || ($result['api_accepted'] ?? false) !== true) {
            throw new Exception('Ordre non accepté par l’API Frisquet.');
        }

        // Mise à jour immédiate de l'affichage après acceptation API.
        // Le prochain retour Frisquet remplacera cette valeur optimiste.
        if ($action === 'boost_activer' || $action === 'boost_desactiver') {
            $boostLogicalId = 'zone_' . $zone . '_boost';
            $consigneLogicalId = 'zone_' . $zone . '_consigne_confort';
            $boostCmd = $eqLogic->getCmd('info', $boostLogicalId);
            $consigneCmd = $eqLogic->getCmd('info', $consigneLogicalId);

            $boostWasActive = false;
            if (is_object($boostCmd)) {
                $previousBoost = $boostCmd->execCmd();
                $boostWasActive = in_array(
                    $previousBoost, array(1, '1', true, 'true'), true
                );
            }

            // Évite de cumuler les degrés si le scénario est relancé.
            if (is_object($consigneCmd)) {
                $currentConsigne = $consigneCmd->execCmd();
                if (is_numeric($currentConsigne)) {
                    $currentConsigne = (float) $currentConsigne;
                    $nextConsigne = $currentConsigne;

                    if ($value === 1 && !$boostWasActive) {
                        $nextConsigne = $currentConsigne + 1.0;
                    } elseif ($value === 0 && $boostWasActive) {
                        $nextConsigne = $currentConsigne - 1.0;
                    }

                    if ($nextConsigne !== $currentConsigne) {
                        $eqLogic->checkAndUpdateCmd(
                            $consigneLogicalId, round($nextConsigne, 1)
                        );
                        log::add('frisquetConnect', 'info',
                            'Consigne Confort mise à jour par Boost : ' .
                            $currentConsigne . ' -> ' . round($nextConsigne, 1) . ' °C'
                        );
                    }
                } else {
                    log::add('frisquetConnect', 'warning',
                        'Boost : consigne Confort non numérique ; prochain rafraîchissement requis.'
                    );
                }
            } else {
                log::add('frisquetConnect', 'warning',
                    'Boost : commande consigne_confort introuvable.'
                );
            }

            $eqLogic->checkAndUpdateCmd($boostLogicalId, $value);
            log::add('frisquetConnect', 'info',
                'État Boost optimiste mis à jour : ' .
                ($value === 1 ? 'ACTIF' : 'INACTIF')
            );
        }

        // Mise à jour immédiate de la consigne actuelle après une dérogation AUTO.
        if ($key === 'MODE_DERO') {
            $modeDerogation = (int) $value;
            $modeConsigneActuelle = null;

            if ($modeDerogation === 6) {
                $modeConsigneActuelle = 'confort';
            } elseif ($modeDerogation === 7) {
                $modeConsigneActuelle = 'reduit';
            } elseif ($modeDerogation === 0) {
                // Annulation : retrouver le mode du créneau actuel dans le planning mémorisé.
                $planningCmd = $eqLogic->getCmd(
                    'info', 'zone_' . $zone . '_programmation_json'
                );

                if (is_object($planningCmd)) {
                    $planning = json_decode($planningCmd->execCmd(), true);
                    $jour = (int) date('w');
                    $creneau = (int) date('G') * 2
                        + ((int) date('i') >= 30 ? 1 : 0);

                    if (is_array($planning)) {
                        foreach ($planning as $journee) {
                            if (
                                is_array($journee)
                                && isset($journee['jour'], $journee['plages'])
                                && (int) $journee['jour'] === $jour
                                && isset($journee['plages'][$creneau])
                            ) {
                                $modeConsigneActuelle =
                                    ((int) $journee['plages'][$creneau] === 1)
                                    ? 'confort'
                                    : 'reduit';
                                break;
                            }
                        }
                    }
                }
            }

            if ($modeConsigneActuelle !== null) {
                $consigneCmd = $eqLogic->getCmd(
                    'info',
                    'zone_' . $zone . '_consigne_' . $modeConsigneActuelle
                );

                if (is_object($consigneCmd)) {
                    $consigne = $consigneCmd->execCmd();

                    if (is_numeric($consigne)) {
                        $eqLogic->checkAndUpdateCmd(
                            'zone_' . $zone . '_consigne_actuelle',
                            (float) $consigne
                        );

                        log::add('frisquetConnect', 'info',
                            'Consigne actuelle mise à jour après dérogation : ' .
                            $modeConsigneActuelle . ' = ' . $consigne . ' °C'
                        );
                    }
                }
            }
        }

        // L'acceptation HTTP valide la prise en compte de la requête par l'API.
        // La confirmation effective par WebSocket n'est pas vérifiée ici.
        log::add('frisquetConnect', 'info',
            '[DIAGNOSTIC] Ordre accepté par l’API Frisquet (HTTP ' .
            ($result['http_code'] ?? 'inconnu') .
            ') ; confirmation WebSocket non vérifiée.'
        );

        return $result;
    }
}
