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
- **Finales individuelles / par équipes** *(si activées, ou si une
  épreuve est en Round Robin)* : poules et finales s'affichent dans l'ordre
  du programme (les poules d'abord quand leur premier match commence avant
  la première finale, ou quand l'un des deux n'a pas d'horaire).
  - Tableau des feuilles de marque de finales, organisé par catégorie (dans
    l'ordre des épreuves d'ianseo) et
    session, avec un code couleur (en attente / en cours / terminé) mis à
    jour automatiquement.
  - Résultats des finales : une ligne avec les épreuves principales
    (pas les sous-épreuves de classement) et « Toutes les épreuves ».
    Un clic ouvre un seul PDF (`PrnBracketFull.php`) qui contient :
    - les poules et matchs Round Robin de l'épreuve, s'il y en a ;
    - son **tableau complet** : une colonne par tour, tous les matchs du
      tour rangés par place (sous-épreuves incluses : « Duels » en
      individuel, « Matchs » par équipes et en double mixte), cible, tête
      de série, drapeau, club, score et barrage. Sous chaque tour,
      l'horaire prévu au programme des finales (« Phases sans horaire »
      s'il n'y en a pas) ; si tout se joue le même jour, le jour est sous
      le titre de l'épreuve et les colonnes n'ont que l'heure. Finale
      Bronze à une autre heure que l'Or : elle descend sous son propre
      en-tête (titre et horaire, comme l'Or) ; les autres matchs de
      classement joués à une autre heure que leur colonne l'indiquent dans
      leur bandeau. Trait vert vers le match
      suivant du vainqueur, trait rouge vers celui du perdant. Sans
      sous-épreuve, les perdants apparaissent avec leur classement : les
      perdants d'un même tour sont classés par les points de set (ou le
      score en score cumulé) du match perdu ; en sets, à égalité, par le
      nombre de sets gagnés sur tous leurs matchs ; sinon ex aequo. Les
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
