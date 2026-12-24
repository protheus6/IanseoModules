<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

$PAGE_TITLE    = 'FillPhase — Simulateur de progression de tournoi';
$IncludeJquery = true;

$fpRoot = $CFG->ROOT_DIR . 'Modules/Custom/FillPhase/';

$JS_SCRIPT = array(
    '<link rel="stylesheet" href="' . $fpRoot . 'fillphase.css">',
    '<script>var FP_AJAX = ' . json_encode($fpRoot . 'ajax.php') . ';</script>',
    '<script src="' . $fpRoot . 'fillphase.js"></script>',
);

include('Common/Templates/head.php');
?>

<table class="Tabella" style="width:100%;">
  <tr>
    <th class="Title" colspan="3">FillPhase — Simulateur de progression de tournoi</th>
  </tr>
</table>

<div class="fp-warning">
  ⚠ Outil de simulation/dev — à utiliser uniquement sur un tournoi de test. Les actions écrivent
  directement des scores aléatoires en base et sont irréversibles.
  <br><br>
  <input type="button" class="Button fp-btn-danger" value="Réinitialiser le concours" onclick="fpResetTournament()">
  <span style="font-size:.85em;">(remet à zéro toutes les qualifications et toutes les finales de ce tournoi)</span>
</div>

<!-- =====================================================================
     Outils (indépendants du tournoi)
     ===================================================================== -->
<div class="fp-section">
  <div class="fp-section-title" onclick="fpToggleSection(this, event)">
    <span class="fp-title-label"><span class="fp-collapse-arrow">▾</span>Outils</span>
  </div>
  <div class="fp-tool-row">
    <div class="fp-tool-label">Blason « Vegas FR » (tri-spot 6-10 avec le visuel triangulaire du Vegas)</div>
    <div class="fp-tool-action">
      <span id="fpVegasFRBadge" class="fp-badge fp-badge-waiting">...</span>
      <input type="button" class="Button fp-btn-go" id="fpVegasFRBtn" value="Installer le blason Vegas FR" onclick="fpInstallVegasFRTarget()">
    </div>
  </div>
</div>

<!-- =====================================================================
     Qualifications
     ===================================================================== -->
<div class="fp-section">
  <div class="fp-section-title" onclick="fpToggleSection(this, event)">
    <span class="fp-title-label"><span class="fp-collapse-arrow">▾</span>Qualification</span>
  </div>
  <table class="Tabella fp-table" id="fpQualTable">
    <thead>
      <tr>
        <th>Départ</th>
        <th>Série</th>
        <th>Archers</th>
        <th>Score Saisi</th>
        <th>Validés</th>
        <th>
          Score / Validation<br>
          <input type="button" class="Button fp-btn-go fp-th-btn" value="Saisir tous les départs restants" onclick="fpFillQualAll()">
        </th>
        <th>Gestion archers</th>
      </tr>
    </thead>
    <tbody id="fpQualBody">
      <tr><td colspan="7"><em>Chargement...</em></td></tr>
    </tbody>
  </table>
</div>

<!-- =====================================================================
     Round robin (poules toutes rondes)
     ===================================================================== -->
<div class="fp-section" id="fpRRSection" style="display:none">
  <div class="fp-section-title" onclick="fpToggleSection(this, event)">
    <span class="fp-title-label"><span class="fp-collapse-arrow">▾</span>Round robin</span>
    <span class="fp-actions">
      <input type="button" class="Button fp-btn-go" value="Tout faire avancer jusqu'au bout" onclick="fpRRRunAll()">
      <input type="button" class="Button fp-btn-danger" value="Réinitialiser tous les round robin" onclick="fpRRReset('')">
    </span>
  </div>
  <table class="Tabella fp-table" id="fpRRTable">
    <thead>
      <tr>
        <th>Catégorie</th>
        <th>Niveaux (matchs validés / matchs)</th>
        <th>Prochaine étape</th>
        <th>Statut</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody id="fpRRBody">
      <tr><td colspan="5"><em>Chargement...</em></td></tr>
    </tbody>
  </table>
</div>

<!-- =====================================================================
     Finales par équipes
     ===================================================================== -->
