---
name: decision-evenements-saisis
description: Réunions, conférences et appels se saisissent à la main et s'unissent à l'activité des PC, sans double compte
type: decision
created: 2026-11-17
updated: 2026-12-11
---

Choix du 2026-11-17 : compter le travail loin du clavier. Trois types seulement (`meeting`, `conference`, `call`), un événement porte une ou plusieurs plages (`events` et `event_slots`), saisies sur `/evenements` ou par `bin/add-event.php`. « Modifier » rouvre le formulaire rempli (date tapée et plages relues depuis la première plage) et remplace l'événement entier, avec les mêmes contrôles qu'un ajout.

Comptage : `Report` fait l'union des plages des PC et des événements, comme il le fait déjà entre deux PC. Une minute au clavier pendant une réunion ne compte qu'une fois. Le total, les heures, les notes a à d, le début et la fin du jour incluent donc les événements. La page Applications reste sur les PC seuls (`pc_ms`). « Loin des PC » = la part d'un événement qui ne chevauche aucune activité au clavier, c'est-à-dire ce qu'il ajoute au total.

Les heures saisies sont l'heure murale de la date saisie, dans le fuseau de ce jour ([[decision-fuseaux-horaires]]) : une conférence à l'étranger se saisit à l'heure locale. Une fin avant le début passe au lendemain ; une plage de plus de 16h est refusée (« 9h-9h » est une faute de frappe). Un événement pas encore terminé est refusé : chiffres vrais uniquement. L'événement est rangé au jour logique de sa première plage (`Calendar::dateOf`) : un appel saisi le 10 à 1h15 apparaît le 9, partout.

Le motif est du texte libre (personne appelée, nom de la réunion). Écart assumé avec [[decision-donnees-minimales]] : il est lisible par quiconque accède au serveur, donc jamais d'information sensible dedans.

Un événement à cheval sur la coupure de 04:00 ne compte qu'une fois dans le nombre d'événements. Au-delà de 120 jours, la frise n'est plus dessinée et les événements ne restent visibles que dans les heures.
