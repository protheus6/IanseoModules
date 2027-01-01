<?php
/**
 * Models for the PlanQualifs module
 *
 */

require_once('Common/Fun_Sessions.inc.php'); // GetSessions(), used by QP_TourInfo

// ---------------------------------------------------------------
// QP_TourInfo : tournament info + session list
// ---------------------------------------------------------------
class QP_TourInfo
{
    public $id;
    public $code      = '';
    public $name      = '';
    public $shortName = '';
    public $sessions  = [];

    public function __construct(int $tId)
    {
        $this->id = $tId;
        $this->load();
    }

    private function load()
    {
        $sql = "SELECT ToId, ToCode, ToName, ToNameShort
                FROM Tournament
                WHERE ToId = " . intval($this->id);
        $rs = safe_r_sql($sql);
        if ($r = safe_fetch($rs)) {
            $this->name      = $r->ToName;
            $this->shortName = $r->ToNameShort;
            $this->code      = $r->ToCode;
        }

        // Reuses the shared Session helper (Common/Fun_Sessions.inc.php) instead of
        // a hand-rolled query: it already selects/filters/orders qualification sessions.
        foreach (GetSessions('Q', false, null, $this->id) as $r) {
            $s       = new stdClass();
            $s->id   = intval($r->SesOrder);
            $s->name = $r->SesName;
            $this->sessions[$s->id] = $s;
        }
    }
}

// ---------------------------------------------------------------
// QP_Blason : target face type information
// ---------------------------------------------------------------
class QP_Blason
{
    public $id           = 0;
    public $name         = '';
    public $classes      = '';
    public $targetName   = '';
    public $targetId     = 0;
    public $diameter     = 0;
    public $imgH         = 1;
    public $imgV         = 2;
    public $imgTaille    = 40; // display width in px (same logic as ImgTFace::taille)
    public $imgNbArcher  = 0;
    public $label        = '';
    public $svgFile      = '0.svg'; //'Empty.svg';
    public $count        = 0; // archer count
    public $physicalCount = 0; // number of physical target faces needed
    public $alias        = ''; // custom display name (empty = uses $name)
    public $distances    = []; // [dist => dist] unique distances in meters

    // ---------------------------------------------------------------
    // Custom aliases by targetName-diameter key
    // Edit here to rename a target face type in the summary
    // ---------------------------------------------------------------
    public static function aliasForKey(string $key): string
    {
        static $aliasMap = [];
        if(empty($aliasMap)) {
            $aliasMap = [
                'TrgIndComplete-40'  => get_text('TrgIndComplete'). ' 40cm',
                'TrgIndSmall-40'     => get_text('TrgIndSmall'). ' 40cm',
                'TrgCOIndSmall-40'   => get_text('TrgCOIndSmall'). ' 40cm',
                'TrgProAMIndVegasSmall-40'  => 'Vegas 40cm',
                'TrgVegasFR-40'  => 'Vegas FR 40cm',
                'TrgIndComplete-60'  => get_text('TrgIndComplete'). ' 60cm',
                'TrgIndSmall-60'     => get_text('TrgIndSmall'). ' 60cm',
                'TrgIndComplete-80'  => get_text('TrgIndComplete'). ' 80cm',
                'TrgCOOutdoor-80'    => get_text('TrgCOOutdoor'). ' 80cm',
                'TrgOutdoor-80'      => get_text('TargetFace'). ' 80cm',
                'TrgOutdoor-122'     => get_text('TargetFace'). ' 122cm',
                'TrgFrBeursault-45'  => get_text('TrgFrBeursault'). ' 45cm',
            ];
        }

        return $aliasMap[$key] ?? '';
    }

    // Returns the display name: alias if set, otherwise $name
    public function displayName(): string
    {
        return ($this->alias !== '') ? $this->alias : $this->name;
    }

    // Compound ("CO") target face: flagged so the UI can highlight it, since it's
    // easy to mix up with the look-alike CL face (same mechanism as the Final module).
    public function isCO(): bool
    {
        return strpos($this->targetName, 'CO') !== false;
    }

    /**
     * Physical compatibility key: two target faces with the same key
     * can coexist on the same column of a target.
     * CL and CO trispot 40 are physically identical → same key.
     */
    public function physicalCompatKey(): string
    {
        static $compatMap = [
            'TrgIndSmall-40'   => 'trispot40',
            'TrgCOIndSmall-40' => 'trispot40',
        ];
        $key = $this->targetName . '-' . $this->diameter;
        return $compatMap[$key] ?? $key;
    }

    // Returns SVG file + px size for a targetName-diameter key
    public static function svgForKey(string $key): string
    {
        static $svgMap = [
            'TrgIndComplete-40'  => '1.svg', //'D40.svg',
            'TrgIndSmall-40'     => '2.svg', //'D40TCL.svg',
            'TrgCOIndSmall-40'   =>  '4.svg', //'D40TCO.svg',
            'TrgProAMIndVegasSmall-40'  => '16.svg', //'D40V.svg',
            'TrgVegasFR-40'  => '200.svg',
            'TrgIndComplete-60'  => '1.svg', //'D60.svg',
            'TrgIndSmall-60'     => '2.svg', //'D60T.svg',
            'TrgIndComplete-80'  => '1.svg', //'D80.svg',
            'TrgCOOutdoor-80'    => '9.svg', //'D80R.svg',
            'TrgOutdoor-80'      => '1.svg', //'D80.svg',
            'TrgOutdoor-122'     => '5.svg', //'D122.svg',
            'TrgFrBeursault-45'  => '27.svg',//'Beursault.svg',
        ];
        return $svgMap[$key] ?? '0.svg'; //'Empty.svg';
    }

    // Returns the display width in px (same as ImgTFace::taille)
    public static function tailleForKey(string $key): int
    {
        static $tailleMap = [
            'TrgIndComplete-40'  => 40,
            'TrgIndSmall-40'     => 20,
            'TrgCOIndSmall-40'   => 20,
            'TrgProAMIndVegasSmall-40'  => 40,
            'TrgVegasFR-40'  => 40,
            'TrgIndComplete-60'  => 60,
            'TrgIndSmall-60'     => 30,
            'TrgIndComplete-80'  => 80,
            'TrgCOOutdoor-80'    => 40,
            'TrgOutdoor-80'      => 80,
            'TrgOutdoor-122'     => 122,
            'TrgFrBeursault-45'  => 70,
        ];
        return $tailleMap[$key] ?? 40;
    }

    // Order coefficient for a targetName-diameter key (target face order)
    // 40cm Trispot CO → ×5, other 40cm → ×2, others → ×1
    public static function orderCoeffForKey(string $key): int
    {
        static $coeffMap = [
            'TrgCOIndSmall-40'          => 5,
            'TrgIndComplete-40'         => 2,
            'TrgIndSmall-40'            => 2,
            'TrgProAMIndVegasSmall-40'  => 2,
            'TrgVegasFR-40'  => 2,
        ];
        return $coeffMap[$key] ?? 1;
    }

    // Calculates archer count from h+v (ImgTFace::getNbArcher logic)
    public function calcNbArcher()
    {
        $sum = $this->imgV + $this->imgH;
        switch ($sum) {
            case 3: $this->imgNbArcher = 1; break;
            case 4: $this->imgNbArcher = 2; break;
            case 6: $this->imgNbArcher = 4; break;
            default: $this->imgNbArcher = 0;
        }
    }
}

// ---------------------------------------------------------------
// QP_Participant : registered archer
// ---------------------------------------------------------------
class QP_Participant
{
    public $id           = 0;
    public $structId     = 0;
    public $license      = '';
    public $structName   = '';
    public $arme         = '';
    public $classe       = '';
    public $nom          = '';
    public $prenom       = '';
    public $target       = 0;
    public $distance     = 0; // distance value (TournamentDistances.TdDist1 or Td1)
    public $distanceName = ''; // distance label as set in ianseo (TournamentDistances.Td1, e.g. '70m-1', '50y')
    public $letter       = '';
    public $targetId     = 0;
    public $blason       = null;  // QP_Blason
    public $isUnassigned = false; // true if QuSession = 0 (no session assigned)
    public $wheelchair   = false; // true if Entries.EnWChair = 1
    public $iocCode      = '';    // Entries.EnIocCode: lookup table of the archer (FRA = FFTA licence)

    public function getCible(): string
    {
        return ($this->target > 0) ? $this->target . $this->letter : '';
    }

    public function getNomCourt(): string
    {
        return mb_substr($this->prenom, 0, 1) . '.' . $this->nom;
    }

    public function getCategory(): string
    {
        return $this->arme . $this->classe;
    }

    // Distance with the unit of the ianseo label: number + unit only ('18y-1' or '18 y - 1' → '18y'),
    // the distance value if the label does not start with a number
    public function getDistanceName(): string
    {
        if (preg_match('/^\s*(\d+)\s*(\p{L}*)/u', $this->distanceName, $m)) {
            return $m[1] . $m[2];
        }
        return (string)$this->distance;
    }
}

// ---------------------------------------------------------------
// QP_Distance
// ---------------------------------------------------------------
class QP_Distance
{
    public $day          = '';
    public $warmStart    = '';
    public $start        = '';
    public $targets      = 0;
    public $distance     = 0;
    public $name         = ''; // distance with its unit, from the ianseo label (see QP_Participant::getDistanceName)
    public $sameDistance = true;
    public $ath          = 0;
    public $id           = 0;
}

// ---------------------------------------------------------------
// QP_Vague : a position on a target (A/B/C/D)
// ---------------------------------------------------------------
class QP_Vague
{
    public $target  = 0;
    public $order   = 0;
    public $label   = '';
    public $overlay = false;
    public $participant = null; // QP_Participant|null
    public $duplicates  = [];   // other archers wrongly set on the same letter

    /** Everyone standing on this position (more than one = conflict). */
    public function archers(): array
    {
        return $this->participant ? array_merge([$this->participant], $this->duplicates) : [];
    }
    public $blason      = null; // QP_Blason|null
}

// ---------------------------------------------------------------
// QP_Cat : category for the picking list
// ---------------------------------------------------------------
class QP_Cat
{
    public $name      = '';
    public $count     = 0;
    public $distances = []; // [dist => distance label] unique distances
}

