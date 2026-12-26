<?php

require_once 'init.php';
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include 'plugin_info.php';

    // UserSpice marks the registration inactive before this hook. Keep its migration history until Delete.
    deRegisterHooks($plugin_name);
    if (!$db->error()) {
        err($plugin_name.' uninstalled');
        logger($user->data()->id, 'USPlugins', $plugin_name.' uninstalled');
    } else {
        err($plugin_name.' was not uninstalled');
        logger($user->data()->id, 'USPlugins', 'Failed to uninstall plugin, Error: '.$db->errorString());
    }
}
