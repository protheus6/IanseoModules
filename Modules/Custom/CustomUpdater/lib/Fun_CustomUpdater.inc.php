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
 *   {
 *     "repositories": [
 *       {
 *         "label": "Nom affiché",                              (facultatif)
 *         "repository": "<propriétaire>/<dépôt>",             dépôt GitHub des releases
 *         "branches": ["main", "Test"],                       branches proposées (la 1re par défaut)
 *         "modules": { "<Nom>": { "paths": [...], "versionDir": "..." } }
 *       }
 *     ]
 *   }
 * 'paths' = mêmes chemins que .github/modules/<Nom>/module.json (dossiers ou motifs avec jokers) ;
 * 'versionDir' = dossier contenant version.json (par défaut : le premier chemin).
 * Chaque dépôt est identifié par son "propriétaire/dépôt".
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
    $repos = is_array($data) && isset($data['repositories']) && is_array($data['repositories']) ? $data['repositories'] : array();
    foreach ($repos as $r) {
        if (!is_array($r) || !isset($r['repository']) || !is_string($r['repository'])
            || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r['repository'])) {
            continue;
        }
        $branches = array();
        if (isset($r['branches']) && is_array($r['branches'])) {
            $branches = array_values(array_filter($r['branches'], function ($b) {
                return is_string($b) && preg_match('/^[A-Za-z0-9_.-]+$/', $b);
            }));
        }
        $modules = array();
        foreach (isset($r['modules']) && is_array($r['modules']) ? $r['modules'] : array() as $name => $def) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$name) || !is_array($def) || empty($def['paths']) || !is_array($def['paths'])) {
                continue;
            }
            $paths = array_values(array_filter($def['paths'], 'is_string'));
            if (!$paths) {
                continue;
            }
            $modules[$name] = array(
                'paths'      => $paths,
                'versionDir' => isset($def['versionDir']) && is_string($def['versionDir']) ? $def['versionDir'] : $paths[0],
            );
        }
        $config[$r['repository']] = array(
            'repository' => $r['repository'],
            'label'      => isset($r['label']) && is_string($r['label']) && $r['label'] !== '' ? $r['label'] : $r['repository'],
            'branches'   => $branches ?: array('main'),
            'modules'    => $modules,
        );
    }
    return $config;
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
    list($code, $body, $err) = CU_Http('https://api.github.com/repos/' . $repo . '/releases?per_page=100');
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
        if ($asset === null || strpos((string)$asset['browser_download_url'], CU_DownloadPrefix($repo)) !== 0) {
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
    if (strpos($rel['url'], CU_DownloadPrefix($repo)) !== 0) {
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
