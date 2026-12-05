# Scripts de reprise déjà exécutés

Ces fichiers ont servi aux reprises de données ponctuelles du 17/10/2026 et sont conservés pour traçabilité :

- `generate_annuaire_data_migration.php` : génération du script de reprise de l’ancien Annuaire (Laravel) dans lgs-ecsc ;
- `migrate_triade_grades.sql` et `generate_direct_grade_migration.py` : reprise des notes de Triade (tables `tria_*`).

**Ne pas les relancer après la migration 013** : ils écrivent l'ancien rattachement `guardians.family_id` et ne créent pas les lignes `family_guardians`. Pour une nouvelle reprise, utiliser le module **Échanges administratifs**.

Les tables `tria_matieres` et `tria_personnel` présentes en production ne sont pas utilisées par l'application ; elles peuvent être supprimées après validation de la reprise des notes.
