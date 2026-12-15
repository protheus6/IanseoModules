<?php
/**
 * fcnHelper - Phase 1: raw inventory scanner
 *
 * Walks the iAnseo core codebase (everything under Main\ EXCEPT Modules\) and
 * extracts, for PHP files via the native tokenizer and for JS files via a
 * lightweight custom tokenizer, every standalone (non-method) function
 * declaration: name, file, line, raw signature, doc comment.
 *
 * Usage (CLI only):
 *   C:\_WebServer\php\php.exe tools\scan_inventory.php [Section1 Section2 ...]
 *
 * No argument: scans every known section (SECTIONS below).
 * With arguments: only (re)scans the listed sections (e.g. "Common").
 *
 * Writes one data/sections/<Section>.json file per section, merging with any
 * existing phase-2 enrichment (description/themes/parameters/returns/
 * dependencies/notes/enriched/catalogedAt are preserved for functions already
 * catalogued, matched by unchanged id). The 'fileModifiedAt' field is always
 * refreshed to the current on-disk mtime of the source file, which is what
 * lets a later session detect drift: if fileModifiedAt > catalogedAt for an
 * enriched entry, the source file was touched after it was documented and
 * the entry should be reviewed.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

$ROOT = dirname(__DIR__, 4); // .../WebRoot/Main
$MODULE_DIR = dirname(__DIR__); // .../fcnHelper
$SECTIONS_DIR = $MODULE_DIR . '/data/sections';

if (!is_dir($SECTIONS_DIR)) {
    mkdir($SECTIONS_DIR, 0777, true);
}

// Sections (root folder => list of source subdirectories). '.' = Main root itself.
$SECTIONS = [
    'Common'          => ['Common'],
    'Accreditation'   => ['Accreditation'],
    'Api'             => ['Api'],
    'Elimination'     => ['Elimination'],
    'Final'           => ['Final'],
    'HHT'             => ['HHT'],
    'Qualification'   => ['Qualification'],
    'Participants'    => ['Participants', 'Partecipants', 'Partecipants-exp'],
    'RunArchery'      => ['RunArchery'],
    'Scheduler'       => ['Scheduler'],
    'TV'              => ['TV'],
    'Tournament'      => ['Tournament'],
    'Install'         => ['Install'],
    'Root'            => ['.'], // .php files directly at the Main root
];

// Directory names excluded everywhere they appear (language packs, third-party
// libs, assets, debug tools).
$EXCLUDE_DIR_NAMES = [
    'Languages', 'ColorPicker', 'Images', 'Styles', 'PclZip', 'Jack', 'tmp',
    'node_modules', '.git',
    // third-party libraries embedded under Common/ (not iAnseo code)
    'vendor', 'tcpdf', 'jQuery', 'ext-2.2', 'phplayersmenu',
    // third-party JS debug tool bundled under Partecipants-exp/
    'firebuglite',
];

// Relative paths (from $ROOT) excluded explicitly.
$EXCLUDE_FILE_SUBSTR = [
    'Common/js/jscolor.js', // third-party color-picker widget, not iAnseo code
];

// Any file whose name matches one of these globs is skipped (minified vendor bundles).
$EXCLUDE_FILE_GLOBS = ['*.min.js'];

$argvSections = array_slice($argv, 1);
if (!empty($argvSections)) {
    $SECTIONS = array_intersect_key($SECTIONS, array_flip($argvSections));
    if (empty($SECTIONS)) {
        fwrite(STDERR, "No matching section among: " . implode(', ', $argvSections) . "\n");
        exit(1);
    }
}

function shouldExcludeDir($dirName) {
    global $EXCLUDE_DIR_NAMES;
    return in_array($dirName, $EXCLUDE_DIR_NAMES, true);
}

function matchesExcludedGlob($fileName) {
    global $EXCLUDE_FILE_GLOBS;
    foreach ($EXCLUDE_FILE_GLOBS as $g) {
        if (fnmatch($g, $fileName)) return true;
    }
    return false;
}

/**
 * Collects .php and .js files under a directory (recursively, unless
 * $isRootOnly), skipping excluded dirs/files.
 */
