---
name: decision-fuseaux-horaires
description: Les voyages se déclarent à la main, en une liste de changements de fuseau datés lue par Calendar
type: decision
created: 2026-11-09
updated: 2026-12-11
---

Les plages sont en UTC : un voyage ne change que l'affichage. Choix du 2026-11-09 : une liste tenue à la main, parce que les voyages sont rares. La table `timezones` dit « à partir de tel jour logique, tel fuseau ». Avant la première ligne, c'est `CHRONIK_TIMEZONE`. Commande : `docker compose exec app php server/bin/set-timezone.php <date> <zone>` (`--remove` pour retirer une ligne, sans argument pour lister).

Écartée pour l'instant : la détection par l'agent. Elle obligerait à mettre l'agent à jour sur chaque PC, ne marcherait que si Windows change lui-même de fuseau, et `Ingest` refuse tout champ inconnu. Si on la fait un jour, elle remplira la même table.

Un jour qui change de fuseau s'étire ou raccourcit : il va de la coupure de sa date, dans son fuseau, à la coupure du lendemain, dans le fuseau du lendemain (18h au départ pour Bangkok, 30h au retour). Les jours ne se chevauchent jamais. L'agenda signale « heure de Bangkok » sur les jours hors du fuseau par défaut.

Le jour du retour d'un fuseau plus à l'est dure plus de 24h et son horloge dépasse 24:00 (jusqu'à 34:00 pour Bangkok). `Calendar::hours` range ces heures en trop sur la dernière heure de nuit (03h) au lieu de les replier sur le matin du même jour. La fenêtre de l'agenda et le record « Arrêt le plus tardif » peuvent s'en trouver étirés cette semaine-là : accepté, c'est rare.

Une zone invalide insérée à la main en base fait tomber toutes les pages (exception dans le constructeur de `Calendar`) : toujours passer par `set-timezone.php`, qui vérifie la zone.
