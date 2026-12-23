<?php
/**
 * CustClass — gestion simplifiée des blasons (table TargetFaces).
 *
 * Une "case" est une catégorie du concours, notée "ARME|CLASSE" ; son code (ARMECLASSE)
 * est ce que les filtres TfClasses (LIKE) et TfRegExp (REGEXP) comparent.
 */

require_once('Common/Fun_FormatText.inc.php');
require_once('Partecipants/Fun_Targets.php');

// types de blason pour lesquels le diamètre n'est pas obligatoire (cf. Tournament/ManTargets-Action.php)
define('CC_NULL_DIAMETER', array(6, 8, 11, 12, 18, 22, 23));

function CC_Tournament($tourId) {
    $q = safe_r_sql("select ToNumDist, ToCategory&8 as Is3D from Tournament where ToId=" . intval($tourId));
    return safe_fetch($q);
}

/** Divisions, classes et cases autorisées (athlètes uniquement), dans l'ordre iAnseo */
function CC_Categories($tourId) {
    $tourId = intval($tourId);
    $divisions = array();
    $classes = array();
    $cells = array();
    $q = safe_r_sql("select DivId, DivDescription, ClId, ClDescription
        from Divisions
        inner join Classes on ClTournament=DivTournament and ClAthlete=DivAthlete
            and (ClDivisionsAllowed='' or find_in_set(DivId, ClDivisionsAllowed))
        where DivTournament=$tourId and DivAthlete=1
        order by DivViewOrder, ClViewOrder");
    while ($r = safe_fetch($q)) {
        $div = trim($r->DivId);
        $cl = trim($r->ClId);
        $divisions[$div] = $r->DivDescription;
        $cells[$div . '|' . $cl] = $div . $cl;
    }
    $q = safe_r_sql("select ClId, ClDescription from Classes where ClTournament=$tourId and ClAthlete=1 order by ClViewOrder");
    while ($r = safe_fetch($q)) {
        $classes[trim($r->ClId)] = $r->ClDescription;
    }
    return array('divisions' => $divisions, 'classes' => $classes, 'cells' => $cells);
}

/**
 * Cases touchées par un filtre, évaluées par MySQL comme le fait iAnseo.
 * Retourne null si la regex est refusée par MySQL.
 */
function CC_Match($tourId, $regexp, $like = '') {
    $tourId = intval($tourId);
    if ($regexp === '' && $like === '') return array();
    $test = $regexp !== ''
        ? "concat(trim(DivId),trim(ClId)) REGEXP " . StrSafe_DB($regexp)
        : "concat(trim(DivId),trim(ClId)) LIKE " . StrSafe_DB($like);
    $q = safe_r_sql("select trim(DivId) Dv, trim(ClId) Cl
        from Divisions
        inner join Classes on ClTournament=DivTournament and ClAthlete=DivAthlete
            and (ClDivisionsAllowed='' or find_in_set(DivId, ClDivisionsAllowed))
        where DivTournament=$tourId and DivAthlete=1 and $test
        order by DivViewOrder, ClViewOrder", false, true);
    if (!$q) return null;
    $ret = array();
    while ($r = safe_fetch($q)) {
        $ret[] = $r->Dv . '|' . $r->Cl;
    }
    return $ret;
}

/** Regex compacte reconnaissant exactement les chaînes données (arbre de préfixes) */
function CC_Compact(array $words) {
    $tree = array();
    foreach ($words as $word) {
        $node = &$tree;
        foreach (str_split($word) as $char) {
            if (!isset($node['c'][$char])) $node['c'][$char] = array();
            $node = &$node['c'][$char];
        }
        $node['end'] = true;
        unset($node);
    }
    return CC_CompactNode($tree);
}

function CC_CompactNode(array $node) {
    if (empty($node['c'])) return '';
    // les lettres suivies de la même fin sont regroupées : S1H,S1F,S2H,S2F => S[12][HF]
    $bySuffix = array();
    foreach ($node['c'] as $char => $child) {
        $bySuffix[CC_CompactNode($child)][] = preg_quote((string)$char);
    }
    $alts = array();
    foreach ($bySuffix as $suffix => $chars) {
        $alts[] = (count($chars) > 1 ? '[' . implode('', $chars) . ']' : $chars[0]) . $suffix;
    }
    $end = !empty($node['end']);
    if (count($alts) == 1 && !$end) return $alts[0];
    return '(' . implode('|', $alts) . ')' . ($end ? '?' : '');
}

/** Construit la regex correspondant aux cases cochées */
function CC_BuildRegExp(array $selected, array $categories) {
    $allowed = array();
    foreach ($categories['cells'] as $key => $code) {
        list($div, $cl) = explode('|', $key);
        $allowed[$div][] = $cl;
    }
    $picked = array();
    foreach ($selected as $key) {
        if (!isset($categories['cells'][$key])) continue;
        list($div, $cl) = explode('|', $key);
        $picked[$div][$cl] = true;
    }

    // les armes ayant les mêmes catégories cochées sont regroupées
    $groups = array();
    foreach ($allowed as $div => $all) {
        if (empty($picked[$div])) continue;
        $whole = count($picked[$div]) == count($all);
        // "arme entière" seulement si aucun autre code d'arme ne commence pareil
        foreach (array_keys($allowed) as $other) {
            if ((string)$other !== (string)$div && strpos((string)$other, (string)$div) === 0) $whole = false;
        }
        $suffix = $whole ? '' : CC_Compact(array_map('strval', array_keys($picked[$div]))) . '$';
        $groups[$suffix][] = (string)$div;
    }

    $parts = array();
    foreach ($groups as $suffix => $divs) {
        $parts[] = '^' . CC_Compact($divs) . $suffix;
    }
    return implode('|', $parts);
}

/** Blasons du concours avec les cases réellement touchées */
function CC_Faces($tourId, $numDist) {
    $tourId = intval($tourId);
    $count = array();
    $q = safe_r_sql("select EnTargetFace, count(*) as N from Entries where EnTournament=$tourId and EnAthlete=1 group by EnTargetFace");
    while ($r = safe_fetch($q)) {
        $count[$r->EnTargetFace] = intval($r->N);
    }

    $faces = array();
    $q = safe_r_sql("select * from TargetFaces where TfTournament=$tourId order by TfId");
    while ($r = safe_fetch($q)) {
        $dist = array();
        for ($i = 1; $i <= $numDist; $i++) {
            $dist[] = array('type' => intval($r->{'TfT' . $i}), 'diam' => intval($r->{'TfW' . $i}));
        }
        $cells = CC_Match($tourId, $r->TfRegExp, $r->TfClasses);
        $faces[] = array(
            'id' => intval($r->TfId),
            'name' => get_text($r->TfName, 'Tournament', '', true),
            'classes' => $r->TfClasses,
            'regexp' => $r->TfRegExp,
            'isDefault' => $r->TfDefault == '1',
            'dist' => $dist,
            'cells' => $cells === null ? array() : $cells,
            'archers' => isset($count[$r->TfId]) ? $count[$r->TfId] : 0,
        );
    }
    return $faces;
}

/** Catégories sans blason par défaut, ou avec plusieurs */
function CC_Check($tourId, array $categories, array $faces) {
    $defaults = array();
    foreach ($faces as $face) {
        if (!$face['isDefault']) continue;
        foreach ($face['cells'] as $key) $defaults[$key][] = $face['id'];
    }
    // ordre de priorité utilisé par iAnseo : le premier de la liste est le blason retenu
    $priority = getTargets(true);
    $names = array();
    foreach ($faces as $face) $names[$face['id']] = $face['name'];

    $missing = array();
    $double = array();
    foreach ($categories['cells'] as $key => $code) {
        if (empty($defaults[$key])) {
            $missing[] = $code;
        } elseif (count($defaults[$key]) > 1) {
            list($div, $cl) = explode('|', $key);
            $kept = empty($priority[$div][$cl]) ? 0 : key($priority[$div][$cl]);
            $double[] = array(
                'category' => $code,
                'faces' => array_map(function ($id) use ($names) { return $names[$id]; }, $defaults[$key]),
                'kept' => isset($names[$kept]) ? $names[$kept] : '',
            );
        }
    }
    return array('missing' => $missing, 'double' => $double);
}

function CC_State($tourId) {
    $tour = CC_Tournament($tourId);
    $numDist = intval($tour->ToNumDist);
    $categories = CC_Categories($tourId);
    $faces = CC_Faces($tourId, $numDist);

    $targets = array();
    $q = safe_r_sql("select TarId, TarDescr from Targets order by TarOrder, TarId");
    while ($r = safe_fetch($q)) {
        $targets[] = array('id' => intval($r->TarId), 'name' => get_text($r->TarDescr));
    }

    // cases dont ce blason est celui retenu par défaut
    $priority = getTargets(true);
    foreach ($faces as &$face) {
        $face['defaultCells'] = array();
        if (!$face['isDefault']) continue;
        foreach ($face['cells'] as $key) {
            list($div, $cl) = explode('|', $key);
            if (!empty($priority[$div][$cl]) && key($priority[$div][$cl]) == $face['id']) {
                $face['defaultCells'][] = $key;
            }
        }
    }
    unset($face);

    $divisions = array();
    foreach ($categories['divisions'] as $id => $name) $divisions[] = array('id' => (string)$id, 'name' => $name);
    $classes = array();
    foreach ($categories['classes'] as $id => $name) $classes[] = array('id' => (string)$id, 'name' => $name);

    return array(
        'numDist' => $numDist,
        'is3D' => (bool)$tour->Is3D,
        'nullDiameter' => CC_NULL_DIAMETER,
        'targets' => $targets,
        'divisions' => $divisions,
        'classes' => $classes,
        'cells' => array_keys($categories['cells']),
        'faces' => $faces,
        'check' => CC_Check($tourId, $categories, $faces),
    );
}

/**
 * Crée (id=0) ou modifie un blason. Le filtre n'est réécrit que si $regexp n'est pas null.
 * Retourne un message d'erreur, ou '' si tout va bien.
 */
function CC_Save($tourId, $id, $name, $isDefault, array $dist, $regexp) {
    $tourId = intval($tourId);
    $id = intval($id);
    $name = trim($name);
    $tour = CC_Tournament($tourId);

    $old = null;
    if ($id) {
        $q = safe_r_sql("select * from TargetFaces where TfTournament=$tourId and TfId=$id");
        if (!($old = safe_fetch($q))) return "Ce blason n'existe plus.";
    } elseif ($regexp === null) {
        return 'Cochez au moins une catégorie.';
    }

    if ($name === '') return 'Le nom est obligatoire.';
    // nom traduit non modifié : on conserve la clé d'origine
    if ($old && $name === get_text($old->TfName, 'Tournament', '', true)) $name = $old->TfName;
    if (mb_strlen($name) > 50) return 'Nom trop long (50 caractères maximum).';
    $q = safe_r_sql("select TfId from TargetFaces where TfTournament=$tourId and TfId!=$id and TfName=" . StrSafe_DB($name));
    if (safe_num_rows($q)) return 'Un autre blason porte déjà ce nom.';

    $set = array('TfName=' . StrSafe_DB($name), 'TfDefault=' . StrSafe_DB($isDefault ? '1' : ''));

    for ($i = 1; $i <= intval($tour->ToNumDist); $i++) {
        $type = intval($dist[$i - 1]['type'] ?? 0);
        $diam = intval($dist[$i - 1]['diam'] ?? 0);
        $q = safe_r_sql("select TarId from Targets where TarId=$type");
        if (!safe_num_rows($q)) return "Choisissez le type de blason de la distance $i.";
        if ($diam <= 0 && !$tour->Is3D && !in_array($type, CC_NULL_DIAMETER)) {
            return "Indiquez le diamètre de la distance $i.";
        }
        $set[] = "TfT$i=$type";
        $set[] = "TfW$i=" . max(0, $diam);
    }

    if ($regexp !== null) {
        if ($regexp === '') return 'Cochez au moins une catégorie.';
        if (strlen($regexp) > 255) {
            return 'Filtre trop long (' . strlen($regexp) . ' caractères, 255 maximum) : répartissez les catégories sur deux blasons.';
        }
        $cells = CC_Match($tourId, $regexp);
        if ($cells === null) return "L'expression régulière n'est pas valide.";
        if (!$cells) return 'Le filtre ne correspond à aucune catégorie du concours.';
        $set[] = "TfClasses=''";
        $set[] = 'TfRegExp=' . StrSafe_DB($regexp);
    }

    if ($old) {
        safe_w_sql("update TargetFaces set " . implode(', ', $set) . " where TfTournament=$tourId and TfId=$id");
    } else {
        $q = safe_r_sql("select max(TfId) as MaxId from TargetFaces where TfTournament=$tourId");
        $r = safe_fetch($q);
        $set[] = "TfTournament=$tourId";
        $set[] = 'TfId=' . (intval($r->MaxId) + 1);
        // "ignore" : les colonnes non renseignées prennent leur valeur vide
        safe_w_sql("insert ignore into TargetFaces set " . implode(', ', $set));
    }
    return '';
}

function CC_Delete($tourId, $id) {
    safe_w_sql("delete from TargetFaces where TfTournament=" . intval($tourId) . " and TfId=" . intval($id));
}

/**
 * Archers dont le blason n'est plus valable : même règle que la liste des participants
 * d'iAnseo (un blason encore autorisé est conservé, sinon on prend le premier).
 */
function CC_Reassign($tourId, $apply) {
    $tourId = intval($tourId);
    $allowed = getTargets(true);
    $names = array();
    $q = safe_r_sql("select TfId, TfName from TargetFaces where TfTournament=$tourId");
    while ($r = safe_fetch($q)) {
        $names[$r->TfId] = get_text($r->TfName, 'Tournament', '', true);
    }

    $changes = array();
    $q = safe_r_sql("select EnId, EnFirstName, EnName, trim(EnDivision) as Dv, trim(EnClass) as Cl, EnTargetFace
        from Entries where EnTournament=$tourId and EnAthlete=1 order by EnFirstName, EnName");
    while ($r = safe_fetch($q)) {
        $list = $allowed[$r->Dv][$r->Cl] ?? array();
        if (isset($list[$r->EnTargetFace])) continue;
        $new = $list ? intval(key($list)) : 0;
        if ($new == intval($r->EnTargetFace)) continue;
        $changes[] = array(
            'id' => intval($r->EnId),
            'archer' => trim($r->EnFirstName . ' ' . $r->EnName),
            'category' => $r->Dv . $r->Cl,
            'from' => $names[$r->EnTargetFace] ?? '—',
            'to' => $names[$new] ?? '—',
            'face' => $new,
        );
    }
    if ($apply) {
        foreach ($changes as $c) {
            safe_w_sql("update Entries set EnTargetFace={$c['face']} where EnId={$c['id']} and EnTournament=$tourId");
        }
    }
    return $changes;
}
