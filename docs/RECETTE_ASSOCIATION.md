# Recette — annuaire, association et échanges administratifs

À exécuter sur une copie de la base après la migration 013, avant la mise en production. Les tests automatisés (`php tests/run_all.php`) couvrent déjà les règles ; cette recette vérifie les écrans et les données réelles.

## Annuaire et familles

1. Ouvrir une famille existante : les responsables apparaissent, la formule d'adressage du bulletin est inchangée.
2. Rattacher à cette famille un adulte déjà présent dans l'annuaire, puis le retirer : sa fiche est conservée.
3. Supprimer une famille de test : les élèves et les fiches adultes restent présents.
4. Créer un adulte sans famille (Association → Annuaire → « + Fiche adulte »).
5. Association → Contrôle : fusionner un doublon signalé et vérifier que familles, rôles et mandats sont repris.

## Association

1. Attribuer « Membre actif » à une personne, puis vérifier ses statuts à une date antérieure, comprise et postérieure (sélecteur « Situation au » de la fiche).
2. Ajouter le mandat « Président » : le dialogue affiche prérequis, effets et titulaire actuel ; le statut Bureau + CA apparaît avec sa justification.
3. Tenter un second président sur une période chevauchante : refus avec le nom du titulaire.
4. Tenter un mandat dont le rôle prérequis commence un jour trop tard : refus indiquant la date non couverte.
5. Raccourcir le rôle « Membre actif » avant la fin du mandat : refus indiquant le mandat impacté.
6. Retirer de sa famille un représentant des parents en cours de mandat : refus.
7. Mandats : nommer un titulaire depuis la carte d'une fonction vacante.
8. CA et Bureau : changer la date de référence, exporter en CSV, imprimer.
9. Échéances : vérifier les fins à 60 jours et l'export CSV.
10. Référentiels (administrateur) : modifier un libellé ; tenter de rendre « unique » une fonction ayant plusieurs titulaires simultanés : refus.

## Échanges administratifs

1. ONDE : importer la paire CSV Élèves/Responsables ; vérifier le plan (élèves, adultes, familles, inscriptions) avant d'appliquer.
2. Réimporter les mêmes fichiers : aucune création ; une confirmation de réimport est demandée.
3. Modifier un e-mail dans l'application puis réimporter : la différence est proposée (conserver l'existant / prendre le fichier).
4. Niveau absent de l'année : conflit, résolu en créant la classe puis « Réanalyser », ou en ignorant l'inscription.
5. SIECLE BEE : importer la paire XML ; un XML contenant un DOCTYPE ou une mauvaise version est refusé.
6. Tableur libre : définir la correspondance des colonnes, l'enregistrer comme modèle, l'appliquer à un second fichier.
7. Registre des effectifs : prévisualiser un mois, corriger un bloqueur (commune manquante), télécharger le XLSX et l'ouvrir dans Excel ou LibreOffice (accents, retours à la ligne, mise en forme de la trame).
8. Organismes : créer le rectorat et la mairie de chaque commune de résidence, avec au moins un contact e-mail ; déposer la trame.
9. Envois : préparer un envoi, télécharger chaque pièce jointe, puis envoyer (si le SMTP est configuré) et vérifier la copie dans « Éléments envoyés ».

## Sécurité et non-régression

1. Un enseignant sans qualification n'accède ni à Association ni à Échanges administratifs par URL directe (HTTP 403).
2. `/storage/`, `/tests/`, `/database/schema.sql` et `/.env` renvoient une interdiction.
3. Notes, bulletins PDF, conseil de classe et comptes fonctionnent comme avant.
4. Sauvegarde puis restauration complète sur une base de test.
