<?php
/**
 * CustomUpdater — met à jour les modules du dépôt depuis leurs releases GitHub.
 *
 * Les releases sont produites par .github/workflows/release.yml :
 *   tag   : <Module>-v<MAJEUR>.<MINEUR>.<PATCH>
 *   asset : <Branche>_<Module>_<Version>.zip (enraciné à la racine d'iAnseo)
 *   un même zip existe par branche publiée (main_…, Test_…) ; la branche est choisie dans la page.
 */

/**
 * Configuration, lue dans modules.json (à côté de index.php) :
 *   { "repositories": [ <source>, <source>, ... ] }
 *
 * Deux types de source (clé "type", "release" par défaut) :
 *
 * 1) "release" : modules publiés comme releases GitHub (tag <Module>-v<x.y.z>, zip <branche>_<Module>_<x.y.z>.zip)
 *    {
 *      "type": "release",
 *      "label": "Nom affiché",                              (facultatif)
 *      "repository": "<propriétaire>/<dépôt>",
 *      "branches": ["main", "Test"],                        (la 1re est celle par défaut)
 *      "modules": { "<Nom>": { "paths": [...], "versionDir": "..." } }
 *    }
 *    'paths' = mêmes chemins que .github/modules/<Nom>/module.json (dossiers ou motifs avec jokers) ;
 *    'versionDir' = dossier contenant version.json (par défaut : le premier chemin).
 *
 * 2) "git" : le contenu d'une branche d'un dépôt GitHub, copié dans un dossier d'iAnseo dont le contenu est
 *    entièrement remplacé.
 *    {
 *      "type": "git",
 *      "label": "Nom affiché",                              (facultatif)
 *      "url": "https://github.com/<propriétaire>/<dépôt>",  (ou "repository": "<propriétaire>/<dépôt>")
 *      "branches": ["main"],
 *      "target": "Modules/Sets/FR"                          dossier relatif à la racine d'iAnseo, sous Modules/
 *    }
 *
 * Chaque source est identifiée par son "id" (facultatif ; par défaut "propriétaire/dépôt" pour une release,
 * "propriétaire/dépôt@dossier" pour un git).
 */
function CU_Config()
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $config = array();
    $file = dirname(__DIR__) . '/modules.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (is_file($file) && !is_array($data)) {
        $GLOBALS['CU_CONFIG_ERROR'] = 'modules.json invalide : ' . json_last_error_msg();
    }
    $repos = is_array($data) && isset($data['repositories']) && is_array($data['repositories']) ? $data['repositories'] : array();
    foreach ($repos as $r) {
        if (!is_array($r)) {
            continue;
        }
        $type = isset($r['type']) && $r['type'] === 'git' ? 'git' : 'release';
        $repository = CU_ParseRepository($r['url'] ?? ($r['repository'] ?? ''));
        if ($repository === null) {
            continue;
        }
        $branches = array();
        if (isset($r['branches']) && is_array($r['branches'])) {
            $branches = array_values(array_filter($r['branches'], function ($b) {
                return is_string($b) && preg_match('/^[A-Za-z0-9_.-]+$/', $b);
            }));
        } elseif (isset($r['branch']) && is_string($r['branch']) && preg_match('/^[A-Za-z0-9_.-]+$/', $r['branch'])) {
            $branches = array($r['branch']);
        }
        $entry = array(
            'type'       => $type,
            'repository' => $repository,
            'label'      => isset($r['label']) && is_string($r['label']) && $r['label'] !== '' ? $r['label'] : $repository,
            'branches'   => $branches ?: array('main'),
            'modules'    => array(),
        );
        if ($type === 'git') {
            $target = CU_ValidTarget($r['target'] ?? '');
            if ($target === null) {
                continue;
            }
            $entry['target'] = $target;
            $id = $repository . '@' . $target;
        } else {
            $id = $repository;
            foreach (isset($r['modules']) && is_array($r['modules']) ? $r['modules'] : array() as $name => $def) {
                if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$name) || !is_array($def) || empty($def['paths']) || !is_array($def['paths'])) {
                    continue;
                }
                $paths = array_values(array_filter($def['paths'], 'is_string'));
                if (!$paths) {
                    continue;
                }
                $entry['modules'][$name] = array(
                    'paths'      => $paths,
                    'versionDir' => isset($def['versionDir']) && is_string($def['versionDir']) ? $def['versionDir'] : $paths[0],
                );
            }
        }
        if (isset($r['id']) && is_string($r['id']) && preg_match('#^[A-Za-z0-9_.@/-]+$#', $r['id'])) {
            $id = $r['id'];
        }
        $entry['id'] = $id;
        $config[$id] = $entry;
    }
    return $config;
}

