<?php

require_once('retrackers.php');
Requests::requirePost();

require_once(__DIR__ . '/../../php/rtorrent.php');
define('RETRACKERS_IMPORT_ONLY', true);
require_once(__DIR__ . '/update.php');

$jResult = '';
$failure = null;
// Refusal is visible without generating cache files or touching lifecycle.
$form = rRetrackers::parseForm(null, $failure);
$trks = rRetrackers::load(false);
$save = function ($settings, $apply) use (&$trks, &$jResult, &$failure, $rootPath, $form) {
    $trks = $settings;
    if (!$trks->saveForm($form, $failure)) {
        return(false);
    }
    // Keep eligibility and the daemon's suppression policy synchronized with
    // the same profile settings before a worker may read them.
    $ok = retrackersRunLifecycleInit(
        User::getUser(),
        $rootPath . '/plugins/retrackers/run.sh',
        Utility::getPHP(),
        $jResult,
        $failure,
        null,
        $trks,
    );
    if ($ok && $apply && !RetrackersSuppression::apply($trks, false, $failure, true)) {
        $jResult .= RetrackersSuppression::errorNotice($failure);
    }
    return(true);
};
$stored = false;
if ($form !== false) {
    new rCache();
    // An older POST must not install its eligibility after a newer one stored
    // its settings: settings POSTs run one at a time. Only one that changes
    // the suppression policy waits on workers.
    $stored = RetrackersSuppression::withLock(function () use ($save, $form, &$failure) {
        $settings = rRetrackers::load(false);
        if (!$settings->changesSuppression($form)) {
            return($save($settings, false));
        }
        return(RetrackersSuppression::whileSaving(function () use ($save) {
            return($save(rRetrackers::load(false), true));
        }, $failure));
    }, false, $failure, 'settings');
}
if (!$stored) {
    header('Content-Type: application/javascript');
    header('Cache-Control: no-store');
    // Contended locks are no fault: each notice asks to try again.
    if ($failure === RetrackersSuppression::BUSY) {
        $notice = 'theUILang.retrackersSuppressBusy';
    } elseif ($failure === RetrackersSuppression::SETTINGS_BUSY) {
        $notice = 'theUILang.retrackersSettingsBusy';
    } else {
        $notice = JSON::safeEncode('Retrackers settings unchanged: ' . $failure);
    }
    echo $trks->get() . 'noty(' . $notice . ', "error");';
    exit;
}
CachedEcho::send($trks->get() . $jResult, "application/javascript");