function collectSourceFiles($absPath, $isRootOnly = false) {
    $files = [];
    if (!file_exists($absPath)) return $files;

    if ($isRootOnly) {
        foreach (array_merge(glob($absPath . '/*.php'), glob($absPath . '/*.js')) as $f) {
            $files[] = $f;
        }
        return $files;
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($absPath, FilesystemIterator::SKIP_DOTS),
            function ($current) {
                if ($current->isDir()) {
                    return !shouldExcludeDir($current->getFilename());
                }
                return true;
            }
        )
    );
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $ext = strtolower($file->getExtension());
        if ($ext !== 'php' && $ext !== 'js') continue;
        if (matchesExcludedGlob($file->getFilename())) continue;
        $files[] = $file->getPathname();
    }
    return $files;
}

/**
 * Extracts standalone (non-method) functions from a PHP file via the native
 * tokenizer.
 */
function extractPhpFunctions($absFile, $relFile) {
    $src = file_get_contents($absFile);
    if ($src === false) return [];
    $tokens = @token_get_all($src);
    $results = [];

    $classStack = [];   // stack of ['name'=>.., 'braceDepth'=>N]
    $braceDepth = 0;
    $lastDocComment = null;

    $pendingModifiers = []; // public/private/protected/static/abstract/final seen recently
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];

        if (is_array($tok)) {
            [$id, $text, $line] = $tok;

            if ($id === T_DOC_COMMENT) {
                $lastDocComment = $text;
                continue;
            }

            if ($id === T_WHITESPACE || $id === T_COMMENT) {
                if ($id === T_COMMENT) {
                    $lastDocComment = null;
                }
                continue;
            }

            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                // Complex string interpolation ("{$expr}" or "${expr}"): these are
                // real '{' ... '}' tokens, but the closing '}' is tokenized as a
                // plain character while the opening '{' is a "rich" token. They
                // must be counted here to avoid desyncing $braceDepth (otherwise
                // the class stack pops prematurely as soon as a file contains this
                // kind of interpolation, and methods get catalogued as if they
                // were standalone functions).
                $braceDepth++;
                $lastDocComment = null;
                continue;
            }

            if (in_array($id, [T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_ABSTRACT, T_FINAL], true)) {
                $pendingModifiers[] = strtolower($text);
                continue;
            }

            if ($id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE) {
                $j = $i + 1;
                while ($j < $count && (!is_array($tokens[$j]) || $tokens[$j][0] === T_WHITESPACE)) $j++;
                $className = ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) ? $tokens[$j][1] : '?';
                $classStack[] = ['name' => $className, 'braceDepth' => null];
                $pendingModifiers = [];
                $lastDocComment = null;
                continue;
            }

            if ($id === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $count && (
                    (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) ||
                    (!is_array($tokens[$j]) && $tokens[$j] === '&')
                )) $j++;

                $isClosure = !($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING);
                if ($isClosure) {
                    // anonymous function / arrow function -> not catalogued
                    $pendingModifiers = [];
                    $lastDocComment = null;
                    continue;
                }

                $fname = $tokens[$j][1];
                $nameLine = $tokens[$j][2];

                $k = $j + 1;
                while ($k < $count && !(!is_array($tokens[$k]) && $tokens[$k] === '(')) $k++;
                $parenDepth = 0;
                $paramTokens = [];
                for (; $k < $count; $k++) {
                    $t = $tokens[$k];
                    $txt = is_array($t) ? $t[1] : $t;
                    if ($txt === '(') $parenDepth++;
                    if ($txt === ')') $parenDepth--;
                    if ($parenDepth > 0 || $txt === '(') {
                        $paramTokens[] = $txt;
                    }
                    if ($parenDepth === 0 && $txt === ')') { $k++; break; }
                }
                $paramsRaw = trim(preg_replace('/\s+/', ' ', implode('', array_slice($paramTokens, 1))));

                $returnType = null;
                $m = $k;
                while ($m < $count && is_array($tokens[$m]) && $tokens[$m][0] === T_WHITESPACE) $m++;
                if (!is_array($tokens[$m]) && $tokens[$m] === ':') {
                    $m++;
                    $rt = '';
                    while ($m < $count && !(!is_array($tokens[$m]) && $tokens[$m] === '{') && !(!is_array($tokens[$m]) && $tokens[$m] === ';')) {
                        $rt .= is_array($tokens[$m]) ? $tokens[$m][1] : $tokens[$m];
                        $m++;
                    }
                    $returnType = trim($rt);
                }

                $className = !empty($classStack) ? end($classStack)['name'] : null;

                // fcnHelper only catalogues standalone functions, directly callable
                // in PHP code without going through an object/class. Methods
                // (class/trait/interface) are therefore excluded.
                if ($className === null) {
                    $results[] = [
                        'name'         => $fname,
                        'class'        => $className,
                        'file'         => $relFile,
                        'line'         => $nameLine,
                        'signatureRaw' => 'function ' . $fname . '(' . $paramsRaw . ')' . ($returnType ? ': ' . $returnType : ''),
                        'paramsRaw'    => $paramsRaw,
                        'returnTypeRaw'=> $returnType,
                        'modifiers'    => array_values(array_unique($pendingModifiers)),
                        'docComment'   => $lastDocComment,
                    ];
                }

                $pendingModifiers = [];
                $lastDocComment = null;
                continue;
            }

            continue;
        } else {
            if ($tok === '{') {
                $braceDepth++;
                if (!empty($classStack) && end($classStack)['braceDepth'] === null) {
                    $classStack[count($classStack) - 1]['braceDepth'] = $braceDepth;
                }
            } elseif ($tok === '}') {
                if (!empty($classStack) && end($classStack)['braceDepth'] === $braceDepth) {
                    array_pop($classStack);
                }
                $braceDepth--;
            } elseif ($tok === ';') {
                // end of statement (e.g. interface method without a body): nothing special
            } else {
                $lastDocComment = null;
            }
        }
    }

    return $results;
}