/** "https://github.com/o/r(.git)" ou "o/r" -> "o/r" ; null si invalide. */
function CU_ParseRepository($value)
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(\.git)?/?$#', $value, $m)) {
        return $m[1] . '/' . $m[2];
    }
    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $value) ? $value : null;
}

/**
 * Dossier cible d'une source "git" : relatif à la racine d'iAnseo, obligatoirement sous Modules/ (son contenu est
 * supprimé), sans « .. ». Accepte les \ . Retourne le chemin normalisé (sans / final) ou null.
 */
function CU_ValidTarget($target)
{
    if (!is_string($target)) {
        return null;
    }
    $target = trim(str_replace('\\', '/', $target), '/');
    $parts = explode('/', $target);
    if (count($parts) < 2 || $parts[0] !== 'Modules') {
        return null;
    }
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || !preg_match('/^[A-Za-z0-9_.-]+$/', $part)) {
            return null;
        }
    }
    return $target;
}

/** Tous les dépôts configurés, indexés par "propriétaire/dépôt". */
function CU_Repos()
{
    return CU_Config();
}

/** Un dépôt configuré, ou null s'il est inconnu. */
function CU_Repo($repo)
{
    $c = CU_Config();
    return is_string($repo) && isset($c[$repo]) ? $c[$repo] : null;
}

/** Ramène une branche demandée à une branche configurée du dépôt (défaut : la première). */
function CU_NormalizeBranch($repo, $branch)
{
    $r = CU_Repo($repo);
    if (!$r) {
        return '';
    }
    return in_array($branch, $r['branches'], true) ? $branch : $r['branches'][0];
}

/** Préfixe des seules URL de téléchargement acceptées pour un dépôt. */
function CU_DownloadPrefix($repo)
{
    return 'https://github.com/' . $repo . '/releases/download/';
}

/**
 * Racine d'iAnseo sur le disque (avec / final) : $CFG->DOCUMENT_PATH (défini par config.php, comme dans
 * FillPhase), à défaut déduite de l'emplacement du module.
 */
function CU_Root()
{
    global $CFG;
    if (!empty($CFG->DOCUMENT_PATH) && is_dir($CFG->DOCUMENT_PATH)) {
        return rtrim(str_replace('\\', '/', $CFG->DOCUMENT_PATH), '/') . '/';
    }
    return str_replace('\\', '/', dirname(__FILE__, 5)) . '/';
}

/** Version installée : null = absent, 'dev' = présent sans version.json, sinon "x.y.z". */
function CU_InstalledVersion($def)
{
    $dir = CU_Root() . $def['versionDir'];
    if (!is_dir($dir)) {
        return null;
    }
    $file = $dir . '/version.json';
    if (is_file($file)) {
        $data = json_decode((string)file_get_contents($file), true);
        if (is_array($data) && !empty($data['version'])) {
            return (string)$data['version'];
        }
    }
    return 'dev';
}

/** GET HTTPS d'une URL (curl), suit les redirections. Retourne array(code, corps|null, erreur). */
function CU_Http($url, $toFile = null)
{
    if (!function_exists('curl_init')) {
        return array(0, null, "L'extension PHP curl est requise.");
    }
    $ch = curl_init($url);
    $fh = null;
    $opts = array(
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_USERAGENT      => 'iAnseo-CustomUpdater',
        CURLOPT_HTTPHEADER     => array('Accept: application/vnd.github+json'),
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    );
    // Certificats : on garde toujours la vérification SSL (jamais désactivée).
    // 1) magasin de certificats de Windows si curl/PHP le permettent (PHP >= 8.2) ;
    // 2) sinon, un cacert.pem trouvé si PHP n'en déclare aucun (curl.cainfo / openssl.cafile).
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }
    if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
        $phpDir = dirname(PHP_BINARY);
        foreach (array(dirname(__DIR__) . '/cacert.pem', $phpDir . '/extras/ssl/cacert.pem', $phpDir . '/cacert.pem',
                       dirname($phpDir) . '/apache/bin/curl-ca-bundle.crt', dirname($phpDir) . '/php/extras/ssl/cacert.pem') as $ca) {
            if (is_file($ca)) {
                $opts[CURLOPT_CAINFO] = $ca;
                break;
            }
        }
    }
    if ($toFile !== null) {
        $fh = fopen($toFile, 'wb');
        if (!$fh) {
            return array(0, null, "Impossible d'écrire le fichier temporaire.");
        }
        $opts[CURLOPT_FILE] = $fh;
    } else {
        $opts[CURLOPT_RETURNTRANSFER] = true;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if ($body === false && stripos($err, 'certificate') !== false) {
        $err .= " — PHP n'a pas de certificats racine : télécharger https://curl.se/ca/cacert.pem, le placer dans "
            . "Modules/Custom/CustomUpdater/cacert.pem (ou renseigner curl.cainfo dans php.ini).";
    }
    curl_close($ch);
    if ($fh) {
        fclose($fh);
    }
    return array($code, $body === false ? null : $body, $err);
}

