# Changements

## 1.6.1

- **Compatibilité avec AzuraCast et Liquidsoap 2.5.** Le plugin fonctionne sans changement. Seule la vérification de `bin/setup.sh --verifier` est corrigée : elle affichait à tort « AzuraCast ne semble plus donner la priorité aux points de cue personnalisés », parce qu'AzuraCast a déplacé ce code de `Annotations.php` vers `CuePoints.php`. Les deux emplacements sont maintenant reconnus.

## 1.6.0

- **Fin de l'intro : LRCLIB uniquement.** L'analyse du son est retirée : sur de vrais titres, elle se trompait jusqu'à 40 s (par exemple 42 s au lieu de 7,5 s). Un titre introuvable dans LRCLIB, sans paroles synchronisées, instrumental ou sans artiste/titre garde un `intro_end` vide.
- « Analyser ces fichiers » redemande à LRCLIB les titres qu'il ne connaissait pas.
- LRCLIB ne répond pas : le fichier est redemandé au passage suivant.
- La recherche de l'intro ne télécharge plus aucun fichier.
- L'interrupteur « Chercher d'abord dans LRCLIB » disparaît (LRCLIB est la seule méthode).
- La piste de l'isolement de la voix (mesures, coûts, prototype) est documentée dans `docs/isolement-de-la-voix.md`.

## 1.5.1

- **Une seule tentative vers LRCLIB** : s'il ne répond pas, l'analyse du son prend le relais tout de suite (au lieu de trois nouveaux essais espacés d'une heure). Après un refus, LRCLIB n'est plus interrogé jusqu'à la fin du passage en cours, pour respecter sa limite de débit.

## 1.5.0

- **Fin de l'intro d'après les paroles synchronisées de LRCLIB** (base gratuite et ouverte, sans clé) : début du chant = première ligne de vraies paroles, les vocalises (« la la la », « oh oh », « yeah »…), chœurs entre parenthèses, crédits et titre à 0:00 étant ignorés. Paroles retenues seulement si leur durée correspond au fichier à 2 s près. Titre instrumental : champ laissé vide. LRCLIB indisponible : nouvel essai une heure plus tard, trois fois au plus. Interrupteur dans l'onglet (activé par défaut). Seuls l'artiste, le titre, l'album et la durée sont envoyés.
- **Analyse du son améliorée** quand le titre n'est pas dans LRCLIB : 75 s analysées au lieu de 45, et le chant commence là où la voix est présente presque sans interruption pendant 5 s ; les apparitions brèves sont ignorées.
- **Marge par défaut : 0,5 s** (au lieu de 0,8 s). Une marge déjà enregistrée dans l'onglet est conservée.
- `traitement-fichiers:analyser` affiche côte à côte le résultat de LRCLIB et celui de l'analyse du son.
- Un fichier qui a déjà ses points de cue et dont LRCLIB donne l'intro n'est plus téléchargé.

## 1.4.0

- **Détection de la fin de l'intro**, enregistrée dans le champ personnalisé `intro_end` : début de la voix (méthode de MCast, analysée par FFmpeg depuis le début du fichier) moins une marge réglable (0,8 s par défaut), arrondi au dixième vers le bas, jamais avant le cue_in. Activable séparément. Champ laissé vide si aucune voix n'est trouvée dans les 45 premières secondes. Fichiers de moins de 60 s, de plus de 8 minutes et des répertoires exclus ignorés. Une valeur existante n'est jamais remplacée.
- Bouton pour créer le champ `intro_end` s'il manque (administrateurs des champs personnalisés), et avertissement si une attribution automatique effacerait ses valeurs.
- Interrupteur séparé pour les points de cue : on peut n'utiliser que la détection d'intro.
- Un seul téléchargement par fichier quand les deux analyses sont nécessaires.
- `traitement-fichiers:analyser` affiche (et enregistre avec `--enregistrer`) aussi `intro_end`.
- Vérification de compatibilité étendue aux champs personnalisés.

## 1.3.0

- Toutes les valeurs sont enregistrées avec **un seul chiffre après la virgule**, comme `amplify`, arrondies pour ne jamais couper de son : `cue_in` vers le bas (au plus 0,09 s de silence gardé avant la musique), `cue_out` vers le haut (vers le bas s'il dépasserait la durée connue d'AzuraCast), `fade_out` vers le bas, et `cross_start_next` = `cue_out − fade_out`.
- La mesure du cue_in reste faite à 10 ms près.

## 1.2.0

- **cue_in vraiment précis** : il est placé là où le son dépasse le seuil de début, à 10 ms près. Jusqu'ici, la mesure de Liquidsoap (fenêtres de 400 ms, une valeur toutes les 100 ms) plaçait le cue_in 0,1 à 0,2 s trop tôt, et à 0 pour tout son commençant dans les 0,4 premières secondes. Une seconde passe mesure maintenant le début du fichier par blocs de 10 ms (pondération EBU R128). Environ 0,05 s de calcul en plus par fichier.
- Les fichiers déjà analysés ne sont pas recalculés automatiquement (le plugin ne remplace jamais une valeur existante).

## 1.1.0

- Exclusion par **répertoires** au lieu des playlists : les fichiers des répertoires cochés, sous-répertoires compris, ne sont jamais analysés. L'onglet présente les répertoires des médias en arbre, avec leur nombre de fichiers et un filtre quand il y en a beaucoup. Un répertoire exclu qui n'existe plus est signalé.
- La liste des répertoires est tirée de la base d'AzuraCast : le stockage (S3…) n'est jamais listé.
- Les playlists exclues des versions précédentes ne sont pas reprises : cochez les répertoires à exclure.

## 1.0.1

- Correction : l'onglet ne se chargeait pas (« Table 'station_playlist' doesn't exist »). La table des playlists d'AzuraCast s'appelle `station_playlists`. La lecture des playlists est maintenant couverte par les tests.

## 1.0.0

Première version.

- Analyse en arrière-plan des nouveaux fichiers dont les six points de cue personnalisés sont vides : `cue_in` précis, `cue_out`, `fade_in`, `fade_out`, `cross_start_next` et `amplify` (cible −14 LUFS, arrondi à 0,1 dB).
- Onglet « Traitement Fichiers » dans les paramètres de la station, entre « AutoDJ » et « HLS » : activation, trois seuils, playlists exclues, analyse des fichiers existants.
- Attente de la fin du traitement d'AzuraCast (file « media » vide, 60 s après le traitement) et, avec S3, de la fin du transfert du fichier.
- Fichiers de plus de 8 minutes ignorés.
- Commandes `traitement-fichiers:analyser` et `traitement-fichiers:executer`.
- Installation, mise à jour, vérification de compatibilité (`bin/setup.sh --verifier`) et désinstallation.
