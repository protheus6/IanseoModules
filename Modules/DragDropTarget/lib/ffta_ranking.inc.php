<?php
/**
 * DragDropTarget — FFTA national rankings, for the "FFTA national ranking" placement order.
 *
 * The FFTA publishes its rankings on public pages (no account needed):
 *   catalogue  POST https://extranet.ffta.fr/iframe/classements.html  (one season, one discipline)
 *              one row per ranking: <tr data-href="/iframe/classements/{id}.html">, columns found
 *              by their header: name, [distance — outdoor only], discipline, sex, bow, age classes;
 *   ranking    GET  https://extranet.ffta.fr/iframe/classements/{id}.html
 *              one row per archer: entry, quota, rank, licence, name, [age class], club code,
 *              club name, scores S1 S2 [S3], average ("Moy." = average of the best scores).
 * Only the licence, the scores and the average are kept (no name), as JSON files in cache/.
 * The pages ask for at most 30 requests per minute: one request every DDT_RK_PAUSE seconds,
 * whatever the number of open tabs (lock file).
 *
 * Part one: pure functions (reading the pages, choosing a ranking), testable offline.
 * Part two: cache, network, and the link with a session (ddt_rk_prepare / ddt_rk_annotate).
 */

const DDT_RK_BASE  = 'https://extranet.ffta.fr';
const DDT_RK_PAUSE = 3.0;                 // seconds between two requests to the FFTA
const DDT_RK_SLOTS = ['08:30', '14:30'];  // Paris time: a copy read before the last of these is re-read

// ===============================================================
//  Pure functions
// ===============================================================

/**
 * FFTA ranking discipline of a competition: S indoor, T outdoor (TAE), C field, 3 3D, N nature;
 * '' when the federation publishes no ranking for it (beursault, run archery...).
 * $type = Tournament.ToType, $subRule = ToTypeSubRule, $typeName = ToTypeName.
 */
function ddt_rk_discipline(int $type, string $subRule = '', string $typeName = ''): string
{
    $n = strtolower($typeName . ' ' . $subRule);
    if (strpos($n, 'beursault') !== false || strpos($n, 'bouquet') !== false) return '';
    if (strpos($n, 'nature') !== false) return 'N';
    $byType = [1 => 'T', 2 => 'T', 3 => 'T', 4 => 'T', 5 => 'T', 6 => 'S', 7 => 'S', 8 => 'S', 9 => 'C', 11 => '3'];
    return $byType[$type] ?? '';
}

/** Name of a discipline, in the language of the interface (key AutoPlacementDisc + code). */
function ddt_rk_discipline_label(string $disc): string
{
    return in_array($disc, ['S', 'T', 'C', '3', 'N'], true) ? get_text('AutoPlacementDisc' . $disc, 'DragDropTarget') : $disc;
}

/** Short reason of a failure, in the language of the interface (key AutoPlacementRankWhy + $why). */
function ddt_rk_why(string $why): string
{
    return get_text('AutoPlacementRankWhy' . $why, 'DragDropTarget');
}

/** FFTA season of a date (Y-m-d): named after the year it ends, it starts on 1 September. */
function ddt_rk_season(string $ymd): int
{
    $y = (int) substr($ymd, 0, 4);
    $m = (int) substr($ymd, 5, 2);
    return $m >= 9 ? $y + 1 : $y;
}

/**
 * Ranking category of an archer of the French set: ['bow', 'sex' (H|F), 'age' (U11..S3)],
 * or null when the federation ranks nobody there (discovery, para divisions, no age...).
 * The TAE national classes end with M/W instead of H/F.
 */
function ddt_rk_archer_cat(string $div, string $cls, string $disc): ?array
{
    $bows = in_array($disc, ['3', 'N'], true) ? ['CL', 'CO', 'AD', 'TL', 'AC'] : ['CL', 'CO', 'BB', 'AD'];
    $div  = strtoupper(trim($div));
    if (!in_array($div, $bows, true)) return null;
    if (!preg_match('/^(U11|U13|U15|U18|U21|S1|S2|S3)([HFMW])$/', strtoupper(trim($cls)), $m)) return null;
    return ['bow' => $div, 'sex' => in_array($m[2], ['H', 'M'], true) ? 'H' : 'F', 'age' => $m[1]];
}

