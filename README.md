# lgs-ecsc

Application web légère de gestion scolaire **lgs-ecsc**, compatible avec un hébergement PHP/MySQL Hostinger.

## Fonctions disponibles

- Comptes administrateur, professeur principal/instituteur et enseignant.
- Années scolaires et périodes libres (trimestres, semestres ou autres).
- Classes, matières, élèves et inscriptions.
- Dossiers familiaux, deux responsables légaux, coordonnées et situation familiale.
- Formule d’adressage configurable sur les bulletins, avec gestion des noms différents.
- Plusieurs enseignants par cours avec rôles distincts.
- Qualifications cumulables : enseignant et professeur principal/instituteur.
- Accès aux notes limité aux matières et groupes explicitement affectés.
- Groupes d'élèves configurables par classe.
- Affectations pédagogiques par classe ou groupe avec professeur, co-professeur, coefficient de matière et ordre du bulletin.
- Modification administrative des comptes, matières et coefficients.
- Profil Direction avec validation et export individuel ou groupé des bulletins.
- Qualifications cumulables : enseignement, professeur principal/instituteur, vie scolaire et direction.
- Espace « Mes élèves », suivi des absences et retards, changement obligatoire du mot de passe.
- Préparation automatisée d’une nouvelle année avec promotion des élèves et reprise des affectations.
- Évaluations titrées, coefficients et barèmes libres.
- Normalisation sur 10 ou 20, ou notation sur 20 imposée par l'administration.
- Statuts absent, dispensé, non rendu et non noté.
- Grille de saisie rapide des notes et calcul des moyennes.
- Conseil de classe en plein écran avec mode confidentiel.
- Appréciation générale, mention, décision, validation et verrouillage.
- Bulletins et relevés de notes imprimables et téléchargeables en PDF A4, générés sur le serveur avec Dompdf.
- Journal d'audit des opérations sensibles.
- Annuaire adulte unique : un adulte existe une seule fois, qu'il soit responsable de plusieurs familles, membre de l'association ou titulaire d'un compte.
- Association : rôles datés (enseignant, intervenant, membre actif), mandats (président, bureau, CA, représentants…), statuts calculés à une date avec leur justification, fonctions uniques ou multiples, prérequis couvrant toute la durée du mandat, civilité exigée.
- Composition du bureau et du conseil d'administration à n'importe quelle date, échéances à 30/60/90/180 jours, référentiels modifiables par l'administrateur.
- Annuaire filtrable (statut, mandat, famille, archives), choix des colonnes, exports CSV, Excel et impression.
- Contrôle de cohérence en lecture seule (associatif, scolarité, doublons) et fusion assistée des fiches en double.
- Échanges administratifs : import ONDE (paire CSV Élèves/Responsables), SIECLE BEE (paire XML BEE_ELEVES 5.0 / BEE_RESPONSABLES 2.1) et tableur libre CSV/XLSX avec correspondance des colonnes et modèles réutilisables.
- Cycle d'import sécurisé : analyse sans écriture, plan détaillé, résolution des rapprochements ambigus et des valeurs divergentes, application transactionnelle, plan périmé refusé, empreintes SHA-256, historique.
- Registre mensuel des effectifs (trame XLSX officielle ou présentation standard), avec avertissements et erreurs bloquantes.
- Envois officiels au rectorat et aux mairies (une pièce jointe par commune de résidence), par SMTP, avec copie IMAP facultative.

## Prérequis

- PHP 8.2 minimum pour les dépendances livrées avec PDO MySQL, DOM, Fileinfo, GD, Iconv, Mbstring, XML et Zip.
- MySQL 8 ou MariaDB 10.5 ou plus récent.
- Racine web sur `public/` de préférence. Si la racine web contient le dépôt entier, Apache et les règles de protection du `.htaccess` racine doivent être actifs.
- HTTPS en production.

Les dépendances Composer sont livrées dans `vendor` : aucun lancement de Composer n'est requis sur Hostinger.

## Installation locale

1. Créer une base MySQL vide.
2. Copier `.env.example` vers `.env` et renseigner la connexion.
3. Lancer `php -S 127.0.0.1:8080 -t public` depuis ce dossier.
4. Ouvrir `http://127.0.0.1:8080/install.php`.
5. Créer le premier compte administrateur.
6. Renommer ou supprimer `public/install.php` après l'installation.

## Tests automatisés

Les règles métier (association, imports, registre officiel) sont couvertes par des tests exécutables en ligne de commande, sur une base SQLite temporaire :

```bash
php tests/run_all.php
```

Les tests utilisent des données fictives. La recette sur MySQL ou MariaDB vérifie les parcours complets et la configuration de l’hébergement.

## Déploiement Git sur Hostinger

Le guide détaillé se trouve dans [`DEPLOIEMENT_HOSTINGER.md`](DEPLOIEMENT_HOSTINGER.md).

## Important avant une utilisation réelle

Exécuter la [recette de mise en service](docs/RECETTE_ASSOCIATION.md) sur une préproduction avec des données fictives. Consigner dans le PV la version déployée, les résultats métier, les vérifications de sécurité, la preuve de restauration et la validation de la protection des données par l’établissement.

Les bulletins et relevés sont générés à la demande à partir des données de l’application. Si l’établissement exige de conserver à l’identique un PDF émis, prévoir et valider un dispositif de conservation du fichier original.

## Documentation

- [`ARCHITECTURE.md`](ARCHITECTURE.md) : organisation du code.
- [`DEPLOIEMENT_HOSTINGER.md`](DEPLOIEMENT_HOSTINGER.md) : déploiement et migrations.
- [`docs/CAHIER_DES_CHARGES_GESTION_ASSOCIATION.md`](docs/CAHIER_DES_CHARGES_GESTION_ASSOCIATION.md) : règles métier de l’association.
- [`docs/RECETTE_ASSOCIATION.md`](docs/RECETTE_ASSOCIATION.md) : recette avant mise en production.

## Évolution de l’expérience utilisateur

La [documentation de la refonte UX](docs/UX_REWRITE.md) décrit les parcours réorganisés et leur recette.