/** Compare deux versions "x.y.z". */
function CU_VersionCompare($a, $b)
{
    return version_compare($a, $b);
}

/**
 * Dernière release de chaque module pour une branche : celle dont le zip est nommé <branche>_<Module>_<version>.zip.
 * Retourne array('releases' => [nom => [version, tag, url, size, date]], 'error' => string|null)
 */
function CU_FetchLatest($repo, $branch)
{
    $cfg = CU_Repo($repo);
    if (!$cfg) {
        return array('releases' => array(), 'error' => 'Dépôt inconnu.');
    }
    $branch = CU_NormalizeBranch($repo, $branch);
    list($code, $body, $err) = CU_Http('https://api.github.com/repos/' . $cfg['repository'] . '/releases?per_page=100');
    if ($code !== 200 || $body === null) {
        return array('releases' => array(), 'error' => 'GitHub inaccessible (HTTP ' . $code . ($err ? ' — ' . $err : '') . ').');
    }
    $list = json_decode($body, true);
    if (!is_array($list)) {
        return array('releases' => array(), 'error' => 'Réponse GitHub invalide.');
    }
    $registry = $cfg['modules'];
    $latest = array();
    foreach ($list as $rel) {
        if (!empty($rel['draft']) || empty($rel['tag_name'])) {
            continue;
        }
        if (!preg_match('/^(.+)-v(\d+\.\d+\.\d+)$/', $rel['tag_name'], $m) || !isset($registry[$m[1]])) {
            continue;
        }
        $name = $m[1];
        $asset = null;
        $zipName = $branch . '_' . $name . '_' . $m[2] . '.zip';
        foreach (isset($rel['assets']) && is_array($rel['assets']) ? $rel['assets'] : array() as $a) {
            if (($a['name'] ?? '') === $zipName) {
                $asset = $a;
                break;
            }
        }
        if ($asset === null || strpos((string)$asset['browser_download_url'], CU_DownloadPrefix($cfg['repository'])) !== 0) {
            continue;
        }
        if (!isset($latest[$name]) || CU_VersionCompare($m[2], $latest[$name]['version']) > 0) {
            $latest[$name] = array(
                'version'    => $m[2],
                'tag'        => $rel['tag_name'],
                'url'        => $asset['browser_download_url'],
                'size'       => (int)($asset['size'] ?? 0),
                'date'       => substr((string)($rel['published_at'] ?? ''), 0, 10),
            );
        }
    }
    return array('releases' => $latest, 'error' => null);
}

/** État de chaque module : installé, dernière release, mise à jour possible. */
function CU_GetStatus($repo, $branch)
{
    $cfg = CU_Repo($repo);
    if (!$cfg) {
        return array('modules' => array(), 'branch' => '', 'error' => 'Dépôt inconnu.', 'env' => array('zip' => true, 'curl' => true));
    }
    $branch = CU_NormalizeBranch($repo, $branch);
    if ($cfg['type'] === 'git') {
        return CU_GetStatusGit($cfg, $branch);
    }
    $fetch = CU_FetchLatest($repo, $branch);
    $rows = array();
    foreach ($cfg['modules'] as $name => $def) {
        $inst = CU_InstalledVersion($def);
        $rel = $fetch['releases'][$name] ?? null;
        $canUpdate = false;
        if ($rel) {
            $canUpdate = ($inst === null || $inst === 'dev' || CU_VersionCompare($rel['version'], $inst) > 0);
        }
        $rows[] = array(
            'name'      => $name,
            'installed' => $inst,
            'latest'    => $rel ? $rel['version'] : null,
            'date'      => $rel ? $rel['date'] : null,
            'size'      => $rel ? $rel['size'] : 0,
            'canUpdate' => $canUpdate,
        );
    }
    return array('modules' => $rows, 'branch' => $branch, 'root' => CU_Root(), 'error' => $fetch['error'],
        'env' => array('zip' => class_exists('ZipArchive'), 'curl' => function_exists('curl_init')));
}

