# CustomUpdater — Mise à jour des modules

Page d'**administration** (ACL `AclRoot`, comme FillPhase/fcnHelper) qui met à jour les modules du dépôt
depuis leurs releases GitHub (dépôts définis dans `modules.json`).

## Accès
Menu **Tools → Mise à jour des modules**, ou `Modules/Custom/CustomUpdater/`.

## Fonctionnement
- Liste chaque module connu (Beursault, CustomClasses, CustomUpdater, DragDropTarget, FillPhase,
  FunctionHelper, Impression) avec sa version installée (lue dans `version.json`, « dev » s'il est absent)
  et la dernière release disponible.
- Une section par dépôt (clé `repositories` de `modules.json`), chacune avec sa liste de modules et sa liste
  déroulante **Branche** (clé `branches` du dépôt, la première est celle par défaut) : choisit le zip
  `<branche>_<Module>_<version>.zip` de la release. Un module sans zip pour cette branche apparaît « aucune release ».
- **Réinstaller** : bouton affiché quand le module est à jour, pour forcer le re-téléchargement et l'écrasement des fichiers (même version).
- **Mettre à jour / Installer** : télécharge le zip de la release, vérifie que **tous** ses fichiers sont dans le
  périmètre du module (sinon refus, rien n'est écrit), sauvegarde les fichiers actuels dans
  `Modules/Custom/CustomUpdater/backup/<Module>_<date>.zip`, puis extrait à la racine d'iAnseo.
- Seules les URL `https://github.com/<dépôt>/releases/download/…` sont acceptées.

## Prérequis
Extensions PHP `curl` et `zip`, droits d'écriture du serveur web sur les dossiers des modules.

### Erreur « SSL certificate problem »
PHP sous Windows n'a pas toujours de certificats racine. La vérification SSL n'est jamais désactivée ; le module essaie,
dans l'ordre : le magasin de certificats de Windows (PHP >= 8.2), `curl.cainfo`/`openssl.cafile` de `php.ini`, puis un
fichier `cacert.pem`. Solution simple : télécharger <https://curl.se/ca/cacert.pem> et le placer dans
`Modules/Custom/CustomUpdater/cacert.pem` (ignoré par git), ou renseigner `curl.cainfo` dans `php.ini` puis redémarrer Apache.

## Ajouter un module au registre
Ajouter une entrée dans `modules` du dépôt concerné dans `modules.json` (à côté de `index.php`) avec les mêmes `paths` que son
`.github/modules/<Nom>/module.json`.

## Ajouter un dépôt
Ajouter un objet dans `repositories` : `{ "label": "…", "repository": "propriétaire/dépôt", "branches": ["main"], "modules": { … } }`.
Les releases du dépôt doivent suivre la même convention (tag `<Module>-v<x.y.z>`, zip `<branche>_<Module>_<x.y.z>.zip`).