<div class="fp-section">
  <div class="fp-section-title" onclick="fpToggleSection(this, event)">
    <span class="fp-title-label"><span class="fp-collapse-arrow">▾</span>Finales par Équipes</span>
  </div>
  <table class="Tabella fp-table" id="fpFinalTeamTable">
    <thead>
      <tr>
        <th>Catégorie</th>
        <th>Phase en cours</th>
        <th>Statut</th>
        <th>
          Action<br>
          <input type="button" class="Button fp-btn-go fp-th-btn" value="Initialiser les phases par équipes" onclick="fpInitFinalPhases(1)">
          <input type="button" class="Button fp-btn-danger fp-th-btn" value="Réinitialiser les finales par équipes" onclick="fpResetFinalsAll(1)">
        </th>
      </tr>
    </thead>
    <tbody id="fpFinalTeamBody">
      <tr><td colspan="4"><em>Chargement...</em></td></tr>
    </tbody>
  </table>
</div>

<!-- =====================================================================
     Finales individuelles
     ===================================================================== -->
<div class="fp-section">
  <div class="fp-section-title" onclick="fpToggleSection(this, event)">
    <span class="fp-title-label"><span class="fp-collapse-arrow">▾</span>Finales Individuelles</span>
  </div>
  <table class="Tabella fp-table" id="fpFinalIndTable">
    <thead>
      <tr>
        <th>Catégorie</th>
        <th>Phase en cours</th>
        <th>Statut</th>
        <th>
          Action<br>
          <input type="button" class="Button fp-btn-go fp-th-btn" value="Initialiser les phases individuelles" onclick="fpInitFinalPhases(0)">
          <input type="button" class="Button fp-btn-danger fp-th-btn" value="Réinitialiser les finales individuelles" onclick="fpResetFinalsAll(0)">
        </th>
      </tr>
    </thead>
    <tbody id="fpFinalIndBody">
      <tr><td colspan="4"><em>Chargement...</em></td></tr>
    </tbody>
  </table>
</div>

<div id="fpStatus" class="fp-status"></div>

<div id="fpCompleteModal" class="fp-modal fp-hidden">
  <div class="fp-modal-box">
    <div class="fp-modal-title">Inscrire des archers sur le départ <span id="fpCompleteModalSession"></span></div>
    <p class="fp-modal-hint">Les archers sont inscrits sur ce départ mais ne reçoivent pas de cible ici — utilisez ensuite le bouton « Affecter les cibles » pour les placer.</p>
    <div class="fp-modal-field">
      <label>Catégorie d'âge</label>
      <div id="fpCompleteClass" class="fp-checklist"></div>
    </div>
    <div class="fp-modal-field">
      <label>Genre</label>
      <div id="fpCompleteSex" class="fp-checklist">
        <label><input type="checkbox" value="0"> Homme</label>
        <label><input type="checkbox" value="1"> Femme</label>
      </div>
    </div>
    <div class="fp-modal-field">
      <label>Arme</label>
      <div id="fpCompleteDivision" class="fp-checklist"></div>
    </div>
    <div class="fp-modal-field">
      <label for="fpCompleteClubPrefix">Préfixe n° de structure</label>
      <input type="text" id="fpCompleteClubPrefix" placeholder="ex. 0893">
    </div>
    <div class="fp-modal-field">
      <label for="fpCompleteCount">Nombre d'archers</label>
      <input type="number" id="fpCompleteCount" min="1" value="1">
    </div>
    <div class="fp-modal-actions">
      <input type="button" class="Button" value="Annuler" onclick="fpCloseCompleteModal()">
      <input type="button" class="Button fp-btn-go" value="Inscrire" onclick="fpSubmitCompleteModal()">
    </div>
  </div>
</div>

<div id="fpOverlay" class="fp-overlay fp-hidden">
  <div class="fp-overlay-box">
    <div class="fp-spinner"></div>
    <div id="fpOverlayText" class="fp-overlay-text">Traitement...</div>
  </div>
</div>

<?php include(__DIR__ . '/module_footer.php'); ?>
<?php include('Common/Templates/tail.php'); ?>
