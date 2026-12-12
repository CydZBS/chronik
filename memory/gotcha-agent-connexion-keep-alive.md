---
name: gotcha-agent-connexion-keep-alive
description: L'agent ouvre une connexion neuve à chaque envoi, sinon il resterait collé à l'ancienne IP après un changement de serveur
type: gotcha
created: 2026-11-17
updated: 2026-12-11
---

Le 2026-11-17, le serveur a changé d'IP. Les deux agents ont continué d'envoyer à l'ancien serveur, qui répondait 404, jusqu'à leur relance : le serveur n'a reçu aucun `POST /api/ingest` pendant environ une heure, même après un `ipconfig /flushdns` sur le PC.

**Why:** le client HTTP de Go garde la connexion ouverte, et un envoi par minute l'empêche de rester inactive les 90 s qui la fermeraient. L'agent ne refaisait donc jamais la résolution DNS. Depuis, chaque envoi ouvre une connexion neuve (`DisableKeepAlives`), qu'il ait réussi ou non : une ancienne instance qui répondrait 200 garderait sinon l'agent, et les données partiraient dans la mauvaise base.

**How to apply:** ne pas réactiver le keep-alive du client d'envoi. Pendant une migration, ne pas laisser l'ancienne instance accepter des envois après la copie de la base : rien ne serait renvoyé au nouveau serveur, sauf par un `chronik-agent replay --since`. Baisser le TTL du domaine avant la bascule : certains résolveurs publics rendaient encore l'ancienne IP une heure après.
