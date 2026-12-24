<?php
// Pied de page : version du module, écrite dans version.json par le pipeline de release ("dev" si absent).
$moduleVersionFile = dirname(__DIR__) . '/version.json';
$moduleVersionInfo = is_file($moduleVersionFile) ? json_decode(file_get_contents($moduleVersionFile), true) : null;
echo '<div style="text-align:right;font-size:.75em;color:#888;margin:8px 12px">DragDropTarget ' . htmlspecialchars(isset($moduleVersionInfo['version']) ? 'v' . $moduleVersionInfo['version'] : 'dev') . '</div>';
