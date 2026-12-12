---
version: 1
slug: "server-src-views"
primary_target: "server/src/views"
related_targets: []
---

# Dashboard Chronik

Scope: toutes les pages du dashboard (`server/src/views`, `server/public/assets`). Mode Operate.

Audience et tâche : une seule personne, en pleine journée au bureau, qui veut savoir si elle en fait trop. Lecture en quelques secondes, entre deux tâches.

## Direction contract

THESIS: la journée se lit comme une ligne d'horaire de gare. Refuse le tableau de bord à tuiles KPI et cartes grises.

OWN-WORLD: affiche jaune des départs. Jaune franc en aplat, noir, blanc pur, filets noirs, colonnes strictes, heures en gras et minutes plus petites, une grotesque à largeur variable. Rouge réservé à l'instant présent.

STORY: la personne voit le total des 7 derniers jours, repère ce qui déborde, puis ouvre Tendances pour la moyenne par jour de la semaine sur la période choisie.

FIRST VIEWPORT: bandeau jaune avec le nom, les onglets et une phrase-bilan en très gros. Dessous, sur blanc, le tableau des 7 jours : Jour, Début, Fin, frise, Total, Notes.

FORM: candidate 1 de la liste ordonnée, choisie par l'utilisateur (carte Impeccable's pick) contre la candidate 6 tirée au sort, annuaire des marées. seed:954345512b4cfa5b. Signature : la ligne d'horaire de gare et les « Notes à consulter » en bas d'horaire. Les zones jaunes hors horaires et les catégories ont été retirées à la demande de l'utilisateur. Raises : Variable font specimen, hiérarchie par l'échelle seule ; Boarding pass, l'alerte reste affichée ; Orienteering map, une encre réservée à l'instant présent. Terminal yellow wayfinding fondu dans cette direction : mêmes aplats, sobriété du panneau.

FINISH: unreviewed and undocumented is unfinished; this build ends with the finish review, the verdict, DESIGN.md, and every shipping raster carrying its provenance
