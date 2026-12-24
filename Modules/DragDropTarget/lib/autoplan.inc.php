<?php
/**
 * Automatic placement of the final phases (Final target plan).
 *
 * The engine is independent from the UI: it reads events/matches from the database, computes a plan
 * and returns it (a) in the "slots/blocks" format of PF_Plan::toJson() (so the editor can load it and
 * PF_Saver can save it) and (b) as cells for the preview.
 *
 * Vocabulary:
 *  - phase    : GrPhase iAnseo (16,8,4,2 = 1/16..1/2 ; 1 = bronze ; 0 = or)
 *  - level    : max(phase,1) -> bronze and gold are at the same "level" (finals)
 *  - node     : set of matches of the same phase and the same group of categories
 *               (e.g. S1HCL + S1FCL), placed together, side by side, on the same slot
 *  - largeur  : number of targets used. 2 archers/target = 1 target per match;
 *               1 archer/target = 2 targets (canonical + mirror) per match
 */

class PF_AutoPlanner
{
    public $tId;
    public $opt;
    public $events   = [];   // [teamEvent|code] => info
    public $nodes    = [];   // id => node
    public $occ      = [];   // target => [[from,to],...] (minutes since midnight)
    public $baseOcc  = [];   // occupancy outside the nodes (breaks, other events)
    public $warnings = [];
    private $nextId  = 1;

    // -------------------------------------------------------------------------
    public function __construct(int $tId, array $opt)
    {
        $this->tId = $tId;
        $d = [
            'date'      => '',
            'start'     => '09:00',
            'targets'   => 16,
            // durations per type (individual / team)
            'ind'  => ['match' => 30, 'warm' => 5],
            'team' => ['match' => 30, 'warm' => 15],
            // 3 blocks played one after the other: each has its own events and structure.
            // Thresholds (archers per target, waves): individuals only (teams are always 1 team/target, 1 wave).
            'blocks' => [
                'team'  => ['events' => [], 'structure' => 'flow'],
                'young' => ['events' => [], 'structure' => 'flow',  'oneArcher' => 2, 'oneWave' => 4],
                'adult' => ['events' => [], 'structure' => 'grand', 'oneArcher' => 2, 'oneWave' => 4],
            ],
            'order'         => ['team', 'young', 'adult'],
            'pauses'        => [],       // [['at' => 'HH:MM', 'dur' => minutes], ...]
            'warmThreshold' => 30,
            'mix'           => false,    // mix Young and Adult (outside finals) to fill the gaps
            'center'        => true,     // centre the matches of each round on the shooting line
            'syncYoung'     => true,    // Young: the same phase of all categories is played in the same round
            'tighten'       => true,    // bring the phases of a bracket closer together (1/2 -> finals...) to reduce the wait
            'align'         => true,     // align the same phase of a block's categories on the same row
            'strategy'      => 0,        // priority rule between ready phases (see priorityKey)
            'respectOthers' => true,
        ];
        $order = $opt['order'] ?? null;
        $pauses = $opt['pauses'] ?? [];
        unset($opt['order'], $opt['pauses']);
        $opt = array_replace_recursive($d, $opt);
        foreach (['ind', 'team'] as $k) {
            $opt[$k]['match'] = max(1, intval($opt[$k]['match']));
            $opt[$k]['warm']  = max(0, intval($opt[$k]['warm']));
        }
        foreach (self::BLOCKS as $b) {
            $bl = &$opt['blocks'][$b];
            $bl['events']    = array_values(array_map('strval', (array)$bl['events']));
            $bl['structure'] = ($bl['structure'] === 'grand') ? 'grand' : 'flow';
            $bl['oneArcher'] = intval($bl['oneArcher'] ?? 0);
            $bl['oneWave']   = intval($bl['oneWave'] ?? 9999);
            unset($bl);
        }
        // order of the blocks: valid permutation of the 3 blocks
        $ord = [];
        foreach ((array)$order as $b) if (in_array($b, self::BLOCKS, true) && !in_array($b, $ord, true)) $ord[] = $b;
        foreach (self::BLOCKS as $b) if (!in_array($b, $ord, true)) $ord[] = $b;
        $opt['order'] = $ord;
        $opt['pauses'] = [];
        foreach ((array)$pauses as $pz) {
            $dur = intval($pz['dur'] ?? 0);
            if ($dur > 0 && preg_match('/^\d{1,2}:\d{2}/', (string)($pz['at'] ?? ''))) $opt['pauses'][] = ['at' => substr($pz['at'], 0, 5), 'dur' => $dur];
        }
        $opt['mix']   = !empty($opt['mix']);
        $opt['align'] = !empty($opt['align']);
        $opt['tighten'] = !empty($opt['tighten']);
        $opt['syncYoung'] = !empty($opt['syncYoung']);
        $opt['center'] = !empty($opt['center']);
        $opt['strategy']      = intval($opt['strategy']);
        $opt['targets']       = max(2, intval($opt['targets']));
        $opt['warmThreshold'] = max(0, intval($opt['warmThreshold']));
        $this->opt = $opt;
        // selected events: "team|code" => block
        $this->selected = [];
        foreach (self::BLOCKS as $b) foreach ($opt['blocks'][$b]['events'] as $code) {
            $this->selected[($b === 'team' ? 1 : 0) . '|' . $code] = $b;
        }
    }

    public const BLOCKS = ['team', 'young', 'adult'];
    public $selected = [];

