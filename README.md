# Frisquet Connect — Plugin Jeedom

**Auteur : Pat89**  
**Version : 1.0.0**  
**Licence : GNU AGPL-3.0**  
**Compatibilité : Jeedom 4.4 et supérieur**

## 1. Présentation

Frisquet Connect permet de connecter une chaudière Frisquet au service cloud Frisquet Connect et d'en exploiter les informations dans Jeedom.

Le plugin propose :
- La consultation des informations de l'installation et de la chaudière.
- La visualisation des températures et de l'état du chauffage.
- La visualisation du fonctionnement du brûleur.
- Le pilotage des consignes de chauffage.
- Le changement des modes de fonctionnement de la zone.
- La programmation hebdomadaire du chauffage.
- La gestion des dérogations en mode automatique.

- La gestion du Boost chauffage et sa visualisation sur le widget.
- La consultation du mode actuellement utilisé pour l'eau chaude sanitaire (ECS).
- La consultation des alertes et des consommations disponibles.

Le pilotage concerne le chauffage. Les modes ECS restent uniquement consultables : leur modification n'est pas prise en charge par le plugin.

## 2. Environnement de développement et validation

Développement et validation réalisés sur une machine virtuelle Jeedom de test :
- Debian 12.
- PHP 8.2.
- MariaDB 10.11.
- Jeedom 4.4 ou supérieur.

Chaudière utilisée pour les vérifications : Frisquet Hydromotrix Condensation 25 kW.

Les possibilités d'affichage et de pilotage dépendent des informations et des fonctions effectivement exposées par le service Frisquet Connect.

## 3. Fonctionnement général

Le plugin communique avec le service cloud Frisquet Connect par HTTPS.

Les opérations comprennent :
1. L'authentification au compte Frisquet Connect.
2. La récupération des informations de l'installation et de la chaudière.
3. La lecture des données des zones de chauffage.
4. La lecture des informations ECS, des alertes et des consommations.
5. La transmission des ordres de chauffage lorsque l'utilisateur demande une modification.
6. La mise à jour des commandes d'information Jeedom.

### Actualisation automatique

Le plugin utilise la méthode native `cron()` de Jeedom.

La fonctionnalité Cron peut être activée ou désactivée depuis la configuration du plugin. Lorsqu'elle est activée, le moteur Cron de Jeedom appelle la méthode du plugin, qui vérifie les échéances individuelles des équipements.

Chaque équipement correctement activé et configuré dispose de son propre cycle d'actualisation de 15 minutes.

La désactivation de la fonctionnalité Cron suspend les actualisations automatiques du plugin. Elle ne désactive pas les équipements.

## 4. Informations de l'installation et de la chaudière

Selon les données disponibles auprès du service Frisquet Connect, le plugin récupère notamment :
- Le nom et l'identifiant de l'installation.
- Le modèle, la gamme et la puissance de la chaudière.
- Le fuseau horaire.
- Les informations générales de fonctionnement.
- La température extérieure.
- Le mode vacances.
- La dernière connexion et la dernière actualisation.

### État du brûleur

Le plugin expose l'état de fonctionnement du brûleur et permet sa visualisation sur le widget de la chaudière.

Une température d'eau de chauffage peut également être affichée sous l'indicateur du brûleur lorsqu'il est en fonctionnement, si une commande d'information compatible est configurée.

## 5. Chauffage et zones

Pour chaque zone disponible, le plugin exploite notamment :
- La température ambiante.
- La consigne de régulation.
- Les consignes Confort, Réduit et Hors gel.
- La température cible appliquée par la chaudière (CAMB).
- Le mode et le sélecteur de fonctionnement.
- L'état de dérogation.
- Le nom et les caractéristiques de la zone.
- La programmation hebdomadaire.

Les températures API exprimées en dixièmes de degré sont converties en degrés Celsius.

### Modes de fonctionnement

Le chauffage peut être commandé selon les modes suivants :
- **AUTO** : application du programme hebdomadaire.
- **CONFORT permanent** : maintien du mode Confort.
- **RÉDUIT permanent** : maintien du mode Réduit.
- **HORS GEL permanent** : maintien du mode Hors gel.

### Réglage des consignes

Les consignes Confort, Réduit et Hors gel peuvent être ajustées depuis le widget.

Les boutons de réglage permettent de modifier la valeur par pas de 0,5 °C. La modification est ensuite transmise à la chaudière après validation.

### Programmation hebdomadaire

Le plugin permet de modifier la programmation de la zone de chauffage.

Le programme comporte :
- Sept jours.
- Quarante-huit créneaux par jour.
- Des créneaux de trente minutes.
- Deux états : CONFORT et RÉDUIT.

La programmation d'une journée peut être envoyée sans remplacer les programmations des autres jours.

Les plages horaires sont saisies au format :

`HH:MM-HH:MM CONFORT`

ou

`HH:MM-HH:MM REDUIT`

Les horaires doivent respecter les règles de validation du plugin, notamment les limites de demi-heure et l'absence de chevauchement.

### Dérogation en mode AUTO

Le widget permet de gérer une dérogation lorsque le chauffage fonctionne en mode AUTO.

La dérogation permet de modifier temporairement le comportement prévu par le programme, jusqu'au prochain changement programmé.

La commande de dérogation n'est pas destinée aux modes permanents.

### Boost chauffage

