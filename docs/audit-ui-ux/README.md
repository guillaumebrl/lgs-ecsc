# Audit UI/UX de lgs-ecsc · 14 décembre 2026

**Décision demandée** — choisir une direction graphique avant la refonte. Je recommande **Registre**, qui maintient les listes au centre du travail quotidien sur grand écran et donne la priorité aux informations consultées sur téléphone.

## Périmètre et état de référence

Application PHP rendue côté serveur, JavaScript natif et feuilles CSS communes et spécialisées, avec MySQL en production. La cartographie suit le contrôleur frontal, les rendus et les gardes serveur. Les 67 fichiers PHP, CSS, JS et PNG sous `app/`, `public/` et `tests/` sont identiques entre le dépôt et l’archive. La configuration privée et le SQL historique de l’archive sont exclus des essais. La référence Git examinée est `2f66461`. Le jeu de démonstration emploie une base SQLite locale isolée et des fiches fictives. Les documents joints ont servi de sources sur le produit.

## Modules, écrans et périmètres

| Domaine | Écrans et fonctions | Périmètre de travail |
| --- | --- | --- |
| Accès et accueil | Connexion, changement de mot de passe, tableau de bord, choix du mode, recherche | Utilisateurs authentifiés pour l’espace de travail. Recherche et raccourcis selon le périmètre |
| Élèves et familles | Élèves, Mes élèves, profil pédagogique, dossier administratif, familles, inscriptions, année suivante | Gestion globale en Administration et Direction. Accès pédagogique selon affectations |
| Évaluations | Liste, création, grille, carnet compact ou détaillé, appréciations | Enseignant selon cours et groupes. Professeur principal selon sa responsabilité. Direction et Administration selon les règles de chaque action |
| Conseil et documents | Conseil, mode confidentiel, appréciation générale, décision, validation, verrouillage, relevés, bulletins, PDF individuels et lots | Conseil dans le périmètre du professeur principal ou de la Direction. Lots en Direction et Administration |
| Vie scolaire | Saisie des absences et retards, historique, justification | Le garde actuel ouvre le module à l’Administration et au mode Direction. La qualification Vie scolaire existe et participe au tableau de bord. Son intention doit être confirmée avant une modification fonctionnelle |
| Organisation et comptes | Années, périodes, classes, groupes, matières, affectations, comptes, réglages | Organisation en mode gestion. Comptes et réglages en Administration |
| Association | Vue d’ensemble, adultes, annuaire, bureau, CA, mandats, échéances, contrôles et fusion, référentiels | Consultation en Administration, Direction et via les habilitations Association ou Échanges. Gestion associative avec habilitation dédiée ou Administration. Référentiels réservés à l’Administration |
| Échanges administratifs | Import ONDE, SIECLE et tableur, correspondance des colonnes, analyse, arbitrage, application, historique, registre et envois officiels | Administration, Direction et habilitation Échanges |

Les qualifications peuvent se cumuler. Les modes actifs exposés sont Enseignant, Professeur principal et Direction. L’Administration a son propre périmètre. Les tests de refonte devront couvrir les comptes monoqualifiés et cumulés et contrôler les routes directes et les actions, en plus du menu.

## Audit et priorités