    /** Selected event codes, per type: ['ind' => [...], 'team' => [...]] */
    public function selectedCodes(): array
    {
        $out = ['ind' => [], 'team' => []];
        foreach ($this->selected as $k => $b) {
            [$team, $code] = explode('|', $k, 2);
            $out[$team ? 'team' : 'ind'][] = $code;
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Loading the events + the canonical matches per phase
    // -------------------------------------------------------------------------
    public static function groupOf(string $code): array
    {
        // S1HCL -> age S1, genre H, arme CL ; SFBB -> S / F / BB ; U15FCO -> U15 / F / CO
        if (preg_match('/^(U\d+|S\d?|J|V\d?)([FHMWD])([A-Z]{2,})$/', $code, $m)) {
            $age = $m[1];
            $arm = $m[3];
            $young = (bool)preg_match('/^U\d+$/', $age);
            return ['group' => $age . '·' . $arm, 'cohort' => $young ? 'jeunes' : 'adultes'];
        }
        $young = (bool)preg_match('/(^U\d)|(-J$)/', $code);
        return ['group' => $code, 'cohort' => $young ? 'jeunes' : 'adultes'];
    }

    /**
     * Matches that do not exist: one of the two places of the grid is nobody's.
     * Brackets that are not a power of two (1/12, 1/24, 1/48...) are drawn on the
     * next power of two, so the directly qualified archers "meet" empty places in
     * the early rounds. A match is the pair (even matchNo, even + 1).
     * $rows = [[matchNo, phase, GrPosition, GrPosition2], ...] of one event.
     * Returns [matchNo => true] for both sides of each such match.
     */
    public static function byeMatchNos(int $startPhase, array $rows): array
    {
        require_once('Common/Lib/Fun_Phases.inc.php');
        $byes = [];
        foreach ($rows as [$matchNo, $phase, $pos, $pos2]) {
            $exists = useGrPostion2($startPhase, $phase)
                ? $pos2 > 0
                : $pos <= numQualifiedByPhase($startPhase);
            if (!$exists) {
                $byes[$matchNo & ~1] = true;
                $byes[$matchNo | 1]  = true;
            }
        }
        return $byes;
    }

    public function loadEvents(): void
    {
        $rs = safe_r_sql("SELECT EvCode, EvEventName, EvTeamEvent, EvFinalFirstPhase, EvProgr
                          FROM Events WHERE EvTournament=" . $this->tId . " AND EvFinalFirstPhase>0
                          ORDER BY EvTeamEvent, EvProgr, EvCode");
        while ($r = safe_fetch($rs)) {
            $team = intval($r->EvTeamEvent);
            $k = $team . '|' . $r->EvCode;
            $g = self::groupOf($r->EvCode);
            $this->events[$k] = [
                'code' => $r->EvCode, 'team' => $team, 'name' => $r->EvEventName,
                'fp' => intval($r->EvFinalFirstPhase), 'progr' => intval($r->EvProgr),
                'group' => $g['group'], 'cohort' => $g['cohort'],
                'block' => $team ? 'team' : ($g['cohort'] === 'jeunes' ? 'young' : 'adult'),
                'phases' => [],   // phase => [canonical matchNos]
            ];
        }
        foreach ([0 => ['Finals', 'FinEvent', 'FinMatchNo', 'FinTournament'],
                  1 => ['TeamFinals', 'TFEvent', 'TFMatchNo', 'TFTournament']] as $team => $t) {
            [$tab, $fe, $fm, $ft] = $t;
            $rs = safe_r_sql("SELECT DISTINCT $fe ev, g.GrPhase ph, g.GrMatchNo mn,
                                     g.GrPosition pos, g.GrPosition2 pos2
                              FROM $tab x INNER JOIN Grids g ON g.GrMatchNo=x.$fm
                              WHERE x.$ft=" . $this->tId . " ORDER BY ev, ph DESC, mn");
            $rows = [];
            while ($r = safe_fetch($rs)) {
                $k = $team . '|' . $r->ev;
                if (!isset($this->events[$k])) continue;
                $rows[$k][] = [intval($r->mn), intval($r->ph), intval($r->pos), intval($r->pos2)];
            }
            foreach ($rows as $k => $list) {
                $byes = self::byeMatchNos($this->events[$k]['fp'], $list);
                foreach ($list as [$mn, $ph]) {
                    if ($mn % 2 !== 0 || isset($byes[$mn])) continue;   // canonical = even number
                    $this->events[$k]['phases'][$ph][] = $mn;
                }
            }
        }
        // events without a usable bracket
        foreach ($this->events as $k => $e) {
            if (!$e['phases']) unset($this->events[$k]);
            else krsort($this->events[$k]['phases']);
        }
    }

    /** Simplified list for the UI, per block: team / young / adult. */
    public function eventList(): array
    {
        $out = ['team' => [], 'young' => [], 'adult' => []];
        foreach ($this->events as $e) {
            $out[$e['block']][] = [
                'code' => $e['code'], 'name' => $e['name'], 'fp' => $e['fp'],
                'group' => $e['group'],
                'matches' => array_sum(array_map('count', $e['phases'])),
            ];
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Tools
    // -------------------------------------------------------------------------
    private static function level(int $p): int { return max($p, 1); }
    /** Real event key: in "merged medals" mode the keys are "team|code#phase". */
    private static function ekOf(string $k): string { return explode('#', $k)[0]; }
    private static function nodeHasEv(array $n, string $ek): bool
    {
        return isset($n['events'][$ek]) || isset($n['events'][$ek . '#1']) || isset($n['events'][$ek . '#0']);
    }
    private static function toMin(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm) + [0, 0]);
        return $h * 60 + $m;
    }
    private static function toHHMM(int $m): string { return sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60); }

    private function cfg(int $team): array { return $this->opt[$team ? 'team' : 'ind']; }
    private function twoPerTarget(string $block, int $phase): bool
    {
        if ($block === 'team') return false;             // teams: always 1 team per target (1/4 = 4 matches = 8 targets)
        $thr = $this->opt['blocks'][$block]['oneArcher']; // 0 = never
        return !($thr > 0 && self::level($phase) <= $thr);
    }
    private function wantWaves(string $block, int $phase): int
    {
        if ($block === 'team') return 1;
        $thr = $this->opt['blocks'][$block]['oneWave'];   // 9999 = always 1 wave
        return self::level($phase) > $thr ? 2 : 1;
    }

    private function isFree(int $t, int $a, int $b): bool
    {
        foreach ($this->occ[$t] ?? [] as [$f, $e]) {
            if ($a < $e && $f < $b) return false;
        }
        return true;
    }

    // -------------------------------------------------------------------------
    // Building the nodes
    // -------------------------------------------------------------------------
    /** Creates the nodes (team, group, phase); $phasesOnly = null (all) or a list of filtered levels. */
    private function buildNodes(string $block, bool $withMedals): void
    {
        // grouping
        $buckets = [];   // "team|group|phase" => [evKey => matchNos]
        $order   = [];
        foreach ($this->events as $k => $e) {
            if (($this->selected[$e['team'] . '|' . $e['code']] ?? null) !== $block) continue;
            foreach ($e['phases'] as $p => $mns) {
                if (!$withMedals && $p <= 1) continue;
                if ($withMedals && $p <= 1) {
                    // Rolling mode: bronze and gold of the same event side by side (S1FCL Br, S1FCL Or, S1HCL Br, ...)
                    $bk = $e['team'] . '|' . $e['group'] . '|M';
                    if ($p == 1) {
                        if (!empty($e['phases'][1])) $buckets[$bk][$k . '#1'] = $e['phases'][1];
                        if (!empty($e['phases'][0])) $buckets[$bk][$k . '#0'] = $e['phases'][0];
                    }
                    $order[$bk] = $order[$bk] ?? ($e['team'] * 100000 + $e['progr']);
                    continue;
                }
                $bk = $e['team'] . '|' . $e['group'] . '|' . $p;
                $buckets[$bk][$k] = $mns;
                $order[$bk] = $order[$bk] ?? ($e['team'] * 100000 + $e['progr']);
            }
        }
        $byEvPhase = [];   // "evKey|phase" => [nodeIds]
        $nodeDefs  = [];
        foreach ($buckets as $bk => $evs) {
            [$team, $group, $p] = explode('|', $bk);
            $team = intval($team); $p = ($p === 'M') ? 1 : intval($p);
            $per   = $this->twoPerTarget($block, $p) ? 1 : 2;
            $waves = $this->wantWaves($block, $p);
            $maxM  = max(array_map('count', $evs));
            if ($maxM < 2) $waves = 1;
            $chunks = $this->chunk($evs, $per, $waves);
            foreach ($chunks as $ci => $ch) {
                $nodeDefs[] = ['team' => $team, 'group' => $group, 'phase' => $p, 'per' => $per,
                               'waves' => $waves, 'events' => $ch, 'chunk' => $ci,
                               'ord' => $order[$bk], 'block' => $block];
            }
        }
        usort($nodeDefs, fn($a, $b) => [$a['team'], $a['ord'], -$a['phase'], $a['chunk']] <=> [$b['team'], $b['ord'], -$b['phase'], $b['chunk']]);
        foreach ($nodeDefs as $nd) {
            $id = $this->nextId++;
            $width = 0;
            foreach ($nd['events'] as $mns) $width += intdiv(count($mns) + $nd['waves'] - 1, $nd['waves']) * $nd['per'];
            $nd['id'] = $id; $nd['width'] = $width; $nd['deps'] = []; $nd['kind'] = 'std';
            $nd['placed'] = false;
            $this->nodes[$id] = $nd;
            foreach (array_keys($nd['events']) as $ek) $byEvPhase[self::ekOf($ek) . '|' . $nd['phase']][] = $id;
        }
        // dependencies: previous phase of each event
        foreach ($this->nodes as $id => &$n) {
            foreach (array_keys($n['events']) as $ekRaw) {
                $ek = self::ekOf($ekRaw);
                // 1 and 0 depend on the 1/2: we look for the smallest phase >= 2
                if ($n['phase'] <= 1) {
                    $prev = null;
                    foreach (array_keys($this->events[$ek]['phases']) as $p) if ($p >= 2) $prev = $p;
                } else {
                    $prev = null;
                    foreach (array_keys($this->events[$ek]['phases']) as $p) if ($p > $n['phase']) $prev = $p;
                }
                if ($prev !== null) foreach ($byEvPhase[$ek . '|' . $prev] ?? [] as $d) $n['deps'][$d] = $d;
            }
            $n['deps'] = array_values($n['deps']);
            // Rolling mode: gold and bronze only depend on the semi-finals (they can be played at the same time)
            $n['after'] = [];
        }
        unset($n);
    }

    /** Splits the events of a node into sub-nodes if the width exceeds the number of targets. */
    private function chunk(array $evs, int $per, int $waves): array
    {
        $N = $this->opt['targets'];
        $chunks = []; $cur = []; $w = 0;
        foreach ($evs as $ek => $mns) {
            $evW = intdiv(count($mns) + $waves - 1, $waves) * $per;
            if ($evW > $N) {                       // a single event that is too wide: we split it
                if ($cur) { $chunks[] = $cur; $cur = []; $w = 0; }
                $perChunk = max(1, intdiv($N, $per)) * $waves;
                foreach (array_chunk($mns, $perChunk) as $part) $chunks[] = [$ek => $part];
                $this->warnings[] = str_replace(['__EVENT__', '__N__'], [$this->events[self::ekOf($ek)]['code'], $N], get_text('AutoPlanWarnTooWide', 'DragDropTarget'));
                continue;
            }
            if ($w + $evW > $N) { $chunks[] = $cur; $cur = []; $w = 0; }
            $cur[$ek] = $mns; $w += $evW;
        }
        if ($cur) $chunks[] = $cur;
        return $chunks;
    }

    // -------------------------------------------------------------------------
    // Placement
    // -------------------------------------------------------------------------
    private function nodeLen(array $n): int { return $this->cfg($n['team'])['match']; }
    private function nodeWarm(array $n): int { return $this->cfg($n['team'])['warm']; }

    /** Looks for a contiguous range of free targets for a node over [$from,$to]; favours the previous phase's targets. */
    private function findRun(array $n, int $from, int $to): ?int
    {
        $N = $this->opt['targets'];
        $prevT = [];
        foreach ($n['deps'] as $d) {
            foreach ($this->nodes[$d]['evTargets'] ?? [] as $ek => $ts) {
                if (self::nodeHasEv($n, $ek)) $prevT = array_merge($prevT, $ts);
            }
        }
        $prevT = array_flip($prevT);
        $free = [];
        for ($t = 1; $t <= $N; $t++) $free[$t] = $this->isFree($t, $from, $to);
        $best = null; $bestScore = -1;
        for ($b = 1; $b + $n['width'] - 1 <= $N; $b++) {
            $ok = true;
            for ($t = $b; $t < $b + $n['width']; $t++) if (!$free[$t]) { $ok = false; $b = $t; break; }
            if (!$ok) continue;
            $score = 0;
            for ($t = $b; $t < $b + $n['width']; $t++) if (isset($prevT[$t])) $score++;
            if ($score > $bestScore) { $bestScore = $score; $best = $b; }
        }
        return $best;
    }

    private function commit(int $id, array $pl, int $dayStart): void
    {
        $n   = &$this->nodes[$id];
        $len = $this->nodeLen($n);
        $n['start'] = $pl['start']; $n['warm'] = $pl['warm']; $n['end'] = $pl['start'] + $len * $n['waves'];
        $n['placed'] = true;
        $n['warmStart'] = $pl['start'] - $pl['warm'];
        $t = $pl['base'];
        $n['evTargets'] = []; $n['evMatches'] = [];
        foreach ($n['events'] as $ek => $mns) {
            $k  = intdiv(count($mns) + $n['waves'] - 1, $n['waves']);
            $ts = [];
            $mm = [];
            foreach ($mns as $i => $mn) {
                $slot = $i % $k;            // position in the wave
                $wave = intdiv($i, $k);
                $tg   = $t + $slot * $n['per'];
                $mm[] = ['matchNo' => $mn, 'target' => $tg, 'wave' => $wave];
                for ($j = 0; $j < $n['per']; $j++) $ts[$tg + $j] = $tg + $j;
            }
            $n['evTargets'][$ek] = array_values($ts);
            $n['evMatches'][$ek] = $mm;
            $t += $k * $n['per'];
        }
        $from = $pl['start'] - $pl['warm'];
        $allT = [];
        foreach ($n['evTargets'] as $ts) $allT = array_merge($allT, $ts);
        foreach (array_unique($allT) as $tg) $this->occ[$tg][] = [$from, $n['end']];
        // the warm-up area only occupies the targets of the events concerned: already covered (same targets)
    }

    private function loadExternalOccupancy(): void
    {
        // breaks: no phase or warm-up may overlap them (all targets blocked)
        foreach ($this->opt['pauses'] as $pz) {
            $a = self::toMin($pz['at']);
            for ($t = 1; $t <= $this->opt['targets']; $t++) $this->occ[$t][] = [$a, $a + $pz['dur']];
        }
        if (!$this->opt['respectOthers']) { $this->baseOcc = $this->occ; return; }
        $date = $this->opt['date'];
        if (!$date) { $this->baseOcc = $this->occ; return; }
        $rs = safe_r_sql("SELECT FSEvent, FSTeamEvent, FSTarget, FSScheduledTime, FSScheduledLen
                          FROM FinSchedule WHERE FSTournament=" . $this->tId . "
                          AND FSScheduledDate=" . StrSafe_DB($date) . " AND FSTarget>0");
        while ($r = safe_fetch($rs)) {
            if (isset($this->selected[intval($r->FSTeamEvent) . '|' . $r->FSEvent])) continue;
            $a = self::toMin(substr($r->FSScheduledTime, 0, 5));
            $this->occ[intval($r->FSTarget)][] = [$a, $a + max(1, intval($r->FSScheduledLen))];
        }
        $this->baseOcc = $this->occ;
    }

    // -------------------------------------------------------------------------
    // Generation
    // -------------------------------------------------------------------------
    public function run(): void
    {
        $dayStart = self::toMin($this->opt['start']);
        $this->loadExternalOccupancy();
        // Segments are played one after the other (never interleaved). A segment = a block,
        // or, with the "mix" option, Young + Adult together (their phases fill each other's gaps).
        $mixed = $this->opt['mix']
            && $this->opt['blocks']['young']['events'] && $this->opt['blocks']['adult']['events'];
        $segments = []; $done = [];
        foreach ($this->opt['order'] as $block) {
            if (isset($done[$block]) || !$this->opt['blocks'][$block]['events']) continue;
            if ($mixed && ($block === 'young' || $block === 'adult')) {
                $segments[] = ['young', 'adult']; $done['young'] = $done['adult'] = true;
            } else {
                $segments[] = [$block]; $done[$block] = true;
            }
        }
        $start = $dayStart;
        foreach ($segments as $blocks) {
            $ids = [];
            foreach ($blocks as $b) {
                $before = array_keys($this->nodes);
                $this->buildNodes($b, $this->opt['blocks'][$b]['structure'] !== 'grand');
                foreach ($this->nodes as $id => $n) if ($n['block'] === $b && !$n['placed']) $ids[] = $id;
            }
            $this->scheduleRounds($start, $ids);                           // phases (excluding the grand-final rows)
            foreach ($blocks as $b) {
                if ($this->opt['blocks'][$b]['structure'] === 'grand') $this->scheduleGrandFinal($start, $b);
            }
            if ($this->opt['align']) $this->alignPhases($ids);
            if ($this->opt['tighten']) $this->tightenChains($blocks);
            $end = 0;
            foreach ($this->nodes as $n) if (in_array($n['block'], $blocks, true) && !empty($n['placed'])) $end = max($end, $n['end']);
            if ($end > 0) $start = $end;
        }
        if ($this->opt['center']) $this->centerRounds();
    }

    /**
     * Centres the matches of each round on the shooting line (all nodes starting at the same time are shifted
     * together), as far as the targets occupied by other nodes (waves in progress, breaks...) allow.
     */
    private function centerRounds(): void
    {
        $N = $this->opt['targets'];
        // a "round" = nodes that start at the same time
        $groups = [];
        foreach ($this->nodes as $id => $n) {
            if (!empty($n['placed']) && empty($n['skipped'])) $groups[$n['start']][] = $id;
        }
        ksort($groups);
        foreach ($groups as $ids) {
            $this->rebuildOcc($ids);
            // 1) packing: the round's nodes are put right next to each other (in their current order) then centred
            $spans = [];
            foreach ($ids as $id) {
                $all = [];
                foreach ($this->nodes[$id]['evTargets'] as $ts) $all = array_merge($all, $ts);
                if ($all) $spans[$id] = [min($all), max($all)];
            }
            uasort($spans, fn($a, $b) => $a[0] <=> $b[0]);
            $W = 0;
            foreach ($spans as [$l, $h]) $W += $h - $l + 1;
            $shifts = []; $pos = max(1, intdiv($N - $W, 2) + 1);
            foreach ($spans as $id => [$l, $h]) { $shifts[$id] = $pos - $l; $pos += $h - $l + 1; }
            if ($W <= $N && $this->canShiftEach($shifts)) {
                $this->applyShifts($shifts);
                $this->rebuildOcc();
                continue;
            }
            // 2) failing that: shift everything towards the centre
            $lo = PHP_INT_MAX; $hi = 0;
            foreach ($ids as $id) foreach ($this->nodes[$id]['evTargets'] as $ts) foreach ($ts as $t) { $lo = min($lo, $t); $hi = max($hi, $t); }
            if ($hi === 0) continue;
            $d0 = intval(round(($N + 1) / 2 - ($lo + $hi) / 2));
            $d0 = max(1 - $lo, min($N - $hi, $d0));
            if ($d0 === 0) continue;
            $this->rebuildOcc($ids);
            $step = $d0 > 0 ? -1 : 1;
            for ($d = $d0; $d !== 0; $d += $step) {
                $ok = true;
                foreach ($ids as $id) {
                    $n = $this->nodes[$id];
                    foreach ($n['evTargets'] as $ts) foreach ($ts as $t) {
                        $tg = $t + $d;
                        if ($n['warm'] > 0 && !$this->isFree($tg, $n['warmStart'], $n['warmStart'] + $n['warm'])) { $ok = false; break 3; }
                        if (!$this->isFree($tg, $n['start'], $n['end'])) { $ok = false; break 3; }
                    }
                }
                if ($ok) {
                    foreach ($ids as $id) {
                        foreach ($this->nodes[$id]['evTargets'] as $ek => $ts) {
                            $this->nodes[$id]['evTargets'][$ek] = array_map(fn($t) => $t + $d, $ts);
                            foreach ($this->nodes[$id]['evMatches'][$ek] as $i => $m) $this->nodes[$id]['evMatches'][$ek][$i]['target'] += $d;
                        }
                    }
                    break;
                }
            }
            $this->rebuildOcc();
        }
    }

    /** True if each node can be shifted by its own offset without hitting the current occupancy. */
    private function canShiftEach(array $shifts): bool
    {
        foreach ($shifts as $id => $d) {
            $n = $this->nodes[$id];
            foreach ($n['evTargets'] as $ts) foreach ($ts as $t) {
                $tg = $t + $d;
                if ($tg < 1 || $tg > $this->opt['targets']) return false;
                if ($n['warm'] > 0 && !$this->isFree($tg, $n['warmStart'], $n['warmStart'] + $n['warm'])) return false;
                if (!$this->isFree($tg, $n['start'], $n['end'])) return false;
            }
        }
        return true;
    }

    private function applyShifts(array $shifts): void
    {
        foreach ($shifts as $id => $d) {
            if ($d === 0) continue;
            foreach ($this->nodes[$id]['evTargets'] as $ek => $ts) {
                $this->nodes[$id]['evTargets'][$ek] = array_map(fn($t) => $t + $d, $ts);
                foreach ($this->nodes[$id]['evMatches'][$ek] as $i => $m) $this->nodes[$id]['evMatches'][$ek][$i]['target'] += $d;
            }
        }
    }

    /** Recomputes the target occupancy from the placed nodes (except $exclude). */
    private function rebuildOcc($exclude = null): void
    {
        $ex = is_array($exclude) ? array_flip($exclude) : ($exclude === null ? [] : [$exclude => 0]);
        $this->occ = $this->baseOcc;
        foreach ($this->nodes as $id => $n) {
            if (isset($ex[$id]) || empty($n['placed']) || !empty($n['skipped'])) continue;
            $allT = [];
            foreach ($n['evTargets'] as $ts) $allT = array_merge($allT, $ts);
            foreach (array_unique($allT) as $tg) {
                if ($n['warm'] > 0) $this->occ[$tg][] = [$n['warmStart'], $n['warmStart'] + $n['warm']];
                $this->occ[$tg][] = [$n['start'], $n['end']];
            }
        }
    }

    /**
     * Phase consistency: in a block, a phase played at different times depending on the category
     * is moved to the latest row, as long as this does not change the schedule (following phases unchanged,
     * targets free). The latest phases are handled first to free up room.
     */
    private function alignPhases(array $ids): void
    {
        $groups = [];
        foreach ($ids as $id) {
            $n = $this->nodes[$id];
            if (!empty($n['skipped']) || empty($n['placed']) || $n['kind'] !== 'std') continue;
            $groups[$n['phase']][$n['block']][] = $id;
        }
        ksort($groups);                                        // level 1 (finals) first, then 2, 4, 8...
        foreach ($groups as $byBlock) {
            foreach ($byBlock as $list) {
                if (count($list) < 2) continue;
                $T = 0;
                foreach ($list as $id) $T = max($T, $this->nodes[$id]['start']);
                foreach ($list as $id) {
                    $n = $this->nodes[$id];
                    if ($n['start'] >= $T) continue;
                    $len = $this->nodeLen($n);
                    $newEnd = $T + $len * $n['waves'];
                    // the following phases must not be obstructed
                    $ok = true;
                    foreach ($this->nodes as $m) {
                        if (!empty($m['placed']) && in_array($id, $m['deps'], true) && $m['start'] < $newEnd) { $ok = false; break; }
                    }
                    if (!$ok) continue;
                    // targets free on the new slot
                    $depEnd = null;
                    foreach ($n['deps'] as $d) $depEnd = max($depEnd ?? 0, $this->nodes[$d]['end']);
                    $warmL = $this->nodeWarm($n);
                    $eff   = max($this->opt['warmThreshold'], $warmL);
                    $this->rebuildOcc($id);
                    $allT = [];
                    foreach ($n['evTargets'] as $ts) $allT = array_merge($allT, $ts);
                    $free = true;
                    foreach (array_unique($allT) as $tg) if (!$this->isFree($tg, $T, $newEnd)) { $free = false; break; }
                    if ($free) {
                        $this->nodes[$id]['start'] = $T; $this->nodes[$id]['end'] = $newEnd;
                        // the wait becomes long: a warm-up just before is only possible if no match is
                        // being played on the plan at that moment (never a warm-up during matches)
                        if ($n['warm'] == 0 && $warmL > 0 && $depEnd !== null && ($T - $depEnd) >= $eff) {
                            $win = true;
                            for ($t = 1; $t <= $this->opt['targets']; $t++) if (!$this->isFree($t, $T - $warmL, $T)) { $win = false; break; }
                            if ($win) { $this->nodes[$id]['warm'] = $warmL; $this->nodes[$id]['warmStart'] = $T - $warmL; }
                        }
                    }
                    $this->rebuildOcc();
                }
            }
        }
    }

    /**
     * Reduces the waits between successive phases without changing the end of the segment: starting from the last phases,
     * each round (nodes starting at the same time) is pushed as late as possible, right before the next phase,
     * as long as the targets are free and the warm-up stays consistent.
     */
    /** Pushes a set of nodes starting together as late as possible; returns true if they moved. */
    private function tightenGroup(array $ids): bool
    {
        $N = $this->opt['targets'];
        $slack = PHP_INT_MAX;
        foreach ($ids as $id) {
            $n = $this->nodes[$id];
            if (empty($n['placed']) || !empty($n['skipped'])) return false;
            foreach ($this->nodes as $m) {
                if (empty($m['placed']) || !empty($m['skipped']) || !in_array($id, $m['deps'], true)) continue;
                $lim = $m['warm'] > 0 ? $m['warmStart'] : $m['start'];
                $slack = min($slack, $lim - $n['end']);
            }
        }
        if ($slack === PHP_INT_MAX || $slack < 5) return false;
        $moved = false;
        $this->rebuildOcc($ids);
        for ($d = intdiv($slack, 5) * 5; $d >= 5; $d -= 5) {
            $ok = true; $warmNew = [];
            foreach ($ids as $id) {
                $n = $this->nodes[$id];
                $a = $n['start'] + $d; $b = $n['end'] + $d;
                $allT = [];
                foreach ($n['evTargets'] as $ts) $allT = array_merge($allT, $ts);
                $allT = array_unique($allT);
                $warmL = $this->nodeWarm($n);
                $depEnd = null;
                foreach ($n['deps'] as $dd) $depEnd = max($depEnd ?? 0, $this->nodes[$dd]['end']);
                $eff = max($this->opt['warmThreshold'], $warmL);
                $needsWarm = $warmL > 0 && ($n['warm'] > 0 || $depEnd === null || ($a - $depEnd) >= $eff);
                $w = $needsWarm ? $warmL : 0;
                if ($depEnd !== null && $a - $w < $depEnd) { $ok = false; break; }
                foreach ($allT as $tg) if (!$this->isFree($tg, $a - $w, $b)) { $ok = false; break 2; }
                if ($w > 0) {          // warm-up: no match left on the plan at that moment
                    for ($t = 1; $t <= $N; $t++) if (!$this->isFree($t, $a - $w, $a)) { $ok = false; break 2; }
                }
                // global rule: never a warm-up during a match (whatever the targets)
                foreach ($this->nodes as $oid => $o) {
                    if (in_array($oid, $ids, true) || empty($o['placed']) || !empty($o['skipped'])) continue;
                    if ($o['warm'] > 0 && $a < $o['warmStart'] + $o['warm'] && $o['warmStart'] < $b) { $ok = false; break 2; }
                    if ($w > 0 && ($a - $w) < $o['end'] && $o['start'] < $a) { $ok = false; break 2; }
                }
                $warmNew[$id] = $w;
            }
            if (!$ok) continue;
            foreach ($ids as $id) {
                $this->nodes[$id]['start'] += $d; $this->nodes[$id]['end'] += $d;
                $this->nodes[$id]['warm'] = $warmNew[$id];
                $this->nodes[$id]['warmStart'] = $this->nodes[$id]['start'] - $warmNew[$id];
            }
            $moved = true;
            break;
        }
        $this->rebuildOcc();
        return $moved;
    }

    private function tightenChains(array $blocks): void
    {
        $N = $this->opt['targets'];
        for ($pass = 0; $pass < 3; $pass++) {
            $moved = false;
            $groups = [];
            foreach ($this->nodes as $id => $n) {
                if (empty($n['placed']) || !empty($n['skipped']) || !in_array($n['block'], $blocks, true)) continue;
                $groups[$n['start']][] = $id;
            }
            krsort($groups);
            foreach ($groups as $ids) {
                // the whole round first; failing that each node on its own (the round's other nodes stay in place)
                $tries = [$ids];
                if (count($ids) > 1) foreach ($ids as $id) $tries[] = [$id];
                foreach ($tries as $sub) {
                    if ($this->tightenGroup($sub)) { $moved = true; if (count($sub) === count($ids)) break; }
                }
            }
            if (!$moved) break;
        }
    }

    /** Events of a block that have gold/bronze finals. */
    private function medalEvents(string $block): array
    {
        $evs = [];
        foreach ($this->events as $k => $e) {
            if (($this->selected[$e['team'] . '|' . $e['code']] ?? null) === $block && (isset($e['phases'][1]) || isset($e['phases'][0]))) $evs[$k] = $e;
        }
        return $evs;
    }

    private function schedule(int $dayStart, string $block): void
    {
        $ids = [];
        foreach ($this->nodes as $id => $n) {
            if (!$n['placed'] && $n['block'] === $block) $ids[] = $id;
        }
        $this->scheduleRounds($dayStart, $ids);
    }

    public const STRATEGIES = 6;

    /** Fill order of a round: several rules are tried, the best one is kept (see best()). */
    private function priorityKey(array $n, int $gf): array
    {
        $lvl = self::level($n['phase']);
        $br  = $n['phase'] == 1 ? 0 : 1;
        $yg  = ($this->opt['syncYoung'] && $n['block'] === 'young') ? 0 : 1;   // Young first so they are played together
        switch ($this->opt['strategy']) {
            case 1:  return [$yg, -$n['width'], -$lvl, $gf, $n['id']];      // widest first (target filling)
            case 2:  return [$yg, -$lvl, -$n['width'], $gf, $n['id']];      // early rounds first
            case 3:  return [$yg, $lvl, $gf, $n['id']];                     // finish groups already started / late phases
            case 4:  return [$yg, -$n['width'], $gf, $lvl, $n['id']];
            case 5:  return [$yg, $gf, -$n['width'], -$lvl, $n['id']];
            default: return [$yg, $gf, -$lvl, $br, $n['id']];              // groups already started first
        }
    }

    /** Tries all the priority rules and returns [planner, result] of the best plan (earliest end, then minimal wait). */
    public static function best(int $tId, array $opt): array
    {
        $best = null; $bestKey = null;
        $forced = isset($opt['strategy']) && $opt['strategy'] !== '' && $opt['strategy'] !== 'auto';
        for ($i = 0; $i < self::STRATEGIES; $i++) {
            if ($forced && $i !== intval($opt['strategy'])) continue;
            $p = new PF_AutoPlanner($tId, array_merge($opt, ['strategy' => $i]));
            $p->loadEvents();
            $p->run();
            $r = $p->result();
            // 1/2 -> finals wait (minutes beyond 30 min, cumulated): preference criterion when ends are almost equal (15 min)
            $semi = []; $med = []; $excess = 0;
            foreach ($r['cells'] as $c) {
                if ($c['kind'] === 'warm') continue;
                $ev = $c['team'] . '|' . $c['code'];
                if ($c['phase'] === 2) $semi[$ev] = $c['end'];
                elseif ($c['phase'] <= 1) $med[$ev] = min($med[$ev] ?? PHP_INT_MAX, $c['start']);
            }
            foreach ($semi as $ev => $en) if (isset($med[$ev])) $excess += max(0, $med[$ev] - $en - 30);
            $r['summary']['semiGapExcess'] = $excess;
            $key = [intval(round($r['summary']['endMin'] / 15)), count($r['warnings']), $excess, $r['summary']['endMin'], $r['summary']['totalWait']];
            if ($bestKey === null || $key < $bestKey) { $bestKey = $key; $best = [$p, $r, $i]; }
        }
        $best[1]['summary']['strategy'] = $best[2];
        return $best;
    }

    private function scheduleRounds(int $dayStart, array $ids): void
    {
        $pending = array_flip($ids);
        $prevEnd = $dayStart;       // start of the next round period (warm-up included)
        $groupFirst = [];
        $wave2 = false;             // a node's 2nd wave starts exactly at the next round: no warm-up possible
        $guard = 0;
        while ($pending && $guard++ < 5000) {
            // ready nodes: all dependencies placed
            $ready = [];
            foreach ($pending as $id => $_) {
                $n = $this->nodes[$id];
                $depEnd = null; $ok = true;
                foreach ($n['deps'] as $d) {
                    if (!$this->nodes[$d]['placed']) { $ok = false; break; }
                    $depEnd = max($depEnd ?? 0, $this->nodes[$d]['end']);
                }
                if ($ok) $ready[$id] = $depEnd;           // null = 1st round (warm-up required)
            }
            if (!$ready) { $this->warnings[] = get_text('AutoPlanWarnDeps', 'DragDropTarget'); break; }
            // Young: a phase is only started when all the young categories of the same phase are ready (same round)
            if ($this->opt['syncYoung']) {
                $blocked = [];
                foreach ($ready as $id => $_) {
                    $n = $this->nodes[$id];
                    if ($n['block'] !== 'young' || $n['kind'] !== 'std') continue;
                    foreach ($this->nodes as $oid => $o) {
                        if ($o['block'] !== 'young' || $o['kind'] !== 'std' || !empty($o["placed"]) || array_key_exists($oid, $ready)) continue;
                        if (self::level($o['phase']) === self::level($n['phase'])) { $blocked[$id] = true; break; }
                    }
                }
                if (count($blocked) < count($ready)) foreach ($blocked as $id => $_) unset($ready[$id]);
            }

            $minReady = PHP_INT_MAX;
            foreach ($ready as $dEnd) $minReady = min($minReady, $dEnd ?? $dayStart);
            $M0 = max($prevEnd, $minReady);

            $team   = $this->nodes[array_key_first($ready)]['team'];
            $len    = $this->cfg($team)['match'];
            $warmL  = $this->cfg($team)['warm'];
            $eff    = max($this->opt['warmThreshold'], $warmL);

            $attempt = function (bool $warmPeriod) use ($ready, $M0, $len, $warmL, $eff, &$groupFirst): array {
                $M = $M0 + ($warmPeriod ? $warmL : 0);
                $cands = [];
                foreach ($ready as $id => $dEnd) {
                    if ($dEnd !== null && $dEnd > $M) continue;
                    $n = $this->nodes[$id];
                    $gk = $n['team'] . '|' . $n['group'];
                    $cands[] = [$this->priorityKey($n, $groupFirst[$gk] ?? PHP_INT_MAX), $id, $dEnd];
                }
                usort($cands, fn($a, $b) => $a[0] <=> $b[0]);
                $placed = []; $warmPlaced = 0;
                foreach ($cands as [, $id, $dEnd]) {
                    $n = $this->nodes[$id];
                    $needs = ($dEnd === null || ($M - $dEnd) >= $eff);
                    if ($needs && !$warmPeriod) continue;          // needs a warm-up: not in a round without a warm-up period
                    $warm = $needs ? $warmL : 0;
                    $base = $this->findRun($n, $M - $warm, $M + $len * $n['waves']);
                    if ($base === null) continue;
                    $this->commit($id, ['start' => $M, 'warm' => $warm, 'base' => $base], 0);
                    $placed[] = $id;
                    if ($needs) $warmPlaced++;
                }
                return [$M, $placed, $warmPlaced];
            };

            $snapOcc = $this->occ; $snapNodes = $this->nodes;
            $res = null;
            // A) round with a shared warm-up period, if at least one phase that needs it can be placed
            if (!$wave2 && $warmL > 0) {
                [$M, $placed, $wp] = $attempt(true);
                if ($wp > 0) $res = [$M, $placed];
                else { $this->occ = $snapOcc; $this->nodes = $snapNodes; }
            }
            // B) round without a warm-up: only the phases that follow on directly
            if ($res === null) {
                [$M, $placed, ] = $attempt(false);
                if ($placed) $res = [$M, $placed];
                else { $this->occ = $snapOcc; $this->nodes = $snapNodes; }
            }

            if ($res !== null) {
                [$M, $placed] = $res;
                $wave2 = false;
                foreach ($placed as $id) {
                    unset($pending[$id]);
                    $n = $this->nodes[$id];
                    $gk = $n['team'] . '|' . $n['group'];
                    if (!isset($groupFirst[$gk])) $groupFirst[$gk] = $M;
                    if ($n['waves'] > 1) $wave2 = true;
                }
                $prevEnd = $M + $len;
            } else {
                // nothing could be placed: advance to the next time targets are freed / a phase ends
                $next = PHP_INT_MAX;
                foreach ($this->occ as $list) foreach ($list as [$f, $e]) if ($e > $M0) $next = min($next, $e);
                foreach ($ready as $dEnd) if ($dEnd !== null && $dEnd > $M0) $next = min($next, $dEnd);
                if ($next === PHP_INT_MAX) {
                    foreach ($pending as $id => $_) {
                        $n = $this->nodes[$id];
                        $this->warnings[] = str_replace(['__GROUP__', '__PHASE__'], [$n['group'], $this->phaseName($n['phase'])], get_text('AutoPlanWarnCannotPlace', 'DragDropTarget'));
                        $this->nodes[$id]['placed'] = true; $this->nodes[$id]['skipped'] = true;
                        $this->nodes[$id]['start'] = $this->nodes[$id]['end'] = $dayStart; $this->nodes[$id]['warm'] = 0;
                        $this->nodes[$id]['evTargets'] = []; $this->nodes[$id]['evMatches'] = [];
                    }
                    break;
                }
                $prevEnd = $next;
                $wave2 = false;
            }
        }
    }

    /** Grand final of a block: Bronze rows then Gold rows (several rows if the targets are not enough). */
    private function scheduleGrandFinal(int $dayStart, string $block): void
    {
        $N = $this->opt['targets'];
        $team = ($block === 'team') ? 1 : 0;
        $evs = $this->medalEvents($block);
        if (!$evs) return;
        $keys = array_keys($evs);
        $semiNodes = [];
        foreach ($this->nodes as $id => $n) {
            if ($n['block'] === $block) foreach (array_keys($n['events']) as $ek) $semiNodes[$ek][$id] = $id;
        }
        $deps = [];
        foreach ($keys as $k) foreach ($semiNodes[$k] ?? [] as $id) $deps[$id] = $id;
        $prevRow = null; $rowIds = []; $nbRows = 0;
        foreach ([1, 0] as $p) {
            // filling the rows (a row <= N targets)
            $per = $this->twoPerTarget($block, $p) ? 1 : 2;
            $rows = []; $cur = []; $w = 0;
            foreach ($keys as $k) {
                $mns = $evs[$k]['phases'][$p] ?? [];
                if (!$mns) continue;
                $ew = count($mns) * $per;
                if ($w + $ew > $N && $cur) { $rows[] = $cur; $cur = []; $w = 0; }
                $cur[$k] = $mns; $w += $ew;
            }
            if ($cur) $rows[] = $cur;
            if (count($rows) > 1) $nbRows = max($nbRows, count($rows));
            foreach ($rows as $row) {
                $id = $this->nextId++;
                $width = 0;
                foreach ($row as $mns) $width += count($mns) * $per;
                $d = array_values($deps);
                if ($prevRow !== null) $d[] = $prevRow;
                $this->nodes[$id] = ['id' => $id, 'team' => $team, 'block' => $block, 'group' => 'tous', 'phase' => $p, 'per' => $per,
                    'waves' => 1, 'events' => $row, 'chunk' => 0, 'ord' => 0, 'width' => $width,
                    'deps' => $d, 'after' => [], 'kind' => 'row', 'placed' => false];
                $rowIds[] = $id;
                $prevRow = $id;
            }
        }
        if ($nbRows > 1) {
            $this->warnings[] = str_replace(['__BLOCK__', '__N__'], [self::blockLabel($block), $nbRows], get_text('AutoPlanWarnRows', 'DragDropTarget'));
        }
        $this->scheduleRounds($dayStart, $rowIds);
    }

    public static function blockLabel(string $block): string
    {
        return get_text(['team' => 'AutoPlanBlockTeam', 'young' => 'AutoPlanBlockYoung', 'adult' => 'AutoPlanBlockAdult'][$block], 'DragDropTarget');
    }

    // -------------------------------------------------------------------------
    // Outputs
    // -------------------------------------------------------------------------
    private function color(string $code): string
    {
        mt_srand(abs(crc32($code)));
        $c = sprintf('#%02x%02x%02x', mt_rand(0, 127) + 127, mt_rand(0, 127) + 127, mt_rand(0, 127) + 127);
        mt_srand();
        return $c;
    }
    private function phaseName(int $p): string
    {
        return $p === 0 ? get_text('AutoPlanGold', 'DragDropTarget') : ($p === 1 ? get_text('AutoPlanBronze', 'DragDropTarget') : '1/' . $p);
    }

    /** Plan in PF_Plan::toJson() format + preview cells + statistics. */
    public function result(): array
    {
        $date = $this->opt['date'];
        $slots = [];
        $cells = [];
        $evStats = [];
        $endAll = 0;

        $addSlot = function (int $start, int $dur, int $waves) use (&$slots, $date) {
            $time = self::toHHMM($start);
            $key = $date . '|' . $time . '|' . $dur . '|' . $waves;
            if (!isset($slots[$key])) {
                $slots[$key] = ['id' => 'slot_' . str_replace(['|', '-', ':'], '_', $key), 'date' => $date,
                                'time' => $time, 'duration' => $dur, 'waves' => $waves, 'blocks' => [], '_s' => $start];
            }
            return $key;
        };

        foreach ($this->nodes as $n) {
            if (!empty($n['skipped']) || empty($n['placed'])) continue;
            $len = $this->nodeLen($n);
            $endAll = max($endAll, $n['end']);
            $two = ($n['per'] == 1);
            $warmDone = [];   // merged medals: a single warm-up per event
            foreach ($n['events'] as $ekRaw => $mns) {
                $ek = self::ekOf($ekRaw);
                $ph = (strpos($ekRaw, '#') !== false) ? intval(substr($ekRaw, strpos($ekRaw, '#') + 1)) : $n['phase'];
                $e = $this->events[$ek];
                $suffix = ($n['chunk'] > 0 || $n['kind'] === 'row') ? '_c' . $n['id'] : '';
                $base = 'phase_' . $e['code'] . '_' . $ph . $suffix;
                $col = $this->color($e['code']);
                $ts = $n['evTargets'][$ekRaw];
                // warm-up
                if ($n['warm'] > 0 && empty($warmDone[$ek])) {
                    $warmDone[$ek] = true;
                    $tsW = [];
                    foreach (['', '#1', '#0'] as $sfx) if (isset($n['evTargets'][$ek . $sfx])) $tsW = array_merge($tsW, $n['evTargets'][$ek . $sfx]);
                    $tsW = array_values(array_unique($tsW)); sort($tsW);
                    $wk = $addSlot($n['warmStart'], $n['warm'], 1);
                    $slots[$wk]['blocks'][] = [
                        'id' => 'trn_' . $e['team'] . '_' . preg_replace('/\W/', '', $e['code']) . '_' . $n['id'],
                        'type' => 'training', 'teamEvent' => $e['team'], 'event' => $e['code'],
                        'eventLabel' => $e['name'], 'color' => $col, 'targetList' => $tsW, 'waveRow' => 0,
                        'twoPerTarget' => true, 'fwKey' => '',
                    ];
                    $cells[] = ['start' => $n['warmStart'], 'end' => $n['warmStart'] + $n['warm'], 'kind' => 'warm', 'code' => $e['code'],
                                'team' => $e['team'], 'label' => get_text('AutoPlanWarmShort', 'DragDropTarget'), 'targets' => $tsW, 'color' => $col];
                }
                $sk = $addSlot($n['start'], $len, $n['waves']);
                for ($w = 0; $w < $n['waves']; $w++) {
                    $mm = array_values(array_filter($n['evMatches'][$ekRaw], fn($m) => $m['wave'] === $w));
                    if (!$mm) continue;
                    $tl = [];
                    foreach ($mm as $m) { for ($j = 0; $j < $n['per']; $j++) $tl[] = $m['target'] + $j; }
                    sort($tl);
                    $blk = [
                        'id' => $base . ($w ? '_w1' : ''), 'type' => 'phase', 'teamEvent' => $e['team'], 'event' => $e['code'],
                        'eventLabel' => $e['name'], 'color' => $col, 'targetList' => $tl, 'waveRow' => $w,
                        'twoPerTarget' => $two, 'phase' => $ph, 'phaseName' => $this->phaseName($ph),
                        'matches' => array_map(fn($m) => ['matchNo' => $m['matchNo'], 'pos1' => 0, 'pos2' => 0,
                                                          'target' => $m['target'], 'mirrorTarget' => null], $mm),
                    ];
                    if ($n['waves'] > 1) $blk['baseBlockId'] = $base;
                    $slots[$sk]['blocks'][] = $blk;
                    $cells[] = ['start' => $n['start'] + $w * $len, 'end' => $n['start'] + ($w + 1) * $len, 'kind' => 'match',
                                'code' => $e['code'], 'team' => $e['team'], 'label' => $e['code'] . ' ' . $this->phaseName($ph),
                                'phase' => $ph, 'targets' => $tl, 'color' => $col, 'wave' => $w];
                }
                $evStats[$ek][] = ['phase' => $ph, 'start' => $n['start'], 'end' => $n['end'], 'warm' => $n['warm'], 'ws' => $n['warmStart']];
            }
        }
        uasort($slots, fn($a, $b) => $a['_s'] <=> $b['_s']);
        // gaps between consecutive slots (breaks, idle time): materialised by an empty slot
        $gaps = [];
        $prevEnd = null;
        foreach ($slots as $sl) {
            $slEnd = $sl['_s'] + $sl['duration'] * $sl['waves'];
            if ($prevEnd !== null && $sl['_s'] > $prevEnd) $gaps[] = [$prevEnd, $sl['_s']];
            $prevEnd = max($prevEnd ?? 0, $slEnd);
        }
        foreach ($gaps as [$g0, $g1]) {
            $k = $date . '|' . self::toHHMM($g0) . '|' . ($g1 - $g0) . '|gap';
            $slots[$k] = ['id' => 'slot_gap_' . $g0, 'date' => $date, 'time' => self::toHHMM($g0), 'duration' => $g1 - $g0,
                          'waves' => 1, 'blocks' => [], '_s' => $g0];
        }
        uasort($slots, fn($a, $b) => $a['_s'] <=> $b['_s']);
        $gapRows = [];
        foreach ($gaps as [$g0, $g1]) {
            $hasPause = false;
            foreach ($this->opt['pauses'] as $pz) {
                $ps = self::toMin($pz['at']);
                if ($ps < $g1 && $g0 < $ps + $pz['dur']) { $hasPause = true; break; }
            }
            if (!$hasPause) $gapRows[] = ['start' => $g0, 'time' => self::toHHMM($g0), 'endTime' => self::toHHMM($g1), 'dur' => $g1 - $g0];
        }
        foreach ($slots as &$s) unset($s['_s']);
        unset($s);

        // waits between phases
        $stats = [];
        $totalWait = 0; $maxWait = 0;
        foreach ($evStats as $ek => $list) {
            usort($list, fn($a, $b) => $a['start'] <=> $b['start']);
            $wait = 0; $mx = 0; $prevEnd = 0; $firstStart = PHP_INT_MAX;
            foreach ($list as $it) {
                $firstStart = min($firstStart, $it['warm'] > 0 ? $it['ws'] : $it['start']);
                $prevEnd = max($prevEnd, $it['end']);
                // previous phase: smallest strictly earlier phase (1 and 0 follow the 1/2)
                $pe = null;
                foreach ($list as $o) {
                    $before = ($it['phase'] <= 1) ? ($o['phase'] >= 2) : ($o['phase'] > $it['phase']);
                    if ($before && ($pe === null || $o['end'] > $pe)) $pe = $o['end'];
                }
                if ($pe !== null) { $g = max(0, $it['start'] - $pe); $wait += $g; $mx = max($mx, $g); }
            }
            $e = $this->events[$ek];
            $stats[] = ['code' => $e['code'], 'team' => $e['team'], 'wait' => $wait, 'maxWait' => $mx,
                        'first' => self::toHHMM($firstStart), 'last' => self::toHHMM($prevEnd)];
            $totalWait += $wait; $maxWait = max($maxWait, $mx);
        }
        usort($cells, fn($a, $b) => $a['start'] <=> $b['start']);
        foreach ($cells as &$c) { $c['time'] = self::toHHMM($c['start']); $c['endTime'] = self::toHHMM($c['end']); }
        unset($c);

        return [
            'plan'     => ['date' => $date, 'slots' => array_values($slots), 'unscheduled' => []],
            'cells'    => $cells,
            'targets'  => $this->opt['targets'],
            'stats'    => $stats,
            'summary'  => ['end' => self::toHHMM($endAll), 'endMin' => $endAll, 'totalWait' => $totalWait, 'maxWait' => $maxWait,
                           'rows' => count($slots) - count($gaps)],
            'gaps'     => $gapRows,
            'pauses'   => array_map(fn($pz) => ['time' => $pz['at'], 'endTime' => self::toHHMM(self::toMin($pz['at']) + $pz['dur']), 'start' => self::toMin($pz['at']), 'dur' => $pz['dur']], $this->opt['pauses']),
            'warnings' => array_values(array_unique($this->warnings)),
        ];
    }
}