/** Text of an HTML cell: tags removed, entities decoded, spaces collapsed. */
function ddt_rk_text(string $html): string
{
    $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $t)));
}

/** Texts of the cells (td and th) of a row. */
function ddt_rk_cells(string $tr): array
{
    if (!preg_match_all('#<t[dh][^>]*>(.*?)</t[dh]>#si', $tr, $m)) return [];
    return array_map('ddt_rk_text', $m[1]);
}

/** "Homme" -> H, "Femme" -> F, anything else (mixed) -> '' (any sex). */
function ddt_rk_sex_of(string $label): string
{
    $l = mb_strtolower($label, 'UTF-8');
    if (mb_strpos($l, 'mixte') !== false) return '';
    if (mb_strpos($l, 'femme') !== false || mb_strpos($l, 'dame') !== false) return 'F';
    if (mb_strpos($l, 'homme') !== false) return 'H';
    return '';
}

/** Age classes of the "Catégorie d'âge" column ("U13 - U15", "Senior 1 - Senior 2 - Senior 3"). */
function ddt_rk_ages_of(string $label): array
{
    $out = [];
    foreach (preg_split('/\s+-\s+/u', trim($label)) as $part) {
        $part = trim($part);
        if (preg_match('/^U\s?(11|13|15|18|21)$/i', $part, $m)) $a = 'U' . $m[1];
        elseif (preg_match('/^S(?:enior)?s?\s*([123])$/iu', $part, $m)) $a = 'S' . $m[1];
        else continue;
        if (!in_array($a, $out, true)) $out[] = $a;
    }
    return $out;
}

/**
 * Bow of the "Arme" column as a division code of the French set. In 3D and nature the set calls
 * the bare bow CL and the bare compound CO. '' when unknown (para "Toutes armes"...).
 */
function ddt_rk_bow_of(string $label, string $disc): string
{
    $l  = mb_strtolower($label, 'UTF-8');
    $nu = (bool) preg_match('/\bnu\b/u', $l);
    if (in_array($disc, ['3', 'N'], true)) {
        if (mb_strpos($l, 'chasse') !== false) return 'AC';
        if (mb_strpos($l, 'droit') !== false)  return 'AD';
        if (mb_strpos($l, 'libre') !== false)  return 'TL';
        if (mb_strpos($l, 'poulies') !== false) return $nu ? 'CO' : '';
        return $nu ? 'CL' : '';
    }
    if (mb_strpos($l, 'poulies') !== false)   return 'CO';
    if (mb_strpos($l, 'classique') !== false) return 'CL';
    if (mb_strpos($l, 'droit') !== false)     return 'AD';
    return $nu ? 'BB' : '';
}

/** "70m - 122cm" -> [70, 122]; [0, 0] when absent. */
function ddt_rk_dist_of(string $label): array
{
    if (preg_match('/(\d+)\s*m\s*-\s*(\d+)\s*cm/i', $label, $m)) return [(int) $m[1], (int) $m[2]];
    return [0, 0];
}

/**
 * Rankings listed by a catalogue page: [['id', 'name', 'sex', 'bow', 'ages', 'scratch', 'dist',
 * 'face'], ...]. null when the page announces rankings but none could be read (page changed).
 */
function ddt_rk_parse_catalogue(string $html, string $disc): ?array
{
    $col = ['name' => 0, 'dist' => -1, 'sex' => 2, 'bow' => 3, 'age' => 4];
    if (preg_match('#<thead[^>]*>(.*?)</thead>#si', $html, $h)) {
        foreach (ddt_rk_cells($h[1]) as $i => $t) {
            $t = mb_strtolower($t, 'UTF-8');
            if (strpos($t, 'nom') === 0)          $col['name'] = $i;
            elseif (strpos($t, 'distance') === 0) $col['dist'] = $i;
            elseif (strpos($t, 'sexe') === 0)     $col['sex']  = $i;
            elseif (strpos($t, 'arme') === 0)     $col['bow']  = $i;
            elseif (strpos($t, 'cat') === 0)      $col['age']  = $i;
        }
    }
    $lists = [];
    if (preg_match_all('#<tr[^>]*data-href="/iframe/classements/(\d+)\.html"[^>]*>(.*?)</tr>#si', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $row) {
            $c = ddt_rk_cells($row[2]);
            $name = $c[$col['name']] ?? '';
            [$dist, $face] = ddt_rk_dist_of($col['dist'] >= 0 ? ($c[$col['dist']] ?? '') : '');
            $lists[] = [
                'id'      => (int) $row[1],
                'name'    => mb_substr($name, 0, 120, 'UTF-8'),
                'sex'     => ddt_rk_sex_of($c[$col['sex']] ?? ''),
                'bow'     => ddt_rk_bow_of($c[$col['bow']] ?? '', $disc),
                'ages'    => ddt_rk_ages_of($c[$col['age']] ?? ''),
                'scratch' => (bool) preg_match('/(^|\s)scratch(\s|$)/iu', $name),
                'dist'    => $dist,
                'face'    => $face,
            ];
        }
    }
    if (!$lists && preg_match('/data-href="\/iframe\/classements\/\d+/', $html)) return null;
    return $lists;
}

