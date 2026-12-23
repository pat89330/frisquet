<?php

class frisquetConnectApi {

    private static $authUrl = 'https://fcutappli.frisquet.com/api/v1/authentifications';

    private static $apiUrl = 'https://fcutappli.frisquet.com/api/v1/sites/';


    /**
     * Effectue une requête HTTPS vers l'API Frisquet.
     */
    private static function request($url, $method = 'GET', $headers = array(), $body = null) {

        // Seules les méthodes utilisées par le plugin sont autorisées.
        if (!is_string($method) || !in_array($method, array('GET', 'POST'), true)) {
            throw new Exception('Méthode HTTP non autorisée pour la communication Frisquet.');
        }

        $ch = curl_init();

        if ($ch === false) {
            throw new Exception('Impossible d’initialiser la communication HTTPS avec Frisquet.');
        }

        $configured = curl_setopt_array($ch, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXFILESIZE => 2097152,
        ));

        if (!$configured) {
            curl_close($ch);
            throw new Exception('Impossible de configurer la communication HTTPS avec Frisquet.');
        }

        if ($body !== null && !curl_setopt($ch, CURLOPT_POSTFIELDS, $body)) {
            curl_close($ch);
            throw new Exception('Impossible de préparer la requête HTTPS vers Frisquet.');
        }

        $responseBody = '';
        $maxResponseSize = 2 * 1024 * 1024;
        $responseTooLarge = false;

        if (!curl_setopt($ch, CURLOPT_RETURNTRANSFER, false)) {
            curl_close($ch);
            throw new Exception('Impossible de configurer la réception HTTPS depuis Frisquet.');
        }

