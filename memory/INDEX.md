# Mémoire Chronik

## Décisions

- [Code maison plutôt qu'un fork](decision-code-maison.md) - ManicTime n'est pas open source et la synchro d'ActivityWatch est encore marquée WIP
- [Données minimales](decision-donnees-minimales.md) - le serveur peut être lu par d'autres : ni titre de fenêtre, ni URL, ni domaine
- [Une seule mesure, sans catégories](decision-sans-categories.md) - pro, perso et à classer retirés, le jaune quitte les graphiques, l'agent envoie toujours l'application et le profil Chrome
- [Dashboard en SVG et affiche des départs](decision-dashboard-svg-affiche.md) - SVG rendu côté serveur à cause de la CSP, thème clair seul, plages abandonnées au-delà de 120 jours pour tenir dans 128 Mo
- [La journée en cours ne compte pas](decision-journee-en-cours-exclue.md) - toutes les périodes s'arrêtent à hier, l'agenda montre aujourd'hui à part
- [Événements saisis à la main](decision-evenements-saisis.md) - réunions, conférences et appels unis à l'activité des PC : un chevauchement ne compte qu'une fois
- [Fuseaux horaires déclarés à la main](decision-fuseaux-horaires.md) - table `timezones` remplie par `set-timezone.php`, un jour qui change de fuseau s'étire ou raccourcit

## Pièges

- [Agent collé à l'ancienne IP du serveur](gotcha-agent-connexion-keep-alive.md) - chaque envoi ouvre une connexion neuve, sinon un changement de serveur demande de relancer l'agent
- [Validation Windows limitée sous Wine](gotcha-wine-limites-diag.md) - Wine 10 n'implémente ni l'AUMID ni WTSSessionInfoEx, et Wine 8 ne lance pas un exe Go 1.26

## Références

- [Profil Chrome et AppUserModelID](reference-chrome-aumid.md) - `Chrome` = Default, `Chrome.UserData.Profile1` = Profile 1
- [Installer l'agent sur un PC](reference-installer-agent.md) - jeton par nom d'hôte, `installer.bat`, mise à jour, dossier de données, retrait
