<?php

if (!empty($on) && (subFeatureAcl($acl ?? [], AclCompetition, 'cData') == AclReadWrite)) {
    if (!isset($ret['MODS']['Tools'])) {
        $ret['MODS']['Tools'][] = 'Tools';
    }
    $ret['MODS']['Tools'][] = 'Blasons par catégorie' . '|' . $CFG->ROOT_DIR . 'Modules/Custom/CustClass/';
}
