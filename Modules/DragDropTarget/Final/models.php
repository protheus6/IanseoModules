<?php
/**
 * Models for the PlanFinales module
 * Finals target plan - schedule view (rows = time slots, columns = targets)
 */

require_once('Common/Fun_Phases.inc.php');
// SetTargetDbAssign() applies the official padding (TargetNoPadding) and the
// "target+letter" FSLetter format expected by the iAnseo grids and the ISK-NG API.
require_once('Final/LibFinals.php');

// ---------------------------------------------------------------
// PF_TourInfo
// ---------------------------------------------------------------
require_once(dirname(__DIR__) . '/lib/autoplan.inc.php');

class PF_TourInfo
{
    public $id;
    public $name      = '';
    public $code      = '';
    public $startDate = '';
    public $endDate   = '';

    public function __construct(int $tId)
    {
        $this->id = $tId;
        $rs = safe_r_sql("SELECT ToName, ToCode FROM Tournament WHERE ToId=" . intval($tId));
        if ($r = safe_fetch($rs)) {
            $this->name = $r->ToName;
            $this->code = $r->ToCode;
        }
        // Date range from DistanceInformation (qualifications)
        $rs2 = safe_r_sql("SELECT MIN(DiDay) minD, MAX(DiDay) maxD
                           FROM DistanceInformation
                           WHERE DiTournament=" . intval($tId)
                           . " AND DiDay IS NOT NULL AND DiDay != '0000-00-00'");
        if ($r2 = safe_fetch($rs2)) {
            $this->startDate = $r2->minD ?? '';
            $this->endDate   = $r2->maxD ?? '';
        }
        // Fallback: dates from FinSchedule (finals)
        if (!$this->startDate) {
            $rs3 = safe_r_sql("SELECT MIN(FSScheduledDate) minD, MAX(FSScheduledDate) maxD
                               FROM FinSchedule
                               WHERE FSTournament=" . intval($tId)
                               . " AND FSScheduledDate IS NOT NULL");
            if ($r3 = safe_fetch($rs3)) {
                $this->startDate = $r3->minD ?? '';
                $this->endDate   = $r3->maxD ?? '';
            }
        }
    }
}

// ---------------------------------------------------------------
// PF_Match: a match within a phase
// ---------------------------------------------------------------
class PF_Match
{
    public $matchNo      = 0;
    public $pos1         = 0;   // GrPosition (seed 1)
    public $pos2         = 0;   // GrPosition2 (seed 2)
    public $target       = 0;   // FSTarget (target number, canonical side)
    public $letter       = '';  // letter suffix of FsLetter ('', A, B, C or D - see pfLetter())
    public $mirrorTarget = 0;   // FSTarget of the real mirror (0 = unknown -> use target+1)
}

// ---------------------------------------------------------------
// PF_Block: a block (phase or training) within a time slot
// ---------------------------------------------------------------
class PF_Block
{
    public $id         = '';
    public $type       = 'phase';  // 'phase' | 'training'
    public $teamEvent  = 0;
    public $event      = '';
    public $eventLabel = '';
    public $phase      = 0;
    public $phaseName  = '';
    public $color      = '#cccccc';
    public $targetList = [];
    public $matches    = [];
    public $fwKey        = '';    // key for UPDATE FinWarmup
    public $waveRow      = 0;    // 0 = wave A (AB), 1 = wave B (CD)
    public $baseBlockId  = '';   // id of the base block (same for block A and sub-block _w1)
    public $twoPerTarget = true; // false = 1 archer per target (EvFinalAthTarget bit=0)
    public $canonOnly  = false; // true = canonical half-tile (_s0) after ×1 segmentation
    public $mirrorOnly = false; // true = mirror half-tile (_s1) after ×1 segmentation
    public $rr         = null;  // Round Robin block: ['level'=>, 'group'=>, 'round'=>] (null = classic phase / training)
}

// ---------------------------------------------------------------
// PF_Slot: a time slot (schedule row)
// ---------------------------------------------------------------
class PF_Slot
{
    public $id       = '';
    public $date     = '';
    public $time     = '';
    public $duration = 30;
    public $waves    = 1;   // 1 = normal mode, 2 = AB/CD mode (2 waves)
    public $blocks   = [];
}

// ---------------------------------------------------------------
// PF_Plan: reads the plan from FinSchedule + FinWarmup
// ---------------------------------------------------------------
class PF_Plan
{
    public $tour;
    public $targets     = [];
    public $slots       = [];
    public $unscheduled = [];

    private $eventColorMap = [];

    public function __construct(int $tId)
    {
        $this->tour = new PF_TourInfo($tId);
        $this->build();
    }

