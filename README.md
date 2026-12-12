# Chronik

Chronik mesure le temps que vous passez **vraiment** à travailler sur vos PC Windows. Seule une activité réelle au clavier ou à la souris compte : un PC allumé, une session SSH ou un tmux qui tourne en arrière-plan pendant que vous êtes ailleurs ne comptent pas.

Le résultat s'affiche dans un tableau de bord web que vous hébergez vous-même : la semaine jour par jour, plage par plage, avec les longues journées, les soirées, les nuits et les week-ends signalés, les tendances sur plusieurs semaines et le temps par application.

![Le tableau de bord de Chronik, données de démonstration](docs/dashboard.png)

## Ce que Chronik enregistre, et ce qu'il n'enregistre pas

- **Enregistré** : les plages d'activité (début, fin), le PC, le nom de l'exécutable au premier plan (`code.exe`, `chrome.exe`…) et le dossier du profil Chrome.
- **Jamais enregistré** : les titres de fenêtres, les URL, les domaines, les frappes. Le serveur refuse d'ailleurs tout ce qui ressemble à un titre ou à un domaine.
- Tout reste chez vous : il n'y a aucun service tiers, le serveur est le vôtre.

## Comment ça marche

```
PC Windows n°1 ─┐
PC Windows n°2 ─┼─ agent ──HTTPS──▶ serveur Chronik (PHP + MariaDB) ──▶ tableau de bord
PC Windows n°… ─┘
```

- Sur chaque PC, un **agent** (un seul `.exe`, sans installation système) relève toutes les 5 secondes si le clavier ou la souris ont servi, et quelle application est au premier plan. Il écrit d'abord tout dans un journal local, puis l'envoie au serveur chaque minute. Une coupure réseau ne fait rien perdre.
- Le **serveur** reçoit les plages de tous les PC et les fusionne : une minute passée sur deux PC à la fois ne compte qu'une fois.
- Le seuil d'inactivité (5 minutes par défaut) s'applique à la lecture : le changer recalcule tout l'historique.
- Un verrouillage de session ou une mise en veille coupe la plage en cours.

**Un seul PC ou plusieurs ?** Les deux. Chronik a été conçu pour suivre plusieurs PC (un fixe et un portable, par exemple) : chaque PC a son propre jeton, et en ajouter un se fait en une commande. Avec un seul PC, il suffit de n'en déclarer qu'un.

## Ce qu'il vous faut

- Un ou plusieurs PC sous **Windows 10 ou 11**.
- Une machine qui fait tourner **Docker** avec Compose pour le serveur : un petit VPS, un NAS, un serveur à la maison.
- Pour l'agent, le serveur doit être joignable en **HTTPS**. Le plus simple : un nom de domaine qui pointe vers le serveur, et le Caddy fourni s'occupe du certificat Let's Encrypt. Si vous avez déjà un reverse proxy (Traefik, Nginx, Caddy), branchez-le sur le port local de Chronik (voir « Avec votre propre reverse proxy »).

Le serveur est léger : PHP y est limité à 128 Mo de mémoire.

## Installer le serveur

```bash
git clone https://github.com/CydZBS/chronik.git
cd chronik
install -m 600 .env.example .env
```

Dans `.env` :

- `DB_PASSWORD` : un mot de passe pour la base, par exemple le résultat de `openssl rand -hex 24`.
- `CHRONIK_TIMEZONE` : votre fuseau horaire (`Europe/Paris` par défaut).
- Pour le HTTPS par le Caddy fourni : décommentez `COMPOSE_PROFILES=caddy` et mettez votre domaine dans `CHRONIK_DOMAIN`. Les ports 80 et 443 doivent être libres et le domaine doit déjà pointer vers la machine.

Puis :

```bash
docker compose up -d --build
```

La base se crée et se met à jour toute seule au démarrage. Sans Caddy, le serveur écoute sur `http://127.0.0.1:8080` (port réglable par `CHRONIK_PORT`), à brancher derrière votre reverse proxy.

### Avec votre propre reverse proxy

