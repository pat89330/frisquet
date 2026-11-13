<?php

require_once dirname(__FILE__) . '/../php/frisquetConnectApi.php';

class frisquetConnect extends eqLogic {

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

        $email = trim((string) $this->getConfiguration('email', ''));
        $password = $this->getConfiguration('password', '');

        $lastUpdateCmd = $this->getCmd(null, 'last_update');
        $lastUpdateValue = is_object($lastUpdateCmd) ? $lastUpdateCmd->execCmd() : '';

        if (
            $this->getIsEnable() &&
            $email !== '' &&
            filter_var($email, FILTER_VALIDATE_EMAIL) &&
            is_string($password) &&
            $password !== '' &&
            ($lastUpdateValue === '' || $lastUpdateValue === null)
        ) {
            try {
                $this->refreshFromApi();
                log::add('frisquetConnect', 'info',
                    'Première actualisation automatique réussie pour ' . $this->getName()
                );
            } catch (Throwable $e) {
                log::add('frisquetConnect', 'error',
                    'Première actualisation automatique impossible pour ' .
                    $this->getName() . ' : ' . $e->getMessage()
                );
            }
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
     * Récupération complète des données Frisquet en lecture seule.
     *
     * Cette méthode est appelée lors de la première configuration
     * de l'équipement et périodiquement par cron15().
     */
    public function refreshFromApi() {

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

            if (is_array($ecsMode)) {
                $ecsMode = $ecsMode['nom'] ?? null;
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

        // Date de dernière remontée
        $this->updateInfo(
            'last_update',
            $data['date_derniere_remontee'] ?? null
        );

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
     * Actualisation automatique de tous les équipements actifs
     * et correctement configurés, toutes les 15 minutes.
     */
    public static function cron15() {

        foreach (eqLogic::byType('frisquetConnect') as $eq) {

            if (!$eq->getIsEnable()) {
                continue;
            }

            $email = trim((string) $eq->getConfiguration('email', ''));
            $password = $eq->getConfiguration('password', '');

            if (
                $email === '' ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                !is_string($password) ||
                $password === ''
            ) {
                continue;
            }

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