// ---------------------------------------------------------------
// QP_Session : complete data for a qualification session
// ---------------------------------------------------------------
class QP_Session
{
    public $tour;            // QP_TourInfo
    public $name         = '';
    public $day          = '';
    public $warmStart    = '';
    public $start        = '';
    public $targets      = 0;
    public $firstTarget  = 1; // Session.SesFirstTarget: real number of the session's first target (targets are numbered firstTarget..firstTarget+targets-1, not always 1..targets)
    public $ath          = 0;
    public $order        = 0;
    public $distances    = [];
    public $participants = [];
    public $blasons      = [];
    public $categories   = [];

    /**
     * @param int    $tId       Tournament ID
     * @param int    $sessOrder Session number
     * @param int    $tfId      Filter by face TfId (0 = all)
     * @param int    $cibleNum  Filter by target number (0 = all)
     * @param string $cat       Filter by category ('' = all)
     */
    public function __construct(int $tId, int $sessOrder = 1, int $tfId = 0, int $cibleNum = 0, string $cat = '', string $blasonAlias = '', int $distFilter = 0, int $structFilter = 0)
    {
        $this->tour  = new QP_TourInfo($tId);
        $this->order = $sessOrder;
        $this->loadSession();
        $this->loadBlasons();
        $this->loadParticipants($tfId, $cibleNum, $cat, $blasonAlias, $distFilter);
        // Structure group of the picking list ('pickingList' action)
        if ($structFilter > 0) {
            $this->participants = array_filter($this->participants, fn($p) => $p->structId === $structFilter);
        }
        usort($this->participants, fn($a, $b) => strcmp($a->structName, $b->structName));
        usort($this->categories,  fn($a, $b) => strcmp($a->name, $b->name));
    }

    private function loadSession()
    {
        $sql = "SELECT D.DiSession, D.DiDistance, D.DiDay, D.DiWarmStart, D.DiStart,
                       S.SesOrder, S.SesName, S.SesTar4Session, S.SesAth4Target, S.SesFirstTarget
                FROM DistanceInformation D
                INNER JOIN Session S
                    ON S.SesType = 'Q'
                    AND S.SesOrder = D.DiSession
                    AND S.SesTournament = D.DiTournament
                WHERE D.DiTournament = " . intval($this->tour->id) . "
                  AND S.SesOrder = " . intval($this->order) . "
                ORDER BY D.DiSession, D.DiDistance";
        $rs = safe_r_sql($sql);
        $first = true;
        while ($r = safe_fetch($rs)) {
            if ($first) {
                $this->name      = $r->SesName;
                $this->day       = $r->DiDay;
                $this->warmStart = $r->DiWarmStart;
                $this->start     = $r->DiStart;
                $this->targets     = intval($r->SesTar4Session);
                $this->ath         = intval($r->SesAth4Target);
                $this->firstTarget = max(1, intval($r->SesFirstTarget));
                $first = false;
            }
            $d              = new QP_Distance();
            $d->id          = $r->DiDistance;
            $d->day         = $r->DiDay;
            $d->warmStart   = $r->DiWarmStart;
            $d->start       = $r->DiStart;
            $d->targets     = intval($r->SesTar4Session);
            $d->ath         = intval($r->SesAth4Target);
            $this->distances[$d->id] = $d;
        }
    }

    private function loadBlasons()
    {
        // targetName-diameter → imgH, imgV, label mapping
        static $imgMap = [
            'TrgIndComplete-40'  => [1, 2, '⌀40'],
            'TrgIndSmall-40'     => [2, 1, 'CL'],
            'TrgCOIndSmall-40'   => [2, 1, 'CO'],
            'TrgProAMIndVegasSmall-40'  => [1, 2, 'Vegas'],
            'TrgVegasFR-40'  => [1, 2, 'Vegas'],
            'TrgIndComplete-60'  => [2, 2, '⌀60'],
            'TrgIndSmall-60'     => [2, 2, '⌀60T'],
            'TrgIndComplete-80'  => [2, 4, '⌀80'],
            'TrgCOOutdoor-80'    => [1, 2, '⌀80CO'],
            'TrgOutdoor-80'      => [2, 4, '⌀80'],
            'TrgOutdoor-122'     => [2, 4, '⌀122'],
            'TrgFrBeursault-45'  => [2, 4, 'Beursault'],
        ];

        $sql = "SELECT TF.TfId, TF.TfName, TF.TfClasses,
                       TF.TfT1, TF.TfW1,
                       T.TarId, T.TarDescr
                FROM TargetFaces TF
                INNER JOIN Targets T ON T.TarId = TF.TfT1
                WHERE TF.TfTournament = " . intval($this->tour->id) . "
                ORDER BY TF.TfId";
        $rs = safe_r_sql($sql);
        while ($r = safe_fetch($rs)) {
            $b              = new QP_Blason();
            $b->id          = intval($r->TfId);
            $b->name        = $r->TfName;
            $b->classes     = $r->TfClasses;
            $b->targetName  = $r->TarDescr;
            $b->targetId    = intval($r->TarId);
            $b->diameter    = intval($r->TfW1);
            $key            = $r->TarDescr . '-' . intval($r->TfW1);
            if (isset($imgMap[$key])) {
                $b->imgH  = $imgMap[$key][0];
                $b->imgV  = $imgMap[$key][1];
                $b->label = $imgMap[$key][2];
            } else {
                $b->imgH  = 1;
                $b->imgV  = 2;
                $b->label = '⌀' . $b->diameter;
            }
            $b->svgFile   = QP_Blason::svgForKey($key);
            $b->imgTaille = QP_Blason::tailleForKey($key);
            $b->alias     = QP_Blason::aliasForKey($key);
            $b->calcNbArcher();
            $this->blasons[$b->id] = $b;
        }
    }

    private function loadParticipants(int $tfId = 0, int $cibleNum = 0, string $cat = '', string $blasonAlias = '', int $distFilter = 0)
    {
        $sql = "SELECT E.EnId, E.EnCode, E.EnDivision, E.EnClass,
                       E.EnCountry, E.EnName, E.EnFirstName,
                       E.EnTargetFace, E.EnWChair, E.EnIocCode,
                       C.CoName,
                       Q.QuSession, Q.QuTarget, Q.QuLetter,
                       TF.TfId, TF.TfName,
                       TD.TdDist1,
					   TD.Td1
                FROM Entries E
                INNER JOIN Countries C
                    ON E.EnCountry = C.CoId AND E.EnTournament = C.CoTournament
                INNER JOIN TargetFaces TF
                    ON E.EnTargetFace = TF.TfId AND E.EnTournament = TF.TfTournament
                INNER JOIN Qualifications Q
                    ON E.EnId = Q.QuId
                LEFT JOIN TournamentDistances TD
                    ON E.EnTournament = TD.TdTournament
                    AND CONCAT(TRIM(E.EnDivision), TRIM(E.EnClass)) LIKE TD.TdClasses
                WHERE E.EnAthlete = 1 AND E.EnTournament = " . intval($this->tour->id) . "
                  AND Q.QuSession = " . intval($this->order);

        if ($cibleNum > 0) {
            $sql .= " AND Q.QuTarget = " . intval($cibleNum);
        }
        $sql .= " ORDER BY Q.QuTarget, Q.QuLetter";

        $rs = safe_r_sql($sql);
        while ($r = safe_fetch($rs)) {
            // Filter by target face if requested
            if ($tfId > 0 && intval($r->TfId) !== $tfId) {
                continue;
            }
			$rDistance = intval($r->TdDist1);
			if($rDistance === 0) {
				$rDistance = intval($r->Td1);
			}
            $p              = new QP_Participant();
            $p->id          = intval($r->EnId);
            $p->structId    = intval($r->EnCountry);
            $p->targetId    = intval($r->TfId);
            $p->nom         = $r->EnFirstName;
            $p->prenom      = $r->EnName;
            $p->license     = $r->EnCode;
            $p->structName  = $r->CoName;
            $p->arme        = $r->EnDivision;
            $p->classe      = $r->EnClass;
            $p->target      = intval($r->QuTarget);
            $p->letter      = $r->QuLetter;
            $p->distance    = $rDistance;
            $p->distanceName = (string)$r->Td1;
            $p->blason      = $this->blasons[$p->targetId] ?? null;
            $p->wheelchair  = !empty($r->EnWChair);
            $p->iocCode     = (string)$r->EnIocCode;

            // Filter by category if requested
            if ($cat !== '' && $p->getCategory() !== $cat) {
                continue;
            }

            // Filter by target face alias (physical group) if requested
            if ($blasonAlias !== '' && ($p->blason === null || $p->blason->displayName() !== $blasonAlias)) {
                continue;
            }

            // Filter by distance if requested
            if ($distFilter > 0 && $p->distance !== $distFilter) {
                continue;
            }

            $catKey = $p->getCategory();
            if (!isset($this->categories[$catKey])) {
                $c        = new QP_Cat();
                $c->name  = $catKey;
                $this->categories[$catKey] = $c;
            }
            $this->categories[$catKey]->count++;
            if ($p->distance > 0) {
                $this->categories[$catKey]->distances[$p->distance] = $p->getDistanceName();
            }

            if (isset($this->blasons[$p->targetId])) {
                $b = $this->blasons[$p->targetId];
                $b->count++;
                if ($p->distance > 0) {
                    $b->distances[$p->distance] = $p->distance;
                }
                // Physical face count = number of distinct columns (target + group A/C or B/D)
                // using this face type.
                // For imgNbArcher=1 (H1V2, H2V1): 1 face per archer → physical count = archer count
                // For imgNbArcher>=2 (H2V2, H2V4): 1 face per column → count distinct columns
            }
            // Accumulate into a temporary array for post-load recalculation
            $this->participants[$p->id] = $p;
        }

        // Recalculate physicalCount after full load
        $colUsage   = []; // [tfId][target-column] → 60cm faces etc. (1 face per AC/BD column)
        $cibleUsage = []; // [tfId][target]        → large faces (1 face per target: 122, 80…)
        foreach ($this->participants as $p) {
            if (!isset($this->blasons[$p->targetId])) continue;
            $b = $this->blasons[$p->targetId];
            if ($b->imgNbArcher <= 1) {
                // 1 face per archer (40cm full, trispot, CO…)
                $b->physicalCount = $b->count;
            } elseif ($b->imgV >= 4) {
                // Full-target face (122cm, 80cm outdoor…):
                // all archers on the same target share 1 physical face.
                // Unplaced archers (target=0): unique key per archer to avoid under-counting.
                $cibleKey = $p->target > 0 ? $p->target : ('u' . $p->id);
                $cibleUsage[$p->targetId][$cibleKey] = true;
                $b->physicalCount = count($cibleUsage[$p->targetId]);
            } else {
                // Face per column (60cm…): 1 face per (target, AC/BD column) pair
                $groupe = in_array($p->letter, ['A', 'C']) ? 'AC' : 'BD';
                $key    = $p->target . '-' . $groupe;
                $colUsage[$p->targetId][$key] = true;
                $b->physicalCount = count($colUsage[$p->targetId]);
            }
        }
    }