/**
 * Archers of a ranking page: ['maj' => FFTA update 'Y-m-d H:i:s' or '', 'rows' => [LICENCE =>
 * ['avg' => float, 'scores' => [int...], 'rank' => int]]]. Columns are found by their format,
 * never by their position (the age class column only exists when the ranking groups several):
 * licence = 6 to 8 digits and a letter, club code = 7 characters starting with a digit
 * (052A005 in Corsica), then the club name, the scores, and the average as the last number.
 */
function ddt_rk_parse_ranking(string $html): array
{
    $maj = '';
    if (preg_match('/MAJ\s*:\s*(\d{2})-(\d{2})-(\d{4})\s+(\d{2}:\d{2}:\d{2})/', $html, $mu)) {
        $maj = "$mu[3]-$mu[2]-$mu[1] $mu[4]";
    }
    $rows = [];
    if (preg_match_all('#<tr[^>]*>(.*?)</tr>#si', $html, $m)) {
        foreach ($m[1] as $tr) {
            if (stripos($tr, '<td') === false) continue;
            $c = ddt_rk_cells($tr);
            $n = count($c);
            $li = -1;
            foreach ($c as $i => $v) {
                if (preg_match('/^\d{6,8}[A-Z]$/i', $v)) { $li = $i; break; }
            }
            if ($li < 0) continue;
            $ci = -1;
            for ($i = $li + 1; $i < $n; $i++) {
                if (preg_match('/^\d[0-9A-Z]{6}$/i', $c[$i])) { $ci = $i; break; }
            }
            if ($ci < 0) continue;
            $nums = [];
            for ($i = $ci + 2; $i < $n; $i++) {
                $v = str_replace(',', '.', $c[$i]);
                if ($v !== '' && is_numeric($v)) $nums[] = $v + 0;
            }
            if (!$nums) continue;
            $avg  = (float) array_pop($nums);
            $rank = 0;
            for ($i = $li - 1; $i >= 0; $i--) {
                if (ctype_digit($c[$i])) { $rank = (int) $c[$i]; break; }
            }
            $lic = strtoupper($c[$li]);
            if (!isset($rows[$lic])) {
                $rows[$lic] = ['avg' => $avg, 'scores' => array_map('intval', $nums), 'rank' => $rank];
            }
        }
    }
    return ['maj' => $maj, 'rows' => $rows];
}

/**
 * Ranking of $lists to use for an archer of category $cat (ddt_rk_archer_cat) shooting at
 * $dist metres on a $face cm face: its id, 0 if none. Outdoor rankings carry a distance: it must
 * be the archer's; the face separates the international and national rounds at the same
 * distance (compound 50 m on 80 cm or 122 cm). Prefer non-scratch rankings and those of one sex.
 */
function ddt_rk_pick(array $lists, array $cat, int $dist, int $face): int
{
    $best = 0;
    $bestScore = null;
    foreach ($lists as $l) {
        if ($l['bow'] !== $cat['bow']) continue;
        if ($l['sex'] !== '' && $l['sex'] !== $cat['sex']) continue;
        if (!in_array($cat['age'], $l['ages'], true)) continue;
        if ($l['dist'] > 0 && $dist > 0 && $l['dist'] !== $dist) continue;
        $score = [
            $l['scratch'] ? 1 : 0,
            ($l['face'] > 0 && $face > 0 && $l['face'] !== $face) ? 1 : 0,
            $l['sex'] === '' ? 1 : 0,
        ];
        if ($bestScore === null || $score < $bestScore) {
            $best = (int) $l['id'];
            $bestScore = $score;
        }
    }
    return $best;
}

