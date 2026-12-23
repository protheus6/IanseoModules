# Releases par module

Chaque sous-dossier décrit un module publié par le workflow `.github/workflows/release.yml`.

```json
{
  "name": "MonModule",
  "version": "1.0",
  "paths": ["Modules/Custom/MonModule", "Common/Languages/*/MonModule.php"]
}
```

- `name` : identique au nom du dossier, sans espace ; sert dans le nom du zip et du tag.
- `version` : `MAJEUR.MINEUR`, à modifier à la main pour un changement majeur ou mineur. Le PATCH est
  automatique (dernier tag `MonModule-vMAJEUR.MINEUR.N` + 1, ou 0). La numérotation est commune à Test et main.
- `paths` : dossiers, fichiers ou motifs avec jokers (`*`, `?`, `[..]`), depuis la racine du dépôt, inclus dans le zip.
  Exemple : `Common/Languages/*/MonModule.php` n'embarque que les fichiers de langue du module. Ils sont conservés dans
  le zip : on l'extrait à la racine d'iAnseo.

## Ajouter un module
Créer `.github/modules/<Nom>/module.json`. Rien d'autre à modifier.

## Fonctionnement
- Déclenché à chaque push (merge) sur `Test` ou `main`. Seuls les modules dont un fichier (de `paths` ou son
  `module.json`) a changé sont publiés. Lancement manuel possible (Actions > Release des modules > Run workflow),
  avec l'option pour tout publier.
- Zip : `[Branche]_[Module]_[Version].zip`, par exemple `main_FillPhase_1.0.3.zip`.
- Promotion : si le contenu du module est identique à celui d'une version déjà publiée (typiquement Test puis
  main), la version est reprise et le zip de la branche est ajouté à la release existante, qui devient finale
  quand il s'agit de `main`. Si le contenu diffère, une nouvelle version est créée.
- Release GitHub taguée `[Module]-v[Version]` ; les releases issues de `Test` sont marquées « pre-release ».
- Test local : `python .github/scripts/release.py build --module FillPhase --branch Test` crée le zip dans `dist/`
  sans rien publier.

## Version affichée dans le module
À la construction du zip, le script ajoute `version.json` (module, version, branche, commit) dans le dossier
`versionDir` du `module.json` (par défaut : le premier chemin de `paths`, qui doit être un dossier). Ce fichier
n'existe que dans le zip, jamais dans git. Le module l'affiche en bas de page (« MonModule v1.0.3 », ou « dev »
quand le fichier est absent, donc en développement).

## Pied de page et « Credits »
Chaque module contient `module_footer.php` (version + lien « Credits » ouvrant une fenêtre modale : module,
version, dépôt, auteur, contributeurs) et `credits.json` :

```json
{ "repository": "https://github.com/...", "author": "Nom", "contributors": ["Nom 1", "Nom 2"] }
```

Les libellés sont en anglais (iAnseo n'a pas de traduction standard pour Author / Contributors). Pour un nouveau
module : copier `module_footer.php` d'un module existant (changer `$mfName`), créer `credits.json`, et ajouter
`include(__DIR__ . '/module_footer.php');` avant l'inclusion de `Common/Templates/tail.php` de chaque page.
