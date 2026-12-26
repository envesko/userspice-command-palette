# Command Palette for UserSpice

**By [Envesko](https://envesko.com).** Keyboard-driven command palette for UserSpice 6.x. Press **Ctrl+K** (or **Ctrl+/**) to open a
search overlay for quick navigation. Portable plugin with a developer API for registering site-specific
commands.

UserSpice can be downloaded from [userspice.com](https://userspice.com/) or
[GitHub](https://github.com/mudmin/UserSpice5).

## Install

### Spice Shaker (recommended)

1. Open **Plugins** in the UserSpice admin panel
2. Search for **Command Palette**
3. Download and install
4. Activate the plugin
5. Open **Configure** to adjust shortcuts and permissions

### Manual

1. Download the release ZIP from GitHub (the zip top folder must be `commandpalette/`)
2. Copy it to `usersc/plugins/commandpalette/`
3. In the plugin manager, click **Install**, then **Activate**
4. Open **Configure**

If the first activation fails to read the legacy file or save settings, the
plugin stays **Inactive**. Keep the file, correct the file permissions or
database problem, then click **Activate** again.

## Configure

The configure page lets you:

- Enable or disable the palette
- Set who can open the palette: master only, specific permission(s), or any logged-in user
- Choose keyboard shortcuts (Ctrl+K, Ctrl+/, or a custom key)
- Set the user-search prefix (default `user:`)

Default access is **permission #2** (the default admin permission on a fresh UserSpice install). Permission IDs are explicit assignments, not ranked levels.

The plugin stores site preferences as JSON in `commandpalette_config.SettingsJson`.
The same access rules apply to the palette and its built-in user search. Anyone
granted access can search usernames, IDs and email addresses. Review the audience
before choosing **Any logged-in user**.

Configure checks the exact stored preferences on save. If someone else saves,
an upgrade imports settings, or the row disappears, review the current settings
and reapply your changes. Reload forms opened before the upgrade.

### Recover missing settings

If migration 2 finished but the settings row is missing, the palette and its
built-in search stay off, even after deactivation and reactivation. **Delete**
removes the settings and migration history. To recover settings, sign in with
a master account and open **Configure**.

1. Back up any remaining `settings.json`. It may be older than the lost settings.
2. Click **Restore disabled settings**. This copies preferences from the file
   and leaves it intact. Without a file, access starts at master only.
3. Check access, permissions, shortcuts and the search prefix. Only check
   **Enable the command palette** and save when the audience is correct.

If the database cannot be read, fix it before retrying. If a legacy file
cannot be read or imported, keep the original and correct it before trying
again. A pending migration needs an update retry as described below.

## Upgrading to 1.1.0 beta

1. Back up the `commandpalette_config` table and any legacy `settings.json`. Keep
   the file in the plugin directory during the UserSpice update.
2. Update the active plugin through the plugin manager. Migration 2 keeps the
   database row if it exists. Otherwise it imports legacy permissions, shortcuts
   and the search prefix, then verifies the saved row before recording the update.
3. Check that `us_plugins.updates` for `commandpalette` contains both `1` and `2`.
   Open **Configure** and verify access, shortcuts and the search prefix. Save
   and reload the page to confirm any changes.

If verification fails, keep the original file, correct the database or file
problem and retry the update. A leftover file cannot overwrite a saved row.
The plugin removes `settings.json` only when it imports that exact file and
verifies both migration steps in the same request. If recording the update
fails after import, a later retry keeps the database preferences and leaves
the file in place. After verifying both steps and the saved preferences,
move any remaining file to a backup location outside the web root.

If the files changed but migration 2 is missing, check that PHP has reloaded
the updated scripts before retrying. Missing or unreadable preferences keep
the palette and built-in search off.

If you switch off all shortcuts, use **Configure** to turn one back on.

### Regression checks

Run `php .github/tests/palette.php` as a non-root user with PDO MySQL, mbstring
and `proc_open`. The temporary directory must support read-only permissions so the
fixture can check cleanup after an import.
Set `US_TEST_SOURCE` to the UserSpice root and `US_TEST_PORT` to a nonstandard
loopback port. Use `US_TEST_USER` and `US_TEST_PASSWORD` for a disposable test
account that can create, use and drop `us_plugin_test_*` schemas and triggers.
The test creates a temporary site and uses synthetic records.

For keyboard, focus and layout checks, run these commands from the repository
root with Docker and Python 3. The build downloads Debian and Chromium. Each
headless test runs offline with a read-only synthetic page.

```sh
docker build -t commandpalette-tests:chromium - < .github/tests/browser.Dockerfile
python3 .github/tests/browser.py
```

To use a different local tag, build with that tag and set
`CMDPALETTE_BROWSER_IMAGE` to it when running the script.

## Developer API

Register commands before the page footer renders (for example in `usersc/includes/` or a page
controller):

```php
CmdPalette_register([
    'id'       => 'my-reports',
    'label'    => 'Open reports',
    'href'     => $us_url_root . 'reports/',
    'group'    => 'Navigation',
    'keywords' => ['analytics', 'stats'],
    'icon'     => 'fa-bar-chart',
]);
```

**Drill-in context** (optional commands for the current record):

```php
CmdPalette_setContext(['user' => [
    'id'       => (int) $row->id,
    'username' => $row->username,
]]);

CmdPalette_register([
    'id'    => 'ctx-billing-' . $row->id,
    'label' => 'Billing for ' . $row->username,
    'href'  => $us_url_root . 'billing/user/' . $row->id . '/',
    'group' => 'Current user',
    'icon'  => 'fa-credit-card',
]);
```

Duplicate `id` values are ignored (first registration wins).

### Site extension hooks

Sites can register their own commands and boot config via hooks in `usersc/includes/` (loaded before
the footer) without editing the plugin:

```php
function commandpalette_site_config() {
    global $us_url_root;

    return [
        'accountManagerRoot' => $us_url_root . 'users/admin.php?view=user&id=',
    ];
}

function commandpalette_site_bootstrap() {
    CmdPalette_register([
        'id'    => 'go-user-search',
        'label' => 'Go to user… (user:username)',
        'href'  => '#user-search',
        'group' => 'Navigation',
        'icon'  => 'fa-search',
    ]);
}
```

### User search

When no site hook overrides it, the plugin wires a built-in parser at
`usersc/plugins/commandpalette/assets/parsers/user_search.php` (web-accessible under the plugin folder).
Type `user:alice` in the palette to search by username, email, or numeric id. Set
`accountManagerRoot` in `commandpalette_site_config()` so result links land on your user profile URL.
Override `searchUrl` only for custom queries or response shaping.

Enter one digit for an exact ID or at least two characters for a username or
email. The bundled parser returns `id`, `username` and `label` for each match
in `results`. A custom parser can also return `href` to override the result link.

## Custom themes (important)

The palette loads from the plugin `footer.php` hook. UserSpice core includes active plugin footers
via `users/includes/html_footer.php`.

**If your theme bypasses `html_footer.php`**, you must include active plugin footers yourself before
`</body>`:

```php
function myIncludePluginFooters() {
    global $abs_us_root, $us_url_root, $usplugins;

    static $done = false;
    if ($done || !is_array($usplugins ?? null)) {
        return;
    }

    foreach ($usplugins as $k => $v) {
        if ($v == 1) {
            $footer = $abs_us_root . $us_url_root . 'usersc/plugins/' . $k . '/footer.php';
            if (file_exists($footer)) {
                include $footer;
            }
        }
    }

    $done = true;
}
```

Without this, the palette will not appear on custom themes even when the plugin is active.

## Questions or issues

Open an issue on GitHub. Pull requests welcome; run PHP CS Fixer with the included config before
submitting.

---

© 2026 **[Envesko](https://envesko.com)** — MIT License (see `LICENSE`).

## v1.1.0 beta

December 26, 2026. Tested with UserSpice 6.2.1.

- Keeps saved preferences during upgrades and honors disabled shortcuts.
- Finds single-digit user IDs and names containing punctuation. Enter no
  longer opens a previous result while a new search is pending.
- Restores focus after closing, exposes the selected option to assistive
  technology and hides shortcut hints on compact screens.
- Disabling the palette also disables its built-in search.

## v1.0.0

Initial release:

- Ctrl+K / Ctrl+/ command palette with configurable shortcuts
- Access control: master account, specific permissions, or any logged-in user
- Configure page with permission checkboxes and developer quick-reference
- Bundled user search (`user:` prefix) at `assets/parsers/user_search.php`
- Site hooks: `commandpalette_site_config`, `commandpalette_site_bootstrap`
- Full UserSpice admin System commands (User Manager, Logs, Plugins, and more)
- DB-backed settings (`commandpalette_config`)
- Spice Shaker branding (`logo.png`, `banner.png`)