/** Ranking of each archer: [archer id => ranking id], archers without a ranking left out. */
function ddt_rk_needs(array $archers, array $lists, string $disc): array
{
    $out = [];
    foreach ($archers as $a) {
        $cat = ddt_rk_archer_cat($a['div'] ?? '', $a['cls'] ?? '', $disc);
        if (!$cat) continue;
        $id = ddt_rk_pick($lists, $cat, intval($a['distance'] ?? 0), intval($a['diameter'] ?? 0));
        if ($id > 0) $out[$a['id']] = $id;
    }
    return $out;
}

/** Unix time of the last update slot passed (DDT_RK_SLOTS, Paris time). */
function ddt_rk_last_slot(): int
{
    $tz  = new DateTimeZone('Europe/Paris');
    $now = new DateTime('now', $tz);
    $best = 0;
    foreach ([0, 1] as $back) {
        $day = (clone $now)->modify("-$back day")->format('Y-m-d');
        foreach (DDT_RK_SLOTS as $s) {
            $t = (new DateTime("$day $s:00", $tz))->getTimestamp();
            if ($t <= $now->getTimestamp() && $t > $best) $best = $t;
        }
    }
    return $best;
}

/** Is a copy read at $readAt (unix time) still up to date? */
function ddt_rk_is_fresh($readAt): bool
{
    return is_numeric($readAt) && (int) $readAt >= ddt_rk_last_slot();
}

// ===============================================================
//  Cache and network
// ===============================================================

/** Folder of the copies (cache/rankings of the module, else the system's temporary folder). */
function ddt_rk_cache_dir(): string
{
    static $dir = null;
    if ($dir !== null) return $dir;
    if (defined('DDT_RK_CACHE_DIR')) return $dir = DDT_RK_CACHE_DIR;
    $base = dirname(__DIR__) . '/cache';
    $d = $base . '/rankings';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    if (is_dir($base) && !file_exists($base . '/.htaccess')) {
        @file_put_contents($base . '/.htaccess', "Require all denied\n");
    }
    if (!is_dir($d) || !is_writable($d)) {
        $d = rtrim(sys_get_temp_dir(), '/\\') . '/ianseo-ddt-rankings';
        if (!is_dir($d)) @mkdir($d, 0775, true);
    }
    return $dir = $d;
}

function ddt_rk_cache_get(string $name): ?array
{
    $f = ddt_rk_cache_dir() . '/' . $name . '.json';
    if (!is_file($f)) return null;
    $j = json_decode((string) @file_get_contents($f), true);
    return is_array($j) ? $j : null;
}

function ddt_rk_cache_put(string $name, array $data): bool
{
    $f   = ddt_rk_cache_dir() . '/' . $name . '.json';
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($data)) === false) return false;
    if (!@rename($tmp, $f)) { @unlink($tmp); return false; }
    return true;
}

/**
 * GET (or POST when $post is given) to the FFTA, one request every DDT_RK_PAUSE seconds at most
 * (the lock is held during the request, so two tabs never ask at the same time).
 * Returns ['ok', 'body', 'err'].
 */
function ddt_rk_http(string $url, ?array $post = null): array
{
    if (!function_exists('curl_init')) return ['ok' => false, 'body' => '', 'err' => ddt_rk_why('Curl')];
    $lock = @fopen(ddt_rk_cache_dir() . '/.last-request', 'c+');
    if ($lock) {
        flock($lock, LOCK_EX);
        $last = (float) stream_get_contents($lock);
        $wait = $last + DDT_RK_PAUSE - microtime(true);
        if ($wait > 0) usleep((int) (min($wait, DDT_RK_PAUSE) * 1000000));
    }
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_ENCODING       => '',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_USERAGENT      => 'ianseo DragDropTarget (classements nationaux)',
    ]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    $err  = curl_errno($c) ? curl_error($c) : '';
    curl_close($c);
    if ($lock) {
        ftruncate($lock, 0);
        rewind($lock);
        fwrite($lock, (string) microtime(true));
        fflush($lock);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($body === false || $err !== '') return ['ok' => false, 'body' => '', 'err' => $err !== '' ? $err : ddt_rk_why('Network')];
    if ($code >= 400) return ['ok' => false, 'body' => '', 'err' => 'HTTP ' . $code];
    return ['ok' => true, 'body' => (string) $body, 'err' => ''];
}

