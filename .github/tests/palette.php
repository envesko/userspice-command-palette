<?php

// CLI only. The fixture site and disposable schema come from bootstrap.php.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__.'/bootstrap.php';
require_once $source.'/users/classes/Input.php';
require_once $source.'/users/helpers/permissions.php';

class Token
{
    public static function check($token)
    {
        return $token === 'fixture';
    }
}

class Server
{
    public static function get($key)
    {
        return $_SERVER[$key];
    }
}

function tokenHere()
{
    return '<input type="hidden" name="csrf" value="fixture">';
}

$sitePlugin = $abs_us_root.'/usersc/plugins/commandpalette';
$pluginsIni = dirname($sitePlugin).'/plugins.ini.php';
if ($worker) {
    $actions = ['activate' => 1, 'deactivate' => 2, 'delete' => 0];
    if (isset($actions[$argv[2]])) {
        // Stock 6.2.1 sets both statuses before including the plugin scripts.
        $action = $argv[2];
        $usplugins = ['other' => 1, 'commandpalette' => $actions[$action]];
        sql("UPDATE us_plugins SET status = ? WHERE plugin = 'commandpalette'", [$action === 'activate' ? 'active' : 'uninstalled']);
        write_php_ini($usplugins, $pluginsIni);
        if ($action === 'activate') {
            installPlugin();
            exit('activated');
        }
        lifecycle('uninstall');
        if ($action === 'delete') {
            lifecycle('delete');
        }
        exit;
    }
    if ($argv[2] === 'migrate') {
        lifecycle('migrate');
        exit(json_encode($notices ?? []));
    }
    if ($argv[2] === 'configure') {
        $user->id = (int) $argv[3];
        $_POST = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
        $_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
        lifecycle('configure');
        exit;
    }
    $user->id = (int) $argv[4];
    $_GET = ['token' => $argv[5], 'q' => $argv[3]];
    register_shutdown_function(static function () {
        fwrite(STDERR, (string) (http_response_code() ?: 200));
    });
    require $sitePlugin.'/assets/parsers/user_search.php';
    exit;
}

function paletteRequest($action, ...$args)
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $action, ...$args],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check($process !== false, "Start $action request");
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $actual = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, "$action failed: $actual");

    return [$body, $actual];
}

function paletteSearch($query, $userId = 77, $token = 'fixture', $status = 200)
{
    [$body, $actual] = paletteRequest('search', $query, (string) $userId, $token);
    $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    check($actual === (string) $status, "Expected HTTP $status for account $userId, received $actual");
    check($response['state'] === ($status === 200) && is_array($response['results']), "Unexpected search state for $query");
    if ($status !== 200) {
        check($response['results'] === [], 'Denied searches return no accounts');
    }

    return $response['results'];
}

function paletteStoredSettings()
{
    $rows = sql('SELECT SettingsJson FROM commandpalette_config WHERE id = 1')->results();
    check(count($rows) === 1, 'Expected one stored settings row');

    return json_decode($rows[0]->SettingsJson, true, 512, JSON_THROW_ON_ERROR);
}

function paletteConfigure(array $post = [], $userId = 1)
{
    [$body, $errors] = paletteRequest('configure', (string) $userId, json_encode($post));
    check($errors === '', "Configure emitted errors: $errors");

    return $body;
}

function paletteForm()
{
    $html = paletteConfigure();
    check(preg_match('/name="cmdpalette_revision" value="([^"]+)"/', $html, $matches), 'Configure has a revision');

    return ['csrf' => 'fixture', 'cmdpalette_revision' => $matches[1]];
}

function paletteUpdates()
{
    $row = sql("SELECT updates FROM us_plugins WHERE plugin = 'commandpalette'")->first();

    return array_map('intval', json_decode($row->updates, true, 512, JSON_THROW_ON_ERROR));
}

function reactivatePalette()
{
    $query = "SELECT id, updates FROM us_plugins WHERE plugin = 'commandpalette'";
    $before = sql($query)->results(true);
    check(paletteRequest('deactivate') === ['', ''] && !pluginActive('commandpalette'), 'Deactivate the plugin');
    check(sql($query)->results(true) === $before, 'Deactivation preserves the registration and migration history');
    check(paletteRequest('activate') === ['activated', ''] && pluginActive('commandpalette'), 'Reactivate the plugin');
    check(sql($query)->results(true) === $before, 'Reactivation keeps the same registration and migration history');
}

