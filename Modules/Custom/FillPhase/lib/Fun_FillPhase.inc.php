<?php
/**
 * FillPhase — logique de simulation (remplissage auto des scores de qualification
 * et avancement auto des matchs de finales), pour tester un tournoi rapidement.
 *
 * Toute l'écriture en base réutilise les chemins existants du cœur d'iAnseo :
 *  - Qualifications : même requête/UPDATE que Api/ISK-NG/Lib.php::DoImportData() (case 'Q'), puis
 *    FP_RecalcQualRanks() qui rejoue CalcRank() (Qualification/Fun_Qualification.local.inc.php,
 *    les mêmes fonctions que les liens "Classement par distance"/"Classement général" de
 *    Qualification/index.php) pour tous les recalculs de classement.
 *  - Finales : Final/Fun_MatchTotal.inc.php::UpdateArrowString() (qui appelle EvaluateMatch())
 *    puis Final/Fun_ChangePhase.inc.php::move2NextPhase()/move2NextPhaseTeam().
 */

require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/ArrTargets.inc.php');
require_once('Common/Lib/Fun_Phases.inc.php');
require_once('Common/Lib/Obj_RankFactory.php');
require_once('Qualification/Fun_Qualification.local.inc.php');
require_once('Api/ISK-NG/Lib.php');
require_once('Final/Fun_MatchTotal.inc.php');
require_once('Final/Fun_ChangePhase.inc.php');
require_once('Common/Lib/Fun_FormatText.inc.php');
require_once('Partecipants/Fun_Targets.php');

// ═══════════════════════════════════════════════════════════════════════════
// QUALIFICATIONS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Statut de chaque départ de qualification (nb archers / nb remplis / nb validés / nb sans
 * cible), détaillé série par série (une série = une distance) pour permettre un remplissage fin.
 * "Rempli" = un score existe (QuD{n}ArrowString non vide) ; "validé" = feuille de marque
 * confirmée (QuConfirm), comme après un scan sur Modules/Barcodes/GetScoreBarCode.php — deux
 * statuts distincts, remplir n'implique plus valider. "unassigned" = présent sur le départ mais
 * sans cible/lettre (QuTarget=0 ou QuLetter='') — archers ajoutés via FP_CompleteQualSession() en
 * attente de FP_AssignQualTargets().
 */