/**
 * Minimal hand-written JS tokenizer: just enough to walk identifiers,
 * punctuation, and to correctly skip over comments, string literals and
 * template literals (including nested ${...} expressions) so that braces or
 * keywords inside them never get mistaken for real code. It does NOT resolve
 * the regex-literal-vs-division ambiguity (division '/' is always treated as
 * plain punctuation) -- acceptable for our purposes since function detection
 * below never depends on regex-literal boundaries.
 * Returns a flat array of [type, text, line] where type is 'id'|'punct'|'num'.
 */
function jsTokenize($src) {
    $tokens = [];
    $len = strlen($src);
    $i = 0;
    $line = 1;

    while ($i < $len) {
        $c = $src[$i];

        if ($c === "\n") { $line++; $i++; continue; }
        if ($c === ' ' || $c === "\t" || $c === "\r") { $i++; continue; }

        if ($c === '/' && $i + 1 < $len && $src[$i + 1] === '/') {
            while ($i < $len && $src[$i] !== "\n") $i++;
            continue;
        }
        if ($c === '/' && $i + 1 < $len && $src[$i + 1] === '*') {
            $i += 2;
            while ($i < $len && !($src[$i] === '*' && $i + 1 < $len && $src[$i + 1] === '/')) {
                if ($src[$i] === "\n") $line++;
                $i++;
            }
            $i += 2;
            continue;
        }
        if ($c === "'" || $c === '"') {
            $quote = $c;
            $i++;
            while ($i < $len && $src[$i] !== $quote) {
                if ($src[$i] === '\\') { $i++; }
                if ($i < $len && $src[$i] === "\n") $line++;
                $i++;
            }
            $i++;
            continue;
        }
        if ($c === '`') {
            // template literal, with ${...} nested expressions tracked by depth
            $i++;
            $depth = 0;
            while ($i < $len) {
                if ($src[$i] === '\\') { $i += 2; continue; }
                if ($src[$i] === '`' && $depth === 0) { $i++; break; }
                if ($src[$i] === '$' && $i + 1 < $len && $src[$i + 1] === '{') { $depth++; $i += 2; continue; }
                if ($src[$i] === '{' && $depth > 0) { $depth++; $i++; continue; }
                if ($src[$i] === '}' && $depth > 0) { $depth--; $i++; continue; }
                if ($src[$i] === "\n") $line++;
                $i++;
            }
            continue;
        }
        if (ctype_alpha($c) || $c === '_' || $c === '$') {
            $start = $i;
            while ($i < $len && (ctype_alnum($src[$i]) || $src[$i] === '_' || $src[$i] === '$')) $i++;
            $tokens[] = ['id', substr($src, $start, $i - $start), $line];
            continue;
        }
        if (ctype_digit($c)) {
            $start = $i;
            while ($i < $len && (ctype_alnum($src[$i]) || $src[$i] === '.')) $i++;
            $tokens[] = ['num', substr($src, $start, $i - $start), $line];
            continue;
        }
        if ($c === '=' && $i + 1 < $len && $src[$i + 1] === '>') {
            $tokens[] = ['punct', '=>', $line];
            $i += 2;
            continue;
        }
        $tokens[] = ['punct', $c, $line];
        $i++;
    }

    return $tokens;
}

