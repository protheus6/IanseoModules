#!/usr/bin/env python3
"""Release par module.

Chaque module est décrit par .github/modules/<Nom>/module.json :
    {"name": "<Nom>", "version": "<MAJEUR.MINEUR>", "paths": ["dossier/ou/fichier", ...]}
"versionDir" (facultatif, 1er chemin de "paths" par défaut) : dossier où le zip reçoit
un fichier version.json, lu par le module pour afficher sa version en bas de page.
Un chemin peut contenir des jokers (* ? [..]) : "Common/Languages/*/MonModule.php".

Version : MAJEUR.MINEUR est écrit à la main dans module.json ; le PATCH est
automatique (dernier tag "<Nom>-vMAJEUR.MINEUR.N" + 1, ou 0). La numérotation est
commune à toutes les branches. Promotion : si le contenu du module est identique à celui
d'un tag existant (ex. Test -> main), la version de ce tag est reprise et le zip est
ajouté à la release existante. Le zip est nommé [Branche]_[Module]_[Version].zip et
garde les chemins relatifs à la racine d'iAnseo (à extraire dans htdocs).

Commandes :
    detect --before SHA --sha SHA [--all]   -> JSON des modules à publier
    build  --module NOM --branch BRANCHE    -> crée dist/<zip>, écrit tag/zip/version
Ajouter --dry-run à build ne change rien de plus : le script ne crée jamais de tag,
c'est le workflow qui le fait.
"""
import argparse, fnmatch, json, os, re, subprocess, sys, zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
MODULES_DIR = os.path.join(ROOT, '.github', 'modules')
ZERO = '0' * 40


def git(*args):
    return subprocess.run(['git', *args], cwd=ROOT, check=True, capture_output=True, text=True).stdout


def load_modules():
    mods = {}
    for d in sorted(os.listdir(MODULES_DIR)):
        f = os.path.join(MODULES_DIR, d, 'module.json')
        if not os.path.isfile(f):
            continue
        m = json.load(open(f, encoding='utf-8'))
        if m.get('name') != d:
            sys.exit(f'{f}: "name" doit valoir "{d}" (nom du dossier)')
        if not re.fullmatch(r'\d+\.\d+', str(m.get('version', ''))):
            sys.exit(f'{f}: "version" doit être de la forme MAJEUR.MINEUR')
        if not m.get('paths'):
            sys.exit(f'{f}: "paths" est vide')
        mods[d] = m
    return mods


def changed_files(before, sha):
    if not before or before == ZERO:
        return None
    try:
        return git('diff', '--name-only', before, sha).splitlines()
    except subprocess.CalledProcessError:
        return None  # ancien commit introuvable (force-push...) : on publie tout


def matches(f, p):
    """Fichier f couvert par le chemin p : fichier, dossier, ou motif avec jokers."""
    p = p.rstrip('/')
    if any(c in p for c in '*?['):
        return fnmatch.fnmatchcase(f, p) or fnmatch.fnmatchcase(f, p + '/*')
    return f == p or f.startswith(p + '/')


def touches(module, files):
    paths = module['paths'] + [f".github/modules/{module['name']}"]
    return any(matches(f, p) for f in files for p in paths)


def signature(module, ref):
    """Empreinte du contenu du module (chemins + blobs git) à une révision donnée."""
    import hashlib
    h = hashlib.sha1()
    for line in git('ls-tree', '-r', ref).splitlines():
        meta, path = line.split('\t', 1)
        if any(matches(path, p) for p in module['paths']):
            h.update(f'{path} {meta.split()[2]}\n'.encode())
    return h.hexdigest()


def resolve_version(module):
    """Retourne (version, existe).

    Promotion : si le contenu du module est identique à celui d'un tag existant de la même
    version MAJEUR.MINEUR (ex. Test -> main), on reprend cette version (existe=True).
    Sinon, nouveau PATCH = plus grand PATCH existant + 1 (existe=False).
    """
    name, mm = module['name'], module['version']
    pat = re.compile(rf'^{re.escape(name)}-v{re.escape(mm)}\.(\d+)$')
    found = sorted(((int(m.group(1)), t) for t in git('tag', '--list', f'{name}-v{mm}.*').split()
                    if (m := pat.match(t))), reverse=True)
    current = signature(module, 'HEAD')
    for patch, tag in found:
        if signature(module, f'refs/tags/{tag}^{{commit}}') == current:
            return f'{mm}.{patch}', True
    return f'{mm}.{found[0][0] + 1 if found else 0}', False


def cmd_detect(a):
    mods = load_modules()
    files = None if a.all else changed_files(a.before, a.sha)
    out = [n for n, m in mods.items() if files is None or touches(m, files)]
    print(json.dumps(out))


def cmd_build(a):
    mod = load_modules()[a.module]
    version, exists = resolve_version(mod)
    branch = re.sub(r'[^A-Za-z0-9._-]', '-', a.branch)
    zip_name = f'{branch}_{mod["name"]}_{version}.zip'
    tracked = git('ls-files').splitlines()
    files = []
    for p in mod['paths']:
        found = [f for f in tracked if matches(f, p)]
        if not found:
            sys.exit(f'Chemin sans fichier suivi par git : {p}')
        files += found
    os.makedirs(os.path.join(ROOT, 'dist'), exist_ok=True)
    with zipfile.ZipFile(os.path.join(ROOT, 'dist', zip_name), 'w', zipfile.ZIP_DEFLATED) as z:
        for f in sorted(set(files)):
            z.write(os.path.join(ROOT, f), f)
        vdir = mod.get('versionDir', mod['paths'][0]).rstrip('/')
        z.writestr(vdir + '/version.json', json.dumps({
            'module': mod['name'], 'version': version, 'branch': a.branch,
            'commit': git('rev-parse', 'HEAD').strip(),
        }, indent=2) + '\n')
    result = {'tag': f'{mod["name"]}-v{version}', 'zip': f'dist/{zip_name}', 'version': version,
              'exists': 'true' if exists else 'false'}
    print(json.dumps(result))
    if os.environ.get('GITHUB_OUTPUT'):
        with open(os.environ['GITHUB_OUTPUT'], 'a') as o:
            for k, v in result.items():
                o.write(f'{k}={v}\n')


p = argparse.ArgumentParser()
s = p.add_subparsers(dest='cmd', required=True)
d = s.add_parser('detect'); d.add_argument('--before', default=''); d.add_argument('--sha', default='HEAD'); d.add_argument('--all', action='store_true')
b = s.add_parser('build'); b.add_argument('--module', required=True); b.add_argument('--branch', required=True)
args = p.parse_args()
{'detect': cmd_detect, 'build': cmd_build}[args.cmd](args)
