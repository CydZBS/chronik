# Chronik

> Mémoire vivante : lire memory/INDEX.md avant de toucher au code.

Suivi personnel du temps de travail sur un ou plusieurs PC Windows : seule l'activité réelle au clavier et à la souris compte, les sessions SSH et tmux en tâche de fond ne comptent pas. Le temps est affiché dans un dashboard web auto-hébergé. Installation et usage : `README.md`.

## Stack

- `agent/` : agent Windows en Go, un seul exe, compilé depuis Linux dans une image Docker épinglée. Pas de Go local.
- `server/` : PHP 8.4, MariaDB, JS vanilla, sans build. Image Docker à la racine (`Dockerfile`, `compose.yaml`, `docker/`).

## Commandes

```bash
scripts/agent-go.sh go test ./...   # tests de l'agent
scripts/build-agent.sh              # tests, vet Windows, dist/chronik-agent.exe
scripts/test-server.sh              # tests PHP, avec un MariaDB 10.11 jetable
APP_ENV=local php server/bin/seed-demo.php   # données de démonstration, base locale vide uniquement
```

Agent sur un PC : `reference-installer-agent` dans `memory/`.

Design : `PRODUCT.md` et `DESIGN.md` à la racine, à lire avant de toucher à l'interface.

Le docroot doit rester `server/public` : la racine du dépôt contient `.env` et les tests.

Une version se publie par un tag `vX.Y.Z` : la CI GitHub compile l'agent et joint `chronik-agent-windows.zip` à la release.

## Contraintes

- Jamais de titre de fenêtre ni d'URL complète, ni dans les traces ni en base. Le titre ne sert qu'à une comparaison en mémoire.
- L'agent n'applique aucun seuil d'inactivité : tout seuil se calcule à la lecture côté serveur.
- `GetLastInputInfo` se compare avec `!=`, jamais `>`.
- Le code Windows n'est validé que sur un vrai PC : `docs/windows-checklist.md`. Wine sert uniquement de test de fumée.
- `APP_ENV=local` active l'auto-login de développement : jamais sur un serveur exposé.
- Interface en français uniquement.
