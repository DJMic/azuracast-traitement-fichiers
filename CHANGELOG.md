# Changements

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
