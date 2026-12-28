<?php
global $CFG;

if (!empty($on) && (($_SESSION['TourId'] ?? 0) > 0)) {
    $_vd_canAdmin = (!isset($acl) || !function_exists('subFeatureAcl')
        || subFeatureAcl($acl, AclModules, '') == AclReadWrite
        || subFeatureAcl($acl, AclOutput, 'outTv') == AclReadWrite);

    if ($_vd_canAdmin) {
        $ret['Video Director'][] = 'Video Director';
        $ret['Video Director'][] = 'Régie vidéo|' . $CFG->ROOT_DIR . 'Modules/Custom/VideoDirector/index.php';
    }
    unset($_vd_canAdmin);
}