/** Un chemin du zip est-il dans le périmètre du module ? */
function CU_PathAllowed($entry, $patterns)
{
    if ($entry === '' || $entry[0] === '/' || strpos($entry, '\\') !== false || strpos($entry, "\0") !== false
        || preg_match('#(^|/)\.\.(/|$)#', $entry) || preg_match('#^[A-Za-z]:#', $entry)) {
        return false;
    }
    foreach ($patterns as $p) {
        if (strpbrk($p, '*?[') !== false) {
            if (fnmatch($p, $entry, FNM_PATHNAME)) {
                return true;
            }
        } elseif ($entry === $p || strpos($entry, rtrim($p, '/') . '/') === 0) {
            return true;
        }
    }
    return false;
}

/** Sauvegarde les fichiers actuels du module dans backup/<Module>_<date>.zip. Retourne le chemin ou null. */
function CU_Backup($name, $patterns)
{
    $root = CU_Root();
    $dir = dirname(__DIR__) . '/backup';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return null;
    }
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    $files = array();
    foreach ($patterns as $p) {
        if (strpbrk($p, '*?[') !== false) {
            foreach (glob($root . $p) ?: array() as $f) {
                $files[] = $f;
            }
        } elseif (is_dir($root . $p)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $p, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $files[] = str_replace('\\', '/', $f->getPathname());
                }
            }
        }
    }
    if (!$files) {
        return '';
    }
    $zipPath = $dir . '/' . $name . '_' . date('Ymd-His') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        return null;
    }
    foreach ($files as $f) {
        $f = str_replace('\\', '/', $f);
        $zip->addFile($f, substr($f, strlen($root)));
    }
    $zip->close();
    return $zipPath;
}

/** Télécharge et installe la dernière release d'un module. Retourne array(ok, message). */
function CU_Install($repo, $name, $branch)
{
    $cfg = CU_Repo($repo);
    if ($cfg && $cfg['type'] === 'git') {
        return CU_InstallGit($cfg, $name, CU_NormalizeBranch($repo, $branch));
    }
    $registry = $cfg ? $cfg['modules'] : array();
    if (!isset($registry[$name])) {
        return array(false, 'Module inconnu.');
    }
    if (!class_exists('ZipArchive')) {
        return array(false, "L'extension PHP zip est requise.");
    }
    $fetch = CU_FetchLatest($repo, $branch);
    if ($fetch['error']) {
        return array(false, $fetch['error']);
    }
    $rel = $fetch['releases'][$name] ?? null;
    if (!$rel) {
        return array(false, 'Aucune release disponible pour ce module.');
    }
    if (strpos($rel['url'], CU_DownloadPrefix($cfg['repository'])) !== 0) {
        return array(false, 'URL de téléchargement refusée.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'cu_');
    list($code, , $err) = CU_Http($rel['url'], $tmp);
    if ($code !== 200) {
        @unlink($tmp);
        return array(false, 'Téléchargement impossible (HTTP ' . $code . ($err ? ' — ' . $err : '') . ').');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        return array(false, 'Archive invalide.');
    }
    // Validation complète AVANT toute écriture : tout fichier hors du périmètre du module annule l'installation.
    $patterns = $registry[$name]['paths'];
    $entries = array();
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        if (substr($entry, -1) === '/') {
            continue;
        }
        if (!CU_PathAllowed($entry, $patterns)) {
            $zip->close();
            @unlink($tmp);
            return array(false, 'Archive refusée : fichier hors du module (' . $entry . ').');
        }
        $entries[] = $entry;
    }
    if (!$entries) {
        $zip->close();
        @unlink($tmp);
        return array(false, 'Archive vide.');
    }

    $backup = CU_Backup($name, $patterns);
    if ($backup === null) {
        $zip->close();
        @unlink($tmp);
        return array(false, 'Sauvegarde impossible : mise à jour annulée.');
    }

    $root = CU_Root();
    foreach ($entries as $entry) {
        $dest = $root . $entry;
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0775, true)) {
            $zip->close();
            @unlink($tmp);
            return array(false, 'Impossible de créer le dossier de ' . $entry . '. Sauvegarde : ' . ($backup ?: 'aucune'));
        }
        $data = $zip->getFromName($entry);
        if ($data === false || file_put_contents($dest, $data) === false) {
            $zip->close();
            @unlink($tmp);
            return array(false, 'Écriture impossible : ' . $entry . '. Sauvegarde : ' . ($backup ?: 'aucune'));
        }
    }
    $zip->close();
    @unlink($tmp);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return array(true, $name . ' mis à jour en ' . $rel['version'] . '.');
}