/**
 * Extracts standalone (non-method) JS functions from a token stream.
 *
 * Catalogued:
 *   - function name(...) { ... }               (declaration, any nesting depth)
 *   - VAR = function [name](...) { ... }        (expression assigned to a plain
 *                                                 identifier, var/let/const optional)
 *   - VAR = (...) => ...  /  VAR = ident => ...  (arrow function, same rule)
 *
 * Excluded (treated as "methods", matching the PHP standalone-only rule):
 *   - object literal shorthand methods `name(){}` and ES6 class methods
 *     (never match: they don't use the 'function' keyword at all)
 *   - object literal explicit values `name: function(){}` (preceded by ':')
 *   - property/prototype assignments `obj.prop = function(){}`,
 *     `this.prop = function(){}`, `X.prototype.foo = function(){}`
 *     (assignment target contains a '.')
 *   - anonymous callbacks passed inline (`el.addEventListener('x', function(){})`,
 *     `$(...).on('click', function(){})`) -- not assigned to any identifier
 *
 * This is a best-effort heuristic scanner, not a real JS parser: unusual
 * syntax (destructuring assignment, computed property targets, decorators)
 * may be missed or, rarely, misclassified. Treat its output the same way as
 * the PHP scanner's output -- spot-check anything surprising in the UI.
 */
