<?php
/**
 * DragDropTarget — "Auto Placement": PHP port of ArcManager's "Optimal Placement"
 * (BlasonCapacityService::ProposerPlacementOptimal).
 *
 * Part one: PURE algorithm (no SQL query), works on plain arrays (ap_compute).
 * Part two: reads the session through QP_Session (models.php must be loaded) and writes the plan.
 *
 * ArcManager -> iAnseo mapping:
 *   Participant.Blason / ImageBlason  -> QP_Blason (imgH, imgV, imgNbArcher, physicalCompatKey())
 *   Participant.Structure             -> Countries (EnCountry) = club
 *   Distance (via category + bow)     -> QP_Participant::distance (TournamentDistances, already computed)
 *   Cible Numero + Vague              -> QuTarget + QuLetter
 *   2x4 grid per target               -> column rules (A/C, B/D) + full-width face
 *   CibleExclusions                   -> deliberately not ported (no exclusion rules in DragDropTarget)
 */

require_once __DIR__ . '/ffta_ranking.inc.php';

/**
 * Physical column of a letter. On a 4-position target, A/C share the left column
 * and B/D the right one (same logic as QP_Cible::makeVagues()). Beyond 4 positions,
 * the whole target is treated as a single group.
 */
function ap_column(string $letter, int $ath): string
{
    if ($ath > 4) return 'ALL';
    return in_array($letter, ['A', 'C'], true) ? 'AC' : 'BD';
}

/** Back row (C/D) of a 4-position target: same rule as QP_Cible::isBackRowOrder(). */
function ap_is_back_row(string $letter, int $ath): bool
{
    return $ath === 4 && in_array($letter, ['C', 'D'], true);
}

/** Letter of the same column on the other row (A<->C, B<->D), '' if not applicable. */
function ap_paired_letter(string $letter, int $ath): string
{
    if ($ath !== 4) return '';
    static $pair = ['A' => 'C', 'B' => 'D', 'C' => 'A', 'D' => 'B'];
    return $pair[$letter] ?? '';
}

/**
 * Is the seat ($target, $letter) valid for archer $p, given the current state of the plan?
 * (= ArcManager's hard constraints: distance lock, target-face grid)
 *
 * @param array $state ['seats'=>[t][letter]=>archer, 'dist'=>[t]=>distance, 'strictFace'=>bool]
 *                     strictFace: a target carries a single type of face
 */
function ap_can_place(array $p, int $target, string $letter, array $state, int $ath): bool
{
    $seats = $state['seats'][$target] ?? [];
    if (isset($seats[$letter])) return false; // seat already taken in the plan

    // Distance lock: all archers on a target shoot the same distance
    if ($p['distance'] > 0 && isset($state['dist'][$target]) && $state['dist'][$target] > 0
        && $state['dist'][$target] !== $p['distance']) {
        return false;
    }

    // Wheelchair (same rules as QP_UpdateParticipant::updateParticipant)
    if (ap_is_back_row($letter, $ath)) {
        if ($p['wheelchair']) return false;
        $front = ap_paired_letter($letter, $ath);
        if ($front !== '' && isset($seats[$front]) && $seats[$front]['wheelchair']) return false;
    } elseif ($p['wheelchair'] && $ath === 4 && in_array($letter, ['A', 'B'], true)) {
        $back = ap_paired_letter($letter, $ath);
        if ($back !== '' && isset($seats[$back])) return false;
    }

    // Face compatibility (equivalent of ArcManager's 2x4 grid,
    // same rule as QP_Cible::checkBlasonIncompatibility)
    $col = ap_column($letter, $ath);
    foreach ($seats as $l => $other) {
        if (!empty($state['strictFace']) && $other['faceKey'] !== $p['faceKey']) return false;
        if (ap_column($l, $ath) === $col && $other['faceKey'] !== $p['faceKey']) return false;
        if ($other['faceKey'] !== $p['faceKey'] && ($other['imgV'] >= 4 || $p['imgV'] >= 4)) return false;
    }
    return true;
}