// ======================================================================
// Source de type "git" : contenu d'une branche copié dans un dossier cible
// ======================================================================

const CU_MARKER = '.customupdater.json';

/** Dernier commit d'une branche : array(sha, date, error). */
function CU_GitLatest($cfg, $branch)
{
    list($code, $body, $err) = CU_Http('https://api.github.com/repos/' . $cfg['repository'] . '/commits/' . rawurlencode($branch));
    if ($code !== 200 || $body === null) {
        return array(null, null, 'GitHub inaccessible (HTTP ' . $code . ($err ? ' — ' . $err : '') . ').');
    }
    $d = json_decode($body, true);
    if (!is_array($d) || empty($d['sha']) || !preg_match('/^[0-9a-f]{40}$/', $d['sha'])) {
        return array(null, null, 'Réponse GitHub invalide.');
    }
    return array($d['sha'], substr((string)($d['commit']['committer']['date'] ?? ''), 0, 10), null);
}

/** Version installée d'une source git : null = dossier absent, 'dev' = pas de marqueur, sinon sha court. */
function CU_GitInstalled($cfg)
{
    $dir = CU_Root() . $cfg['target'];
    if (!is_dir($dir)) {
        return null;
    }
    $file = $dir . '/' . CU_MARKER;
    $m = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (is_array($m) && !empty($m['sha']) && is_string($m['sha'])) {
        $branch = isset($m['branch']) && is_string($m['branch']) ? $m['branch'] : '';
        return substr($m['sha'], 0, 7) . ($branch !== '' ? ' (' . $branch . ')' : '');
    }
    return 'dev';
}

function CU_GitStatusRow($cfg, $branch, $sha, $date)
{
    $inst = CU_GitInstalled($cfg);
    $file = CU_Root() . $cfg['target'] . '/' . CU_MARKER;
    $m = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    $same = is_array($m) && ($m['sha'] ?? '') === $sha && ($m['branch'] ?? '') === $branch;
    return array(
        'name'      => $cfg['target'],
        'installed' => $inst,
        'latest'    => $sha ? substr($sha, 0, 7) : null,
        'date'      => $date,
        'size'      => 0,
        'canUpdate' => $sha !== null && !$same,
    );
}

function CU_GetStatusGit($cfg, $branch)
{
    list($sha, $date, $error) = CU_GitLatest($cfg, $branch);
    return array('modules' => array(CU_GitStatusRow($cfg, $branch, $sha, $date)), 'branch' => $branch, 'root' => CU_Root(),
        'error' => $error, 'env' => array('zip' => class_exists('ZipArchive'), 'curl' => function_exists('curl_init')));
}

/** Supprime un dossier et tout son contenu. */
function CU_RmTree($dir)
{
    if (!is_dir($dir)) {
        return true;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $ok = ($f->isDir() && !$f->isLink()) ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        if (!$ok) {
            return false;
        }
    }
    return @rmdir($dir);
}

/**
 * Remplace TOUT le contenu du dossier cible par celui de la branche. L'archive est d'abord extraite dans un dossier
 * voisin ; le dossier cible n'est touché qu'une fois l'extraction réussie (échange par renommage).
 */
