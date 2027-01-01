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
 *              club name, scores S1 S2 [S3] (0 = none), average ("Moy." = integer part of the
 *              mean of the scores recorded; the FFTA ranks by the exact mean, then score by score).
 * Only the result of each archer of the competition is kept (exact average, scores, national rank; no name, no
 * licence), in ONE file: DDT_RK_FILE in the module folder, rewritten whole at each reading. A new
 * reading only looks up the archers added or changed since: the others keep their result.
 * The file is JSON laid out for a human: one line per archer, dates written in full (Paris time).
 * Requests to the FFTA go one at a time, whatever the number of open tabs (the file is locked
 * during a request).
 *
 * Part one: pure functions (reading the pages, choosing a ranking), testable offline.
 * Part two: the file of copies, network, and the link with a session (ddt_rk_prepare / ddt_rk_annotate).
 */

const DDT_RK_BASE  = 'https://extranet.ffta.fr';
const DDT_RK_PAUSE = 5.5;                        // seconds between two requests to the FFTA
const DDT_RK_FILE  = 'ffta-rankings.json';       // the only file written (module folder)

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

/** Scores recorded of a ranking row, best first (the FFTA shows a missing score as 0). */
function ddt_rk_scores(array $scores): array
{
    $s = array_values(array_filter(array_map('intval', $scores), function ($v) { return $v > 0; }));
    rsort($s);
    return $s;
}

/**
 * Average as the FFTA ranks it (official rule): the mean of the scores recorded, decimals
 * included, although its pages only show the integer part ("Moy."). Rounded to 4 decimals for
 * the file. The "Moy." of the page is used if the scores read do not give it back (page
 * changed). null when no score.
 */
function ddt_rk_average(array $row): ?float
{
    $s = ddt_rk_scores($row['scores'] ?? []);
    $shown = isset($row['avg']) ? (float) $row['avg'] : null;
    if (!$s) return $shown;
    $avg = array_sum($s) / count($s);
    if ($shown !== null && (int) floor($avg + 1e-9) !== (int) $shown) return $shown;
    return round($avg, 4);
}

/**
 * Order of two ranked archers, as the FFTA ranks them (official rule), for usort: the highest
 * exact average first; ex aequo: the best performance, then the second, then the third... until
 * the scores run out (a missing score counts 0). 0 when still equal (the FFTA then takes the
 * youngest, for the selection to the French championships only: not used for a placement).
 * $scores*: best first (ddt_rk_scores).
 */
function ddt_rk_compare(float $avgA, array $scoresA, float $avgB, array $scoresB): int
{
    if (abs($avgA - $avgB) > 1e-6) return $avgB <=> $avgA;
    $n = max(count($scoresA), count($scoresB));
    for ($i = 0; $i < $n; $i++) {
        $c = intval($scoresB[$i] ?? 0) <=> intval($scoresA[$i] ?? 0);
        if ($c !== 0) return $c;
    }
    return 0;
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

/** Day (Y-m-d, Paris time) of a unix time, today when $t is null. */
function ddt_rk_day(?int $t = null): string
{
    $d = new DateTime('@' . ($t ?? time()));
    $d->setTimezone(new DateTimeZone('Europe/Paris'));
    return $d->format('Y-m-d');
}

/** Date as written in the file, readable: Y-m-d H:i:s, Paris time. */
function ddt_rk_stamp(int $t): string
{
    $d = new DateTime('@' . $t);
    $d->setTimezone(new DateTimeZone('Europe/Paris'));
    return $d->format('Y-m-d H:i:s');
}

/** Unix time of a date of the file (a unix time is accepted too); 0 when empty or unreadable. */
function ddt_rk_time($v): int
{
    if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) return (int) $v;
    if (!is_string($v) || trim($v) === '') return 0;
    try {
        return (new DateTime($v, new DateTimeZone('Europe/Paris')))->getTimestamp();
    } catch (Exception $e) {
        return 0;
    }
}

/** A copy read at $readAt is up to date all the day it was read (Paris time). */
function ddt_rk_is_fresh($readAt): bool
{
    $t = ddt_rk_time($readAt);
    return $t > 0 && ddt_rk_day($t) === ddt_rk_day();
}

