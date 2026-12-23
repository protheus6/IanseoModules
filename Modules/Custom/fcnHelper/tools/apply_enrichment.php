<?php
/**
 * fcnHelper - Phase 2: apply an enrichment batch
 *
 * Usage (CLI only):
 *   php.exe tools/apply_enrichment.php <Section> <batchFile.json>
 *
 * <batchFile.json> = a JSON array of objects, each MUST contain "id"
 * (the identifier returned by the scanner: "file::[Class::]name::line")
 * and may contain any of the enriched fields:
 *   description (string), themes (string[]), parameters (array),
 *   returns (object|null), dependencies (string[]), notes (string)
 *
 * All catalog content must be written in English.
 *
 * Each touched entry is automatically marked enriched=true and stamped with
 * catalogedAt = now (ISO 8601). That timestamp, compared against the entry's
 * fileModifiedAt (refreshed on every scan_inventory.php run), is what lets a
 * later session detect that a source file changed after its functions were
 * documented and flag them for review.
 *
 * Merges into data/sections/<Section>.json and updates data/progress.json.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

$MODULE_DIR = dirname(__DIR__);

if ($argc < 3) {
    fwrite(STDERR, "Usage: php apply_enrichment.php <Section> <batchFile.json>\n");
    exit(1);
}

$section = $argv[1];
$batchFile = $argv[2];

$catalogPath = $MODULE_DIR . '/data/sections/' . $section . '.json';
if (!file_exists($catalogPath)) {
    fwrite(STDERR, "Catalog not found: $catalogPath\n");
    exit(1);
}
if (!file_exists($batchFile)) {
    fwrite(STDERR, "Batch file not found: $batchFile\n");
    exit(1);
}

$catalog = json_decode(file_get_contents($catalogPath), true);
if (!is_array($catalog) || !isset($catalog['functions'])) {
    fwrite(STDERR, "Invalid catalog JSON: $catalogPath\n");
    exit(1);
}

$batch = json_decode(file_get_contents($batchFile), true);
if (!is_array($batch)) {
    fwrite(STDERR, "Invalid batch JSON: $batchFile\n");
    exit(1);
}

$byId = [];
foreach ($catalog['functions'] as $idx => $f) {
    $byId[$f['id']] = $idx;
}

$applied = 0;
$notFound = [];
$allowedFields = ['description', 'themes', 'parameters', 'returns', 'dependencies', 'notes'];
$now = date('c');

foreach ($batch as $entry) {
    if (empty($entry['id']) || !isset($byId[$entry['id']])) {
        $notFound[] = $entry['id'] ?? '(no id)';
        continue;
    }
    $idx = $byId[$entry['id']];
    foreach ($allowedFields as $field) {
        if (array_key_exists($field, $entry)) {
            $catalog['functions'][$idx][$field] = $entry[$field];
        }
    }
    $catalog['functions'][$idx]['enriched'] = true;
    $catalog['functions'][$idx]['catalogedAt'] = $now;
    $applied++;
}

$catalog['enrichedCount'] = count(array_filter($catalog['functions'], fn($f) => !empty($f['enriched'])));
$catalog['generatedAt'] = date('c');

file_put_contents($catalogPath, json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

echo "Applied: $applied / " . count($batch) . " entries to section '$section'.\n";
if (!empty($notFound)) {
    echo "IDs not found (" . count($notFound) . "):\n";
    foreach ($notFound as $id) echo "  - $id\n";
}
echo "Total enriched for '$section': {$catalog['enrichedCount']} / {$catalog['totalCount']}\n";

// Update progress.json
$progressPath = $MODULE_DIR . '/data/progress.json';
$progress = file_exists($progressPath) ? json_decode(file_get_contents($progressPath), true) : [];
if (!is_array($progress)) $progress = [];
if (!isset($progress['phase2_enrichment'][$section])) {
    $progress['phase2_enrichment'][$section] = [];
}
$progress['phase2_enrichment'][$section]['totalFunctions'] = $catalog['totalCount'];
$progress['phase2_enrichment'][$section]['enrichedFunctions'] = $catalog['enrichedCount'];
if ($catalog['enrichedCount'] >= $catalog['totalCount']) {
    $progress['phase2_enrichment'][$section]['status'] = 'done';
} elseif ($catalog['enrichedCount'] > 0) {
    $progress['phase2_enrichment'][$section]['status'] = 'in_progress';
}
$progress['lastEnrichmentAt'] = date('c');
file_put_contents($progressPath, json_encode($progress, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

echo "progress.json updated.\n";
