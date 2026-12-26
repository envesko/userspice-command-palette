<?php

include __DIR__.'/plugin_info.php';
if (!in_array($user->data()->id, $master_account) || !pluginActive($plugin_name, true)) {
    return;
}

$db = DB::getInstance();
require_once __DIR__.'/functions.php';
require_once __DIR__.'/settings_upgrade.php';
$registration = $db->query('SELECT id, updates FROM us_plugins WHERE plugin = ?', [$plugin_name])->first();
$updates = $registration && $registration->updates != '' ? json_decode($registration->updates, true) : [];
if (!$registration || !is_array($updates)) {
    usError('Command Palette could not read its update history.');

    return;
}

if (!in_array(2, $updates)) {
    if (!CmdPalette_prepareSettings()) {
        usError('Command Palette could not verify its settings. Check the legacy file and database, then retry the update.');

        return;
    }
    // The conversion includes step 1 for sites upgrading directly from JSON.
    if (!in_array(1, $updates)) {
        $updates[] = 1;
    }
    $updates[] = 2;
    $json = json_encode($updates);
    if (!$db->update('us_plugins', $registration->id, ['updates' => $json, 'last_check' => date('Y-m-d H:i:s')])) {
        usError('Command Palette settings are stored but the update could not be recorded. Retry the update.');

        return;
    }
    $saved = $db->query('SELECT updates FROM us_plugins WHERE id = ?', [$registration->id])->first();
    if (!$saved || $saved->updates !== $json) {
        usError('Command Palette could not verify its update history. Retry the update.');

        return;
    }
    // Only retire the exact legacy file imported by this request, never an unrelated leftover.
    if (isset($GLOBALS['cmdpalette_imported_json'])) {
        $path = __DIR__.'/settings.json';
        if (!is_link($path) && @file_get_contents($path) === $GLOBALS['cmdpalette_imported_json'] && !@unlink($path)) {
            usError('Command Palette saved the settings. The old settings file could not be removed and will be ignored.');
        }
        unset($GLOBALS['cmdpalette_imported_json']);
    }
    logger($user->data()->id, 'Migrations', 'Command Palette settings migration completed.');
}