/** Content of the file of copies, read from its JSON text. */
function ddt_rk_store_decode(string $raw): array
{
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

/**
 * JSON text of the file of copies, laid out for a human: the levels down to the competitions and
 * the catalogues on separate lines, then ONE line per archer (and per ranking of a catalogue).
 * Main keys in a fixed order: last request, competitions, catalogues.
 */
function ddt_rk_store_encode(array $data): string
{
    $order = array_intersect_key(['last' => 0, 'tours' => 0, 'catalogues' => 0], $data);
    return ddt_rk_json(array_replace($order, $data), 0) . "\n";
}

/** JSON of $v: arrays spread on several lines down to level 3, written on one line below. */
function ddt_rk_json($v, int $depth): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    if (!is_array($v)) return (string) json_encode($v, $flags);
    if (!$v) return '[]';
    $list  = array_is_list($v);
    $parts = [];
    foreach ($v as $k => $x) {
        $parts[] = ($list ? '' : json_encode((string) $k, $flags) . ': ') . ddt_rk_json($x, $depth + 1);
    }
    $open  = $list ? '[' : '{';
    $close = $list ? ']' : '}';
    if ($depth >= 4) return $open . implode(', ', $parts) . $close;
    $pad = str_repeat('  ', $depth + 1);
    return $open . "\n" . $pad . implode(",\n" . $pad, $parts) . "\n" . str_repeat('  ', $depth) . $close;
}

/**
 * Archers the FFTA can rank: their lookup table (Entries.EnIocCode, 'ioc') is FRA. The others
 * (foreign archers, lookup table empty or another one) are left out directly: never looked up,
 * placed at the end as not ranked.
 */
function ddt_rk_fra_archers(array $archers): array
{
    return array_values(array_filter($archers, function ($a) { return ddt_rk_is_fra((string) ($a['ioc'] ?? '')); }));
}

/**
 * What the search of an archer depends on: licence, category, distance and face. An archer whose
 * key changed is looked up again. Only a hash is kept, so the file holds no licence.
 */
function ddt_rk_archer_key(array $a): string
{
    return substr(md5(strtoupper(trim((string) ($a['licence'] ?? ''))) . '|' . ($a['cat'] ?? '') . '|'
        . intval($a['distance'] ?? 0) . '|' . intval($a['diameter'] ?? 0)), 0, 12);
}

/**
 * Archers to look up: not looked up yet for the competition, or whose key changed since.
 * $done: [archer id => ['key', ...]] kept for the competition.
 */
function ddt_rk_new_archers(array $archers, array $done): array
{
    return array_values(array_filter($archers, function ($a) use ($done) {
        return ($done[$a['id']]['key'] ?? '') !== ddt_rk_archer_key($a);
    }));
}

// ===============================================================
//  The file of copies and the network
// ===============================================================

/**
 * The only file of copies: DDT_RK_FILE in the module folder (else in the system's temporary
 * folder). One JSON document, rewritten whole at each reading (ddt_rk_store_encode: one line
 * per archer; dates written Y-m-d H:i:s, Paris time):
 *   ['last'       => time of the last request to the FFTA (unix time),
 *    'tours'      => [competition id => ['at' => last reading,
 *                     'archers' => [archer id => ['cat', 'avg' => exact average (null = not
 *                                   ranked), 'scores' => best first, 'rank' => national rank,
 *                                   'list' => FFTA ranking id (0 = none), 'at', 'key']]]],
 *    'catalogues' => ["season-discipline" => ['readAt', 'lists']]]
 * Only the results of the competition's archers are kept, not the whole FFTA rankings.
 */
function ddt_rk_store_file(): string
{
    static $f = null;
    if ($f !== null) return $f;
    if (defined('DDT_RK_STORE_FILE')) return $f = DDT_RK_STORE_FILE;
    $dir = dirname(__DIR__);
    $f   = $dir . '/' . DDT_RK_FILE;
    if (!(is_file($f) ? is_writable($f) : is_writable($dir))) {
        $f = rtrim(sys_get_temp_dir(), '/\\') . '/ianseo-ddt-' . DDT_RK_FILE;
    }
    return $f;
}

