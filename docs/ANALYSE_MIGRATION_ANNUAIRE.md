# Comparaison Annuaire et lgs-ecsc

Sources analysées le 17 octobre 2026 : `u738017606_annuaire.sql` et `u738017606_LGSECSC_V4-2.sql`. Les dumps ont été chargés dans deux bases MySQL temporaires isolées. Aucun SQL source n'a été exécuté sur la production.

## Résultats

| Domaine | Annuaire | lgs-ecsc avant migration | Traitement |
|---|---:|---:|---|
| Adultes | 72, dont 69 actifs | 20 responsables | rapprochement nominatif, 56 créations, conservation des 3 archives |
| Élèves | 55 | 49 | rapprochement par INE puis identité/date, 11 créations |
| Rôles explicites | 55 | 1 | reprise des 55 affectations et fusion de la période déjà présente |
| Mandats/fonctions | 9 | 1 | reprise des 9 mandats et fusion de la période déjà présente |
| Familles | relations concernant 55 élèves | 10 familles | constitution de 25 foyers source et réemploi des familles existantes |
| Inscriptions | 55 historiques, dont 50 en 2026-2027 | 49 inscriptions | ajout lorsque l'année et le niveau existent |

Les sept codes de rôle et les onze codes de fonction sont identiques dans les deux applications. lgs-ecsc ajoute des règles de cardinalité, de prérequis et de civilité, sans perdre de fonction issue de l'Annuaire.

## Résultat du test de migration

Sur une copie de `u738017606_LGSECSC_V4-2.sql`, la migration produit :

- 60 élèves au total, dont les 55 personnes source identifiées ;
- 76 adultes au total, dont les 72 personnes source identifiées ;
- 56 élèves rattachés à une famille ; les quatre autres sont des données propres à lgs-ecsc sans relation source ;
- 54 adultes rattachés à une famille ; les autres sont notamment des enseignants, intervenants ou membres institutionnels indépendants ;
- 25 familles source, toutes avec une adresse familiale renseignée après consolidation ;
- 55 affectations de rôle et 9 affectations de fonction après fusion des deux périodes préexistantes qui se chevauchaient ;
- 55 inscriptions scolaires.

Le contrôle de cohérence associatif exécuté après migration ne remonte aucune anomalie.

Un second passage conserve exactement les mêmes volumes. La migration est donc idempotente.

## Règles de rapprochement

1. Les élèves sont rapprochés par INE, puis par nom, prénom et date de naissance.
2. Les adultes sont rapprochés par nom et prénom. Les adresses et coordonnées existantes dans lgs-ecsc restent prioritaires ; les champs vides sont complétés depuis l'Annuaire.
3. Les foyers sont reconstruits à partir des relations parent/enfant. Une famille lgs-ecsc déjà reliée à l'un de ses membres est réutilisée.
4. L'adresse de la famille est complétée avec l'adresse du premier adulte du foyer qui en possède une. Une adresse déjà présente dans lgs-ecsc n'est jamais écrasée.
5. Les rôles et mandats sont rapprochés par leur code fonctionnel et leur période exacte.
6. Les inscriptions sont ajoutées uniquement lorsqu'une année scolaire de même nom et une classe de même niveau existent dans lgs-ecsc.

## Périmètre non transféré

Les tables techniques Laravel (`cache`, sessions, files d'attente, migrations, permissions) ne sont pas importées. Les historiques de fichiers génériques, modèles d'import et envois officiels restent dans le dump source : ils décrivent l'exploitation de l'ancienne application et ne correspondent pas à des personnes, familles, rôles ou inscriptions à fusionner. Les échanges futurs sont pris en charge par le module Échanges administratifs de lgs-ecsc.
