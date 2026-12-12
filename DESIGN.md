---
name: Chronik
description: Le temps réellement travaillé, lu comme une affiche des départs
colors:
  yellow: "#ffd900"
  ink: "#0a0a0a"
  paper: "#ffffff"
  blue: "#2a5cff"
  red: "#e3051b"
  soft: "#575757"
  on-yellow: "#3b3200"
  hair: "#d9d9d9"
typography:
  verdict:
    fontFamily: "Archivo, Arial Narrow, sans-serif"
    fontSize: "clamp(2.3rem, 7vw, 5.6rem)"
    fontWeight: 400
    lineHeight: 1
    letterSpacing: "-0.02em"
  verdict-figure:
    fontFamily: "Archivo, Arial Narrow, sans-serif"
    fontWeight: 900
  heading:
    fontFamily: "Archivo, Arial Narrow, sans-serif"
    fontSize: "1.3rem"
    fontWeight: 800
    lineHeight: 1.2
  body:
    fontFamily: "Archivo, Arial Narrow, sans-serif"
    fontSize: "1rem"
    fontWeight: 400
    lineHeight: 1.45
rounded:
  none: "0"
spacing:
  side: "clamp(1rem, 3.4vw, 3rem)"
  section: "clamp(1.75rem, 4vw, 2.75rem)"
components:
  button:
    backgroundColor: "{colors.ink}"
    textColor: "{colors.paper}"
    rounded: "{rounded.none}"
    padding: "8px 14px"
  tab-active:
    backgroundColor: "{colors.paper}"
    textColor: "{colors.ink}"
    rounded: "{rounded.none}"
    padding: "9px 18px"
  note:
    backgroundColor: "{colors.ink}"
    textColor: "{colors.paper}"
    rounded: "{rounded.none}"
---

# Chronik

## Overview

L'affiche jaune des départs : aplat jaune, noir, blanc pur, filets noirs, colonnes strictes. C'est un outil consulté en pleine journée dans une pièce éclairée, donc un seul thème, clair. Le monde prête la typographie, la palette, la densité et une signature ; la navigation et les contrôles restent standard.

La signature : chaque journée se lit comme une ligne d'horaire de gare, et les « Notes à consulter » reprennent ses renvois. Le dépassement se dit par les notes et le total inversé, jamais par une couleur dans les données.

## Colors

- **Jaune** : bandeau de tête, page de connexion, message de données insuffisantes, survols. Jamais dans les graphiques.
- **Encre** : texte, filets, toutes les marques de données.
- **Bleu** : contour de focus uniquement.
- **Rouge** : réservé à l'instant présent sur la frise du jour.

## Typography

Archivo seule, auto-hébergée, en police variable. La hiérarchie vient de l'échelle et de la largeur : chiffres en 900 élargis (125 %), texte en largeur normale, axes et en-têtes de colonnes condensés (80 à 85 %). Les heures s'écrivent en gras, les minutes plus petites et plus légères, comme sur une affiche. Chiffres toujours tabulaires.

## Layout

Bandeau jaune pleine largeur, puis planche blanche à gouttière fluide. Les sections s'ouvrent par un filet noir de 3 px, sans carte ni fond. Les tableaux portent un filet de 3 px sous l'en-tête et de 1 px entre les lignes. Sous 760 px, chaque ligne de l'agenda s'empile et sa frise prend toute la largeur.

## Elevation & Depth

Aucune ombre. La profondeur vient des aplats et des filets. Seule l'infobulle flotte, en aplat d'encre.

## Shapes

Angles vifs partout, marques de données comprises.

## Components

- **Frise** : SVG en pourcentages, marques d'encre, pauses courtes en trait fin.
- **Événement saisi** (réunion, conférence, appel) : hachures d'encre sous les marques des PC, un peu plus hautes pour que leur contour reste visible. Seule exception à « pas de légende » : un carré hachuré sous l'agenda, quand la semaine en contient.
- **Note** : lettre blanche sur carré d'encre.
- **Total au-delà de 9h** : inversé en blanc sur encre.
- **Groupe de boutons** (période) : bordure de 2 px, état actif en encre pleine.

## Do's and Don'ts

- Dessiner chaque nouveau graphique en encre seule : une seule mesure, donc une seule couleur et pas de légende. Les événements saisis se distinguent par la hachure, jamais par une couleur.
- Dessiner les graphiques en SVG côté serveur : la CSP refuse les styles en ligne, positions et tailles restent dans les attributs.
- Ne pas ajouter de tuiles de chiffres-clés : le bilan s'écrit en une phrase dans le bandeau.
- Ne pas réutiliser le rouge pour une alerte ni le jaune pour décorer.