function checkPaletteChoices($settings, $prefix)
{
    check($settings['access_mode'] === 'permissions' && $settings['permission_ids'] === [7],
        'Keep the legacy permission restriction');
    $keys = $settings['shortcuts'];
    check($keys['ctrl_k'] === false && $keys['ctrl_slash'] === false && $keys['custom_enabled'] === false,
        'Disabled shortcuts stay disabled');
    check($settings['search_prefix'] === $prefix, "Expected saved prefix $prefix");
}

check(pluginActive('commandpalette'), 'Fresh install activates the plugin');
$fresh = paletteStoredSettings();
check($fresh['permission_ids'] === [2] && $fresh['shortcuts']['ctrl_k'] && $fresh['shortcuts']['ctrl_slash'],
    'Fresh install offers the default shortcuts and permission');
check(in_array(2, paletteUpdates(), true), 'Fresh install records the settings migration');

// A 1.0.0 site has already recorded step 1. Its settings take priority over a stale file.
$legacy = $sitePlugin.'/settings.json';
$oldJson = '{"min_permission":7,"shortcut_enabled":false,"search_prefix":"member:"}';
check(CmdPalette_saveSettings(['search_prefix' => 'staff:']), 'Save existing site preferences');
check(file_put_contents($legacy, $oldJson) !== false, 'Stage leftover settings');
sql("UPDATE us_plugins SET updates = '[1]' WHERE plugin = 'commandpalette'");
lifecycle('migrate');
check(paletteStoredSettings()['search_prefix'] === 'staff:' && CmdPalette_getSettings(true)['permission_ids'] === [2],
    'A leftover file cannot override the stored settings during an upgrade');
check(in_array(2, paletteUpdates(), true), 'Existing settings migration completed');

// Refuse a first activation, then repair the file and retry in a new PHP request.
sql('DELETE FROM us_plugins');
sql('DELETE FROM commandpalette_config');
check(file_put_contents($legacy, $oldJson) !== false && chmod($legacy, 0000), 'Make the legacy file unreadable');
try {
    check(!is_readable($legacy), 'The non-root fixture must be unable to read the legacy settings');
    check(paletteRequest('activate') === ['redirect', ''], 'Stop the manager before it reports a failed activation as successful');
    check(parse_ini_file($pluginsIni) === ['other' => '1', 'commandpalette' => '2'], 'Only the failed plugin returns to inactive');
    check(!sql('SELECT id FROM us_plugins')->count() && !sql('SELECT id FROM commandpalette_config')->count(),
        'Failed activation leaves no registration, markers or defaults');
} finally {
    chmod($legacy, 0600);
}
check(file_get_contents($legacy) === $oldJson, 'Failed activation preserves the original preferences');
check(paletteRequest('activate') === ['activated', ''], 'Retry activation after restoring read access');
check(parse_ini_file($pluginsIni)['commandpalette'] === '1' && pluginActive('commandpalette') && paletteUpdates() === [1, 2],
    'Retry activates one registration with both markers');
checkPaletteChoices(paletteStoredSettings(), 'member:');
check(!file_exists($legacy), 'A successful activation retires the imported file');
echo "PASS Failed first activation and recovery in separate PHP requests\n";