/**
 * Does this seat allow joining a physical face already set up of the same type?
 * (ArcManager: "candidatsPartage" - joining an existing face avoids opening a new one.)
 * Only applies to faces meant for several archers (imgNbArcher > 1).
 */
function ap_joins_existing_face(array $p, int $target, string $letter, array $state, int $ath): bool
{
    if ($p['nbArcher'] <= 1) return false;
    $col = ap_column($letter, $ath);
    foreach (($state['seats'][$target] ?? []) as $l => $other) {
        if ($other['faceKey'] !== $p['faceKey']) continue;
        // Full-width face: shared by the whole target; otherwise by the column
        if ($p['imgV'] >= 4 || ap_column($l, $ath) === $col) return true;
    }
    return false;
}

function ap_struct_key(string $s): string
{
    return strtoupper(trim($s));
}

/**
 * Normalises the placement options (whitelist: these values come from the browser).
 *   faceMode: 'mixed'     several faces allowed on a target, if compatible (original behaviour)
 *             'identical' a target carries a single type of face (two physically identical faces,
 *                         such as recurve / compound trispots, count as one type)
 *   catMode : 'mixed'   categories mixed (original behaviour)
 *             'grouped' categories grouped: archers of the same category follow one another on the targets
 *   order   : 'default' big faces first, then the largest clubs (original behaviour)
 *             'alpha'   alphabetical order (last name, first name)
 *             'random'  random order (reproducible thanks to 'seed')
 *             'ranking' FFTA national ranking, official rule (ddt_rk_compare): highest exact
 *                       average first, ex aequo by the best score, then the 2nd, the 3rd...;
 *                       archers without a ranking last (alphabetical); needs 'avg' and
 *                       'scores' on each archer (ddt_rk_annotate)
 *   clubMode: 'spread'  spread the clubs over the targets (original behaviour)
 *             'free'    fill in order, with no club constraint
 *             'grouped' group the archers of the same club on consecutive targets
 *   keep    : true = keep the existing placements, only place archers without a target
 *   maxPerTarget : maximum number of archers per target (0 = all seats)
 *   targetFrom / targetTo : range of usable targets (0 = no limit)
 *   seed    : seed of the random draw (picked at random if absent)
 */
function ap_opts(array $src): array
{
    $cat    = $src['catMode'] ?? 'mixed';
    $order  = $src['order'] ?? 'default';
    $club   = $src['clubMode'] ?? 'spread';
    $face   = $src['faceMode'] ?? 'mixed';
    $keep   = $src['keep'] ?? false;
    $seed   = intval($src['seed'] ?? 0);
    $from   = max(0, intval($src['targetFrom'] ?? 0));
    $to     = max(0, intval($src['targetTo'] ?? 0));
    if ($from > 0 && $to > 0 && $from > $to) [$from, $to] = [$to, $from];
    return [
        'catMode'      => in_array($cat, ['mixed', 'grouped'], true) ? $cat : 'mixed',
        'order'        => in_array($order, ['default', 'alpha', 'random', 'ranking'], true) ? $order : 'default',
        'clubMode'     => in_array($club, ['spread', 'free', 'grouped'], true) ? $club : 'spread',
        'faceMode'     => in_array($face, ['mixed', 'identical'], true) ? $face : 'mixed',
        'keep'         => in_array($keep, [true, 1, '1', 'true', 'yes'], true),
        'maxPerTarget' => max(0, intval($src['maxPerTarget'] ?? 0)),
        'targetFrom'   => $from,
        'targetTo'     => $to,
        'seed'         => $seed > 0 ? $seed : mt_rand(1, 2147483646),
    ];
}

/**
 * Computes the optimal placement.
 *
 * @param array $archers  Each archer:
 *        id, name, sortName, cat, structId, structName, distance(int), wheelchair(bool),
 *        faceKey(string), imgV(int), nbArcher(int), diameter(int), blasonName(string),
 *        curTarget(int), curLetter(string)
 *        + for the 'ranking' order: avg(float|null, null = not ranked), scores(int[], best first)
 * @param int[]    $targets  Available target numbers, in order
 * @param string[] $letters  Letters available on each target (A,B,C,D...)
 * @param array    $opts     See ap_opts()
 * @return array ['placements'=>[...], 'nonPlaced'=>[...], 'ties'=>[['avg','scores','ids']] (national ranking: perfect ties)]
 */