/**
 * Runs $fn(&$data) on the content of the file of copies, locked during the call: shared to
 * read, exclusive when $write (the content is then written back if $fn changed it).
 * Everything goes through this one open file, the requests to the FFTA included: two tabs never
 * ask at the same time, and Windows refuses any other access to a locked file.
 */
function ddt_rk_store(bool $write, callable $fn)
{
    $file = ddt_rk_store_file();
    $h    = ($write || is_file($file)) ? @fopen($file, $write ? 'c+b' : 'rb') : false;
    if ($h) flock($h, $write ? LOCK_EX : LOCK_SH);
    $data   = $h ? ddt_rk_store_decode((string) stream_get_contents($h)) : [];
    $before = $data;
    $res    = $fn($data);
    if ($h) {
        if ($write && $data !== $before) {
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, ddt_rk_store_encode($data));
            fflush($h);
        }
        flock($h, LOCK_UN);
        fclose($h);
    }
    return $res;
}

/** All the copies, read without the network. */
function ddt_rk_copies(): array
{
    return ddt_rk_store(false, function (array &$d) { return $d; });
}

/**
 * GET (or POST when $post is given) to the FFTA.
 * Only inside ddt_rk_store(true, ...), whose lock is held during the request: $d['last'] is the
 * time of the previous request. Returns ['ok', 'body', 'err'].
 */
function ddt_rk_http(array &$d, string $url, ?array $post = null): array
{
    if (!function_exists('curl_init')) return ['ok' => false, 'body' => '', 'err' => ddt_rk_why('Curl')];
    $wait = (float) ($d['last'] ?? 0) + DDT_RK_PAUSE - microtime(true);
    if ($wait > 0) usleep((int) (min($wait, DDT_RK_PAUSE) * 1000000));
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
    $d['last'] = microtime(true);
    if ($body === false || $err !== '') return ['ok' => false, 'body' => '', 'err' => $err !== '' ? $err : ddt_rk_why('Network')];
    if ($code >= 400) return ['ok' => false, 'body' => '', 'err' => 'HTTP ' . $code];
    return ['ok' => true, 'body' => (string) $body, 'err' => ''];
}

/**
 * Rankings of a season and a discipline: the copy of the day, else read again (one request).
 * If the FFTA cannot be reached, an older copy is used. Returns ['ok', 'err', 'lists', 'readAt'].
 */
