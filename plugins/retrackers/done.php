<?php

define('RETRACKERS_IMPORT_ONLY', true);
require_once(dirname(__FILE__) . "/update.php");

$user = User::getUser();
$failure = null;
$pluginDone = retrackersRunLifecycleDone($user, $jResult, $failure);
if ($pluginDone) {
    require_once(__DIR__ . '/retrackers.php');
    if (rRetrackers::load(false)->hasSuppressionSettings()) {
        require_once(__DIR__ . '/../../php/rtorrent.php');
        if (!RetrackersSuppression::refresh(true, $failure)) {
            $jResult .= RetrackersSuppression::errorNotice($failure);
            $pluginDone = false;
        }
    }
}
