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
        $widgetEnabled = $this->getConfiguration('widgetEnabled', 1);
        $template = in_array($widgetEnabled, array(0, '0', false), true)
            ? 'core::default'
            : 'frisquetConnect::frisquet';

        foreach (array('zone_1_temperature', 'zone_1_consigne_regulation') as $logicalId) {
            $cmd = $this->getCmd(null, $logicalId);
            if (is_object($cmd)) {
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
     * Création des commandes de base à l'enregistrement.
     */
    public function postSave() {

        log::add('frisquetConnect', 'info',
            'Équipement Frisquet enregistré : ' . $this->getName()
        );

        $this->createBaseCommands();
        $this->applyWidgetTemplates();
        $this->configureBurnerStatusListener();

        if ($this->getIsEnable()) {
            $this->updateBurnerStatus();
            $this->updateOutdoorTemperature();
        }

        $id = $this->getId();
        $nextRefreshKey = 'cron_next_refresh_' . $id;
        $enabledStateKey = 'cron_was_enabled_' . $id;

        $email = trim((string) $this->getConfiguration('email', ''));
        $password = $this->getConfiguration('password', '');

        if (
            !$this->getIsEnable() ||
            $email === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !is_string($password) ||
            $password === ''
        ) {
            config::save($nextRefreshKey, 0, 'frisquetConnect');
            config::save($enabledStateKey, 0, 'frisquetConnect');
            config::save('outdoor_temperature_api_available_' . $id, 0, 'frisquetConnect');

            if ($this->getIsEnable()) {
                $this->updateOutdoorTemperature();
            }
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
            array('boiler_standby', 'Chaudière en veille', 'binary', '', 0),
            array('boiler_auto_mode', 'Fonctionnement automatique', 'binary', '', 0),
            array('timezone', 'Fuseau horaire', 'string', '', 0),
            array('holidays', 'Mode vacances', 'binary', '', 0),
            array('alarms_present', 'Alerte chaudière présente', 'binary', '', 0),
            array('alarms_json', 'Liste des alertes', 'string', '', 0),
            array('ecs_mode', 'Mode eau chaude sanitaire', 'string', '', 0),
            array('ecs_modes_json', 'Modes ECS disponibles', 'string', '', 0),
            array('ecs_json', 'Informations eau chaude sanitaire', 'string', '', 0),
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

        if (intval($zoneNumber) === 1) {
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

        $apiAvailableKey = 'outdoor_temperature_api_available_' . $this->getId();

        if ((int) config::byKey($apiAvailableKey, 'frisquetConnect', 0) === 1) {
            return false;
        }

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
     * Récupération complète des données Frisquet en lecture seule.
     *
     * Cette méthode est appelée lors de la première configuration
     * de l'équipement et périodiquement par cron15().
     */
    public function refreshFromApi() {

        // Les températures locales sont lues même si l'API Frisquet est indisponible.
        $this->updateBurnerStatus();
        $this->updateOutdoorTemperature();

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

            config::save(
                'outdoor_temperature_api_available_' . $this->getId(),
                0,
                'frisquetConnect'
            );
            $this->updateOutdoorTemperature();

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

        // Température extérieure API prioritaire lorsqu'une valeur T_EXT valide existe.
        // T_EXT est exprimé en dixièmes de degré Celsius.
        $environment = $data['environnement'] ?? array();
        $apiOutdoorAvailableKey = 'outdoor_temperature_api_available_' . $this->getId();

        if (
            is_array($environment) &&
            array_key_exists('T_EXT', $environment) &&
            is_numeric($environment['T_EXT']) &&
            is_finite((float) $environment['T_EXT'])
        ) {
            config::save($apiOutdoorAvailableKey, 1, 'frisquetConnect');

            $this->updateInfo(
                'outdoor_temperature',
                (float) $environment['T_EXT'] / 10
            );
        } else {
            config::save($apiOutdoorAvailableKey, 0, 'frisquetConnect');
            $this->updateOutdoorTemperature();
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

            $this->updateInfo(
                'ecs_json',
                $this->toJson($ecs)
            );
        }

        if (isset($data['modes_ecs']) && is_array($data['modes_ecs'])) {
            $this->updateInfo(
                'ecs_modes_json',
                $this->toJson($data['modes_ecs'])
            );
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
    public static function cron() {

        $now = time();

        foreach (eqLogic::byType('frisquetConnect') as $eq) {

            $id = $eq->getId();
            $nextRefreshKey = 'cron_next_refresh_' . $id;

            $enabledStateKey = 'cron_was_enabled_' . $id;

            if (!$eq->getIsEnable()) {
                config::save($nextRefreshKey, 0, 'frisquetConnect');
                config::save($enabledStateKey, 0, 'frisquetConnect');
                config::save('outdoor_temperature_api_available_' . $id, 0, 'frisquetConnect');
                continue;
            }

            // Lectures locales indépendantes des identifiants Frisquet.
            $eq->updateBurnerStatus();
            $eq->updateOutdoorTemperature();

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
                config::save('outdoor_temperature_api_available_' . $id, 0, 'frisquetConnect');
                $eq->updateOutdoorTemperature();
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
}
