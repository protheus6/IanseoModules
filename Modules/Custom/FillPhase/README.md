# FillPhase — Simulateur de progression de tournoi

Outil d'**admin/dev** pour iAnseo qui simule la progression complète d'un tournoi (qualifications
puis finales) sans avoir à saisir des centaines de scores à la main. Pratique pour tester le reste
du logiciel (classements, impressions, écrans finales, etc.) sur un tournoi qui avance normalement.

⚠️ **À utiliser uniquement sur un tournoi de test.** Les actions écrivent directement des scores
aléatoires en base de données et sont irréversibles (hormis via les boutons de réinitialisation du
module lui-même).

## Accès

Le module est cadenassé par l'ACL `AclRoot` (comme `fcnHelper`) : seul un Super-Utilisateur y a
accès, et le lien n'apparaît dans le menu que pour ce profil. Ce n'est pas une fonctionnalité
métier, juste un outil de test.

## Où le trouver

`Modules/Custom/FillPhase/` — accessible via le menu **Modules** une fois un concours sélectionné,

## Fonctionnement

La page a plusieurs sections, rafraîchies automatiquement après chaque action (pas de rechargement
de page). Chaque section est repliable : cliquer sur son titre la replie/déplie (la flèche ▾/▸
indique l'état).

### 1. Qualification

Pour chaque départ/série non remplie :
- **Saisir cette série / tout le départ** : génère un `ArrowString` aléatoire mais cohérent avec
  le blason de chaque archer (lettres valides uniquement), calcule les scores, puis relance le
  calcul du classement — d'abord par série (classement par division/classe sur cette distance),
  puis le classement général toutes séries confondues, exactement les deux actions des liens
  "Classement par distance"/"Classement général" de l'écran standard
  (`Qualification/index.php`), rejouées automatiquement après chaque saisie. N'écrit QUE les
  scores : les feuilles de marque ne sont PAS validées (comportement volontaire, voir plus bas).
  Une fois la série/le départ entièrement saisi, ce même bouton devient **"Supprimer les
  scores"** (rouge) : il efface les scores (et les validations associées) de cette série ou de
  tout le départ puis relance le même recalcul de classement, sans désaffecter les archers de
  leur cible — contrairement à "Supprimer les archers" plus bas, personne n'est supprimé du
  tournoi. Action irréversible.
- **Valider cette série / tout le départ** : valide les feuilles déjà remplies (pose le bit
  `QuConfirm`), comme le fait l'écran standard de scan de code-barres
  (`Modules/Barcodes/GetScoreBarCode.php`). Une fois tout validé, le bouton devient **Dévalider**
  (bascule dans les deux sens).
- **Saisir tous les départs restants** : enchaîne le remplissage sur tout ce qui n'est pas encore
  fait.
- **Inscrire des archers** : ouvre un formulaire pour **inscrire** au hasard des archers sur le
  départ (places encore libres en nombre, pas en cible précise — voir "Affecter les cibles"
  ci-dessous pour l'étape suivante). Le vivier combine deux sources :
  - les archers déjà inscrits au tournoi (import/saisie des participants) mais pas encore affectés
    à un départ — simple affectation d'une inscription existante ;
  - les licenciés de la base fédérale (recherche identique à la fenêtre "Rechercher un archer" des
    écrans Participants) pas encore inscrits à ce tournoi — une nouvelle inscription est alors
    créée à la volée, comme un ajout manuel de participant.

  Le formulaire permet de restreindre le vivier par :
  - **Catégorie d'âge** (à cases à cocher, sélection multiple, sans le genre — ex. "Senior 1" couvre
    hommes et femmes) ;
  - **Genre** (à cases à cocher, sélection multiple) ;
  - **Arme** (à cases à cocher, sélection multiple) ;
  - **Préfixe du numéro de structure** (ex. `0893`) : ne garde que les archers dont le club commence
    par ce préfixe ;
  - **Nombre d'archers** à ajouter (par défaut : toute la place disponible).

  Ne rien cocher dans une liste = pas de filtre sur ce critère ; cocher plusieurs cases dans une
  même liste = n'importe laquelle d'entre elles convient (OU), les différents critères se combinant
  entre eux (ET). Pour un licencié fédéral (pas encore inscrit à CE tournoi), la base fédérale ne
  connaît pas son arme ni sa catégorie de compétition (propres à chaque tournoi, pas à la licence) :
  la catégorie d'âge est donc déduite de sa date de naissance/son genre, et l'arme est tirée au
  sort parmi celles cochées (ou toutes les armes actives) compatibles avec la catégorie retenue. Si
  le vivier filtré est plus petit que demandé, l'action ajoute ce qu'elle peut et l'indique dans le
  message de statut.

  Grisé ("Départ complet") quand il n'y a plus de place disponible.
- **Supprimer les archers** (rouge) : bouton séparé, disponible dès qu'il y a au moins un archer
  sur le départ (pas besoin qu'il soit complet) : il **supprime entièrement** tous les archers de
  ce départ (inscription et scores compris), pas seulement leur affectation cible/lettre — qu'ils
  aient été ajoutés via "Inscrire des archers" ou qu'ils soient là depuis l'import/saisie initial
  des participants. Action irréversible. Grisé ("Aucun archer") quand le départ est vide.
- **Affecter les cibles (N)** : place sur un emplacement libre (cible+lettre) les N archers
  présents sur le départ mais pas encore affectés physiquement — en pratique ceux tout juste
  ajoutés par "Inscrire des archers". Étape volontairement séparée de l'ajout, pour permettre de
  choisir qui est sur le départ avant de décider comment la salle est occupée. Grisé
  ("Cibles affectées") quand tout le monde a déjà une cible ; une fois tout le départ placé, ce
  même bouton devient **"Désaffecter les cibles"** (orange) : retire la cible/lettre de tout le
  monde (remet à l'état "inscrit mais pas placé") sans désinscrire personne ni toucher aux
  scores — contrairement à "Supprimer les archers", réversible en recliquant sur "Affecter les
  cibles".

Remplir et valider sont deux actions séparées exprès : dans le vrai flux, les scores sont saisis
(sur tablette ISK ou sur papier) puis validés séparément en scannant la feuille. Le module respecte
cette séparation pour que les tests ressemblent au déroulement réel.

### 2. Finales

Deux tableaux séparés, **"Finales par Équipes"** et **"Finales Individuelles"**, chacun avec ses
propres boutons globaux. Pour chaque catégorie, un badge indique l'état :
- **En attente** (gris) — le tableau n'a pas encore été tiré (étape "Initialiser les duels" pas
  encore faite sur l'écran standard).
- **En cours** (orange) — le tableau est tiré, au moins un tour reste à décider.
- **Terminé** (vert) — la catégorie est arrivée au bout.

Actions disponibles :
- **Initialiser les phases individuelles / par équipes** (boutons globaux, en haut de la section) :
  une fois les qualifications terminées, tire le tableau de TOUTES les catégories du type choisi
  qui ne sont pas encore tirées — équivalent de cliquer "Initialiser les duels" puis "Ok" sur
  `Final/Individual/AbsIndividual.php` / `Final/Team/AbsTeam.php`, catégorie par catégorie. Les
  égalités simples de classement (qui n'affectent que l'ordre du tableau, pas qui est qualifié) sont
  résolues par un tirage au sort aléatoire, comme le bouton "Tirage au sort automatique" de l'écran
  standard. **Si une catégorie a un vrai barrage en attente** (des flèches doivent réellement être
  tirées pour départager qui passe le cut), elle n'est PAS traitée automatiquement : il faut la
  régler à la main sur l'écran standard. Le message de statut après l'action indique les catégories
  initialisées, celles à traiter manuellement, et celles non résolues.
- **Avancer d'un tour** (par catégorie) : génère des scores de match non nuls (jamais d'égalité) qui
  désignent un vainqueur pour chaque duel en cours de la phase, puis fait avancer les gagnants au
  tour suivant.
- **Avancer jusqu'à la finale** (par catégorie) : répète "Avancer d'un tour" jusqu'à ce que la
  catégorie soit terminée.
- **Réinitialiser** (par catégorie) : vide entièrement le tableau de cette catégorie, y compris le
  tirage initial — elle repasse à l'état "jamais tirée".
- **Réinitialiser les finales individuelles / par équipes** (boutons globaux) : fait la même chose
  que "Réinitialiser" mais pour toutes les catégories du type choisi en une fois.

### 3. Outils

Section indépendante du tournoi sélectionné (catalogue global d'iAnseo) :
- **Installer le blason Vegas FR** : ajoute au catalogue des types de blason un blason "Vegas FR"
  (TarId 200, hors de la plage 1-33 utilisée par iAnseo) — le visuel triangulaire du Vegas existant
  avec les valeurs/couleurs/tailles d'anneaux du tri-spot standard 6-10, pour les clubs qui notent
  leur Vegas sur un blason réduit plutôt qu'en 1-10+X. Une fois installé, il apparaît comme n'importe
  quel autre blason dans les écrans standard (configuration des catégories, etc.). Le bouton est
  idempotent (réparation possible si une étape a échoué : ligne en base, images `.svg`/`.svgz`,
  traductions fr/en du nom affiché) et devient **"Réinstaller"** une fois tout en place.

### Bouton global

**Réinitialiser le concours** (bandeau du haut) : remet à zéro qualifications ET finales de tout le
tournoi, retour à l'état vierge.

## Code couleur des boutons

- 🟢 **Vert** — action à faire.
- ⬜ **Gris** — déjà fait / rien à faire (bouton désactivé).
- 🟠 **Orange** — fait mais réversible (ex. dévalider).
- 🔴 **Rouge** — destructif / irréversible (réinitialisations).


## Notes techniques (pour qui modifie le module)

- Le remplissage des qualifications et l'avancement des finales réutilisent au maximum les
  fonctions du cœur d'iAnseo (`CalcQualRank`, `UpdateArrowString`/`EvaluateMatch`,
  `move2NextPhase`/`move2NextPhaseTeam`) plutôt que de réinventer la logique de calcul des scores et
  des classements.
- L'initialisation des phases finales ne réimplémente pas non plus la logique de tirage : elle
  construit les paramètres attendus (`R[]`/`bSO[]`) puis déclenche directement
  `Final/Individual/AbsIndividual.php` / `Final/Team/AbsTeam.php` via `$_REQUEST` +
  `require_once` (sortie HTML absorbée), comme le fait déjà `Modules/Barcodes/GetScoreBarCode.php`
  pour un autre écran. Ça garantit que le module écrit exactement ce qu'un vrai clic sur l'écran
  standard aurait écrit.
- Les gotchas iAnseo non évidents découverts en construisant ce module (ambiguïté de
  `FinWinLose`/`TfWinLose=0`, gestion des byes à n'importe quelle phase, double-échappement SQL sur
  certaines fonctions du cœur, mécanisme des égalités de classement `IndSO`/`so`, etc.) sont
  documentés en détail dans la mémoire de session du projet, pas ici — ce README décrit l'usage du
  module, pas son historique de debug.
