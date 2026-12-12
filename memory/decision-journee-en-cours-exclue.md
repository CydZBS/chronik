---
name: decision-journee-en-cours-exclue
description: Aucun chiffre ne compte la journée en cours, les périodes s'arrêtent à hier et l'agenda montre aujourd'hui à part
type: decision
created: 2026-11-09
updated: 2026-12-11
---

Choix du 2026-11-09 : une journée pas finie fausse les totaux et les comparaisons. Toutes les périodes (agenda, tendances, applications, préréglages comme dates choisies) s'arrêtent donc à hier. `Period::parse` reçoit ce dernier jour clos, pas aujourd'hui.

L'agenda garde la ligne du jour en bas du tableau, marquée « en cours, non compté », pour suivre la journée en direct ; elle n'entre ni dans le bandeau ni dans la comparaison avec la semaine précédente. Elle n'apparaît que sur la page la plus récente.

Seule cette page se met à jour d'elle-même (demande du 2026-11-09) : `app.js` refait la requête toutes les 2 minutes tant que l'onglet est visible, et dès qu'on y revient après une absence plus longue, puis remplace le bandeau et `main.board` sans recharger. Deux minutes, parce que l'agent envoie ses plages chaque minute ; un onglet caché ne coûte aucune requête. Une semaine passée (`?fin=`) ne porte pas `data-refresh`.

La comparaison « X de plus qu'une semaine plus tôt » ne s'affiche que si la semaine précédente est entièrement mesurée (début >= `firstDate`) : le 2026-11-09, elle comparait 7 jours à un seul et annonçait 27h18 de plus.

Les durées s'écrivent sans espace (`27h18`).
