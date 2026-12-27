<?php

if (!empty($on) && (subFeatureAcl($acl ?? [], AclRoot, '') == AclReadWrite)) {
    if (!isset($ret['MODS']['Tools'])) {
        $ret['MODS']['Tools'][] = 'Tools';
    }
    $ret['MODS']['Tools'][] = 'Mise à jour des modules' . '|' . $CFG->ROOT_DIR . 'Modules/Custom/CustomUpdater/';
}