function extractJsFunctions($tokens, $relFile) {
    $results = [];
    $n = count($tokens);

    for ($i = 0; $i < $n; $i++) {
        [$type, $text, $line] = $tokens[$i];

        if ($type === 'id' && $text === 'function') {
            $prev = $i > 0 ? $tokens[$i - 1] : null;

            $j = $i + 1;
            if ($j < $n && $tokens[$j][0] === 'punct' && $tokens[$j][1] === '*') $j++; // generator
            $ownName = null;
            if ($j < $n && $tokens[$j][0] === 'id') {
                $ownName = $tokens[$j][1];
                $j++;
            }
            if (!($j < $n && $tokens[$j][0] === 'punct' && $tokens[$j][1] === '(')) continue; // malformed, skip

            $depth = 0;
            $paramTokens = [];
            for (; $j < $n; $j++) {
                $t = $tokens[$j];
                if ($t[0] === 'punct' && $t[1] === '(') { $depth++; if ($depth === 1) continue; }
                if ($t[0] === 'punct' && $t[1] === ')') { $depth--; if ($depth === 0) { $j++; break; } }
                $paramTokens[] = $t[1];
            }
            $paramsRaw = trim(preg_replace('/\s+/', ' ', implode(' ', $paramTokens)));

            $catalogName = null;
            if ($prev !== null && $prev[0] === 'punct' && $prev[1] === ':') {
                continue; // object-literal property value -> method, excluded
            }
            if ($prev !== null && $prev[0] === 'punct' && $prev[1] === '=') {
                $k = $i - 2; // token right before '=' is the assignment target
                if ($k >= 0 && $tokens[$k][0] === 'id') {
                    $targetName = $tokens[$k][1];
                    $beforeTarget = $k > 0 ? $tokens[$k - 1] : null;
                    if ($beforeTarget !== null && $beforeTarget[0] === 'punct' && $beforeTarget[1] === '.') {
                        continue; // obj.prop = function... -> method, excluded
                    }
                    $catalogName = $ownName ?: $targetName;
                } else {
                    continue;
                }
            } else {
                if ($ownName === null) continue; // anonymous callback, not assigned -> excluded
                $catalogName = $ownName;
            }

            $results[] = [
                'name'         => $catalogName,
                'file'         => $relFile,
                'line'         => $line,
                'signatureRaw' => 'function ' . $catalogName . '(' . $paramsRaw . ')',
                'paramsRaw'    => $paramsRaw,
            ];
            continue;
        }

        if ($type === 'punct' && $text === '=') {
            if ($i === 0) continue;
            $target = $tokens[$i - 1];
            if ($target[0] !== 'id') continue;
            $beforeTarget = ($i - 2 >= 0) ? $tokens[$i - 2] : null;
            if ($beforeTarget !== null && $beforeTarget[0] === 'punct' && $beforeTarget[1] === '.') continue; // obj.prop = ...

            $next = ($i + 1 < $n) ? $tokens[$i + 1] : null;
            if ($next === null) continue;
            if ($next[0] === 'punct' && $next[1] === '=') continue; // == / ===
            if ($beforeTarget !== null && $beforeTarget[0] === 'punct' &&
                in_array($beforeTarget[1], ['=', '!', '<', '>', '+', '-', '*', '/', '%', '&', '|', '^'], true)) {
                continue; // +=, -=, ==, !=, <=, >=, etc.
            }
            if ($next[0] === 'id' && $next[1] === 'function') continue; // handled by the branch above

            $isArrow = false;
            $paramsRaw = '';
            $j = $i + 1;
            if ($tokens[$j][0] === 'punct' && $tokens[$j][1] === '(') {
                $depth = 0;
                $paramTokens = [];
                $k = $j;
                for (; $k < $n; $k++) {
                    $t = $tokens[$k];
                    if ($t[0] === 'punct' && $t[1] === '(') { $depth++; if ($depth === 1) continue; }
                    if ($t[0] === 'punct' && $t[1] === ')') { $depth--; if ($depth === 0) { $k++; break; } }
                    $paramTokens[] = $t[1];
                }
                if ($k < $n && $tokens[$k][0] === 'punct' && $tokens[$k][1] === '=>') {
                    $isArrow = true;
                    $paramsRaw = trim(preg_replace('/\s+/', ' ', implode(' ', $paramTokens)));
                }
            } elseif ($tokens[$j][0] === 'id') {
                if ($j + 1 < $n && $tokens[$j + 1][0] === 'punct' && $tokens[$j + 1][1] === '=>') {
                    $isArrow = true;
                    $paramsRaw = $tokens[$j][1];
                }
            }

            if ($isArrow) {
                $results[] = [
                    'name'         => $target[1],
                    'file'         => $relFile,
                    'line'         => $target[2],
                    'signatureRaw' => 'const ' . $target[1] . ' = (' . $paramsRaw . ') => {...}',
                    'paramsRaw'    => $paramsRaw,
                ];
            }
            continue;
        }
    }

    return $results;
}

function loadExistingCatalog($path) {
    if (!file_exists($path)) return [];
    $json = json_decode(file_get_contents($path), true);
    if (!is_array($json) || empty($json['functions'])) return [];
    $byId = [];
    foreach ($json['functions'] as $f) {
        if (!empty($f['id'])) $byId[$f['id']] = $f;
    }
    return $byId;
}

