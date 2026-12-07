# IanseoModules

Modules pour le projet I@nseo :
- https://www.ianseo.net/
- https://www.facebook.com/ianseoarchery


# Module Prints

Ce module ajoute une page unique « Impression » qui regroupe tous les PDF
utiles d'un concours, pour éviter d'aller les chercher dans les différents
menus d'iAnseo. Accessible depuis le menu **Outils → Impression**.

## Ce que propose la page

- **Général** : programme, statistiques catégories/épreuves, liste des
  arbitres, anniversaires, liste des archers (avec filtre région/dépt).
- **Greffe** : listes alphabétiques des départs (toutes ou par départ).
- **Status Paiements** / **Contrôle matériel** : listes par départ.
- **TAE DI/DN** *(si concours à 2 distances)* : listes et résultats séparés
  par type de distance.
- **Qualification** :
  - Feuilles de marque à imprimer (par départ, avec choix du type de
    feuille : marque avec code-barre, feuille vierge, ou marque + scores).
  - Résultats de qualification : Individuel, Équipe, Tous (avec tirs
    multiples), et **Tirs Multiples** uniquement (les départs
    supplémentaires d'un archer qui comptent pas pour le classement
    officiel). Filtrables par nombre de places, région/dépt, et
    recalcul du classement.
  - **Résultats par Ronde** : on choisit des structures du concours pour
    former une ou plusieurs « Rondes », et on imprime leurs résultats de
    qualification (individuels et par équipes) avec les classements
    d'ianseo limités à ces structures. Voir plus bas.
