<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkACL(AclCompetition, AclReadOnly);

require_once(__DIR__ . '/models.php');
require_once(dirname(__DIR__) . '/lib/autoplan.inc.php');
require_once(dirname(__DIR__) . '/Qualification/models.php'); // QP_Blason: face names, pictures, order coefficients

$action = $_GET['action'] ?? '';
$tourId = intval($_SESSION['TourId']);

$JSON=[
    'error' => 1,
    'msg' => get_text('ErrGenericError', 'Errors'),
];

switch ($action) {

    // ------------------------------------------------------------------
    // getData : returns the full plan (slots + blocks + targets)
    // ------------------------------------------------------------------
    case 'getData':
        $plan = new PF_Plan($tourId);
        $JSON['error'] = 0;
        $JSON['data'] = $plan->toJson();
        JsonOut($JSON);
        break;

    // ------------------------------------------------------------------
    // save : saves the plan (POST JSON)
    // ------------------------------------------------------------------
    case 'save':
        checkACL(AclCompetition, AclReadWrite);
        $raw  = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            http_response_code(400);
            $JSON['msg'] = get_text('InvalidJSON', 'Errors');
            JsonOut($JSON);
            break;
        }
        $saver  = new PF_Saver($tourId);
        $errors = $saver->save($data);
        $JSON['error'] = 0;
        JsonOut(array_merge($JSON, ['ok' => true, 'errors' => $errors]));
        break;

    // ------------------------------------------------------------------
    // autoPlanConfig : events by block + defaults for the "Auto placement" modal
    // ------------------------------------------------------------------
    case 'autoPlanConfig':
        $planner = new PF_AutoPlanner($tourId, []);
        $planner->loadEvents();
        // default date: first scheduled finals date, else last qualification day
        $date = '';
        $rs = safe_r_sql("SELECT MIN(FSScheduledDate) d FROM FinSchedule WHERE FSTournament=$tourId AND FSScheduledDate>'0000-00-00'");
        if (($r = safe_fetch($rs)) && $r->d) $date = $r->d;
        if (!$date) {
            $rs = safe_r_sql("SELECT MAX(DiDay) d FROM DistanceInformation WHERE DiTournament=$tourId AND DiDay>'0000-00-00'");
            if (($r = safe_fetch($rs)) && $r->d) $date = $r->d;
        }
        $rs = safe_r_sql("SELECT MAX(CAST(FSTarget AS UNSIGNED)) m FROM FinSchedule WHERE FSTournament=$tourId");
        $maxT = ($r = safe_fetch($rs)) ? intval($r->m) : 0;
        $JSON['error'] = 0;
        $JSON['events'] = $planner->eventList();
        $JSON['date'] = $date;
        $JSON['targets'] = max(16, $maxT);
        JsonOut($JSON);
        break;

    // ------------------------------------------------------------------
    // autoPlanGenerate : computes a plan (POST JSON options). Nothing is written.
    // ------------------------------------------------------------------
    case 'autoPlanGenerate':
        $opt = json_decode(file_get_contents('php://input'), true);
        if (!is_array($opt)) {
            http_response_code(400);
            $JSON['msg'] = get_text('InvalidJSON', 'Errors');
            JsonOut($JSON);
            break;
        }
        [, $res] = PF_AutoPlanner::best($tourId, $opt);
        JsonOut(array_merge($JSON, ['error' => 0], $res));
        break;

    // ------------------------------------------------------------------
    // debugFS : returns the FinSchedule records for the tournament
    // (debug only – remove in production)
    // ------------------------------------------------------------------
    case 'debugFS':
        $rs   = safe_r_sql("SELECT FSEvent, FSMatchNo, FSTeamEvent,
                                   FSScheduledDate, FSScheduledTime, FSTarget, FsLetter
                            FROM FinSchedule
                            WHERE FSTournament=" . intval($tourId) . "
                            ORDER BY FSEvent, FSMatchNo");
        $rows = [];
        while ($r = safe_fetch($rs)) {
            $rows[] = [
                'ev'     => $r->FSEvent,
                'match'  => $r->FSMatchNo,
                'team'   => $r->FSTeamEvent,
                'date'   => $r->FSScheduledDate,
                'time'   => $r->FSScheduledTime,
                'target' => $r->FSTarget,
                'letter' => $r->FsLetter,
            ];
        }
        $JSON['error'] = 0;
        JsonOut(array_merge($JSON, ['count' => count($rows), 'rows' => $rows]));
        break;

    // ------------------------------------------------------------------
    // getBlasonSvg : returns the SVG of a target face (for display in tiles)
    // ------------------------------------------------------------------
    case 'getTargetFaces':
        // "type" (TarDescr) -> SVG file
        $svgMap = [
            'TrgIndComplete-40'  => '1.svg', //'D40.svg',
            'TrgIndSmall-40'     => '2.svg', //'D40TCL.svg',
            'TrgCOIndSmall-40'   =>  '4.svg', //'D40TCO.svg',
            'TrgProAMIndVegasSmall-40'  => '16.svg', //'D40V.svg',
            'TrgIndComplete-60'  => '1.svg', //'D60.svg',
            'TrgIndSmall-60'     => '2.svg', //'D60T.svg',
            'TrgIndComplete-80'  => '1.svg', //'D80.svg',
            'TrgCOOutdoor-80'    => '9.svg', //'D80R.svg',
            'TrgOutdoor-80'      => '1.svg', //'D80.svg',
            'TrgOutdoor-122'     => '5.svg', //'D122.svg',
            'TrgFrBeursault-45'  => '27.svg',//'Beursault.svg',
        ];
        // Same compact "type + diameter" label as the Qualification module's
        // target face tiles (QP_Blason::loadBlasons $imgMap), e.g. "CL ⌀40", "⌀80".
        $labelMap = [
            'TrgIndComplete-40'        => '⌀40',
            'TrgIndSmall-40'           => 'CL ⌀40',
            'TrgCOIndSmall-40'         => 'CO ⌀40',
            'TrgProAMIndVegasSmall-40' => 'Vegas ⌀40',
            'TrgIndComplete-60'        => '⌀60',
            'TrgIndSmall-60'           => '⌀60T',
            'TrgIndComplete-80'        => '⌀80',
            'TrgCOOutdoor-80'          => 'CO ⌀80',
            'TrgOutdoor-80'            => '⌀80',
            'TrgOutdoor-122'           => '⌀122',
            'TrgFrBeursault-45'        => 'Beursault ⌀45',
        ];

        // One row per TarId (type), only to list the distinct face types (used by
        // 'faces' below). The diameter is NOT taken from here: EvTargetSize is set
        // per event (e.g. U15 can shoot the same "TrgIndSmall" type at 60cm while
        // others shoot it at 40cm), so it must be read per event, not per type.
        $rs = safe_r_sql("SELECT DISTINCT T.TarId, T.TarDescr
                          FROM Events E
                          LEFT JOIN Targets T ON E.EvFinalTargetType = T.TarId
                          WHERE E.EvTournament=" . intval($tourId));
        $faces = [];
        while ($r = safe_fetch($rs)) {
            $faces[$r->TarId] = [
                'id'      => $r->TarId,
                'name'    => $r->TarDescr,
                'classes' => 'None',
            ];
        }

        // Associate each event with its TargetFace (svg + human label), keyed on
        // that event's own TarDescr + EvTargetSize.
        $evFaces = [];
        $fullButtFaces = ['TrgIndComplete-80', 'TrgOutdoor-80', 'TrgOutdoor-122', 'TrgFrBeursault-45'];
        $recapFaces = []; // [teamEvent|EvCode] => face data for the summary and the order
        $rs2 = safe_r_sql("SELECT E.EvCode, E.EvTeamEvent, E.EvTargetSize, T.TarDescr
                           FROM Events E
                           LEFT JOIN Targets T ON E.EvFinalTargetType = T.TarId
                           WHERE E.EvTournament = " . intval($tourId) . "
                           AND (E.EvFinalFirstPhase != 0 OR E.EvElimType = 5)");
        while ($r = safe_fetch($rs2)) {
            $key = $r->TarDescr . '-' . intval($r->EvTargetSize);
            $evFaces[$r->EvCode] = [
                'svg'   => $svgMap[$key] ?? '0.svg',
                'size'  => QP_Blason::tailleForKey($key), // real width in cm, to draw to scale
                'label' => $labelMap[$key] ?? ($r->TarDescr ? '⌀' . intval($r->EvTargetSize) : ''),
                // Compound ("CO") target face: flagged so the UI can highlight it,
                // since it's easy to mix up with the look-alike CL face.
                'isCO'  => (strpos($r->TarDescr ?? '', 'CO') !== false),
                'full'  => in_array($key, $fullButtFaces, true),
            ];

            // Keyed with the team flag: an individual and a team event can share
            // the same EvCode while shooting different faces.
            if (!$r->TarDescr) continue;
            $name = QP_Blason::aliasForKey($key)
                    ?: get_text($r->TarDescr) . ' ' . intval($r->EvTargetSize) . 'cm';
            $recapFaces[intval($r->EvTeamEvent) . '|' . $r->EvCode] = [
                'name'  => $name,
                'svg'   => QP_Blason::svgForKey($key),
                'size'  => QP_Blason::tailleForKey($key),
                'coeff' => QP_Blason::orderCoeffForKey($key),
                'isCO'  => (strpos($r->TarDescr, 'CO') !== false),
                // Full-butt face: one per target, shared by the archers on it
                'full'  => in_array($key, $fullButtFaces, true),
            ];
        }
        $JSON['error'] = 0;
        JsonOut(array_merge($JSON, ['faces' => $faces, 'eventFaces' => $evFaces, 'recapFaces' => $recapFaces]));
        break;

    default:
        http_response_code(400);
        JsonOut($JSON);
        break;
}