Le plugin propose les commandes Jeedom **Activer le Boost** et **Désactiver le Boost**.

Le Boost augmente temporairement la consigne Confort de **1 °C**. La chaudière gère automatiquement la durée de cette fonction et son arrêt, notamment au prochain changement prévu par la programmation.

Lorsque le Boost est signalé actif par le service Frisquet Connect, un indicateur rouge clignotant **BOOST** apparaît sur le widget principal.

La disponibilité de cette fonction dépend des informations retournées par le service Frisquet Connect et de la configuration de la chaudière.

## 6. Eau chaude sanitaire (ECS)

Le plugin conserve uniquement la visualisation du mode ECS actuellement utilisé.

Exemple : ECO TIMER.

Les modes ECS ne sont pas modifiables depuis Frisquet Connect.

## 7. Alertes et consommations

### Alertes

Le plugin expose l'information de présence d'alertes chaudière et les données disponibles auprès du service Frisquet Connect.

Une absence de champ dans une réponse API ne doit pas être interprétée automatiquement comme une absence d'alerte.

### Consommations

Les données de consommation chauffage (CHF) et eau chaude sanitaire (SAN) sont exploitées lorsqu'elles sont disponibles.

Le plugin expose notamment les consommations mensuelles et annuelles, ainsi que les données historiques fournies par le service.

Les interprétations des champs reposent sur l'analyse de l'API et de l'intégration communautaire Home Assistant de référence. Elles ne constituent pas une spécification officielle publiée par Frisquet.

## 8. Configuration et installation

1. Installer le plugin dans Jeedom.
2. Activer le plugin.
3. Créer un équipement Frisquet Connect.
4. Renseigner l'adresse e-mail du compte Frisquet Connect.
5. Renseigner le mot de passe dans le champ prévu à cet effet.
6. Activer et configurer l'équipement.
7. Activer la fonctionnalité Cron dans la configuration du plugin pour bénéficier des actualisations automatiques.

Le pilotage nécessite une connexion valide au service Frisquet Connect.

### Capteurs Jeedom complémentaires

Lorsque cela est nécessaire, certaines informations peuvent être associées à des commandes d'information numériques d'autres équipements Jeedom, notamment pour la température extérieure ou la température d'eau de chauffage.

Ces associations sont configurables dans l'équipement.

## 9. Sécurité et confidentialité

- Communication HTTPS.
- Vérification du certificat TLS et du nom d'hôte.
- Délais de connexion et de réponse limités.
- Taille maximale des réponses limitée.
- Vérification des codes HTTP et du décodage JSON.
- Mot de passe enregistré séparément et chiffré par Jeedom.
- Filtrage de certaines données sensibles avant stockage.
- Aucune donnée de mot de passe ou de jeton ne doit apparaître dans les journaux.

Les identifiants Frisquet sont nécessaires à l'authentification auprès du service.

Les ordres de chauffage sont transmis au service Frisquet Connect. Leur prise en compte par la chaudière dépend du fonctionnement du service distant et de la connexion de l'installation.

## 10. Limites

Le fonctionnement du plugin dépend du service cloud Frisquet Connect et de la disponibilité de son API.

Une modification de l'API distante peut nécessiter une adaptation du plugin.

Certaines informations ou fonctions peuvent être absentes selon le modèle de chaudière, la configuration de l'installation ou les données retournées par Frisquet.

Le délai de transmission et de prise en compte des ordres peut varier.

Le pilotage des modes ECS n'est pas pris en charge.

## 11. Avertissement et limitation de responsabilité

Frisquet Connect est un plugin indépendant, développé sans affiliation ni partenariat officiel avec la société Frisquet.

L'auteur ne garantit ni l'exactitude, ni l'exhaustivité, ni la disponibilité en temps réel des données récupérées. Celles-ci dépendent notamment du fonctionnement des serveurs Frisquet, de l'API utilisée et de la connexion Internet.

L'auteur ne pourra être tenu responsable des dommages directs ou indirects résultant d'une information erronée, incomplète ou indisponible, d'un ordre non pris en compte ou d'une mauvaise interprétation des données affichées.

Ce plugin est fourni gratuitement, sans garantie de fonctionnement et sans engagement de disponibilité.

---
Documentation du plugin Frisquet Connect — Pat89.

## 12. Présentation du widget optionnel

Le plugin propose un widget permettant de visualiser les informations de la chaudière et de piloter les fonctions de chauffage.

Cette section présente quelques exemples d'affichage du widget. Les informations visibles sur la page principale dépendent des commandes préalablement sélectionnées dans l'onglet **Commandes** de l'équipement Jeedom.

### Page principale

![Page principale du widget](docs/images/page-principale.png)

Visualisation des informations préalablement sélectionnées dans l'onglet « Commandes » de l'équipement.

### Informations de la chaudière

![Informations détaillées de la chaudière](docs/images/informations-chaudiere.png)

Informations détaillées de l'installation et de la chaudière.

### Températures en modes permanents

![Températures en modes permanents](docs/images/temperatures-permanentes.png)

Affichage des températures après confirmation d'un mode permanent.

### Dérogation Confort

![Dérogation Confort](docs/images/derogation-confort.png)

Gestion d'une dérogation Confort en mode AUTO.

### Programmation hebdomadaire

![Programmation hebdomadaire](docs/images/programmation.png)

Visualisation et gestion de la programmation hebdomadaire du chauffage.
\n
