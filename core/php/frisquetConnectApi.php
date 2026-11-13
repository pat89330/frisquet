<?php

class frisquetConnectApi {

    private static $authUrl = 'https://fcutappli.frisquet.com/api/v1/authentifications';

    private static $apiUrl = 'https://fcutappli.frisquet.com/api/v1/sites/';


    /**
     * Effectue une requête HTTPS vers l'API Frisquet.
     */
    private static function request($url, $method = 'GET', $headers = array(), $body = null) {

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

        if ($httpCode === false) {
            curl_close($ch);
            throw new Exception('Impossible de récupérer le statut HTTP de la réponse Frisquet.');
        }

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

                $errorData = json_decode($response['body'], true);

                if (is_array($errorData)) {
                    $keys = array_keys($errorData);
                    $safeKeys = array();

                    foreach ($keys as $key) {
                        if (is_string($key) && preg_match('/^[a-zA-Z0-9_]{1,40}$/', $key)) {
                            $safeKeys[] = $key;
                        }
                    }

                    if (!empty($safeKeys)) {
                        $message .= ' Champs de réponse : ' . implode(', ', $safeKeys) . '.';

                        if (isset($errorData['message']) && is_string($errorData['message'])) {
                            $safeMessage = substr($errorData['message'], 0, 300);
                            $safeMessage = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[adresse masquée]', $safeMessage);
                            $safeMessage = preg_replace('/[A-Za-z0-9_-]{40,}/', '[identifiant masqué]', $safeMessage);
                            $message .= ' Message Frisquet : ' . $safeMessage;
                        }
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

        $payload = array(
            'locale' => 'fr',
            'email' => $email,
            'password' => $password,
            'type_client' => 'IOS'
        );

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
            json_encode($payload)
        );

        self::checkHttpStatus($response, 201, 'Authentification Frisquet');

        $data = self::decodeJson($response['body'], 'Authentification Frisquet');

        return $data;
    }
    /**
     * Extrait les informations du site sélectionné.
     */
    public static function getSiteInfo($authData, $siteIndex = 0) {

        if (
            !isset($authData['utilisateur']['sites']) ||
            !isset($authData['utilisateur']['sites'][$siteIndex])
        ) {
            throw new Exception('Aucun site Frisquet trouvé pour ce compte.');
        }

        $site = $authData['utilisateur']['sites'][$siteIndex];

        if (empty($site['identifiant_chaudiere'])) {
            throw new Exception('Identifiant de chaudière absent de la réponse Frisquet.');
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

        if (empty($boilerId) || empty($token)) {
            throw new Exception('Identifiant chaudière ou jeton manquant.');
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

        if (empty($boilerId) || empty($token)) {
            throw new Exception('Identifiant chaudière ou jeton manquant.');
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

        if (empty($authData['token'])) {
            throw new Exception('Jeton absent de la réponse Frisquet.');
        }

        $siteInfo = self::getSiteInfo($authData, $siteIndex);

        return array(
            'token' => $authData['token'],
            'identifiant_chaudiere' => $siteInfo['identifiant_chaudiere'],
            'site' => $siteInfo['site']
        );
    }
}