function makeId($relFile, $class, $name, $line) {
    return $relFile . '::' . ($class ? $class . '::' : '') . $name . '::' . $line;
}

$grandTotal = 0;
$summary = [];
$enrichedCounts = [];
$sideSummary = [];

foreach ($SECTIONS as $sectionName => $subDirs) {
    $allFunctions = [];
    foreach ($subDirs as $subDir) {
        $isRootOnly = ($subDir === '.');
        $absPath = $isRootOnly ? $ROOT : $ROOT . '/' . $subDir;
        $files = collectSourceFiles($absPath, $isRootOnly);
        foreach ($files as $absFile) {
            $relFile = str_replace('\\', '/', substr($absFile, strlen($ROOT) + 1));
            $skip = false;
            foreach ($GLOBALS['EXCLUDE_FILE_SUBSTR'] as $ex) {
                if (strpos($relFile, $ex) !== false) { $skip = true; break; }
            }
            if ($skip) continue;

            $ext = strtolower(pathinfo($absFile, PATHINFO_EXTENSION));
            $mtime = @filemtime($absFile);
            $fileModifiedAt = $mtime ? date('c', $mtime) : null;

            if ($ext === 'php') {
                $found = extractPhpFunctions($absFile, $relFile);
                $side = 'server';
            } else {
                $src = file_get_contents($absFile);
                $found = $src === false ? [] : extractJsFunctions(jsTokenize($src), $relFile);
                foreach ($found as &$f) { $f['class'] = null; $f['returnTypeRaw'] = null; $f['modifiers'] = []; $f['docComment'] = null; }
                unset($f);
                $side = 'client';
            }

            foreach ($found as $f) {
                $f['id'] = makeId($f['file'], $f['class'] ?? null, $f['name'], $f['line']);
                $f['side'] = $side;
                $f['fileModifiedAt'] = $fileModifiedAt;
                $allFunctions[] = $f;
            }
        }
    }

    $catalogPath = $SECTIONS_DIR . '/' . $sectionName . '.json';
    $existingById = loadExistingCatalog($catalogPath);

    // Match each scanned function to its previous catalog entry: exact id first;
    // otherwise (line numbers shift whenever code is added above a function) fall
    // back to the same file+class+name, nearest old line first, each old entry
    // claimed at most once so same-named functions in one file stay distinct.
    $prevFor = [];
    $claimed = [];
    foreach ($allFunctions as $i => $f) {
        if (isset($existingById[$f['id']])) { $prevFor[$i] = $existingById[$f['id']]; $claimed[$f['id']] = true; }
    }
    $byKey = [];
    foreach ($existingById as $id => $old) {
        if (isset($claimed[$id])) continue;
        $byKey[$old['file'] . '::' . ($old['class'] ?? '') . '::' . $old['name']][] = $old;
    }
    foreach ($allFunctions as $i => $f) {
        if (isset($prevFor[$i])) continue;
        $k = $f['file'] . '::' . ($f['class'] ?? '') . '::' . $f['name'];
        if (empty($byKey[$k])) continue;
        $best = null;
        foreach ($byKey[$k] as $j => $old) {
            if ($best === null || abs($old['line'] - $f['line']) < abs($byKey[$k][$best]['line'] - $f['line'])) $best = $j;
        }
        $prevFor[$i] = $byKey[$k][$best];
        array_splice($byKey[$k], $best, 1);
    }

    $merged = [];
    foreach ($allFunctions as $i => $f) {
        $prev = $prevFor[$i] ?? null;
        $merged[] = [
            'id'             => $f['id'],
            'name'           => $f['name'],
            'class'          => $f['class'] ?? null,
            'side'           => $f['side'],
            'file'           => $f['file'],
            'line'           => $f['line'],
            'fileModifiedAt' => $f['fileModifiedAt'],
            'signatureRaw'   => $f['signatureRaw'],
            'paramsRaw'      => $f['paramsRaw'],
            'returnTypeRaw'  => $f['returnTypeRaw'] ?? null,
            'modifiers'      => $f['modifiers'] ?? [],
            'docComment'     => $f['docComment'] ?? null,
            // -- phase-2 enrichment fields, preserved if already present --
            'enriched'       => $prev['enriched'] ?? false,
            'catalogedAt'    => $prev['catalogedAt'] ?? null,
            'description'    => $prev['description'] ?? '',
            'themes'         => $prev['themes'] ?? [],
            'parameters'     => $prev['parameters'] ?? [],
            'returns'        => $prev['returns'] ?? null,
            'dependencies'   => $prev['dependencies'] ?? [],
            'notes'          => $prev['notes'] ?? '',
        ];
    }

    usort($merged, function ($a, $b) {
        return [$a['side'], $a['file'], $a['line']] <=> [$b['side'], $b['file'], $b['line']];
    });

    $out = [
        'section'      => $sectionName,
        'generatedAt'  => date('c'),
        'totalCount'   => count($merged),
        'enrichedCount'=> count(array_filter($merged, fn($f) => !empty($f['enriched']))),
        'functions'    => $merged,
    ];

    file_put_contents($catalogPath, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $summary[$sectionName] = count($merged);
    $enrichedCounts[$sectionName] = $out['enrichedCount'];
    $grandTotal += count($merged);
    $serverCount = count(array_filter($merged, fn($f) => $f['side'] === 'server'));
    $clientCount = count(array_filter($merged, fn($f) => $f['side'] === 'client'));
    $sideSummary[$sectionName] = ['server' => $serverCount, 'client' => $clientCount];
    echo sprintf("%-15s : %5d functions  (server: %d, client: %d)\n", $sectionName, count($merged), $serverCount, $clientCount);
}

echo "----------------------------------------\n";
echo "TOTAL: $grandTotal functions catalogued (raw, phase 1)\n";

// Update data/progress.json (raw counters only, never touches manually-entered enrichment status)
$progressPath = $MODULE_DIR . '/data/progress.json';
$progress = file_exists($progressPath) ? json_decode(file_get_contents($progressPath), true) : [];
if (!is_array($progress)) $progress = [];
$progress['lastScanAt'] = date('c');
$progress['phase1_scan']['status'] = 'done';
$progress['phase1_scan']['totalFunctions'] = $grandTotal;
$progress['phase1_scan']['sections'] = $summary;
$progress['phase1_scan']['sectionsBySide'] = $sideSummary;
if (!isset($progress['phase2_enrichment']) || !is_array($progress['phase2_enrichment'])) {
    $progress['phase2_enrichment'] = [];
}
foreach ($summary as $sectionName => $cnt) {
    if (!isset($progress['phase2_enrichment'][$sectionName])) {
        $progress['phase2_enrichment'][$sectionName] = [
            'status' => 'todo',
            'totalFunctions' => $cnt,
            'enrichedFunctions' => 0,
            'lastFileWorked' => null,
            'notes' => '',
        ];
    } else {
        $progress['phase2_enrichment'][$sectionName]['totalFunctions'] = $cnt;
        // The catalog file is the source of truth: recount instead of trusting the
        // stored counter, then recompute status -- a rescan can add or remove
        // functions, so a previous "done" may no longer hold.
        $enriched = $enrichedCounts[$sectionName] ?? 0;
        $progress['phase2_enrichment'][$sectionName]['enrichedFunctions'] = $enriched;
        if ($cnt > 0 && $enriched >= $cnt) {
            $progress['phase2_enrichment'][$sectionName]['status'] = 'done';
        } elseif ($enriched > 0) {
            $progress['phase2_enrichment'][$sectionName]['status'] = 'in_progress';
        } else {
            $progress['phase2_enrichment'][$sectionName]['status'] = 'todo';
        }
    }
}
file_put_contents($progressPath, json_encode($progress, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

echo "progress.json updated.\n";
