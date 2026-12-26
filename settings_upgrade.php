<?php

// The updater can load the previous functions.php before unpacking this version.
// Keep the conversion in a new helper so step 2 can run in that same request.
function CmdPalette_upgradeValues(array $decoded)
{
    if (!isset($decoded['access_mode']) && array_key_exists('min_permission', $decoded)) {
        $minimum = filter_var($decoded['min_permission'], FILTER_VALIDATE_INT);
        if ($minimum === false || $minimum < 0) {
            throw new UnexpectedValueException('Invalid legacy permission.');
        }
        $decoded['access_mode'] = $minimum <= 1 ? 'logged_in' : 'permissions';
        $decoded['permission_ids'] = $minimum <= 1 ? [] : [$minimum];
    }
    if (!isset($decoded['shortcuts']) && array_key_exists('shortcut_enabled', $decoded)) {
        $enabled = filter_var($decoded['shortcut_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            throw new UnexpectedValueException('Invalid legacy shortcut setting.');
        }
        $decoded['shortcuts'] = ['ctrl_k' => $enabled, 'ctrl_slash' => $enabled];
    }
    unset($decoded['min_permission'], $decoded['shortcut_enabled']);
    $settings = array_merge(CmdPalette_defaultSettings(), $decoded);
    $shortcuts = array_merge(CmdPalette_defaultShortcuts(), $settings['shortcuts']);
    $settings = CmdPalette_normalizeSettings($settings);
    // The published 1.0.0 normalizer forces Ctrl+K back on if all openers are off.
    if (empty($shortcuts['ctrl_k']) && empty($shortcuts['ctrl_slash']) && empty($shortcuts['custom_enabled'])) {
        $settings['shortcuts']['ctrl_k'] = false;
    }

    return $settings;
}

function CmdPalette_prepareSettings()
{
    global $db;
    try {
        if ($db->inTransaction() || !CmdPalette_ensureConfigTable()) {
            return false;
        }
        $row = $db->query('SELECT SettingsJson FROM commandpalette_config WHERE id = 1')->first();
        if ($db->error()) {
            return false;
        }
        if ($row) {
            // Never overwrite a saved row with an old file, even if cleanup failed.
            return is_object(json_decode((string) $row->SettingsJson));
        }
    } catch (Throwable $e) {
        return false;
    }

    return CmdPalette_insertInitialSettings(false);
}

function CmdPalette_insertInitialSettings(bool $repair)
{
    global $db;
    $started = false;
    try {
        if ($db->inTransaction()) {
            return false;
        }
        $path = __DIR__.'/settings.json';
        $legacy = [];
        if (file_exists($path) || is_link($path)) {
            if (is_link($path) || !is_file($path) || !is_readable($path)) {
                return false;
            }
            $contents = @file_get_contents($path);
            if ($contents === false || !is_object(json_decode($contents))) {
                return false;
            }
            $legacy = json_decode($contents, true);
        }
        $settings = CmdPalette_upgradeValues($legacy);
        if ($repair) {
            // A leftover file may be older than the lost policy. Require a separate
            // review and save even when the file explicitly enabled the palette.
            $settings['enabled'] = false;
            if (!isset($contents)) {
                $settings['access_mode'] = 'master';
            }
        }
        $json = json_encode($settings, JSON_UNESCAPED_SLASHES);
        // A plain primary-key insert protects a repair racing another writer.
        $started = $db->beginTransaction();
        if (!$started || $json === false || !$db->insert('commandpalette_config', ['id' => 1, 'SettingsJson' => $json])) {
            return false;
        }
        $stored = $db->query('SELECT SettingsJson FROM commandpalette_config WHERE id = 1')->first();
        if ($db->error() || !$stored || $stored->SettingsJson !== $json || !$db->commit()) {
            return false;
        }
        // Refresh both the row cache and the normalized settings read before migration.
        CmdPalette_getSettings(true);
        if (!$repair && isset($contents)) {
            $GLOBALS['cmdpalette_imported_json'] = $contents;
        }

        return true;
    } catch (Throwable $e) {
        return false;
    } finally {
        if ($started && $db->inTransaction()) {
            $db->rollBack();
        }
    }
}
