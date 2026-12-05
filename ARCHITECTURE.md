# Architecture de lgs-ecsc

## Point d’entrée

`public/index.php` est l’unique contrôleur frontal de l’application. Il :

1. charge le socle technique ;
2. contrôle l’authentification et le changement obligatoire de mot de passe ;
3. charge les modules ;
4. transmet les requêtes POST aux gestionnaires d’actions ;
5. sélectionne la fonction de rendu correspondant à la route demandée.

## Socle partagé

- `app/bootstrap.php` : environnement, connexion PDO, session, CSRF et fonctions communes ;
- `app/query.php` : exécution des requêtes préparées retournant une ou plusieurs lignes ;
- `app/authentication.php` : connexion et déconnexion ;
- `app/authorization.php` : contrôle des niveaux, enseignements et conseils accessibles ;
- `app/layout.php` : navigation, en-tête et pied de page ;
- `app/application_actions.php` : actions transversales encore partagées par plusieurs modules ;
- `app/helpers.php` : lecture des formulaires, normalisation (dates, téléphones, civilités), transactions, stockage privé, droits Association / Échanges ;
- `app/csv.php`, `app/spreadsheet.php` : lecture et écriture CSV et XLSX (PhpSpreadsheet), remplissage de trames ;
- `app/mailer.php` : envoi SMTP et copie IMAP, sans dépendance externe.

## Modules fonctionnels

Chaque fichier fonctionnel placé dans `app/` expose généralement :

- une fonction `handle_*_actions()` pour les modifications POST ;
- une ou plusieurs fonctions `render_*_page()` pour l’affichage.

### Annuaire et association

- `app/adults.php` : annuaire adulte unique (table `guardians`), rattachements aux familles (`family_guardians`), fusion des doublons, fiche adulte ;
- `app/association_rules.php` : règles pures — statuts calculés à une date avec leurs justifications, couverture des prérequis sur toute la période, fonctions uniques ou multiples, civilité exigée, protection des mandats lors des modifications indirectes (`association_preserving_mandates()`), rapport de cohérence ;
- `app/association.php` : écrans (vue d’ensemble, annuaire et exports, CA, bureau, mandats, échéances, contrôle, référentiels) ; il appelle les règles sans les réimplémenter.

Les statuts associatifs ne sont jamais stockés : ils sont recalculés à la date de référence.

### Échanges administratifs

- `app/exchange_connectors.php` : lecture des formats (ONDE CSV, SIECLE BEE XML, tableur libre) vers un jeu de données canonique, sans écriture ;
- `app/exchange_planner.php` : moteur commun de rapprochement, plan d’opérations et application transactionnelle ;
- `app/administrative_exchange.php` : cycle d’import (téléversé → analysé → à résoudre → prêt → terminé), résolutions persistées, historique ;
- `app/official.php` : registre mensuel des effectifs, organismes, trames et envois officiels.

Tout import est d’abord analysé sans écriture. L’application recalcule le plan et compare son empreinte : si la base a changé entre-temps, l’application est refusée.

Les contrôles d’accès sont effectués côté serveur dans les fonctions de rendu et les gestionnaires d’actions. Masquer un onglet dans l’interface ne constitue jamais le seul contrôle d’autorisation.

### Bulletins et relevés

- `app/document_print.php` prépare les données et le rendu des documents scolaires.
- `app/pdf_export.php` contrôle le périmètre, génère le PDF A4 avec Dompdf et envoie le fichier au navigateur. Les lots par classe sont réservés au mode Direction et à l’administration.
- Les PDF scolaires sont générés à la demande depuis les données de l’application. La conservation du binaire émis relève d’un dispositif d’archivage distinct.

## Base de données et sécurité

- Les entrées utilisateur sont envoyées à MySQL par requêtes préparées PDO.
- Les formulaires POST utilisent un jeton CSRF.
- Les mots de passe sont enregistrés avec `password_hash()` et vérifiés avec `password_verify()`.
- Les sorties HTML dynamiques doivent passer par `e()`.
- Toute nouvelle action sensible doit vérifier le rôle, le mode de travail ou le périmètre pédagogique concerné.

## Formatage et tests

Le code suit PSR-12 (configuration `.php-cs-fixer.dist.php`). Le formatage ne doit pas déplacer ou restructurer automatiquement les blocs HTML lorsque cela risque d’altérer les documents imprimés.

`php tests/run_all.php` exécute les tests des règles métier sur une base SQLite temporaire (outil de développement, jamais utilisé en production).
