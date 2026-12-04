# Module Impression,
c'est un plugin pour I@nseo, le système de gestion des compétitions de Tir à l'Arc. Retrouver ce projet ici.  
- https://www.ianseo.net/
- https://www.facebook.com/ianseoarchery 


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

La page a deux sections, rafraîchies automatiquement après chaque action (pas de rechargement de
page).

### 1. Qualification

Pour chaque départ/série non remplie :
- **Remplir cette série / tout le départ** : génère un `ArrowString` aléatoire mais cohérent avec
  le blason de chaque archer (lettres valides uniquement), calcule les scores, et recalcule les
  classements — exactement comme le ferait une vraie saisie ISK. N'écrit QUE les scores : les
  feuilles de marque ne sont PAS validées (comportement volontaire, voir plus bas).
- **Valider cette série / tout le départ** : valide les feuilles déjà remplies (pose le bit
  `QuConfirm`), comme le fait l'écran standard de scan de code-barres
  (`Modules/Barcodes/GetScoreBarCode.php`). Une fois tout validé, le bouton devient **Dévalider**
  (bascule dans les deux sens).
- **Remplir tous les départs restants** : enchaîne le remplissage sur tout ce qui n'est pas encore
  fait.

Remplir et valider sont deux actions séparées exprès : dans le vrai flux, les scores sont saisis
(sur tablette ISK ou sur papier) puis validés séparément en scannant la feuille. Le module respecte
cette séparation pour que les tests ressemblent au déroulement réel.

### 2. Finales

Pour chaque catégorie (individuelle et équipe), un badge indique l'état :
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