function FP_GetQualSessionsStatus($tourId) {
    $tourId = intval($tourId);
    $out = array();

    // archers inscrits mais sans départ (QuSession=0) : proposés à l'affectation sur chaque départ
    $rsNo = safe_r_sql("SELECT COUNT(*) AS Nb FROM Entries INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession=0");
    $noSession = intval(safe_fetch($rsNo)->Nb ?? 0);

    foreach (GetSessions('Q', false, null, $tourId) as $ses) {
        $sesOrder = intval($ses->SesOrder);
        $dists    = getArrowEnds($sesOrder, 0, $tourId);
        if (!count($dists)) continue;

        $mask = 0;
        $filledCond = array();
        foreach (array_keys($dists) as $d) {
            $d = intval($d);
            $mask |= (1 << $d);
            $filledCond[] = "QuD{$d}ArrowString!=''";
        }
        $filledCond = implode(' AND ', $filledCond);

        $rs = safe_r_sql("SELECT COUNT(*) AS Nb,
                SUM(IF((QuConfirm & {$mask})={$mask}, 1, 0)) AS NbConfirmed,
                SUM(IF({$filledCond}, 1, 0)) AS NbFilled,
                SUM(IF(QuTarget=0 OR QuLetter='', 1, 0)) AS NbUnassigned
            FROM Entries
            INNER JOIN Qualifications ON QuId=EnId
            WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$sesOrder}");
        $r = safe_fetch($rs);
        $total = intval($r->Nb ?? 0);

        // capacité physique du départ (nb cibles x archers/cible) et places encore libres, pour le
        // bouton "Compléter le départ" (nombre de places par défaut, désactivation si complet).
        $capacity = 0;
        $rsCap = safe_r_sql("SELECT SesTar4Session, SesAth4Target FROM Session
            WHERE SesTournament={$tourId} AND SesOrder={$sesOrder} AND SesType='Q'");
        if ($rCap = safe_fetch($rsCap)) {
            $capacity = intval($rCap->SesTar4Session) * intval($rCap->SesAth4Target);
        }
        $emptySlots = max(0, $capacity - $total);

        $perDist = array();
        foreach (array_keys($dists) as $dist) {
            $dist = intval($dist);
            $bit  = 1 << $dist;
            $rsD = safe_r_sql("SELECT
                    SUM(IF((QuConfirm & {$bit})={$bit}, 1, 0)) AS NbConfirmed,
                    SUM(IF(QuD{$dist}ArrowString!='', 1, 0)) AS NbFilled
                FROM Entries
                INNER JOIN Qualifications ON QuId=EnId
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$sesOrder}");
            $rD = safe_fetch($rsD);

            $perDist[] = array(
                'dist'      => $dist,
                'total'     => $total,
                'filled'    => intval($rD->NbFilled ?? 0),
                'confirmed' => intval($rD->NbConfirmed ?? 0),
            );
        }

        $out[] = array(
            'session'    => $sesOrder,
            'label'      => $ses->Descr,
            'total'      => $total,
            'filled'     => intval($r->NbFilled ?? 0),
            'confirmed'  => intval($r->NbConfirmed ?? 0),
            'unassigned' => intval($r->NbUnassigned ?? 0),
            'distances'  => $perDist,
            'capacity'   => $capacity,
            'emptySlots' => $emptySlots,
            'noSession'  => $noSession,
        );
    }

    return $out;
}

/**
 * Catégories d'âge et armes actives de ce tournoi (listes pour le formulaire "Compléter le
 * départ") ; le genre n'a pas besoin d'être lu en base, c'est un choix binaire fixe (Entries.EnSex
 * 0=Homme/1=Femme).
 */
function FP_GetQualFilterOptions($tourId) {
    $tourId = intval($tourId);

    // Les "classes" iAnseo encodent l'âge ET le genre dans un même code (ex. S1H/S1F = Senior 1
    // Homme/Femme) : on les regroupe par tranche d'âge réelle (ClAgeFrom/ClAgeTo) pour présenter
    // une liste de catégories d'âge SANS le genre (demande explicite de l'utilisateur) — le genre
    // reste un filtre complètement indépendant (Entries.EnSex). Un groupe expose tous les ClId
    // qu'il réunit (en pratique un par genre) : le filtrage se fait ensuite par EnClass IN (...),
    // sans jamais recombiner avec le genre choisi (deux critères indépendants, comme demandé).
    $rows = array();
    $rs = safe_r_sql("SELECT ClId, ClDescription, ClAgeFrom, ClAgeTo FROM Classes
        WHERE ClTournament={$tourId} AND ClAthlete='1' ORDER BY ClViewOrder, ClId");
    while ($r = safe_fetch($rs)) $rows[] = $r;

    $groups = array();
    foreach ($rows as $r) {
        $key = intval($r->ClAgeFrom) . '-' . intval($r->ClAgeTo);
        if (!isset($groups[$key])) {
            $groups[$key] = array('label' => trim($r->ClDescription), 'classIds' => array(), 'descs' => array());
        }
        $groups[$key]['classIds'][] = trim($r->ClId);
        $groups[$key]['descs'][]    = trim($r->ClDescription);
    }
    $classes = array();
    foreach ($groups as $g) {
        $label = count($g['descs']) > 1 ? FP_CommonWordPrefix($g['descs']) : $g['label'];
        $classes[] = array('label' => ($label !== '' ? $label : $g['label']), 'classIds' => $g['classIds']);
    }

    $divisions = array();
    $rs = safe_r_sql("SELECT DivId, DivDescription FROM Divisions
        WHERE DivTournament={$tourId} AND DivAthlete='1' ORDER BY DivViewOrder, DivId");
    while ($r = safe_fetch($rs)) $divisions[] = array('id' => trim($r->DivId), 'label' => $r->DivDescription);

    return array('classes' => $classes, 'divisions' => $divisions);
}

/**
 * Préfixe de mots commun à une liste de libellés (ex. ["U11 Femme","U11 Homme"] -> "U11"), pour
 * dériver un libellé "catégorie d'âge" sans la mention du genre à partir d'un groupe de classes.
 * Retourne '' si les libellés n'ont aucun mot de préfixe commun (groupe hétérogène).
 */
function FP_CommonWordPrefix($strings) {
    if (!count($strings)) return '';
    $words0 = explode(' ', $strings[0]);
    $prefixLen = count($words0);
    foreach ($strings as $s) {
        $words = explode(' ', $s);
        $len = 0;
        while ($len < $prefixLen && $len < count($words) && $words[$len] === $words0[$len]) $len++;
        $prefixLen = $len;
    }
    return trim(implode(' ', array_slice($words0, 0, $prefixLen)));
}

/**
 * Résout l'id Countries (club/structure) pour ce tournoi à partir d'un code (CoCode), en créant
 * la ligne si besoin — même principe que la résolution club de Partecipants/PopEdit.php (recherche
 * par CoCode+CoTournament, sinon INSERT, puis UPDATE du nom dans tous les cas).
 */
function FP_ResolveClubCountryId($tourId, $code, $name) {
    $tourId = intval($tourId);
    $code   = mb_convert_case(trim((string) $code), MB_CASE_UPPER, 'UTF-8');
    if ($code === '') return 0;

    $rs = safe_r_sql("SELECT CoId FROM Countries WHERE CoCode=" . StrSafe_DB($code) . " AND CoTournament={$tourId}");
    if ($r = safe_fetch($rs)) {
        $coId = intval($r->CoId);
    } else {
        safe_w_sql("INSERT INTO Countries (CoTournament,CoCode) VALUES ({$tourId}," . StrSafe_DB($code) . ")");
        $coId = intval(safe_w_last_id());
    }
    safe_w_sql("UPDATE Countries SET CoName=" . StrSafe_DB(AdjustCaseTitle((string) $name)) . "
        WHERE CoId={$coId} AND CoTournament={$tourId}");
    return $coId;
}

/**
 * Choisit au hasard une classe (catégorie d'âge/genre) et une division (arme) valides pour un
 * licencié de la base fédérale. LookUpEntries.LueDivision/LueClass sont en pratique toujours vides
 * sur cette installation (constaté en base — l'arme et la catégorie d'âge sont des choix propres
 * à chaque compétition, pas un attribut de licence), donc la catégorie d'âge est dérivée comme le
 * fait le cœur d'iAnseo pour l'auto-complétion de classe (Partecipants/CheckCtrlCode.php,
 * Participants/lib.php) : year(Tournament.ToWhenTo)-year(date de naissance) entre ClAgeFrom et
 * ClAgeTo, avec ClSex compatible (-1 = unisexe). $classIds/$divIds (vides = tout ce qui est actif
 * dans le tournoi) restreignent le choix ; la division est en plus restreinte par
 * Classes.ClDivisionsAllowed quand la classe choisie en a une. Retourne array($classId,$divId) ou
 * null si aucune combinaison valide (classe compatible avec l'âge/genre, puis division compatible
 * avec cette classe et le filtre arme).
 */
function FP_PickClassAndDivisionForArcher($tourId, $sex, $dob, $classIds, $divIds) {
    $tourId = intval($tourId);
    $sex    = intval($sex);
    $dob    = StrSafe_DB($dob);

    $where = "ClTournament={$tourId} AND ClAthlete='1' AND ClSex IN (-1,{$sex})
        AND (YEAR((SELECT ToWhenTo FROM Tournament WHERE ToId={$tourId})) - YEAR({$dob})) BETWEEN ClAgeFrom AND ClAgeTo";
    if (count($classIds)) {
        $where .= ' AND ClId IN (' . implode(',', array_map('StrSafe_DB', $classIds)) . ')';
    }

    $classes = array();
    $rs = safe_r_sql("SELECT ClId, ClDivisionsAllowed FROM Classes WHERE {$where}");
    while ($r = safe_fetch($rs)) $classes[] = $r;
    if (!count($classes)) return null;

    $cl = $classes[array_rand($classes)];

    $divWhere = "DivTournament={$tourId} AND DivAthlete='1'";
    if (count($divIds)) {
        $divWhere .= ' AND DivId IN (' . implode(',', array_map('StrSafe_DB', $divIds)) . ')';
    }
    if (trim($cl->ClDivisionsAllowed) !== '') {
        $allowed = array_map('trim', explode(',', $cl->ClDivisionsAllowed));
        $divWhere .= ' AND DivId IN (' . implode(',', array_map('StrSafe_DB', $allowed)) . ')';
    }

    $divs = array();
    $rs = safe_r_sql("SELECT DivId FROM Divisions WHERE {$divWhere}");
    while ($r = safe_fetch($rs)) $divs[] = trim($r->DivId);
    if (!count($divs)) return null;

    return array(trim($cl->ClId), $divs[array_rand($divs)]);
}

/**
 * Crée une nouvelle inscription (Entries+Qualifications, QuSession=$session) dans ce tournoi à
 * partir d'une ligne de la base fédérale LookUpEntries (licencié pas encore inscrit à CE
 * tournoi) — même champs/logique que Partecipants/PopEdit.php pour une inscription neuve
 * ($id==0) : résolution du club (FP_ResolveClubCountryId), classe/division via
 * FP_PickClassAndDivisionForArcher(), EnAthlete via le croisement Divisions/Classes du tournoi,
 * blason par défaut via Partecipants/Fun_Targets.php::getTargets() (même mécanisme de repli que
 * Fun_Partecipants.local.inc.php::GetRows() pour une EnTargetFace absente/invalide). $defTargets
 * est le résultat de getTargets() (calculé une seule fois par appelant, pas par archer).
 * $session (0 par défaut) n'affecte QUE le départ : aucune cible/lettre n'est posée ici, c'est le
 * rôle de FP_AssignQualTargets(). Retourne null si aucune classe/division valide n'a pu être
 * choisie (voir FP_PickClassAndDivisionForArcher).
 */
function FP_CreateEntryFromLue($lue, $tourId, $classIds, $divIds, $defTargets, $session = 0) {
    $tourId = intval($tourId);
    $sex    = intval($lue->LueSex);
    $dob    = trim((string) $lue->LueCtrlCode);
    if ($dob === '' || $dob === '0000-00-00') return null;

    $pick = FP_PickClassAndDivisionForArcher($tourId, $sex, $dob, $classIds, $divIds);
    if ($pick === null) return null;
    list($class, $division) = $pick;

    $t = safe_r_sql("SELECT DivAthlete and ClAthlete as Athlete FROM Divisions
        INNER JOIN Classes ON DivTournament=ClTournament
        WHERE DivTournament={$tourId} AND DivId=" . StrSafe_DB($division) . " AND ClId=" . StrSafe_DB($class));
    $u         = safe_fetch($t);
    $enAthlete = ($u && $u->Athlete) ? 1 : 0;

    $coId = FP_ResolveClubCountryId($tourId, $lue->LueCountry, $lue->LueCoShort !== '' ? $lue->LueCoShort : $lue->LueCoDescr);

    $targetFace = 0;
    if (!empty($defTargets[$division][$class])) {
        reset($defTargets[$division][$class]);
        $targetFace = intval(key($defTargets[$division][$class]));
    }

    $now = date('Y-m-d H:i:s');
    safe_w_sql("INSERT INTO Entries SET
        EnTimestamp=" . StrSafe_DB($now) . ",
        EnMainInfoUpdate=" . StrSafe_DB($now) . ",
        EnTournament={$tourId},
        EnDivision=" . StrSafe_DB($division) . ",
        EnClass=" . StrSafe_DB($class) . ",
        EnAthlete={$enAthlete},
        EnSubClass='',
        EnAgeClass=" . StrSafe_DB($class) . ",
        EnCountry={$coId},
        EnIocCode=" . StrSafe_DB(trim($lue->LueIocCode)) . ",
        EnDob=" . StrSafe_DB($dob) . ",
        EnCode=" . StrSafe_DB(trim($lue->LueCode)) . ",
        EnName=" . StrSafe_DB(AdjustCaseTitle(trim($lue->LueFamilyName))) . ",
        EnFirstName=" . StrSafe_DB(AdjustCaseTitle(trim($lue->LueName))) . ",
        EnSex={$sex},
        EnTargetFace={$targetFace},
        EnStatus=0,
        EnIndClEvent=1, EnTeamClEvent=1, EnIndFEvent=1, EnTeamFEvent=1, EnTeamMixEvent=1");

    $enId = intval(safe_w_last_id());
    safe_w_sql("INSERT INTO Qualifications (QuId, QuSession) VALUES ({$enId}, " . intval($session) . ')');

    return $enId;
}

/**
 * Complète un départ de qualification en y INSCRIVANT des archers pris au hasard (QuSession
 * seulement) — ne leur affecte PAS de cible/lettre, c'est le rôle de FP_AssignQualTargets()
 * (bouton séparé), pour permettre de choisir qui est sur le départ avant de décider comment la
 * salle est occupée. Le vivier combine deux sources :
 *  - les archers déjà inscrits au tournoi mais pas encore affectés à un départ
 *    (Qualifications.QuSession=0 — "orphelins" venus de la saisie/import des participants) :
 *    simple affectation d'une inscription existante, même principe que QP_UpdateParticipant
 *    (Modules/Custom/PlanQualifs/lib/models.php) ;
 *  - les licenciés de la base fédérale (table LookUpEntries, LueDefault='1' = fiche courante)
 *    PAS encore inscrits à ce tournoi : pour chacun sélectionné, une nouvelle inscription
 *    (Entries+Qualifications) est créée au préalable via FP_CreateEntryFromLue(), comme le ferait
 *    un ajout manuel de participant (Partecipants/PopEdit.php) à partir d'une recherche dans la
 *    base fédérale (Partecipants/SearchArcher.php) — puis affectée exactement comme un orphelin.
 * $classIds/$sexList/$divIds (tableaux ; vide = pas de filtre sur ce critère) filtrent le vivier —
 * chaque liste admet une sélection multiple (OR au sein d'une même liste, AND entre listes).
 * $clubPrefix (chaîne, vide = pas de filtre) restreint aux archers dont le numéro de structure
 * commence par ce préfixe (Countries.CoCode pour les orphelins, LookUpEntries.LueCountry pour les
 * licenciés fédéraux). $count (0/null = toute la place disponible) borne le nombre d'archers
 * ajoutés, elle-même bornée par la capacité physique du départ (nb cibles x archers/cible) moins
 * le nombre d'archers déjà présents — si le vivier filtré est plus petit que le nombre demandé/la
 * place disponible, on ajoute ce qu'on peut et on le signale dans le retour plutôt que d'échouer.
 */
function FP_CompleteQualSession($session, $tourId, $classIds, $sexList, $divIds, $clubPrefix, $count) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $toArray = function ($v) {
        if (is_array($v)) return array_filter($v, fn($x) => $x !== '' && $x !== null);
        return ($v !== '' && $v !== null) ? array($v) : array();
    };
    $classIds   = $toArray($classIds);
    $sexList    = $toArray($sexList);
    $divIds     = $toArray($divIds);
    $clubPrefix = trim((string) $clubPrefix);

    checkFullACL(AclRoot, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'Les qualifications sont verrouillées pour ce tournoi.');
    }

    $rs  = safe_r_sql("SELECT SesTar4Session, SesAth4Target FROM Session
        WHERE SesTournament={$tourId} AND SesOrder={$session} AND SesType='Q'");
    $ses = safe_fetch($rs);
    if (!$ses) return array('error' => 'Départ introuvable.');

    $capacity = intval($ses->SesTar4Session) * intval($ses->SesAth4Target);
    if ($capacity <= 0) {
        return array('error' => 'Départ sans cible configurée.');
    }

    $rsTotal = safe_r_sql("SELECT COUNT(*) AS Nb FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$session}");
    $total = intval(safe_fetch($rsTotal)->Nb ?? 0);
    $room  = max(0, $capacity - $total);
    if (!$room) {
        return array('assigned' => 0, 'requested' => 0, 'emptySlots' => 0, 'available' => 0, 'created' => 0);
    }

    // vivier 1 : archers déjà inscrits à ce tournoi mais pas encore affectés à un départ
    $join  = 'INNER JOIN Qualifications ON QuId=EnId';
    $where = "EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession=0";
    if (count($classIds)) {
        $where .= ' AND EnClass IN (' . implode(',', array_map('StrSafe_DB', $classIds)) . ')';
    }
    if (count($sexList)) {
        $where .= ' AND EnSex IN (' . implode(',', array_map('intval', $sexList)) . ')';
    }
    if (count($divIds)) {
        $where .= ' AND EnDivision IN (' . implode(',', array_map('StrSafe_DB', $divIds)) . ')';
    }
    if ($clubPrefix !== '') {
        $join  .= ' INNER JOIN Countries ON CoId=EnCountry AND CoTournament=EnTournament';
        $where .= ' AND CoCode LIKE ' . StrSafe_DB($clubPrefix . '%');
    }

    $pool = array();
    $rsPool = safe_r_sql("SELECT EnId FROM Entries {$join} WHERE {$where}");
    while ($r = safe_fetch($rsPool)) $pool[] = array('type' => 'existing', 'enId' => intval($r->EnId));

    // vivier 2 : licenciés fédéraux (LookUpEntries) pas encore inscrits à ce tournoi. LueDivision/
    // LueClass n'y sont en pratique jamais renseignés (constaté en base) : l'éligibilité "catégorie
    // d'âge" est donc dérivée de la date de naissance + sexe (même règle que
    // FP_PickClassAndDivisionForArcher, qui fera le choix précis division/classe à la création) ;
    // l'arme n'est filtrable qu'au moment de ce choix, pas sur le vivier.
    $lueWhere = "Lue.LueDefault='1'
        AND Lue.LueCtrlCode IS NOT NULL AND Lue.LueCtrlCode!='0000-00-00'
        AND NOT EXISTS (SELECT 1 FROM Entries ex WHERE ex.EnTournament={$tourId} AND ex.EnCode=Lue.LueCode AND ex.EnIocCode=Lue.LueIocCode)
        AND EXISTS (
            SELECT 1 FROM Classes
            WHERE ClTournament={$tourId} AND ClAthlete='1' AND ClSex IN (-1,Lue.LueSex)
              AND (YEAR(T.ToWhenTo) - YEAR(Lue.LueCtrlCode)) BETWEEN ClAgeFrom AND ClAgeTo"
              . (count($classIds) ? ' AND ClId IN (' . implode(',', array_map('StrSafe_DB', $classIds)) . ')' : '') . "
        )";
    if (count($sexList)) {
        $lueWhere .= ' AND Lue.LueSex IN (' . implode(',', array_map('intval', $sexList)) . ')';
    }
    if ($clubPrefix !== '') {
        $lueWhere .= ' AND Lue.LueCountry LIKE ' . StrSafe_DB($clubPrefix . '%');
    }

    $rsLue = safe_r_sql("SELECT Lue.* FROM LookUpEntries Lue
        INNER JOIN Tournament T ON T.ToId={$tourId}
        WHERE {$lueWhere}");
    while ($r = safe_fetch($rsLue)) $pool[] = array('type' => 'lue', 'lue' => $r);

    shuffle($pool);

    $requested = intval($count) > 0 ? intval($count) : $room;
    $maxToAdd  = min($requested, $room);

    $defTargets = getTargets();
    $created    = 0;
    $assigned   = 0;

    foreach ($pool as $item) {
        if ($assigned >= $maxToAdd) break;

        if ($item['type'] === 'lue') {
            $archer = FP_CreateEntryFromLue($item['lue'], $tourId, $classIds, $divIds, $defTargets, $session);
            if ($archer === null) continue;
            $created++;
        } else {
            $archer = intval($item['enId']);
            safe_w_sql("UPDATE Qualifications SET QuSession={$session} WHERE QuId={$archer} AND QuSession=0");
        }

        $assigned++;
    }

    return array(
        'assigned'   => $assigned,
        'requested'  => $requested,
        'emptySlots' => $room,
        'available'  => count($pool),
        'created'    => $created,
    );
}

/**
 * Affecte une cible+lettre aux archers déjà présents sur un départ (QuSession=$session) mais pas
 * encore affectés à un emplacement physique (QuTarget=0 ou QuLetter='') — en pratique les archers
 * ajoutés via FP_CompleteQualSession(), qui ne fait plus qu'inscrire sur le départ sans poser de
 * cible. Tirage au hasard parmi les emplacements encore libres, même table de lettres/même
 * construction de QuTargetNo que l'ancien FP_CompleteQualSession() (et même prise en compte de
 * SesFirstTarget — voir le commentaire détaillé ci-dessous). Idempotent : ne touche que les
 * archers sans cible ; si le départ a moins de place libre que d'archers à affecter (ne devrait
 * pas arriver puisque FP_CompleteQualSession() borne déjà ses ajouts à la capacité du départ), le
 * surplus reste non affecté et c'est signalé dans le retour plutôt que de planter.
 */
function FP_AssignQualTargets($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    checkFullACL(AclRoot, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'Les qualifications sont verrouillées pour ce tournoi.');
    }

    $rs  = safe_r_sql("SELECT SesTar4Session, SesAth4Target, SesFirstTarget FROM Session
        WHERE SesTournament={$tourId} AND SesOrder={$session} AND SesType='Q'");
    $ses = safe_fetch($rs);
    if (!$ses) return array('error' => 'Départ introuvable.');

    $targets      = intval($ses->SesTar4Session);
    $athPerTarget = intval($ses->SesAth4Target);
    $firstTarget  = max(1, intval($ses->SesFirstTarget));
    if ($targets <= 0 || $athPerTarget <= 0) {
        return array('error' => 'Départ sans cible configurée.');
    }

    // même table de lettres que QP_UpdateParticipant (Modules/Custom/PlanQualifs/lib/models.php)
    $letters = array(1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D', 5 => 'E', 6 => 'F', 7 => 'G', 8 => 'H');

    $occupied = array();
    $rsOcc = safe_r_sql("SELECT QuTarget, QuLetter FROM Qualifications
        INNER JOIN Entries ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
          AND QuSession={$session} AND QuTarget!=0 AND QuLetter!=''");
    while ($r = safe_fetch($rsOcc)) $occupied[intval($r->QuTarget) . '|' . $r->QuLetter] = true;

    // les cibles d'un départ sont numérotées [SesFirstTarget .. SesFirstTarget+SesTar4Session-1],
    // PAS [1..SesTar4Session] — confirmé par Partecipants/TargetFromRank.php, qui rejette toute
    // cible hors de cet intervalle (`SesFirstTarget > destFrom` ou `SesTar4Session+SesFirstTarget-1
    // < destTo`). `Tournament/ManSessions.php` permet de régler "Première Cible" par départ
    // (ex. départ 2 commence à la cible 6) pour que plusieurs départs successifs sur le même
    // créneau se partagent la même salle sans se chevaucher physiquement.
    $emptySlots = array();
    for ($t = $firstTarget; $t <= $firstTarget + $targets - 1; $t++) {
        for ($l = 1; $l <= min($athPerTarget, count($letters)); $l++) {
            $letter = $letters[$l];
            if (!isset($occupied["{$t}|{$letter}"])) {
                $emptySlots[] = array('target' => $t, 'letter' => $letter);
            }
        }
    }

    $unassigned = array();
    $rsU = safe_r_sql("SELECT EnId FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
          AND QuSession={$session} AND (QuTarget=0 OR QuLetter='')");
    while ($r = safe_fetch($rsU)) $unassigned[] = intval($r->EnId);

    if (!count($unassigned) || !count($emptySlots)) {
        return array('assigned' => 0, 'unassigned' => count($unassigned), 'emptySlots' => count($emptySlots));
    }

    shuffle($unassigned);
    shuffle($emptySlots);

    $assigned = 0;
    foreach ($unassigned as $archer) {
        if ($assigned >= count($emptySlots)) break;

        $slot     = $emptySlots[$assigned];
        $targetNo = $session . str_pad((string) $slot['target'], 3, '0', STR_PAD_LEFT) . $slot['letter'];
        safe_w_sql("UPDATE Qualifications
            SET QuTarget=" . intval($slot['target']) . ",
                QuLetter=" . StrSafe_DB($slot['letter']) . ",
                QuTargetNo=" . StrSafe_DB($targetNo) . "
            WHERE QuId={$archer} AND QuSession={$session} AND (QuTarget=0 OR QuLetter='')");
        $assigned++;
    }

    return array(
        'assigned'   => $assigned,
        'unassigned' => count($unassigned) - $assigned,
        'emptySlots' => count($emptySlots) - $assigned,
    );
}

/**
 * Inverse de FP_AssignQualTargets() : retire cible/lettre/n° de cible (QuTarget=0, QuLetter='',
 * QuTargetNo='') de tous les archers placés sur le départ, sans les désinscrire du départ ni du
 * tournoi. Retourne le nombre d'archers désaffectés dans 'unassigned'.
 */
function FP_UnassignQualTargets($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    checkFullACL(AclRoot, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'Les qualifications sont verrouillées pour ce tournoi.');
    }

    $ids = array();
    $rs = safe_r_sql("SELECT EnId FROM Entries INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$session}
          AND (QuTarget!=0 OR QuLetter!='')");
    while ($r = safe_fetch($rs)) $ids[] = intval($r->EnId);

    if (count($ids)) {
        safe_w_sql("UPDATE Qualifications SET QuTarget=0, QuLetter='', QuTargetNo=''
            WHERE QuSession={$session} AND QuId IN (" . implode(',', $ids) . ")");
    }
    return array('unassigned' => count($ids));
}

/**
 * Affecte à un départ les archers déjà inscrits au tournoi mais sans départ (QuSession=0), dans la
 * limite des places libres du départ (capacité - déjà inscrits). Comme "Compléter le départ", n'écrit
 * que QuSession : la cible/lettre se pose ensuite avec "Affecter les cibles".
 */
function FP_AssignUnsessionedToSession($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    checkFullACL(AclRoot, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'Les qualifications sont verrouillées pour ce tournoi.');
    }

    $rs  = safe_r_sql("SELECT SesTar4Session, SesAth4Target FROM Session
        WHERE SesTournament={$tourId} AND SesOrder={$session} AND SesType='Q'");
    $ses = safe_fetch($rs);
    if (!$ses) return array('error' => 'Départ introuvable.');

    $capacity = intval($ses->SesTar4Session) * intval($ses->SesAth4Target);
    if ($capacity <= 0) return array('error' => 'Départ sans cible configurée.');

    $total = intval(safe_fetch(safe_r_sql("SELECT COUNT(*) AS Nb FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$session}"))->Nb ?? 0);
    $room = max(0, $capacity - $total);

    $ids = array();
    $rsP = safe_r_sql("SELECT EnId FROM Entries INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession=0 ORDER BY EnId");
    while ($r = safe_fetch($rsP)) $ids[] = intval($r->EnId);

    $take = array_slice($ids, 0, $room);
    if (count($take)) {
        safe_w_sql("UPDATE Qualifications SET QuSession={$session} WHERE QuSession=0 AND QuId IN (" . implode(',', $take) . ")");
    }
    return array('assigned' => count($take), 'waiting' => count($ids), 'room' => $room);
}

/**
 * Vide un départ de qualification : supprime complètement (Entries+Qualifications) TOUS les
 * archers actuellement sur ce départ, qu'ils aient été ajoutés par "Compléter le départ" (base
 * fédérale ou orphelins réaffectés) ou qu'ils soient là depuis la saisie/import initial des
 * participants — choix explicite de l'utilisateur (outil de simulation sur tournoi de test,
 * "vider" = l'archer disparaît du tournoi, pas juste du départ). Irréversible : contrairement au
 * reste du module, il n'y a pas de "dé-vider" possible une fois les lignes supprimées.
 */
function FP_EmptyQualSession($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    checkFullACL(AclRoot, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'Les qualifications sont verrouillées pour ce tournoi.');
    }

    $ids = array();
    $rs = safe_r_sql("SELECT EnId FROM Entries INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND QuSession={$session}");
    while ($r = safe_fetch($rs)) $ids[] = intval($r->EnId);

    if (count($ids)) {
        $list = implode(',', $ids);
        safe_w_sql("DELETE FROM Qualifications WHERE QuId IN ({$list})");
        safe_w_sql("DELETE FROM Entries WHERE EnId IN ({$list})");
    }

    return array('emptied' => count($ids));
}

/**
 * Remplit toutes les séries (distances) non remplies d'un départ de qualification.
 * Idempotent (ne touche pas ce qui a déjà un score). Ne valide pas les feuilles — voir
 * FP_ValidateQualSession().
 */
function FP_FillQualSession($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $dists  = getArrowEnds($session, 0, $tourId);
    $filled = 0;

    foreach (array_keys($dists) as $dist) {
        $res = FP_FillQualDistance($session, intval($dist), $tourId);
        if (!empty($res['error'])) return $res;
        $filled += $res['filled'];
    }

    return array('filled' => $filled);
}

/**
 * Relance le calcul du classement exactement comme le ferait un clic sur les liens "Classement
 * par distance" puis "Classement général" de Qualification/index.php (CalcRank.php, fonction
 * CalcRank() de Qualification/Fun_Qualification.local.inc.php) : classement par division/classe
 * pour la série $dist, puis classement général (toutes séries confondues, dist=0) — ce second
 * appel est celui qui recalcule aussi le classement absolu et remet à jour les barrages
 * (ResetShootoff/ResetElimRows) des catégories dont le classement a changé. CalcRank() ne prend
 * pas de tournoi en paramètre (elle lit $_SESSION['TourId']) : comme FillPhase ne travaille
 * jamais que sur le tournoi en session, c'est cohérent sans le passer explicitement.
 */
function FP_RecalcQualRanks($dist) {
    $dist = intval($dist);
    if (CalcRank($dist)) return false;
    if (CalcRank(0))     return false;
    return true;
}

/**
 * Remplit une seule série (distance) non remplie d'un départ de qualification avec des
 * flèches valides tirées au sort, puis recalcule les classements (par série, puis général —
 * voir FP_RecalcQualRanks()). Idempotent (ne touche pas les feuilles qui ont déjà un score). Ne
 * valide pas les feuilles de marque — l'utilisateur les valide lui-même (écran standard ou
 * bouton "Valider" de ce module), comme dans le vrai flux de travail (saisie des scores, puis
 * validation séparée par scan de code-barres).
 */
function FP_FillQualDistance($session, $dist, $tourId) {
    $session = intval($session);
    $dist    = intval($dist);
    $tourId  = intval($tourId);

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $dists = getArrowEnds($session, $dist, $tourId);
    if (!isset($dists[$dist])) {
        return array('error' => 'Série introuvable pour ce départ.');
    }
    $endsArrows = intval($dists[$dist]['ends']) * intval($dists[$dist]['arrows']);
    if ($endsArrows <= 0) {
        return array('filled' => 0);
    }

    $sql = "SELECT EnId, TfT{$dist} AS TargetId,
            IF(TfGoldsChars{$dist}='',IF(TfGoldsChars='',ToGoldsChars,TfGoldsChars),TfGoldsChars{$dist}) AS GoldsChars,
            IF(TfXNineChars{$dist}='',IF(TfXNineChars='',ToXNineChars,TfXNineChars),TfXNineChars{$dist}) AS XNineChars
        FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        INNER JOIN Tournament ON ToId=EnTournament
        LEFT JOIN TargetFaces ON TfId=EnTargetFace AND TfTournament=EnTournament
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
          AND QuSession={$session} AND QuD{$dist}ArrowString=''";
    $rs = safe_r_sql($sql);

    $filled = 0;

    while ($r = safe_fetch($rs)) {
        $scoringLetters = FP_GetScoringLetters(intval($r->TargetId));

        $arrow = '';
        for ($i = 0; $i < $endsArrows; $i++) {
            // ~5% de manqués pour varier les totaux, sinon une valeur de score valide
            $arrow .= (!count($scoringLetters) || mt_rand(1, 100) <= 5)
                ? 'A'
                : $scoringLetters[array_rand($scoringLetters)];
        }

        list($score, $gold, $xnine) = ValutaArrowStringGX($arrow, $r->GoldsChars, $r->XNineChars);
        $hits = strlen(str_replace(' ', '', $arrow));

        $upd = "UPDATE Qualifications SET
                QuD{$dist}Score={$score}, QuD{$dist}Gold={$gold}, QuD{$dist}Xnine={$xnine},
                QuD{$dist}ArrowString=" . StrSafe_DB($arrow) . ", QuD{$dist}Hits={$hits},
                QuScore=QuD1Score+QuD2Score+QuD3Score+QuD4Score+QuD5Score+QuD6Score+QuD7Score+QuD8Score,
                QuGold=QuD1Gold+QuD2Gold+QuD3Gold+QuD4Gold+QuD5Gold+QuD6Gold+QuD7Gold+QuD8Gold,
                QuXnine=QuD1Xnine+QuD2Xnine+QuD3Xnine+QuD4Xnine+QuD5Xnine+QuD6Xnine+QuD7Xnine+QuD8Xnine,
                QuHits=QuD1Hits+QuD2Hits+QuD3Hits+QuD4Hits+QuD5Hits+QuD6Hits+QuD7Hits+QuD8Hits,
                QuTimestamp=" . StrSafe_DB(date('Y-m-d H:i:s')) . "
            WHERE QuId={$r->EnId}";
        safe_w_sql($upd);

        if (safe_w_affected_rows()) {
            $filled++;
        }
    }

    if ($filled) {
        FP_RecalcQualRanks($dist);
    }

    return array('filled' => $filled);
}

/**
 * Supprime les scores de toutes les séries d'un départ de qualification (l'inverse de
 * FP_FillQualSession()), série par série.
 */
function FP_ClearQualSession($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $dists   = getArrowEnds($session, 0, $tourId);
    $cleared = 0;

    foreach (array_keys($dists) as $dist) {
        $res = FP_ClearQualDistance($session, intval($dist), $tourId);
        if (!empty($res['error'])) return $res;
        $cleared += $res['cleared'];
    }

    return array('cleared' => $cleared);
}

/**
 * Supprime les scores d'une seule série (distance) d'un départ de qualification — l'inverse de
 * FP_FillQualDistance() : remet les champs à vide/zéro et redescend QuConfirm/QuSigned pour
 * cette série (une feuille sans score ne peut pas rester confirmée/signée), puis recalcule les
 * classements (par série, puis général — voir FP_RecalcQualRanks()). N'affecte pas l'affectation
 * cible/lettre de l'archer : seuls les scores sont effacés. Idempotent : ne touche que les
 * feuilles qui ont effectivement un score sur cette série.
 */
function FP_ClearQualDistance($session, $dist, $tourId) {
    $session = intval($session);
    $dist    = intval($dist);
    $tourId  = intval($tourId);

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $ids = array();
    $rs  = safe_r_sql("SELECT EnId FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
          AND QuSession={$session} AND QuD{$dist}ArrowString!=''");
    while ($r = safe_fetch($rs)) {
        $ids[] = intval($r->EnId);
    }
    if (!count($ids)) {
        return array('cleared' => 0);
    }

    $bit = 1 << $dist;
    safe_w_sql("UPDATE Qualifications SET
            QuD{$dist}ArrowString='', QuD{$dist}Score=0, QuD{$dist}Gold=0, QuD{$dist}Xnine=0, QuD{$dist}Hits=0,
            QuScore=QuD1Score+QuD2Score+QuD3Score+QuD4Score+QuD5Score+QuD6Score+QuD7Score+QuD8Score,
            QuGold=QuD1Gold+QuD2Gold+QuD3Gold+QuD4Gold+QuD5Gold+QuD6Gold+QuD7Gold+QuD8Gold,
            QuXnine=QuD1Xnine+QuD2Xnine+QuD3Xnine+QuD4Xnine+QuD5Xnine+QuD6Xnine+QuD7Xnine+QuD8Xnine,
            QuHits=QuD1Hits+QuD2Hits+QuD3Hits+QuD4Hits+QuD5Hits+QuD6Hits+QuD7Hits+QuD8Hits,
            QuConfirm = QuConfirm & ~{$bit}, QuSigned = QuSigned & ~{$bit}
        WHERE QuId IN (" . implode(',', $ids) . ')');

    FP_RecalcQualRanks($dist);

    return array('cleared' => count($ids));
}

/**
 * Valide ou dévalide toutes les séries déjà remplies d'un départ de qualification.
 */
function FP_SetQualSessionValidation($session, $tourId, $validate) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $dists   = getArrowEnds($session, 0, $tourId);
    $changed = 0;

    foreach (array_keys($dists) as $dist) {
        $res = FP_SetQualDistValidation($session, intval($dist), $tourId, $validate);
        if (!empty($res['error'])) return $res;
        $changed += $res['changed'];
    }

    return array('changed' => $changed, 'validated' => (bool) $validate);
}

/**
 * Valide (confirme) ou dévalide une série d'un départ déjà remplie : même opération que
 * Modules/Barcodes/GetScoreBarCode.php::updateArcher() (ce que fait un scan de code-barres,
 * qui ne fait que poser le bit QuConfirm — jamais QuSigned, un drapeau distinct), appliquée
 * en une fois à toute la série plutôt qu'archer par archer. Idempotent : la validation ne
 * touche que les feuilles qui ont un score saisi et pas encore confirmées ; la dévalidation ne
 * touche que celles actuellement confirmées.
 */
function FP_SetQualDistValidation($session, $dist, $tourId, $validate) {
    $session  = intval($session);
    $dist     = intval($dist);
    $tourId   = intval($tourId);
    $validate = (bool) $validate;

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $bit = 1 << $dist;
    if ($validate) {
        safe_w_sql("UPDATE Qualifications
                INNER JOIN Entries ON EnId=QuId
                SET QuConfirm = QuConfirm | {$bit}
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
                  AND QuSession={$session} AND QuD{$dist}ArrowString!='' AND (QuConfirm & {$bit})=0");
    } else {
        safe_w_sql("UPDATE Qualifications
                INNER JOIN Entries ON EnId=QuId
                SET QuConfirm = QuConfirm & ~{$bit}
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
                  AND QuSession={$session} AND (QuConfirm & {$bit})!=0");
    }

    return array('changed' => safe_w_affected_rows(), 'validated' => $validate);
}

/**
 * Réinitialise toutes les qualifications du tournoi (scores, confirmations, classements)
 * comme si aucune feuille n'avait encore été saisie.
 */
function FP_ResetQualifications($tourId) {
    $tourId = intval($tourId);

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $clear = '';
    for ($d = 1; $d <= 8; $d++) {
        $clear .= "QuD{$d}ArrowString='', QuD{$d}Score=0, QuD{$d}Gold=0, QuD{$d}Xnine=0, QuD{$d}Hits=0, ";
    }

    safe_w_sql("UPDATE Qualifications
            INNER JOIN Entries ON EnId=QuId
            SET {$clear}
                QuScore=0, QuGold=0, QuXnine=0, QuHits=0, QuConfirm=0, QuSigned=0
            WHERE EnTournament={$tourId}");

    $toRank = array('RnkIndCat' => array(), 'RnkIndFin' => array(), 'RnkTeamCat' => array(), 'RnkTeamFin' => array());
    $rs = safe_r_sql("SELECT EnId, EnIndClEvent, EnIndFEvent, EnTeamClEvent, (EnTeamFEvent+EnTeamMixEvent) AS EnTeamFinals,
            (ToElabTeam!=127) AS MakeTeamsFlag
        FROM Entries
        INNER JOIN Tournament ON ToId=EnTournament
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1");
    while ($r = safe_fetch($rs)) {
        if ($r->EnIndClEvent)                       $toRank['RnkIndCat'][]  = $r->EnId;
        if ($r->EnIndFEvent)                        $toRank['RnkIndFin'][]  = $r->EnId;
        if ($r->MakeTeamsFlag && $r->EnTeamClEvent) $toRank['RnkTeamCat'][] = $r->EnId;
        if ($r->MakeTeamsFlag && $r->EnTeamFinals)  $toRank['RnkTeamFin'][] = $r->EnId;
    }
    if (count($toRank['RnkIndCat']) || count($toRank['RnkIndFin']) || count($toRank['RnkTeamCat']) || count($toRank['RnkTeamFin'])) {
        CalculateRanks($toRank, $tourId, 0);
    }

    return array('ok' => true);
}

/**
 * Réinitialise les finales d'une seule catégorie (ind. ou équipe) : remet TOUT le tableau à l'état
 * "jamais tiré" (tous les emplacements, tirage initial compris, redeviennent vides), pour pouvoir
 * relancer "Initialiser les duels" depuis zéro. Idempotent.
 */
function FP_ResetFinalEvent($event, $team, $tourId) {
    $eventSql = StrSafe_DB($event);
    $team     = intval($team) ? 1 : 0;
    $tourId   = intval($tourId);

    checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadWrite);
    if (IsBlocked($team ? BIT_BLOCK_TEAM : BIT_BLOCK_IND)) {
        return array('error' => 'Les finales sont verrouillées pour ce tournoi.');
    }

    $table      = $team ? 'TeamFinals' : 'Finals';
    $px         = $team ? 'Tf' : 'Fin';
    $athleteCol = $team ? 'TfTeam' : 'FinAthlete';

    safe_w_sql("UPDATE {$table}
            INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
            SET {$athleteCol}=0" . ($team ? '' : ", {$px}Coach=0") . ",
                {$px}ArrowString='', {$px}Tiebreak='', {$px}Score=0, {$px}SetScore=0,
                {$px}SetPoints='', {$px}SetPointsByEnd='', {$px}WinnerSet=0,
                {$px}Tie=0, {$px}TbClosest=0, {$px}TbDecoded='', {$px}WinLose=0,
                {$px}Status=0, {$px}Confirmed=0, {$px}Golds=0, {$px}XNines=0
        WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND EvFinalFirstPhase!=0");

    // AbsIndividual.php/AbsTeam.php posent EvShootOff=1 une fois les ex-aequo "Initialiser les
    // duels" validés (c'est ce qui affiche le point vert sur cet écran) ; comme on efface tout,
    // on remet ce drapeau à 0 pour que l'écran redemande une validation.
    safe_w_sql("UPDATE Events SET EvShootOff=0
        WHERE EvTournament={$tourId} AND EvTeamEvent={$team} AND EvCode=" . $eventSql);

    return array('ok' => true);
}

/**
 * Réinitialise les finales (ind. ou équipe), toutes catégories confondues : délègue à
 * FP_ResetFinalEvent() pour chaque catégorie, comme FP_FillQualSession() délègue par série.
 */
function FP_ResetFinals($tourId, $team) {
    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;

    $table = $team ? 'TeamFinals' : 'Finals';
    $px    = $team ? 'Tf' : 'Fin';

    $rs = safe_r_sql("SELECT DISTINCT {$px}Event AS EvCode
        FROM {$table}
        INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
        WHERE {$px}Tournament={$tourId} AND EvFinalFirstPhase!=0 AND EvElimType!=5");
    $events = array();
    while ($r = safe_fetch($rs)) $events[] = $r->EvCode;

    foreach ($events as $ev) {
        $res = FP_ResetFinalEvent($ev, $team, $tourId);
        if (!empty($res['error'])) return $res;
    }

    return array('ok' => true);
}

/**
 * Réinitialise toutes les finales (ind. + équipe), sans toucher aux qualifications.
 */
function FP_ResetAllFinals($tourId) {
    $tourId = intval($tourId);

    $res = FP_ResetFinals($tourId, 0);
    if (!empty($res['error'])) return $res;

    $res = FP_ResetFinals($tourId, 1);
    if (!empty($res['error'])) return $res;

    return array('ok' => true);
}

/**
 * Prépare les tableaux R[]/bSO[] nécessaires pour initialiser automatiquement les tableaux de
 * finales d'une catégorie (ind. ou équipe) — l'étape "Initialiser les duels" de
 * Final/Individual/AbsIndividual.php / Final/Team/AbsTeam.php, à faire une fois les
 * qualifications terminées. Réutilise la même lecture de classement (Obj_RankFactory 'Abs'/
 * 'AbsTeam') et la même logique de répartition que ces écrans, mais résout elle-même les
 * égalités simples par tirage au sort (équivalent du bouton "Tirage au sort automatique" /
 * assignAutoCT() de ces pages, même algorithme de Fisher-Yates). Les catégories qui ont un vrai
 * tir de barrage en attente (flèches à saisir manuellement, so!=0) ne sont PAS auto-résolues :
 * on les signale en "skipped" pour que l'utilisateur les traite lui-même sur l'écran standard.
 * Retourne ['R' => [event => [id => rang]], 'bSO' => [event => [id => rang]], 'ready' => [...],
 * 'skipped' => [['event'=>, 'reason'=>], ...]].
 */
function FP_BuildFinalInitRequest($team, $tourId) {
    $team   = intval($team) ? 1 : 0;
    $tourId = intval($tourId);

    $result = array('R' => array(), 'bSO' => array(), 'ready' => array(), 'skipped' => array());

    $events = array();
    $rs = safe_r_sql("SELECT EvCode FROM Events
        WHERE EvTournament={$tourId} AND EvTeamEvent={$team} AND EvFinalFirstPhase!=0 AND EvShootOff=0 AND EvElimType!=5 AND EvCodeParent=''");
    while ($r = safe_fetch($rs)) $events[] = $r->EvCode;
    if (!count($events)) return $result;

    $rank = Obj_RankFactory::create($team ? 'AbsTeam' : 'Abs', $team
        ? array('events' => $events, 'tournament' => $tourId, 'components' => false)
        : array('events' => $events, 'tournament' => $tourId, 'dist' => 0));
    $rank->read();
    $data = $rank->getData();

    foreach ($data['sections'] as $evCode => $section) {
        $firstQualified = intval($section['meta']['firstQualified']);
        $qualifiedNo    = intval($section['meta']['qualifiedNo']);

        $R          = array();
        $bSO        = array();
        $tieGroups  = array();
        $needsManual = false;

        foreach ($section['items'] as $item) {
            $rankBeforeSO = intval($item['rankBeforeSO']);
            $ct           = intval($item['ct']);
            if ($rankBeforeSO == 0) continue;
            if (($rankBeforeSO + $ct) < $firstQualified) continue;
            if (intval($item['rank']) > ($qualifiedNo + $firstQualified - 1) && intval($item['so']) == 0) continue;

            $key = $team ? ($item['id'] . '_' . $item['subteam']) : $item['id'];

            if (intval($item['irm']) >= 10) {
                $bSO[$key] = $rankBeforeSO;
                continue;
            }

            $endRank = $rankBeforeSO + $ct - 1;
            if ($rankBeforeSO == $endRank) {
                $R[$key] = $rankBeforeSO;
            } elseif (intval($item['so']) != 0) {
                // vrai tir de barrage en attente (flèches à saisir) : on ne l'invente pas
                $needsManual = true;
            } else {
                $tieGroups[$rankBeforeSO . '|' . $ct][] = $key;
            }
        }

        if ($needsManual) {
            $result['skipped'][] = array(
                'event'  => $evCode,
                'reason' => 'Tir de barrage en attente (flèches à saisir manuellement sur l\'écran standard).',
            );
            continue;
        }

        foreach ($tieGroups as $rangeKey => $keys) {
            list($rankBeforeSO, $ct) = explode('|', $rangeKey);
            $positions = range(intval($rankBeforeSO), intval($rankBeforeSO) + intval($ct) - 1);
            shuffle($positions);
            foreach ($keys as $i => $key) {
                $R[$key] = $positions[$i];
            }
        }

        if (!count($R) && !count($bSO)) continue;

        $result['R'][$evCode] = $R;
        if (count($bSO)) $result['bSO'][$evCode] = $bSO;
        $result['ready'][] = $evCode;
    }

    return $result;
}

/**
 * Réinitialise tout le tournoi (qualifications + finales ind. et équipe) pour pouvoir
 * relancer la simulation depuis zéro.
 */
function FP_ResetTournament($tourId) {
    $tourId = intval($tourId);

    $res = FP_ResetQualifications($tourId);
    if (!empty($res['error'])) return $res;

    // round robin (ses classements dépendent des qualifs, donc après leur remise à zéro)
    if (function_exists('FP_RR_Reset')) {
        $res = FP_RR_Reset($tourId);
        if (!empty($res['error'])) return $res;
    }

    $res = FP_ResetAllFinals($tourId);
    if (!empty($res['error'])) return $res;

    return array('ok' => true);
}

/**
 * Lettres de score valides (hors marques de "doute" du blason 18) pour une cible,
 * sans la lettre de manqué ('A'), pour tirer au sort une flèche réaliste.
 */
function FP_GetScoringLetters($targetId) {
    if (!$targetId) return array();

    $letters = array_values(array_filter(
        GetGoodLettersFromTgtId($targetId),
        function ($l) { return preg_match('/^[A-Z0-9]$/', $l) === 1; }
    ));

    $scoring = array_values(array_diff($letters, array('A')));

    return count($scoring) ? $scoring : $letters;
}

// ═══════════════════════════════════════════════════════════════════════════
// FINALES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Un "pair" d'athlètes (les 2 côtés d'un même match) n'a vraiment "rien de tiré" que si LES DEUX
 * côtés sont à 0. Si un seul côté est à 0, c'est un bye (adversaire absent, effectif inférieur au
 * nombre de places du tableau) : le match est valide et prêt à être traité (move2NextPhase() gère
 * le forfait automatiquement), pas "en attente de tirage".
 */
function FP_PairIsUndrawn($athletes) {
    foreach ($athletes as $a) {
        if (intval($a) !== 0) return false;
    }
    return true;
}

/**
 * true si AUCUN emplacement de la catégorie (toutes phases confondues) n'a d'athlète/équipe
 * assigné·e : le tableau n'a jamais été tiré du tout. Un tableau surdimensionné par rapport au
 * nombre de qualifiés laisse forcément des paires totalement vides (ni bye, ni match réel) même
 * une fois le tirage fait ; ces paires-là ne doivent pas être confondues avec "pas encore tiré".
 */
function FP_EventNeverDrawn($byPhase) {
    foreach ($byPhase as $pairs) {
        foreach ($pairs as $athletes) {
            if (!FP_PairIsUndrawn($athletes)) return false;
        }
    }
    return true;
}

/**
 * Statut de chaque catégorie (ind. et équipe) ayant des finales : phase en cours
 * et son statut (waiting = tirage/avancement pas encore fait, ongoing = des matchs
 * à décider, done = terminé).
 */
function FP_GetFinalEventsStatus($tourId) {
    $tourId = intval($tourId);
    $out = array();

    $tables = array(
        0 => array('Finals', 'Fin', 'FinAthlete'),
        1 => array('TeamFinals', 'Tf', 'TfTeam'),
    );

    foreach ($tables as $team => $cfg) {
        list($table, $px, $athleteCol) = $cfg;

        $sql = "SELECT DISTINCT {$px}Event AS EvCode, EvEventName, EvFinalFirstPhase, EvProgr, (EvElimType=5) AS IsRR
                FROM {$table}
                INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
                WHERE {$px}Tournament={$tourId} AND EvFinalFirstPhase!=0";
        $rs = safe_r_sql($sql);

        $events = array();
        while ($r = safe_fetch($rs)) {
            $events[$r->EvCode] = array('name' => $r->EvEventName, 'firstPhase' => intval($r->EvFinalFirstPhase), 'rr' => intval($r->IsRR) > 0, 'progr' => intval($r->EvProgr));
        }

        foreach ($events as $ev => $data) {
            // un match est "terminé" dès qu'un des deux côtés a un vainqueur désigné (ou forfait/bye) ;
            // on réutilise IsMatchFinished() plutôt que de comparer WinLose/Tie nous-mêmes, car le côté
            // perdant garde WinLose=0/Tie=0, valeurs identiques à celles d'un match pas encore décidé.
            $rsM = safe_r_sql("SELECT GrPhase, {$px}MatchNo AS MatchNo, {$athleteCol} AS Athlete
                FROM {$table}
                INNER JOIN Grids ON GrMatchNo={$px}MatchNo
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . StrSafe_DB($ev) . "
                ORDER BY GrPhase DESC, {$px}MatchNo");
            $byPhase = array();
            while ($m = safe_fetch($rsM)) {
                $pairNo = intval($m->MatchNo / 2) * 2;
                $byPhase[intval($m->GrPhase)][$pairNo][] = intval($m->Athlete);
            }

            $currentPhase = null;
            $status       = 'done';

            if (FP_EventNeverDrawn($byPhase)) {
                $currentPhase = $data['firstPhase'];
                $status       = 'waiting';
            } else {
                // le tableau a été tiré (au moins un emplacement rempli quelque part) : on cherche
                // la première phase qui a encore un match réel ou un bye pas encore résolu, en
                // ignorant les paires totalement vides (hors gabarit, ni bye ni match possible).
                foreach ($byPhase as $phase => $pairs) {
                    $hasUndecided = false;
                    foreach ($pairs as $pairNo => $athletes) {
                        if (FP_PairIsUndrawn($athletes)) continue;
                        if (!IsMatchFinished($pairNo, $ev, $team, $tourId)) { $hasUndecided = true; break; }
                    }
                    if ($hasUndecided) { $currentPhase = $phase; $status = 'ongoing'; break; }
                }
            }

            $out[] = array(
                'event'     => $ev,
                'name'      => $data['name'],
                'team'      => $team,
                'phase'     => $currentPhase,
                'phaseName' => $currentPhase !== null ? get_text(namePhase($data['firstPhase'], $currentPhase) . '_Phase') : null,
                'status'    => $status,
                // épreuve à poules (round robin) : son tableau est alimenté par la résolution du
                // round robin, pas par "Initialiser les phases" ; "waiting" = attend la fin des poules.
                'rr'        => $data['rr'],
                'progr'     => $data['progr'],
            );
        }

        // épreuves à poules SANS tableau (play-down, poules seules) : même liste que l'écran standard
        // d'iAnseo ("Vérifier les barrages"), statut repris du round robin
        $rrStatus = array();
        if (function_exists('FP_RR_GetStatus')) foreach (FP_RR_GetStatus($tourId) as $s) $rrStatus[$s['event'] . '|' . $s['team']] = $s['status'];
        $rs2 = safe_r_sql("SELECT EvCode, EvEventName, EvProgr FROM Events
            WHERE EvTournament={$tourId} AND EvTeamEvent={$team} AND EvElimType=5 AND EvFinalFirstPhase=0");
        while ($r = safe_fetch($rs2)) {
            $out[] = array('event' => $r->EvCode, 'name' => $r->EvEventName, 'team' => $team, 'phase' => null,
                'phaseName' => null, 'status' => isset($rrStatus[$r->EvCode . '|' . $team]) ? $rrStatus[$r->EvCode . '|' . $team] : 'waiting',
                'rr' => true, 'rrOnly' => true, 'progr' => intval($r->EvProgr));
        }
    }

    usort($out, function ($x, $y) { return ($x['team'] <=> $y['team']) ?: ($x['progr'] <=> $y['progr']); });
    return $out;
}

/**
 * Remplit avec des scores décisifs (pas d'égalité) tous les matchs "en cours" de la
 * phase courante d'une catégorie, puis fait avancer les vainqueurs au tour suivant.
 */
function FP_FillFinalRound($event, $team, $tourId) {
    $eventSql = StrSafe_DB($event);
    $team     = intval($team) ? 1 : 0;
    $tourId   = intval($tourId);

    checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadWrite);
    if (IsBlocked($team ? BIT_BLOCK_TEAM : BIT_BLOCK_IND)) {
        return array('error' => 'Les finales sont verrouillées pour ce tournoi.');
    }

    $table      = $team ? 'TeamFinals' : 'Finals';
    $px         = $team ? 'Tf' : 'Fin';
    $athleteCol = $team ? 'TfTeam' : 'FinAthlete';

    $rsPhase = safe_r_sql("SELECT GrPhase, {$px}MatchNo AS MatchNo, {$athleteCol} AS Athlete
        FROM {$table}
        INNER JOIN Grids ON GrMatchNo={$px}MatchNo
        WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . "
        ORDER BY GrPhase DESC, {$px}MatchNo");

    $byPhase = array();
    while ($r = safe_fetch($rsPhase)) {
        $pairNo = intval($r->MatchNo / 2) * 2;
        $byPhase[intval($r->GrPhase)][$pairNo][] = intval($r->Athlete);
    }

    if (FP_EventNeverDrawn($byPhase)) {
        return array('status' => 'waiting', 'filled' => 0);
    }

    // le tableau a été tiré : on cherche la première phase qui a encore un match réel ou un bye
    // pas encore résolu, en ignorant les paires totalement vides (hors gabarit). On réutilise
    // IsMatchFinished() plutôt que de comparer WinLose/Tie nous-mêmes, car le côté perdant garde
    // WinLose=0/Tie=0, valeurs identiques à celles d'un match pas encore décidé.
    $currentPhase = null;
    foreach ($byPhase as $phase => $pairs) {
        $hasUndecided = false;
        foreach ($pairs as $pairNo => $athletes) {
            if (FP_PairIsUndrawn($athletes)) continue;
            if (!IsMatchFinished($pairNo, $event, $team, $tourId)) { $hasUndecided = true; break; }
        }
        if ($hasUndecided) { $currentPhase = $phase; break; }
    }

    if ($currentPhase === null) {
        return array('status' => 'done', 'filled' => 0);
    }

    $obj       = getEventArrowsParams($event, $currentPhase, $team, $tourId);
    $maxArrows = intval($obj->ends) * intval($obj->arrows);
    if ($maxArrows <= 0) {
        return array('error' => 'Format de match introuvable pour cette phase.');
    }

    $rsEv    = safe_r_sql("SELECT EvFinalTargetType FROM Events WHERE EvCode=" . $eventSql . " AND EvTeamEvent={$team} AND EvTournament={$tourId}");
    $evRow   = safe_fetch($rsEv);
    $letters = FP_GetScoringLetters(intval($evRow->EvFinalTargetType ?? 0));
    if (!count($letters)) $letters = array('9');

    $filled = 0;
    foreach ($byPhase[$currentPhase] as $pairNo => $athletes) {
        if (FP_PairIsUndrawn($athletes)) continue;
        if (IsMatchFinished($pairNo, $event, $team, $tourId)) continue;

        if (in_array(0, $athletes, true)) {
            // bye (un seul côté présent) : move2NextPhase()/move2NextPhaseTeam() ne résout les
            // forfaits automatiquement qu'à la toute première phase du tableau (sa condition
            // interne "FollowBye" l'exige) — un bye apparaissant plus loin (ex. un·e demi-
            // finaliste absent·e qui laisse une case vide en petite finale) resterait sinon
            // bloqué indéfiniment. On applique nous-mêmes la même convention que le cœur
            // (Tie=2/WinLose=1 côté présent, Tie=0/WinLose=0 côté vide).
            $presentSide = ($athletes[0] !== 0) ? $pairNo : $pairNo + 1;
            $absentSide  = ($presentSide == $pairNo) ? $pairNo + 1 : $pairNo;
            $now = StrSafe_DB(date('Y-m-d H:i:s'));
            safe_w_sql("UPDATE {$table} SET {$px}Tie=0, {$px}WinLose=0, {$px}DateTime={$now}
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND {$px}MatchNo={$absentSide}");
            safe_w_sql("UPDATE {$table} SET {$px}Tie=2, {$px}WinLose=1, {$px}DateTime={$now}
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND {$px}MatchNo={$presentSide}");
            $filled++;
            continue;
        }

        $m1 = $pairNo;
        $m2 = $pairNo + 1;
        $changes = false;

        if (intval($obj->EvMatchMode) == 1) {
            // mode "set" : simulation volée par volée (voir FP_GenerateSetMatchArrows), avec
            // tir de barrage si égalité réglementaire.
            list($arrow1, $arrow2, $tb1, $tb2) = FP_GenerateSetMatchArrows($letters, $obj);
            UpdateArrowString($m1, $event, $team, $arrow1, 1, $maxArrows, $tourId, 0, $changes);
            UpdateArrowString($m2, $event, $team, $arrow2, 1, $maxArrows, $tourId, 0, $changes);
            if ($tb1 !== null) {
                $so = max(1, intval($obj->so));
                UpdateArrowString($m1, $event, $team, $tb1, $maxArrows + 1, $maxArrows + $so, $tourId, 0, $changes);
                UpdateArrowString($m2, $event, $team, $tb2, $maxArrows + 1, $maxArrows + $so, $tourId, 0, $changes);
            }
        } else {
            list($arrow1, $arrow2) = FP_GenerateDecisiveArrows($letters, $obj, $maxArrows);
            UpdateArrowString($m1, $event, $team, $arrow1, 1, $maxArrows, $tourId, 0, $changes);
            UpdateArrowString($m2, $event, $team, $arrow2, 1, $maxArrows, $tourId, 0, $changes);
        }
        $filled++;
    }

    if ($team) {
        move2NextPhaseTeam($currentPhase, $event, null, $tourId);
    } else {
        move2NextPhase($currentPhase, $event, null, $tourId);
    }

    return array('status' => 'ongoing', 'filled' => $filled, 'phase' => $currentPhase, 'phaseName' => get_text($currentPhase . '_Phase'));
}

/**
 * Simule un match en mode "set" (EvMatchMode=1) volée par volée : chaque volée tire au sort
 * un vainqueur (2 points de set), une égalité (1 point chacun), ou l'autre vainqueur, et la
 * simulation s'arrête dès qu'un camp atteint $obj->winAt (volées restantes non tirées, comme
 * dans un vrai match). Comme chaque volée distribue exactement 2 points, ne pas atteindre
 * winAt au bout de $obj->ends volées signifie forcément une égalité N-N (ex. 5-5 pour winAt=6
 * sur 5 volées) : on génère alors un tir de barrage décisif (flèche(s) différentes de chaque
 * côté, jamais à égalité) plutôt que de laisser le match non départagé.
 * Retourne [arrowString1, arrowString2, tieBreak1 ou null, tieBreak2 ou null].
 */
function FP_GenerateSetMatchArrows($letters, $obj) {
    global $LetterPoint;

    $sorted = $letters;
    usort($sorted, function ($a, $b) use ($LetterPoint) {
        return $LetterPoint[$b]['N'] <=> $LetterPoint[$a]['N'];
    });
    $n = count($sorted);
    $high = $sorted[0];
    $low  = $sorted[$n - 1];
    $mid  = $sorted[intdiv($n, 2)];
    if ($high === $low) {
        // une seule valeur de score possible : on force le manqué côté perdant
        $low = 'A';
        $mid = $high;
    }

    $ends         = max(1, intval($obj->ends));
    $arrowsPerEnd = max(1, intval($obj->arrows));
    $winAt        = intval($obj->winAt) ?: 6;
    $so           = max(1, intval($obj->so));

    $arrow1 = '';
    $arrow2 = '';
    $pts1   = 0;
    $pts2   = 0;
    for ($e = 0; $e < $ends; $e++) {
        if ($pts1 >= $winAt || $pts2 >= $winAt) break;

        $roll = mt_rand(1, 100);
        if ($roll <= 45) {
            $arrow1 .= str_repeat($high, $arrowsPerEnd);
            $arrow2 .= str_repeat($low, $arrowsPerEnd);
            $pts1 += 2;
        } elseif ($roll <= 90) {
            $arrow1 .= str_repeat($low, $arrowsPerEnd);
            $arrow2 .= str_repeat($high, $arrowsPerEnd);
            $pts2 += 2;
        } else {
            $arrow1 .= str_repeat($mid, $arrowsPerEnd);
            $arrow2 .= str_repeat($mid, $arrowsPerEnd);
            $pts1++;
            $pts2++;
        }
    }

    $tb1 = null;
    $tb2 = null;
    if ($pts1 < $winAt && $pts2 < $winAt) {
        // égalité réglementaire (forcément pts1==pts2==$ends) : tir de barrage
        if (mt_rand(0, 1)) {
            $tb1 = str_repeat($high, $so);
            $tb2 = str_repeat($low, $so);
        } else {
            $tb1 = str_repeat($low, $so);
            $tb2 = str_repeat($high, $so);
        }
    }

    return array($arrow1, $arrow2, $tb1, $tb2);
}

/**
 * Construit deux ArrowString complets garantissant un résultat décisif (pas d'égalité), pour
 * le mode score cumulé (EvMatchMode=0) : tirage dans la moitié haute/basse des valeurs, avec
 * garde-fou qui retombe sur un écart max/min si jamais le tirage aléatoire ne départage pas
 * les scores. Le mode "set" est géré séparément par FP_GenerateSetMatchArrows().
 */
function FP_GenerateDecisiveArrows($letters, $obj, $maxArrows) {
    global $LetterPoint;

    $sorted = $letters;
    usort($sorted, function ($a, $b) use ($LetterPoint) {
        return $LetterPoint[$b]['N'] <=> $LetterPoint[$a]['N'];
    });
    $n = count($sorted);
    $high = $sorted[0];
    $low  = $sorted[$n - 1];
    if ($high === $low) {
        // une seule valeur de score possible : on force le manqué côté perdant
        $low = 'A';
    }

    $topPool    = array_slice($sorted, 0, max(1, intdiv($n, 2)));
    $bottomPool = array_slice($sorted, intdiv($n, 2));
    if (!count($bottomPool)) $bottomPool = array($low);

    $build = function ($pool) use ($maxArrows) {
        $s = '';
        for ($i = 0; $i < $maxArrows; $i++) $s .= $pool[array_rand($pool)];
        return $s;
    };

    $arrow1 = $build($topPool);
    $arrow2 = $build($bottomPool);

    if (ValutaArrowString($arrow1) <= ValutaArrowString($arrow2)) {
        $arrow1 = str_repeat($high, $maxArrows);
        $arrow2 = str_repeat($low, $maxArrows);
    }

    return array($arrow1, $arrow2);
}

// ═══════════════════════════════════════════════════════════════════════════
// OUTILS — BLASON "VEGAS FR" (tri-spot 6-10 avec le visuel triangulaire du Vegas, pour les
// clubs qui notent leur Vegas sur un blason réduit plutôt qu'en 1-10+X) ; indépendant du
// tournoi courant, c'est un ajout au catalogue global des types de blason d'iAnseo.
// ═══════════════════════════════════════════════════════════════════════════

define('FP_VFR_TARID', 200);   // identifiant hors de la plage utilisée par iAnseo (1-33)
define('FP_VFR_DESCR', 'TrgVegasFR');
define('FP_VFR_REF_SCORING', 2);    // TrgIndSmall : valeurs/couleurs/tailles d'anneaux à reprendre
define('FP_VFR_REF_IMAGE', 16);     // TrgProAMIndVegasSmall : visuel (triangle) à reprendre
define('FP_VFR_ORDER', 16);         // classé juste à côté du Vegas dans les listes de blasons
define('FP_VFR_LABELS', array('fr' => 'Vegas FR (6-10)', 'en' => 'Vegas FR (6-10)'));

function FP_VegasFRTargetImagePath($tarId, $ext) {
    global $CFG;
    return $CFG->DOCUMENT_PATH . 'Common/Images/Targets/' . intval($tarId) . '.' . $ext;
}

function FP_VegasFRLangFile($lang) {
    global $CFG;
    return $CFG->LANGUAGE_PATH . $lang . '/Common.php';
}

/** Détail de l'installation : une entrée bool par élément attendu (ligne en base, images,
 *  traductions), plus un résumé global/partiel pour l'affichage du bouton. */
function FP_VegasFRStatus() {
    $details = array();

    $rs = safe_r_sql("SELECT TarDescr FROM Targets WHERE TarId=" . FP_VFR_TARID);
    $r  = safe_fetch($rs);
    $details['target'] = ($r && $r->TarDescr === FP_VFR_DESCR);

    $details['image_svg']  = is_file(FP_VegasFRTargetImagePath(FP_VFR_TARID, 'svg'));
    $details['image_svgz'] = is_file(FP_VegasFRTargetImagePath(FP_VFR_TARID, 'svgz'));

    foreach (FP_VFR_LABELS as $lang => $label) {
        $file = FP_VegasFRLangFile($lang);
        $details['lang_' . $lang] = is_file($file)
            && strpos(file_get_contents($file), "\$lang['" . FP_VFR_DESCR . "']") !== false;
    }

    return array(
        'installed' => !in_array(false, $details, true),
        'partial'   => in_array(true, $details, true) && in_array(false, $details, true),
        'details'   => $details,
    );
}

/**
 * Crée ou répare le blason Vegas FR (ligne Targets, images, traductions fr/en) ; idempotent,
 * ne touche pas à ce qui est déjà en place. Retourne les messages produits et le nouveau statut.
 */
function FP_InstallVegasFRTarget() {
    checkFullACL(AclRoot, '', AclReadWrite);
    $messages = array();

    // 1. Ligne Targets : copie du tri-spot 6-10 de référence (valeurs/couleurs/tailles
    //    d'anneaux) ; seuls l'identifiant, le nom interne et l'ordre d'affichage changent.
    $rs  = safe_r_sql("SELECT * FROM Targets WHERE TarId=" . FP_VFR_REF_SCORING);
    $ref = safe_fetch_assoc($rs);
    if (!$ref) {
        return array('error' => 'Blason de référence (TarId ' . FP_VFR_REF_SCORING . ') introuvable.');
    }
    $ref['TarId']    = FP_VFR_TARID;
    $ref['TarDescr'] = FP_VFR_DESCR;
    $ref['TarArray'] = FP_VFR_DESCR;
    $ref['TarOrder'] = FP_VFR_ORDER;

    $cols = array();
    $vals = array();
    foreach ($ref as $col => $val) {
        $cols[] = '`' . str_replace('`', '', $col) . '`';
        $vals[] = StrSafe_DB($val);
    }
    safe_w_sql('REPLACE INTO Targets (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')');
    $messages[] = 'Blason ' . FP_VFR_DESCR . ' enregistré en base (TarId ' . FP_VFR_TARID . ').';

    // 2. Images : copie des fichiers du Vegas existant tel quel (même tracé triangulaire) ;
    //    la numérotation des anneaux, elle, vient d'être changée par l'étape 1 ci-dessus.
    foreach (array('svg', 'svgz') as $ext) {
        $src = FP_VegasFRTargetImagePath(FP_VFR_REF_IMAGE, $ext);
        $dst = FP_VegasFRTargetImagePath(FP_VFR_TARID, $ext);
        if (is_file($src) && @copy($src, $dst)) {
            $messages[] = 'Image .' . $ext . ' copiée depuis le Vegas (TarId ' . FP_VFR_REF_IMAGE . ').';
        } elseif ($ext === 'svgz' && is_file($svg = FP_VegasFRTargetImagePath(FP_VFR_TARID, 'svg'))) {
            $ok = @file_put_contents($dst, gzencode(file_get_contents($svg), 9));
            $messages[] = ($ok !== false) ? 'Image .svgz générée depuis le .svg.' : "ERREUR : impossible de générer l'image .svgz.";
        } else {
            $messages[] = "ERREUR : impossible de créer l'image .$ext (droits d'écriture ?).";
        }
    }

    // 3. Traductions du nom affiché, fr/en uniquement : les autres langues retombent sur la
    //    clé brute via get_text(), comme pour tout libellé non traduit.
    foreach (FP_VFR_LABELS as $lang => $label) {
        $file = FP_VegasFRLangFile($lang);
        if (!is_file($file)) {
            $messages[] = "Fichier de langue $lang absent, ignoré.";
            continue;
        }
        $content = file_get_contents($file);
        if (strpos($content, "\$lang['" . FP_VFR_DESCR . "']") !== false) {
            $messages[] = "Traduction $lang déjà présente.";
            continue;
        }
        $line = "\$lang['" . FP_VFR_DESCR . "']='" . str_replace("'", "\\'", $label) . "';\n";
        $pos  = strrpos($content, '?>');
        $new  = ($pos !== false && trim(substr($content, $pos + 2)) === '')
            ? substr($content, 0, $pos) . $line . substr($content, $pos)
            : rtrim($content) . "\n" . $line;
        if (@file_put_contents($file, $new, LOCK_EX) !== false) {
            $messages[] = "Traduction $lang ajoutée : « $label ».";
        } else {
            $messages[] = "ERREUR : impossible d'écrire le fichier de langue $lang (droits d'écriture ?).";
        }
    }

    return array('messages' => $messages) + FP_VegasFRStatus();
}