- **Finales individuelles / par équipes** *(si activées, ou si une
  épreuve est en Round Robin)* :
  - Tableau des feuilles de marque de finales, organisé par catégorie et
    session, avec un code couleur (en attente / en cours / terminé) mis à
    jour automatiquement.
  - Résultats des finales : une ligne avec les épreuves principales
    (pas les sous-épreuves de classement) et « Toutes les épreuves ».
    Un clic ouvre un seul PDF (`PrnBracketFull.php`) qui contient :
    - les poules et matchs Round Robin de l'épreuve, s'il y en a ;
    - son **tableau complet** : une colonne par tour, tous les matchs du
      tour rangés par place (sous-épreuves incluses), cible, tête de
      série, drapeau, club, score et barrage ; trait vert vers le match
      suivant du vainqueur, trait rouge vers celui du perdant. Sans
      sous-épreuve, les perdants apparaissent avec leur classement. Les
      BYE sont déduits automatiquement. A4 paysage jusqu'à 32 places,
      A3 au-delà (`&Format=A4` ou `&Format=A3` pour forcer).
  - **Feuilles de marque des Poules** *(si une épreuve a des poules Round
    Robin)* : une ligne par poule, une colonne par tour, avec le même code
    couleur mis à jour automatiquement. Chaque case imprime les feuilles de
    marque standard d'ianseo de ce tour de cette poule ; le nom de la poule
    imprime tous ses tours, la dernière ligne un tour de toutes les poules.
    Filtres : programme du jour, masquer les tours terminés, avec scores,
    avec QR code (QR code ISK sur chaque feuille ; coché par défaut quand
    ISK est en mode « lite », comme l'écran d'impression d'ianseo).
  - **Tableaux de Poules** : « Toutes les poules » et une ligne par épreuve.
    Le PDF (`PrnPoolGrid.php`) montre pour chaque poule un **tableau
    croisé** (score de chaque rencontre lu depuis la ligne : vert victoire,
    rose défaite, jaune nul, bleu en cours, « B » gagné au barrage ;
    victoires, sets ou total, points, rang provisoire tant que la poule
    n'est pas finie) et le **programme tour par tour** (cible, match,
    score, exempts), puis le **classement à l'issue des matchs de
    poules** calculé par ianseo (victoires, points, départages, barrage,
    qualifiés). Deux poules côte à côte quand elles tiennent en largeur,
    sinon une par ligne ; un classement général toutes poules quand ianseo
    l'a calculé.
- **Fin du concours** : livret complet des résultats (qualifs + finales),
  et liste des médailles, filtrables par nombre de places et région/dépt.

Chaque section peut être repliée/dépliée (l'état est conservé si on
rafraîchit la page), et chaque PDF s'ouvre dans un nouvel onglet.

## Filtre région/dépt

Plusieurs rapports acceptent un filtre région/département (ex. `08` pour
une région, `0893` pour un département) qui ne garde que les archers ou
équipes de cette zone.

## Tirs Multiples

Un archer peut parfois tirer plusieurs départs dans la même catégorie ;
seul le premier compte pour le classement officiel. Le rapport **Tirs
Multiples** permet d'imprimer séparément uniquement ces départs
supplémentaires, pour vérification, sans qu'ils apparaissent mélangés aux
résultats officiels.

## Résultats par Ronde

Une Ronde est une liste de structures (clubs) choisies parmi celles du
concours, par exemple les clubs d'un circuit local. Un concours peut avoir
plusieurs Rondes, et une structure peut faire partie de plusieurs Rondes.

- **Écran** : sous-section repliée par défaut (clic sur son titre pour
  l'ouvrir). Un tableau liste les Rondes du concours avec leurs PDF
  (Individuel, Équipes) et une ligne « Toutes les Rondes » (un seul PDF,
  Rondes à la suite). « Modifier » ouvre le choix des structures,
  regroupées par département pour les codes FFTA, avec recherche, puis
  Enregistrer / Annuler. On peut aussi dupliquer une Ronde, en reprendre
  une d'un autre concours du même serveur, et exporter / importer les
  Rondes dans un fichier.
- **PDF** (`PrnRonde.php`) : objets standard d'ianseo (mêmes épreuves,
  même mise en page que les résultats de qualification), avec seulement
  les archers ou équipes des structures de la Ronde. Les places sont
  renumérotées dans le PDF (1 + nombre de participants de la Ronde
  classés devant par ianseo : ex-aequo et départages d'ianseo conservés) ;
  **rien n'est modifié dans ianseo**. Chaque Ronde commence par un
  bandeau à son nom, la liste de ses structures est rappelée à la fin
  de ses résultats et son nom est en pied de page. La mention « Après
  N flèches » n'est pas imprimée ; à droite du titre de chaque épreuve
  figure le nombre d'archers (ou d'équipes) de la Ronde présents dans
  l'épreuve (non partants exclus). « Nb places » limite aux N premières
  places (le nombre affiché reste celui de toute l'épreuve).
- **Stockage** : aucune donnée dans la base. Les Rondes sont dans un
  fichier par concours, `rondes/rondes_<CODE DU CONCOURS>.json.php`,
  partagé par tous les postes connectés au serveur. Le fichier commence
  par `<?php exit; ?>` (rien n'est lisible depuis le web, même sous
  nginx) et le dossier reçoit `.htaccess`, `web.config` et `index.php`.
  Chaque enregistrement est verrouillé, garde une copie `.bak.php`, et
  refuse d'écraser une Ronde modifiée entre-temps sur un autre poste.
- **Droits** : modifier les Rondes demande le droit Qualification en
  écriture ; imprimer, le droit de lecture.
- **Sur un VPS** : le serveur web (souvent `www-data`) doit pouvoir écrire
  dans `Modules/Custom/Prints/rondes/` (`chown www-data` / `chmod 775`).
  Sinon la page le signale, et les Rondes sont gardées dans le navigateur
  (Exporter / Importer pour les transférer). Lors d'une mise à jour du
  module, ne pas supprimer ce dossier (par exemple, l'exclure d'un
  `rsync --delete`).
- Pour passer un concours d'un PC à un VPS : Exporter les Rondes sur le
  PC, puis Importer sur le VPS (ou copier le fichier du dossier
  `rondes/`). Le nom du fichier suit le code du concours.
