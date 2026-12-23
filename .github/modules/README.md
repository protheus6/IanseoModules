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
- Release GitHub taguée `[Module]-v[Version]` ; les releases issues de `Test` sont marquées « pre-release ».
- Test local : `python .github/scripts/release.py build --module FillPhase --branch Test` crée le zip dans `dist/`
  sans rien publier.
