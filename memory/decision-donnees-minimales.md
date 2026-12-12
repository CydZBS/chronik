---
name: decision-donnees-minimales
description: Le serveur ne stocke que le strict minimum, parce qu'il peut être lisible par d'autres que son utilisateur
type: decision
created: 2026-10-30
updated: 2026-12-11
---

Chronik a d'abord tourné sur un serveur partagé : un login personnel arrête les visiteurs web, pas les personnes qui administrent la machine. Le même cas se présente sur un VPS mutualisé, chez un hébergeur, ou dès qu'un tiers a accès aux sauvegardes.

En conséquence, seuls sont stockés les plages horaires, le PC, le nom de l'application et le dossier du profil Chrome. Pas de titre de fenêtre ni d'URL, pas de domaine. `Ingest` refuse tout champ inconnu et tout nom d'application qui ressemble à un titre ou à un domaine, même venant d'un agent bogué.

Seule exception : le motif libre d'un événement saisi à la main ([[decision-evenements-saisis]]).