function ap_compute(array $archers, array $targets, array $letters, array $opts = []): array
{
    $ath       = count($letters);
    $opts      = ap_opts($opts);
    $grouped   = $opts['catMode'] === 'grouped';
    $clubMode  = $opts['clubMode'];
    $maxPer    = ($opts['maxPerTarget'] > 0) ? min($opts['maxPerTarget'], $ath) : $ath;
    $allTargets = $targets;
    // Range of usable targets for NEW placements
    $targets = array_values(array_filter($allTargets, function ($t) use ($opts) {
        return ($opts['targetFrom'] === 0 || $t >= $opts['targetFrom'])
            && ($opts['targetTo'] === 0 || $t <= $opts['targetTo']);
    }));

    $state      = ['seats' => [], 'dist' => [], 'strictFace' => $opts['faceMode'] === 'identical'];
    $compo      = []; // [target][structure] => number of archers already placed
    $compoCat   = []; // [target][category]
    $placements = [];
    $nonPlaced  = [];

    // Records an archer at a seat in the plan
    $seat = function (array $p, int $t, string $l) use (&$state, &$compo, &$compoCat) {
        $state['seats'][$t][$l] = $p;
        if (empty($state['dist'][$t]) && $p['distance'] > 0) $state['dist'][$t] = $p['distance'];
        $sk = ap_struct_key($p['structName']);
        if ($sk !== '') $compo[$t][$sk] = ($compo[$t][$sk] ?? 0) + 1;
        $compoCat[$t][$p['cat']] = ($compoCat[$t][$p['cat']] ?? 0) + 1;
    };

    // Keep existing placements: archers already on a valid seat stay there, and occupy
    // the seat in the plan (distance, clubs, faces); only the others are placed.
    if ($opts['keep']) {
        usort($archers, fn($a, $b) => $a['id'] <=> $b['id']);
        $rest = [];
        foreach ($archers as $p) {
            $t = $p['curTarget']; $l = $p['curLetter'];
            if ($t > 0 && in_array($t, $allTargets, true) && in_array($l, $letters, true) && !isset($state['seats'][$t][$l])) {
                $seat($p, $t, $l);
                $placements[] = [
                    'id' => $p['id'], 'name' => $p['name'], 'structName' => $p['structName'], 'cat' => $p['cat'],
                    'blason' => $p['blasonName'], 'distance' => $p['distance'], 'avg' => $p['avg'] ?? null, 'scores' => array_values($p['scores'] ?? []), 'tie' => 0,
                    'target' => $t, 'letter' => $l, 'curTarget' => $t, 'curLetter' => $l, 'changed' => false,
                ];
            } else {
                $rest[] = $p;
            }
        }
        $archers = $rest;
    }

    // Headcount per structure: the most represented are placed first (for equal face size)
    // so their archers are spread out before the targets fill up.
    $effectif = [];
    foreach ($archers as $a) {
        $k = ap_struct_key($a['structName']);
        $effectif[$k] = ($effectif[$k] ?? 0) + 1;
    }

    // Reproducible random rank (same seed + same archers = same draw)
    $rnd = [];
    if ($opts['order'] === 'random') {
        $ids = array_column($archers, 'id');
        sort($ids);
        mt_srand($opts['seed']);
        shuffle($ids);
        $rnd = array_flip($ids);
    }

    // Placement order. Wheelchairs first (their front seat blocks the one behind,
    // so they must choose before the others fill the rows), then full-width faces
    // (80 / 122 cm: they take the whole target and never mix with another face, so they go first).
    // Then, SORTING BY FACE (big first) groups face types into blocks: this is wanted for the default order
    // and for "identical faces"; with "mixed faces" and an alphabetical or random order,
    // we do NOT sort by face, otherwise the chosen order would only apply inside each block and we would
    // never get any mixing. Then, depending on the options: category (if grouped), club (if grouped), then
    // default / alphabetical / random order.
    // National ranking: the average decides for everybody, so none of these priorities applies
    // (seats are still checked: a wheelchair never goes behind, a full-width face opens its own target).
    $byRanking = $opts['order'] === 'ranking';
    $faceSort  = !$byRanking && ($opts['faceMode'] === 'identical' || $opts['order'] === 'default');
    usort($archers, function ($a, $b) use ($effectif, $grouped, $clubMode, $opts, $rnd, $faceSort, $byRanking) {
        if (!$byRanking) {
            if ($a['wheelchair'] !== $b['wheelchair']) return $a['wheelchair'] ? -1 : 1;
            $fa = $a['imgV'] >= 4; $fb = $b['imgV'] >= 4;
            if ($fa !== $fb) return $fa ? -1 : 1;
        }
        if ($faceSort) {
            if ($a['diameter'] !== $b['diameter']) return $b['diameter'] <=> $a['diameter'];
            if ($a['imgV'] !== $b['imgV']) return $b['imgV'] <=> $a['imgV'];
        }
        if ($grouped) {
            $c = strcmp($a['cat'], $b['cat']);
            if ($c !== 0) return $c;
        }
        $ka = ap_struct_key($a['structName']);
        $kb = ap_struct_key($b['structName']);
        if ($clubMode === 'grouped') {
            $c = strcmp($ka, $kb);
            if ($c !== 0) return $c;
        }
        if ($opts['order'] === 'alpha') {
            $c = strcmp($a['sortName'], $b['sortName']);
            if ($c !== 0) return $c;
        } elseif ($opts['order'] === 'random') {
            if ($rnd[$a['id']] !== $rnd[$b['id']]) return $rnd[$a['id']] <=> $rnd[$b['id']];
        } elseif ($byRanking) {
            // FFTA order (official rule): highest exact average first, ex aequo by the best
            // score, then the 2nd, the 3rd...; archers without a ranking last; then the name
            $ra = $a['avg'] ?? null;
            $rb = $b['avg'] ?? null;
            if (($ra === null) !== ($rb === null)) return $ra === null ? 1 : -1;
            if ($ra !== null) {
                $c = ddt_rk_compare((float) $ra, $a['scores'] ?? [], (float) $rb, $b['scores'] ?? []);
                if ($c !== 0) return $c;
            }
            $c = strcmp($a['sortName'], $b['sortName']);
            if ($c !== 0) return $c;
        } else {
            $ea = $ka === '' ? 0 : $effectif[$ka];
            $eb = $kb === '' ? 0 : $effectif[$kb];
            if ($ea !== $eb) return $eb <=> $ea;
            $c = strcmp($ka, $kb);
            if ($c !== 0) return $c;
        }
        return $a['id'] <=> $b['id'];
    });

    // National ranking: perfect ties (same exact average and same scores; the FFTA publishes
    // 3 scores at most) cannot be split further here: the name decides, and the placement grid
    // shows them to the user to check. Only neighbours in the order count, with the same
    // category / club when those are grouped (otherwise the name did not decide).
    $tieOf = [];   // archer id => tie number (1, 2...)
    $ties  = [];   // [['avg', 'scores', 'ids' => archer ids in placement order]]
    if ($byRanking) {
        $prev = null;
        foreach ($archers as $p) {
            if ($prev !== null && isset($p['avg'], $prev['avg'])
                && (!$grouped || $p['cat'] === $prev['cat'])
                && ($clubMode !== 'grouped' || ap_struct_key($p['structName']) === ap_struct_key($prev['structName']))
                && ddt_rk_compare((float) $prev['avg'], $prev['scores'] ?? [], (float) $p['avg'], $p['scores'] ?? []) === 0) {
                if (!isset($tieOf[$prev['id']])) {
                    $ties[] = ['avg' => (float) $prev['avg'], 'scores' => array_values($prev['scores'] ?? []), 'ids' => [$prev['id']]];
                    $tieOf[$prev['id']] = count($ties);
                }
                $tieOf[$p['id']] = $tieOf[$prev['id']];
                $ties[$tieOf[$p['id']] - 1]['ids'][] = $p['id'];
            }
            $prev = $p;
        }
    }

    // National ranking: an archer never goes back to a target before the one of the previous
    // archer, so the seat order follows the averages (a seat left empty by a constraint is not
    // filled by a lower average). Only when nothing is left further on may an earlier seat be used.
    $cursor = 0;
    foreach ($archers as $p) {
        $cands = [];      // new face / valid seat
        $candsJoin = [];  // seat under a face already set up of the same type
        foreach ($targets as $t) {
            if (count($state['seats'][$t] ?? []) >= $maxPer) continue; // target "full" according to the chosen limit
            foreach ($letters as $l) {
                if (!ap_can_place($p, $t, $l, $state, $ath)) continue;
                if (ap_joins_existing_face($p, $t, $l, $state, $ath)) $candsJoin[] = [$t, $l];
                else $cands[] = [$t, $l];
            }
        }
        if ($byRanking && $cursor > 0) {
            $ahead = function ($c) use ($cursor) { return $c[0] >= $cursor; };
            $fJoin  = array_values(array_filter($candsJoin, $ahead));
            $fCands = array_values(array_filter($cands, $ahead));
            if ($fJoin || $fCands) { $candsJoin = $fJoin; $cands = $fCands; }
        }
        // Priority to joining a face already set up
        if ($candsJoin) $cands = $candsJoin;

        if (!$cands) {
            $nonPlaced[] = [
                'id' => $p['id'], 'name' => $p['name'], 'cat' => $p['cat'], 'blason' => $p['blasonName'], 'avg' => $p['avg'] ?? null, 'scores' => array_values($p['scores'] ?? []),
                'tie' => $tieOf[$p['id']] ?? 0,
                'curTarget' => $p['curTarget'], 'curLetter' => $p['curLetter'],
                'loseSeat' => false,
            ];
            continue;
        }

        // Choosing the seat among the candidates: we minimise, in order,
        //  - (categories grouped) 0 if the target already holds this category, else 1;
        //  - (clubs grouped)      0 if the target already holds this club, else 1;
        //  - (clubs spread)       the number of archers of the SAME club already on the target.
        // Since archers are sorted by category / club, the grouping comes from filling in order:
        // we complete the category's / club's target before moving to the next one, without leaving any
        // empty seat; a target may therefore hold two categories or two clubs at the junction.
        // On a tie (or with no criterion): natural order of targets / letters, the first candidate wins.
        $sk = ap_struct_key($p['structName']);
        $best = null; $bestScore = null;
        foreach ($cands as $c) {
            $score = [];
            if ($grouped) {
                $score[] = ($compoCat[$c[0]][$p['cat']] ?? 0) > 0 ? 0 : 1;
            }
            $sameClub = ($sk === '') ? 0 : ($compo[$c[0]][$sk] ?? 0);
            if ($clubMode === 'spread') {
                $score[] = $sameClub;
            } elseif ($clubMode === 'grouped') {
                $score[] = $sameClub > 0 ? 0 : 1;
            }
            if ($bestScore === null || $score < $bestScore) { $best = $c; $bestScore = $score; }
        }
        [$t, $l] = $best;

        $seat($p, $t, $l);
        if ($byRanking) $cursor = max($cursor, $t);

        $placements[] = [
            'id' => $p['id'], 'name' => $p['name'], 'structName' => $p['structName'],
            'cat' => $p['cat'],
            'blason' => $p['blasonName'], 'distance' => $p['distance'], 'avg' => $p['avg'] ?? null, 'scores' => array_values($p['scores'] ?? []),
            'tie' => $tieOf[$p['id']] ?? 0,
            'target' => $t, 'letter' => $l,
            'curTarget' => $p['curTarget'], 'curLetter' => $p['curLetter'],
            'changed' => ($p['curTarget'] !== $t || $p['curLetter'] !== $l),
        ];
    }

    // A non-placed archer who currently holds a seat loses it if the plan gives it to someone else
    $taken = [];
    foreach ($placements as $pl) $taken[$pl['target'] . '-' . $pl['letter']] = true;
    foreach ($nonPlaced as &$np) {
        $np['loseSeat'] = $np['curTarget'] > 0 && isset($taken[$np['curTarget'] . '-' . $np['curLetter']]);
    }
    unset($np);

    usort($placements, fn($a, $b) => [$a['target'], $a['letter']] <=> [$b['target'], $b['letter']]);
    return ['placements' => $placements, 'nonPlaced' => $nonPlaced, 'ties' => $ties];
}

