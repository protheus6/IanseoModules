# Blasons par catégorie (CustClass)

Module pour I@nseo qui simplifie la gestion des **blasons** d'un concours (table `TargetFaces`) : au lieu de
saisir des filtres de catégories à la main, on coche les catégories dans une grille. Le module contrôle aussi
que chaque catégorie a un blason par défaut, et permet de réaffecter les archers dont le blason n'est plus valable.

## Accès

Menu **Modules > Tools > Blasons par catégorie**, une fois un concours sélectionné.

Droits requis : modification des données du concours (`AclCompetition` / `cData` en lecture-écriture). Sans ce
droit, le lien n'apparaît pas dans le menu et la page refuse l'accès.

- L'enregistrement et la suppression d'un blason sont refusés si les données du concours sont verrouillées.
- La réaffectation des archers demande en plus le droit de modifier les participants (`AclParticipants` /
  `pEntries`) et une liste de participants non verrouillée.

## Contrôle des blasons par défaut

En haut de page, le module vérifie chaque catégorie (arme + classe) du concours :

- **sans blason par défaut** : la catégorie est listée, il faut cocher « Blason par défaut » sur un blason
  qui la couvre ;
- **avec plusieurs blasons par défaut** : la catégorie est listée avec les blasons en concurrence et celui
  qu'iAnseo retiendra (le premier selon son ordre de priorité).

Si tout est cohérent, aucun avertissement n'est affiché.

## Liste des blasons

Un tableau présente chaque blason du concours : nom, type de blason et diamètre pour chaque distance, résumé
lisible des catégories concernées, nombre d'archers qui l'utilisent, et les boutons **Modifier** / **Supprimer**.
Dans le résumé, les catégories pour lesquelles ce blason est le blason par défaut retenu sont en gras.

Les catégories affichées sont évaluées par MySQL à partir du filtre enregistré (`TfRegExp`, ou l'ancien filtre
`TfClasses`), exactement comme le fait iAnseo.

La suppression demande confirmation et prévient si des archers utilisent encore le blason : il faut alors
penser à les réaffecter.

## Éditeur de blason

Le bouton **Nouveau blason** (ou **Modifier** sur une ligne) ouvre l'éditeur :

- **Nom** (50 caractères maximum, unique dans le concours) et case **Blason par défaut** ;
- **Type de blason et diamètre** pour chaque distance du concours. Le diamètre est obligatoire, sauf pour
  les concours 3D et pour certains types de blason qui n'en ont pas besoin ;
- **Grille de catégories** : armes en lignes, classes en colonnes, seules les combinaisons autorisées sont
  proposées. Un clic sur un nom d'arme ou de classe coche toute la ligne ou toute la colonne. Une arme cochée
  en entier inclut aussi les catégories qui seraient ajoutées plus tard ;
- **Filtre généré** : l'expression régulière correspondant aux cases cochées est construite et compactée
  automatiquement (par exemple `S1H, S1F, S2H, S2F` donne `S[12][HF]`). Elle reste modifiable à la main : la
  grille se met alors à jour avec les catégories réellement touchées, et un message signale une expression
  invalide.

Le filtre est limité à **255 caractères** (taille de la colonne en base). Au-delà, l'enregistrement est refusé :
il faut répartir les catégories sur deux blasons. L'enregistrement est aussi refusé si le filtre ne correspond à
aucune catégorie du concours.

À l'enregistrement, le filtre est écrit dans `TfRegExp` et l'ancien filtre `TfClasses` est vidé. Si on modifie
un blason sans toucher à la grille ni au filtre, ses catégories ne sont pas réécrites.

## Réaffectation des blasons des archers

Après avoir modifié les blasons, le bouton **Réaffecter les blasons des archers** :

1. affiche un **aperçu** : pour chaque archer concerné, sa catégorie, son blason actuel et le nouveau blason.
   Si tous les archers ont déjà un blason autorisé, le module l'indique et ne propose rien ;
2. **Appliquer** met à jour le blason des archers listés.

La règle est celle de la liste des participants d'iAnseo : un blason encore autorisé pour la catégorie de
l'archer est conservé, sinon on prend le premier blason de la liste de priorité de la catégorie. Un archer
dont la catégorie n'a plus aucun blason se retrouve sans blason (« — »).

## Fichiers du module

| Fichier | Rôle |
| :-- | :-- |
| `menu.php` | Ajoute l'entrée « Blasons par catégorie » au menu Modules > Tools (selon les droits). |
| `index.php` | Page du module : tableau des blasons, éditeur, zone de réaffectation. |
| `ajax.php` | Actions JSON : `state`, `preview`, `save`, `delete`, `reassignPreview`, `reassign` (écritures en POST uniquement). |
| `lib/Fun_CustClass.inc.php` | Logique métier : catégories, génération et compactage du filtre, contrôle des blasons par défaut, enregistrement, réaffectation. |
| `custclass.js` | Interface : rendu de la liste, grille de catégories, aperçu du filtre, réaffectation. |
| `custclass.css` | Styles de la page. |

## Installation

Voir la procédure d'installation dans le [README principal](../../../README.md) puis celle du module
[Drag Drop Target](../../DragDropTarget/README.md), qui détaille pas à pas la copie du dossier dans
`Modules/Custom` d'I@nseo. Pour ce module, copier le dossier `CustClass` et redémarrer Apache.
