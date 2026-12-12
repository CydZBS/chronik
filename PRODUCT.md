# Chronik

## Platform

web

## Product

Chronik mesure le temps de travail réel de son unique utilisateur sur un ou plusieurs PC Windows : seule une vraie activité au clavier et à la souris compte, jamais une session SSH ou tmux qui tourne en arrière-plan. Le travail loin du PC (réunions, conférences, appels) se saisit à la main et s'ajoute sans double compte.

## User and job

Une seule personne, qui ouvre le dashboard en pleine journée au bureau, dans une pièce éclairée, entre deux tâches. Sa question principale : est-ce que j'en fais trop ? Le dashboard doit faire ressortir les longues journées, les soirées, les week-ends et la tendance sur plusieurs semaines.

## Mechanism

Une frise par jour montre le temps réellement travaillé, plage par plage. Rien n'est stocké en sessions : le seuil d'inactivité s'applique à tout l'historique au moment de la lecture.

## Constraints

- Jamais de titre de fenêtre ni d'URL : seuls l'heure, le poste, l'application et le profil Chrome existent.
- Serveur PHP 8.4, MariaDB, JS vanilla, sans build. CSP `default-src 'self'` : aucune ressource externe, styles en ligne interdits.
- Auto-hébergé (Docker), protégé par un identifiant et un mot de passe.
- Journée logique coupée à 04:00, fuseau réglable (Europe/Paris par défaut). Le temps simultané sur plusieurs PC ne compte qu'une fois.
- Interface en français.
- Chiffres vrais uniquement : un manque de données se voit et ne se comble pas.
