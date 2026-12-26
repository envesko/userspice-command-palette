<?php

require_once 'init.php';
// Called only when the plugin is actively DELETED (not on deactivate).
if (in_array($user->data()->id, $master_account)) {
    include 'plugin_info.php';

    global $abs_us_root, $us_url_root;

    $db = DB::getInstance();
    $db->query('DELETE FROM us_plugins WHERE plugin = ?', [$plugin_name]);
    try {
        $db->query('DROP TABLE IF EXISTS commandpalette_config');
    } catch (Exception $e) {
        // fail silent on delete
    }

    $settingsPath = $abs_us_root.$us_url_root.'usersc/plugins/'.$plugin_name.'/settings.json';
    if (is_file($settingsPath)) {
        @unlink($settingsPath);
    }

    logger($user->data()->id, 'USPlugins', $plugin_name.' deleted (config removed)');
}