    /** List of target faces in use with count > 0 */
    public function blasonCount(): array
    {
        return array_filter($this->blasons, fn($b) => $b->count > 0);
    }

    /**
     * List of target faces grouped by alias (displayName).
     * Faces sharing the same alias are merged: physicalCount summed,
     * imgTaille/svgFile/imgNbArcher taken from the first match.
     * Returns an array indexed by alias.
     */
    public function blasonCountGrouped(): array
    {
        $grouped = [];
        foreach ($this->blasons as $b) {
            if ($b->count <= 0) continue;
            $key = $b->displayName();
            if (!isset($grouped[$key])) {
                $g                = clone $b;
                $g->physicalCount = $b->physicalCount;
                $grouped[$key]    = $g;
            } else {
                $grouped[$key]->physicalCount += $b->physicalCount;
                $grouped[$key]->count         += $b->count;
                $grouped[$key]->distances     += $b->distances;
            }
        }
        return $grouped;
    }

    public function listByCategory(): array
    {
        return $this->categories;
    }

    /**
     * List of distinct (alias, distance) groups for the target face accordion.
     * The same face type shot at different distances produces N separate entries.
     * Returns [ key => ['alias'=>str, 'distance'=>int, 'distanceName'=>str, 'blason'=>QP_Blason] ]
     * sorted by alias then ascending distance.
     */
    public function blasonDistanceGroups(): array
    {
        $groups = [];
        foreach ($this->participants as $p) {
            if (!isset($this->blasons[$p->targetId])) continue;
            $b     = $this->blasons[$p->targetId];
            $alias = $b->displayName();
            $dist  = $p->distance;
            $key   = $alias . '||' . $dist;
            if (!isset($groups[$key])) {
                $groups[$key] = ['alias' => $alias, 'distance' => $dist, 'distanceName' => $p->getDistanceName(), 'blason' => $b];
            }
        }
        uasort($groups, function ($a, $b) {
            $cmp = strcmp($a['alias'], $b['alias']);
            return $cmp !== 0 ? $cmp : ($a['distance'] - $b['distance']);
        });
        return $groups;
    }
}

// ---------------------------------------------------------------
// QP_Cible : target detail (for AJAX)
// ---------------------------------------------------------------
class QP_Cible
{
    public $tour;
    public $num       = 0;
    public $ath       = 0;
    public $order     = 0;
    public $warnLevel = 0;
    public $distance;
    public $participants = [];
    public $blasons      = [];
    public $vagues       = [];