// A legacy file is the only source on this site. A denied insert must remain retryable.
sql('DELETE FROM commandpalette_config');
sql("UPDATE us_plugins SET updates = '[1]' WHERE plugin = 'commandpalette'");
check(file_put_contents($legacy, $oldJson) !== false, 'Restore legacy preferences');
sql("CREATE TRIGGER reject_settings BEFORE INSERT ON commandpalette_config FOR EACH ROW
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refused settings'");
lifecycle('migrate');
check(sql('SELECT id FROM commandpalette_config')->count() === 0, 'Failed migration leaves no default row');
check(is_file($legacy) && file_get_contents($legacy) === $oldJson, 'Failed migration preserves the original file');
check(paletteUpdates() === [1], 'Step 2 is still pending after an insert failure');
sql('DROP TRIGGER reject_settings');
sql("CREATE TRIGGER reject_marker BEFORE UPDATE ON us_plugins FOR EACH ROW
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refused marker'");
lifecycle('migrate');
check(paletteUpdates() === [1] && is_file($legacy) && file_get_contents($legacy) === $oldJson,
    'A failed migration marker keeps the original file and the pending update');
checkPaletteChoices(paletteStoredSettings(), 'member:');
sql('DROP TRIGGER reject_marker');
$notices = [];
lifecycle('migrate');
check(!$notices && in_array(2, paletteUpdates(), true), 'Retry completes without migration errors');
check(!file_exists($legacy), 'The verified legacy file is retired after the marker is recorded');
checkPaletteChoices(paletteStoredSettings(), 'member:');
checkPaletteChoices(CmdPalette_getSettings(), 'member:');
check(CmdPalette_saveSettings(['search_prefix' => 'agent:']), 'Update just the prefix after import');
checkPaletteChoices(paletteStoredSettings(), 'agent:');

// A later request has no proof that an existing file belongs to the committed import.
sql('DELETE FROM commandpalette_config');
sql("UPDATE us_plugins SET updates = '[1]' WHERE plugin = 'commandpalette'");
check(file_put_contents($legacy, $oldJson) !== false, 'Restore settings for a cross-request retry');
sql("CREATE TRIGGER reject_marker BEFORE UPDATE ON us_plugins FOR EACH ROW
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture refused marker'");
[$body, $errors] = paletteRequest('migrate');
check($errors === '' && count(json_decode($body, true, 512, JSON_THROW_ON_ERROR)) === 1 && paletteUpdates() === [1],
    'The failed marker is reported and stays pending');
checkPaletteChoices(paletteStoredSettings(), 'member:');
check(file_get_contents($legacy) === $oldJson, 'Marker failure leaves the source intact');
sql('DROP TRIGGER reject_marker');
checkPaletteChoices(CmdPalette_getSettings(true), 'member:');
check(CmdPalette_saveSettings(['search_prefix' => 'team:']), 'Change preferences before the next update');
$saved = paletteStoredSettings();
check(paletteRequest('migrate') === ['[]', ''] && paletteUpdates() === [1, 2], 'A fresh request completes the pending update');
check(paletteStoredSettings() === $saved && file_get_contents($legacy) === $oldJson,
    'A later request preserves newer preferences and leaves the unverified file alone');
echo "PASS Separate-request marker retry preserves newer settings and the legacy file\n";

// A read-only plugin directory can allow an import but forbid deleting the file.
sql('DELETE FROM commandpalette_config');
sql("UPDATE us_plugins SET updates = '[1]' WHERE plugin = 'commandpalette'");
check(file_put_contents($legacy, $oldJson) !== false, 'Stage settings in a read-only plugin directory');
$notices = [];
check(chmod($sitePlugin, 0555), 'Set read-only fixture permissions');
try {
    clearstatcache();
    check(!is_writable($sitePlugin), 'Run this fixture as a non-root user on a filesystem with directory permissions');
    lifecycle('migrate');
    check(is_file($legacy) && file_get_contents($legacy) === $oldJson && count($notices) === 1,
        'Report the failed cleanup and retain the imported file');
    check(in_array(2, paletteUpdates(), true), 'Failed file cleanup does not undo a verified import');
    checkPaletteChoices(CmdPalette_getSettings(), 'member:');
} finally {
    chmod($sitePlugin, 0700);
}
echo "PASS Settings import and cleanup warning in a read-only plugin directory\n";
foreach (['find:', 'person:'] as $prefix) {
    check(CmdPalette_saveSettings([
        'search_prefix' => $prefix,
        'shortcuts' => ['ctrl_k' => false, 'ctrl_slash' => false, 'custom_enabled' => false],
    ]), "Save preferences for $prefix");
    lifecycle('migrate');
    checkPaletteChoices(CmdPalette_getSettings(true), $prefix);
    checkPaletteChoices(paletteStoredSettings(), $prefix);
}
check(count(array_keys(paletteUpdates(), 2, true)) === 1, 'Repeated updates record step 2 once');

// A real parser request in a new PHP process must see the migrated permission and return plain labels.
sql('CREATE TABLE user_permission_matches (user_id INT, permission_id INT)');
sql('INSERT INTO user_permission_matches VALUES (77, 7), (88, 8)');
sql('CREATE TABLE users (id INT PRIMARY KEY, username VARCHAR(100), email VARCHAR(190))');
foreach ([7 => 'Target', 11 => 'Agent7', 12 => "O'Kay", 13 => 'O&#039;Key', 14 => 'R&D Lab', 15 => 'R&amp;D Team'] as $id => $username) {
    sql('INSERT INTO users (id, username, email) VALUES (?, ?, ?)', [$id, $username, "u$id@example.invalid"]);
}
check(array_column(paletteSearch('7'), 'id') === [7], 'One digit selects only the exact ID');
check(paletteSearch('A') === [], 'One nonnumeric character does not start a text search');
foreach (["O'K" => [12 => "O'Kay", 13 => "O'Key"], 'R&D' => [14 => 'R&D Lab', 15 => 'R&D Team']] as $query => $expected) {
    $matches = array_column(paletteSearch($query), null, 'id');
    check(count($matches) === count($expected), "Search matches raw and once-encoded names for $query");
    foreach ($expected as $id => $name) {
        check(isset($matches[$id]) && strpos($matches[$id]['label'], $name) !== false,
            "Search result $id displays the original punctuation");
    }
}
echo "PASS Command Palette installation, legacy settings, migration retry and user search\n";

paletteSearch('7', 0, 'fixture', 403);
paletteSearch('7', 88, 'fixture', 403);
paletteSearch('7', 77, 'invalid', 403);
check(CmdPalette_saveSettings(['access_mode' => 'master']), 'Limit search to master accounts');
paletteSearch('7', 77, 'fixture', 403);
check(array_column(paletteSearch('7', 1), 'id') === [7], 'Master can search in master-only mode');
check(CmdPalette_saveSettings(['access_mode' => 'logged_in']), 'Allow all signed-in users');
check(array_column(paletteSearch('7', 88), 'id') === [7], 'Signed-in users can search in logged-in mode');
check(CmdPalette_saveSettings(['enabled' => false]), 'Disable the palette');
check(!CmdPalette_shouldRender(), 'Disabled palette stays hidden');
paletteSearch('7', 88, 'fixture', 403);
paletteSearch('7', 1, 'fixture', 403);
sql("UPDATE commandpalette_config SET SettingsJson = '[]'");
check(!CmdPalette_getSettings(true)['enabled'], 'A malformed settings row cannot enable defaults');
paletteSearch('7', 1, 'fixture', 403);
sql('DELETE FROM commandpalette_config');
check(unlink($legacy), 'Simulate missing storage with no remaining file');
check(!CmdPalette_getSettings(true)['enabled'], 'Missing settings cannot enable defaults');
paletteSearch('7', 1, 'fixture', 403);
echo "PASS UserSpice permissions, sign-in, token, disabled and invalid settings checks\n";

// Configure, migration and the parser each run in a separate PHP process.
sql('CREATE TABLE permissions (id INT PRIMARY KEY, name VARCHAR(100))');
sql("INSERT INTO permissions VALUES (2, 'Admin'), (7, 'Team')");
$repair = paletteForm() + ['cmdpalette_repair' => '1', 'enabled' => '1', 'access_mode' => 'logged_in'];
check(str_contains(paletteConfigure($repair, 77), 'Access denied.'), 'Only a master may repair settings');
check(str_contains(paletteConfigure(['csrf' => 'invalid'] + $repair), 'Invalid security token.'), 'Repair requires CSRF');
check(!sql('SELECT id FROM commandpalette_config')->count(), 'Rejected repairs leave storage empty');
check(file_put_contents($legacy, $oldJson) !== false, 'Stage residual policy');
sql("UPDATE us_plugins SET updates = '[1]' WHERE plugin = 'commandpalette'");
check(str_contains(paletteConfigure($repair), 'migration is pending') && !sql('SELECT id FROM commandpalette_config')->count(),
    'Repair must not preempt a pending import');
check(paletteRequest('migrate') === ['[]', ''] && paletteUpdates() === [1, 2], 'Import the pending policy');
check(str_contains(paletteConfigure($repair), 'Settings changed') && !file_exists($legacy), 'Reject an old repair after import');
$fallback = ['csrf' => 'fixture', 'enabled' => '1', 'access_mode' => 'logged_in', 'search_prefix' => 'old:'];
check(str_contains(paletteConfigure($fallback), 'Settings changed'), 'Reject a pre-upgrade fallback form without a revision');
checkPaletteChoices(paletteStoredSettings(), 'member:');
$edit = paletteForm() + $fallback;
sql('DELETE FROM commandpalette_config');
check(str_contains(paletteConfigure($edit), 'Settings changed') && !sql('SELECT id FROM commandpalette_config')->count(),
    'A save cannot recreate a deleted row');
reactivatePalette();
check(!sql('SELECT id FROM commandpalette_config')->count() && str_contains(paletteConfigure(), 'Restore disabled settings'),
    'Reactivation without a file offers repair instead of enabling defaults');
paletteSearch('7', 1, 'fixture', 403);
check(str_contains(paletteConfigure($repair), 'Settings restored'), 'Repair a completed migration without a file');
$restored = paletteStoredSettings();
check(!$restored['enabled'] && $restored['access_mode'] === 'master', 'Repair ignores enable and audience fields');
paletteSearch('7', 1, 'fixture', 403);
check(str_contains(paletteConfigure(paletteForm() + $fallback), 'Settings saved.'), 'Enable only after reviewing the new form');
check(array_column(paletteSearch('7', 88), 'id') === [7], 'Search available after explicit enable');
echo "PASS Master-only repair, CSRF, pending import, stale forms, disabled search and explicit enable\n";

// Change only the stored bytes after reading the row. The normalized form is identical.
$form = paletteForm();
CmdPalette_getSettings(true);
$changed = CmdPalette_configRow()->SettingsJson.' ';
sql('UPDATE commandpalette_config SET SettingsJson = ?', [$changed]);
check(!CmdPalette_saveSettings(['enabled' => false]), 'Compare the exact snapshot again at write time');
check(str_contains(paletteConfigure($form + $edit), 'Settings changed'), 'Revision includes trailing whitespace');
check(sql('SELECT SettingsJson FROM commandpalette_config')->first()->SettingsJson === $changed, 'Keep the newer bytes');
sql('RENAME TABLE commandpalette_config TO unavailable');
check(str_contains(paletteConfigure(), 'Could not read Command Palette settings'), 'Report a read failure separately');
paletteSearch('7', 1, 'fixture', 403);
sql('RENAME TABLE unavailable TO commandpalette_config');
echo "PASS Atomic comparison, byte-only change and unavailable storage\n";

check(file_put_contents($legacy, $oldJson) !== false, 'Stage a leftover file before reactivation');
reactivatePalette();
check(sql('SELECT SettingsJson FROM commandpalette_config')->first()->SettingsJson === $changed, 'Keep the existing policy byte for byte');
sql('DELETE FROM commandpalette_config');
reactivatePalette();
check(!sql('SELECT id FROM commandpalette_config')->count() && file_get_contents($legacy) === $oldJson,
    'Reactivation cannot import or retire a stale policy after migration 2');
paletteSearch('7', 77, 'fixture', 403);
check(str_contains(paletteConfigure($repair), 'Settings restored'), 'Recover a completed migration from a leftover file');
checkPaletteChoices(paletteStoredSettings(), 'member:');
check(!paletteStoredSettings()['enabled'] && file_get_contents($legacy) === $oldJson && paletteUpdates() === [1, 2],
    'Keep restored preferences disabled, the file intact and both migration markers');
paletteSearch('7', 1, 'fixture', 403);
echo "PASS Disabled recovery preserves legacy choices and source bytes\n";

check(paletteRequest('deactivate') === ['', ''] && paletteRequest('delete') === ['', ''], 'Delete the inactive plugin');
check(!sql("SELECT id FROM us_plugins WHERE plugin = 'commandpalette'")->count()
    && !sql("SHOW TABLES LIKE 'commandpalette_config'")->count() && !file_exists($legacy),
    'Delete removes the registration, settings table and leftover file');
echo "PASS Reactivation preserves migration history and requires disabled repair after row loss. Delete removes plugin data\n";
