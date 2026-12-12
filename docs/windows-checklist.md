# Validation sur les vrais PC

À dérouler sur chaque PC après une modification du code Windows. Lancer `lancer-diag.bat` depuis le dossier où se trouve `chronik-agent.exe`, puis enchaîner les étapes sans se presser. La trace `chronik-diag-<hôte>.jsonl` s'écrit dans ce dossier. Elle ne contient aucun titre de fenêtre.

1. Noter si Windows Defender ou SmartScreen bloque l'exe, et le message exact.
2. Cliquer dans une fenêtre de chaque profil Chrome, au moins 10 s chacune.
3. Ouvrir la Calculatrice ou les Paramètres Windows, puis le terminal SSH.
4. Win+L, attendre 30 s, déverrouiller.
5. Laisser le PC sans y toucher pendant 1 min, avec tmux qui tourne.
6. Mettre le PC en veille 1 min, puis le réveiller (sauf si cela coupe le travail en cours).
7. Si vous utilisez le Bureau à distance ou AnyDesk entre vos PC : faire le test.
8. Fermer la fenêtre, ou Ctrl+C.

Ce que la trace doit prouver :

| Sujet | Attendu |
|---|---|
| Profil Chrome | `aumid` ou `title_profile` différent pour chaque profil |
| Verrouillage | `locked=true` pendant l'étape 4 |
| Inactivité | `input_changed=false` pendant l'étape 5 |
| Veille | `wall_gap_ms` proche de la durée de la veille |
| UWP | `app` donne la vraie application, pas `applicationframehost.exe` |

## Agent installé

| Sujet | Vérification |
|---|---|
| Installation | `installer.bat` affiche « Chronik est installé » |
| Envoi | Le dashboard montre le poste avec un dernier envoi de moins de 2 minutes |
| Démarrage | Fermer puis rouvrir la session Windows : le dernier envoi repart seul |
| Coupure réseau | Couper le Wi-Fi 5 min en travaillant : les plages arrivent au retour du réseau |
| Veille | Après une vraie veille, la plage est coupée sur le dashboard |
