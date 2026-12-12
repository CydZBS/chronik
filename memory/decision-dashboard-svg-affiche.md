---
name: decision-dashboard-svg-affiche
description: Graphiques en SVG rendu côté serveur plutôt que Chart.js, interface claire uniquement, univers de l'affiche des départs
type: decision
created: 2026-11-01
updated: 2026-12-11
---

Le plan prévoyait Chart.js embarqué. Les graphiques sont finalement dessinés en PHP (`server/src/Chart.php`) : pas de dépendance, tout s'affiche sans JS, et les coordonnées en pourcentage donnent des graphiques fluides dont le texte garde sa taille. La CSP `default-src 'self'` refuse les styles en ligne : position et taille restent dans les attributs SVG, la couleur dans `app.css`.

Interface claire uniquement : l'utilisateur consulte en pleine journée au bureau. L'univers a été choisi par l'utilisateur parmi les directions du skill Impeccable ; le système est décrit dans `DESIGN.md`, le produit dans `PRODUCT.md`.

Au-delà de 120 jours, `Report::days` ne garde pas les plages de chaque jour : PHP est limité à 128 Mo (réglage par défaut de l'image) et une colonne ne fait plus que quelques pixels. Le mur est alors dessiné heure par heure. Pour la même raison, une période est plafonnée à 366 jours.