| Priorité | Constat | Proposition et preuve attendue |
| --- | --- | --- |
| P1 | Le mode de travail se change depuis le tableau de bord. Le même pictogramme identifie plusieurs entrées et l’état actif de la navigation repose sur une classe visuelle. « Élèves » et « Mes élèves » sont voisines. | Afficher le mode courant dans l’en-tête, grouper le menu par métier et marquer la page courante par `aria-current`. Vérifier que le changement de mode expose le menu prévu et que les liens directs respectent les périmètres. |
| P1 | La recherche occupe une page dédiée. Pour les élèves et évaluations, la limite SQL s’applique avant le filtrage par droits. Des résultats autorisés peuvent donc être écartés quand les premiers résultats sont hors périmètre. | Garder une page de résultats comme accès universel. Évaluer un accès clavier facultatif, un retour à la liste et des résultats explicitement groupés. Traiter le classement et la recherche en volume avec autorisation si le périmètre technique change. |
| P1 | La navigation mobile dépend d’un bouton généré en JS autour de 620 px. Son état est annoncé par `aria-expanded`. Le code ne prévoit pas de fermeture par Échap. À 700 px, des onglets de modules s’empilent et repoussent le contenu. | Afficher un menu compact avec retour de focus et fermeture clavier. Privilégier un sélecteur de section ou des onglets courts selon le nombre d’entrées. Vérifier la lisibilité à 320 px et la transition à 620–768 px. |
| P1 | Les grilles de notes, mandats et imports ont des relations entre colonnes. Les conteneurs défilants existent, avec des styles variables selon les modules. | Garder une table sémantique pour les comparaisons. Épingler le nom de l’élève et limiter le défilement à la grille. Pour les annuaires, afficher les champs prioritaires puis la fiche détaillée. Vérifier le clavier, le zoom et la conservation des filtres. |
| P1 | Les imports ont déjà des règles métier explicites pour l’analyse, les conflits et le plan périmé. Le conseil a un mode confidentiel et une validation qui verrouille le dossier. | Exposer l’état courant, l’impact avant confirmation et les erreurs au bon endroit. Tester la reprise d’un conflit et la validation finale, puis le masquage des informations en projection. |
| P2 | Le tableau de bord contient déjà des tâches contextualisées. Le bandeau d’accueil, les tuiles d’actions et les statistiques se disputent cependant l’espace disponible. | Mettre en tête les dossiers à reprendre. Enseignant → notes à compléter, principal → préparation du conseil, direction → bulletins à valider, administration → dossiers incomplets et échanges à traiter selon les droits. |
| P2 | L’en-tête charge huit feuilles communes. La couleur, les contours, les espacements et les états de saisie sont répartis entre le socle et les couches de surcharge. Plusieurs écrans utilisent un focus translucide. Les alertes du gabarit commun sont rendues sans rôle ni région live, alors que le bilan de correspondance d’import et l’état de saisie des notes en disposent. | Centraliser les variables et composants après validation. Mesurer les couleurs réellement composées, l’ordre du focus et les alertes, puis vérifier les feuilles d’impression séparément. |
| P2 | Des filtres existent, notamment dans l’annuaire et les évaluations. Leur présentation varie selon le module. Dans l’annuaire, les raccourcis de statut reconstruisent l’URL avec la date et le statut, ce qui efface les autres filtres. Le changement de population soumet immédiatement le formulaire. | Standardiser intitulés, compteur, filtres appliqués, réinitialisation et retour depuis une fiche. Conserver les valeurs dans l’URL quand le flux existant le permet. |

## Trois directions

| | A · Registre — recommandée | B · Atelier | C · Pilotage |
| --- | --- | --- | --- |
| Parti pris | Tables et listes au premier plan. Navigation latérale claire, panneaux denses et calmes. | Fiches et dossiers au premier plan. Les sections structurent la lecture et les formulaires. | File de travail au premier plan. Les écrans structurent ce qui est à faire, en cours et validé. |
| Identité | Encre `#17263A`, cobalt `#2447C6`, fond `#F4F7FB`. Inter, chiffres tabulaires. | Forêt `#224C3D`, fond `#F8F6F0`, encre `#26332E`. Instrument Sans et une touche de serif dans les titres. | Ardoise `#22263A`, indigo `#494098`, fond `#F6F6FB`. Geist. |
| Poste de travail | Barre latérale groupée, contrôle période/classe, filtres compacts, table à en-têtes stables. | Liste et dossier côte à côte sur grand écran. La fiche réunit famille, scolarité et historique. | Tableau de bord par rôle, liste priorisée et détail avec état, échéance et prochaine action. |
| Mobile | Liste de synthèse avec ouverture de fiche. Grille de notes en défilement local. | Liste et fiche sur deux écrans successifs, avec retour préservant la recherche. | File d’actions verticale. Une action en cours au premier plan, détails accessibles par section. |
| Arbitrage | Continuité la plus forte avec les parcours de gestion. La version confortable est importante sur les écrans tactiles. | Meilleure lisibilité des dossiers longs. Le passage liste–fiche demande un soin particulier pour les tâches en série. | Meilleur guidage pour les validations et échéances. Les tâches fréquentes doivent rester accessibles directement. |

