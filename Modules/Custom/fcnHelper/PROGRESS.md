# fcnHelper — État d'avancement et guide de reprise

Module d'aide au développement : moteur de recherche thématisé des fonctions
**internes iAnseo** (tout `Main\` SAUF `Main\Modules\`), pour que les
développeurs de modules sachent rapidement si une fonction existe déjà avant
d'en réécrire une.

Ce fichier est le point d'entrée pour reprendre le travail dans une nouvelle
session (après reset de tokens). **Toujours le relire en premier.**

## PROJET TERMINÉ (2026-09-15) — 1646/1646 fonctions, 14/14 sections à 100%

**Le catalogue fcnHelper est intégralement fini.** Toutes les sections
(Common, Accreditation, Api, Elimination, Final, HHT, Qualification,
Participants, RunArchery, Scheduler, TV, Tournament, Install, Root) sont à
`"status": "done"` dans `data/progress.json`, server-side ET client-side. TV
était la dernière section restante (108/108, terminée en dernier : 71
server-side dans `TV/Rot/rot-*.php` + `Fun_HTML.local.inc.php` etc., puis 37
client-side dans `Channel.js`/`ChannelSetup.js`/`FuncRot.js`/`Rot/rot.js`/
`TVscript.js`/`TVscript5.js`/`TVscriptlight.js`).

### Mise à jour du 2026-12-15 (re-scan après évolution du code iAnseo)

- **Bug du scanner corrigé** : `tools/scan_inventory.php` fusionnait l'enrichissement
  uniquement par `id` (qui contient le n° de ligne) → toute fonction dont la ligne
  changeait perdait sa documentation au re-scan. Désormais repli sur
  (fichier, classe, nom), ligne la plus proche, chaque ancienne entrée n'étant
  réutilisée qu'une fois. Les compteurs `enrichedFunctions` de `progress.json` sont
  aussi recalculés depuis les fichiers (plus de « 238/234 »). **Toujours faire une
  copie de `data/` avant un re-scan** par prudence.
- Résultat : 7 fonctions nouvelles documentées (`checkDMBSVersion`,
  `sendUdpBroadcastAsync`, `updateTargetShape_20261026`, `updateTeamEligible_20261026`,
  `MakeTeamEligibles`, `setAllCheck`/`SelectBook` de `Final/OrisCompleteBookChoose.js`),
  7 fonctions disparues du code retirées du catalogue (`NextPhaseInd`,
  `EseguiSubmit`/`GestisciDubbio` ×2, `getQueryResult`, `getRankResult`), et 5 entrées
  réécrites car le code avait changé : `runJack` (MQTT + UDP), `MakeIndAbs`
  (signature), `MakeTeamsAbs` (réécrite, logique déplacée dans `MakeTeamEligibles`),
  `getMedalList` (signature), `createAvailableTargetSQL` (branche CTE).
- Total : 1646/1646. Le badge « stale » reste basé sur la date du fichier (mtime) : il
  signale ~320 entrées dont le fichier a été touché depuis leur documentation, sans
  garantie que la fonction elle-même ait changé — seules les signatures ont été
  comparées automatiquement.

**S'il reste une raison de revenir dans ce module, ce n'est plus pour
cataloguer de nouvelles fonctions** (sauf si du code iAnseo est modifié — voir
le mécanisme `stale`/`catalogedAt` au §0.3 pour détecter ça via un simple
`php tools/scan_inventory.php`), mais pour :
- répondre à une question ponctuelle en utilisant le catalogue (recherche UI),
- ajouter une amélioration listée au §7 si l'utilisateur le demande,
- ou tout nouveau besoin que l'utilisateur formulera — ne pas supposer qu'il
  reste du travail de catalogage en attente.

## 0. IMPORTANT — mise à jour 2026-09-15 (à lire avant de reprendre)

Quatre changements structurels demandés par l'utilisateur ce jour-là :

1. **Langue du catalogue et de l'UI : intégralement en anglais désormais.**
   Toutes les nouvelles entrées enrichies (`description`, `parameters[].description`,
   `returns.description`, `notes`) doivent être rédigées en anglais, ainsi que
   tout texte affiché par `index.php`/`js/fcnHelper.js`/`menu.php` (déjà fait).
   Les 422 entrées enrichies avant cette date (389 Common + 33 Participants)
   étaient en français ; leur traduction en anglais est un chantier séparé
   (voir tâche en attente ci-dessous — possiblement déléguée à un agent en
   tâche de fond). **Ce fichier PROGRESS.md et les notes de session restent en
   français** (ce n'est pas du contenu catalogue), mais toute future entrée
   ajoutée aux fichiers `data/sections/*.json` doit être en anglais.

2. **Distinction Client Side (JS) / Server Side (PHP)**, ajoutée à tout le
   pipeline :
   - `tools/scan_inventory.php` scanne maintenant aussi les fichiers `.js` de
     chaque section (en plus des `.php`), via un tokenizer JS maison
     (`jsTokenize()` + `extractJsFunctions()` — pas d'extension PHP pour
     parser du JS nativement). Champ `side` = `"server"` (PHP) ou `"client"`
     (JS) sur chaque entrée du catalogue.
   - Règle de portée JS (même principe que PHP — fonctions autonomes
     uniquement, pas les méthodes) : sont cataloguées les déclarations
     `function name(...) {}` et les expressions `VAR = function(...) {}` /
     `VAR = (...) => {}` assignées à un identifiant simple (pas de `.` avant
     — donc `obj.prop = function(){}`, `this.prop = ...`,
     `X.prototype.foo = ...`, les méthodes ES6 `{ foo(){} }`/`class {
     foo(){} }` et les callbacks anonymes passés inline sont exclus). C'est un
     **scanner heuristique, pas un vrai parseur JS** — voir les commentaires
     en tête de `extractJsFunctions()` dans `tools/scan_inventory.php` pour le
     détail exact des règles et leurs limites connues. Vérifié manuellement
     sur plusieurs fichiers (`Common/js/Fun_JS.inc.js`, `Api/ISK-NG/socket.js`,
     `Common/ScoreEditor/WriteScoreCard.js`) : pas de faux positif observé
     (méthode/callback cataloguée à tort), y compris sur le pattern classique
     de réassignation progressive `var f = function(){ ... f = function(){...}
     ...}` (feature-detection) qui produit plusieurs entrées légitimes pour un
     même nom — normal, pas un bug.
   - Fichiers JS tiers exclus : tout `*.min.js` (jquery, bootstrap, popper,
     select2, keypress, jquery-confirm...), `Common/js/jscolor.js`, et le
     dossier `firebuglite/` (ajoutés à `$EXCLUDE_DIR_NAMES`/
     `$EXCLUDE_FILE_SUBSTR`/`$EXCLUDE_FILE_GLOBS`).
   - **Impact sur les totaux** : re-scan complet effectué → 1646 fonctions
     brutes (714 server, inchangé vs avant — confirme que le scanner PHP n'a
     pas régressé — + **932 client**, nouvelles, 0% enrichies). Chaque section
     a donc un total bien plus élevé qu'avant ; `data/progress.json` a été
     recalculé automatiquement (le scanner recalcule maintenant le `status`
     de chaque section après un rescan, pour éviter qu'un statut `"done"`
     devienne obsolète quand le total grimpe sans que l'enrichi suive — bug
     latent corrigé au passage).
   - UI : nouveau switch 3 positions dans la sidebar (`index.php` /
     `js/fcnHelper.js` / CSS `.fh-switch*`) : All / Server Side (PHP) / Client
     Side (JS), envoyé comme paramètre `side` à `ajax.php?action=search`.
     Badge coloré `fh-side-tag` sur chaque résultat et dans le détail.

3. **Dates de traçabilité**, ajoutées au schéma de chaque entrée :
   - `fileModifiedAt` : mtime du fichier source au moment du dernier scan
     (`filemtime()`), **toujours réécrit à chaque scan**, même pour les
     entrées déjà cataloguées — c'est la valeur "actuelle" de référence.
   - `catalogedAt` : horodatage ISO posé par `apply_enrichment.php` au moment
     où l'enrichissement d'une entrée a été (ré)appliqué — **ne change que
     quand on ré-enrichit**, pas à chaque scan.
   - Une entrée enrichie est considérée **stale** (obsolète possible) si
     `fileModifiedAt > catalogedAt`, càd si le fichier source a été modifié
     après sa documentation. Calculé à la volée par `FH_Catalog::isStale()`
     (`lib/models.php`), exposé comme champ `stale` dans les réponses
     `search`/`detail` de `ajax.php`, et affiché dans l'UI (badge orange
     "source changed since documented" + bandeau d'avertissement dans le
     panneau détail).
   - **Backfill effectué** : les 422 entrées déjà enrichies avant l'ajout de
     ce champ n'avaient pas de `catalogedAt` — un script one-shot leur a
     posé `catalogedAt = "2026-09-15T00:00:00+00:00"` (date réelle
     approximative du travail effectué). Vérifié après coup : 0 entrée
     `stale` sur les 422 (cohérent, aucun fichier source n'a été modifié
     depuis). **Cette astuce de comparaison de dates est justement le workflow
     de mise à jour demandé par l'utilisateur** : à l'avenir, un simple
     `php tools/scan_inventory.php` suffit à repérer (via le champ `stale`)
     quelles fonctions documentées ont vu leur fichier source changer depuis,
     sans avoir à tout re-lire à l'aveugle.

4. **Traduction des 422 entrées enrichies avant le 2026-09-15 — TERMINÉE.**
   `data/sections/Common.json` (389) et `data/sections/Participants.json`
   (33) sont désormais intégralement en anglais (`description`,
   `parameters[].description`, `returns.description`, `notes`). Réalisé via
   deux agents en tâche de fond (le second a dû être relancé une fois après
   une limite de session, repris exactement là où il s'était arrêté à
   300/389 sans perte de travail). Vérifié indépendamment après coup :
   `json_decode` valide sur les deux fichiers, `enrichedCount`/`totalCount`
   inchangés (389/435 et 33/231), et recherche de caractères accentués
   français dans les champs texte des entrées enrichies → **0 résultat**
   dans les deux fichiers. `id`/`themes`/`dependencies`/`file`/`line` non
   touchés (vérifié par spot-check). **Le catalogue est maintenant
   intégralement en anglais.** Seuls les 46 (Common) + 198 (Participants) =
   244 fonctions JavaScript nouvellement découvertes (`side: "client"`)
   restent à documenter — elles n'ont jamais eu de contenu français, rien à
   traduire, juste à enrichir comme toute nouvelle fonction.

## 1. Architecture mise en place

```
Modules/Custom/fcnHelper/
  index.php          UI de recherche (thème / section / texte libre)
  ajax.php            backend recherche (action=search|detail|meta)
  menu.php             enregistrement dans le menu Outils (AclRoot uniquement)
  lib/models.php       FH_Catalog : moteur de recherche (charge les JSON)
  css/fcnHelper.css, js/fcnHelper.js
  data/
    themes.json         taxonomie des thèmes (liste vivante, voir §3)
    progress.json        suivi machine de l'avancement (lu par l'UI + ce doc)
    sections/*.json      LE CATALOGUE : un fichier par section, tableau de
                          fonctions avec champs bruts (phase 1) + enrichis (phase 2)
  tools/
    scan_inventory.php    PHP CLI — (re)génère l'inventaire BRUT (phase 1) par
                           tokenisation PHP native. Préserve l'enrichissement
                           existant (fusion par id). Relancer si le code source
                           iAnseo a changé (nouvelles fonctions, fichiers déplacés).
    apply_enrichment.php  PHP CLI — applique un lot d'enrichissement (JSON) à
                           une section. C'est LE moyen d'enrichir : ne jamais
                           réécrire un fichier data/sections/*.json à la main
                           (trop volumineux), toujours passer par un petit lot.
```

### Commandes de référence

```bash
# (re)scanner tout (phase 1, non destructif pour l'enrichissement)
"C:/_WebServer/php/php.exe" tools/scan_inventory.php

# scanner une seule section
"C:/_WebServer/php/php.exe" tools/scan_inventory.php Common

# appliquer un lot d'enrichissement (phase 2)
"C:/_WebServer/php/php.exe" tools/apply_enrichment.php <Section> <cheminLotJson>
```

Le format d'un lot d'enrichissement (tableau JSON) est décrit en tête de
`tools/apply_enrichment.php`. Champ clé : `id` = `fichier::[Classe::]nom::ligne`
(voir un `data/sections/<Section>.json` existant pour le format exact — champs
`description`, `themes` (tableau d'ids de `themes.json`), `parameters`
(tableau `{name,type,description}`), `returns` (`{type,description}`),
`dependencies` (tableau de chaînes), `notes`).

**Workflow d'enrichissement pour une session future :**
1. Choisir un fichier source iAnseo non fait (voir §4).
2. Le lire en entier (`Read`).
3. Récupérer les `id` exacts déjà générés : filtrer
   `data/sections/<Section>.json` sur `file === "<chemin>"`.
4. Écrire un lot JSON dans le scratchpad (voir les fichiers
   `batch_common_*.json` déjà produits comme modèle de style/niveau de détail).
5. `php tools/apply_enrichment.php <Section> <lot.json>`.
6. Mettre à jour `data/progress.json` (`filesDone`/`filesPartial` de la
   section) et ce fichier PROGRESS.md.

## 2. Périmètre analysé (scanner phase 1)

Sections = dossiers racine de `Main\` (hors `Modules\`) :
Common, Accreditation, Api, Elimination, Final, HHT, Qualification,
Participants (fusion de `Participants/`, `Partecipants/`, `Partecipants-exp/`),
RunArchery, Scheduler, TV, Tournament, Install, Root (fichiers .php à la
racine de Main).

**Exclus explicitement** (non-iAnseo / non pertinent) :
- `Common/Languages/` (804 fichiers de traduction, pas du code)
- `Common/vendor/` (PhpSpreadsheet, ZipStream... — librairies tierces Composer)
- `Common/tcpdf/` (librairie PDF tierce)
- `Common/jQuery/`, `Common/ext-2.2/` (librairies JS, non pertinent PHP)
- `Common/PclZip/`, `Common/phplayersmenu/` (librairies tierces)
- `Common/ColorPicker/`, `Common/Images/`, `Common/Styles/`, `Common/Jack/`,
  `tmp/` (assets/vides)

Si de nouveaux dossiers tiers apparaissent plus tard, les ajouter à
`$EXCLUDE_DIR_NAMES` dans `tools/scan_inventory.php`.

**Règle de portée (2026-09-15, demande explicite utilisateur) : seules les
fonctions autonomes (`function foo(...)` au niveau global d'un fichier) sont
cataloguées — PAS les méthodes de classe/trait/interface.** Raison : le but
du module est de savoir si une fonction est directement réutilisable dans du
code PHP sans passer par l'instanciation/la définition d'un objet. Le
scanner (`tools/scan_inventory.php`) filtre donc désormais tout ce qui a un
`class` non-null (le champ `class` reste dans le schéma JSON mais vaut
toujours `null` en pratique).

**Bug corrigé le 2026-09-15 (trouvé par l'utilisateur via l'UI : `__construct`
de `Common/Obj_Scheduler.php` apparaissait alors qu'il aurait dû être exclu)
: le comptage de profondeur d'accolades du scanner ne tenait pas compte de
l'interpolation complexe de chaînes (`"texte {$obj->prop} texte"`). PHP
tokenise le `{` de `{$...}` comme `T_CURLY_OPEN` (un token "riche", pas un
simple caractère) mais le `}` fermant comme un token caractère `}` ordinaire
— donc chaque interpolation de ce type décomptait `$braceDepth` sans jamais
l'avoir incrémenté, ce qui dépilait la classe courante prématurément dès
qu'un fichier contenait ce genre de chaînes (très fréquent dans le code SQL
d'iAnseo, ex: `"...WHERE X={$this->tourId}..."`). Corrigé en traitant
`T_CURLY_OPEN`/`T_DOLLAR_OPEN_CURLY_BRACES` comme des ouvertures d'accolade
à part entière. **Si l'UI montre encore une méthode qui ne devrait pas être
là, c'est très probablement un cas similaire non couvert — vérifier d'abord
l'équilibrage des tokens `{`/`}` du fichier concerné avant de chercher
ailleurs.**

Historique des totaux après filtrage (pour référence, ne pas s'étonner des
écarts entre sessions) :
- 2026-09-15, filtrage méthodes seul (avant fix interpolation) : 1036 → 781
- 2026-09-15, après fix du bug d'interpolation `{$...}` : 781 → **714**
  (67 méthodes supplémentaires correctement exclues, toutes dans Common)

**Total brut cataloguée (phase 1) : 714 fonctions autonomes. Total enrichi
(phase 2, au 2026-09-15) : 422 (389 Common — TERMINÉ — + 33 Participants).**

| Section | Fonctions | Enrichies |
|---|---|---|
| Common | 389 | **389 (terminé)** |
| Accreditation | 21 | 0 |
| Api | 33 | 0 |
| Elimination | 3 | 0 |
| Final | 30 | 0 |
| HHT | 20 | 0 |
| Qualification | 30 | 0 |
| Participants | 33 | **33 (terminé)** |
| RunArchery | 6 | 0 |
| Scheduler | 26 | 0 |
| TV | 71 | 0 |
| Tournament | 48 | 0 |
| Install | 3 | 0 |
| Root | 1 | 0 |

(Table figée au 2026-09-15, avant l'expansion client-side (JS) et avant les
sessions suivantes — conservée pour historique. **État réel final : voir la
bannière "PROJET TERMINÉ" en tête de ce fichier et `data/progress.json`,
seule source de vérité à jour — 1646/1646, 14/14 sections, server+client.**)

## 3. Taxonomie des thèmes (`data/themes.json`)

Liste vivante — en ajouter si un thème manque, mais ne jamais renommer un
`id` existant déjà référencé par des fonctions cataloguées. Thèmes actuels :
db, security, session, i18n, qualification, final, elimination, ranking,
scheduling, participants, accreditation, printing, target, ui-template, api,
tv, hht, tournament, system, utility.

## 4. Détail de l'avancement — Common (le plus gros morceau, ~670 fichiers)

### Fichiers entièrement enrichis
- `Common/Fun_DB.inc.php` (39/39) — wrappers DB (safe_r_SQL/safe_w_SQL/
  safe_fetch/StrSafe_DB/...), debug, redirections, licence.
- `Common/BlockDefines.php` (14/14) — tout le système ACL (checkACL,
  checkFullACL, actualACL, subFeatureAcl, constantes AclXxx...).
- `Common/Lib/Fun_Phases.inc.php` (29/29) — arithmétique des phases de
  finales (namePhase, valueFirstPhase, bitwisePhaseId, deleteEvent,
  CheckDoubleIrm...).
- `Common/Globals.inc.php` (33/33, terminé le 2026-09-15) — get_text,
  sessions de tournoi (CheckTourSession/CreateTourSession/EraseTourSession),
  set_qual_session_flags, ACL de blocage (IsBlocked), SelectLanguage,
  JsonOut, checkCompetitionAnomalies, UpdateToInnoDb,
  createAvailableTargetSQL...
- `Common/Fun_Various.inc.php` (10/10, terminé le 2026-09-15) — synchro
  LookUpEntries (checkAgainstLUE/getLUEArray/getLUEChanges), comboFromRs,
  calcMaxTeamPerson, prepareModalMask...
- `Common/Lib/CommonLib.php` (39/39, terminé le 2026-09-15) — système de
  poules match-play (getPoolMatches*/getPoolGrids*/getPoolLooserRank*,
  legacy 2 poules ET variante World Archery 4 poules), getApiScheduledSessions
  (requête unifiée de planning), ComboSession/ApiComboSession, get_photo_ianseo/
  get_flag_ianseo (cache image), CheckCredentials (intégration ianseo.net),
  get_Countries (table pays statique), OdfCapitalise, intToRoman...
  **Point d'attention relevé** : `Get_Image()` (ligne 459) semble être du
  code incomplet/buggé — exécute une requête SQL mais ne fait ni fetch ni
  return, et concatène ses paramètres directement dans le SQL sans
  StrSafe_DB (risque d'injection si les valeurs viennent d'une entrée
  utilisateur). À vérifier avant de s'appuyer dessus.

