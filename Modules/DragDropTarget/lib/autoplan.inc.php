<?php
/**
 * Automatic placement of the final phases (Final target plan).
 *
 * The engine is independent from the UI: it reads events/matches from the database, computes a plan
 * and returns it (a) in the "slots/blocks" format of PF_Plan::toJson() (so the editor can load it and
 * PF_Saver can save it) and (b) as cells for the preview.
 *
 * Vocabulaire :
 *  - phase    : GrPhase iAnseo (16,8,4,2 = 1/16..1/2 ; 1 = bronze ; 0 = or)
 *  - level    : max(phase,1) -> bronze et or sont au même "niveau" (finales)
 *  - node     : ensemble de matchs d'une même phase, d'un même groupe de catégories
 *               (ex. S1HCL + S1FCL), posés ensemble, côte à côte, sur le même créneau
 *  - largeur  : nb de cibles occupées. 2 archers/cible = 1 cible par match ;
 *               1 archer/cible = 2 cibles (canonique + miroir) par match
 */

class PF_AutoPlanner
{
    public $tId;
    public $opt;
    public $events   = [];   // [teamEvent|code] => info
    public $nodes    = [];   // id => node
    public $occ      = [];   // target => [[from,to],...] (minutes depuis minuit)
    public $baseOcc  = [];   // occupation hors noeuds (pauses, autres épreuves)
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
            // durées par type (individuel / équipe)
            'ind'  => ['match' => 30, 'warm' => 5],
            'team' => ['match' => 30, 'warm' => 15],
            // 3 blocs joués les uns après les autres : chacun a ses épreuves et sa structure.
            // Seuils (archers par cible, vagues) : individuels uniquement (les équipes sont toujours 1 équipe/cible, 1 vague).
            'blocks' => [
                'team'  => ['events' => [], 'structure' => 'flow'],
                'young' => ['events' => [], 'structure' => 'flow',  'oneArcher' => 2, 'oneWave' => 4],
                'adult' => ['events' => [], 'structure' => 'grand', 'oneArcher' => 2, 'oneWave' => 4],
            ],
            'order'         => ['team', 'young', 'adult'],
            'pauses'        => [],       // [['at' => 'HH:MM', 'dur' => minutes], ...]
            'warmThreshold' => 30,
            'mix'           => false,    // mélanger Jeunes et Adultes (hors finales) pour combler les trous
            'center'        => true,     // centrer les matchs de chaque tour sur le pas de tir
            'syncYoung'     => true,    // Jeunes : une même phase de toutes les catégories se joue au même tour
            'tighten'       => true,    // rapprocher les phases d'un tableau (1/2 -> finales...) pour réduire l'attente
            'align'         => true,     // aligner une même phase des catégories d'un bloc sur une même ligne
            'strategy'      => 0,        // règle de priorité entre phases prêtes (voir priorityKey)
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
        // ordre des blocs : permutation valide des 3 blocs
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
        // épreuves sélectionnées : "team|code" => bloc
        $this->selected = [];
        foreach (self::BLOCKS as $b) foreach ($opt['blocks'][$b]['events'] as $code) {
            $this->selected[($b === 'team' ? 1 : 0) . '|' . $code] = $b;
        }
    }

    public const BLOCKS = ['team', 'young', 'adult'];
    public $selected = [];

    /** Codes d'épreuves sélectionnés, par type : ['ind' => [...], 'team' => [...]] */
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
    // Chargement des épreuves + des matchs canoniques par phase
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
            $rs = safe_r_sql("SELECT DISTINCT $fe ev, g.GrPhase ph, g.GrMatchNo mn
                              FROM $tab x INNER JOIN Grids g ON g.GrMatchNo=x.$fm
                              WHERE x.$ft=" . $this->tId . " ORDER BY ev, ph DESC, mn");
            while ($r = safe_fetch($rs)) {
                $k = $team . '|' . $r->ev;
                if (!isset($this->events[$k])) continue;
                $mn = intval($r->mn);
                if ($mn % 2 !== 0) continue;           // canonique = numéro pair
                $this->events[$k]['phases'][intval($r->ph)][] = $mn;
            }
        }
        // épreuves sans tableau exploitable
        foreach ($this->events as $k => $e) {
            if (!$e['phases']) unset($this->events[$k]);
            else krsort($this->events[$k]['phases']);
        }
    }

    /** Liste simplifiée pour l'IHM, par bloc : team / young / adult. */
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
    // Outils
    // -------------------------------------------------------------------------
    private static function level(int $p): int { return max($p, 1); }
    /** Clé d'épreuve réelle : en mode "médailles fusionnées" les clés sont "team|code#phase". */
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
        if ($block === 'team') return false;             // équipes : toujours 1 équipe par cible (1/4 = 4 matchs = 8 cibles)
        $thr = $this->opt['blocks'][$block]['oneArcher']; // 0 = jamais
        return !($thr > 0 && self::level($phase) <= $thr);
    }
    private function wantWaves(string $block, int $phase): int
    {
        if ($block === 'team') return 1;
        $thr = $this->opt['blocks'][$block]['oneWave'];   // 9999 = toujours 1 vague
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
    // Construction des noeuds
    // -------------------------------------------------------------------------
    /** Crée les noeuds (team, groupe, phase) ; $phasesOnly = null (toutes) ou liste de niveaux filtrés. */
    private function buildNodes(string $block, bool $withMedals): void
    {
        // regroupement
        $buckets = [];   // "team|group|phase" => [evKey => matchNos]
        $order   = [];
        foreach ($this->events as $k => $e) {
            if (($this->selected[$e['team'] . '|' . $e['code']] ?? null) !== $block) continue;
            foreach ($e['phases'] as $p => $mns) {
                if (!$withMedals && $p <= 1) continue;
                if ($withMedals && $p <= 1) {
                    // Au fil de l'eau : bronze et or d'une même épreuve voisins (S1FCL Br, S1FCL Or, S1HCL Br, ...)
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
        // dépendances : phase précédente de chaque épreuve
        foreach ($this->nodes as $id => &$n) {
            foreach (array_keys($n['events']) as $ekRaw) {
                $ek = self::ekOf($ekRaw);
                // 1 et 0 dépendent de la 1/2 : on cherche la plus petite phase >= 2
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
            // Au fil de l'eau : or et bronze ne dépendent que des demi-finales (ils peuvent se jouer en même temps)
            $n['after'] = [];
        }
        unset($n);
    }

    /** Découpe les épreuves d'un noeud en sous-noeuds si la largeur dépasse le nombre de cibles. */
    private function chunk(array $evs, int $per, int $waves): array
    {
        $N = $this->opt['targets'];
        $chunks = []; $cur = []; $w = 0;
        foreach ($evs as $ek => $mns) {
            $evW = intdiv(count($mns) + $waves - 1, $waves) * $per;
            if ($evW > $N) {                       // une seule épreuve trop large : on la découpe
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

    /** Cherche une plage contiguë de cibles libres pour un noeud sur [$from,$to] ; privilégie les cibles de la phase précédente. */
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
                $slot = $i % $k;            // position dans la vague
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
        // la zone d'échauffement n'occupe que les cibles des épreuves concernées : déjà couvert (mêmes cibles)
    }

    private function loadExternalOccupancy(): void
    {
        // pauses : aucune phase ni échauffement ne peut les chevaucher (toutes cibles bloquées)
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
    // Génération
    // -------------------------------------------------------------------------
    public function run(): void
    {
        $dayStart = self::toMin($this->opt['start']);
        $this->loadExternalOccupancy();
        // Les segments sont joués les uns après les autres (jamais entrelacés). Un segment = un bloc,
        // ou, avec l'option "mélanger", Jeunes + Adultes ensemble (leurs phases se comblent mutuellement).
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
            $this->scheduleRounds($start, $ids);                           // phases (hors lignes de grande finale)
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
     * Centre sur le pas de tir les matchs de chaque tour (tous les noeuds qui démarrent à la même heure sont décalés
     * ensemble), autant que les cibles occupées par d'autres noeuds (vagues en cours, pauses...) le permettent.
     */
    private function centerRounds(): void
    {
        $N = $this->opt['targets'];
        // un "tour" = noeuds qui démarrent à la même heure
        $groups = [];
        foreach ($this->nodes as $id => $n) {
            if (!empty($n['placed']) && empty($n['skipped'])) $groups[$n['start']][] = $id;
        }
        ksort($groups);
        foreach ($groups as $ids) {
            $this->rebuildOcc($ids);
            // 1) tassement : les noeuds du tour sont collés les uns aux autres (dans leur ordre actuel) puis centrés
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
            // 2) à défaut : décalage d'ensemble vers le centre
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

    /** Vrai si chaque noeud peut être décalé de son propre décalage sans heurter l'occupation courante. */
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

    /** Recalcule l'occupation des cibles à partir des noeuds placés (sauf $exclude). */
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
     * Cohérence des phases : dans un bloc, une même phase jouée à des heures différentes selon les catégories
     * est ramenée sur la ligne la plus tardive, tant que cela ne change pas l'horaire (phases suivantes inchangées,
     * cibles libres). Les phases les plus tardives sont traitées en premier pour libérer de la place.
     */
    private function alignPhases(array $ids): void
    {
        $groups = [];
        foreach ($ids as $id) {
            $n = $this->nodes[$id];
            if (!empty($n['skipped']) || empty($n['placed']) || $n['kind'] !== 'std') continue;
            $groups[$n['phase']][$n['block']][] = $id;
        }
        ksort($groups);                                        // niveau 1 (finales) d'abord, puis 2, 4, 8...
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
                    // les phases suivantes ne doivent pas être gênées
                    $ok = true;
                    foreach ($this->nodes as $m) {
                        if (!empty($m['placed']) && in_array($id, $m['deps'], true) && $m['start'] < $newEnd) { $ok = false; break; }
                    }
                    if (!$ok) continue;
                    // cibles libres sur le nouveau créneau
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
                        // l'attente devient longue : un échauffement juste avant n'est possible que si plus aucun match
                        // ne se joue sur le plan à ce moment-là (jamais d'échauffement pendant des matchs)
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
     * Réduit les attentes entre phases successives sans changer la fin du segment : en partant des dernières phases,
     * chaque tour (noeuds démarrant à la même heure) est repoussé le plus tard possible, juste avant la phase suivante,
     * tant que les cibles sont libres et que l'échauffement reste cohérent.
     */
    /** Repousse le plus tard possible un ensemble de noeuds démarrant ensemble ; renvoie vrai s'ils ont bougé. */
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
                if ($w > 0) {          // échauffement : plus aucun match sur le plan à ce moment
                    for ($t = 1; $t <= $N; $t++) if (!$this->isFree($t, $a - $w, $a)) { $ok = false; break 2; }
                }
                // règle globale : jamais d'échauffement pendant un match (quelles que soient les cibles)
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
                // le tour entier d'abord ; à défaut chaque noeud seul (les autres noeuds du tour restent en place)
                $tries = [$ids];
                if (count($ids) > 1) foreach ($ids as $id) $tries[] = [$id];
                foreach ($tries as $sub) {
                    if ($this->tightenGroup($sub)) { $moved = true; if (count($sub) === count($ids)) break; }
                }
            }
            if (!$moved) break;
        }
    }

    /** Épreuves d'un bloc qui ont des finales or/bronze. */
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

    /** Ordre de remplissage d'un tour : plusieurs règles sont essayées, la meilleure est conservée (voir best()). */
    private function priorityKey(array $n, int $gf): array
    {
        $lvl = self::level($n['phase']);
        $br  = $n['phase'] == 1 ? 0 : 1;
        $yg  = ($this->opt['syncYoung'] && $n['block'] === 'young') ? 0 : 1;   // Jeunes d'abord pour qu'ils se déroulent groupés
        switch ($this->opt['strategy']) {
            case 1:  return [$yg, -$n['width'], -$lvl, $gf, $n['id']];      // plus larges d'abord (remplissage des cibles)
            case 2:  return [$yg, -$lvl, -$n['width'], $gf, $n['id']];      // tours précoces d'abord
            case 3:  return [$yg, $lvl, $gf, $n['id']];                     // finir les groupes déjà entamés / phases tardives
            case 4:  return [$yg, -$n['width'], $gf, $lvl, $n['id']];
            case 5:  return [$yg, $gf, -$n['width'], -$lvl, $n['id']];
            default: return [$yg, $gf, -$lvl, $br, $n['id']];              // groupes déjà entamés d'abord
        }
    }

    /** Essaie toutes les règles de priorité et renvoie [planner, result] du meilleur plan (fin au plus tôt, puis attente minimale). */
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
            // attente 1/2 -> finales (minutes au-delà de 30 min, cumulées) : critère de préférence à fin quasi égale (15 min)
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
        $prevEnd = $dayStart;       // début de la prochaine période de tour (échauffement compris)
        $groupFirst = [];
        $wave2 = false;             // la 2e vague d'un noeud démarre pile au tour suivant : pas d'échauffement possible
        $guard = 0;
        while ($pending && $guard++ < 5000) {
            // noeuds prêts : dépendances toutes placées
            $ready = [];
            foreach ($pending as $id => $_) {
                $n = $this->nodes[$id];
                $depEnd = null; $ok = true;
                foreach ($n['deps'] as $d) {
                    if (!$this->nodes[$d]['placed']) { $ok = false; break; }
                    $depEnd = max($depEnd ?? 0, $this->nodes[$d]['end']);
                }
                if ($ok) $ready[$id] = $depEnd;           // null = 1er tour (échauffement obligatoire)
            }
            if (!$ready) { $this->warnings[] = get_text('AutoPlanWarnDeps', 'DragDropTarget'); break; }
            // Jeunes : une phase n'est lancée que lorsque toutes les catégories jeunes de même phase sont prêtes (même tour)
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
                    if ($needs && !$warmPeriod) continue;          // a besoin d'un échauffement : pas dans un tour sans période d'échauffement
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
            // A) tour avec période d'échauffement commune, si au moins une phase qui en a besoin peut être posée
            if (!$wave2 && $warmL > 0) {
                [$M, $placed, $wp] = $attempt(true);
                if ($wp > 0) $res = [$M, $placed];
                else { $this->occ = $snapOcc; $this->nodes = $snapNodes; }
            }
            // B) tour sans échauffement : seulement les phases qui s'enchaînent directement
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
                // rien n'a pu être posé : on avance jusqu'à la prochaine libération de cibles / phase terminée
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

    /** Grande finale d'un bloc : lignes Bronze puis lignes Or (plusieurs lignes si les cibles ne suffisent pas). */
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
            // remplissage des lignes (une ligne <= N cibles)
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
    // Sorties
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

    /** Plan au format PF_Plan::toJson() + cellules d'aperçu + statistiques. */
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
            $warmDone = [];   // médailles fusionnées : un seul échauffement par épreuve
            foreach ($n['events'] as $ekRaw => $mns) {
                $ek = self::ekOf($ekRaw);
                $ph = (strpos($ekRaw, '#') !== false) ? intval(substr($ekRaw, strpos($ekRaw, '#') + 1)) : $n['phase'];
                $e = $this->events[$ek];
                $suffix = ($n['chunk'] > 0 || $n['kind'] === 'row') ? '_c' . $n['id'] : '';
                $base = 'phase_' . $e['code'] . '_' . $ph . $suffix;
                $col = $this->color($e['code']);
                $ts = $n['evTargets'][$ekRaw];
                // échauffement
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

        // attentes entre phases
        $stats = [];
        $totalWait = 0; $maxWait = 0;
        foreach ($evStats as $ek => $list) {
            usort($list, fn($a, $b) => $a['start'] <=> $b['start']);
            $wait = 0; $mx = 0; $prevEnd = 0; $firstStart = PHP_INT_MAX;
            foreach ($list as $it) {
                $firstStart = min($firstStart, $it['warm'] > 0 ? $it['ws'] : $it['start']);
                $prevEnd = max($prevEnd, $it['end']);
                // phase précédente : plus petite phase strictement antérieure (1 et 0 suivent la 1/2)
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