// ===============================================================
//  iAnseo layer: reading the session and writing the plan
// ===============================================================

/** Letters of a target's positions, according to the session's number of archers per target. */
function ap_letters(int $ath): array
{
    return array_slice(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'], 0, max(0, $ath));
}

/** Loads the session in the form expected by ap_compute(). */
function ap_load(int $tourId, int $sessId): array
{
    $session = new QP_Session($tourId, $sessId);
    $letters = ap_letters($session->ath);
    $targets = ($session->targets > 0)
        ? range($session->firstTarget, $session->firstTarget + $session->targets - 1)
        : [];

    $archers = [];
    $skipped = [];
    foreach ($session->participants as $p) {
        /** @var QP_Participant $p */
        if ($p->blason === null) {
            $skipped[] = $p->getNomCourt();
            continue;
        }
        $b = $p->blason;
        $archers[] = [
            'id'         => $p->id,
            'name'       => $p->prenom . ' ' . $p->nom,
            'sortName'   => mb_strtoupper($p->nom . ' ' . $p->prenom),
            'cat'        => $p->getCategory(),
            'structId'   => $p->structId,
            'structName' => $p->structName,
            'distance'   => intval($p->distance),
            'wheelchair' => (bool)$p->wheelchair,
            // Two physically identical faces (e.g. CL / CO trispot) share the same key
            'faceKey'    => $b->physicalCompatKey(),
            'imgV'       => intval($b->imgV),
            'nbArcher'   => intval($b->imgNbArcher),
            'diameter'   => intval($b->diameter),
            'blasonName' => $b->displayName(),
            'curTarget'  => intval($p->target),
            'curLetter'  => $p->target > 0 ? $p->letter : '',
            // for the national ranking (ddt_rk_annotate)
            'licence'    => (string)$p->license,
            'div'        => (string)$p->arme,
            'cls'        => (string)$p->classe,
            'ioc'        => strtoupper(trim((string)$p->iocCode)),  // only FRA archers are looked up
        ];
    }
    return ['archers' => $archers, 'targets' => $targets, 'letters' => $letters, 'skipped' => $skipped];
}

/**
 * Archers of the whole competition, as ap_load() gives them: every qualification session, and
 * the archers without a session yet (session 0). The FFTA rankings are read for all of them at
 * once; the placement itself stays per session (ap_propose).
 */
function ap_load_all(int $tourId): array
{
    $orders = [0];
    $rs = safe_r_sql("SELECT SesOrder FROM Session
        WHERE SesTournament = " . intval($tourId) . " AND SesType = 'Q' ORDER BY SesOrder");
    while ($r = safe_fetch($rs)) $orders[] = intval($r->SesOrder);
    $archers = [];
    foreach (array_unique($orders) as $o) {
        foreach (ap_load($tourId, $o)['archers'] as $a) $archers[$a['id']] = $a;
    }
    return array_values($archers);
}

/** Computes the plan of a session (read-only). */
function ap_propose(int $tourId, int $sessId, array $optsSrc = []): array
{
    $d = ap_load($tourId, $sessId);
    if (!$d['targets'] || !$d['letters']) {
        return ['ok' => false, 'msg' => get_text('AutoPlacementNoSetup', 'DragDropTarget')];
    }
    $opts = ap_opts($optsSrc);
    // National ranking: averages from the copies of the FFTA rankings, read only when the user
    // clicks "Read the FFTA rankings" (ddt_rk_prepare / ddt_rk_fetch_for); no network here
    $ranking = ($opts['order'] === 'ranking') ? ddt_rk_annotate($tourId, $d['archers']) : null;
    if ($ranking && $ranking['code'] === '') {
        return ['ok' => false, 'msg' => get_text('AutoPlacementRankNone', 'DragDropTarget')];
    }
    $r = ap_compute($d['archers'], $d['targets'], $d['letters'], $opts);
    $changes = count(array_filter($r['placements'], fn($p) => $p['changed']));
    return [
        'ok'         => true,
        'placements' => $r['placements'],
        'nonPlaced'  => $r['nonPlaced'],
        'ties'       => $r['ties'],       // national ranking: perfect ties, shown in the grid
        'skipped'    => $d['skipped'],
        'changes'    => $changes,
        'opts'       => $opts, // including the seed actually used: send it back as is to apply the same draw
        'ranking'    => $ranking,
    ];
}

/**
 * Recomputes the plan server-side then writes the chosen changes ($ids = ids of the archers to move;
 * null = all). The browser is not trusted for the seats, only for the choice of archers.
 *
 * A partial selection may be inconsistent: if a target seat is held by an archer who does not
 * move, the move is dropped (and those depending on it, in cascade) and reported in 'skipped'.
 * A seat holds only one archer: we first release ALL the archers concerned, then reassign
 * (moves form chains: A -> B's seat -> C's seat...).
 */
function ap_apply(int $tourId, int $sessId, ?array $ids = null, array $optsSrc = []): array
{
    $plan = ap_propose($tourId, $sessId, $optsSrc);
    if (!$plan['ok']) return $plan;

    $changes = [];
    foreach ($plan['placements'] as $p) {
        if ($p['changed']) $changes[$p['id']] = $p;
    }
    $sel = [];
    foreach (($ids === null ? array_keys($changes) : $ids) as $id) {
        if (isset($changes[intval($id)])) $sel[intval($id)] = true;
    }

    // Who holds which seat today (archers of the session, placed or not by the plan)
    $occ = [];
    $nonPlacedIds = [];
    foreach ($plan['placements'] as $p) {
        if ($p['curTarget'] > 0) $occ[$p['curTarget'] . '-' . $p['curLetter']] = $p['id'];
    }
    foreach ($plan['nonPlaced'] as $np) {
        $nonPlacedIds[$np['id']] = true;
        if ($np['curTarget'] > 0) $occ[$np['curTarget'] . '-' . $np['curLetter']] = $np['id'];
    }

    // Drop the moves whose target seat is held by an archer who stays (cascade)
    $skipped = [];
    do {
        $dropped = false;
        foreach (array_keys($sel) as $id) {
            $c = $changes[$id];
            $o = $occ[$c['target'] . '-' . $c['letter']] ?? null;
            if ($o !== null && $o !== $id && !isset($sel[$o]) && !isset($nonPlacedIds[$o])) {
                unset($sel[$id]);
                $skipped[] = $c['name'];
                $dropped = true;
            }
        }
    } while ($dropped);

    // Release: the moved archers + those left out of the plan whose seat is given to someone else
    $release = array_keys($sel);
    foreach (array_keys($sel) as $id) {
        $o = $occ[$changes[$id]['target'] . '-' . $changes[$id]['letter']] ?? null;
        if ($o !== null && isset($nonPlacedIds[$o])) $release[] = $o;
    }

    $sess = intval($sessId);
    $tId  = intval($tourId);
    foreach (array_unique($release) as $id) {
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = 0, Q.QuLetter = '', Q.QuTargetNo = ''
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuId = " . intval($id));
    }
    foreach (array_keys($sel) as $id) {
        $c   = $changes[$id];
        $tno = $sess . str_pad((string)$c['target'], 3, '0', STR_PAD_LEFT) . $c['letter'];
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = " . intval($c['target']) . ",
                        Q.QuLetter = " . StrSafe_DB($c['letter']) . ",
                        Q.QuTargetNo = " . StrSafe_DB($tno) . "
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuId = " . intval($id));
    }

    return ['ok' => true, 'moved' => count($sel), 'skipped' => $skipped];
}
