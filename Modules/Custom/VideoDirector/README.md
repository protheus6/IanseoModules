# Régie vidéo (VideoDirector)

Module pour I@nseo qui pilote les **écrans vidéo** d'une compétition de tir à l'arc : listes, résultats,
phases finales, podiums, programme, annonces, bandeaux et horloge, sur autant d'écrans que nécessaire.

Chaque écran est une simple page web plein écran, ouverte par un navigateur sur un téléviseur du réseau local
(une URL par écran). Une **régie** centralise le contrôle : elle choisit ce que chaque écran affiche, enchaîne
automatiquement des scènes, et les écrans se mettent à jour d'eux-mêmes quand les scores changent dans Ianseo.

## Accès

- **Régie** : menu **Video Director > Régie vidéo**, une fois un concours sélectionné.
  Droits requis : *Modules* ou *Sorties* en lecture-écriture. Sans ce droit, le lien n'apparaît pas et l'API refuse l'accès.
- **Écrans** : `http://<serveur>/Modules/Custom/VideoDirector/player.php?s=N` (N = numéro de l'écran).
  Aucune authentification : prévu pour un réseau local. Plusieurs téléviseurs peuvent ouvrir la même URL.

La compétition affichée par les écrans est celle qui était sélectionnée à la dernière ouverture de la régie.

## Principe

| Notion | Rôle |
|---|---|
| **Écran** | Une URL, un téléviseur. Il joue une scène avec un thème. |
| **Scène** | Suite de **pas** joués les uns après les autres (en boucle ou non). |
| **Pas** | Un widget (liste, finales, podium…) avec ses options, une durée et une transition vers le pas suivant. |
| **Thème** | Couleurs, police, images et hauteurs du cadre, partagés par tous les widgets. |
| **Affichage personnalisé** | Page libre (titres, textes, images) utilisable comme pas de scène. |
| **Bandeau** | Message prédéfini avec son style, affiché par-dessus la scène. |

Dans les listes groupées (résultats…), le nom de la catégorie ou de l'épreuve est toujours visible : en titre quand aucun titre n'est saisi (y compris en défilement continu avec une seule catégorie), sinon en en-tête de liste sous le titre personnalisé.
Option **En-têtes de colonnes** (Non par défaut) sur toutes les listes (résultats, liste des cibles, liste des archers, classement Round Robin) : une ligne de titres (Rang, Archer, Club, Dist. 1…, Total…) alignée sur les colonnes choisies, qui reste fixe pendant le défilement.


Le libellé de la colonne des **10 et X** (« 10 / 9 », « 10+X / X », « X / 10 », « 11 / 10 »…) est celui qu'Ianseo définit pour le concours (`ToGolds` / `ToXNine`), jamais écrit en dur ; il sert aux en-têtes de colonnes et au choix des colonnes dans la régie.

Dans les listes, les colonnes de chiffres (scores, moyenne, 10 et X…) s'élargissent automatiquement pour ne jamais être tronquées ; c'est le nom qui cède de la place : s'il ne tient pas dans sa colonne, il est abrégé en « NOM P. » (première lettre du prénom), puis tronqué en dernier recours.

Le titre de chaque widget (résultats, listes, finales, podium, programme, poules) réduit automatiquement sa taille pour tenir toujours en entier sur une ligne, à côté du sous-titre.

## Onglet Écrans

Deux vues : **Cartes** (un aperçu en direct et un bloc de contrôle par écran) et **Mosaïque** (écrans collés avec
nom et pastille de statut, bloc de contrôle à droite pour l'écran sélectionné).

Le bloc de contrôle permet, pour chaque écran :

- de choisir la **scène** et le **thème** ;
- de piloter la scène : pas précédent / suivant, **figer** / reprendre, recommencer ;
- de **recharger** la page de l'écran ;
- de **l'éteindre** (page noire) et de le rallumer ;
- de gérer le **podium** (révéler les marches une à une) quand le pas courant est un podium ;
- d'afficher un **bandeau** (voir plus bas) et l'**horloge** (date et heure, dans un coin au choix).

En haut : ajout d'un écran (le plus petit numéro libre est utilisé), lancement d'une scène sur tous les écrans,
rafraîchissement général, **Page noire sur tous les écrans** / **Tout rallumer**. En mosaïque, les actions de
bandeau ont une case « sur tous les écrans ». Un écran affiche une pastille verte tant qu'il est connecté ; le survol de la pastille (cartes et mosaïque) liste les clients connectés : nom de la machine, adresse IP et navigateur.

## Scènes

Une scène a un nom, une option de boucle et trois images du cadre Ianseo à afficher ou non
(logo en haut à gauche, en haut à droite, bandeau du bas — celles de la compétition Ianseo).

Chaque pas se règle indépendamment : widget et options, durée en secondes (0 = attente manuelle), case **« Fin de défilement »** (pour les listes en mode défilement : le pas passe au suivant dès que le défilement est terminé, la durée est alors ignorée ; si la liste est trop courte pour défiler, la durée s'applique),
transition d'entrée et sa durée. Les pas peuvent être **réordonnés** (glisser-déposer), **repliés**,
**dupliqués** et **désactivés** sans être supprimés. Un aperçu en direct montre le pas sélectionné avec le thème choisi.

### Widgets disponibles

| Widget | Contenu |
|---|---|
| **Résultats de qualification (par épreuve)** | Classement par épreuve Ianseo (rang d'Ianseo, `IndRank`). |
| **Résultats de qualification (par catégorie)** | Classement par arme + sexe + classe d'âge (rang de catégorie, `QuClRank`). |
| **Liste des cibles** | Tous les archers d'un départ avec leur cible, triés par cible ou par ordre alphabétique (pas de choix d'épreuve : tous sont concernés). |
| **Liste des archers (par catégorie)** | Les archers regroupés par catégorie (arme, classe d'âge, sexe), éventuellement filtrés (tous départs confondus) ; tri alphabétique ou par cible dans chaque catégorie. |
| **Score en direct (liste des cibles)** | Tous les archers d'un départ avec, au fil de la saisie dans ISK : les **flèches de la volée en cours** (colorées selon la valeur : or, rouge, bleu, noir, blanc ; vide tant que la flèche n'est pas saisie), le **score de la volée**, le **score de la série** (la distance en cours), le **total** et le nombre de **10 / X**, plus l'avancement (distance · volée). Colonnes, tri (cible ou alphabétique), pages ou défilement, 2 colonnes, en-têtes et logos réglables ; actualisation toutes les 3 s par défaut (2 s au minimum). Les flèches nouvelles clignotent quelques secondes, et les pages continuent de tourner même quand les données changent sans cesse. |
| **Phases finales (individuel / équipes)** | La liste des épreuves ne propose que celles qui ont au moins une phase finale. Option « Montante-descendante » (Oui/Non ; à Oui, la liste des épreuves ne propose que les épreuves principales) pour les concours dont les perdants continuent dans des épreuves liées (EvCodeParent) : un seul tableau, avec à chaque tour le même nombre de matchs (épreuve + épreuves liées dans la même colonne, repères « Place N » sur les finales). Tableau des finales : scores, volées, cibles, matchs en direct, vainqueurs qui avancent. |
| **Poules - Round Robin (individuel / équipes)** | La liste ne propose que les épreuves en poules. Épreuves en poules (type « Round Robin » d'Ianseo, ex. championnat de France D1) : **classement des poules** (rang, équipe ou archer avec logo, matchs joués, points, départage) ou **tableau des rencontres de chaque tour** (plusieurs tours côte à côte, 2 à 4, autour du tour en cours ou tous par groupes de tours) ou **rencontres d'un tour** présentées comme les matchs des finales (cartes à deux lignes : cible, logo, nom, points par volée, score, vainqueur en évidence, cadre « EN DIRECT » pour un match en cours). Choix du niveau (Aller, Retour… ou automatique : le plus avancé) et du tour (en cours ou tous). Mêmes options de pagination, défilement, deux colonnes et bandeau de catégorie que les listes. Animations identiques à celles des finales (« les équipes avancent de tour en tour » : chaque équipe glisse depuis sa position du tour précédent ; « les tours apparaissent l'un après l'autre » ; aucune), délai réglable ; une carte dont le score change est ré-animée au rafraîchissement. |
| **Podium (individuel / équipes)** | Podiums avec révélation manuelle ou automatique, podiums mixtes côte à côte. |
| **Programme** | Planning de la compétition, un jour par page, créneau en cours mis en évidence. |
| **Affichage personnalisé** | Un affichage créé dans l'onglet du même nom. |

Les listes de résultats et de départ proposent : mode **page par page** ou **défilement continu**, regroupement des
petits groupes, 1 ou 2 colonnes, choix et ordre des colonnes (rang, nom, club, distances, **moyenne par flèche**,
total, 10/X…), logos de club, top 3 mis en évidence, pastille « Phases finales » à côté du nom des épreuves qui ont des phases finales (option du pas), **ligne de coupure** des qualifiés (double trait et étiquette centrée « Limite de qualification » dans la couleur « Limite de qualification » du thème, rouge par défaut) (nombre fixé ou issu de
l'épreuve) et filtres par division, classe ou départ.

**Source des flèches du score en direct** : le widget complète les flèches déjà enregistrées (`Qualifications`) par celles saisies dans ISK mais pas encore importées (table `IskData`, volées de qualification), comme le fait l'import d'ISK ; les 10 et X se comptent avec les caractères or / X du concours et de la cible de chaque archer, et les totaux concordent avec ceux d'Ianseo. Si ISK n'écrit les flèches dans `IskData` qu'à la fin de la volée (réglage d'ISK-NG), l'affichage se met à jour à ce rythme.

En mode page par page, la **transition entre les pages** se choisit parmi les mêmes transitions que d'un pas à l'autre.
**Calage de l'écran** (onglet **Calage écran**) : pour caler la page sur un téléviseur (marges de sur-balayage, image qui déborde ou qui ne remplit pas l'écran). La mire s'affiche et se masque avec le bouton **🎯 Afficher la mire / Masquer la mire** (elle n'apparaît pas toute seule à l'ouverture de l'onglet) ; la liste à côté choisit son type, modifiable en direct quand elle est affichée. Par sécurité, elle s'éteint en quittant l'onglet, en changeant d'écran ou en fermant la régie, et seule côté écran après 20 minutes sans renouvellement (la régie la renouvelle tant que l'onglet est ouvert), pour ne jamais rester affichée par erreur. Trois mires au choix : *simple* (par défaut : page blanche très contrastée, cadre noir = limite de l'image, cadre rouge = limite de la zone utile à 5 %, angles HG / HD / BG / BD, repères HAUT / BAS / GAUCHE / DROITE, croix et cercle central), *complète* (fond sombre, quadrillage de cases carrées, équerres de couleur dans les 4 angles HG / HD / BG / BD, repères et graduations au milieu et le long des côtés, zones de sécurité 5 % et 10 %, cercles pour contrôler le rapport largeur / hauteur, valeurs du calage et taille de la fenêtre) ou *légère* (repères par-dessus la page affichée). Le cadre magenta pointillé marque la limite de la fenêtre du navigateur (il ne bouge pas avec le calage). On règle ensuite la **largeur** et la **hauteur** de la page (50 à 150 %, avec une case pour les lier), la **position horizontale et verticale** (pixels de la scène 1920×1080, flèches de déplacement par pas de 1, 5 ou 20 px) : les changements sont envoyés **en direct** à l'écran (environ 1 s). **Enregistrer** conserve le calage dans la table `ModulesParameters` (paramètre `ca.<écran>`, un calage neutre supprime la ligne) : il est alors repris à chaque affichage de l'écran, pour ce concours ; **Annuler** annule les modifications non enregistrées ; **Appliquer à tous les écrans** copie les valeurs en direct sur tous les écrans. Le calage n'est pas appliqué aux aperçus de la régie et n'est pas inclus dans l'export de configuration.

**Mode lite** (navigateurs peu puissants) : mêmes contenus et même mise en page, mais les effets les plus coûteux sont remplacés par des équivalents légers — transitions flou / rotation / retournement / zoom / rideau remplacées par un fondu (glissements et fondus inchangés), ombres, halos et lueurs décoratifs supprimés (le liseré des qualifiés et le podium sont conservés), clignotement de la pastille « live » arrêté, défilement limité à 30 images/s (même vitesse). S'active **par écran** avec le bouton **⚡ Mode lite** de la carte de l'écran dans la régie (immédiat, sans recharger l'écran), ou **par l'URL** : `player.php?s=2&lite=1` (`lite=0` pour forcer l'affichage complet) ; l'URL l'emporte sur le réglage de la régie.

**Mode compatible** (navigateurs anciens ou simples : vieille TV, box Android, Chrome/Chromium ≈ 49 à 86, Safari 9 à 14…) : inclut le mode lite et ajoute : aucune transition ni animation (changements de pas et de page instantanés), grille CSS remplacée par des boîtes flex et espacement « gap » remplacé par des marges (pour les navigateurs qui ne les connaissent pas), interrogation du serveur toutes les 2 s au lieu du flux temps réel. S'active par le bouton **🧓 Mode compatible** de la carte de l'écran (l'écran se recharge) ou par l'URL `player.php?s=2&compat=1` (`compat=0` pour forcer l'affichage normal). Indépendamment du mode, le player embarque en permanence `js/compat.js` (compléments JavaScript : Promise, fetch, Object.assign… et détection de la grille / du gap CSS, sans effet sur un navigateur récent) et `css/compat.css` : un navigateur ancien qui ne connaît pas ces fonctions reçoit donc automatiquement les mises en page de secours, même sans activer le mode. Limites : les navigateurs sans variables CSS (Internet Explorer 11, très anciens navigateurs de TV) ne sont pas pris en charge ; sans `color-mix`, les lignes alternées ont la même couleur ; je n'ai pu tester les mises en page de secours que sur un navigateur récent en les forçant.

**Mode legacy** (Internet Explorer 11, très anciennes télévisions : navigateurs sans variables CSS) : bouton **🕰 Mode legacy** de chaque écran, ou `player.php?s=N&legacy=1` (`legacy=0` pour le désactiver). Il inclut le mode compatible. Les feuilles de style du player utilisent des variables CSS ; `js/legacy.js` les lit, calcule les valeurs du thème et celles propres à un bloc (largeur des colonnes, hauteur de ligne…), remplace `color-mix()` et `max()` par des valeurs calculées, et recompose une feuille sans aucune variable, puis supprime les feuilles d'origine. Il s'active **tout seul** sur un navigateur qui ne gère pas les variables CSS (Internet Explorer 11 : aucun réglage à faire, l'adresse habituelle suffit) ; le réglage de l'écran est mémorisé dans le navigateur (`localStorage`) et la page se recharge quand il change. Le JavaScript du player est en ES5 ; `js/compat.js` complète ce qui manque à Internet Explorer 11 (`Promise`, `fetch`, `classList` à plusieurs classes, `NodeList.forEach`…). Ni transitions ni animations, interrogation du serveur au lieu du flux temps réel. Vérifié en forçant le mode dans Chrome : aucune variable CSS ne reste dans les feuilles appliquées et le rendu est identique à celui du mode compatible pour tous les types d'écran ; le test sur un vrai Internet Explorer 11 reste à faire.

Option **Colonnes d'affichage** : **1 Colonne**, **2 Colonnes, En alternance** — la catégorie (ou la cible, pour la liste des cibles et le score en direct) n°1 à gauche, la n°2 à droite, la n°3 à gauche… ; une catégorie ou une cible n'est jamais coupée entre deux colonnes ni deux pages ; pas d'alternance pour le tri alphabétique de la liste des cibles (pas de notion de cible) — ou **2 Colonnes, coupé au milieu** : la seconde moitié de la liste dans la colonne de droite.

**Flèches de montée et de descente** (résultats par épreuve et par catégorie, option « Flèche de montée / descente au classement », désactivée par défaut) : une flèche verte (vers le haut) ou rouge (vers le bas), dessinée en SVG et animée (petit mouvement répété vers le haut ou vers le bas ; immobile en mode lite et compatible), après le rang indique que l'archer a gagné ou perdu des places avec sa dernière volée. Le module recalcule le classement de la catégorie sans cette volée (points, puis 10, puis 9) et le compare au classement actuel ; rien n'est stocké. La flèche n'apparaît que si tous les archers de la catégorie ont tiré le même nombre de volées (au moins 2) : pendant qu'un départ est décalé, aucune flèche plutôt qu'une flèche fausse. Pas de flèche quand le rang ne change pas.

**Courbe de progression** (résultats par épreuve et par catégorie, option « Courbe de progression des volées », désactivée par défaut) : trace en transparence, de la fin de la colonne du nom jusqu'au bout de la ligne, derrière le texte, les points de chaque volée terminée de l'archer (toutes distances à la suite, d'après les flèches saisies dans Ianseo). L'échelle est commune à toute la liste pour comparer les archers ; une volée incomplète n'est pas tracée. Couleur : celle d'accentuation du thème. La courbe est une image de fond de la ligne (et non un élément par ligne) et les flèches de classement ne sont animées que lorsqu'elles sont visibles à l'écran : c'est ce qui garde le défilement fluide avec plusieurs centaines de lignes.

Option **Délai de défilement** (2 s par défaut, listes de résultats, de départ, score en direct et Round Robin) : temps d'attente avant le départ du défilement, pour laisser lire les premières lignes. Elle s'applique au défilement continu (à chaque tour) et au défilement dans la page.

Option **« Liste trop longue pour une page »** : au lieu de découper une liste (ou une catégorie) en plusieurs pages, la faire **défiler dans la page** (pause, défilement jusqu'à la fin, pause) ; la page reste affichée le temps du défilement, au minimum « Secondes par page ».

### Pastille verte « en train de tirer »

Dans les résultats, une pastille verte précède le nom des archers qui tirent encore : l'archer a des points mais
au moins une de ses feuilles de marque n'est pas validée, et il n'est ni DNS ni DNF. Elle disparaît une fois toutes
les distances validées. Option désactivable dans le pas.

### Transitions

Fondu, glissements (gauche, droite, haut, bas), zoom avant / arrière, retournement, rotation, flou,
rideaux (horizontal, vertical, central), recouvrements (latéral, vertical) ou aucune.

## Presets

Un **preset** associe une scène à chaque écran, pour changer l'affichage de tous les écrans **en un seul clic**
(par exemple « Qualifications », « Podium », « Pause »).

- Onglet **Presets** : on crée un preset et on choisit, pour chaque écran, une scène, « ⏻ Page noire » ou « ne pas modifier ».
  La ligne **Autres écrans** s'applique aux écrans sans ligne propre (écrans créés plus tard, par exemple).
- Onglet **Écrans** : une zone « Presets » affiche un bouton par preset ; un clic l'applique. Les écrans concernés repartent
  au premier pas de leur scène et sont rallumés s'ils étaient en page noire.
- Les presets font partie de l'Import / Export et de la réinitialisation.

## Affichages personnalisés

Onglet pour composer des pages libres : couleur ou image de fond, panneau, alignement vertical, et une suite de
blocs **titre**, **texte**, **image** (adresse web, image du thème, image Ianseo haut-gauche / haut-droite / bas,
ou image téléversée — PNG, JPG, GIF, WEBP, SVG, 3 Mo maximum) et **espace**. Un aperçu en direct accompagne l'édition.
On les utilise ensuite comme pas de scène avec le widget « Affichage personnalisé ».

## Bandeaux

Onglet pour **définir à l'avance** des messages avec leur style : texte par défaut, position (haut ou bas),
couleur et opacité du fond (ou accent du thème), couleur, taille, gras, majuscules et alignement du texte, marge,
et **texte défilant** avec sa vitesse.

Depuis le bloc de contrôle d'un écran, on choisit un bandeau (ou « Message libre »), on **modifie le texte** si
besoin, puis **Afficher**, **Mettre à jour** ou **Retirer**. Modifier le style d'un bandeau déjà affiché met les
écrans à jour automatiquement.

## Thèmes

Onglet d'édition des thèmes : fond (couleur, image), logo, panneaux, textes, accent, limite de qualification, police, graisse du titre,
arrondi, opacité des perdants en finale, hauteur des images du cadre. L'aperçu montre **quatre écrans d'exemple**
(affichage personnalisé, liste, finale, podium) avec des données fictives ; il s'agrandit au survol.
Plusieurs thèmes sont fournis (Bleu classique, Sombre, Clair, Noir et or, Vert forêt, Rouge compétition,
Contraste élevé, Bleu nuit moderne).

## Dupliquer un élément

Chaque éditeur (scènes, affichages personnalisés, bandeaux, presets, thèmes) a un bouton **Dupliquer** : il crée aussitôt
une copie « nom (copie) » de l'élément affiché, y compris ses modifications non enregistrées, et la sélectionne pour la renommer ou la modifier.

## Import / Export

L'onglet **Import / Export** sauvegarde et restaure la configuration, **en totalité ou en partie** :

- **Export** : on coche par type (thèmes, scènes, affichages, bandeaux, presets, écrans, calage des écrans) ou élément par élément, et on
  télécharge un fichier JSON. Les images téléversées utilisées y sont incluses. Pour les écrans, seuls le nom, le
  thème et la scène sont exportés (pas l'état en cours : page noire, bandeau affiché…).
  Le **calage des écrans** (taille et position enregistrées dans le concours, un élément par écran) est exporté et réimporté
  de la même façon ; à l'import il est enregistré dans le concours courant, pour les écrans qui existent.
- **Import** : on choisit un fichier, la liste indique pour chaque élément s'il est **nouveau** ou **existe déjà**.
  On peut remplacer les éléments existants ou ne rajouter que les nouveaux, et, pour une restauration complète,
  supprimer les éléments absents du fichier (les écrans ne sont jamais supprimés).

Le contenu importé est nettoyé et validé comme à l'enregistrement normal.

- **Réinitialiser** : un bouton supprime, **pour le concours actif**, les éléments personnalisés des types cochés
  (thèmes, scènes, affichages, bandeaux, presets) : seuls les éléments [Default](#configuration-par-défaut-et-personnalisée) restent.
  Pour les écrans, la configuration par défaut est restaurée. Confirmation demandée : pense à exporter une sauvegarde avant.

## Configuration par défaut et personnalisée

L'export ne propose que les éléments personnalisés : les éléments Default sont déjà fournis avec le module.

- **Éléments Default** : le dossier `default/` du module (suivi par git, donc livré avec lui) contient les thèmes, scènes,
  affichages, bandeaux et presets fournis, au format JSON (`meta.json`, `themes/`, `scenes/`, `displays/`, `banners/`,
  `presets/`, `screens/`, `media/`). Ils apparaissent dans les listes avec la pastille **Default** et sont **en lecture seule**
  (le serveur refuse aussi leur modification et leur suppression). Pour en fournir d'autres, il suffit d'y déposer leurs
  fichiers JSON (par exemple ceux d'un export) dans le sous-dossier correspondant, et de les ajouter à `order` dans `default/meta.json`.
- **Éléments personnalisés** : on personnalise un Default avec **Dupliquer**. La copie est enregistrée en JSON dans la table
  Ianseo `ModulesParameters` (module `VideoDirector`, une ligne par élément : paramètre `sc.<id>` pour une scène, `th.` thème,
  `di.` affichage, `ba.` bandeau, `pr.` preset ; `o.<code>` pour l'ordre), **propre à chaque concours** (`MpTournament`) :
  elle suit la base du concours (sauvegarde, export…). Les identifiants sont limités à 27 caractères (limite de 30 du nom de paramètre).
  Un élément personnalisé de même identifiant qu'un Default le remplace ; le supprimer fait réapparaître le Default.
- **Concours actif** : commun à tous les écrans (les écrans sont publics, sans session Ianseo) ; c'est le concours ouvert
  dans la régie. Au changement de concours, les éléments personnalisés du nouveau concours sont chargés ; un écran dont la scène
  ou le thème n'existe pas dans ce concours est remis à zéro.
- **Fichiers restant dans `data/`** (exclu de git) : les écrans (`screens/`), l'état de pilotage et la révision (`meta.json`),
  les clients connectés (`seen_N.json`), le cache des noms de machine (`hosts.json`) et les images (`media/`).
- **Nettoyage automatique de `data/`** : au plus une fois par jour (déclenché à l'arrivée sur la page principale de la régie, mémorisé dans `data/.clean`), le module supprime les fichiers temporaires abandonnés (> 1 h), les fichiers « clients connectés » (`seen_N`) des écrans supprimés ou inactifs depuis plus de 7 jours (ancien format `.txt` compris), les noms de machine en cache depuis plus de 30 jours et les images de plus de 30 jours qui ne sont utilisées par aucun élément (Default, ou personnalisé de n'importe quel concours). Les sauvegardes de migration (`data/_migre_fichiers/`) ne sont jamais supprimées automatiquement.
- **Migration** : à la première ouverture après la mise à jour, les anciens fichiers de `data/` (scènes, thèmes…) différents des
  Default sont copiés dans `ModulesParameters` pour le concours actif, puis déplacés dans `data/_migre_fichiers/` (sauvegarde).
- Les images de `default/media/` sont copiées dans `data/media/` à la création.
## Fonctionnement technique

- **Données de la régie** : voir [Configuration par défaut et personnalisée](#configuration-par-défaut-et-personnalisée). Les écritures sont atomiques et protégées par un verrou (`data/.lock`).
- **Mise à jour des écrans** : flux d'événements (SSE) sur `player_api.php` ; les aperçus de la régie interrogent
  le serveur toutes les 2 secondes pour ne pas saturer les connexions du navigateur.
- **Données Ianseo** : `data_api.php`, en lecture seule, réutilise les classements calculés par Ianseo
  (le module ne recalcule aucun rang). Les widgets rafraîchissent leurs données à intervalle réglable.
- **Fichiers publics** (sans authentification, réseau local) : `player.php`, `player_api.php`, `data_api.php`,
  `logo.php`, `tourlogo.php`, `media.php`. Seul `api.php` (la régie) exige les droits Ianseo.
- **Structure** : `index.php` (régie) et `js/regie.js` ; `player.php` et `js/player.js` (écran) ;
  `js/core.js` et `js/listengine.js` (noyau et moteur de listes) ; `js/widgets/` (un fichier par famille de
  widgets) ; `js/overlays.js` (bandeau, horloge) ; `lib/vd_lib.php` (stockage, commandes), `lib/vd_rr.php` (poules Round Robin) et `lib/vd_san.php`
  (validation des éléments) ; `css/`.
- **Ajouter un widget** : créer `js/widgets/<nom>.js` qui appelle `VD.register(id, { label, fields, render })`,
  puis l'inclure dans `index.php` et `player.php`. Les champs déclarent leurs options ; `when: [clé, valeur]`
  masque un champ selon un autre.
- **Version des fichiers** : `$vdv` dans `index.php` et `$v` dans `player.php` servent à contourner le cache du
  navigateur ; à incrémenter à chaque modification des fichiers JS ou CSS.

## Limites

- Aucune authentification sur les pages écran : à n'utiliser que sur un réseau de confiance.
- Écrans pensés pour des navigateurs plein écran sur un réseau local (pas de fond vidéo).
- La pastille « en train de tirer » dépend de la saisie des scores et de la validation des feuilles de marque dans Ianseo.
