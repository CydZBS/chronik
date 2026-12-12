---
name: reference-installer-agent
description: Installer ou mettre à jour l'agent sur un PC Windows - jeton par nom d'hôte, installer.bat, dossier de données, relance, retrait
type: reference
created: 2026-10-31
updated: 2026-12-11
---

1. Créer le jeton sans l'afficher, nommé d'après le nom d'hôte du PC : `docker compose exec -T app php server/bin/add-device.php <poste> | tr -d '\r\n' > chronik-token-<hôte>.txt` (avec `umask 077`). Le nom d'hôte est celui que donne `hostname` sous Windows.
2. Poser `chronik-agent.exe`, `installer.bat` et le fichier de jeton dans un même dossier du PC.
3. Lancer `installer.bat`. À la première installation, il demande l'adresse du serveur. Il vérifie le jeton auprès du serveur avant de toucher à quoi que ce soit, copie l'exe dans `%LOCALAPPDATA%\Chronik`, pose l'entrée `HKCU\...\Run\Chronik`, démarre l'agent, puis supprime le fichier de jeton.

Mise à jour : remplacer l'exe, relancer `installer.bat`. Sans fichier de jeton, la configuration existante est gardée. `chronik-agent install -url <adresse>` change de serveur sans nouveau jeton.

Dans `%LOCALAPPDATA%\Chronik` : `config.json` (adresse et jeton), `journal-AAAA-MM.jsonl`, `cursor.json`, `agent.log`. Le journal fait foi : `chronik-agent replay --since AAAA-MM-JJ` renvoie tout, le serveur ignore ce qu'il a déjà.

`chronik-agent import-trace <trace>` passe une trace `diag` dans le même code que l'agent. Sous Linux avec `CHRONIK_HOME`, c'est le test de bout en bout sans Windows.

L'exe est en sous-système GUI pour tourner sans fenêtre : `diag`, `install` et `uninstall` récupèrent la console du `.bat` par `AttachConsole`. C'est pour cela que l'adresse se demande dans `installer.bat` (`set /p`) et non dans l'exe : la lecture du clavier depuis une console récupérée n'a pas été vérifiée.

Retirer un PC : `chronik-agent uninstall` garde `config.json`, et le jeton reste valide. Le révoquer avec `rotate-device.php <poste> > /dev/null`, qui crée un nouveau jeton et le jette aussitôt.

Risque accepté : l'exe n'est pas signé (SmartScreen avertit au premier lancement) et il n'y a aucune mise à jour automatique.
