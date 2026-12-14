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
