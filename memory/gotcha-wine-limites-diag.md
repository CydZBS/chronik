---
name: gotcha-wine-limites-diag
description: Wine ne prouve que le chargement de l'exe et l'absence de plantage, pas l'AUMID ni le verrouillage
type: gotcha
created: 2026-10-30
updated: 2026-10-30
---

Sous Wine 10 (Debian trixie), `chronik-agent diag` tourne, mais `IPropertyStore.GetValue` renvoie `0x80004001` (non implémenté) et `WTSQuerySessionInformation` échoue. Sous Wine 8 (bookworm), un exe Go 1.26 plante au démarrage dans `runtime.loadOptionalSyscalls`.

**Why:** ces deux écarts viennent de Wine, pas du code, mais ils empêchent toute validation réelle du profil Chrome et du verrouillage.

**How to apply:** utiliser Wine sur trixie comme test de fumée, jamais comme preuve ; la validation passe par `docs/windows-checklist.md` sur un vrai PC.
