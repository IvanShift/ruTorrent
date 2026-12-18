<?php

// Persisted configurations may still read only $_ENV. Preserve explicit values,
// including an empty RU_LOG_FILE, which intentionally disables application logging.
foreach (['RU_LOCALHOSTS', 'RU_LOG_FILE', 'RU_TOP_DIR', 'RU_SCGI_HOST',
    'RU_SCGI_PORT', 'RU_PROFILE_PATH', 'RU_PROFILE_MASK', 'RU_TEMP_DIRECTORY'] as $setting) {
    if (!array_key_exists($setting, $_ENV)) {
        $value = getenv($setting);
        if ($value !== false) {
            $_ENV[$setting] = $value;
        }
    }
}

// Apply server policy after local/profile configuration. The same values must
// reach FPM and rTorrent's PHP CLI hooks, so both use one profile and policy.
function rutorrent_apply_server_policy()
{
    global $enableCSRFCheck, $forbidUserSettings, $trustedOrigins;
    $httpAuth = getenv('RU_HTTP_AUTH');
    if ($httpAuth !== false) {
        $enableCSRFCheck = true;
    }
    if (($httpAuth !== false && $httpAuth !== 'true')
        || getenv('RU_FORBID_USER_SETTINGS') === 'true') {
        $forbidUserSettings = true;
    }
    $origins = getenv('RU_TRUSTED_ORIGINS');
    if ($origins !== false) {
        $trustedOrigins = preg_split('/\s*,\s*/', $origins, -1, PREG_SPLIT_NO_EMPTY);
    }
}