function CU_InstallGit($cfg, $name, $branch)
{
    if ($name !== $cfg['target']) {
        return array(false, 'Cible inconnue.');
    }
    if (!class_exists('ZipArchive')) {
        return array(false, "L'extension PHP zip est requise.");
    }
    list($sha, $date, $error) = CU_GitLatest($cfg, $branch);
    if ($error) {
        return array(false, $error);
    }
    // Archive figée sur le commit lu ci-dessus (github.com redirige vers codeload.github.com).
    $url = 'https://github.com/' . $cfg['repository'] . '/archive/' . $sha . '.zip';
    $tmp = tempnam(sys_get_temp_dir(), 'cu_');
    list($code, , $err) = CU_Http($url, $tmp);
    if ($code !== 200) {
        @unlink($tmp);
        return array(false, 'Téléchargement impossible (HTTP ' . $code . ($err ? ' — ' . $err : '') . ').');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        return array(false, 'Archive invalide.');
    }

    // GitHub place tout dans un dossier racine unique <dépôt>-<sha>/ : on le retire. Validation avant toute écriture.
    $entries = array();
    $top = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        if (strpos($entry, '/') === false || $entry[0] === '/' || strpos($entry, '\\') !== false || strpos($entry, "\0") !== false
            || preg_match('#(^|/)\.\.(/|$)#', $entry) || preg_match('#^[A-Za-z]:#', $entry)) {
            $zip->close();
            @unlink($tmp);
            return array(false, 'Archive refusée : chemin inattendu (' . $entry . ').');
        }
        $first = substr($entry, 0, strpos($entry, '/'));
        if ($top === null) {
            $top = $first;
        } elseif ($first !== $top) {
            $zip->close();
            @unlink($tmp);
            return array(false, 'Archive refusée : plusieurs dossiers racine.');
        }
        if (substr($entry, -1) === '/') {
            continue;
        }
        $entries[$entry] = substr($entry, strlen($top) + 1);
    }
    if (!$entries) {
        $zip->close();
        @unlink($tmp);
        return array(false, 'Archive vide.');
    }

    $backup = CU_Backup('git_' . str_replace('/', '_', $cfg['target']), array($cfg['target']));
    if ($backup === null) {
        $zip->close();
        @unlink($tmp);
        return array(false, 'Sauvegarde impossible : mise à jour annulée.');
    }

    $root = CU_Root();
    $target = $root . $cfg['target'];
    $new = $target . '.cu_new';
    $old = $target . '.cu_old';
    if (!CU_RmTree($new) || !CU_RmTree($old)) {
        $zip->close();
        @unlink($tmp);
        return array(false, 'Impossible de nettoyer un dossier temporaire précédent (' . $cfg['target'] . '.cu_new / .cu_old).');
    }
    $fail = function ($msg) use ($zip, $tmp, $new, $backup) {
        $zip->close();
        @unlink($tmp);
        CU_RmTree($new);
        return array(false, $msg . ' Dossier cible inchangé. Sauvegarde : ' . ($backup ?: 'aucune'));
    };
    foreach ($entries as $entry => $rel) {
        $dest = $new . '/' . $rel;
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0775, true)) {
            return $fail('Impossible de créer le dossier de ' . $rel . '.');
        }
        $data = $zip->getFromName($entry);
        if ($data === false || file_put_contents($dest, $data) === false) {
            return $fail('Écriture impossible : ' . $rel . '.');
        }
    }
    file_put_contents($new . '/' . CU_MARKER, json_encode(array(
        'repository' => $cfg['repository'], 'branch' => $branch, 'sha' => $sha, 'date' => $date, 'installed' => date('c'),
    ), JSON_PRETTY_PRINT));
    $zip->close();
    @unlink($tmp);

    // Échange : ancien contenu mis de côté, nouveau mis en place, ancien supprimé.
    if (is_dir($target) && !@rename($target, $old)) {
        CU_RmTree($new);
        return array(false, 'Impossible de remplacer ' . $cfg['target'] . ' (fichiers verrouillés ?). Dossier cible inchangé. Sauvegarde : ' . ($backup ?: 'aucune'));
    }
    if (!@rename($new, $target)) {
        if (is_dir($old)) {
            @rename($old, $target);
        }
        CU_RmTree($new);
        return array(false, 'Mise en place impossible : ancien contenu restauré. Sauvegarde : ' . ($backup ?: 'aucune'));
    }
    CU_RmTree($old);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return array(true, $cfg['target'] . ' remplacé par ' . $cfg['repository'] . ' (' . $branch . ', ' . substr($sha, 0, 7) . ').');
}