### Fichiers `Common/Lib/` entièrement enrichis (suite, 2026-09-15)
- `Common/Lib/Fun_Entries.inc.php` (2/2) — calculateAgeClass, calculateShootClass.
- `Common/Lib/Fun_Export.php` (1/1) — export_tournament (export complet d'un
  tournoi, ~50 tables).
- `Common/Lib/Fun_PrintOuts.php` (2/2) — CleanEvents, getTopEvent. Fichier
  physiquement volumineux (345 Ko) mais ne contient que ces 2 fonctions
  autonomes (le reste doit être des classes/données, hors périmètre §2).
- `Common/Lib/Fun_Scheduler.php` (1/1) — AddMinutes (seule fonction autonome
  d'un fichier de 345 Ko dominé par la classe TargetButt et consorts).
- `Common/Lib/TimeZones.php` (1/1) — getTimeZones (liste statique).
- `Common/Lib/Fun_FormatText.inc.php` (6/6) — ManageHTML (⚠️ voir note),
  LangTr, AdjustCaseTitle, FirstLetters(WithDots), GetPaddedNames.
- `Common/Lib/Fun_Modules.php` (10/10) — configuration par module/tournoi
  (getModuleParameter/setModuleParameter/...) et système de hooks "Jack"
  (registerJack/removeJack/runJack).
- `Common/Lib/UpdateTournament.inc.php` (3/3) — UpdateTournament (migration
  historique d'un tournoi exporté, ~1300 lignes de blocs chronologiques),
  UpdateDivsClass, GetNewUuidOnce.

**Points d'attention relevés dans ce lot** :
- `Common/Lib/Fun_FormatText.inc.php::ManageHTML()` ré-autorise `<`/`>`
  après échappement HTML → protection XSS partiellement annulée, à ne pas
  utiliser sur une entrée utilisateur non fiable sans validation
  supplémentaire.
- `Common/Lib/Fun_Modules.php::getModule()` concatène son paramètre `$like`
  directement dans le SQL sans `StrSafe_DB()` → préférer
  `getModuleParameterLike()` si la valeur n'est pas totalement maîtrisée.
- `Common/Lib/Fun_ClubTeam.local.inc.php::WinnerFrom2to3()` est marquée TODO
  dans le code source ("pourrait remplacer le passage de phase dans
  UpdateScore2.php si bien testée") — logique potentiellement redondante.
- `Common/Lib/ArrTargets.inc.php::GetLetterFromSearch()` n'a pas de `return`
  explicite en fin de fonction (retourne `null` implicitement si aucune
  correspondance) — comportement probablement voulu mais à vérifier avant
  d'en dépendre strictement.

### `Common/Lib/` — TERMINÉ (2026-09-15, 15/15 fichiers, 158 fonctions)
Dernier lot : `Common/Lib/ScorecardsLib.php` (6 — génération PDF des feuilles
de marque, cœur du moteur d'impression des scorecards),
`Common/Lib/Fun_ClubTeam.local.inc.php` (9 — module compétition par club),
`Common/Lib/Fun_DateTime.inc.php` (14 — conversions/formatage de dates),
`Common/Lib/Fun_Final.local.inc.php` (8 — progression de phase des finales
individuelles, export .lst, gestion du match "en direct"),
`Common/Lib/ArrTargets.inc.php` (26 — **le système de correspondance
lettre/valeur de flèche `$LetterPoint`, fondamental pour tout le scoring
iAnseo** : ValutaArrowString, DecodeFromLetter, GetMaxScores, GetTarget...).

(`Common/Lib/Obj_RankFactory.php`, `ics-class.php`, `wiki.php` : 0 fonction
autonome détectée, uniquement des classes — hors périmètre §2, ne rien y
chercher.)

### Fichiers restants dans Common (2026-09-15, liste vérifiée par requête sur
le catalogue — corrige les estimations précédentes de §4 sur Rank/ et
ScoreEditor/, qui dataient d'avant le fix du filtre méthodes)

**Rank/ et ScoreEditor/ vérifiés : 0 fonction autonome.**
`Common/Rank/` ne contient que des classes (`Obj_Rank*.php` — RankFactory
et ses variantes) : les anciennes estimations ("25 fonctions") venaient du
scan brut d'avant le fix du bug d'interpolation `{$...}` (voir §2) et sont
fausses. `Common/ScoreEditor/` : les fichiers `Ajax*.php` sont des scripts
procéduraux sans fonction top-level, `Score.class.php` est une classe. **Ne
pas retenter ces deux dossiers — rien à y cataloguer.**

### Common — TERMINÉ (2026-09-15, session 4) — 389/389 (100%)

Les 4 derniers fichiers (tous priorité basse — système de mise à jour de
schéma DB et intégration ORIS/World Archery) ont été enrichis dans cet
ordre : `Common/UpdateDb.inc.php` (1/1), `Common/UpdatePreOpen.inc.php`
(3/3), `Common/UpdateFunctions.inc.php` (29 migrations historiques
`<Action>_<AAAAMMJJ>`, de 2010 à 2026, appelées depuis
`UpdatePreOpen.inc.php` — voir liste complète dans le catalogue),
`Common/OrisFunctions.php` (37 — génération des documents PDF/exports ORIS
World Archery : en-têtes, listes de départ, statistiques, records,
classements via `Obj_RankFactory`, tableau des médailles individuel/équipe,
variante ODF spécifique World Archery). **Aucun fichier restant dans
Common — la section est intégralement cataloguée et enrichie.**

Commande utile pour vérifier l'exhaustivité de n'importe quelle section :
```
php -r '$d=json_decode(file_get_contents("data/sections/Common.json"),true);
$b=[];foreach($d["functions"] as $f){$b[$f["file"]]["t"]=($b[$f["file"]]["t"]??0)+1;
$b[$f["file"]]["d"]=($b[$f["file"]]["d"]??0)+($f["enriched"]?1:0);}
foreach($b as $file=>$c) if($c["d"]<$c["t"]) echo "$file : {$c["d"]}/{$c["t"]}\n";'
```

Après Common : `Common/Menu.php`/`Obj_Scheduler.php`/`Obj_Target.php`
contiennent des classes — seules leurs éventuelles fonctions autonomes hors
classe sont cataloguées (voir §2 règle de portée) ; `UpdateDb-*.inc.php`
(fichiers historiques 2010-2025) n'apparaissent pas dans le catalogue —
vérifier s'ils contiennent des fonctions autonomes avant de les considérer
"faits".

## 5. Autres sections

### Participants — TERMINÉE (33/33, 2026-09-15)
Fusion de `Partecipants/` (actif, référencé partout dans `Common/Menu.php`),
`Partecipants-exp/` (UI alternative de gestion des participants) et
`Participants/` (dossier anglais SANS faute — **jamais référencé** depuis
`Common/Menu.php` ni ailleurs dans le code core lors de la recherche
effectuée ; statut incertain : code orphelin ou réécriture non branchée,
à clarifier avec l'utilisateur si besoin).

**Doublons fonctionnels identifiés** (documentés dans les `notes` de chaque
entrée du catalogue) :
- `GetRows()` : `Partecipants/Fun_Partecipants.local.inc.php` (tournoi
  courant, `$_SESSION['TourId']`) vs `Participants/getRows.php` (paramétrée
  `$TourId`, supporte multi-tournoi pour l'accréditation).
- `getTargets()` : `Partecipants/Fun_Targets.php` (tournoi courant) vs
  `Participants/getRows.php` (paramétrée `$TourId`).
- `Params4Recalc()` et `RecalculateShootoffAndTeams()` : mêmes paires
  légacy/paramétrée entre `Partecipants/Fun_Partecipants.local.inc.php` et
  `Participants/lib.php`.

**Code mort probable** : `old_getAthletes()` et `__getAthletes()` dans
`Partecipants-exp/functions/rows.inc.php` semblent être d'anciennes
variantes de `getAthletes()` conservées mais non confirmées utilisées.

### Autres sections — TOUTES TERMINÉES (voir bannière en tête de fichier)

Ancienne section listant les sections restantes — obsolète depuis que TV
(la dernière) a atteint 108/108 le 2026-09-15. Accreditation, Api,
Elimination, Final, HHT, Qualification, RunArchery, Scheduler, TV,
Tournament, Install, Root sont toutes à 100% (server+client), au même titre
que Common et Participants. Plus aucune section en attente.

## 6. Notes techniques importantes découvertes en cours de route

- **Portée = fonctions autonomes uniquement, pas les méthodes.** Voir §2. Si
  un fichier ne contient qu'une classe (ex: une future `Obj_Xxx.php`), il
  apparaîtra dans le scan avec 0 fonction — normal, ne pas chercher à le
  "réparer", ce n'est simplement pas dans la portée du catalogue.
- Les vraies fonctions DB s'appellent `safe_r_SQL` / `safe_w_SQL` (S-Q-L en
  majuscules), pas `safe_r_sql`/`safe_w_sql` — PHP étant insensible à la
  casse pour les noms de fonctions, les deux graphies fonctionnent dans le
  code, mais le catalogue référence la casse réellement déclarée.
- `CheckTourSession()` est définie dans `Common/Globals.inc.php` (pas dans
  `Common/Fun_Sessions.inc.php` comme on pourrait le supposer) ; elle est
  donc disponible dès `require_once(.../config.php)` sans include
  supplémentaire.
- Le PHP CLI local (`C:\_WebServer\php\php.exe`) n'a PAS l'extension
  `mbstring` chargée (contrairement au PHP du serveur web Apache, qui lui
  l'a — voir `lib/models.php::normalize()` qui a un fallback
  `function_exists('mb_strtolower')`). Toujours prévoir ce genre de fallback
  dans le code CLI de ce module.
- Le module est protégé par `checkFullACL(AclRoot, '', AclReadOnly)` (comme
  `Update/` et les autres outils root-only) — un vrai test dans le
  navigateur nécessite d'être connecté en root sur un tournoi ouvert.
- Testé sans session de tournoi : `index.php` et `ajax.php` répondent
  correctement (redirection "No Competition Selected", pas d'erreur PHP
  fatale) — voir historique de session pour la méthode de test via `curl`
  sur `http://localhost/`.

## 7. Idées non implémentées (à considérer plus tard)

- Édition des descriptions directement depuis l'UI (actuellement lecture
  seule ; l'enrichissement se fait par édition de fichiers JSON + CLI).
- Détection automatique des dépendances (analyse statique des appels de
  fonction dans le corps) pour pré-remplir le champ `dependencies` au lieu
  de le documenter manuellement.
- Un export/rapport listant les fonctions dupliquées ou très similaires
  entre sections.
