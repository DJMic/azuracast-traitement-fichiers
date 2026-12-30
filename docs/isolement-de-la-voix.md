# Fin de l'intro : la piste de l'isolement de la voix

Ce document garde la trace d'une piste **mise de côté pour le moment** (décembre 2026) : détecter le début du chant en isolant la voix. Le plugin n'utilise aujourd'hui que les paroles synchronisées de LRCLIB ; un titre introuvable garde un `intro_end` vide.

## Pourquoi l'analyse du son a été abandonnée

Deux méthodes ont été essayées, toutes deux fondées sur l'énergie du son dans la bande des fréquences de la voix (280–3 400 Hz), au centre du mixage et sur les côtés :

- **la méthode de MCast** : une seconde de « voix probable » au-dessus d'un seuil tiré du morceau ;
- **la version 1.5 du plugin** : 75 s analysées, voix présente presque sans interruption pendant 5 s.

Sur de vrais titres, elles se trompent lourdement. Le seuil est calé sur les passages forts (le refrain), et ces mesures ne distinguent pas une voix d'un instrument. Sur « J'aurais voulu te dire », par exemple, la voix arrive sans que le niveau au centre monte : seuls les côtés baissent. Une règle de « marche » (saut de niveau ou d'écart centre/côtés par rapport à l'intro), même réglée sur les quatre titres ci-dessous, restait fausse de 14 s au maximum.

## Ce qui fonctionne : isoler la voix

Le modèle **UVR-MDX-NET-Voc_FT** sépare la voix des instruments. Le chant commence là où la voix isolée dépasse −35 dBFS, puis reste présente dans au moins 60 % des 2 secondes suivantes.

| Titre | Chant (relevé à l'oreille) | Plugin 1.5 | MCast | Voix isolée |
|---|---|---|---|---|
| François Feldman – Comme une évidence | 7,5 s | 42,5 s | 7,8 s | **7,7 s** |
| François Feldman – J'aurais voulu te dire | 16,4 s | 40 s | 35,8 s | **16,4 s** |
| Ginie Line – Un simple pas | 9,1 s | 16,5 s | 8,8 s | **9,1 s** |
| Sananda Maitreya – If You Let Me Stay | 1,7 s | 54 s | 19,3 s | **1,7 s** |

(Valeurs de MCast converties en début de chant : son résultat + sa marge de 0,8 s.)

![Voix isolée des quatre titres](isolement-de-la-voix.png)

Limite : des « la la la » sont une vraie voix, ils comptent donc comme le début du chant. LRCLIB, interrogé en premier, évite ce cas quand il connaît le titre.

## Coût mesuré

Mesures sur 2 cœurs, avec le prototype [`prototype/isolement_voix.py`](prototype/isolement_voix.py) (numpy + onnxruntime, **sans PyTorch**) :

- **disque** : modèle de 64 Mo, onnxruntime environ 66 Mo, numpy environ 54 Mo ;
- **temps** : le son est traité par tranches de 5,8 s et le calcul s'arrête dès que le chant est confirmé, soit 8 à 30 s par titre sur ces quatre exemples (60 s pour 45 s de son traitées en entier) ;
- **mémoire** : environ 1,5 Go pendant le calcul (2,8 Go sans les réglages mémoire d'onnxruntime).

Le prototype donne exactement les mêmes résultats que l'outil complet `audio-separator`.

## Intégration envisagée

- **Un conteneur Docker séparé**, ajouté par `bin/setup.sh` : AzuraCast n'a pas ces bibliothèques Python, et une installation dans son conteneur serait effacée à chaque mise à jour. Le conteneur peut être limité (par exemple un cœur et 2 Go) pour ne jamais concurrencer la diffusion.
- **Le plugin lui enverrait le début du fichier** (décodé par FFmpeg) et recevrait le début du chant.
- **Seulement pour les titres que LRCLIB ne connaît pas**, avec la marge et les règles actuelles (jamais avant le cue_in, valeur existante jamais remplacée).
