# Régie vidéo (VideoDirector)

Module pour I@nseo qui pilote les **écrans vidéo** d'une compétition de tir à l'arc : listes, résultats,
phases finales, podiums, programme, annonces, bandeaux et horloge, sur autant d'écrans que nécessaire.

Chaque écran est une page web plein écran, ouverte dans le navigateur d'un téléviseur du réseau local
(une adresse par écran). La **régie** choisit ce que chaque écran affiche. Les écrans se mettent à jour tout
seuls quand les scores changent dans Ianseo.

## Accès

- **Régie** : menu **Video Director > Régie vidéo**, une fois un concours sélectionné.
  Droits requis : *Modules* ou *Sorties* en lecture-écriture.
- **Écrans** : `http://<serveur>/Modules/Custom/VideoDirector/player.php?s=N` (N = numéro de l'écran).
  Pas de mot de passe : à réserver à un réseau local. Plusieurs téléviseurs peuvent ouvrir la même adresse.

Les écrans affichent le concours qui était sélectionné à la dernière ouverture de la régie.

## Principe

| Notion | Rôle |
|---|---|
| **Écran** | Une adresse, un téléviseur. Il joue une scène avec un thème. |
| **Scène** | Suite de **pas** joués les uns après les autres (en boucle ou non). |
| **Pas** | Un affichage (liste, finales, podium…) avec ses options, une durée et une transition. |
| **Thème** | Couleurs, police et images, communs à tous les affichages. |
| **Affichage personnalisé** | Page libre (titres, textes, images) utilisable comme pas de scène. |
| **Bandeau** | Message prédéfini affiché par-dessus la scène. |
| **Preset** | Une scène par écran, pour changer tous les écrans en un clic. |

## Onglet Écrans

Deux vues : **Cartes** (un aperçu et des commandes par écran) et **Mosaïque** (écrans côte à côte, commandes de
l'écran sélectionné à droite).

Pour chaque écran : choisir la **scène** et le **thème**, passer au pas précédent ou suivant, **figer** ou reprendre,
recommencer, **recharger** la page, **éteindre** et rallumer l'écran (fondu au noir), révéler le **podium** marche par marche,
afficher un **bandeau** et l'**horloge**.

En haut : ajouter un écran, lancer une scène sur tous les écrans, tout rafraîchir, **page noire** ou **tout rallumer**,
appliquer un **preset**. Une pastille verte indique qu'un écran est connecté ; son survol liste les appareils connectés.

## Scènes

Une scène a un nom, une option de boucle et trois images du cadre Ianseo à afficher ou non
(logo en haut à gauche, en haut à droite, bandeau du bas).

Chaque pas se règle séparément : affichage et options, durée en secondes (0 = attente manuelle), transition d'entrée.
La case **« Fin de défilement »** fait passer au pas suivant dès que le défilement d'une liste est terminé.
Les pas se réordonnent par glisser-déposer, se replient, se dupliquent et se désactivent sans être supprimés.
Un aperçu montre le pas sélectionné.

### Affichages disponibles

| Affichage | Contenu |
|---|---|
| **Résultats de qualification (par épreuve)** | Classement de chaque épreuve. |
| **Résultats de qualification (par catégorie)** | Classement par arme, sexe et classe d'âge. |
| **Liste des cibles** | Les archers d'un départ avec leur cible. |
| **Liste des archers (par catégorie)** | Les archers regroupés par catégorie. |
| **Score en direct** | Les archers d'un départ avec les flèches de la volée en cours, les scores et l'avancement, au fil de la saisie. |
| **Phases finales (individuel / équipes)** | Tableau des finales, avec option « montante-descendante ». |
| **Poules - Round Robin** | Classement des poules, rencontres de chaque tour ou d'un tour. |
| **Podium (individuel / équipes)** | Révélation manuelle ou automatique des podiums. |
| **Programme** | Planning de la compétition, un jour par page. |
| **À suivre (appel des archers)** | Les prochains matchs de finales non terminés, d'après le planning d'Ianseo : heure, cible, archers ou équipes, épreuve et phase. Les matchs en cours sont signalés. Choix individuel / équipes, épreuves et jour ; page par page ou défilement, comme les listes. |
| **Meilleurs scores** | Les 3 meilleurs totaux de chaque arme et genre (toutes classes d'âge confondues : « Arc Classique - Femme »…), ou les 3 archers qui ont tiré le plus de 10 et X (libellé du concours) pour chaque arme et genre (nombre modifiable). Choix des catégories, des colonnes, page par page ou défilement. |
| **Classement des clubs (par arme)** | Classement des clubs de chaque arme d'après la **moyenne** de leurs archers (et non le total) : moyenne par archer ou par flèche. Options : nombre de meilleurs archers retenus par club, minimum d'archers pour figurer, nombre de clubs, hommes et femmes séparés ou non. |
| **Informations pratiques (diaporama d'images)** | Un diaporama d'images avec une **durée par image** (plan d'accès, buvette, consignes, partenaires…), en boucle. Les images se téléversent (plusieurs à la fois), s'indiquent par adresse ou viennent du cadre d'Ianseo ; chacune a sa durée, une légende facultative et un cadrage (entière ou remplissant la zone). Zone de contenu ou plein écran, transition au choix. La case « Fin du diaporama » du pas passe à la suite après la dernière image. Les écrans qui affichent le même pas restent synchronisés. |
| **Affichage personnalisé** | Un affichage créé dans l'onglet du même nom. |

### Options des listes

- **Mode** : page par page ou défilement continu. Le **délai de défilement** laisse le temps de lire les premières lignes.
- **Colonnes d'affichage** : 1 colonne, 2 colonnes **en alternance** (catégorie ou cible 1 à gauche, 2 à droite, 3 à gauche…)
  ou 2 colonnes **coupées au milieu**.
- **Colonnes** au choix et dans l'ordre voulu : rang, archer, club, score par distance, moyenne, total, 10 / X…
  Le libellé des 10 et X est celui défini par Ianseo pour le concours.
- **En-têtes de colonnes**, logos de club, top 3 en évidence, pastille « Phases finales », **ligne de coupure** des qualifiés.
- **Pastille verte** devant les archers qui tirent encore.
- **Liste trop longue** : la découper en plusieurs pages ou la faire défiler dans la page.
- Filtres par épreuve, catégorie, division, classe ou départ.
- **Flèche de montée / descente** (résultats) : flèche verte ou rouge après le rang quand l'archer gagne ou perd des
  places avec sa dernière volée. Elle n'apparaît que si tous les archers de la catégorie ont tiré le même nombre de volées.
- **Courbe de progression** (résultats) : courbe transparente derrière la ligne, à partir du nom, qui montre les points de chaque volée.

Les colonnes de chiffres s'élargissent pour ne jamais être coupées. Un nom trop long est abrégé en « NOM P. ».
Le titre se réduit pour tenir sur une ligne.

### Transitions

Fondu, glissements, zoom, retournement, rotation, flou, rideaux, recouvrements, ou aucune.
En mode page par page, la transition entre les pages se choisit parmi les mêmes.

## Presets

Un **preset** associe une scène à chaque écran, pour tout changer **en un clic** (« Qualifications », « Podium », « Pause »…).

- Onglet **Presets** : on choisit pour chaque écran une scène, « Page noire » ou « ne pas modifier ».
  La ligne **Autres écrans** s'applique aux écrans sans ligne propre.
- Onglet **Écrans** : un bouton par preset. Les écrans concernés repartent au début de leur scène.

## Affichages personnalisés

Pages libres composées de blocs **titre**, **texte**, **image** (adresse web, image Ianseo ou image téléversée :
PNG, JPG, GIF, WEBP, SVG, 3 Mo maximum) et **espace**, avec couleur ou image de fond. Un aperçu accompagne l'édition.
On les utilise ensuite comme pas de scène.

## Bandeaux

On **définit à l'avance** des messages avec leur style : texte, position (haut ou bas), couleurs, taille, texte défilant.
Depuis les commandes d'un écran, on choisit un bandeau (ou un message libre), on modifie le texte si besoin, puis
**Afficher**, **Mettre à jour** ou **Retirer**.

## Thèmes

Édition des couleurs, du fond, du logo, de la police, de l'arrondi et des images du cadre. L'aperçu montre quatre écrans
d'exemple. Plusieurs thèmes sont fournis (Bleu classique, Sombre, Clair, Noir et or, Vert forêt, Rouge compétition,
Contraste élevé, Bleu nuit moderne).

## Calage écran

Pour caler la page sur un téléviseur (marges de sur-balayage, image qui déborde ou ne remplit pas l'écran).

1. Choisir l'écran, puis le type de **mire** et cliquer sur **Afficher la mire** :
   *simple* (page blanche contrastée avec les limites de l'image et de la zone utile), *complète* (fond sombre, quadrillage,
   graduations) ou *légère* (repères par-dessus la page affichée).
2. Régler la **largeur** et la **hauteur** (50 à 150 %, avec une case pour les lier) et la **position** horizontale et
   verticale. Les changements sont visibles en direct sur l'écran.
3. **Enregistrer** : le calage est conservé dans le concours et repris à chaque affichage de l'écran.
   **Annuler** abandonne les modifications. **Appliquer à tous les écrans** copie les valeurs sur tous les écrans
   (à enregistrer ensuite écran par écran).

La mire s'éteint quand on quitte l'onglet ou qu'on change d'écran, et d'elle-même après 20 minutes.

## Navigateurs anciens

Trois boutons en bas de chaque carte d'écran (ou une option dans l'adresse) adaptent l'affichage aux navigateurs peu
puissants ou anciens :

- **⚡ Mode lite** (`&lite=1`) : navigateurs peu puissants. Mêmes contenus, effets coûteux remplacés par des équivalents
  légers (flou, ombres, rotations…), défilement à 30 images/s.
- **🧓 Mode compatible** (`&compat=1`) : vieilles télévisions et box Android. Inclut le mode lite, sans transition ni animation.
- **🕰 Mode legacy** (`&legacy=1`) : Internet Explorer 11 et très anciennes télévisions. Inclut le mode compatible.
  Il s'active tout seul sur Internet Explorer 11 : l'adresse habituelle suffit.

Pour forcer l'affichage normal, ajouter `=0` (par exemple `&lite=0`). L'option de l'adresse l'emporte sur la régie.

## Import / Export

L'onglet **Import / Export** sauvegarde et restaure la configuration, en totalité ou en partie.

- **Export** : on coche par type (thèmes, scènes, affichages, bandeaux, presets, écrans, calage des écrans) ou élément par
  élément, et on télécharge un fichier. Les images téléversées utilisées y sont incluses. Seuls les éléments personnalisés
  sont proposés.
- **Import** : on choisit un fichier ; chaque élément est marqué **nouveau** ou **existe déjà**. On peut remplacer les éléments
  existants ou n'ajouter que les nouveaux, et, pour une restauration complète, supprimer les éléments absents du fichier
  (les écrans ne sont jamais supprimés).
- **Réinitialiser** : supprime, pour le concours actif, les éléments personnalisés des types cochés. Seuls les éléments
  Default restent. Pense à exporter une sauvegarde avant.

## Éléments Default et personnalisés

Le module fournit des éléments **Default** (thèmes, scènes, affichages, bandeaux, presets), repérés par une pastille
et **en lecture seule**. Pour en modifier un, on utilise **Dupliquer** (disponible dans chaque éditeur) : la copie
est personnalisée, propre au concours, et suit la base du concours (sauvegarde, export…).
Un élément personnalisé de même identifiant qu'un Default le remplace ; le supprimer fait réapparaître le Default.

Au changement de concours, les éléments personnalisés du nouveau concours sont chargés ; un écran dont la scène ou le
thème n'existe pas dans ce concours est remis à zéro. Le module nettoie lui-même ses fichiers temporaires une fois par jour.

### Mode développeur (éditer les Default)

Pour les développeurs du module : créer un fichier `default/.dev` (non versionné ; il peut contenir le chemin du dossier
`default/` du dépôt git, où chaque publication est alors recopiée aussi) fait apparaître dans les éditeurs deux boutons :
**Publier dans Default** (écrit la version enregistrée de l'élément personnalisé dans `default/<type>/`, l'ajoute à l'ordre de
`meta.json`, copie ses images dans `default/media/`, puis supprime la copie personnalisée du concours courant) et
**Revenir au Default** (supprime une copie personnalisée de même identifiant qu'un Default). Il ne reste qu'à commiter.
En mode développeur, un Default se déverrouille avec le bouton **Éditer le Default** : « Enregistrer » écrit alors dans `default/` (le bouton Supprimer reste caché).
Sans ce fichier, rien de tout cela n'est visible ni possible.


## Limites

- Aucune authentification sur les pages écran : à n'utiliser que sur un réseau de confiance.
- Écrans pensés pour des navigateurs plein écran sur un réseau local (pas de fond vidéo).
- La pastille « en train de tirer » dépend de la saisie des scores et de la validation des feuilles de marque dans Ianseo.
- Le mode legacy a été vérifié en le forçant dans un navigateur récent, pas encore sur un vrai Internet Explorer 11.