## Critères responsive et accessibilité à la recette

- **320–479 px** — navigation compacte, formulaires en une colonne, actions principales tactiles de 44 px visés. Contrôler tabulation, retour du focus, clavier virtuel, libellés longs et zoom. Le défilement horizontal se limite aux grilles qui nécessitent les relations entre colonnes.
- **480–1023 px** — navigation adaptable et filtres sur plusieurs lignes avant de réduire la zone de travail. Contrôler tablette tactile en portrait et paysage. Garder les actions accessibles pendant la saisie.
- **À partir de 1024 px** — menu latéral, tables de travail, largeur maîtrisée pour les formulaires. Conserver le contexte année, période et classe pendant les parcours longs.
- **WCAG 2.2 AA** — vérifier notamment contraste du texte à 4,5:1 et des composants pertinents à 3:1, focus visible et non masqué, agrandissement du texte, reflow équivalent à 320 pixels CSS, cibles selon 2.5.8, ordre de lecture, messages d’état et saisie accessible. Le minimum de 2.5.8 est de 24 × 24 pixels CSS, sous réserve de ses exceptions. Le projet peut viser 44 × 44 pixels pour les actions tactiles fréquentes. Appliquer également la préférence de mouvement réduit. La conformité nécessite une recette manuelle des parcours en complément des tests automatisés. [WCAG 2.2 — W3C](https://www.w3.org/TR/WCAG22/)
- **Performance** — relever une référence sur un volume de données fictives représentatif et sur réseau ralenti. Mesurer la recherche, l’ouverture des dossiers et la stabilité de la page. Les captures sur petite base ne mesurent pas la performance réelle.

## Recette de préservation

Référence métier locale **91 vérifications réussies** sur Association, imports et envois officiels. Après validation graphique, rejouer connexion et changement de mot de passe, profils et recherche, création d’évaluation et saisie avec statuts, appréciations, conseil et confidentialité, bulletins et PDF, absences et retards, navettes d’import avec conflits, registre et préparation d’envoi, annuaire et mandats. Comparer les captures aux mêmes dimensions et avec les mêmes données. Les parcours MySQL sur un jeu représentatif et les états en écriture feront partie de la recette de refonte.

## Repères dans le code

- Navigation active, recherche et messages de confirmation dans le gabarit commun. [app/layout.php](../../app/layout.php#L40)
- Ouverture, fermeture et annonce d’état du menu mobile. [public/assets/app.js](../../public/assets/app.js#L447)
- Découpage mobile, conteneurs de tableaux et réglages du carnet. [public/assets/unified-ui.css](../../public/assets/unified-ui.css#L33)
- Recherche multi-entités et filtrage des résultats selon les affectations. [app/search.php](../../app/search.php#L14)
- Modes de travail et garde de Vie scolaire. [app/bootstrap.php](../../app/bootstrap.php#L163)

## Référentiels de revue

UI/UX Pro Max a servi pour le traitement responsive des tableaux, les cibles tactiles et la navigation. Sa suggestion automatique de page d’acquisition avec effets de verre a été écartée pour les espaces de gestion authentifiés. La grille « Operate » d’Impeccable a guidé la hiérarchie, la retenue graphique et la cohérence des états. Les règles Vercel ont complété la revue du focus, des contrôles et des liens profonds. [UI/UX Pro Max](https://github.com/nextlevelbuilder/ui-ux-pro-max-skill) · [Impeccable](https://github.com/pbakaus/impeccable) · [Web Interface Guidelines](https://github.com/vercel-labs/agent-skills/tree/main/skills/web-design-guidelines) · [Webapp Testing](https://github.com/anthropics/skills/tree/main/skills/webapp-testing)

Compétences installées depuis les révisions inspectées : UI/UX Pro Max `8b1c526`, Impeccable `89ec34a`, Vercel `18e8440` et Anthropic `c82f95b`. Recherche Python UI/UX Pro Max exécutée, moteur Impeccable démarré, empreinte du référentiel Vercel vérifiée.

## Captures et mesures Playwright

Chromium headless, données fictives, à 1440 × 1000, 768 × 1024, 390 × 844 et 320 × 800 pixels CSS. Les 20 vues de bureau couvrent les principaux modules et les quatre modes de travail. Neuf vues prioritaires ont également été mesurées aux trois dimensions inférieures. Les icônes Bootstrap référencées par le produit ont été servies depuis une copie locale.

| Mesure | Ordinateur 1440 px | Tablette 768 px | Téléphone 390 px | Petit écran 320 px |
| --- | ---: | ---: | ---: | ---: |
| Hauteur du bloc d’onglets Association | 110 px | 110 px | 446 px | 446 px |
| Hauteur du bloc d’onglets des Échanges | 62 px | 62 px | 254 px | 254 px |
| Hauteur du bloc d’onglets du carnet | 62 px | 62 px | 158 px | 158 px |

- **Reflow.** La largeur mesurée du document correspond à la largeur de la fenêtre sur les vues mesurées. Pour le carnet et la saisie des notes, un défilement horizontal apparaît à l’intérieur des tableaux à 390 et 320 px. Les gros blocs d’onglets et de filtres retardent néanmoins l’accès aux données sur téléphone. [Annuaire sur tablette](captures/association-tablette.png) · [Annuaire sur mobile](captures/association-mobile.png) · [Carnet sur mobile](captures/carnet-mobile.png)
- **Navigation.** Le bouton mobile est visible à 619 et 620 px, puis disparaît à 621 px. À 390 px, l’ouverture met `aria-expanded` à `true` et le menu reste ouvert après Échap. [Menu ouvert sur mobile](captures/menu-mobile.png)
- **Imports.** Une exception JavaScript apparaît à chaque largeur testée à l’ouverture de la page. Un ancien gestionnaire attend des groupes de fichiers absents du HTML actuel. Un second gestionnaire cible les groupes effectivement rendus. La recette devra isoler les effets de cette double initialisation sur les connecteurs et leur validation. [Gestionnaire commun](../../public/assets/app.js#L80) · [Gestionnaire actuel](../../public/assets/association.js#L129) · [Imports sur mobile](captures/imports-mobile.png)
- **Accès directs.** Les quatre essais ciblés ont renvoyé un refus HTTP 403 pour les comptes, l’Association, les Échanges ou les réglages avec un mode sans permission correspondante.
- **Limites.** La copie de démonstration a reçu une adaptation SQLite locale pour trois vues qui utilisent la syntaxe MySQL. Le rapport porte sur le rendu et des interactions ciblées. Le zoom réel, les lecteurs d’écran, les appareils physiques, la conformité WCAG complète et les écritures bout en bout restent à vérifier.

[Accueil](captures/accueil-ordinateur.png) · [Élèves](captures/eleves-ordinateur.png) · [Saisie des notes](captures/saisie-notes-mobile.png) · [Conseil](captures/conseil-ordinateur.png) · [Propositions sur ordinateur](captures/directions-ordinateur.png) · [Propositions sur mobile](captures/directions-mobile.png) · [Maquettes adaptatives](directions.html)