Sans Caddy, le serveur écoute sur `http://127.0.0.1:8080`. Votre proxy le joint par la passerelle Docker, dont l'adresse est `10.213.47.1`. Pour que la limite de tentatives de connexion compte chaque visiteur séparément, déclarez cette passerelle dans `.env` avec `CHRONIK_TRUSTED_PROXIES=10.213.47.1`, et vérifiez que votre proxy écrit lui-même l'adresse du visiteur dans l'en-tête `X-Forwarded-For`, au lieu de transmettre celui envoyé par le visiteur, qui peut y mettre n'importe quelle adresse. Avec Nginx, c'est le rôle de la dernière ligne :

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
}
```

Sans `CHRONIK_TRUSTED_PROXIES`, tout le trafic semble venir de la passerelle : la protection contre les essais de mots de passe tient toujours, mais un inconnu qui multiplie les essais peut bloquer votre propre connexion pendant 15 minutes.

### Créer votre compte

Le mot de passe doit faire au moins 12 caractères. Il est lu sur l'entrée standard pour ne pas rester dans l'historique du shell (commandes pour bash) :

```bash
read -rsp 'Mot de passe : ' PW; echo
printf '%s' "$PW" | docker compose exec -T app php server/bin/set-login.php moi
unset PW
```

Vous pouvez maintenant vous connecter sur `https://votre-domaine`. Le tableau de bord reste vide tant qu'aucun PC n'envoie de données.

## Installer l'agent sur un PC

1. **Créer un jeton pour ce PC**, sur le serveur. Le fichier doit porter le nom d'hôte du PC, celui qu'affiche la commande `hostname` dans un terminal Windows (ici `PC-BUREAU`) :

   ```bash
   (umask 077; docker compose exec -T app php server/bin/add-device.php bureau | tr -d '\r\n' > chronik-token-PC-BUREAU.txt)
   ```

   `bureau` est le nom sous lequel le PC apparaîtra dans le tableau de bord. Le jeton n'est délivré qu'une fois : il n'existe que dans ce fichier. Copiez le fichier sur le PC par un moyen sûr (clé USB, `scp`), puis supprimez-le du serveur : `rm chronik-token-PC-BUREAU.txt`.

2. **Télécharger l'agent** : `chronik-agent-windows.zip` dans la dernière [release](https://github.com/CydZBS/chronik/releases), à décompresser dans un dossier du PC. Copiez-y le fichier de jeton. Pour vérifier que le zip a bien été produit par la CI de ce dépôt (avec la GitHub CLI) : `gh attestation verify chronik-agent-windows.zip --repo CydZBS/chronik --signer-workflow CydZBS/chronik/.github/workflows/ci.yml`.

3. **Lancer `installer.bat`.** Il demande l'adresse du serveur (`https://votre-domaine`), vérifie le jeton auprès du serveur, copie l'agent dans `%LOCALAPPDATA%\Chronik`, le lance à chaque ouverture de session puis supprime le fichier de jeton. Aucun droit administrateur n'est nécessaire.

Les premières plages arrivent dans les 2 minutes. Comme la journée en cours n'est jamais comptée dans les totaux, les chiffres se remplissent à partir du lendemain ; celle d'aujourd'hui s'affiche à part, en direct.

> **Windows SmartScreen** : l'exécutable n'est pas signé, Windows peut afficher « Windows a protégé votre ordinateur ». Cliquez sur « Informations complémentaires », puis sur « Exécuter quand même ». Si vous préférez, compilez l'agent vous-même (voir plus bas).

### Ajouter un autre PC

Recommencez les trois étapes avec un nouveau jeton et un autre nom : `add-device.php portable`, fichier `chronik-token-<nom d'hôte du portable>.txt`. Le tableau de bord additionne automatiquement les PC, sans double compte.

### Mettre à jour, retirer un PC

- **Mettre à jour l'agent** : remplacer `chronik-agent.exe` par la nouvelle version, relancer `installer.bat`. La configuration est gardée.
- **Changer d'adresse de serveur** : `chronik-agent.exe install -url https://nouvelle-adresse`.
- **Désinstaller** : `desinstaller.bat` arrête l'agent et le retire du démarrage. Le journal reste dans `%LOCALAPPDATA%\Chronik`.
- **Révoquer le jeton d'un PC** : `docker compose exec -T app php server/bin/rotate-device.php bureau > /dev/null` (un nouveau jeton est créé et jeté aussitôt).