function ddt_rk_catalogue(int $season, string $disc): array
{
    $key = "$season-$disc";
    return ddt_rk_store(true, function (array &$d) use ($key, $season, $disc) {
        $copy = $d['catalogues'][$key] ?? null;
        if ($copy && ddt_rk_is_fresh($copy['readAt'] ?? null)) {
            return ['ok' => true, 'err' => '', 'lists' => $copy['lists'], 'readAt' => $copy['readAt']];
        }
        $r = ddt_rk_http($d, DDT_RK_BASE . '/iframe/classements.html', [
            'operation' => 'search', 'search[Annee]' => $season, 'search[Type]' => 'I',
            'search[Sexe]' => 'all', 'search[Discipline]' => $disc, 'search[Catage]' => 'all',
            'search[Arme]' => 'all', 'search[Distance]' => 'all', 'StartGen' => 'Filtrer',
        ]);
        if ($r['ok']) {
            $lists = ddt_rk_parse_catalogue($r['body'], $disc);
            if ($lists !== null) {
                $now = time();
                $d['catalogues'][$key] = ['readAt' => ddt_rk_stamp($now), 'lists' => $lists];
                return ['ok' => true, 'err' => '', 'lists' => $lists, 'readAt' => $now];
            }
            $r['err'] = ddt_rk_why('Page');
        }
        if ($copy) return ['ok' => true, 'err' => $r['err'], 'lists' => $copy['lists'], 'readAt' => $copy['readAt']];
        return ['ok' => false, 'err' => $r['err'], 'lists' => [], 'readAt' => 0];
    });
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
 * the federation's servers. $archers: the archers of the WHOLE competition, all sessions
 * (ap_load_all() rows), of which only those whose lookup table is FRA are kept; the placement
 * itself stays per session.
 * Only the archers added or changed since the last reading are looked up ('new'): the others
 * keep their result. Lists the rankings those archers need ('todo'), read one per call to
 * ddt_rk_fetch_for() so that the page can show the progress. No new archer: no request at all
 * (the catalogue is read, once a day at most, only when there are new archers).
 */
function ddt_rk_prepare(int $tourId, array $archers): array
{
    $ctx = ddt_rk_context($tourId);
    if ($ctx['disc'] === '') {
        return ['ok' => false, 'msg' => get_text('AutoPlacementRankNone', 'DragDropTarget')];
    }
    $archers = ddt_rk_fra_archers($archers);  // lookup table FRA only, the others are left out
    $new = ddt_rk_new_archers($archers, ddt_rk_copies()['tours'][$tourId]['archers'] ?? []);
    if (!$new) return ['ok' => true, 'todo' => [], 'cats' => (object) [], 'new' => 0, 'err' => ''];
    $cat = ddt_rk_catalogue($ctx['season'], $ctx['disc']);
    if (!$cat['ok']) {
        return ['ok' => false, 'msg' => str_replace('__ERR__', $cat['err'], get_text('AutoPlacementRankFail', 'DragDropTarget'))];
    }
    $needs = ddt_rk_needs($new, $cat['lists'], $ctx['disc']);
    $ids   = array_flip(array_column($archers, 'id'));
    $tours = [];  // competitions still in ianseo
    $rs = safe_r_sql("SELECT ToId FROM Tournament");
    while ($r = safe_fetch($rs)) $tours[intval($r->ToId)] = true;
    ddt_rk_store(true, function (array &$d) use ($tourId, $new, $needs, $ids, $tours) {
        $now = time();
        unset($d['day'], $d['rankings']);  // whole rankings of the day, kept before 2027-01-01
        // competitions deleted from ianseo, or not read for a year, are forgotten
        foreach ($d['tours'] ?? [] as $t => $v) {
            if (!isset($tours[intval($t)]) || ddt_rk_time($v['at'] ?? 0) < $now - 365 * 86400) unset($d['tours'][$t]);
        }
        // archers removed from the competition are forgotten; new archers the FFTA has no ranking
        // for (category, para...) are recorded as looked up, with no request
        $kept = array_intersect_key($d['tours'][$tourId]['archers'] ?? [], $ids);
        foreach ($new as $a) {
            if (empty($needs[$a['id']])) {
                $kept[$a['id']] = ['cat' => (string) ($a['cat'] ?? ''), 'avg' => null, 'scores' => [], 'rank' => 0,
                                   'list' => 0, 'at' => ddt_rk_stamp($now), 'key' => ddt_rk_archer_key($a)];
            }
        }
        $d['tours'][$tourId] = ['at' => ddt_rk_stamp($now), 'archers' => $kept];
    });
    // Categories (ianseo codes, as in the table) of the new archers that each ranking serves,
    // shown in the progress bar while it is read
    $catsOf = [];
    foreach ($new as $a) {
        $id = $needs[$a['id']] ?? 0;
        if ($id && ($a['cat'] ?? '') !== '') $catsOf[$id][$a['cat']] = true;
    }
    $todo = array_values(array_unique(array_values($needs)));
    $cats = [];
    foreach ($todo as $id) {
        $c = array_keys($catsOf[$id] ?? []);
        sort($c);
        $cats[$id] = implode(', ', $c);
    }
    return ['ok' => true, 'todo' => $todo, 'cats' => (object) $cats, 'new' => count($new), 'err' => $cat['err']];
}

/**
 * Reads one ranking (id sent by the browser, which must belong to the competition's catalogue)
 * and keeps the result of the new archers that need it, nothing else of the page. No request when
 * no new archer needs it any more (another tab may have just done it).
 * $archers: ap_load_all() rows. Returns ['ok', 'err', 'rows' => archers recorded].
 */
function ddt_rk_fetch_for(int $tourId, int $id, array $archers): array
{
    $ctx = ddt_rk_context($tourId);
    if ($ctx['disc'] === '') return ['ok' => false, 'err' => ddt_rk_why('Unknown'), 'rows' => 0];
    $catKey  = "{$ctx['season']}-{$ctx['disc']}";
    $archers = ddt_rk_fra_archers($archers);  // lookup table FRA only
    return ddt_rk_store(true, function (array &$d) use ($tourId, $id, $archers, $ctx, $catKey) {
        $lists = $d['catalogues'][$catKey]['lists'] ?? [];
        if (!in_array($id, array_column($lists, 'id'), true)) {
            return ['ok' => false, 'err' => ddt_rk_why('Unknown'), 'rows' => 0];
        }
        $new   = ddt_rk_new_archers($archers, $d['tours'][$tourId]['archers'] ?? []);
        $needs = ddt_rk_needs($new, $lists, $ctx['disc']);
        $who   = array_filter($new, function ($a) use ($needs, $id) { return ($needs[$a['id']] ?? 0) === $id; });
        if (!$who) return ['ok' => true, 'err' => '', 'rows' => 0];
        $r = ddt_rk_http($d, DDT_RK_BASE . '/iframe/classements/' . $id . '.html');
        if (!$r['ok']) return ['ok' => false, 'err' => $r['err'], 'rows' => 0];
        $p = ddt_rk_parse_ranking($r['body']);
        if (!$p['rows']) return ['ok' => false, 'err' => ddt_rk_why('Empty'), 'rows' => 0];
        $now = time();
        foreach ($who as $a) {
            $row = $p['rows'][strtoupper(trim((string) ($a['licence'] ?? '')))] ?? null;
            $d['tours'][$tourId]['archers'][$a['id']] = [
                'cat'    => (string) ($a['cat'] ?? ''),
                'avg'    => $row ? ddt_rk_average($row) : null,
                'scores' => $row ? ddt_rk_scores($row['scores']) : [],
                'rank'   => $row ? intval($row['rank']) : 0,
                'list'   => $id,
                'at'     => ddt_rk_stamp($now),
                'key'    => ddt_rk_archer_key($a),
            ];
        }
        $d['tours'][$tourId]['at'] = ddt_rk_stamp($now);
        return ['ok' => true, 'err' => '', 'rows' => count($who)];
    });
}

/**
 * Adds to each archer its exact average ('avg', null when not ranked) and its scores ('scores',
 * best first, to split ties as the FFTA does: ddt_rk_compare), from the results kept only:
 * NEVER any request to the FFTA here. Returns what
 * the page shows: ['code' => discipline code ('' = no ranking), 'disc', 'season', 'ranked',
 * 'total', 'readAt' => oldest result used, 'read' => the competition was read at least once,
 * 'toRead' => archers of this session added or changed since the last reading,
 * 'foreign' => archers of this session whose lookup table is not FRA (left out, warning shown)].
 */
function ddt_rk_annotate(int $tourId, array &$archers): array
{
    $ctx  = ddt_rk_context($tourId);
    $info = [
        'code'    => $ctx['disc'],
        'disc'    => ddt_rk_discipline_label($ctx['disc']),
        'season'  => $ctx['season'],
        'ranked'  => 0,
        'total'   => count($archers),
        'readAt'  => 0,
        'read'    => false,
        'toRead'  => 0,
        'foreign' => 0,
    ];
    $tour = $ctx['disc'] !== '' ? (ddt_rk_copies()['tours'][$tourId] ?? null) : null;
    $info['read'] = $tour !== null;
    $done = $tour['archers'] ?? [];
    foreach ($archers as &$a) {
        $a['avg']    = null;
        $a['scores'] = [];
        if (!ddt_rk_is_fra((string) ($a['ioc'] ?? ''))) {  // not FRA: not ranked, placed at the end
            $info['foreign']++;
            continue;
        }
        $e = $done[$a['id']] ?? null;
        if (!$e || ($e['key'] ?? '') !== ddt_rk_archer_key($a)) {
            $info['toRead']++;
            continue;
        }
        $at = ddt_rk_time($e['at'] ?? 0);
        if (!empty($e['list']) && $at > 0 && ($info['readAt'] === 0 || $at < $info['readAt'])) $info['readAt'] = $at;
        if (!isset($e['avg'])) continue;
        $a['avg']    = (float) $e['avg'];
        $a['scores'] = array_map('intval', (array) ($e['scores'] ?? []));
        $info['ranked']++;
    }
    unset($a);
    return $info;
}