/**
 * Rankings of a season and a discipline: the copy when up to date, else read again (one request).
 * If the FFTA cannot be reached, an older copy is used. Returns ['ok', 'err', 'lists', 'readAt'].
 */
function ddt_rk_catalogue(int $season, string $disc): array
{
    $name = "catalogue-$season-$disc";
    $copy = ddt_rk_cache_get($name);
    if ($copy && ddt_rk_is_fresh($copy['readAt'] ?? null)) {
        return ['ok' => true, 'err' => '', 'lists' => $copy['lists'], 'readAt' => $copy['readAt']];
    }
    $r = ddt_rk_http(DDT_RK_BASE . '/iframe/classements.html', [
        'operation' => 'search', 'search[Annee]' => $season, 'search[Type]' => 'I',
        'search[Sexe]' => 'all', 'search[Discipline]' => $disc, 'search[Catage]' => 'all',
        'search[Arme]' => 'all', 'search[Distance]' => 'all', 'StartGen' => 'Filtrer',
    ]);
    if ($r['ok']) {
        $lists = ddt_rk_parse_catalogue($r['body'], $disc);
        if ($lists !== null) {
            $now = time();
            ddt_rk_cache_put($name, ['readAt' => $now, 'lists' => $lists]);
            return ['ok' => true, 'err' => '', 'lists' => $lists, 'readAt' => $now];
        }
        $r['err'] = ddt_rk_why('Page');
    }
    if ($copy) return ['ok' => true, 'err' => $r['err'], 'lists' => $copy['lists'], 'readAt' => $copy['readAt']];
    return ['ok' => false, 'err' => $r['err'], 'lists' => [], 'readAt' => 0];
}

/** Reads one ranking from the FFTA and keeps its copy. Returns ['ok', 'err', 'rows' => n]. */
function ddt_rk_fetch_ranking(int $id): array
{
    $r = ddt_rk_http(DDT_RK_BASE . '/iframe/classements/' . $id . '.html');
    if (!$r['ok']) return ['ok' => false, 'err' => $r['err'], 'rows' => 0];
    $p = ddt_rk_parse_ranking($r['body']);
    if (!$p['rows']) return ['ok' => false, 'err' => ddt_rk_why('Empty'), 'rows' => 0];
    ddt_rk_cache_put("ranking-$id", ['readAt' => time(), 'maj' => $p['maj'], 'rows' => $p['rows']]);
    return ['ok' => true, 'err' => '', 'rows' => count($p['rows'])];
}

// ===============================================================
//  Link with the competition and the session
// ===============================================================