## Au quotidien

- **Agenda** : les 7 derniers jours, avec le début, la fin, la frise des plages, le total et des notes : **a** plus de 9h, **b** soirée après 20h, **c** nuit après minuit, **d** week-end travaillé.
- **Tendances** : la moyenne par jour de la semaine et l'évolution sur la période choisie.
- **Applications** : le temps par application, une ligne par profil Chrome.
- **Événements** : les réunions, conférences et appels passés loin du clavier se saisissent à la main. Ils s'ajoutent au total sans double compte avec l'activité des PC.

### Voyages et fuseaux horaires

Les plages sont stockées en UTC. Pour un séjour dans un autre fuseau, déclarez le changement de fuseau, puis le retour :

```bash
docker compose exec app php server/bin/set-timezone.php 2027-02-01 Asia/Tokyo
docker compose exec app php server/bin/set-timezone.php 2027-02-08 Europe/Paris
docker compose exec app php server/bin/set-timezone.php            # liste
```

### Réglages

Deux réglages vivent dans la table `settings` : `idle_threshold_min` (seuil d'inactivité, 5 minutes) et `day_cut_hour` (heure de coupure entre deux journées, 4h, pour qu'une soirée tardive reste sur la bonne journée). Pour les changer :

```bash
docker compose exec db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE" -e "UPDATE settings SET value = 10 WHERE name = \"idle_threshold_min\""'
```

## Mettre à jour le serveur

```bash
git pull
docker compose up -d --build
```

## Sauvegarder

```bash
(umask 077; docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb-dump -u"$MARIADB_USER" --single-transaction "$MARIADB_DATABASE"' | gzip > chronik-$(date +%F).sql.gz)
```

Pour restaurer :

```bash
gunzip -c chronik-AAAA-MM-JJ.sql.gz | docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"'
```

Chaque PC garde aussi son propre journal : en dernier recours, `chronik-agent.exe replay --since 2026-01-01` renvoie tout au serveur, qui ignore ce qu'il a déjà.

## Développer

L'agent est en Go, le serveur en PHP 8.4 sans framework ni étape de build, le JavaScript est vanilla. Aucun outil n'est à installer en local à part Docker et PHP.

```bash
scripts/agent-go.sh go test ./...   # tests de l'agent (Go dans une image Docker épinglée)
scripts/build-agent.sh              # tests, vet Windows, puis dist/chronik-agent.exe
scripts/test-server.sh              # tests PHP, avec un MariaDB 10.11 jetable
```

Pour travailler sur l'interface avec des données de démonstration, dans un clone de développement distinct de votre serveur et sur une base vide : `APP_ENV=local` et `CHRONIK_AUTO_LOGIN=1` dans `.env`, puis `docker compose exec -e APP_ENV=local app php server/bin/seed-demo.php`. L'ouverture sans mot de passe ne fonctionne qu'en accès direct sur `http://localhost:8080`, et seulement tant qu'aucun compte n'a été créé. **Malgré ces limites, n'utilisez jamais `APP_ENV=local` sur un serveur exposé** : le cookie de session n'y est plus réservé au HTTPS.

- `agent/` : l'agent Windows. Le code propre à Windows n'est validé que sur un vrai PC, en suivant `docs/windows-checklist.md`.
- `server/` : le serveur. Seul `server/public` est servi.
- `AGENTS.md`, `memory/` : les consignes et les décisions du projet (le pourquoi des choix), utiles aussi à un assistant de code.
- `PRODUCT.md`, `DESIGN.md` : le produit et le système visuel.

Une version se publie en poussant un tag `vX.Y.Z` : la CI compile l'agent, atteste sa provenance et joint `chronik-agent-windows.zip` et ses empreintes `SHA256SUMS` à la release GitHub.

## Limites

- Windows uniquement pour l'agent : pas de macOS ni de Linux.
- Un seul utilisateur par serveur.
- Interface en français uniquement.
- L'exécutable n'est pas signé, et il n'y a pas de mise à jour automatique de l'agent.

## Licence

[MIT](LICENSE). Police Archivo sous licence SIL Open Font License (`server/public/assets/fonts/OFL.txt`).
