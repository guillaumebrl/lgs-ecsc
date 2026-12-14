# Registre · Design system, navigation et page Élèves

La première tranche de refonte applique la direction Registre à la navigation partagée et à la page Élèves. Les écrans d’impression utilisent leurs styles existants.

## Design system

Les variables de `public/assets/registre.css` centralisent les couleurs, la surface, les contours, les espacements et la largeur du menu. Le bleu `#2A5F91` reprend la couleur de navigation du site Sainte Charlotte. Le bleu pâle `#EBF4FC` et le blanc complètent la palette. Le bleu foncé `#1F4E78` identifie les liens et les états actifs. [Site de Sainte Charlotte](https://www.saintecharlotte.fr/)

Les composants de cette tranche sont la navigation par domaine, l’en-tête, les surfaces du répertoire, les filtres et les groupes d’actions. Le menu devient repliable jusqu’à 900 px et revient au bouton après Échap. À 620 px et moins, le défilement horizontal du tableau reste local et le nom de l’élève reste visible pendant le défilement. Les actions d’inscription familiale et d’import restent accessibles depuis la page.

## Comparaison visuelle

| Format | Interface avant | Interface après |
| --- | --- | --- |
| Ordinateur · 1440 × 1000 | [Élèves](../captures/eleves-ordinateur.png) | [Élèves](eleves-ordinateur.png) |
| Tablette · 768 × 1024 | | [Élèves](eleves-tablette.png) |
| Mobile · 390 × 844 | [Élèves](../captures/eleves-mobile.png) | [Élèves](eleves-mobile.png) · [Menu ouvert](navigation-mobile.png) |

Les captures et la recette utilisent Chromium et une SQLite isolée avec des données fictives. Le cas étroit à 320 pixels CSS a également été vérifié. La recette couvre l’ouverture et la fermeture du menu au clavier, la recherche sans accent, le compteur, le tri, la combinaison des filtres, l’accès au formulaire, l’inscription et l’archivage, ainsi que l’accès à la page en Direction et le refus en mode Enseignant. La conformité WCAG 2.2 AA complète et les essais sur appareils physiques restent à établir.

## Refonte des autres modules

La connexion, l’accueil par rôle, les écrans pédagogiques et les modules administratifs reprennent les surfaces et contrôles Registre. Les onglets d’Association, des Échanges, d’Organisation, de Vie scolaire, des Documents et de la gestion des élèves utilisent la même navigation, avec état courant annoncé par le navigateur. Les tableaux larges sont défilables au clavier. Sur téléphone, les notes et le carnet gardent l’identité de l’élève visible pendant le défilement. Les feuilles d’impression et les modèles PDF conservent leur mise en page.

| Écran | Avant | Après |
| --- | --- | --- |
| Tableau de bord | [Ordinateur](../captures/accueil-ordinateur.png) · [Mobile](../captures/accueil-mobile.png) | [Ordinateur](modules/accueil-ordinateur.png) · [Tablette](modules/accueil-tablette.png) · [Mobile](modules/accueil-mobile.png) |
| Carnet | [Mobile](../captures/carnet-mobile.png) | [Ordinateur](modules/carnet-ordinateur.png) · [Tablette](modules/carnet-tablette.png) · [Mobile](modules/carnet-mobile.png) |
| Association | [Mobile](../captures/association-mobile.png) | [Ordinateur](modules/association-ordinateur.png) · [Tablette](modules/association-tablette.png) · [Mobile](modules/association-mobile.png) |
| Imports | [Mobile](../captures/imports-mobile.png) | [Ordinateur](modules/imports-ordinateur.png) · [Tablette](modules/imports-tablette.png) · [Mobile](modules/imports-mobile.png) |

Les 30 vues testées dans Chromium passent à 1440, 768, 390 et 320 pixels CSS, sans débordement du document ni exception JavaScript. Les tests couvrent notamment les formats d’import, le mode projecteur et la production de PDF. Les 91 vérifications métier du dépôt passent. Pour la recette visuelle isolée, certaines requêtes MySQL ont été adaptées à SQLite dans la copie de test. La recette sur Hostinger/MySQL, les appareils physiques et la validation complète WCAG restent à faire.

## Mise à jour Hostinger

L’archive `public_html-registre.zip` contient à sa racine les fichiers à extraire dans le `public_html` existant, avec les deux fichiers `.htaccess`, le code et `vendor/`. L’archive inclut aussi le script CLI de sauvegarde et les fichiers de protection de `storage/`.

1. Sauvegarder `public_html` et exporter la base de production.
2. Extraire l’archive dans le `public_html` existant et accepter l’écrasement des fichiers applicatifs. Conserver le fichier `.env` et les données de `storage/` du serveur.
3. Vérifier la connexion, la page Élèves, l’ouverture d’un PDF et le refus HTTP d’un accès aux répertoires internes. Si un ancien `public/install.php` est encore présent sur le serveur, suivre la procédure de désactivation du guide Hostinger.

Cette version ne requiert aucune migration SQL. [Guide Hostinger](../../../DEPLOIEMENT_HOSTINGER.md)