    // Generates a random but deterministic pastel color (seeded on evCode).
    // Each R/G/B component is drawn from [127, 254] -> always pastel.
    // The seed guarantees the same evCode always yields the same color.
    private function generatePastelColor(string $evCode): string
    {
        $seed = abs(crc32($evCode));
        mt_srand($seed);
        $r = mt_rand(0, 127) + 127;
        $g = mt_rand(0, 127) + 127;
        $b = mt_rand(0, 127) + 127;
        mt_srand(); // puts the generator back into truly random mode
        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    // Returns the pastel color of an event (same color for all phases).
    // $isTeam kept for call compatibility but no longer affects the palette.
    private function getEventColor(string $evCode, bool $isTeam): string
    {
        if (!isset($this->eventColorMap[$evCode])) {
            $this->eventColorMap[$evCode] = $this->generatePastelColor($evCode);
        }
        return $this->eventColorMap[$evCode];
    }

    // Returns the warmup color: same hue as the event, rendered translucent (rgba).
    private function getTrainColor(string $evCode, bool $isTeam): string
    {
        $base = $this->getEventColor($evCode, $isTeam);
        $r = hexdec(mb_substr($base, 1, 2));
        $g = hexdec(mb_substr($base, 3, 2));
        $b = hexdec(mb_substr($base, 5, 2));
        return sprintf('rgba(%d,%d,%d,0.45)', $r, $g, $b);
    }

    private function build()
    {
        $tId      = $this->tour->id;
        $slotsMap = [];
        $usedTargets = [];


        // --- Individual phases ---
        $sqlInd = "SELECT e.EvCode, e.EvEventName, e.EvFinalFirstPhase, e.EvFinalAthTarget,
                          g.GrPhase, g.GrMatchNo, g.GrPosition, g.GrPosition2,
                          fs.FSScheduledDate, fs.FSScheduledTime, fs.FSScheduledLen,
                          fs.FSTarget, fs.FsLetter
                   FROM Finals f
                   INNER JOIN Grids g ON f.FinMatchNo = g.GrMatchNo
                   INNER JOIN Events e ON f.FinEvent = e.EvCode
                       AND e.EvTournament = " . intval($tId) . "
                       AND e.EvTeamEvent = '0'
                   LEFT JOIN FinSchedule fs
                       ON f.FinEvent = fs.FSEvent
                       AND f.FinMatchNo = fs.FSMatchNo
                       AND (fs.FSTeamEvent = '0' OR fs.FSTeamEvent IS NULL)
                       AND f.FinTournament = fs.FSTournament
                   WHERE f.FinTournament = " . intval($tId) . "
                   ORDER BY e.EvProgr, g.GrPhase DESC, g.GrMatchNo";
        $this->buildPhaseBlocks($sqlInd, 0, $slotsMap, $usedTargets);

        // --- Team phases ---
        $sqlTeam = "SELECT e.EvCode, e.EvEventName, e.EvFinalFirstPhase, e.EvFinalAthTarget,
                           g.GrPhase, g.GrMatchNo, g.GrPosition, g.GrPosition2,
                           fs.FSScheduledDate, fs.FSScheduledTime, fs.FSScheduledLen,
                           fs.FSTarget, fs.FsLetter
                    FROM TeamFinals tf
                    INNER JOIN Grids g ON tf.TFMatchNo = g.GrMatchNo
                    INNER JOIN Events e ON tf.TFEvent = e.EvCode
                        AND e.EvTournament = " . intval($tId) . "
                        AND e.EvTeamEvent = '1'
                    LEFT JOIN FinSchedule fs
                        ON tf.TFEvent = fs.FSEvent
                        AND tf.TFMatchNo = fs.FSMatchNo
                        AND (fs.FSTeamEvent = '1' OR fs.FSTeamEvent IS NULL)
                        AND tf.TFTournament = fs.FSTournament
                    WHERE tf.TFTournament = " . intval($tId) . "
                    ORDER BY e.EvProgr, g.GrPhase DESC, g.GrMatchNo";
        $this->buildPhaseBlocks($sqlTeam, 1, $slotsMap, $usedTargets);

        // --- Round Robin rounds (RoundRobinMatches): purely additive, one block per (poule, round) ---
        $this->buildRrBlocks($slotsMap, $usedTargets);

        // --- Warmups (FinWarmup) ---
        $sqlWarm = "SELECT fw.FwDay, fw.FwTime, fw.FwDuration, fw.FwTargets,
                           fw.FwTeamEvent, fw.FwEvent, fw.FwMatchTime, fw.FwOptions,
                           e.EvEventName
                    FROM FinWarmup fw
                    LEFT JOIN Events e ON fw.FwEvent = e.EvCode
                        AND e.EvTournament = " . intval($tId) . "
                    WHERE fw.FwTournament = " . intval($tId) . "
                    ORDER BY fw.FwDay, fw.FwTime";
        $rs = safe_r_sql($sqlWarm);
        while ($r = safe_fetch($rs)) {
            $date = $r->FwDay;
            $time = mb_substr($r->FwTime, 0, 5);
            $dur  = intval($r->FwDuration);
            $key  = $date . '|' . $time . '|' . $dur;

            if (!isset($slotsMap[$key])) {
                $slotsMap[$key] = ['date' => $date, 'time' => $time, 'duration' => $dur, 'blocks' => []];
            }

            $targets = [];
            if (!empty($r->FwTargets)) {
                // Native FinWarmup.FwTargets format: a list of comma-separated tokens,
                // each token being either a single number or an "a-b" range (same
                // convention as Fun_Scheduler.php, which reads this column the same way for the FOP).
                foreach (explode(',', trim($r->FwTargets)) as $token) {
                    $token = trim($token);
                    if ($token === '') { continue; }
                    if (strpos($token, '-') !== false) {
                        $parts = explode('-', $token, 2);
                        $a = intval($parts[0]);
                        $b = intval($parts[1]);
                        if ($a > 0 && $b >= $a) {
                            for ($i = $a; $i <= $b; $i++) { $targets[] = $i; }
                        }
                    } else {
                        $t = intval($token);
                        if ($t > 0) { $targets[] = $t; }
                    }
                }
                $targets = array_values(array_unique($targets));
                sort($targets);
                foreach ($targets as $t) { $usedTargets[$t] = true; }
            }
            // If FwTargets is empty, leave $targets = [] -> the block won't be shown on the grid.

            $isTeam = intval($r->FwTeamEvent) === 1;
            $block = new PF_Block();
            $block->type       = 'training';
            $block->teamEvent  = intval($r->FwTeamEvent);
            $block->event      = $r->FwEvent;
            $block->eventLabel = !empty($r->EvEventName) ? $r->EvEventName : $r->FwEvent;
            $block->color      = $this->getTrainColor($r->FwEvent, $isTeam);
            $block->targetList = $targets;
            $block->id         = 'trn_' . $r->FwTeamEvent . '_' . preg_replace('/\W/', '', $r->FwEvent)
                                 . '_' . str_replace('-', '', $date) . '_' . str_replace(':', '', $time);
            $block->fwKey      = $date . '|' . $r->FwTime . '|' . intval($r->FwTeamEvent)
                                 . '|' . $r->FwEvent . '|' . $r->FwMatchTime;

            $slotsMap[$key]['blocks'][] = $block;
        }

        // --- Targets to display ---
        $maxT = count($usedTargets) > 0 ? max(array_keys($usedTargets)) : 0;
        $maxT = max($maxT, 16);
        $this->targets = range(1, $maxT);


        // --- Sort and create the PF_Slot objects ---
        ksort($slotsMap);
        foreach ($slotsMap as $key => $sd) {
            $slot           = new PF_Slot();
            $slot->id       = 'slot_' . str_replace(['|', '-', ':'], '_', $key);
            $slot->date     = $sd['date'];
            $slot->time     = $sd['time'];
            $slot->duration = $sd['duration'];
            $slot->waves    = $sd['waves'] ?? 1;
            $slot->blocks   = $sd['blocks'];
            $this->slots[]  = $slot;
        }
    }

    private function buildPhaseBlocks(string $sql, int $teamEvent, array &$slotsMap, array &$usedTargets)
    {
        $rs = safe_r_sql($sql);
        $evPhases = []; // [evCode][phase] = [...]

        while ($r = safe_fetch($rs)) {
            $evCode  = $r->EvCode;
            $phase   = intval($r->GrPhase);
            $matchNo = intval($r->GrMatchNo);
            $pos     = intval($r->GrPosition);
            $target  = intval($r->FSTarget);

            if (!isset($evPhases[$evCode][$phase])) {
                // EvFinalAthTarget: bitmask - bit e = 1 means "2 archers per target"
                // bit e corresponds to GrPhase p with: e=0 for p=0, e=floor(log2(p))+1 for p>0
                $athTarget = intval($r->EvFinalAthTarget ?? 0);
                $e = ($phase <= 1) ? $phase : (int)floor(log($phase, 2)) + 1;
                $twoPerTarget = (bool)(($athTarget >> $e) & 1);

                $evPhases[$evCode][$phase] = [
                    'eventLabel'   => $r->EvEventName,
                    'teamEvent'    => $teamEvent,
                    'startPhase'   => intval($r->EvFinalFirstPhase),
                    'phase'        => $phase,
                    'twoPerTarget' => $twoPerTarget,
                    'matchMap'     => [],   // [matchNo] => PF_Match  (one entry per real match)
                    'schedByMatch' => [],   // [matchNo] => ['date'=>..,'time'=>..,'dur'=>..]
                ];
            }

            $evPhases[$evCode][$phase]['gridRows'][] = [$matchNo, $phase, $pos, intval($r->GrPosition2)];

            // Grids has ONE row per archer in the match.
            // We group by GrMatchNo: the 1st row gives pos1, the 2nd gives pos2.
            if (!isset($evPhases[$evCode][$phase]['matchMap'][$matchNo])) {
                $m          = new PF_Match();
                $m->matchNo = $matchNo;
                $m->pos1    = $pos;
                $m->pos2    = 0;
                $m->target  = $target;
                // Official FsLetter = "padded target" + "letter" (e.g. "0007B") - see
                // SetTargetDbAssign(), Final/LibFinals.php. We only extract the
                // letter suffix from it, the same way the ISK-NG API does (substr(FsLetter, length(FsTarget)+1, 1)).
                $rawTarget  = (string)($r->FSTarget ?? '');
                $m->letter  = $rawTarget !== '' ? mb_substr((string)($r->FsLetter ?? ''), mb_strlen($rawTarget)) : '';
                $evPhases[$evCode][$phase]['matchMap'][$matchNo] = $m;
                // Store the FinSchedule schedule by matchNo (1st occurrence only)
                if (!empty($r->FSScheduledDate)) {
                    $evPhases[$evCode][$phase]['schedByMatch'][$matchNo] = [
                        'date' => $r->FSScheduledDate,
                        'time' => mb_substr($r->FSScheduledTime ?? '00:00:00', 0, 5),
                        'dur'  => intval($r->FSScheduledLen) ?: 30,
                    ];
                }
            } else {
                // 2nd archer of this match -> it's pos2
                $evPhases[$evCode][$phase]['matchMap'][$matchNo]->pos2 = $pos;
            }

            if ($target > 0) {
                $usedTargets[$target] = true;
            }
        }

        // --- Detect split ×1 tiles (non-consecutive mirror target) ---
        // For each canonical matchNo of an individual ×1 phase, fetch the mirror's
        // (matchNo+1) target from FinSchedule. If mirrorTarget != canonTarget+1 or
        // if the time slots differ -> the tile was split -> two separate sub-blocks.
        // [evCode][mirrorMatchNo => ['target','date','time','dur']]
        // IMPORTANT: indexed by (evCode, matchNo) to avoid collisions between events
        // that share the same matchNo numbers (e.g. ScratchHCO and ScratchFCO both
        // have a matchNo=4 - without the evCode key, one would overwrite the other and cause false splits).
        //
        // IMPORTANT 2: for certain brackets (e.g. Bronze in ×1), matchNo+1 can coincide
        // with the CANONICAL matchNo of another phase (e.g. Bronze matchNo=3, Semis matchNo=4).
        // In that case, matchNo+1 is not a real mirror - including it in mirrorSchedule
        // would produce a false split by reading the other phase's FinSchedule slot.
        // So we filter out any mirrorNo that is itself a canonical of any phase.
        // Non-existent matches (see byeMatchNos): their schedule must not place a
        // block; the matches themselves are removed once opponents are paired,
        // because the pairing below needs the whole grid.
        $byes = [];  // [evCode][matchNo] = true
        foreach ($evPhases as $evCode => $phases) {
            foreach ($phases as $phase => $pd) {
                $noMatch = PF_AutoPlanner::byeMatchNos($pd['startPhase'], $pd['gridRows']);
                foreach (array_keys($noMatch) as $no) {
                    $byes[$evCode][$no] = true;
                    unset($evPhases[$evCode][$phase]['schedByMatch'][$no]);
                }
            }
        }

        $allPhaseCanonicalsPerEv = [];  // [evCode][matchNo] = true
        foreach ($evPhases as $evCode => $phases) {
            $allPhaseCanonicalsPerEv[$evCode] = [];
            foreach ($phases as $phase => $pd) {
                foreach ($pd['matchMap'] as $matchNo => $m) {
                    // matchMap also holds the mirrors (odd matchNo): only the even ones
                    // are canonicals, otherwise every mirror looks like one.
                    if (intval($matchNo) % 2 !== 0) continue;
                    $allPhaseCanonicalsPerEv[$evCode][intval($matchNo)] = true;
                }
            }
        }

        $mirrorSchedule   = [];
        $mirrorNosToFetch = [];  // [evCode => [mirrorMatchNo, ...]]
        foreach ($evPhases as $evCode => $phases) {
            foreach ($phases as $phase => $pd) {
                if ($pd['twoPerTarget'] || $pd['teamEvent'] !== 0) continue;
                foreach ($pd['matchMap'] as $matchNo => $m) {
                    if ($m->target > 0) {
                        $mirrorNo = intval($matchNo) + 1;
                        // Don't look for a mirror if mirrorNo is itself a canonical
                        // of another phase (avoids the false Bronze<->Semis split).
                        if (!isset($allPhaseCanonicalsPerEv[$evCode][$mirrorNo])) {
                            $mirrorNosToFetch[$evCode][] = $mirrorNo;
                        }
                    }
                }
            }
        }
        foreach ($mirrorNosToFetch as $evCode => $nos) {
            $inList = implode(',', array_unique($nos));
            $evCodeSafe = StrSafe_DB($evCode);
            $rsm = safe_r_sql("SELECT FSMatchNo, FSTarget, FSScheduledDate, FSScheduledTime, FSScheduledLen
                               FROM FinSchedule
                               WHERE FSTournament=" . intval($this->tour->id) . "
                               AND FSEvent=$evCodeSafe AND FSTeamEvent=" . intval($teamEvent) . "
                               AND FSMatchNo IN ($inList)");
            while ($rm = safe_fetch($rsm)) {
                $mirrorSchedule[$evCode][intval($rm->FSMatchNo)] = [
                    'target' => intval($rm->FSTarget),
                    'date'   => $rm->FSScheduledDate ?? null,
                    'time'   => mb_substr($rm->FSScheduledTime ?? '00:00:00', 0, 5),
                    'dur'    => intval($rm->FSScheduledLen) ?: 30,
                ];
            }
        }

        // Fetch the real target of "blocked" mirrors (mirrorNo = canonical of another phase).
        // These mirrors are excluded from split detection, but their FSTarget is needed to
        // correctly compute targetList (case where mirror target != canonical target + 1).
        $blockedMirrorNos  = [];  // [evCode => [mirrorNo, ...]]
        $blockedMirrorTgts = [];  // [evCode][mirrorNo] = target
        foreach ($evPhases as $evCode => $phases) {
            foreach ($phases as $phase => $pd) {
                if ($pd['twoPerTarget'] || $pd['teamEvent'] !== 0) continue;
                foreach ($pd['matchMap'] as $matchNo => $m) {
                    if ($m->target > 0) {
                        $mirrorNo = intval($matchNo) + 1;
                        if (isset($allPhaseCanonicalsPerEv[$evCode][$mirrorNo])) {
                            $blockedMirrorNos[$evCode][] = $mirrorNo;
                        }
                    }
                }
            }
        }
        foreach ($blockedMirrorNos as $evCode => $nos) {
            $inList = implode(',', array_unique($nos));
            $evCodeSafe = StrSafe_DB($evCode);
            $rsm = safe_r_sql("SELECT FSMatchNo, FSTarget FROM FinSchedule
                               WHERE FSTournament=" . intval($this->tour->id) . "
                               AND FSTeamEvent=" . intval($teamEvent) . "
                               AND FSEvent=$evCodeSafe AND FSMatchNo IN ($inList)");
            while ($rm = safe_fetch($rsm)) {
                $blockedMirrorTgts[$evCode][intval($rm->FSMatchNo)] = intval($rm->FSTarget);
            }
        }
        // Store the real mirror target on each PF_Match concerned
        foreach ($evPhases as $evCode => $phases) {
            foreach ($phases as $phase => $pd) {
                foreach ($pd['matchMap'] as $matchNo => $m) {
                    $mirrorNo = intval($matchNo) + 1;
                    if (isset($blockedMirrorTgts[$evCode][$mirrorNo])) {
                        $m->mirrorTarget = $blockedMirrorTgts[$evCode][$mirrorNo];
                    }
                }
            }
        }

        foreach ($evPhases as $evCode => $phases) {
            $phaseCount = count($phases);  // number of distinct phases for this event

            foreach ($phases as $phase => $pd) {

                // --- Skip phases without real positions ---
                $hasRealPositions = false;
                foreach ($pd['matchMap'] as $m) {
                    if ($m->pos1 > 0) { $hasRealPositions = true; break; }
                }
                if (!$hasRealPositions) continue;

                // --- No competitive bracket if there's a single phase ---
                if ($phaseCount === 1) continue;

                // --- Individual events: compute the opponent and deduplicate ---
                // Grids has ONE row per archer (GrMatchNo unique per archer).
                // WA formula: opponent = N+1-pos1  (N = max of the seeds = bracket size).
                // We deduplicate via a canonical min_max pair key to avoid having
                // both "1vs16" and "16vs1" (or a "1vs?" coming from an unfiltered entry).
                if ($pd['teamEvent'] === 0 && !empty($pd['matchMap'])) {
                    $validPos = array_filter(
                        array_map(fn($m) => $m->pos1, array_values($pd['matchMap'])),
                        fn($p) => $p > 0
                    );
                    if (!empty($validPos)) {
                        $uniqueSeeds = array_values($validPos);
                        sort($uniqueSeeds);

                        if (count($uniqueSeeds) === 2) {
                            // Exactly 2 archers (Bronze, small-bracket Gold...):
                            // they face each other directly - the WA formula doesn't apply.
                            // iAnseo convention: the EVEN matchNo is the canonical one, the odd
                            // one (canonical+1) is the mirror (see saveBlock()). The block's
                            // representative MUST therefore be the even-matchNo entry, regardless
                            // of its pos1/seed - otherwise saveBlock() looks for the mirror in the
                            // wrong place (bug observed on a Bronze where the minimal pos1 landed
                            // on the odd matchNo: the even matchNo never received a target).
                            $p1 = $uniqueSeeds[0];
                            $p2 = $uniqueSeeds[1];
                            $firstMatch = null;
                            foreach ($pd['matchMap'] as $m) {
                                if ($m->matchNo % 2 === 0) { $firstMatch = $m; break; }
                            }
                            if (!$firstMatch) $firstMatch = clone reset($pd['matchMap']);
                            $firstMatch->pos1 = $p1;
                            $firstMatch->pos2 = $p2;
                            $matches = [$firstMatch];
                        } else {
                            // WA formula: opponent = N+1-pos1
                            $n            = max($uniqueSeeds);
                            $pairsSeen    = [];
                            $indivMatches = [];
                            foreach ($pd['matchMap'] as $m) {
                                if ($m->pos1 <= 0) continue;
                                $opp = $n + 1 - $m->pos1;
                                // Skip seeds outside the bracket or self-matches
                                if ($opp <= 0 || $opp > $n || $opp === $m->pos1) continue;
                                $p1      = min($m->pos1, $opp);
                                $p2      = max($m->pos1, $opp);
                                $pairKey = $p1 . '_' . $p2;
                                if (!isset($pairsSeen[$pairKey])) {
                                    $pairsSeen[$pairKey] = true;
                                    $m->pos1 = $p1;
                                    $m->pos2 = $p2;
                                    $indivMatches[] = $m;
                                }
                            }
                            $matches = $indivMatches;
                        }
                    } else {
                        $matches = [];
                    }
                } else {
                    $matches = array_values($pd['matchMap']);
                }

                $matches = array_values(array_filter($matches, fn($m) => !isset($byes[$evCode][$m->matchNo])));
                if (!$matches) continue;

                // --- Separate out split matches (mirror on a non-consecutive target) ---
                // For individual ×1 phases: if the mirror matchNo (N+1) is in a
                // different slot or at a different target than canonical+1 -> split tile.
                $splitPairs = [];
                if (!$pd['twoPerTarget'] && $pd['teamEvent'] === 0) {
                    $filteredMatches = [];
                    foreach ($matches as $m) {
                        $mirrorNo   = $m->matchNo + 1;
                        $canonSched = $pd['schedByMatch'][$m->matchNo] ?? null;
                        if ($m->target > 0 && isset($mirrorSchedule[$evCode][$mirrorNo]) && $canonSched) {
                            $mi        = $mirrorSchedule[$evCode][$mirrorNo];
                            $canonKey  = $canonSched['date'] . '|' . $canonSched['time'] . '|' . $canonSched['dur'];
                            $mirrorKey = ($mi['date'] ?? '') . '|' . ($mi['time'] ?? '') . '|' . ($mi['dur'] ?? 30);
                            // Real split: valid (>0) and non-consecutive mirror target,
                            // OR different time slots (non-null mirror date).
                            // If the mirror target is 0/NULL (not assigned), it's not a split
                            // (incomplete data - the next save will fix the mirror target).
                            $isSplit = $mi['target'] > 0
                                       && ((abs($mi['target'] - $m->target) !== 1)
                                           || ($mi['date'] !== null && $canonKey !== $mirrorKey));
                            // Adjacent but on the left: the two archers were swapped
                            if (!$isSplit && $mi['target'] === $m->target - 1) {
                                $m->mirrorTarget = $mi['target'];
                            }
                            if ($isSplit) {
                                $splitPairs[] = ['match' => $m, 'mirrorInfo' => $mi, 'canonSched' => $canonSched];
                            } else {
                                $filteredMatches[] = $m;
                            }
                        } else {
                            $filteredMatches[] = $m;
                        }
                    }
                    $matches = $filteredMatches;
                }

                $rawName   = namePhase($pd['startPhase'], $phase);
                $phaseName = $this->formatPhaseName(intval($rawName));

                $block             = new PF_Block();
                $block->id         = 'phase_' . $evCode . '_' . $phase;
                $block->type       = 'phase';
                $block->teamEvent  = $pd['teamEvent'];
                $block->event      = $evCode;
                $block->eventLabel = $pd['eventLabel'];
                $block->phase      = $phase;
                $block->phaseName  = $phaseName;
                $block->color        = $this->getEventColor($evCode, (bool)$pd['teamEvent']);
                $block->matches      = $matches;
                $block->twoPerTarget = $pd['twoPerTarget'];

                // Flag individual ×1 blocks whose mirrorNo (matchNo+1) is the canonical
                // of another phase (e.g. Bronze matchNo=3, mirrorNo=4 = Semis).
                // In that case there is no separate "mirror" FinSchedule row: the match
                // occupies 2 columns (canonical and canonical+1) but has only one FinSchedule entry.
                // The client uses this flag to disable segmentation (_s0/_s1).
                if (!$pd['twoPerTarget'] && $pd['teamEvent'] === 0 && !empty($matches)) {
                    $allMirrorsAreCanonicals = true;
                    foreach ($matches as $m) {
                        $mirNo = $m->matchNo + 1;
                        if (!isset($allPhaseCanonicalsPerEv[$evCode][$mirNo])) {
                            $allMirrorsAreCanonicals = false;
                            break;
                        }
                    }
                    if ($allMirrorsAreCanonicals) {
                        $block->noMirrorMatchNo = true;
                    }
                }

                // Build targetList.
                // For "1 archer per target" (twoPerTarget=false) individual events: each
                // canonical match occupies its own target AND the mirror's target (canonical+1 in iAnseo).
                // For team events: no mirror - each team has its own matchNo in
                // FinSchedule and occupies its canonical target directly.
                $targets = [];
                foreach ($matches as $m) {
                    if ($m->target > 0) {
                        $targets[] = $m->target;
                        if (!$pd['twoPerTarget'] && $pd['teamEvent'] === 0) {
                            // Use the real mirror target if known, otherwise canonical+1
                            $mirTgt = ($m->mirrorTarget > 0) ? $m->mirrorTarget : $m->target + 1;
                            $targets[] = $mirTgt;
                        }
                    }
                }
                $targets = array_values(array_unique($targets));
                sort($targets);
                $block->targetList = $targets;

                // Determine the time slot from the CANONICAL match (matches[0]),
                // not from the first matchNo encountered in the query (ORDER BY GrMatchNo).
                // This avoids reading the schedule of an iAnseo "mirror" match instead of the
                // schedule saved by PlanFinales on the canonical match.
                $canonMatchNo = isset($matches[0]) ? $matches[0]->matchNo : null;
                $sched = ($canonMatchNo !== null) ? ($pd['schedByMatch'][$canonMatchNo] ?? null) : null;
                if (!$sched) {
                    // Fallback: first available schedule for this phase
                    foreach ($pd['schedByMatch'] as $s) { $sched = $s; break; }
                }
                $slotDate = $sched['date'] ?? null;
                $slotTime = $sched['time'] ?? '00:00';
                $slotDur  = $sched['dur']  ?? 30;

                // A block goes into a time slot only if it has a date AND at least one target.
                // Without a target, even with a date, it's invisible on the grid -> not scheduled.
                if ($slotDate !== null && !empty($targets)) {
                    $key = $slotDate . '|' . $slotTime . '|' . $slotDur;
                    if (!isset($slotsMap[$key])) {
                        $slotsMap[$key] = ['date' => $slotDate, 'time' => $slotTime,
                                           'duration' => $slotDur, 'blocks' => [], 'waves' => 1];
                    }

                    // --- 2-wave mode (AB/CD): CD wave identified by the C/D letter ---
                    // (A/B are the 2 sides of the same target under "2 archers per target" - see
                    // pfLetter() - so they do NOT distinguish the wave; only C/D signal the CD wave.)
                    $isWaveCD = fn($m) => ($m->letter === 'C' || $m->letter === 'D');
                    $hasWaveB = !empty(array_filter($matches, $isWaveCD));
                    if ($hasWaveB) {
                        $slotsMap[$key]['waves'] = 2;

                        $matchesA = array_values(array_filter($matches, fn($m) => !$isWaveCD($m)));
                        $matchesB = array_values(array_filter($matches, $isWaveCD));

                        $baseId = $block->id;  // e.g. "phase_ScratchHCO_2"

                        // Wave A sub-block (waveRow=0)
                        if (!empty($matchesA)) {
                            $blockA          = clone $block;
                            $blockA->matches = $matchesA;
                            $tgtsA = [];
                            foreach ($matchesA as $m) {
                                if ($m->target > 0) {
                                    $tgtsA[] = $m->target;
                                    if (!$pd['twoPerTarget'] && $pd['teamEvent'] === 0) {
                                        $tgtsA[] = $m->target + 1;
                                    }
                                }
                            }
                            $blockA->targetList  = array_values(array_unique($tgtsA));
                            sort($blockA->targetList);
                            $blockA->waveRow     = 0;
                            $blockA->baseBlockId = $baseId;
                            $slotsMap[$key]['blocks'][] = $blockA;
                        }

                        // Wave B sub-block (waveRow=1), id suffixed _w1
                        if (!empty($matchesB)) {
                            $blockB          = clone $block;
                            $blockB->id      = $baseId . '_w1';
                            $blockB->matches = $matchesB;
                            $tgtsB = [];
                            foreach ($matchesB as $m) {
                                if ($m->target > 0) {
                                    $tgtsB[] = $m->target;
                                    if (!$pd['twoPerTarget'] && $pd['teamEvent'] === 0) {
                                        $tgtsB[] = ($m->mirrorTarget > 0) ? $m->mirrorTarget : $m->target + 1;
                                    }
                                }
                            }
                            $blockB->targetList  = array_values(array_unique($tgtsB));
                            sort($blockB->targetList);
                            $blockB->waveRow     = 1;
                            $blockB->baseBlockId = $baseId;
                            $slotsMap[$key]['blocks'][] = $blockB;
                        }
                    } else {
                        // Normal single-wave mode
                        $slotsMap[$key]['blocks'][] = $block;
                    }
                } else {
                    if (!empty($matches)) $this->unscheduled[] = $block;
                }

                // --- Sub-blocks for split matches ---
                foreach ($splitPairs as $sp) {
                    $sm          = $sp['match'];
                    $mi          = $sp['mirrorInfo'];
                    $canonSched  = $sp['canonSched'];

                    // Canonical sub-block (_s0): pos1 on the canonical target
                    $blockS0             = clone $block;
                    $blockS0->id         = $block->id . '_s0';
                    $blockS0->matches    = [$sm];
                    $blockS0->targetList = [$sm->target];
                    $blockS0->canonOnly  = true;
                    $usedTargets[$sm->target] = true;
                    $keyC = $canonSched['date'] . '|' . $canonSched['time'] . '|' . $canonSched['dur'];
                    if (!isset($slotsMap[$keyC])) {
                        $slotsMap[$keyC] = ['date' => $canonSched['date'], 'time' => $canonSched['time'],
                                            'duration' => $canonSched['dur'], 'blocks' => [], 'waves' => 1];
                    }
                    $slotsMap[$keyC]['blocks'][] = $blockS0;

                    // Mirror sub-block (_s1): pos2 on the mirror target
                    $blockS1             = clone $block;
                    $blockS1->id         = $block->id . '_s1';
                    $blockS1->matches    = [$sm];
                    $blockS1->targetList = [$mi['target']];
                    $blockS1->mirrorOnly = true;
                    $usedTargets[$mi['target']] = true;
                    if ($mi['date']) {
                        $keyM = $mi['date'] . '|' . $mi['time'] . '|' . $mi['dur'];
                        if (!isset($slotsMap[$keyM])) {
                            $slotsMap[$keyM] = ['date' => $mi['date'], 'time' => $mi['time'],
                                                'duration' => $mi['dur'], 'blocks' => [], 'waves' => 1];
                        }
                        $slotsMap[$keyM]['blocks'][] = $blockS1;
                    } else {
                        $this->unscheduled[] = $blockS1;
                    }
                }
            }
        }
    }

    /**
     * Round Robin: one block per round of a pool (event + level + group + round), the unit that
     * iAnseo schedules (Modules/RoundRobin/Targets-data.php). The data lives in RoundRobinMatches:
     * 2 rows per match (even matchNo = 1st side, odd = 2nd side), each with its own
     * RrMatchTarget / RrMatchScheduledDate / Time / Length.
     *
     * The block is shaped like an individual phase block so that the existing JS (drag & drop,
     * target spans) works unchanged: "1 per target" pools (RrGrTargetArchers=0) = ×1 (each side on its own
     * target, mirror = adjacent target), "2 per target" pools (RrGrTargetArchers=1) = ×2 (A/B on the same
     * target). The 'rr' key tells the JS and the saver that the data goes to RoundRobinMatches, not FinSchedule.
     * Pools with archer waves (RrGrArcherWaves) and byes are left out (not handled here).
     */
    private function buildRrBlocks(array &$slotsMap, array &$usedTargets)
    {
        $tId = intval($this->tour->id);
        $sql = "SELECT m1.RrMatchTeam AS Team, m1.RrMatchEvent AS Ev, m1.RrMatchLevel AS Lev, m1.RrMatchGroup AS Grp,
                       m1.RrMatchRound AS Rnd, m1.RrMatchMatchNo AS MatchNo,
                       m1.RrMatchTarget AS Tg1, m2.RrMatchTarget AS Tg2,
                       m1.RrMatchScheduledDate AS SchDate, m1.RrMatchScheduledTime AS SchTime,
                       m1.RrMatchScheduledLength AS SchLen,
                       g1.RrGridItem AS Item1, g2.RrGridItem AS Item2,
                       RrLevGroupArchers, RrGrTargetArchers, RrGrArcherWaves,
                       EvEventName, EvProgr,
                       (SELECT COUNT(*) FROM RoundRobinLevel l2 WHERE l2.RrLevTournament=m1.RrMatchTournament
                            AND l2.RrLevTeam=m1.RrMatchTeam AND l2.RrLevEvent=m1.RrMatchEvent AND l2.RrLevLevel>0) AS NumLevels,
                       (SELECT COUNT(*) FROM RoundRobinGroup g3 WHERE g3.RrGrTournament=m1.RrMatchTournament
                            AND g3.RrGrTeam=m1.RrMatchTeam AND g3.RrGrEvent=m1.RrMatchEvent AND g3.RrGrLevel=m1.RrMatchLevel) AS NumGroups
                FROM RoundRobinMatches m1
                INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam
                    AND m2.RrMatchEvent=m1.RrMatchEvent AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup
                    AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
                INNER JOIN RoundRobinGrids g1 ON g1.RrGridTournament=m1.RrMatchTournament AND g1.RrGridTeam=m1.RrMatchTeam
                    AND g1.RrGridEvent=m1.RrMatchEvent AND g1.RrGridLevel=m1.RrMatchLevel AND g1.RrGridGroup=m1.RrMatchGroup
                    AND g1.RrGridRound=m1.RrMatchRound AND g1.RrGridMatchno=m1.RrMatchMatchNo
                INNER JOIN RoundRobinGrids g2 ON g2.RrGridTournament=m2.RrMatchTournament AND g2.RrGridTeam=m2.RrMatchTeam
                    AND g2.RrGridEvent=m2.RrMatchEvent AND g2.RrGridLevel=m2.RrMatchLevel AND g2.RrGridGroup=m2.RrMatchGroup
                    AND g2.RrGridRound=m2.RrMatchRound AND g2.RrGridMatchno=m2.RrMatchMatchNo
                INNER JOIN Events ON EvTournament=m1.RrMatchTournament AND EvCode=m1.RrMatchEvent AND EvTeamEvent=m1.RrMatchTeam AND EvElimType=5
                INNER JOIN RoundRobinLevel ON RrLevTournament=m1.RrMatchTournament AND RrLevTeam=m1.RrMatchTeam
                    AND RrLevEvent=m1.RrMatchEvent AND RrLevLevel=m1.RrMatchLevel
                INNER JOIN RoundRobinGroup ON RrGrTournament=m1.RrMatchTournament AND RrGrTeam=m1.RrMatchTeam
                    AND RrGrEvent=m1.RrMatchEvent AND RrGrLevel=m1.RrMatchLevel AND RrGrGroup=m1.RrMatchGroup
                WHERE m1.RrMatchTournament=$tId AND m1.RrMatchLevel>0 AND m1.RrMatchMatchNo%2=0
                ORDER BY EvProgr, m1.RrMatchTeam, m1.RrMatchEvent, m1.RrMatchLevel, m1.RrMatchGroup, m1.RrMatchRound, m1.RrMatchMatchNo";
        $rs = safe_r_sql($sql);

        // [blockKey] => ['info'=>..., 'bySched'=>[schedKey => ['sched'=>..., 'matches'=>[PF_Match...]]]]
        $rounds = [];
        while ($r = safe_fetch($rs)) {
            if (intval($r->RrGrArcherWaves) > 0) continue;                        // pools with waves: not handled
            $nArch = intval($r->RrLevGroupArchers);
            if ($nArch > 0 && (intval($r->Item1) > $nArch || intval($r->Item2) > $nArch)) continue;   // bye: nothing to schedule

            $team  = intval($r->Team);
            $lev   = intval($r->Lev);
            $grp   = intval($r->Grp);
            $rnd   = intval($r->Rnd);
            $key   = $team . '|' . $r->Ev . '|' . $lev . '|' . $grp . '|' . $rnd;
            if (!isset($rounds[$key])) {
                $rounds[$key] = [
                    'team' => $team, 'ev' => $r->Ev, 'lev' => $lev, 'grp' => $grp, 'rnd' => $rnd,
                    'label' => $r->EvEventName, 'two' => intval($r->RrGrTargetArchers) > 0,
                    'multiLev' => intval($r->NumLevels) > 1, 'multiGrp' => intval($r->NumGroups) > 1,
                    'bySched' => [],
                ];
            }
            $hasDate = $r->SchDate && substr($r->SchDate, 0, 4) !== '0000';
            $sk = $hasDate ? ($r->SchDate . '|' . mb_substr($r->SchTime, 0, 5) . '|' . (intval($r->SchLen) ?: 30)) : '';
            if (!isset($rounds[$key]['bySched'][$sk])) {
                $rounds[$key]['bySched'][$sk] = [
                    'date' => $hasDate ? $r->SchDate : null,
                    'time' => mb_substr($r->SchTime, 0, 5),
                    'dur'  => intval($r->SchLen) ?: 30,
                    'matches' => [],
                ];
            }
            $m = new PF_Match();
            $m->matchNo = intval($r->MatchNo);
            $m->pos1    = intval($r->Item1);
            $m->pos2    = intval($r->Item2);
            $m->target  = intval($r->Tg1);
            $t2         = intval($r->Tg2);
            $m->mirrorTarget = ($rounds[$key]['two'] || $m->target <= 0) ? 0 : $t2;
            $m->letter  = '';
            $rounds[$key]['bySched'][$sk]['matches'][] = $m;
        }

        foreach ($rounds as $rd) {
            $multi = count($rd['bySched']) > 1;
            $i = 0;
            foreach ($rd['bySched'] as $sk => $bs) {
                $i++;
                $matches = $bs['matches'];
                $name = get_text('Round#', 'Tournament', $rd['rnd']);
                if ($rd['multiGrp']) $name = get_text('GroupNumShort', 'RoundRobin', $rd['grp']) . ' ' . $name;
                if ($rd['multiLev']) $name = get_text('LevelNumShort', 'RoundRobin', $rd['lev']) . ' ' . $name;

                $block = new PF_Block();
                $block->id         = 'rr_' . $rd['team'] . '_' . $rd['ev'] . '_' . $rd['lev'] . '_' . $rd['grp'] . '_' . $rd['rnd'] . ($multi ? '_k' . $i : '');
                $block->type       = 'phase';
                $block->teamEvent  = $rd['team'];
                $block->event      = $rd['ev'];
                $block->eventLabel = $rd['label'];
                // Fake phase number: very high, and decreasing with the level/round so that the rounds sort in
                // chronological order, always before the bracket phases (the JS treats a larger phase as earlier)
                // and without ever matching the "prerequisite" phase of a real bracket phase.
                $block->phase      = 100000 - ($rd['lev'] * 1000 + $rd['grp'] * 100 + $rd['rnd']);
                $block->phaseName  = $name;
                $block->color      = $this->getEventColor($rd['ev'], (bool)$rd['team']);
                $block->matches    = $matches;
                $block->twoPerTarget = $rd['two'];
                $block->rr         = ['level' => $rd['lev'], 'group' => $rd['grp'], 'round' => $rd['rnd']];

                $targets = [];
                foreach ($matches as $m) {
                    if ($m->target > 0) {
                        $targets[] = $m->target;
                        if (!$rd['two']) $targets[] = ($m->mirrorTarget > 0) ? $m->mirrorTarget : $m->target + 1;
                    }
                }
                $targets = array_values(array_unique($targets));
                sort($targets);
                $block->targetList = $targets;
                foreach ($targets as $t) { $usedTargets[$t] = true; }

                // Same rule as the phases: in the grid only with a date AND at least one target
                if ($bs['date'] !== null && !empty($targets)) {
                    $k = $bs['date'] . '|' . $bs['time'] . '|' . $bs['dur'];
                    if (!isset($slotsMap[$k])) {
                        $slotsMap[$k] = ['date' => $bs['date'], 'time' => $bs['time'],
                                         'duration' => $bs['dur'], 'blocks' => [], 'waves' => 1];
                    }
                    $slotsMap[$k]['blocks'][] = $block;
                } else {
                    $this->unscheduled[] = $block;
                }
            }
        }
    }

    private function formatPhaseName(int $phase): string
    {
        switch ($phase) {
            case 0:  return get_text('MedalGold');;
            case 1:  return get_text('MedalBronze');
            case 2:  return '1/2';
            case 4:  return '1/4';
            case 8:  return '1/8';
            case 16: return '1/16';
            case 24: return '1/24';
            case 32: return '1/32';
            case 48: return '1/48';
            case 64: return '1/64';
            default: return '1/' . $phase;
        }
    }


    // --- List of available events (for the training selector) ---
    public function getAvailableEvents(): array
    {
        $rs = safe_r_sql("SELECT EvCode, EvEventName, EvTeamEvent
                          FROM Events
                          WHERE EvTournament=" . intval($this->tour->id) . "
                          ORDER BY EvProgr, EvCode");
        $events = [];
        while ($r = safe_fetch($rs)) {
            $events[] = [
                'code'      => $r->EvCode,
                'label'     => get_text($r->EvEventName, '', '', true),
                'teamEvent' => intval($r->EvTeamEvent),
            ];
        }
        return $events;
    }

    // --- JSON export for the JS front-end ---
    public function toJson(): array
    {
        $result = [
            'tourName'    => $this->tour->name,
            'dateRange'   => $this->tour->startDate . ' — ' . $this->tour->endDate,
            'targets'     => $this->targets,
            'events'      => $this->getAvailableEvents(),
            'slots'       => [],
            'unscheduled' => [],
        ];

        foreach ($this->slots as $slot) {
            $sd = [
                'id'       => $slot->id,
                'date'     => $slot->date,
                'time'     => $slot->time,
                'duration' => $slot->duration,
                'waves'    => $slot->waves,
                'blocks'   => [],
            ];
            foreach ($slot->blocks as $block) {
                $sd['blocks'][] = $this->blockToArray($block);
            }
            $result['slots'][] = $sd;
        }

        foreach ($this->unscheduled as $block) {
            $result['unscheduled'][] = $this->blockToArray($block);
        }

        return $result;
    }

    private function blockToArray(PF_Block $block): array
    {
        $arr = [
            'id'           => $block->id,
            'type'         => $block->type,
            'teamEvent'    => $block->teamEvent,
            'event'        => $block->event,
            'eventLabel'   => get_text($block->eventLabel, '', '', true),
            'color'        => $block->color,
            'targetList'   => array_values($block->targetList),
            'waveRow'      => $block->waveRow,
            'twoPerTarget' => $block->twoPerTarget,
        ];
        // baseBlockId: emitted only for blocks in 2-wave mode (A and _w1).
        // pfFetchBlock uses it to group wave siblings together.
        if ($block->baseBlockId !== '') {
            $arr['baseBlockId'] = $block->baseBlockId;
        }
        // Half-tiles coming from ×1 segmentation: flags passed to the JS so
        // the save step knows what to write (canonical only / mirror only).
        if ($block->canonOnly)  $arr['_canonOnly']  = true;
        if ($block->mirrorOnly) $arr['_mirrorOnly'] = true;
        // ×1 block with no real mirror (e.g. Bronze: mirrorNo=matchNo+1 is the Semis canonical).
        // The JS disables the ⊕ segmentation button for these blocks.
        if (!empty($block->noMirrorMatchNo)) $arr['noMirrorMatchNo'] = true;
        // Round Robin round block: data lives in RoundRobinMatches (see buildRrBlocks / PF_Saver::saveRrBlock)
        if ($block->rr) $arr['rr'] = $block->rr;

        if ($block->type === 'phase') {
            $arr['phase']     = $block->phase;
            $arr['phaseName'] = $block->phaseName;
            $arr['matches']   = array_map(fn($m) => [
                'matchNo' => $m->matchNo,
                'pos1'    => $m->pos1,
                'pos2'        => $m->pos2,
                'target'      => $m->target,
                'mirrorTarget'=> $m->mirrorTarget ?: null,
            ], $block->matches);
        } else {
            $arr['fwKey'] = $block->fwKey;
        }

        return $arr;
    }
}

// ---------------------------------------------------------------
// PF_Saver: saves the plan back to FinSchedule + FinWarmup
// ---------------------------------------------------------------
class PF_Saver
{
    private $tId;

    public function __construct(int $tId)
    {
        $this->tId = $tId;
    }

    // Deletes a FinWarmup training session identified by its fwKey
    private function deleteTraining(string $fwKey): void
    {
        $parts = explode('|', $fwKey);
        if (count($parts) < 5) return;
        [$origDate, $origTime, $teamEvent, $event, $matchTime] = $parts;
        safe_w_sql("DELETE FROM FinWarmup
            WHERE FwTournament=" . intval($this->tId) . "
            AND FwDay="       . StrSafe_DB($origDate) . "
            AND FwTime="      . StrSafe_DB($origTime) . "
            AND FwTeamEvent=" . intval($teamEvent) . "
            AND FwEvent="     . StrSafe_DB($event) . "
            AND FwMatchTime=" . StrSafe_DB($matchTime));
    }

    private function freeByeTargets(string $evCode, int $phase, int $teamEvent): void
    {
        $evSafe = StrSafe_DB($evCode);
        $rs = safe_r_sql("SELECT g.GrMatchNo, g.GrPosition, g.GrPosition2, e.EvFinalFirstPhase
                          FROM Grids g
                          INNER JOIN Events e ON e.EvCode=$evSafe AND e.EvTeamEvent=" . intval($teamEvent) . "
                              AND e.EvTournament=" . intval($this->tId) . "
                          WHERE g.GrPhase=" . intval($phase));
        $rows  = [];
        $start = 0;
        while ($r = safe_fetch($rs)) {
            $start  = intval($r->EvFinalFirstPhase);
            $rows[] = [intval($r->GrMatchNo), $phase, intval($r->GrPosition), intval($r->GrPosition2)];
        }
        $byes = PF_AutoPlanner::byeMatchNos($start, $rows);
        if (!$byes) return;
        safe_w_sql("UPDATE FinSchedule SET FSTarget='', FsLetter=''
                    WHERE FSTournament=" . intval($this->tId) . "
                    AND FSTeamEvent=" . intval($teamEvent) . "
                    AND FSEvent=$evSafe AND FSMatchNo IN (" . implode(',', array_keys($byes)) . ")");
    }

    public function save(array $data): array
    {
        $errors = [];
        $plan   = new PF_Plan($this->tId);

        // --- Delete trainings flagged as deleted client-side ---
        foreach ($data['deletedTrainings'] ?? [] as $fwKey) {
            if (is_string($fwKey) && $fwKey !== '') {
                $this->deleteTraining($fwKey);
            }
        }

        // Update EvFinalAthTarget in the database for each phase whose twoPerTarget changed
        $athUpdates = [];  // [evCode => [e => bool]]
        $allBlocks  = [];
        foreach ($data['slots'] ?? [] as $slot) {
            foreach ($slot['blocks'] ?? [] as $b) { $allBlocks[] = $b; }
        }
        foreach ($data['unscheduled'] ?? [] as $b) { $allBlocks[] = $b; }
        foreach ($allBlocks as $b) {
            if (($b['type'] ?? '') !== 'phase') continue;
            if (!empty($b['rr'])) continue;   // Round Robin round: not a bracket phase (see saveRrBlock)
            $evCode = $b['event'] ?? '';
            $phase  = intval($b['phase'] ?? 0);
            $e = ($phase <= 1) ? $phase : (int)floor(log($phase, 2)) + 1;
            $athUpdates[$evCode][$e] = (bool)($b['twoPerTarget'] ?? true);
        }
        foreach ($athUpdates as $evCode => $bits) {
            $evCodeSafe = StrSafe_DB($evCode);
            foreach ($bits as $e => $twoPerTarget) {
                $bit = 1 << $e;
                if ($twoPerTarget) {
                    safe_w_sql("UPDATE Events SET EvFinalAthTarget = EvFinalAthTarget | " . intval($bit) .
                               " WHERE EvCode=$evCodeSafe AND EvTournament=" . intval($this->tId));
                } else {
                    $clearMask = 0xFF & ~$bit;
                    safe_w_sql("UPDATE Events SET EvFinalAthTarget = EvFinalAthTarget & " . intval($clearMask) .
                               " WHERE EvCode=$evCodeSafe AND EvTournament=" . intval($this->tId));
                }
            }
        }

        // --- Pre-scan: collect all canonical matchNos per (event, teamEvent, phase) ---
        // Lets us delete the iAnseo "mirror" matchNos (non-canonical partners)
        // without touching the canonical matchNos of other sub-blocks (e.g. wave A vs wave B).
        $phaseCanonicals = [];  // ['evCode|te|phase'] => ['evCode','te','phase','canonicals'=[]]
        foreach ($data['slots'] ?? [] as $slot) {
            foreach ($slot['blocks'] ?? [] as $block) {
                if (($block['type'] ?? '') !== 'phase') continue;
                if (!empty($block['rr'])) continue;   // Round Robin round: handled by saveRrBlock
                $k = $block['event'] . '|' . intval($block['teamEvent']) . '|' . intval($block['phase'] ?? 0);
                if (!isset($phaseCanonicals[$k])) {
                    $phaseCanonicals[$k] = [
                        'evCode'     => $block['event'],
                        'teamEvent'  => intval($block['teamEvent']),
                        'phase'      => intval($block['phase'] ?? 0),
                        'canonicals' => [],
                    ];
                }
                foreach ($block['matches'] ?? [] as $m) {
                    $phaseCanonicals[$k]['canonicals'][] = intval($m['matchNo']);
                }
            }
        }
        // Unscheduled blocks -> no canonical left -> all their matchNos will be deleted
        foreach ($data['unscheduled'] ?? [] as $block) {
            if (($block['type'] ?? '') !== 'phase') continue;
            if (!empty($block['rr'])) continue;   // Round Robin round: handled by clearRrBlock
            $k = $block['event'] . '|' . intval($block['teamEvent']) . '|' . intval($block['phase'] ?? 0);
            if (!isset($phaseCanonicals[$k])) {
                $phaseCanonicals[$k] = [
                    'evCode'     => $block['event'],
                    'teamEvent'  => intval($block['teamEvent']),
                    'phase'      => intval($block['phase'] ?? 0),
                    'canonicals' => [],
                ];
            }
            // canonicals stays [] -> all matchNos of the phase will be erased
        }

        // --- Delete ALL matchNos for UNSCHEDULED phases (canonicals=[]) ---
        // For scheduled phases, saveBlock itself handles the mirrors
        // (DELETE or UPSERT depending on "1 archer per target" vs "2 archers per target").
        foreach ($phaseCanonicals as $info) {
            if (!empty($info['canonicals'])) continue;  // scheduled phase -> handled in saveBlock
            $evCodeSafe  = StrSafe_DB($info['evCode']);
            $allMatchNos = $this->getPhaseMatchNos($evCodeSafe, $info['phase'], $info['teamEvent']);
            foreach ($allMatchNos as $mn) {
                safe_w_sql("DELETE FROM FinSchedule
                    WHERE FSTournament=" . intval($this->tId) . "
                    AND FSEvent=$evCodeSafe AND FSMatchNo=" . intval($mn));
            }
        }

        // --- Non-existent matches of the placed phases must not keep a target ---
        foreach ($phaseCanonicals as $info) {
            if (empty($info['canonicals'])) continue;
            $this->freeByeTargets($info['evCode'], $info['phase'], $info['teamEvent']);
        }

        // --- Process scheduled blocks (DELETE+INSERT of the canonical matchNos) ---
        foreach ($data['slots'] ?? [] as $slot) {
            $date  = $slot['date']     ?? '';
            $time  = $slot['time']     ?? '';
            $dur   = intval($slot['duration'] ?? 30);
            $waves = intval($slot['waves']    ?? 1);
            foreach ($slot['blocks'] ?? [] as $block) {
                if (!empty($block['rr'])) {
                    $this->saveRrBlock($block, $date, $time, $dur, $errors);
                    continue;
                }
                $this->saveBlock($block, $date, $time, $dur, $waves, $errors, $phaseCanonicals);
            }
        }

        // --- Clean up unscheduled blocks (delete the remaining canonical matchNos) ---
        foreach ($data['unscheduled'] ?? [] as $block) {
            if (!empty($block['rr'])) {
                $this->clearRrBlock($block, $errors);
                continue;
            }
            if ($block['type'] === 'phase') {
                $this->clearPhase($block, $errors);
            }
        }

        return $errors;
    }

    /**
     * Returns every GrMatchNo associated with a phase (event + GrPhase),
     * going through Finals (individual) or TeamFinals (team).
     * Used to identify the iAnseo "mirror" matchNos to clean up.
     */
    private function getPhaseMatchNos(string $evCodeSafe, int $phase, int $teamEvent): array
    {
        if ($teamEvent === 1) {
            $sql = "SELECT DISTINCT g.GrMatchNo
                    FROM Grids g
                    INNER JOIN TeamFinals tf ON tf.TFMatchNo = g.GrMatchNo
                        AND tf.TFTournament=" . intval($this->tId) . "
                        AND tf.TFEvent=$evCodeSafe
                    WHERE g.GrPhase=$phase";
        } else {
            $sql = "SELECT DISTINCT g.GrMatchNo
                    FROM Grids g
                    INNER JOIN Finals f ON f.FinMatchNo = g.GrMatchNo
                        AND f.FinTournament=" . intval($this->tId) . "
                        AND f.FinEvent=$evCodeSafe
                    WHERE g.GrPhase=$phase";
        }
        $rs  = safe_r_sql($sql);
        $nos = [];
        while ($r = safe_fetch($rs)) { $nos[] = intval($r->GrMatchNo); }
        return $nos;
    }

    // FsLetter letter (excluding the target padding, added by SetTargetDbAssign) based on the
    // official iAnseo bits EvFinalAthTarget (twoPerTarget) and EvMatchMultipleMatches (waves),
    // same logic as SetTargetDb() in Final/LibFinals.php.
    private function pfLetter(bool $twoPerTarget, int $waves, int $waveRow, bool $isMirror): string
    {
        if ($waves <= 1) {
            if (!$twoPerTarget) return '';         // 1 archer/target, 1 wave: no letter
            return $isMirror ? 'B' : 'A';          // 2 archers/target, 1 wave: A/B
        }
        $base = ($waveRow > 0) ? 'C' : 'A';        // "CD" wave -> C, "AB" wave -> A
        if (!$twoPerTarget) {
            return $base;                          // 1 archer/target, 2 waves: same letter on both sides
        }
        if (!$isMirror) return $base;
        return $base === 'A' ? 'B' : 'D';          // 2 archers/target, 2 waves: A/B or C/D
    }

    // Compacts a list of targets into an "a-b,c-c,d-e" string, the native format of FinWarmup.FwTargets
    // (the one expected by Fun_Scheduler.php and displayed as-is in Final/ManTraining.php, whose
    // decodeRange() renders even a single target "n" as "n-n"): consecutive numbers
    // are merged into an "a-b" range, a single target becomes "n-n".
    private function compressTargetRanges(array $targets): string
    {
        $targets = array_values(array_unique(array_map('intval', $targets)));
        sort($targets);
        $ranges = [];
        $start = null;
        $prev = null;
        foreach ($targets as $t) {
            if ($start === null) {
                $start = $t;
                $prev = $t;
                continue;
            }
            if ($t === $prev + 1) {
                $prev = $t;
                continue;
            }
            $ranges[] = "$start-$prev";
            $start = $t;
            $prev = $t;
        }
        if ($start !== null) {
            $ranges[] = "$start-$prev";
        }
        return implode(',', $ranges);
    }

    // Writes/updates the schedule row (date/time/duration) of a matchNo, then delegates
    // the target number + letter to the official iAnseo function SetTargetDbAssign()
    // (Final/LibFinals.php), which applies the TargetNoPadding padding and the
    // "target+letter" FSLetter format expected by the iAnseo grids and the ISK-NG API.
    private function writeMatchSchedule(string $evRaw, string $evQuoted, int $team, int $matchNo, int $target, string $letter, string $dateSql, string $timeSql, int $dur): void
    {
        safe_w_sql("DELETE FROM FinSchedule
            WHERE FSTournament=" . intval($this->tId) . "
            AND FSEvent=$evQuoted AND FSMatchNo=$matchNo");
        safe_w_sql("INSERT INTO FinSchedule
            (FSTournament,FSEvent,FSMatchNo,FSTeamEvent,FSScheduledDate,FSScheduledTime,FSScheduledLen)
            VALUES(" . intval($this->tId) . ",$evQuoted,$matchNo,$team,$dateSql,$timeSql," . intval($dur) . ")");
        SetTargetDbAssign($evRaw, $team, $matchNo, $target, $letter);
    }

    private function saveBlock(array $block, string $date, string $time, int $dur, int $waves, array &$errors, array $phaseCanonicals = [])
    {
        if ($block['type'] === 'phase') {
            $evCode       = StrSafe_DB($block['event']);
            $evCodeRaw    = $block['event'];
            $teamEvent    = intval($block['teamEvent']);
            $dateSql      = StrSafe_DB($date);
            $timeSql      = StrSafe_DB($time . ':00');
            $waveRow      = intval($block['waveRow'] ?? 0);
            $twoPerTarget = (bool)($block['twoPerTarget'] ?? true);

            $isCanonOnly  = !empty($block['_canonOnly']);
            $isMirrorOnly = !empty($block['_mirrorOnly']);

            if ($isMirrorOnly) {
                // Mirror half-tile (segmentation specific to PlanFinales, with no official equivalent):
                // save ONLY the mirror matchNo (canonical+1), at the target of
                // canonical+1 in this time slot. The canonical N is not touched here (handled
                // by the _s0/_canonOnly half-tile).
                //
                // Safety net: if noMirrorMatchNo=true (e.g. Bronze whose mirrorNo = Semis canonical),
                // write nothing - there is no separate mirror FinSchedule row for this match.
                if (!empty($block['noMirrorMatchNo'])) {
                    return;
                }
                $letter = $this->pfLetter($twoPerTarget, $waves, $waveRow, true);
                foreach ($block['matches'] ?? [] as $match) {
                    $matchNo      = intval($match['matchNo']);
                    $mirrorNo     = $matchNo + 1;
                    $canonTarget  = intval($match['target']);
                    $mirrorTarget = intval($block['targetList'][0] ?? 0)
                                    ?: ($canonTarget > 0 ? $canonTarget + 1 : 0);
                    $this->writeMatchSchedule($evCodeRaw, $evCode, $teamEvent, $mirrorNo, $mirrorTarget, $letter, $dateSql, $timeSql, $dur);
                }
            } else {
                $canonLetter = $this->pfLetter($twoPerTarget, $waves, $waveRow, false);
                foreach ($block['matches'] ?? [] as $match) {
                    $matchNo = intval($match['matchNo']);
                    $target  = intval($match['target']);
                    $this->writeMatchSchedule($evCodeRaw, $evCode, $teamEvent, $matchNo, $target, $canonLetter, $dateSql, $timeSql, $dur);
                }

                if (!$isCanonOnly) {
                    // --- iAnseo mirrors (matchNo canonical+1) ---
                    // iAnseo convention: even matchNo = canonical, odd matchNo = mirror.
                    // The mirror ALWAYS has its own FinSchedule entry (it's a full archer seat
                    // on the Grids side): at the SAME target as the canonical when
                    // "2 archers per target" (letter A/B or C/D), or at the adjacent target
                    // (canonical+1) when "1 archer per target" (same letter on both sides).
                    //
                    // IMPORTANT (segments): a segmented block produces several sub-blocks sharing the
                    // same event+phase. Each saveBlock call must only handle the mirrors WHOSE CANONICAL
                    // belongs to THIS sub-block - otherwise other sub-blocks' matchNos would be
                    // deleted by mistake when computing mirrorNos = allMatchNos - canonicalNos.
                    // So we use the full set of canonicals for the phase (across all segments
                    // combined) to compute mirrorNos, and only handle the mirrors whose
                    // canonical is in THIS sub-block.
                    $evCodeStr     = $block['event'];
                    $phase         = intval($block['phase'] ?? 0);
                    $allMatchNos   = $this->getPhaseMatchNos(StrSafe_DB($evCodeStr), $phase, $teamEvent);
                    $canonicalNos  = array_map('intval', array_column($block['matches'] ?? [], 'matchNo'));
                    $phaseKey      = $block['event'] . '|' . intval($block['teamEvent']) . '|' . $phase;
                    $allCanonicals = !empty($phaseCanonicals[$phaseKey]['canonicals'])
                                     ? array_map('intval', $phaseCanonicals[$phaseKey]['canonicals'])
                                     : $canonicalNos;
                    $mirrorNos     = array_values(array_diff($allMatchNos, $allCanonicals));

                    if (!empty($mirrorNos)) {
                        $canonicalTargetMap = [];
                        $swappedTargetMap   = [];
                        foreach ($block['matches'] ?? [] as $m) {
                            $canonicalTargetMap[intval($m['matchNo'])] = intval($m['target']);
                            $swappedTargetMap[intval($m['matchNo'])]   = intval($m['mirrorTarget'] ?? 0);
                        }
                        $mirrorLetter = $this->pfLetter($twoPerTarget, $waves, $waveRow, true);
                        foreach ($mirrorNos as $mn) {
                            $canonicalMn = $mn - 1;
                            $canonTgt    = $canonicalTargetMap[$canonicalMn] ?? 0;
                            if ($canonTgt <= 0) continue;
                            $mirrorTarget = $twoPerTarget ? $canonTgt : $canonTgt + 1;
                            $swapped      = $swappedTargetMap[$canonicalMn] ?? 0;
                            if (!$twoPerTarget && $swapped === $canonTgt - 1) $mirrorTarget = $swapped;
                            $this->writeMatchSchedule($evCodeRaw, $evCode, $teamEvent, $mn, $mirrorTarget, $mirrorLetter, $dateSql, $timeSql, $dur);
                        }
                    }
                }
            }

            // Update EvMatchMultipleMatches in Events.
            // Same formula as PhaseDetails-actions.php: mask = max(1, phase x 2).
            // The time slot is in 2-wave mode ($waves > 1) -> set the bit for ALL
            // blocks it contains, regardless of their waveRow or baseBlockId.
            $phase     = intval($block['phase'] ?? 0);
            $phaseMask = max(1, $phase * 2);
            if ($waves > 1) {
                safe_w_sql("UPDATE Events
                    SET EvMatchMultipleMatches = EvMatchMultipleMatches | $phaseMask
                    WHERE EvTournament=" . intval($this->tId) . "
                    AND EvTeamEvent=$teamEvent AND EvCode=$evCode");
            } else {
                safe_w_sql("UPDATE Events
                    SET EvMatchMultipleMatches = EvMatchMultipleMatches & ~$phaseMask
                    WHERE EvTournament=" . intval($this->tId) . "
                    AND EvTeamEvent=$teamEvent AND EvCode=$evCode");
            }
        } elseif ($block['type'] === 'training') {
            $fwKey     = $block['fwKey'] ?? '';
            $targets   = array_map('intval', $block['targetList'] ?? []);
            $targetStr = $this->compressTargetRanges($targets);

            if (!$fwKey) {
                // New block created in PlanFinales -> INSERT
                $evCode    = StrSafe_DB($block['event'] ?? '');
                $teamEvent = intval($block['teamEvent'] ?? 0);
                // Unique FwMatchTime: uses a hash of the current instant to avoid key conflicts
                $matchTime = date('H:i:s', abs(crc32(uniqid('pf', true))) % 86400);
                safe_w_sql("INSERT INTO FinWarmup
                    (FwTournament, FwDay, FwTime, FwDuration, FwTargets, FwTeamEvent, FwEvent, FwMatchTime, FwOptions)
                    VALUES (" . intval($this->tId) . ", " . StrSafe_DB($date) . ",
                    " . StrSafe_DB($time . ':00') . ", " . intval($dur) . ",
                    " . StrSafe_DB($targetStr) . ", $teamEvent, $evCode,
                    " . StrSafe_DB($matchTime) . ", 'PF')");
                return;
            }

            $parts = explode('|', $fwKey);
            if (count($parts) < 5) return;
            [$origDate, $origTime, $teamEvent, $event, $matchTime] = $parts;

            safe_w_sql("UPDATE FinWarmup SET
                FwDay="     . StrSafe_DB($date) . ",
                FwTime="    . StrSafe_DB($time . ':00') . ",
                FwDuration=" . intval($dur) . ",
                FwTargets=" . StrSafe_DB($targetStr) . "
                WHERE FwTournament=" . intval($this->tId) . "
                AND FwDay="        . StrSafe_DB($origDate) . "
                AND FwTime="       . StrSafe_DB($origTime) . "
                AND FwTeamEvent="  . intval($teamEvent) . "
                AND FwEvent="      . StrSafe_DB($event) . "
                AND FwMatchTime="  . StrSafe_DB($matchTime));
        }
    }

    /**
     * Checks a Round Robin block coming from the client and returns [event(quoted), team, level, group, round]
     * or null (with an error recorded) when it must not be written.
     */
    private function rrBlockKey(array $block, array &$errors): ?array
    {
        $rr    = $block['rr'] ?? [];
        $team  = intval($block['teamEvent'] ?? 0) ? 1 : 0;
        $level = intval($rr['level'] ?? 0);
        $group = intval($rr['group'] ?? 0);
        $round = intval($rr['round'] ?? 0);
        $event = (string)($block['event'] ?? '');
        if ($event === '' || $level < 1 || $group < 1 || $round < 1) return null;
        if (IsBlocked(BIT_BLOCK_ROBIN)) {
            $errors[] = 'Round Robin locked: ' . $event;
            return null;
        }
        // the event must really be a Round Robin event of this tournament
        $rs = safe_r_sql("SELECT 1 FROM Events WHERE EvTournament=" . intval($this->tId)
            . " AND EvTeamEvent=$team AND EvElimType=5 AND EvCode=" . StrSafe_DB($event));
        if (!safe_fetch($rs)) return null;
        return [StrSafe_DB($event), $team, $level, $group, $round];
    }

    /**
     * Round Robin round: writes date/time/length + targets in RoundRobinMatches (the same columns the standard
     * iAnseo page Modules/RoundRobin/Targets.php edits). Each match = 2 rows: matchNo (even) and matchNo+1.
     * "1 per target": the 2nd side is on the adjacent target (or its known mirror target); "2 per target": same
     * target, letters A/B - like SetRoundRobinTarget() for the 0-0 and 1-0 configurations.
     */
    private function saveRrBlock(array $block, string $date, string $time, int $dur, array &$errors): void
    {
        $k = $this->rrBlockKey($block, $errors);
        if (!$k) return;
        [$ev, $team, $level, $group, $round] = $k;
        $two     = (bool)($block['twoPerTarget'] ?? false);
        $dateSql = StrSafe_DB($date);
        $timeSql = StrSafe_DB($time . ':00');
        $where   = "RrMatchTournament=" . intval($this->tId) . " AND RrMatchTeam=$team AND RrMatchEvent=$ev
                    AND RrMatchLevel=$level AND RrMatchGroup=$group AND RrMatchRound=$round";
        // Padding width: keep the one already stored for this event (data may have been entered with another
        // width than the current TargetNoPadding); the standard width only when no target is stored yet.
        $width = TargetNoPadding;
        $rsW = safe_r_sql("SELECT RrMatchTarget FROM RoundRobinMatches
            WHERE RrMatchTournament=" . intval($this->tId) . " AND RrMatchTeam=$team AND RrMatchEvent=$ev AND RrMatchTarget<>'' LIMIT 1");
        if ($rW = safe_fetch($rsW)) {
            $digits = strlen(preg_replace('/\D/', '', $rW->RrMatchTarget));
            if ($digits > 0) $width = $digits;
        }
        $pad = function (int $t, string $letter) use ($width): string {
            return $t > 0 ? str_pad((string)$t, $width, '0', STR_PAD_LEFT) . $letter : '';
        };
        foreach ($block['matches'] ?? [] as $match) {
            $no = intval($match['matchNo'] ?? -1);
            if ($no < 0 || $no % 2) continue;
            $t1 = intval($match['target'] ?? 0);
            if ($two) {
                $t2 = $t1;
            } else {
                $mt = intval($match['mirrorTarget'] ?? 0);
                $t2 = $t1 > 0 ? ($mt > 0 ? $mt : $t1 + 1) : 0;
            }
            $tg1 = $pad($t1, $two ? 'A' : '');
            $tg2 = $pad($t2, $two ? 'B' : '');
            safe_w_sql("UPDATE RoundRobinMatches SET RrMatchTarget=" . StrSafe_DB($tg1) . ",
                RrMatchScheduledDate=$dateSql, RrMatchScheduledTime=$timeSql, RrMatchScheduledLength=" . intval($dur) . "
                WHERE $where AND RrMatchMatchNo=$no");
            safe_w_sql("UPDATE RoundRobinMatches SET RrMatchTarget=" . StrSafe_DB($tg2) . ",
                RrMatchScheduledDate=$dateSql, RrMatchScheduledTime=$timeSql, RrMatchScheduledLength=" . intval($dur) . "
                WHERE $where AND RrMatchMatchNo=" . ($no + 1));
        }
    }

    /**
     * Round Robin round taken off the grid: only the targets are cleared. The date/time/length of the match are
     * kept (they are also set from the Round Robin pages, where a round can be timed before any target is chosen).
     */
    private function clearRrBlock(array $block, array &$errors): void
    {
        $k = $this->rrBlockKey($block, $errors);
        if (!$k) return;
        [$ev, $team, $level, $group, $round] = $k;
        $nos = [];
        foreach ($block['matches'] ?? [] as $match) {
            $no = intval($match['matchNo'] ?? -1);
            if ($no >= 0 && $no % 2 === 0) { $nos[] = $no; $nos[] = $no + 1; }
        }
        if (!$nos) return;
        safe_w_sql("UPDATE RoundRobinMatches SET RrMatchTarget=''
            WHERE RrMatchTournament=" . intval($this->tId) . " AND RrMatchTeam=$team AND RrMatchEvent=$ev
            AND RrMatchLevel=$level AND RrMatchGroup=$group AND RrMatchRound=$round
            AND RrMatchTarget<>'' AND RrMatchMatchNo IN (" . implode(',', $nos) . ")");
    }

    private function clearPhase(array $block, array &$errors)
    {
        $evCode    = StrSafe_DB($block['event']);
        $teamEvent = intval($block['teamEvent']);
        foreach ($block['matches'] ?? [] as $match) {
            $matchNo = intval($match['matchNo']);
            // Delete ALL records (including FSTeamEvent=NULL duplicates)
            // for this match. An unscheduled match doesn't need a record
            // in FinSchedule (PlanFinales uses a LEFT JOIN).
            safe_w_sql("DELETE FROM FinSchedule
                WHERE FSTournament=" . intval($this->tId) . "
                AND FSEvent=$evCode AND FSMatchNo=$matchNo");
        }

        // Unscheduled phase -> clear the EvMatchMultipleMatches bit
        $phase     = intval($block['phase'] ?? 0);
        $phaseMask = max(1, $phase * 2);
        safe_w_sql("UPDATE Events
            SET EvMatchMultipleMatches = EvMatchMultipleMatches & ~$phaseMask
            WHERE EvTournament=" . intval($this->tId) . "
            AND EvTeamEvent=$teamEvent AND EvCode=$evCode");
    }
}
