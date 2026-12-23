# fcnHelper — Catalogue des fonctions iAnseo

Outil pour les **développeurs de modules** : un moteur de recherche dans un catalogue des fonctions internes
d'iAnseo (tout le code du cœur, hors `Modules/`), pour savoir rapidement si une fonction existe déjà avant d'en
réécrire une. Le catalogue et l'interface sont **en anglais**.

Il recense 1646 fonctions (PHP côté serveur, JavaScript côté client) réparties en 14 sections : Common,
Accreditation, Api, Elimination, Final, HHT, Qualification, Participants, RunArchery, Scheduler, TV, Tournament,
Install et Root. Chaque entrée documentée indique sa description, ses paramètres, sa valeur de retour, ses
dépendances, des notes et ses thèmes.

## Accès

Menu **Modules > Tools > fcnHelper (iAnseo functions)**, une fois un concours sélectionné.

Le module est réservé au profil `AclRoot` (Super-Utilisateur) : le lien n'apparaît que pour lui, et la page comme
les appels AJAX refusent tout autre profil.

## Recherche et filtres

Dans la colonne de gauche :

- **Search** : nom de fonction, mot-clé ou dépendance ;
- **Side** : All / Server Side (PHP) / Client Side (JS) ;
- **Theme** : taxonomie fonctionnelle (base de données, sécurité / ACL, etc.) ;
- **Section** : une des 14 sections ci-dessus ;
- **Sort by** : pertinence, nom (A→Z ou Z→A), date de dernière modification du fichier source ;
- **Documented only** : n'affiche que les fonctions déjà documentées.

Un panneau **Cataloging progress** donne l'avancement par section. Cliquer sur un résultat affiche son détail à
droite.

### Badge « stale »

Une fonction documentée est marquée **stale** lorsque son fichier source a été modifié après la date de sa
documentation (`fileModifiedAt` > `catalogedAt`). C'est un signal de relecture, pas une preuve que la fonction a
changé : le badge se base sur la date du fichier, pas sur son contenu.

## Fichiers du module

| Fichier | Rôle |
| :-- | :-- |
| `menu.php` | Ajoute l'entrée au menu Modules > Tools (profil `AclRoot`). |
| `index.php` | Page de recherche (filtres, liste, détail, progression). |
| `ajax.php` | Actions JSON : `search`, `detail`, `meta`. |
| `lib/models.php` | Classe `FH_Catalog` : chargement du catalogue, recherche, tri, calcul du badge stale. |
| `js/fcnHelper.js` | Interface de recherche. |
| `css/fcnHelper.css` | Styles. |
| `data/sections/*.json` | Le catalogue : un fichier par section. |
| `data/themes.json` | Liste des thèmes. |
| `data/progress.json` | Compteurs d'avancement par section. |
| `tools/scan_inventory.php` | Scanner du code d'iAnseo (ligne de commande). |
| `tools/apply_enrichment.php` | Application d'un lot de documentation au catalogue (ligne de commande). |
| `PROGRESS.md` | Historique du projet et guide de reprise (voir ci-dessous). |

## Mettre à jour le catalogue

Les deux outils se lancent **en ligne de commande uniquement** (ils refusent de s'exécuter depuis le web) avec le
PHP d'iAnseo.

1. **Faire une copie du dossier `data/`** avant de scanner, par prudence.
2. **Scanner** : `php tools/scan_inventory.php [Section ...]`. Sans argument, toutes les sections sont scannées ;
   avec des noms de sections, seules celles-ci le sont. Le scanner ne fonctionne que si le module est placé dans
   l'arborescence d'iAnseo, car il part de là pour retrouver le code à analyser. Il ajoute les nouvelles
   fonctions, retire celles qui ont disparu, et conserve la documentation existante. Les fonctions déplacées de
   ligne sont retrouvées par fichier, classe et nom.
3. **Repérer ce qu'il faut revoir** : les entrées au badge « stale » dans l'interface.
4. **Documenter** : écrire un lot JSON (en anglais) d'objets contenant l'`id` fourni par le scanner et les champs
   à renseigner (`description`, `themes`, `parameters`, `returns`, `dependencies`, `notes`), puis lancer
   `php tools/apply_enrichment.php <Section> <fichier.json>`. Les entrées touchées sont marquées documentées et
   datées, et `data/progress.json` est mis à jour.

## Pour aller plus loin

[PROGRESS.md](PROGRESS.md) détaille l'historique du projet, les règles du scanner (notamment pour le JavaScript),
la structure des données et les pistes d'amélioration.
