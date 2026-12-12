---
name: reference-chrome-aumid
description: Comment le profil Chrome se lit dans l'AppUserModelID, valeurs réelles relevées sur un PC
type: reference
created: 2026-10-31
updated: 2026-12-11
---

Valeurs relevées le 2026-10-31 sur un PC Windows 11 : `Chrome` pour le profil `Default`, `Chrome.UserData.Profile1` pour `Profile 1`, `Chrome.UserData.Profile2` pour `Profile 2`. Chromium assemble `<dossier User Data>.<dossier du profil>`, garde lettres, chiffres et points, et omet tout pour le profil par défaut. Le code est `chrome.Dir`.

Une fenêtre `chrome.exe` peut n'avoir aucun AUMID (boîte de dialogue) : `core.Builder` garde alors le dernier profil vu. Le suffixe de titre (`title_profile`) est resté vide sur 396 relevés : il ne sert à rien sur ce PC.
