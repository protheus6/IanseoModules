<?php

if (!empty($on) && (subFeatureAcl($acl ?? [], AclRoot, '') == AclReadWrite)) {
    if (!isset($ret['MODS']['Tools'])) {
        $ret['MODS']['Tools'][] = 'Tools';
    }
    $ret['MODS']['Tools'][] = 'fcnHelper (iAnseo functions)' . '|' . $CFG->ROOT_DIR . 'Modules/Custom/fcnHelper/';
}