    private static $labels = [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D', 5 => 'E', 6 => 'F', 7 => 'G', 8 => 'H'];

    public function __construct(int $tId, int $sessOrder = 1, int $cibleNum = 0, ?QP_Session $shared = null)
    {
        $this->order    = $sessOrder;
        $this->num      = $cibleNum;
        $this->distance = new QP_Distance();
        // Always goes through QP_Session, scoped to this one target when no shared
        // session is given: it already has the loadSession()/loadBlasons()/
        // loadParticipants() logic, so QP_Cible doesn't need its own copy of it.
        $this->loadFromSession($shared ?? new QP_Session($tId, $sessOrder, 0, $cibleNum));
        $this->makeVagues();
        $this->setDistance();
        $this->setWarnLevel();
    }

    /**
     * Builds this target from an already-loaded QP_Session instead of re-running
     * loadSession()/loadBlasons()/loadParticipants(): those three queries return
     * the same rows for every target of a session, so a page rendering all targets
     * at once (see Qualification/index.php) should load them only once via
     * QP_Session and reuse them here instead of repeating them per target.
     */
    private function loadFromSession(QP_Session $session): void
    {
        $this->tour    = $session->tour;
        $this->ath     = $session->ath;
        $this->blasons = $session->blasons;

        $first = reset($session->distances);
        if ($first !== false) {
            $this->distance->id        = $first->id;
            $this->distance->day       = $first->day;
            $this->distance->warmStart = $first->warmStart;
            $this->distance->start     = $first->start;
            $this->distance->targets   = $session->targets;
            $this->distance->ath       = $session->ath;
        }

        foreach ($session->participants as $p) {
            if ($p->target === $this->num) {
                $this->participants[$p->id] = $p;
            }
        }
    }

    private function setDistance()
    {
        $distList = array_unique(array_map(fn($p) => $p->distance, $this->participants));
        if (count($distList) === 1) {
            $this->distance->distance     = reset($distList);
            $this->distance->sameDistance = true;
        } elseif (count($distList) > 1) {
            $this->distance->distance     = reset($distList);
            $this->distance->sameDistance = false;
        }
        // Label of the displayed distance (same participant as reset($distList))
        if (!empty($this->participants)) {
            $this->distance->name = reset($this->participants)->getDistanceName();
        }
    }

    private function setWarnLevel()
    {
        $count = count($this->participants);
        if ($count === 0) {
            $this->warnLevel = 0; // Free
            return;
        }
        $full    = ($this->ath > 0 && $count >= $this->ath);
        $structs = array_unique(array_map(fn($p) => $p->structName, $this->participants));
        $oneStruct = (count($structs) === 1);

        // Majority: one structure represents more than half of the present archers
        $majority = false;
        foreach ($structs as $struct) {
            $n = count(array_filter($this->participants, fn($p) => $p->structName === $struct));
            if ($n > ($count / 2)) {
                $majority = true;
            }
        }

        if (!$this->distance->sameDistance) {
            $this->warnLevel = 4; // Mixed distances
        } elseif ($oneStruct) {
            $this->warnLevel = 3; // Single structure (full or not)
        } elseif ($majority) {
            $this->warnLevel = 2; // Majority structure
        } elseif ($full) {
            $this->warnLevel = 1; // Full
        } else {
            $this->warnLevel = 0; // Free
        }

        // Incompatible face: maximum priority (overrides other levels)
        if ($this->checkBlasonIncompatibility()) {
            $this->warnLevel = 5;
        }

        // Duplicate position: two archers on the same letter
        $letters = array_filter(array_map(fn($p) => $p->letter, $this->participants), fn($l) => $l !== '');
        if (count($letters) !== count(array_unique($letters))) {
            $this->warnLevel = 6;
        }

        // Wheelchair conflict on a column (A/C or B/D): either the wheelchair
        // archer himself is on the back row, or he is on the front row and
        // someone else is right behind him on the back row — he cannot vacate
        // the lane between the two waves, so that back spot must stay empty
        // either way. Highest priority: overrides every other level.
        foreach ($this->vagues as $v) {
            if (!$this->isBackRowOrder($v->order)) continue;
            $backIsWheelchair = isset($v->participant) && $v->participant->wheelchair;
            if ($backIsWheelchair || (isset($v->participant) && $this->isPairedWheelchairBlock($v->order))) {
                $this->warnLevel = 7;
                break;
            }
        }
    }

    private static $columnPair = [1 => 3, 2 => 4, 3 => 1, 4 => 2]; // A<->C, B<->D

    /**
     * True if $order is a "back row" position (C/D) on a standard 4-position
     * target (A/B shoot first, C/D shoot behind them in a second wave).
     */
    public function isBackRowOrder(int $order): bool
    {
        return count($this->vagues) === 4 && in_array($order, [3, 4], true);
    }

    /** True if $order is a "front row" position (A/B) on a 4-position target. */
    public function isFrontRowOrder(int $order): bool
    {
        return count($this->vagues) === 4 && in_array($order, [1, 2], true);
    }

    /** The vague on the other row of the same column (A<->C, B<->D), or null. */
    private function pairedVague(int $order): ?QP_Vague
    {
        $paired = self::$columnPair[$order] ?? null;
        return $paired !== null ? ($this->vagues[$paired] ?? null) : null;
    }

    /** The front-row vague (A or B) of the column $order (a back-row order) belongs to. */
    private function frontOfColumn(int $order): ?QP_Vague
    {
        return $this->isBackRowOrder($order) ? $this->pairedVague($order) : null;
    }

    /**
     * True if $order is a back-row slot (C/D) whose paired front-row slot
     * (A/B) already holds a wheelchair archer: no one — wheelchair or not —
     * can be dropped there, since the front archer cannot step aside for the
     * second wave.
     */
    public function isPairedWheelchairBlock(int $order): bool
    {
        $front = $this->frontOfColumn($order);
        return $front !== null && isset($front->participant) && $front->participant->wheelchair;
    }

    /**
     * True if $order is a front-row slot (A/B) whose paired back-row slot
     * (C/D) is already occupied: a wheelchair archer cannot be dropped there
     * either, for the same reason (can't vacate the lane for the archer
     * already behind him).
     */
    public function isPairedOccupiedBlock(int $order): bool
    {
        if (!$this->isFrontRowOrder($order)) return false;
        $back = $this->pairedVague($order);
        return $back !== null && isset($back->participant);
    }

    /**
     * Detects face incompatibilities on the target:
     * - Two different faces in the same column (A/C or B/D)
     * - Two different full-width faces (imgV>=4) across columns
     */
    private function checkBlasonIncompatibility(): bool
    {
        // Only waves with a real archer (not overlay)
        $real = array_filter($this->vagues, fn($v) => isset($v->participant) && isset($v->blason) && !$v->overlay);
        if (count($real) <= 1) return false;

        $colAC = array_filter($real, fn($v) => in_array($v->order, [1, 3]));
        $colBD = array_filter($real, fn($v) => in_array($v->order, [2, 4]));

        // Distinct faces in the same column (by physical key)
        if (count(array_unique(array_map(fn($v) => $v->blason->physicalCompatKey(), $colAC))) > 1) return true;
        if (count(array_unique(array_map(fn($v) => $v->blason->physicalCompatKey(), $colBD))) > 1) return true;

        // Different full-width faces (imgV>=4) across the two columns
        $bAC = !empty($colAC) ? array_values($colAC)[0]->blason : null;
        $bBD = !empty($colBD) ? array_values($colBD)[0]->blason : null;
        if ($bAC && $bBD && $bAC->physicalCompatKey() !== $bBD->physicalCompatKey()) {
            if ($bAC->imgV >= 4 || $bBD->imgV >= 4) return true;
        }

        return false;
    }

    public function makeVagues()
    {
        for ($i = 1; $i <= $this->ath; $i++) {
            $v          = new QP_Vague();
            $v->target  = $this->num;
            $v->order   = $i;
            $v->label   = self::$labels[$i] ?? (string)$i;
            foreach ($this->participants as $p) {
                if ($p->target == $this->num && $p->letter === $v->label) {
                    if ($v->participant) {
                        $v->duplicates[] = $p;
                        continue;
                    }
                    $v->participant = $p;
                    $v->blason      = $p->blason;
                }
            }
            $this->vagues[$i] = $v;
        }

        // Intra-column propagation only:
        // If a column (A/C or B/D) has at least 1 archer, propagate its face
        // to the empty positions of THE SAME column with overlay=true.
        // A completely empty column receives NOTHING (we don't know which face will come).
        $blasonAC = null; // reference face for the A/C column (orders 1,3)
        $blasonBD = null; // reference face for the B/D column (orders 2,4)
        foreach ($this->vagues as $v) {
            if (isset($v->blason) && !$v->overlay && in_array($v->order, [1, 3]) && $blasonAC === null) {
                $blasonAC = $v->blason;
            }
            if (isset($v->blason) && !$v->overlay && in_array($v->order, [2, 4]) && $blasonBD === null) {
                $blasonBD = $v->blason;
            }
        }
        // Propagate only to empty slots in the same column
        foreach ($this->vagues as $v) {
            if (isset($v->blason)) continue; // already assigned
            if (in_array($v->order, [1, 3]) && $blasonAC !== null) {
                $v->blason  = $blasonAC;
                $v->overlay = true;
            } elseif (in_array($v->order, [2, 4]) && $blasonBD !== null) {
                $v->blason  = $blasonBD;
                $v->overlay = true;
            }
            // Completely empty column → propagate nothing
        }
    }

    public function getVaguesOrdered(): array
    {
        if (count($this->vagues) > 4) {
            return [$this->vagues];
        }
        $vAC = array_values(array_filter($this->vagues, fn($v) => in_array($v->order, [1, 3])));
        $vBD = array_values(array_filter($this->vagues, fn($v) => in_array($v->order, [2, 4])));
        return [$vAC, $vBD];
    }

    /**
     * Returns true if the target uses the special 3-archer ABC layout (H1V2):
     * B top-center, A bottom-left, C bottom-right.
     * Activates when ath=3 and no present face is of a type other than H1V2.
     */
    public function is3ArcherH1V2Layout(): bool
    {
        if ($this->ath !== 3) return false;
        foreach ($this->vagues as $v) {
            if (isset($v->blason) && !$v->overlay) {
                if ($v->blason->imgH !== 1 || $v->blason->imgV !== 2) return false;
            }
        }
        return true;
    }

    /**
     * Arrangement of the target faces on this target, shared by the HTML card
     * (qp_render_cible) and the PDF target plan (PrnTargetPlan.php).
     * Returns ['type' => 'three'|'full'|'columns'|'empty', 'isU11' => bool] plus:
     *  - three  : 'slots'   => [['blason', 'overlay', 'order', 'col', 'row', 'distance']]
     *  - full   : 'blason', 'overlay', 'distance', 'orders'
     *  - columns: 'columns' => [['direction' => 'row'|'column', 'entries' => [['blason', 'overlay', 'orders', 'distance']]]]
     * 'overlay' = face shown faded, no archer shoots at it.
     */
    public function faceLayout(): array
    {
        // Align to lower for U11
        $isU11 = false;
        foreach ($this->participants as $p) {
            if (stripos($p->classe, 'U11') !== false) { $isU11 = true; break; }
        }
        $layout = ['type' => 'empty', 'isU11' => $isU11];

        $withBlason = array_filter($this->vagues, fn($v) => isset($v->blason));
        if (!$withBlason) return $layout;

        // Special 3-archer layout ABC: B top-center, A bottom-left, C bottom-right
        if ($this->is3ArcherH1V2Layout()) {
            $anyBl = reset($withBlason)->blason;
            $layout['type']  = 'three';
            $layout['slots'] = [];
            foreach ([[2, '2/4', '1'], [1, '1/3', '2'], [3, '3/5', '2']] as [$order, $col, $row]) {
                $v = $this->vagues[$order] ?? null;
                $has = $v && isset($v->blason);
                $layout['slots'][] = [
                    'blason'   => $has ? $v->blason : $anyBl,
                    'overlay'  => $has ? $v->overlay : true,
                    'order'    => $order,
                    'col'      => $col,
                    'row'      => $row,
                    'distance' => ($v && isset($v->participant)) ? $v->participant->distance : 0,
                ];
            }
            return $layout;
        }

        /*
         * H/V Rules (columns are getVaguesOrdered(), groups A/C and B/D):
         *   H2 V1 → 1 archer/face, 2 faces (1 per column)
         *   H1 V2 → 1 archer/face, 2 faces (1 per row)
         *   H2 V2 → 2 archers/face, 1 face per column
         *   H2 V4 → 4+ archers/face, 1 face all over the target
         */
        $colBlasons = []; // [colIdx] => [ ['blason'=>..., 'overlay'=>..., 'orders'=>...], ... ]
        foreach ($this->getVaguesOrdered() as $colIdx => $vaguesOrder) {
            $colBlasons[$colIdx] = [];
            $colImgH = 2; $colImgV = 2;
            foreach ($vaguesOrder as $vague) {
                if (isset($vague->blason)) {
                    $colImgH = $vague->blason->imgH;
                    $colImgV = $vague->blason->imgV;
                    break;
                }
            }

            $multiplePerCol = ($colImgH === 1) || ($colImgH >= 2 && $colImgV === 1);

            if ($multiplePerCol) {
                foreach ($vaguesOrder as $vague) {
                    if (isset($vague->blason)) {
                        $colBlasons[$colIdx][] = ['blason' => $vague->blason, 'overlay' => $vague->overlay, 'orders' => (string)$vague->order];
                    }
                }
            } else {
                foreach ($vaguesOrder as $vague) {
                    if (isset($vague->blason)) {
                        // overlay if no archer
                        $hasReal = false;
                        foreach ($vaguesOrder as $v2) {
                            if (isset($v2->blason) && !$v2->overlay) { $hasReal = true; break; }
                        }
                        $colOrders = implode(',', array_map(fn($v) => $v->order, $vaguesOrder));
                        $colBlasons[$colIdx][] = ['blason' => $vague->blason, 'overlay' => !$hasReal, 'orders' => $colOrders];
                        break;
                    }
                }
            }
        }

        // Full-width face (imgV>=4) shared by both columns
        $col0first = $colBlasons[0][0]['blason'] ?? null;
        $col1first = $colBlasons[1][0]['blason'] ?? null;
        $refBlason = $col0first ?? $col1first;
        if ($refBlason !== null
            && $refBlason->imgV >= 4
            && ($col0first === null || $col0first->id === $refBlason->id)
            && ($col1first === null || $col1first->id === $refBlason->id)) {
            $dist = 0;
            foreach ($this->participants as $p) { if ($p->distance > 0) { $dist = $p->distance; break; } }
            $layout['type']     = 'full';
            $layout['blason']   = $refBlason;
            $layout['overlay']  = !array_filter($withBlason, fn($v) => !$v->overlay);
            $layout['distance'] = $dist;
            $layout['orders']   = implode(',', array_keys($this->vagues));
            return $layout;
        }

        $layout['type']    = 'columns';
        $layout['columns'] = [];
        foreach ($colBlasons as $entries) {
            $first = $entries[0]['blason'] ?? null;
            foreach ($entries as &$entry) {
                $entry['distance'] = 0;
                foreach (explode(',', $entry['orders']) as $ord) {
                    $v = $this->vagues[intval($ord)] ?? null;
                    if ($v && isset($v->participant)) { $entry['distance'] = $v->participant->distance; break; }
                }
            }
            unset($entry);
            // H2 V1 → side by side (row), H1 V2 → stacked, H2 V2+ → 1 single face
            $layout['columns'][] = [
                'direction' => ($first && $first->imgH >= 2 && $first->imgV === 1) ? 'row' : 'column',
                'entries'   => $entries,
            ];
        }
        return $layout;
    }

    public function clear()
    {
        foreach ($this->participants as $p) {
            $sql = "UPDATE Qualifications
                    SET QuTarget = '0', QuLetter = '', QuTargetNo = ''
                    WHERE QuId = " . intval($p->id) . "
                      AND QuTarget = " . intval($this->num) . "
                      AND QuSession = " . intval($this->order);
            safe_w_sql($sql);
        }
    }
}

// ---------------------------------------------------------------
// QP_UpdateParticipant : move/assign an archer
// ---------------------------------------------------------------
class QP_UpdateParticipant
{
    private $tour;
    private $participant = null;
    private $order;
    private $ath = 0; // SesAth4Target for this session, used for the wheelchair back-row guard
    private static $letters = [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D', 5 => 'E', 6 => 'F', 7 => 'G', 8 => 'H'];

    public function __construct(int $tId, int $partId, int $sessOrder = 1)
    {
        $this->tour  = new QP_TourInfo($tId);
        $this->order = $sessOrder;
        $this->loadParticipant($partId);
        $this->loadAth();
    }

    private function loadParticipant(int $partId)
    {
        // Look in the current session OR among archers without a session (QuSession=0)
        $sql = "SELECT E.EnId, E.EnWChair, Q.QuTarget, Q.QuLetter, Q.QuSession
                FROM Entries E
                INNER JOIN Qualifications Q ON E.EnId = Q.QuId
                WHERE E.EnAthlete = 1 AND  E.EnTournament = " . intval($this->tour->id) . "
                  AND (Q.QuSession = " . intval($this->order) . " OR Q.QuSession = 0)
                  AND E.EnId = " . intval($partId);
        $rs = safe_r_sql($sql);
        if ($r = safe_fetch($rs)) {
            $p               = new QP_Participant();
            $p->id           = intval($r->EnId);
            $p->target       = intval($r->QuTarget);
            $p->letter       = $r->QuLetter;
            $p->isUnassigned = (intval($r->QuSession) === 0);
            $p->wheelchair   = !empty($r->EnWChair);
            $this->participant = $p;
        }
    }

    private function loadAth()
    {
        $sql = "SELECT SesAth4Target FROM Session
                WHERE SesType = 'Q' AND SesTournament = " . intval($this->tour->id) . "
                  AND SesOrder = " . intval($this->order);
        $rs = safe_r_sql($sql);
        if ($r = safe_fetch($rs)) {
            $this->ath = intval($r->SesAth4Target);
        }
    }

    private static $columnPair = [1 => 3, 2 => 4, 3 => 1, 4 => 2]; // A<->C, B<->D

    /**
     * True if $cLetter is a "back row" position (C/D) on a standard 4-position
     * target, mirroring QP_Cible::isBackRowOrder().
     */
    private function isBackRowOrder(int $cLetter): bool
    {
        return $this->ath === 4 && in_array($cLetter, [3, 4], true);
    }

    /** True if $cLetter is a "front row" position (A/B), mirroring QP_Cible::isFrontRowOrder(). */
    private function isFrontRowOrder(int $cLetter): bool
    {
        return $this->ath === 4 && in_array($cLetter, [1, 2], true);
    }

    /** True if the archer currently at ($cNum, $order) in this session is a wheelchair user. */
    private function wheelchairAt(int $cNum, int $order): bool
    {
        $letter = self::$letters[$order] ?? '';
        if ($letter === '') return false;
        $sql = "SELECT E.EnWChair
                FROM Entries E
                INNER JOIN Qualifications Q ON E.EnId = Q.QuId
                WHERE E.EnTournament = " . intval($this->tour->id) . "
                  AND Q.QuSession = " . intval($this->order) . "
                  AND Q.QuTarget = " . intval($cNum) . "
                  AND Q.QuLetter = " . StrSafe_DB($letter);
        $rs = safe_r_sql($sql);
        return ($r = safe_fetch($rs)) ? !empty($r->EnWChair) : false;
    }

    /** True if ($cNum, $order) in this session is currently occupied by anyone. */
    private function isOccupied(int $cNum, int $order): bool
    {
        $letter = self::$letters[$order] ?? '';
        if ($letter === '') return false;
        // QuSession/QuTarget/QuLetter are only unique within a tournament, so the
        // join on Entries + EnTournament is required here (as in wheelchairAt());
        // without it this matched the same spot reused by another tournament.
        $sql = "SELECT Q.QuId
                FROM Qualifications Q
                INNER JOIN Entries E ON E.EnId = Q.QuId
                WHERE E.EnTournament = " . intval($this->tour->id) . "
                  AND Q.QuSession = " . intval($this->order) . "
                  AND Q.QuTarget = " . intval($cNum) . "
                  AND Q.QuLetter = " . StrSafe_DB($letter);
        return safe_num_rows(safe_r_sql($sql)) > 0;
    }

    /**
     * Moves the archer to target $cNum / position $cLetter (0 = unassign).
     * Returns false without writing anything on a wheelchair conflict on the
     * destination column (A/C or B/D) — mirrors the client-side drag & drop
     * guard in qualification.js, as a safety net for requests that bypass the
     * UI:
     *  - this archer is a wheelchair user and $cLetter is the back row (C/D);
     *  - $cLetter is the back row and the paired front-row spot already holds
     *    a wheelchair archer (he can't vacate the lane for a second wave);
     *  - this archer is a wheelchair user, $cLetter is the front row (A/B),
     *    and the paired back-row spot is already occupied by someone else.
     */
    public function updateParticipant(int $cNum, int $cLetter): bool
    {
        if (!$this->participant) return false;

        if ($cNum > 0) {
            if ($this->isBackRowOrder($cLetter)) {
                $pairedFront = self::$columnPair[$cLetter] ?? null;
                if ($this->participant->wheelchair) return false;
                if ($pairedFront !== null && $this->wheelchairAt($cNum, $pairedFront)) return false;
            } elseif ($this->participant->wheelchair && $this->isFrontRowOrder($cLetter)) {
                $pairedBack = self::$columnPair[$cLetter] ?? null;
                if ($pairedBack !== null && $this->isOccupied($cNum, $pairedBack)) return false;
            }
        }

        $letterStr = self::$letters[$cLetter] ?? '';

        if ($cNum === 0) {
            $targetNo  = '';
            $letterStr = '';
        } else {
            $targetNo = $this->order . str_pad((string)$cNum, 3, '0', STR_PAD_LEFT) . $letterStr;
            // Free the spot if already occupied
            $existing = $this->getExistingAtSpot($cNum, $letterStr);
            foreach ($existing as $eid) {
                $sql = "UPDATE Qualifications
                        SET QuTarget = '0', QuLetter = '', QuTargetNo = ''
                        WHERE QuId = " . intval($eid) . "
                          AND QuSession = " . intval($this->order);
                safe_w_sql($sql);
            }
        }

        $cNumSql    = ($cNum === 0) ? "'0'" : intval($cNum);
        $letterSafe = StrSafe_DB($letterStr);
        $tnoSafe    = StrSafe_DB($targetNo);

        if ($this->participant->isUnassigned && $cNum > 0) {
            // Unassigned archer: assign to the current session AND to the target
            $sql = "UPDATE Qualifications
                    SET QuSession = " . intval($this->order) . ",
                        QuTarget = $cNumSql,
                        QuLetter = $letterSafe,
                        QuTargetNo = $tnoSafe
                    WHERE QuId = " . intval($this->participant->id);
        } else {
            $sql = "UPDATE Qualifications
                    SET QuTarget = $cNumSql,
                        QuLetter = $letterSafe,
                        QuTargetNo = $tnoSafe
                    WHERE QuId = " . intval($this->participant->id) . "
                      AND QuSession = " . intval($this->order);
        }
        safe_w_sql($sql);
        return true;
    }

    private function getExistingAtSpot(int $cNum, string $letter): array
    {
        $arr = [];
        $sql = "SELECT E.EnId
                FROM Entries E
                INNER JOIN Qualifications Q ON E.EnId = Q.QuId
                WHERE E.EnAthlete = 1 AND E.EnTournament = " . intval($this->tour->id) . "
                  AND Q.QuSession = " . intval($this->order) . "
                  AND Q.QuTarget = " . intval($cNum) . "
                  AND Q.QuLetter = " . StrSafe_DB($letter);
        $rs = safe_r_sql($sql);
        while ($r = safe_fetch($rs)) {
            $arr[] = intval($r->EnId);
        }
        return $arr;
    }
}

// ---------------------------------------------------------------
// Shared rendering helpers (used by ajax.php AND index.php for SSR)
// ---------------------------------------------------------------

// Wheelchair icon shown next to an archer's name, wherever it appears
// (picking list and target card: both reuse this same markup).
function qp_wchair_icon(bool $wheelchair): string
{
    if (!$wheelchair) return '';
    return '<i class="fa fa-wheelchair" title="' . htmlspecialchars(get_text('WheelChair', 'Tournament'), ENT_QUOTES) . '"></i> ';
}

// ---------------------------------------------------------------
// Faces Summarize (banner, #recapBlason)
// ---------------------------------------------------------------
function qp_render_blason_recap(QP_Session $session): string
{
    $items = $session->blasonCountGrouped();
    $html  = '';
    foreach ($items as $blId => $blason) {
        $html .= '<span class="pq-halo-blason qp-recap-item' . ($blason->isCO() ? ' qp-recap-item-co' : '') . '"'
               . ' data-blason-id="' . $blId . '"'
               . ' data-pq-blason="' . $blason->id . '"'
               . ' data-face="'     . htmlspecialchars($blason->displayName()) . '"'
               . ' data-count="'   . $blason->physicalCount . '">'
               . htmlspecialchars($blason->displayName()) . '&nbsp;: <strong>' . $blason->physicalCount . '</strong>'
               . '</span> ';
    }
    return $html ?: '<em style="color:#999;">'.get_text('NoTargetFace', 'DragDropTarget').'</em>';
}

// ---------------------------------------------------------------
// Printing Header Page : Faces with SVG Picture (#printBlasonBody)
// ---------------------------------------------------------------
function qp_render_blason_recap_print(QP_Session $session, string $svgBase): string
{
    $items = $session->blasonCountGrouped();

    $maxTaille = 1;
    foreach ($items as $blason) {
        if ($blason->imgTaille > $maxTaille) $maxTaille = $blason->imgTaille;
    }
    $cellSize = $maxTaille;
    $html    = '<table class="pbr-print-table">';
    $html   .= '<thead><tr>'
             . '<th>'.get_text('TargetFace').'</th>'
             . '<th>'.get_text('Type', 'Tournament').'</th>'
             . '<th>'.get_text('ParticipantsTargetFace', 'DragDropTarget').'</th>'
             . '<th>'.get_text('Quantity', 'DragDropTarget').'</th>'
             . '</tr></thead><tbody>';
    foreach ($items as $blId => $blason) {
        $svgUrl   = $svgBase . $blason->svgFile;
        $imgSize  = $blason->imgTaille; // same value as in the targets
        $imgStyle = 'width:' . $imgSize . 'px; height:auto; display:block; margin:auto;';
        $coStyle  = $blason->isCO() ? ' style="color:#c00;"' : '';
        $html   .= '<tr>'
                 . '<td class="pbr-svg-cell" style="width:' . $cellSize . 'px;height:' . $cellSize . 'px;text-align:center;vertical-align:middle;">'
                 . '<img src="' . htmlspecialchars($svgUrl) . '"'
                 . ' style="' . $imgStyle . '"'
                 . ' alt="'   . htmlspecialchars($blason->displayName()) . '">'
                 . '</td>'
                 . '<td' . $coStyle . '>' . htmlspecialchars($blason->displayName()) . '</td>'
                 . '<td style="text-align:center;">' . $blason->imgNbArcher . '</td>'
                 . '<td style="text-align:center;font-weight:bold;">' . $blason->physicalCount . '</td>'
                 . '</tr>';
    }
    $html .= '</tbody></table>';
    return $html ?: '<em style="color:#999;">'.get_text('NoTargetFace', 'DragDropTarget').'</em>';
}

// ---------------------------------------------------------------
// One archer card in the picking list (session groups, 'pickingList' action)
// ---------------------------------------------------------------
function qp_render_picking_item(QP_Participant $item, string $cat, int $sort): void
{
    $bgcol      = 'bgstru' . $item->structId;
    $affected   = $item->target > 0;
    $blasonType = isset($item->blason)
        ? 'acc-' . $item->blason->imgH . '-' . $item->blason->imgV
        : '';
    ?>
    <div class="pq-halo-archer qp-picker-item<?= $affected ? ' affected' : '' ?>"
    data-pq-struct="<?= $item->structId ?>"
    data-pq-category="<?= $cat ?>"
    data-pq-blason="<?= $item->blason->id ?>"
    data-pq-blason-alias="<?= htmlspecialchars($item->blason ? $item->blason->displayName() : '', ENT_QUOTES) ?>"
    data-pq-distance="<?= $item->distance ?>"
    data-pq-name="<?= htmlspecialchars($item->getNomCourt(), ENT_QUOTES) ?>"
    data-pq-license="<?= $item->license ?>"
    data-pq-struct-name="<?= htmlspecialchars($item->structName, ENT_QUOTES) ?>"
    data-pq-wchair="<?= $item->wheelchair ? 1 : 0 ?>"
    >
      <input type="hidden" class="archerId"   value="<?= $item->id ?>">
      <input type="hidden" class="cibleNum"   value="<?= $item->target ?>">
      <input type="hidden" class="blasonType" value="<?= $blasonType ?>">
      <!-- Row visible in target zone (ddtrg) -->
      <div class="<?= $bgcol ?> disptrg" data-struct="<?= $item->structId ?>">
        <span class="archers"><?= qp_wchair_icon($item->wheelchair) ?><?= htmlspecialchars($item->getCategory() . ' - ' . $item->getNomCourt()) ?></span>
      </div>
      <!-- Row visible in picking list (dispsrc) -->
      <div class="dispsrc <?= $bgcol ?> qp-src-card"
           data-struct="<?= $item->structId ?>">
        <span class="qp-del-archer" title="<?= htmlspecialchars(get_text('CmdDelete', 'Tournament')) ?>">✕</span>
        <?php if ($affected): ?>
          <span class="qp-check">✔</span>
        <?php endif; ?>
        <span class="archers">
          <?= qp_wchair_icon($item->wheelchair) ?>
          <?php
            if ($sort == 1) {
                echo htmlspecialchars($item->getNomCourt() . ' (' . $item->getCible() . ')');
            } else {
                echo htmlspecialchars($item->getCategory() . ' — ' . $item->getNomCourt() . ' (' . $item->getCible() . ')');
            }
          ?>
        </span><br>
        <span class="archers" style="color:#555;"><?= htmlspecialchars($item->structName) ?></span>
      </div>
    </div>
    <?php
}

// ---------------------------------------------------------------
// Archers list without session (QuSession = 0), 'unassignedList' action.
// Returns the number of archers rendered (0 = the "all assigned" message was shown instead).
// ---------------------------------------------------------------
function qp_render_unassigned_list(int $tourId): int
{
    static $imgMapU = [
        'TrgIndComplete-40'  => [1, 2, '⌀40'],
        'TrgIndSmall-40'     => [2, 1, 'CL'],
        'TrgCOIndSmall-40'   => [2, 1, 'CO'],
        'TrgVegasFR-40'      => [1, 2, 'Vegas'],
        'TrgProAMIndVegasSmall-40'  => [1, 2, 'Vegas'],
        'TrgIndComplete-60'  => [2, 2, '⌀60'],
        'TrgIndSmall-60'     => [2, 2, '⌀60T'],
        'TrgIndComplete-80'  => [2, 4, '⌀80'],
        'TrgCOOutdoor-80'    => [1, 2, '⌀80CO'],
        'TrgOutdoor-80'      => [2, 4, '⌀80'],
        'TrgOutdoor-122'     => [2, 4, '⌀122'],
        'TrgFrBeursault-45'  => [2, 4, 'Beursault'],
    ];
    $blasonMapU = [];
    $rsB = safe_r_sql("SELECT TF.TfId, TF.TfW1, T.TarDescr
                       FROM TargetFaces TF
                       INNER JOIN Targets T ON T.TarId = TF.TfT1
                       WHERE TF.TfTournament = " . intval($tourId));
    while ($rB = safe_fetch($rsB)) {
        $b           = new QP_Blason();
        $b->id       = intval($rB->TfId);
        $b->diameter = intval($rB->TfW1);
        $b->targetName = $rB->TarDescr;
        $key = $rB->TarDescr . '-' . intval($rB->TfW1);
        if (isset($imgMapU[$key])) {
            $b->imgH  = $imgMapU[$key][0];
            $b->imgV  = $imgMapU[$key][1];
            $b->label = $imgMapU[$key][2];
        }
        $b->alias = QP_Blason::aliasForKey($key);
        $blasonMapU[$b->id] = $b;
    }

    $sql = "SELECT E.EnId, E.EnCode, E.EnDivision, E.EnClass,
                   E.EnCountry, E.EnName, E.EnFirstName, E.EnTargetFace, E.EnWChair,
                   C.CoName
            FROM Entries E
            INNER JOIN Countries C
                ON E.EnCountry = C.CoId AND E.EnTournament = C.CoTournament
            LEFT JOIN Qualifications Q ON E.EnId = Q.QuId
            WHERE E.EnAthlete = 1 AND E.EnTournament = " . intval($tourId) . "
              AND (Q.QuId IS NULL OR Q.QuSession = 0 OR Q.QuSession IS NULL)
            ORDER BY E.EnName, E.EnFirstName";
    $rs    = safe_r_sql($sql);
    $count = 0;
    while ($r = safe_fetch($rs)):
        $count++;
        $blason     = $blasonMapU[intval($r->EnTargetFace)] ?? null;
        $blasonType = $blason ? 'acc-' . $blason->imgH . '-' . $blason->imgV : '';
        $structId   = intval($r->EnCountry);
        $cat        = $r->EnDivision . $r->EnClass; // same order as QP_Participant::getCategory()
        $nomCourt   = mb_substr($r->EnFirstName, 0, 1) . '.' . $r->EnName;
        $wheelchair = !empty($r->EnWChair);
        ?>
        <div class="pq-halo-archer qp-picker-item bgstru<?= $structId ?>"
            data-pq-struct="<?= $structId ?>"
            data-pq-category="<?= htmlspecialchars($cat, ENT_QUOTES) ?>"
            data-pq-blason="<?= $blason ? $blason->id : 0 ?>"
            data-pq-blason-alias="<?= htmlspecialchars($blason ? $blason->displayName() : '', ENT_QUOTES) ?>"
            data-pq-name="<?= htmlspecialchars($nomCourt, ENT_QUOTES) ?>":
            data-pq-license="<?= htmlspecialchars($r->EnCode, ENT_QUOTES) ?>"
            data-pq-struct-name="<?= htmlspecialchars($r->CoName, ENT_QUOTES) ?>"
            data-pq-wchair="<?= $wheelchair ? 1 : 0 ?>"
            >
          <input type="hidden" class="archerId"   value="<?= intval($r->EnId) ?>">
          <input type="hidden" class="cibleNum"   value="0">
          <input type="hidden" class="blasonType" value="<?= $blasonType ?>">
          <!-- Row for target zone (ddtrg) -->
          <div class="bgstru<?= $structId ?> disptrg" data-struct="<?= $structId ?>">
            <span class="archers"><?= qp_wchair_icon($wheelchair) ?><?= htmlspecialchars($cat . ' — ' . $nomCourt) ?></span>
          </div>
          <!-- Row for picking list (dispsrc) -->
          <div class="dispsrc bgstru<?= $structId ?> qp-src-card" data-struct="<?= $structId ?>">
            <span class="qp-del-archer" title="<?= htmlspecialchars(get_text('CmdDelete', 'Tournament')) ?>">✕</span>
            <span class="archers"><?= qp_wchair_icon($wheelchair) ?><?= htmlspecialchars($cat . ' — ' . $nomCourt) ?></span><br>
            <span class="archers" style="color:#555;"><?= htmlspecialchars($r->CoName) ?></span>
          </div>
        </div>
        <?php
    endwhile;
    if ($count === 0) {
        echo '<em style="color:#999; font-size:.82em; display:block; padding:4px;">'.get_text('AllPartecipantsHaveSession', 'DragDropTarget').'.</em>';
    }
    return $count;
}

// ---------------------------------------------------------------
// Faces of all sessions grouped by Alias
// Structure : $matrix[alias] = ['blason'=>QP_Blason, 'sessions'=>[sessOrder=>physicalCount]]
// ---------------------------------------------------------------
function qp_blason_matrix(int $tourId): array
{
    $tour       = new QP_TourInfo($tourId);
    $matrix     = [];
    $sessLabels = [];
    foreach ($tour->sessions as $sOrder => $sInfo) {
        $sess  = new QP_Session($tourId, $sOrder);
        $label = !empty($sInfo->name) ? $sInfo->name : get_text('Session') . ' ' . $sOrder;
        $sessLabels[$sOrder] = $label;
        foreach ($sess->blasonCountGrouped() as $alias => $blason) {
            if (!isset($matrix[$alias])) {
                $matrix[$alias] = ['blason' => $blason, 'sessions' => []];
            }
            $matrix[$alias]['sessions'][$sOrder] = $blason->physicalCount;
            // Keep the face with the largest imgTaille for the picture
            if ($blason->imgTaille > $matrix[$alias]['blason']->imgTaille) {
                $matrix[$alias]['blason'] = $blason;
            }
        }
    }
    return [$matrix, $sessLabels];
}

// ---------------------------------------------------------------
// Parse HTML for Target
// ---------------------------------------------------------------
function qp_render_cible(QP_Cible $cible, string $svgBase = '')
{
    $warnColors = [0 => 'primary', 1 => 'success', 2 => 'warning', 3 => 'danger', 4 => 'danger', 5 => 'danger', 6 => 'danger', 7 => 'danger'];
    $warnLabels = [0 => get_text('TargetFree', 'DragDropTarget'), 1 => get_text('TargetFull', 'DragDropTarget'), 2 => get_text('TargetMajority', 'DragDropTarget'), 3 => get_text('TargetUnique', 'DragDropTarget'), 4 => get_text('TargetMixDistance', 'DragDropTarget'), 5 => get_text('TargetWrongTargetFace', 'DragDropTarget'), 6 => get_text('TargetSameLetter', 'DragDropTarget'), 7 => get_text('TargetWChairBackRow', 'DragDropTarget')];
    $wc = $warnColors[$cible->warnLevel] ?? 'primary';
    $wl = $warnLabels[$cible->warnLevel] ?? '';
    $is3H1V2 = $cible->is3ArcherH1V2Layout();
    ?>
    <input type="hidden" class="cibleNum" value="<?= $cible->num ?>">

    <!-- Main Card -->
    <div class="qp-cible-card qp-border-<?= $wc ?>">
      <span class="qp-warn-badge qp-bg-<?= $wc ?>"><?= htmlspecialchars($wl) ?></span>

      <div class="qp-cible-header">
        <span class="qp-cible-move-handle" draggable="true" title="<?= htmlspecialchars(get_text('MoveTarget', 'DragDropTarget')) ?>">⠿</span>
        <span><?= get_text('IskTargetTitle','Api', $cible->num) ?><?= $cible->distance->name !== '' ? ' (' . htmlspecialchars($cible->distance->name) . ')' : '' ?></span>
        <span class="btRm" onclick="removeCibleConfirm(this)" title="<?= htmlspecialchars(get_text('UnassignTarget', 'DragDropTarget')) ?>">✕</span>
      </div>

      <!-- wave labels -->
      <div class="qp-vagues-labels">
        <?php if ($is3H1V2): ?>
          <span class="qp-vague-label">B</span>
          <span class="qp-vague-label">A/C</span>
        <?php elseif (count($cible->vagues) == 4): ?>
          <span class="qp-vague-label"><?= $cible->vagues[1]->label ?>/<?= $cible->vagues[3]->label ?></span>
          <span class="qp-vague-label"><?= $cible->vagues[2]->label ?>/<?= $cible->vagues[4]->label ?></span>
        <?php else: ?>
          <span class="qp-vague-label"><?= implode('/', array_map(fn($v) => $v->label, $cible->vagues)) ?></span>
        <?php endif; ?>
      </div>

      <?php
      $layout = $cible->faceLayout();
      $isU11  = $layout['isU11'];
      // Positions holding several archers, and the class marking the faces they use
      $dupOrders = [];
      foreach ($cible->vagues as $_v) {
          if ($_v->duplicates) $dupOrders[] = (string)$_v->order;
      }
      $dupClass = fn($orders) => array_intersect(explode(',', (string)$orders), $dupOrders) ? ' qp-dup' : '';
      ?>
      <!-- Target face display: fixed CSS height (see .qp-blasons-row) -->
      <div class="qp-blasons-row" style="<?= $isU11 ? 'align-items:flex-end;' : '' ?>">
        <?php if ($layout['type'] === 'three'): ?>
          <!-- Special 3-archer face layout ABC: B top-center, A bottom-left, C bottom-right -->
          <div style="display:grid; grid-template-columns:repeat(4,1fr); grid-template-rows:repeat(2,1fr); width:100%; height:100%;">
            <?php foreach ($layout['slots'] as $slot): $sbl = $slot['blason']; ?>
            <div class="pq-halo-blason<?= $dupClass($slot['order']) ?>"
                 data-pq-blason="<?= $sbl->id ?>"
                 data-pq-blason-alias="<?= htmlspecialchars($sbl->displayName(), ENT_QUOTES) ?>"
                 data-pq-distance="<?= $slot['distance'] ?>"
                 data-vague-orders="<?= $slot['order'] ?>"
                 style="grid-column:<?= $slot['col'] ?>; grid-row:<?= $slot['row'] ?>; display:flex; flex-direction:column; justify-content:center; align-items:center; <?= $slot['overlay'] ? 'opacity:.35;' : '' ?>">
              <?php if ($svgBase): ?>
                <img src="<?= htmlspecialchars($svgBase . $sbl->svgFile) ?>"
                     alt="<?= htmlspecialchars($sbl->label) ?>"
                     title="<?= htmlspecialchars($sbl->name) ?>"
                     style="width:<?= $sbl->imgTaille ?>px; height:auto; display:block; margin:auto;">
                <div class="qp-cible-subtitle<?= $sbl->isCO() ? ' qp-cible-subtitle-co' : '' ?>"><?= htmlspecialchars($sbl->label) ?></div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
        <?php elseif ($layout['type'] === 'full'): $full = $layout['blason']; ?>
            <!-- Full-width target face (imgV>=4) -->
            <div class="pq-halo-blason<?= $dupClass($layout['orders']) ?>" style="flex:1; display:flex; flex-direction:column; align-items:center; <?= $layout['overlay'] ? 'opacity:.35;' : '' ?>"
			data-pq-blason="<?= $full->id ?>"
			data-pq-blason-alias="<?= htmlspecialchars($full->displayName(), ENT_QUOTES) ?>"
			data-pq-distance="<?= $layout['distance'] ?>"
			data-vague-orders="<?= $layout['orders'] ?>"
			>
              <?php if ($isU11): ?>
              <div class="qp-cible-subtitle<?= $full->isCO() ? ' qp-cible-subtitle-co' : '' ?>"><?= htmlspecialchars($full->label) ?></div>
              <?php endif; ?>
              <?php if ($svgBase): ?>
                <img src="<?= htmlspecialchars($svgBase . $full->svgFile) ?>"
                     alt="<?= htmlspecialchars($full->label) ?>"
                     title="<?= htmlspecialchars($full->name) ?>"
                     style="max-width:<?= $full->imgTaille ?>px; max-height:106px; width:auto; height:auto; display:block; margin:auto;">
              <?php endif; ?>
              <?php if (!$isU11): ?>
              <div class="qp-cible-subtitle<?= $full->isCO() ? ' qp-cible-subtitle-co' : '' ?>"><?= htmlspecialchars($full->label) ?></div>
              <?php endif; ?>
            </div>
        <?php elseif ($layout['type'] === 'columns'): ?>
            <!-- Target faces per column -->
            <?php foreach ($layout['columns'] as $column): ?>
              <div style="flex:1; display:flex; flex-direction:<?= $column['direction'] ?>; align-items:center; justify-content:center; gap:2px;">
                <?php foreach ($column['entries'] as $entry): $blason = $entry['blason']; ?>
                  <?php if ($svgBase): ?>
                    <div class="pq-halo-blason<?= $dupClass($entry['orders']) ?>" style="<?= $entry['overlay'] ? 'opacity:.35;' : '' ?>display:flex; flex-direction:column; align-items:center;"
					data-pq-blason="<?= $blason->id ?>"
					data-pq-blason-alias="<?= htmlspecialchars($blason->displayName(), ENT_QUOTES) ?>"
					data-pq-distance="<?= $entry['distance'] ?>"
					data-vague-orders="<?= $entry['orders'] ?>"
					>
                      <img src="<?= htmlspecialchars($svgBase . $blason->svgFile) ?>"
                           alt="<?= htmlspecialchars($blason->label) ?>"
                           title="<?= htmlspecialchars($blason->name) ?>"
                           style="width:<?= $blason->imgTaille ?>px; height:auto; display:block; margin:auto;">
                      <div class="qp-cible-subtitle<?= $blason->isCO() ? ' qp-cible-subtitle-co' : '' ?>"><?= htmlspecialchars($blason->label) ?></div>
                    </div>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
        <?php else: ?>
          <!-- Empty target -->
          <?php if ($svgBase): ?>
            <img src="<?= htmlspecialchars($svgBase . '0.svg') ?>"
                 alt="Vide"
                 style="width:40px; height:auto; opacity:.2; display:block; margin:auto;">
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <!-- Archer names zone (drag & drop) -->
    <?php
    $refBTfor3 = '';
    if ($is3H1V2) {
        foreach ($cible->vagues as $_v) {
            if (isset($_v->blason)) { $refBTfor3 = 'acc-' . $_v->blason->imgH . '-' . $_v->blason->imgV; break; }
        }
    }
    ?>
    <div id="cb<?= $cible->num ?>" class="qp-cible-names nameArcher qp-border-<?= $wc ?>">
      <?php if ($is3H1V2): ?>
        <?php
        // ABC order (1, 2, 3) for the archer row
        $slots3dd = [
            $cible->vagues[1] ?? null,
            $cible->vagues[2] ?? null,
            $cible->vagues[3] ?? null,
        ];
        ?>
        <?php foreach ($slots3dd as $vague):
          if (!$vague) continue;
          $blasonType = isset($vague->blason) ? 'acc-' . $vague->blason->imgH . '-' . $vague->blason->imgV : $refBTfor3;
          $catClass   = isset($vague->participant) ? 'tcat-' . htmlspecialchars($vague->participant->getCategory()) : '';
        ?>
          <div class="qp-vague-slot <?= isset($vague->blason) ? 'tgl-' . $vague->blason->id : '' ?> <?= $catClass ?>">
            <input type="hidden" class="cibleNum"    value="<?= $vague->target ?>">
            <input type="hidden" class="cibleLetter" value="<?= $vague->order ?>">
            <div class="qp-vague-slot-label"><?= $vague->label ?></div>
            <div class="dragula-container ddtrg <?= $blasonType ?>" style="min-height:50px;" data-wchair-block="<?= $cible->isBackRowOrder($vague->order) ? 1 : 0 ?>">
              <?php foreach ($vague->archers() as $arch): ?>
                <div class="pq-halo-archer qp-picker-item<?= $vague->duplicates ? ' qp-dup' : '' ?>" id="archer-container"
                     data-pq-struct="<?= $arch->structId ?>"
                     data-pq-category="<?= $arch->getCategory() ?>"
                     data-pq-blason="<?= isset($vague->blason) ? ($arch->blason->id ?? 0) : 0 ?>"
                     data-pq-blason-alias="<?= htmlspecialchars($arch->blason ? $arch->blason->displayName() : '', ENT_QUOTES) ?>"
                     data-pq-distance="<?= $arch->distance ?>"
                     data-pq-wchair="<?= $arch->wheelchair ? 1 : 0 ?>">
                  <input type="hidden" class="blasonType" value="<?= $blasonType ?>">
                  <input type="hidden" class="archerId"   value="<?= $arch->id ?>">
                  <input type="hidden" class="cibleNum"   value="<?= $arch->target ?>">
                  <div class="bgstru<?= $arch->structId ?> disptrg" data-struct="<?= $arch->structId ?>">
                    <span class="archers">
                      <?= qp_wchair_icon($arch->wheelchair) ?><?= htmlspecialchars($arch->getCategory() . ' — ' . $arch->getNomCourt()) ?>
                    </span>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <?php foreach ([$cible->vagues] as $vaguesOrder):   // foreach ($cible->getVaguesOrdered() as $vaguesOrder):?>
          <?php foreach ($vaguesOrder as $vague): ?>
            <?php
              $blasonType = isset($vague->blason) ? 'acc-' . $vague->blason->imgH . '-' . $vague->blason->imgV : '';
              $catClass   = isset($vague->participant) ? 'tcat-' . htmlspecialchars($vague->participant->getCategory()) : '';
            ?>
            <div class="qp-vague-slot <?= isset($vague->blason) ? 'tgl-' . $vague->blason->id : '' ?> <?= $catClass ?>">
              <input type="hidden" class="cibleNum"    value="<?= $vague->target ?>">
              <input type="hidden" class="cibleLetter" value="<?= $vague->order ?>">
              <div class="qp-vague-slot-label"><?= $vague->label ?></div>
              <div class="dragula-container ddtrg <?= $blasonType ?>" style="min-height:50px;"
                   data-wchair-block="<?= $cible->isBackRowOrder($vague->order) ? 1 : 0 ?>"
                   data-wchair-paired-block="<?= $cible->isPairedWheelchairBlock($vague->order) ? 1 : 0 ?>"
                   data-wchair-front-block="<?= $cible->isPairedOccupiedBlock($vague->order) ? 1 : 0 ?>">
                <?php foreach ($vague->archers() as $arch): ?>
                  <div class="pq-halo-archer qp-picker-item<?= $vague->duplicates ? ' qp-dup' : '' ?>" id="archer-container"
                       data-pq-struct="<?= $arch->structId ?>"
                       data-pq-category="<?= $arch->getCategory() ?>"
                       data-pq-blason="<?= ($arch->blason->id ?? 0) ?>"
                       data-pq-blason-alias="<?= htmlspecialchars($arch->blason ? $arch->blason->displayName() : '', ENT_QUOTES) ?>"
                       data-pq-distance="<?= $arch->distance ?>"
                       data-pq-wchair="<?= $arch->wheelchair ? 1 : 0 ?>">
                    <input type="hidden" class="blasonType" value="<?= $blasonType ?>">
                    <input type="hidden" class="archerId"   value="<?= $arch->id ?>">
                    <input type="hidden" class="cibleNum"   value="<?= $arch->target ?>">
                    <div class="bgstru<?= $arch->structId ?> disptrg"
                         data-struct="<?= $arch->structId ?>">
                      <span class="archers">
                        <?= qp_wchair_icon($arch->wheelchair) ?><?= htmlspecialchars($arch->getCategory() . ' — ' . $arch->getNomCourt()) ?>
                      </span>
                    </div>
                  </div>
                <?php endforeach; ?>
                <?php if (!$vague->participant && $cible->isPairedWheelchairBlock($vague->order)): ?>
                  <div class="disptrg wchair-reserved" title="<?= htmlspecialchars(get_text('TargetWChairBackRow', 'DragDropTarget'), ENT_QUOTES) ?>">
                    <span class="archers"><?= qp_wchair_icon(true) ?></span>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?php
}

// ---------------------------------------------------------------
// Whole picking list (left column): one accordion group per target face x distance
// (sort 0) or per category (sort 1), then the "without session" section.
// Used for the first display (index.php) and by the 'pickingListAll' action after
// each change, so that a new target face, distance or category gets its group and
// an emptied group disappears.
// ---------------------------------------------------------------
function qp_render_picking_list(QP_Session $session, int $sortBy, int $tourId): void
{
    if ($sortBy == 2): ?>
        <!-- Grouped by structure (participants are already sorted by structure name) -->
        <?php
          $structs = [];
          foreach ($session->participants as $p) $structs[$p->structId][] = $p;
        ?>
        <?php foreach ($structs as $structId => $stItems):
          $stTotal    = count($stItems);
          $stAffected = count(array_filter($stItems, fn($p) => $p->target > 0));
        ?>
          <div class="pq-halo-struct-group qp-accordion-item" id="tst-<?= $structId ?>" data-pq-struct-group="<?= $structId ?>">
            <div class="qp-accordion-header" onclick="qpToggle(this)">
              <span><?= htmlspecialchars($stItems[0]->structName) ?></span>
              <span class="qp-counts">
                (<span class="memberAffectedCount<?= $stAffected != $stTotal ? ' memberAffectedCount-hl' : '' ?>"><?= $stAffected ?></span>/<span class="memberCount"><?= $stTotal ?></span>)
              </span>
              <span class="qp-chevron">▼</span>
            </div>
            <div class="qp-accordion-body qp-hidden">
              <div class="ddsrc" id="blsItem-st<?= $structId ?>"
                   data-struct-id="<?= $structId ?>"
                   data-blason=""
                   data-category="">
                <div class="blasonContent dragula-container"><?php foreach ($stItems as $item) qp_render_picking_item($item, '', $sortBy); ?></div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php elseif ($sortBy == 1): ?>
        <!-- Grouped by category -->
        <?php foreach ($session->listByCategory() as $cat):
          $catDists = $cat->distances; ksort($catDists);
          $catDistStr = !empty($catDists) ? ' - ' . implode('/', $catDists) : '';
          $catItems   = array_filter($session->participants, fn($p) => $p->getCategory() === $cat->name);
          $catAffected = count(array_filter($catItems, fn($p) => $p->target > 0));
        ?>
          <div class="pq-halo-category qp-accordion-item" id="tcat-<?= htmlspecialchars($cat->name) ?>"
		  data-pq-category="<?= $cat->name ?>"
		  >
            <div class="qp-accordion-header"
                 onclick="qpToggle(this)">
              <span><?= htmlspecialchars($cat->name . $catDistStr) ?></span>
              <span class="qp-counts">
                (<span class="memberAffectedCount<?= $catAffected != $cat->count ? ' memberAffectedCount-hl' : '' ?>"><?= $catAffected ?></span>/<span class="memberCount"><?= $cat->count ?></span>)
              </span>
              <span class="qp-chevron">▼</span>
            </div>
            <div class="qp-accordion-body qp-hidden">
              <div class="ddsrc"
                   id="blsItem-<?= htmlspecialchars($cat->name) ?>"
                   data-category="<?= htmlspecialchars($cat->name) ?>"
                   data-blason="">
                <div class="blasonContent dragula-container"><?php foreach ($catItems as $item) qp_render_picking_item($item, $cat->name, $sortBy); ?></div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <!-- Grouped by target face (physical type) × distance -->
        <?php $blasonIdx = 0; foreach ($session->blasonDistanceGroups() as $group): $blasonIdx++;
          $alias    = $group['alias'];
          $distance = $group['distance'];
          $label    = $alias . ($distance > 0 ? ' - ' . $group['distanceName'] : '');
          $blItems    = array_filter($session->participants, fn($p) => isset($p->blason) && $p->blason->displayName() === $alias && $p->distance === $distance);
          $blTotal    = count($blItems);
          $blAffected = count(array_filter($blItems, fn($p) => $p->target > 0));
        ?>
          <div class="pq-halo-blason qp-accordion-item" id="tgl-<?= $blasonIdx ?>"
		  data-pq-blason="<?= htmlspecialchars($alias, ENT_QUOTES) ?>"
		  data-pq-distance="<?= $distance ?>"
		  >
            <div class="qp-accordion-header"
                 onclick="qpToggle(this)">
              <span><?= htmlspecialchars($label) ?></span>
              <span class="qp-counts">
                (<span class="memberAffectedCount<?= $blAffected != $blTotal ? ' memberAffectedCount-hl' : '' ?>"><?= $blAffected ?></span>/<span class="memberCount"><?= $blTotal ?></span>)
              </span>
              <span class="qp-chevron">▼</span>
            </div>
            <div class="qp-accordion-body qp-hidden">
              <div class="ddsrc"
                   id="blsItem-<?= $blasonIdx ?>"
                   data-blason=""
                   data-blason-alias="<?= htmlspecialchars($alias, ENT_QUOTES) ?>"
                   data-blason-distance="<?= $distance ?>"
                   data-category="">
                <div class="blasonContent dragula-container"><?php foreach ($blItems as $item) qp_render_picking_item($item, '', $sortBy); ?></div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <!-- Archers without session section -->
      <?php
        ob_start();
        $unassignedCount = qp_render_unassigned_list($tourId);
        $unassignedHtml  = ob_get_clean();
      ?>
      <div class="qp-accordion-item qp-unassigned-section" id="tgl-unassigned" style="<?= $unassignedCount > 0 ? '' : 'display:none;' ?>">
        <div class="qp-accordion-header qp-unassigned-header" onclick="qpToggle(this)">
          <span><?= get_text('WithoutSession', 'DragDropTarget') ?></span>
          <span class="qp-counts">
            (<span class="memberAffectedCount<?= $unassignedCount > 0 ? ' memberAffectedCount-hl' : '' ?>">0</span>/<span class="memberCount"><?= $unassignedCount ?></span>)
          </span>
          <span class="qp-chevron">▼</span>
        </div>
        <div class="qp-accordion-body qp-hidden">
          <div class="ddsrc" id="blsItem-unassigned" data-unassigned="1" data-blason="" data-blason-alias="" data-category="">
            <div class="blasonContent dragula-container"><?= $unassignedHtml ?></div>
          </div>
        </div>
      </div>
    <?php
}
