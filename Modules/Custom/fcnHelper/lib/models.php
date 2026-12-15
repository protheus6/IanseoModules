<?php
/**
 * fcnHelper - search engine over the iAnseo function catalog.
 */

class FH_Catalog {

    private $moduleDir;
    private $sectionsDir;

    public function __construct() {
        $this->moduleDir = dirname(__DIR__);
        $this->sectionsDir = $this->moduleDir . '/data/sections';
    }

    public function listSections() {
        $sections = [];
        foreach (glob($this->sectionsDir . '/*.json') as $file) {
            $sections[] = basename($file, '.json');
        }
        sort($sections);
        return $sections;
    }

    public function getThemes() {
        $path = $this->moduleDir . '/data/themes.json';
        if (!file_exists($path)) return [];
        $d = json_decode(file_get_contents($path), true);
        return $d['themes'] ?? [];
    }

    public function getProgress() {
        $path = $this->moduleDir . '/data/progress.json';
        if (!file_exists($path)) return null;
        return json_decode(file_get_contents($path), true);
    }

    private function loadSection($section) {
        $path = $this->sectionsDir . '/' . $section . '.json';
        if (!file_exists($path)) return null;
        return json_decode(file_get_contents($path), true);
    }

    private function loadAll() {
        $all = [];
        foreach ($this->listSections() as $section) {
            $d = $this->loadSection($section);
            if (!$d) continue;
            foreach ($d['functions'] as $f) {
                $f['section'] = $section;
                $all[] = $f;
            }
        }
        return $all;
    }

    /**
     * A function is "stale" when its source file was modified after it was
     * last documented -- i.e. fileModifiedAt is newer than catalogedAt. Only
     * meaningful for entries that are actually enriched and carry both dates.
     */
    private function isStale($f) {
        if (empty($f['enriched']) || empty($f['catalogedAt']) || empty($f['fileModifiedAt'])) {
            return false;
        }
        return strtotime($f['fileModifiedAt']) > strtotime($f['catalogedAt']);
    }

    /**
     * Search.
     * $opts: q (string), section (string|null), theme (string|null),
     *        side (string|null: 'server'|'client'), enrichedOnly (bool),
     *        limit (int), offset (int)
     */
    public function search($opts) {
        $q            = trim($opts['q'] ?? '');
        $sectionFilt  = $opts['section'] ?? '';
        $themeFilt    = $opts['theme'] ?? '';
        $sideFilt     = $opts['side'] ?? '';
        $enrichedOnly = !empty($opts['enrichedOnly']);
        $limit        = max(1, min(500, intval($opts['limit'] ?? 100)));
        $offset       = max(0, intval($opts['offset'] ?? 0));

        $sections = $sectionFilt !== '' ? [$sectionFilt] : $this->listSections();

        // Space-separated keywords, ANDed together: "get ath" matches anything
        // containing both "get" and "ath" somewhere (in any order), not the
        // literal substring "get ath".
        $needleTokens = [];
        if ($q !== '') {
            foreach (preg_split('/\s+/', $this->normalize($q)) as $tok) {
                if ($tok !== '') $needleTokens[] = $tok;
            }
        }
        $matches = [];

        foreach ($sections as $section) {
            $d = $this->loadSection($section);
            if (!$d) continue;
            foreach ($d['functions'] as $f) {
                if ($enrichedOnly && empty($f['enriched'])) continue;
                if ($themeFilt !== '' && !in_array($themeFilt, $f['themes'] ?? [], true)) continue;
                if ($sideFilt !== '' && ($f['side'] ?? 'server') !== $sideFilt) continue;

                if (!empty($needleTokens)) {
                    $haystack = $this->normalize(
                        $f['name'] . ' ' .
                        ($f['class'] ?? '') . ' ' .
                        $f['file'] . ' ' .
                        ($f['description'] ?? '') . ' ' .
                        ($f['paramsRaw'] ?? '') . ' ' .
                        implode(' ', $f['dependencies'] ?? []) . ' ' .
                        ($f['notes'] ?? '')
                    );
                    $allTokensFound = true;
                    foreach ($needleTokens as $tok) {
                        if (strpos($haystack, $tok) === false) { $allTokensFound = false; break; }
                    }
                    if (!$allTokensFound) continue;
                }

                $matches[] = [
                    'id'          => $f['id'],
                    'name'        => $f['name'],
                    'class'       => $f['class'],
                    'side'        => $f['side'] ?? 'server',
                    'section'     => $section,
                    'file'        => $f['file'],
                    'line'        => $f['line'],
                    'signature'   => $f['signatureRaw'],
                    'description' => $f['description'] ?? '',
                    'themes'      => $f['themes'] ?? [],
                    'enriched'    => !empty($f['enriched']),
                    'stale'       => $this->isStale($f),
                    'fileModifiedAt' => $f['fileModifiedAt'] ?? null,
                ];
            }
        }

        // sort: 'name_asc|name_desc|date_asc|date_desc' are explicit (date ties
        // fall back to name); anything else ('relevance') ranks best name
        // matches first (exact > name starts with a token > all tokens found
        // within the name > matched elsewhere only), then alphabetical.
        $sort = $opts['sort'] ?? 'relevance';
        if ($sort === 'name_asc' || $sort === 'name_desc') {
            $dir = $sort === 'name_desc' ? -1 : 1;
            usort($matches, fn($a, $b) => $dir * strcasecmp($a['name'], $b['name']));
        } elseif ($sort === 'date_asc' || $sort === 'date_desc') {
            $dir = $sort === 'date_desc' ? -1 : 1;
            usort($matches, function ($a, $b) use ($dir) {
                $ta = $a['fileModifiedAt'] ? strtotime($a['fileModifiedAt']) : 0;
                $tb = $b['fileModifiedAt'] ? strtotime($b['fileModifiedAt']) : 0;
                if ($ta !== $tb) return $dir * ($ta <=> $tb);
                return strcasecmp($a['name'], $b['name']);
            });
        } elseif (!empty($needleTokens)) {
            $joined = implode(' ', $needleTokens);
            $scoreOf = function ($name) use ($needleTokens, $joined) {
                $n = $this->normalize($name);
                if ($n === $joined) return 0;
                if (strpos($n, $needleTokens[0]) === 0) return 1;
                foreach ($needleTokens as $tok) {
                    if (strpos($n, $tok) === false) return 3;
                }
                return 2;
            };
            usort($matches, function ($a, $b) use ($scoreOf) {
                $sa = $scoreOf($a['name']); $sb = $scoreOf($b['name']);
                if ($sa !== $sb) return $sa <=> $sb;
                return strcasecmp($a['name'], $b['name']);
            });
        } else {
            usort($matches, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        }

        $total = count($matches);
        $page = array_slice($matches, $offset, $limit);

        return ['total' => $total, 'results' => $page];
    }

    public function getById($id) {
        // the id encodes the file, so we can infer the section without loading everything
        foreach ($this->listSections() as $section) {
            $d = $this->loadSection($section);
            if (!$d) continue;
            foreach ($d['functions'] as $f) {
                if ($f['id'] === $id) {
                    $f['section'] = $section;
                    $f['side'] = $f['side'] ?? 'server';
                    $f['stale'] = $this->isStale($f);
                    return $f;
                }
            }
        }
        return null;
    }

    private function normalize($s) {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }
}
