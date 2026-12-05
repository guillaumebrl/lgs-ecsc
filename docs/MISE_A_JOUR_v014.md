# Mise à jour v014 — ergonomie Association et Échanges administratifs

Mise à jour différentielle de la v013. Aucune modification de la base de données : pas de migration SQL à exécuter.

## Fichiers à remplacer

| Fichier | Changement |
|---|---|
| `app/layout.php` | `association.css` chargé dans l'en-tête de toutes les pages ; versions de cache relevées (`?v=3`) |
| `app/association.php` | vue d'ensemble, mandats, référentiels, dialogues, fusion de doublons |
| `app/administrative_exchange.php` | formulaire d'import, correspondance des colonnes, décisions |
| `app/official.php` | organismes, trames, registre, envois |
| `public/assets/association.css` | styles des formulaires, dialogues, tableaux |
| `public/assets/association.js` | aides à la saisie (filtre, dépôt de fichiers, choix groupés…) |
| `docs/MISE_A_JOUR_v014.md` | cette note |

## Déploiement

1. Sauvegarder les fichiers listés ci-dessus sur le serveur.
2. Décompresser l'archive à la racine du site : elle reprend l'arborescence (`app/`, `public/`, `docs/`) et ne contient ni `.env` ni `storage/`.
3. Recharger une page de l'application avec Ctrl+F5 (Cmd+Maj+R sur Mac). Si le cache LiteSpeed de Hostinger est actif, le purger depuis hPanel.

## Changements visibles

### Association

- **Vue d'ensemble** :
  - la date de référence tient sur une seule ligne ;
  - les indicateurs sont séparés du bloc « Fonctions vacantes » par un espacement régulier ;
  - les actions rapides deviennent une liste verticale, sans chevauchement possible ;
  - le bouton « Nommer » ouvre directement le dialogue de nomination.
- **Mandats** :
  - un tableau unique avec les colonnes fonction, titulaire(s), période, règles, statuts conférés et action ;
  - les mandats terminés ou à venir sont regroupés dans un tableau repliable.
- **Modifier / clore** une attribution : dans un dialogue organisé en sections Période et Décision, à la place du menu déroulant flottant.
- **Nommer un titulaire** :
  - la liste des adultes se filtre par nom, prénom ou e-mail ;
  - la date de décision et les notes sont repliées par défaut.
- **Référentiels** : tableaux lisibles ; création et modification dans des dialogues.
- **Doublons** : les deux fiches sont présentées côte à côte et l'on choisit celle à conserver.

### Échanges administratifs

- **Import** : trois étapes, Format, Fichiers et Paramètres.
  - Le format se choisit avec des cartes.
  - Les fichiers se déposent dans des zones qui affichent le nom du fichier choisi.
  - L'année scolaire ne s'affiche que pour ONDE et SIECLE ; les autres réglages sont dans « Options avancées ».
- **Correspondance des colonnes** :
  - un compteur indique le nombre de colonnes associées ;
  - les colonnes ignorées sont grisées ;
  - un même champ associé à deux colonnes est signalé ;
  - le bouton d'analyse reste visible en bas de l'écran.
- **Décisions** :
  - deux boutons appliquent un choix à toutes les différences : « Conserver l'existant » ou « Prendre le fichier » ;
  - une case permet d'ignorer d'un coup toutes les lignes en conflit ;
  - le bouton d'enregistrement reste visible.
- **Organismes** :
  - un tableau liste les organismes et leurs destinataires ;
  - l'ajout et la modification se font dans des dialogues ;
  - les champs de commune ne s'affichent que pour une mairie ;
  - les organismes sans destinataire sont signalés.
- **Registre et envois** :
  - les filtres tiennent sur une seule ligne ;
  - les envois sont listés dans un tableau ;
  - une barre d'avancement montre les étapes : préparer, vérifier, envoyer.
