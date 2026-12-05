# Recette de mise en service

Exécuter cette recette sur une préproduction isolée, avec le commit à livrer, une base MySQL ou MariaDB distincte et des données fictives. Tester sur une installation neuve ou reproduire la mise à niveau depuis la version déployée, selon le scénario de mise en service. Diriger les envois vers une boîte de test.

Lancer `php tests/run_all.php` et consigner le résultat des tests SQLite avec les observations de préproduction.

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

## Scolarité et documents

1. Créer une évaluation, saisir des notes et appréciations puis vérifier les moyennes, coefficients et cas « absent » ou « dispensé ».
2. En conseil de classe, enregistrer une appréciation générale, valider le bulletin et vérifier le verrouillage.
3. Télécharger les bulletins et relevés individuels et en lot. Vérifier le format A4, les accents, le logo, les longues appréciations, les sauts de page et la correspondance entre élèves et documents.
4. Si l’archivage immuable est requis, vérifier la conservation du PDF émis, son empreinte et la restitution du même fichier après correction puis restauration.

## Sécurité, reprise et données personnelles

1. Tester chaque profil avec un compte dédié. Vérifier les refus par URL directe pour les pages et téléchargements hors périmètre, y compris les PDF d’une autre classe. Confirmer la redirection vers HTTPS et le retrait de l’installateur.
2. Vérifier que les URL visant `/.env`, `/.git/`, `/database/schema.sql`, `/tests/` et les fichiers de `/storage/` renvoient un refus ou une absence de ressource sans exposer de contenu.
3. Restaurer une sauvegarde de la base et des fichiers sur une instance vide de test. Vérifier un compte, un dossier élève, ses notes, ses documents et un export PDF. Consigner la date du point de restauration et le délai mesuré.
4. Faire valider par l’établissement les habilitations, l’information des familles, la conservation des données, l’hébergement et la gestion des incidents. Si le RGPD s’applique, documenter le registre et la décision sur la nécessité d’une analyse d’impact.

## Procès-verbal

Indiquer le commit, la date, l’environnement (versions PHP et MySQL/MariaDB), le scénario de déploiement et les personnes ayant exécuté et validé la recette.

| Contrôle | Statut | Preuve ou référence d’anomalie |
| --- | --- | --- |
| Tests automatisés | À renseigner | |
| Installation ou mise à niveau | À renseigner | |
| Annuaire, association et échanges | À renseigner | |
| Notes, conseil, bulletins et relevés | À renseigner | |
| Habilitations et sécurité de l’hébergement | À renseigner | |
| Restauration de la base et des fichiers | À renseigner | |
| Protection des données | À renseigner | |
| Archivage immuable, si requis | À renseigner | |

Utiliser les statuts **Réussi**, **Échec**, **Non exécuté** ou **Sans objet** (avec justification). Une recette partielle doit indiquer les contrôles restant à exécuter. Consigner la décision de la direction, les réserves et la date. La mise en service avec des données réelles suppose la clôture des contrôles obligatoires et des anomalies bloquantes.
