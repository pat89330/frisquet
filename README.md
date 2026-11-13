# Frisquet Connect — Plugin Jeedom

**Auteur : Pat89**  
**Version : 1.0.0**  
**Licence : GNU AGPL-3.0**  
**Compatibilité : Jeedom 4.4 et supérieur**

## 1. Présentation

Frisquet Connect permet de récupérer dans Jeedom les informations d'une chaudière connectée au service cloud Frisquet Connect.

Le plugin est strictement en lecture seule :
- Authentification au compte Frisquet Connect.
- Lecture des informations de l'installation et de la chaudière.
- Lecture des informations des zones de chauffage.
- Lecture des informations relatives à l'eau chaude sanitaire (ECS).
- Lecture des alertes et des consommations.
- Actualisation automatique à l'enregistrement de l'équipement et toutes les 15 minutes.

**Aucune commande de pilotage de la chaudière n'est proposée.**

## 2. Environnement de développement et validation

Développement et validation réalisés sur une machine virtuelle Jeedom de test, isolée de l'environnement de production :
- Debian 12.
- PHP 8.2.34.
- MariaDB 10.11.

Chaudière utilisée pour les vérifications : Frisquet Hydromotrix Condensation 25 kW.

## 3. Fonctionnement

Le plugin utilise le service HTTPS Frisquet Connect.

Les opérations réalisées sont :
1. Authentification au compte Frisquet Connect.
2. Récupération des informations d'authentification et de l'installation.
3. Lecture de l'état de la chaudière.
4. Lecture des consommations.
5. Mise à jour des commandes d'information Jeedom.

Une première actualisation est lancée automatiquement à l'enregistrement de l'équipement, si celui-ci est activé et correctement configuré et qu'aucune donnée n'a encore été récupérée.

Le cron `cron15()` actualise ensuite automatiquement les équipements activés et correctement configurés toutes les 15 minutes.

## 4. Informations récupérées

### Installation et chaudière

Selon les informations effectivement fournies par l'API :
- Nom et identifiant de l'installation.
- Modèle, gamme et puissance de la chaudière.
- Fuseau horaire.
- Informations générales de fonctionnement.
- Température extérieure, lorsqu'elle est disponible.
- Mode vacances.
- Date de dernière actualisation.

### Zones de chauffage

Pour chaque zone disponible :
- Température ambiante.
- Consigne de régulation.
- Consignes confort, réduit et hors-gel.
- Température cible appliquée par la chaudière (CAMB).
- Mode et sélecteur.
- Dérogation.
- Boost et disponibilité du boost.
- Nom et caractéristiques de la zone.
- Programmation hebdomadaire.
- Données détaillées au format JSON.

Les températures API exprimées en dixièmes de degré sont converties en degrés Celsius.

### Eau chaude sanitaire (ECS)

- Mode ECS.
- Liste des modes disponibles.
- Informations détaillées de configuration au format JSON.

### Alertes

- Présence ou absence d'alertes.
- Détail des alertes au format JSON.

Une absence de champ dans une réponse API ne doit pas être interprétée automatiquement comme une absence d'alerte.

### Consommations

Les données CHF (chauffage) et SAN (eau chaude sanitaire) sont exploitées lorsqu'elles sont disponibles.

Le plugin expose notamment les consommations mensuelles et annuelles en kWh, ainsi que les données détaillées au format JSON.

Les interprétations des champs reposent sur l'analyse de l'API et de l'intégration communautaire Home Assistant de référence. Elles ne constituent pas une spécification officielle publiée par Frisquet.

## 5. Sécurité et confidentialité

- Communication HTTPS uniquement.
- Vérification du certificat TLS et du nom d'hôte.
- Délais de connexion et de réponse limités.
- Taille maximale des réponses limitée à 2 Mio.
- Vérification des codes HTTP et du décodage JSON.
- Mot de passe enregistré séparément et chiffré par Jeedom.
- Filtrage de certaines données sensibles avant stockage dans les commandes JSON.
- Aucune donnée de mot de passe ou de jeton ne doit apparaître dans les journaux.

Les identifiants Frisquet sont nécessaires à l'authentification auprès du service.

## 6. Lecture seule : restrictions impératives

Ce plugin ne pilote pas la chaudière.

Il ne comporte :
- Aucun appel à l'endpoint `/ordres`.
- Aucune commande de modification de consigne.
- Aucune commande de changement de mode.
- Aucune commande de chauffage ou d'eau chaude.
- Aucun mécanisme de pilotage par WebSocket.

## 7. Validation réalisée

Les vérifications ont notamment porté sur :
- La syntaxe PHP des fichiers principaux.
- L'authentification au service Frisquet Connect.
- La récupération réelle des informations de chaudière.
- La récupération des données de zones et de programmation.
- Les informations ECS et les alertes.
- Les consommations mensuelles et annuelles.
- La conversion des températures.
- Le filtrage de données sensibles.
- Le stockage chiffré du mot de passe.
- L'actualisation initiale à l'enregistrement et l'actualisation périodique par cron.

Les lectures API ont été vérifiées avec une chaudière réelle. Les données peuvent toutefois varier selon l'installation et les informations effectivement exposées par Frisquet Connect.

## 8. Installation et configuration

1. Installer le plugin dans Jeedom.
2. Activer le plugin.
3. Créer un équipement Frisquet Connect.
4. Renseigner l'adresse e-mail du compte Frisquet Connect.
5. Enregistrer le mot de passe dans le champ prévu à cet effet.
6. Enregistrer l'équipement activé et correctement configuré. La première actualisation sera lancée automatiquement, puis répétée toutes les 15 minutes.

Les commandes affichées dépendent des informations disponibles pour l'installation.

## 9. Limites

Le service cloud Frisquet Connect reste nécessaire au fonctionnement du plugin.

Une modification de l'API distante peut nécessiter une adaptation du plugin.

Certaines informations peuvent être absentes selon le modèle de chaudière, la configuration de l'installation ou les données retournées par le service.

## 10. Avertissement et limitation de responsabilité

Frisquet Connect est un plugin indépendant, développé sans affiliation ni partenariat officiel avec la société Frisquet.

Il permet uniquement de récupérer et d'afficher dans Jeedom les informations transmises par les services Frisquet Connect.

L'auteur ne garantit ni l'exactitude, ni l'exhaustivité, ni la disponibilité en temps réel des données récupérées. Celles-ci dépendent notamment du fonctionnement des serveurs Frisquet, de l'API utilisée et de la connexion Internet.

L'auteur ne pourra être tenu responsable des dommages directs ou indirects résultant d'une information erronée, incomplète ou indisponible, ni d'une mauvaise interprétation des données affichées.

Ce plugin est fourni gratuitement, sans garantie de fonctionnement et sans engagement de disponibilité.

**Ce plugin est strictement en lecture seule : il ne permet pas de commander la chaudière ni de modifier ses paramètres de fonctionnement.**

---
Documentation du plugin Frisquet Connect — Pat89.
