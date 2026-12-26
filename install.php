<?php

require_once 'init.php';
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include 'plugin_info.php';

    require_once __DIR__.'/functions.php';
    require_once __DIR__.'/settings_upgrade.php';
    $cmdPaletteInstallError = null;
    // The manager also calls install on reactivation. After step 2 only Configure may restore a lost row.
    $cmdPaletteRegistration = $db->query('SELECT updates FROM us_plugins WHERE plugin = ?', [$plugin_name])->first();
    $cmdPaletteUpdates = $cmdPaletteRegistration && $cmdPaletteRegistration->updates != ''
        ? json_decode($cmdPaletteRegistration->updates, true) : [];
    if ($db->error() || !is_array($cmdPaletteUpdates)) {
        $cmdPaletteInstallError = 'Command Palette could not read its update history. Check the database, then activate again.';
    } elseif (!in_array(2, $cmdPaletteUpdates) && !CmdPalette_prepareSettings()) {
        $cmdPaletteInstallError = 'Command Palette could not prepare its settings. Check the legacy file and database, then activate again.';
    } elseif (!$cmdPaletteRegistration) {
        if (!$db->insert('us_plugins', ['plugin' => $plugin_name, 'status' => 'installed'])) {
            $cmdPaletteInstallError = 'Command Palette could not register. Check the database, then activate again.';
            logger($user->data()->id, 'USPlugins', 'Failed to install plugin, Error: '.$db->errorString());
        } else {
            err($plugin_name.' installed');
            logger($user->data()->id, 'USPlugins', $plugin_name.' installed');
        }
    }

    if ($cmdPaletteInstallError !== null) {
        usError($cmdPaletteInstallError);
        // UserSpice 6.2.1 marks the plugin active before install and ignores a return
        // from this include. Restore the manager's inactive state and stop its success path.
        if (($usplugins[$plugin_name] ?? null) == 1) {
            $db->update('us_plugins', ['plugin', '=', $plugin_name], ['status' => 'uninstalled']);
            $usplugins[$plugin_name] = 2;
            write_php_ini($usplugins, $abs_us_root.$us_url_root.'usersc/plugins/plugins.ini.php');
            Redirect::to($us_url_root.'users/admin.php?view=plugins');
        }

        return;
    }

    $hooks = [];
    registerHooks($hooks, $plugin_name);
}