        $writeCallbackConfigured = curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($curl, $chunk) use (&$responseBody, &$responseTooLarge, $maxResponseSize) {
            $chunkLength = strlen($chunk);

            if (strlen($responseBody) + $chunkLength > $maxResponseSize) {
                $responseTooLarge = true;
                return 0;
            }

            $responseBody .= $chunk;
            return $chunkLength;
        });

        if (!$writeCallbackConfigured) {
            curl_close($ch);
            throw new Exception('Impossible de configurer le traitement de la réponse Frisquet.');
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrorCode = curl_errno($ch);

        curl_close($ch);

        if ($response === false) {
            if ($responseTooLarge) {
                throw new Exception('Réponse Frisquet trop volumineuse (limite de 2 Mio dépassée).');
            }

            if ($curlErrorCode === CURLE_FILESIZE_EXCEEDED) {
                throw new Exception('Réponse Frisquet supérieure à la taille maximale autorisée.');
            }

            throw new Exception('Erreur de communication HTTPS avec Frisquet (code cURL ' . $curlErrorCode . ').');
        }

        if (!is_int($httpCode) || $httpCode < 100 || $httpCode > 599) {
            throw new Exception('Code HTTP invalide dans la réponse Frisquet.');
        }

        return array(
            'http_code' => $httpCode,
            'body' => $responseBody
        );
    }


    /**
     * Vérifie le code HTTP et fournit un diagnostic sans données sensibles.
     */
    private static function checkHttpStatus($response, $expectedCode, $operation) {

        $httpCode = (int) $response['http_code'];

        if ($httpCode === $expectedCode) {
            return;
        }

        switch ($httpCode) {
            case 401:
                $message = 'Authentification refusée (identifiants ou jeton invalide).';
                break;
            case 403:
                $message = 'Accès refusé par Frisquet.';

                // Seuls les noms de champs sont conservés ; aucune valeur serveur n'est affichée.
                $errorData = json_decode($response['body'], true);

                if (is_array($errorData)) {
                    $safeKeys = array();

                    foreach (array_keys($errorData) as $key) {
                        if (is_string($key) && preg_match('/^[a-zA-Z0-9_]{1,40}$/', $key)) {
                            $safeKeys[] = $key;
                        }
                    }

                    if (!empty($safeKeys)) {
                        $message .= ' Champs de réponse : ' . implode(', ', $safeKeys) . '.';
                    } else {
                        $message .= ' Réponse JSON sans champs identifiables.';
                    }
                } else {
                    $message .= ' Réponse non JSON ou JSON illisible.';
                }
                break;
            case 429:
                $message = 'Limite de requêtes Frisquet atteinte. Réessayer ultérieurement.';
                break;
            default:
                if ($httpCode >= 500 && $httpCode <= 599) {
                    $message = 'Serveur Frisquet temporairement indisponible.';
                } elseif ($httpCode === 0) {
                    $message = 'Aucune réponse HTTP reçue de Frisquet.';
                } else {
                    $message = 'Réponse HTTP inattendue de Frisquet.';
                }
                break;
        }

        throw new Exception($operation . ' : ' . $message . ' (HTTP ' . $httpCode . ').');
    }

    /**
     * Décode une réponse JSON et vérifie sa structure générale.
     */
    private static function decodeJson($body, $operation) {

        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception(
                $operation . ' : réponse JSON invalide (' . json_last_error_msg() . ').'
            );
        }

        if (!is_array($data)) {
            throw new Exception($operation . ' : la réponse JSON n’est pas un objet ou un tableau.');
        }

        return $data;
    }

    private static function generateAppId($length = 22) {
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $appId = '';

        for ($i = 0; $i < $length; $i++) {
            $appId .= $characters[random_int(0, strlen($characters) - 1)];
        }

        return $appId;
    }

    /**
     * Prépare et effectue l'authentification Frisquet.
     */
    public static function authenticate($email, $password) {

        if (
            !is_string($email) || trim($email) === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !is_string($password) || $password === ''
        ) {
            throw new Exception('Adresse e-mail ou mot de passe invalide pour l’authentification Frisquet.');
        }

        $payload = array(
            'locale' => 'fr',
            'email' => $email,
            'password' => $password,
            'type_client' => 'IOS'
        );

        $body = json_encode($payload);

        if ($body === false) {
            throw new Exception('Impossible de préparer les données d’authentification Frisquet.');
        }

        $headers = array(
            'Accept-Language: FR',
            'Android-Version: 2.8.1',
            'Content-Type: application/json; charset=utf-8',
            'User-Agent: okhttp/4.12.0',
            'Accept-Encoding: gzip',
            'Connection: Keep-Alive'
        );

        $appId = self::generateAppId();
        $authUrl = self::$authUrl . '?app_id=' . rawurlencode($appId);

        $response = self::request(
            $authUrl,
            'POST',
            $headers,
            $body
        );

        self::checkHttpStatus($response, 201, 'Authentification Frisquet');

        $data = self::decodeJson($response['body'], 'Authentification Frisquet');

        return $data;
    }
    /**
     * Extrait les informations du site sélectionné.
     */
    public static function getSiteInfo($authData, $siteIndex = 0) {

        if (!is_array($authData)) {
            throw new Exception('Réponse d’authentification Frisquet invalide.');
        }

        if (
            !isset($authData['utilisateur']) ||
            !is_array($authData['utilisateur']) ||
            !isset($authData['utilisateur']['sites']) ||
            !is_array($authData['utilisateur']['sites'])
        ) {
            throw new Exception('Liste des sites Frisquet absente ou invalide.');
        }

        if (
            is_string($siteIndex) && ctype_digit($siteIndex)
        ) {
            $siteIndex = (int) $siteIndex;
        }

        if (!is_int($siteIndex) || $siteIndex < 0) {
            throw new Exception('Index du site Frisquet invalide.');
        }

        if (!array_key_exists($siteIndex, $authData['utilisateur']['sites'])) {
            throw new Exception('Aucun site Frisquet trouvé pour ce compte.');
        }

        $site = $authData['utilisateur']['sites'][$siteIndex];

        if (!is_array($site)) {
            throw new Exception('Données du site Frisquet invalides.');
        }

        if (
            !isset($site['identifiant_chaudiere']) ||
            !is_string($site['identifiant_chaudiere']) ||
            trim($site['identifiant_chaudiere']) === ''
        ) {
            throw new Exception('Identifiant de chaudière absent ou invalide dans la réponse Frisquet.');
        }

        return array(
            'site' => $site,
            'identifiant_chaudiere' => $site['identifiant_chaudiere']
        );
    }
    /**
     * Récupère l'état de la chaudière (lecture seule).
     */
    public static function getBoilerState($boilerId, $token) {

        if (
            !is_string($boilerId) || trim($boilerId) === '' ||
            !is_string($token) || trim($token) === ''
        ) {
            throw new Exception('Identifiant chaudière ou jeton absent ou invalide.');
        }

        $url = self::$apiUrl . rawurlencode($boilerId)
             . '?token=' . rawurlencode($token);

        $headers = array(
            'Accept-Language: fr',
            'Content-Type: application/json'
        );

        $response = self::request(
            $url,
            'GET',
            $headers
        );

        self::checkHttpStatus($response, 200, 'Lecture de l’état de la chaudière');

        $data = self::decodeJson($response['body'], 'Lecture de l’état de la chaudière');

        return $data;
    }
    /**
     * Récupère les consommations chauffage et eau chaude (lecture seule).
     */
    public static function getConsumption($boilerId, $token) {

        if (
            !is_string($boilerId) || trim($boilerId) === '' ||
            !is_string($token) || trim($token) === ''
        ) {
            throw new Exception('Identifiant chaudière ou jeton absent ou invalide.');
        }

        $url = self::$apiUrl . rawurlencode($boilerId)
             . '/conso?token=' . rawurlencode($token)
             . '&types%5B%5D=CHF&types%5B%5D=SAN';

        $headers = array(
            'Accept-Language: fr',
            'Content-Type: application/json'
        );

        $response = self::request(
            $url,
            'GET',
            $headers
        );

        self::checkHttpStatus($response, 200, 'Lecture des consommations');

        $data = self::decodeJson($response['body'], 'Lecture des consommations');

        return $data;
    }
    /**
     * Extrait le jeton et les informations de la chaudière.
     */
    public static function getAuthenticationInfo($authData, $siteIndex = 0) {

        if (
            !is_array($authData) ||
            !isset($authData['token']) ||
            !is_string($authData['token']) ||
            trim($authData['token']) === ''
        ) {
            throw new Exception('Jeton absent ou invalide dans la réponse Frisquet.');
        }

        $siteInfo = self::getSiteInfo($authData, $siteIndex);

        return array(
            'token' => $authData['token'],
            'identifiant_chaudiere' => $siteInfo['identifiant_chaudiere'],
            'site' => $siteInfo['site']
        );
    }

    /**
     * Envoie un ordre simple à la chaudière Frisquet.
     * HTTP 200/201 signifie que l'API a accepté la requête,
     * pas que la chaudière a confirmé son exécution.
     */
    public static function sendOrder($boilerId, $token, $key, $value) {

        if (
            !is_string($boilerId) || trim($boilerId) === '' ||
            !is_string($token) || trim($token) === '' ||
            !is_string($key) || trim($key) === '' ||
            !is_scalar($value)
        ) {
            throw new Exception('Paramètres invalides pour l’envoi de l’ordre Frisquet.');
        }

        $payload = array(
            array(
                'cle' => $key,
                'valeur' => (string) $value
            )
        );

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

        if ($body === false) {
            throw new Exception('Impossible de préparer les données de l’ordre Frisquet.');
        }

        $url = 'https://fcutappli.frisquet.com/api/v1/ordres/'
             . rawurlencode($boilerId)
             . '?token=' . rawurlencode($token);

        $headers = array(
            'Accept-Language: FR',
            'Android-Version: 2.8.1',
            'Content-Type: application/json; charset=UTF-8',
            'User-Agent: okhttp/4.12.0',
            'Accept-Encoding: gzip',
            'Connection: Keep-Alive'
        );

        $response = self::request($url, 'POST', $headers, $body);
        $httpCode = (int) $response['http_code'];

        if (!in_array($httpCode, array(200, 201), true)) {
            self::checkHttpStatus($response, 200, 'Envoi de l’ordre Frisquet');
        }

        return array(
            'accepted' => true,
            'http_code' => $httpCode
        );
    }



    /**
     * Lit exactement le nombre d'octets demandé sur une connexion WebSocket.
     */
    private static function websocketReadExact($socket, $length, $deadline) {
        $data = '';

        while (strlen($data) < $length) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new Exception('WebSocket timeout.');
            }

            $seconds = (int) floor($remaining);
            $microseconds = (int) (($remaining - $seconds) * 1000000);
            stream_set_timeout($socket, $seconds, $microseconds);

            $chunk = fread($socket, $length - strlen($data));

            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);

                if (!empty($meta['timed_out'])) {
                    throw new Exception('WebSocket timeout.');
                }

                throw new Exception('Connexion WebSocket interrompue.');
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * Envoie une trame WebSocket client masquée.
     */
    private static function websocketSendFrame($socket, $payload, $opcode = 1, $deadline = null) {
        $length = strlen($payload);

        if ($deadline === null) {
            $deadline = microtime(true) + 10;
        }

        if ($length > 65535) {
            throw new Exception('Trame WebSocket trop volumineuse.');
        }

        if (!in_array($opcode, array(1, 8, 10), true)) {
            throw new Exception('Opcode interdit pour une trame WebSocket client.');
        }

        if (($opcode & 0x08) !== 0 && $length > 125) {
            throw new Exception('Trame de contrôle WebSocket trop volumineuse.');
        }

        if ($opcode === 8 && $length === 1) {
            throw new Exception('Charge utile de fermeture WebSocket invalide.');
        }

        $mask = random_bytes(4);
        $header = chr(0x80 | $opcode);

        if ($length <= 125) {
            $header .= chr(0x80 | $length);
        } else {
            $header .= chr(0x80 | 126) . pack('n', $length);
        }

        $masked = '';
        for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        $data = $header . $mask . $masked;
        $dataLength = strlen($data);
        $offset = 0;

        while ($offset < $dataLength) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new Exception('Timeout pendant l’envoi d’une trame WebSocket.');
            }

            $seconds = (int) floor($remaining);
            $microseconds = (int) (($remaining - $seconds) * 1000000);
            stream_set_timeout($socket, $seconds, $microseconds);

            $written = fwrite($socket, substr($data, $offset));

            if ($written === false || $written === 0) {
                $meta = stream_get_meta_data($socket);

                if (!empty($meta['timed_out'])) {
                    throw new Exception('Timeout pendant l’envoi d’une trame WebSocket.');
                }

                throw new Exception('Échec de l’envoi d’une trame WebSocket.');
            }

            $offset += $written;
        }
    }
    /**
     * Lit et valide strictement une trame WebSocket serveur.
     */
    private static function websocketReadFrame($socket, $deadline) {
        $header = self::websocketReadExact($socket, 2, $deadline);

        $first = ord($header[0]);
        $second = ord($header[1]);

        $fin = (($first & 0x80) !== 0);
        $opcode = $first & 0x0F;
        $masked = (($second & 0x80) !== 0);
        $lengthCode = $second & 0x7F;

        if (($first & 0x70) !== 0) {
            throw new Exception('Bits réservés WebSocket non autorisés.');
        }

        if ($masked) {
            throw new Exception('Trame serveur WebSocket masquée : protocole non conforme.');
        }

        if (!in_array($opcode, array(0, 1, 2, 8, 9, 10), true)) {
            throw new Exception('Opcode WebSocket inconnu.');
        }

        if ($lengthCode === 126) {
            $length = unpack('n', self::websocketReadExact($socket, 2, $deadline))[1];

            if ($length < 126) {
                throw new Exception('Longueur WebSocket encodée de façon non minimale.');
            }
        } elseif ($lengthCode === 127) {
            $extended = unpack('Nhigh/Nlow', self::websocketReadExact($socket, 8, $deadline));

            if (($extended['high'] & 0x80000000) !== 0) {
                throw new Exception('Longueur WebSocket invalide.');
            }

            if ($extended['high'] !== 0) {
                throw new Exception('Trame WebSocket trop volumineuse.');
            }

            $length = $extended['low'];

            if ($length <= 65535) {
                throw new Exception('Longueur WebSocket encodée de façon non minimale.');
            }
        } else {
            $length = $lengthCode;
        }

        if ($length > 1048576) {
            throw new Exception('Trame WebSocket supérieure à 1 Mio.');
        }

        $isControlFrame = ($opcode >= 8);

        if ($isControlFrame && (!$fin || $length > 125)) {
            throw new Exception('Trame de contrôle WebSocket invalide.');
        }

        if ($opcode === 0 && $fin && $length === 0) {
            // Une continuation vide finale reste autorisée.
        }

        $payload = $length > 0
            ? self::websocketReadExact($socket, $length, $deadline)
            : '';

        if ($opcode === 8 && $length === 1) {
            throw new Exception('Trame de fermeture WebSocket invalide.');
        }

        return array(
            'fin' => $fin,
            'opcode' => $opcode,
            'payload' => $payload
        );
    }

    /**
     * Attend la confirmation ORDRE_OK de Frisquet sur WebSocket sécurisé.
     * Cette méthode ne transmet aucun ordre à la chaudière.
     */
    public static function websocketConfirmation($boilerId, $token, $timeout = 20) {

        if (
            !is_string($boilerId) || trim($boilerId) === '' ||
            !is_string($token) || trim($token) === '' ||
            !is_int($timeout) || $timeout < 1 || $timeout > 120
        ) {
            return array(
                'status' => 'error',
                'message' => 'Paramètres WebSocket invalides.'
            );
        }

        $host = 'fcappcom.frisquet.com';
        $socket = null;

        try {
            $deadline = microtime(true) + $timeout;

            $query = http_build_query(
                array(
                    'token' => $token,
                    'identifiant_chaudiere' => $boilerId
                ),
                '',
                '&',
                PHP_QUERY_RFC3986
            );

            $context = stream_context_create(array(
                'ssl' => array(
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'peer_name' => $host,
                    'SNI_enabled' => true
                )
            ));

            $errno = 0;
            $errstr = '';

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new Exception('WebSocket timeout.');
            }

            $socket = stream_socket_client(
                'ssl://' . $host . ':443',
                $errno,
                $errstr,
                $remaining,
                STREAM_CLIENT_CONNECT,
                $context
            );

            if ($socket === false) {
                throw new Exception('Connexion TLS WebSocket impossible (code ' . $errno . ').');
            }

            stream_set_blocking($socket, true);

            $websocketKey = base64_encode(random_bytes(16));

            $request = "GET /?" . $query . " HTTP/1.1\r\n"
                     . "Host: " . $host . "\r\n"
                     . "Upgrade: websocket\r\n"
                     . "Connection: Upgrade\r\n"
                     . "Sec-WebSocket-Key: " . $websocketKey . "\r\n"
                     . "Sec-WebSocket-Version: 13\r\n"
                     . "\r\n";

            // Écriture complète de la requête HTTP Upgrade.
            $requestLength = strlen($request);
            $requestOffset = 0;
            $writeDeadline = $deadline;

            while ($requestOffset < $requestLength) {
                $remaining = $writeDeadline - microtime(true);

                if ($remaining <= 0) {
                    throw new Exception('Timeout pendant l’envoi de la négociation WebSocket.');
                }

                $seconds = (int) floor($remaining);
                $microseconds = (int) (($remaining - $seconds) * 1000000);
                stream_set_timeout($socket, $seconds, $microseconds);

                $written = fwrite($socket, substr($request, $requestOffset));

                if ($written === false || $written === 0) {
                    $meta = stream_get_meta_data($socket);

                    if (!empty($meta['timed_out'])) {
                        throw new Exception('Timeout pendant l’envoi de la négociation WebSocket.');
                    }

                    throw new Exception('Échec de la négociation WebSocket.');
                }

                $requestOffset += $written;
            }

            // Lecture des en-têtes avec une échéance globale de 10 secondes.
            $responseHeaders = '';
            $headerDeadline = $deadline;

            while (strpos($responseHeaders, "\r\n\r\n") === false) {
                if (strlen($responseHeaders) >= 16384) {
                    throw new Exception('En-têtes WebSocket trop volumineux.');
                }

                $remaining = $headerDeadline - microtime(true);

                if ($remaining <= 0) {
                    throw new Exception('Timeout pendant la négociation WebSocket.');
                }

                $seconds = (int) floor($remaining);
                $microseconds = (int) (($remaining - $seconds) * 1000000);
                stream_set_timeout($socket, $seconds, $microseconds);

                $chunk = fread($socket, 1);

                if ($chunk === false || $chunk === '') {
                    $meta = stream_get_meta_data($socket);

                    if (!empty($meta['timed_out'])) {
                        throw new Exception('Timeout pendant la négociation WebSocket.');
                    }

                    throw new Exception('Réponse de négociation WebSocket interrompue.');
                }

                $responseHeaders .= $chunk;
            }

            if (!preg_match('/^HTTP\/1\.[01] 101\b/', $responseHeaders)) {
                throw new Exception('Le serveur Frisquet a refusé la négociation WebSocket.');
            }

            if (!preg_match('/^Upgrade:\\s*websocket\\s*$/mi', $responseHeaders)) {
                throw new Exception('En-tête Upgrade WebSocket absent ou invalide.');
            }

            if (!preg_match('/^Connection:\\s*[^\\r\\n]*\\bUpgrade\\b[^\\r\\n]*$/mi', $responseHeaders)) {
                throw new Exception('En-tête Connection Upgrade absent ou invalide.');
            }

            $expectedAccept = base64_encode(
                sha1($websocketKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)
            );

            if (!preg_match('/^Sec-WebSocket-Accept:\s*(.+)$/mi', $responseHeaders, $matches)) {
                throw new Exception('En-tête Sec-WebSocket-Accept absent.');
            }

            if (!hash_equals($expectedAccept, trim($matches[1]))) {
                throw new Exception('Validation de la négociation WebSocket incorrecte.');
            }

            self::websocketSendFrame(
                $socket,
                json_encode(array('type' => 'ORDRE_EN_ATTENTE')),
                1, $deadline
            );

            $fragmentedMessage = '';
            $fragmentedMessageInProgress = false;

            while (microtime(true) < $deadline) {
                $frame = self::websocketReadFrame($socket, $deadline);

                switch ($frame['opcode']) {
                    case 8:
                        $closePayload = $frame['payload'];
                        $closeCode = null;
                        $closeReason = '';

                        if (strlen($closePayload) >= 2) {
                            $closeCode = unpack('ncode', substr($closePayload, 0, 2))['code'];

                            $validCloseCode = (
                                ($closeCode >= 1000 && $closeCode <= 1014 &&
                                    !in_array($closeCode, array(1004, 1005, 1006), true)) ||
                                ($closeCode >= 3000 && $closeCode <= 4999)
                            );

                            if (!$validCloseCode) {
                                throw new Exception('Code de fermeture WebSocket invalide.');
                            }

                            $closeReason = substr($closePayload, 2);

                            if (!mb_check_encoding($closeReason, 'UTF-8')) {
                                throw new Exception('Motif de fermeture WebSocket non UTF-8.');
                            }
                        }

                        self::websocketSendFrame($socket, $closePayload, 8, $deadline);

                        return array(
                            'status' => 'closed',
                            'close_code' => $closeCode,
                            'message' => 'Le serveur Frisquet a fermé la connexion WebSocket.'
                        );

                    case 9:
                        self::websocketSendFrame($socket, $frame['payload'], 10, $deadline);
                        continue 2;

                    case 10:
                        continue 2;

                    case 1:
                        if ($fragmentedMessageInProgress) {
                            throw new Exception('Nouveau message WebSocket avant la fin du précédent.');
                        }

                        if (!$frame['fin']) {
                            $fragmentedMessage = $frame['payload'];
                            $fragmentedMessageInProgress = true;

                            if (strlen($fragmentedMessage) > 1048576) {
                                throw new Exception('Message WebSocket supérieur à 1 Mio.');
                            }

                            continue 2;
                        }

                        $message = $frame['payload'];
                        break;

                    case 0:
                        if (!$fragmentedMessageInProgress) {
                            throw new Exception('Fragment WebSocket inattendu.');
                        }

                        $fragmentedMessage .= $frame['payload'];

                        if (strlen($fragmentedMessage) > 1048576) {
                            throw new Exception('Message WebSocket supérieur à 1 Mio.');
                        }

                        if (!$frame['fin']) {
                            continue 2;
                        }

                        $message = $fragmentedMessage;
                        $fragmentedMessage = '';
                        $fragmentedMessageInProgress = false;
                        break;

                    case 2:
                        throw new Exception('Message binaire WebSocket non pris en charge.');

                    default:
                        throw new Exception('Trame WebSocket inattendue.');
                }

                if (!mb_check_encoding($message, 'UTF-8')) {
                    throw new Exception('Message WebSocket non UTF-8.');
                }

                $message = trim($message);

                if ($message === 'ORDRE_OK') {
                    return array('status' => 'confirmed');
                }

                $decoded = json_decode($message, true);

                if (
                    is_array($decoded) &&
                    isset($decoded['type']) &&
                    $decoded['type'] === 'ORDRE_OK'
                ) {
                    return array('status' => 'confirmed');
                }
            }

            return array('status' => 'timeout');

        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'timeout') !== false) {
                return array('status' => 'timeout');
            }

            return array(
                'status' => 'error',
                'message' => $e->getMessage()
            );

        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }



    /**
     * Envoie un ordre puis attend sa confirmation WebSocket.
     * L'acceptation HTTP et la confirmation chaudière restent distinctes.
     */
    public static function sendOrderAndConfirm($boilerId, $token, $key, $value, $timeout = 20) {

        if (
            !is_string($boilerId) || trim($boilerId) === '' ||
            !is_string($token) || trim($token) === '' ||
            !is_string($key) || trim($key) === '' ||
            !is_scalar($value) ||
            !is_int($timeout) || $timeout < 1 || $timeout > 120
        ) {
            return array(
                'api_accepted' => false,
                'confirmation' => 'not_attempted',
                'message' => 'Paramètres invalides pour l’envoi de l’ordre Frisquet.'
            );
        }

        try {
            $apiResult = self::sendOrder($boilerId, $token, $key, $value);
        } catch (Throwable $e) {
            return array(
                'api_accepted' => false,
                'confirmation' => 'not_attempted',
                'message' => $e->getMessage()
            );
        }

        // Vérifie explicitement l'acceptation HTTP avant la confirmation.
        if (
            !is_array($apiResult) ||
            !isset($apiResult['accepted'], $apiResult['http_code']) ||
            $apiResult['accepted'] !== true ||
            !is_int($apiResult['http_code']) ||
            !in_array($apiResult['http_code'], array(200, 201), true)
        ) {
            return array(
                'api_accepted' => null,
                'confirmation' => 'not_attempted',
                'message' => 'Réponse interne inattendue après la requête HTTP ; acceptation non vérifiable.'
            );
        }

        // L'API a accepté l'ordre (HTTP 200/201).
        // La confirmation WebSocket reste indépendante et n'est pas attendue ici.
        return array(
            'api_accepted' => true,
            'http_code' => $apiResult['http_code'],
            'confirmation' => 'not_checked',
            'message' => 'Ordre accepté par l’API Frisquet ; confirmation WebSocket non vérifiée.'
        );
    }


}

