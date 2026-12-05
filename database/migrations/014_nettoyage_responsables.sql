-- Mise à jour 014 — Nettoyage différé des anciennes colonnes de guardians.
--
-- À exécuter UNIQUEMENT après la recette complète de la version 013 et une
-- période de production stable. Depuis la 013, le rattachement d'un adulte à
-- une famille est porté par family_guardians : ces colonnes ne sont plus lues
-- ni écrites par l'application. Sauvegardez la base avant exécution.

ALTER TABLE guardians
  DROP COLUMN IF EXISTS family_id,
  DROP COLUMN IF EXISTS relationship,
  DROP COLUMN IF EXISTS legal_guardian,
  DROP COLUMN IF EXISTS receives_bulletin,
  DROP COLUMN IF EXISTS display_order;

INSERT INTO schema_migrations (version) VALUES ('014')
ON DUPLICATE KEY UPDATE applied_at = applied_at;