/** Discipline and season of a competition: ['disc', 'season']. */
function ddt_rk_context(int $tourId): array
{
    $r = safe_fetch(safe_r_sql("SELECT ToType, ToTypeSubRule, ToTypeName, ToWhenFrom, ToIocCode
        FROM Tournament WHERE ToId = " . intval($tourId)));
    // Only for a French competition: its lookup table must be FRA (FFTA licences)
    if (!$r || !ddt_rk_is_fra((string) $r->ToIocCode)) return ['disc' => '', 'season' => 0];
    return [
        'disc'   => ddt_rk_discipline(intval($r->ToType), (string) $r->ToTypeSubRule, (string) $r->ToTypeName),
        'season' => ddt_rk_season((string) $r->ToWhenFrom),
    ];
}

/** The competition's lookup table (Tournament.ToIocCode) is the French one */
function ddt_rk_is_fra(string $iocCode): bool
{
    return strtoupper(trim($iocCode)) === 'FRA';
}

/** The "FFTA national ranking" order is offered: lookup table FRA only */
function ddt_rk_available(int $tourId): bool
{
    $r = safe_fetch(safe_r_sql("SELECT ToIocCode FROM Tournament WHERE ToId = " . intval($tourId)));
    return $r && ddt_rk_is_fra((string) $r->ToIocCode);
}

/**
 * ONLY on the user's click ("Read the FFTA rankings" button), never by itself, so as not to load
 * the federation's servers: reads the catalogue if it is out of date and lists the rankings of
 * the session's archers that are missing or out of date ('todo'), read one per call to
 * ddt_rk_fetch_for() so that the page can show the progress. $archers: ap_load() rows.
 */
function ddt_rk_prepare(int $tourId, array $archers): array
{
    $ctx = ddt_rk_context($tourId);
    if ($ctx['disc'] === '') {
        return ['ok' => false, 'msg' => get_text('AutoPlacementRankNone', 'DragDropTarget')];
    }
    $cat = ddt_rk_catalogue($ctx['season'], $ctx['disc']);
    if (!$cat['ok']) {
        return ['ok' => false, 'msg' => str_replace('__ERR__', $cat['err'], get_text('AutoPlacementRankFail', 'DragDropTarget'))];
    }
    $todo = [];
    foreach (array_unique(array_values(ddt_rk_needs($archers, $cat['lists'], $ctx['disc']))) as $id) {
        $copy = ddt_rk_cache_get("ranking-$id");
        if (!$copy || !ddt_rk_is_fresh($copy['readAt'] ?? null)) $todo[] = $id;
    }
    return ['ok' => true, 'todo' => $todo, 'err' => $cat['err']];
}

/** Reads one ranking, only if it belongs to the competition's catalogue (id sent by the browser). */
function ddt_rk_fetch_for(int $tourId, int $id): array
{
    $ctx  = ddt_rk_context($tourId);
    $copy = $ctx['disc'] !== '' ? ddt_rk_cache_get("catalogue-{$ctx['season']}-{$ctx['disc']}") : null;
    if (!$copy || !in_array($id, array_column($copy['lists'] ?? [], 'id'), true)) {
        return ['ok' => false, 'err' => ddt_rk_why('Unknown'), 'rows' => 0];
    }
    return ddt_rk_fetch_ranking($id);
}

/**
 * Adds to each archer its average ('avg', null when not ranked) and its best score ('best',
 * to split ties), from the copies only: NEVER any request to the FFTA here. Returns what the
 * page shows: ['code' => discipline code ('' = no ranking), 'disc', 'season', 'ranked', 'total',
 * 'readAt' => oldest copy used, 'catalogue' => a copy of the catalogue exists,
 * 'toRead' => rankings of the session missing or out of date (the button reads them)].
 */
function ddt_rk_annotate(int $tourId, array &$archers): array
{
    $ctx  = ddt_rk_context($tourId);
    $info = [
        'code'      => $ctx['disc'],
        'disc'      => ddt_rk_discipline_label($ctx['disc']),
        'season'    => $ctx['season'],
        'ranked'    => 0,
        'total'     => count($archers),
        'readAt'    => 0,
        'catalogue' => false,
        'toRead'    => 0,
    ];
    $copy  = $ctx['disc'] !== '' ? ddt_rk_cache_get("catalogue-{$ctx['season']}-{$ctx['disc']}") : null;
    $info['catalogue'] = $copy !== null;
    $lists = $copy['lists'] ?? [];
    $needs = $lists ? ddt_rk_needs($archers, $lists, $ctx['disc']) : [];
    $rankings = [];
    foreach ($archers as &$a) {
        $a['avg']  = null;
        $a['best'] = 0;
        $id = $needs[$a['id']] ?? 0;
        if (!$id) continue;
        if (!array_key_exists($id, $rankings)) {
            $rankings[$id] = ddt_rk_cache_get("ranking-$id");
            $at = intval($rankings[$id]['readAt'] ?? 0);
            if ($at > 0 && ($info['readAt'] === 0 || $at < $info['readAt'])) $info['readAt'] = $at;
            if (!ddt_rk_is_fresh($at ?: null)) $info['toRead']++;
        }
        $lic = strtoupper(trim((string) ($a['licence'] ?? '')));
        $row = ($lic !== '') ? ($rankings[$id]['rows'][$lic] ?? null) : null;
        if (!$row) continue;
        $a['avg']  = (float) $row['avg'];
        $a['best'] = $row['scores'] ? max($row['scores']) : 0;
        $info['ranked']++;
    }
    unset($a);
    return $info;
}
