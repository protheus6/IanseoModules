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
- **Finales individuelles / par équipes** *(si activées)* :
  - Tableau des feuilles de marque de finales, organisé par catégorie et
    session, avec un code couleur (en attente / en cours / terminé) mis à
    jour automatiquement.
  - Résultats des finales.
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
