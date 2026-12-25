# ModMenu — Kanboard Plugin Manager

A standalone plugin manager for Kanboard. Install from directory sources, upload
a zip, enable or disable installed plugins, detect and apply updates, and
uninstall — all from one admin settings page, with no server restart required.

> **Note:** Screenshots will be added after the companion directory and Hello Harmozi
> demo plugin are published.

---

## What it does

ModMenu adds a **Settings → ModMenu** page with four tabs:

| Tab | Purpose |
|---|---|
| **Installed** | Lists every plugin currently in `plugins/` (active) or `data/modmenu_disabled/` (disabled), with enable, disable, and remove actions. Tick plugins with updates and choose **Update selected**, or **Update all (N)**. |
| **Browse** | Fetches plugin listings from the configured directory sources: a **Latest** carousel of recent releases, install/update buttons and screenshot thumbnails for each entry, **Install or update selected** for ticked entries, and **Update all (N)** when installed plugins have updates. A toolbar filters and sorts the list. |
| **Upload** | WordPress-style zip upload — drop a `.zip` archive to install a plugin directly. |
| **Sources** | Manage the directory source URLs that Browse fetches from, including [private sources](#private-sources). Ships with one bundled default source. |

---

## Requirements

- Kanboard >= 1.2.47
- PHP >= 8.4 with the `zip` extension enabled
- The `plugins/` directory must be writable by the web-server process

If either the `zip` extension or write permission is missing, ModMenu shows an
explanatory banner on the Installed tab and disables all mutation actions.

---

## Installation

1. Download or clone this repository into your Kanboard `plugins/` directory:

   ```
   plugins/
   └── ModMenu/
       ├── Plugin.php
       ├── plugin.json
       └── ...
   ```

   The directory name **must** be `ModMenu` (case-sensitive).

2. In Kanboard, go to **Settings → ModMenu** to confirm the plugin loaded.
   No database migration is needed.

---

## Enable / Disable mechanism

ModMenu toggles plugins by **moving their folder** between two locations on disk
— no database entry, no restart:

| State | Folder location |
|---|---|
| Active | `plugins/<PluginName>/` |
| Disabled | `data/modmenu_disabled/<PluginName>/` |

Enabling a disabled plugin moves it back into `plugins/`. Because the folder is
moved (not copied or deleted), all plugin data and configuration are fully
preserved during a disable/enable cycle.

### Bind-mount caveat

When Kanboard runs in Docker with a plugin folder bind-mounted from the host
(the typical dev-suite setup), the container cannot move or delete that folder
— the OS refuses to rename or rmdir a mount point. As a result:

- **Bind-mounted plugins** (e.g. the four dev-suite plugins) **cannot be
  disabled, enabled from the disabled state, or uninstalled** via ModMenu.
  ModMenu will show an error flash when you try.
- **Zip-installed plugins** live inside the named Docker volume (`/var/www/app/plugins`
  is writable), so install, enable, disable, and uninstall all work normally for
  those.

ModMenu surfaces the appropriate error message when a folder-move fails so the
cause is clear.

---

## Update all

When the directory has newer versions of active plugins, Browse shows **Update all (N)**
with the list of `from → to` versions. It updates each one through the same verified swap
as a single update and keeps going past a failure; the result lists what was updated and
what failed. ModMenu itself, if outdated, is updated last.

## Update selected, Install or update selected

Tick the plugins you want and the bar at the bottom of the list runs them in one go:
**Update selected** on Installed, **Install or update selected** on Browse. Each name is
checked again on the server against a fresh copy of the directory:

- An update runs exactly as **Update all** does.
- An install goes ahead only when its requirements are already met or are ticked too
  (they install first). A requirement you did not tick, or a conflict with an active plugin,
  skips that plugin with the reason; install it on its own to review its plan.
- ModMenu itself, if ticked, is updated last.

The result lists what was installed, updated, skipped and failed. Without JavaScript the
bar is a plain form under the list.

## MCP tools

With [McpServer](https://github.com/carmelosantana/kanboard-mcp-server) 0.7.0 or newer, agents can
look up plugins and ask for changes. The tools appear on `/mcp/admin` only, for an app
administrator's token with write access.

| Tool | Actions | What it does |
|---|---|---|
| `modmenu_plugins` | `installed`, `directory`, `preview`, `requests` | Lists what is installed, searches the directory, shows what an install or update would do, and reports on requests |
| `modmenu_request` | `create`, `withdraw` | Files a request for up to 20 listed plugins, or takes your own pending request back |

A request installs nothing. It returns an `approve_url`, and Installed shows a notice. An
administrator opens the request, checks the plugins, versions, sources and warnings, and chooses
**Approve and run** or **Decline**. Approval fetches the directory again and runs the same steps as
**Install or update selected**. If anything in the plan changed, the page asks for another review first.

- Requests expire after 24 hours. At most 10 can wait at once, and the newest 20 finished ones are kept.
- Only listed plugins with a checksum can be requested. There is no tool for uploads, URLs, sources,
  or for enabling, disabling or removing plugins.
- An install needs its requirements installed or in the same request. A conflict has to be resolved
  in ModMenu first.
- If another plugin needs a newer ModMenu, request ModMenu on its own first.
- When a request replaces McpServer or ModMenu, agents must list tools again afterwards.
- A run that never reports back shows as `unknown` after 15 minutes, with the versions now on disk.
- Each call that reads the directory fetches every source once, up to 15 seconds each. With four or
  more slow sources a client may time out.

Approval protects against mistakes and misled agents. It does not protect against a stolen
administrator token, which can do far more than this through McpServer's other tools.

## Add-ons for apps outside Kanboard

`getMyAddons` is a read-only JSON-RPC call. It takes no parameters, answers any personal API token, and lists what the installed plugins offer to an app such as Beige Code:

```json
[{"id": "artifacts", "api": 1, "scope": "project"}]
```

It never lists the installed plugins. The shared application token is refused, because it belongs to no account.

A plugin announces an add-on in its `initialize()`. Return an empty list when the signed-in account may not use it.

```php
$this->hook->on('beige:addons', static fn (): array => [
    ['id' => 'artifacts', 'api' => 1, 'scope' => 'project'],
]);
```

`id` is lowercase letters, digits and dashes. `api` is a whole number that goes up when an older app could no longer use the data. `scope` is `project` or `account`. Anything else is left out.

## Browsing the directory

Browse opens with **Latest**: a carousel of up to six of the most recently updated
plugins that have a screenshot at least 960 px wide (each plugin's largest screenshot is
used, never upscaled). It moves on every six seconds and stops while you point at or
focus it, with **Pause** to stop it; with reduced motion turned on it does not move by itself.

Below it, a toolbar narrows and re-orders the list without reloading the page. Installed
has the same toolbar without categories:

- **Search** — every word you type must appear in the plugin's title, name, description,
  author or category (case-insensitive).
- **Category** (Browse) — chips with counts; tick several to see any of them. Entries
  without a `category` are filed under **Other**.
- **Status** — Installed, Not installed or Update available on Browse; Update available or
  Up to date on Installed.
- **State** — Enabled, Disabled or Conflict.
- **Source** — shown only when plugins come from two or more sources.
- **Sort** — Last updated, Newly added, Name, Author or Category on Browse; Name, Last
  updated or Status on Installed. The arrow beside it reverses the order. Entries without
  the date or author sort last either way; ties sort by title, then name.

A "Showing N of M" line follows the filter, with **Select all shown** and **Clear filters**,
and "No plugins match." when nothing does. The toolbar needs JavaScript; without it Browse
shows non-deprecated entries newest update first and no controls.

The Installed page itself never waits on the network: after it loads, the browser asks
ModMenu for the directory's update versions, dates and sources and marks the rows.

### Requirement states

Each `requires` entry shows its state on the Browse and Installed tabs:

| State | Callout |
|---|---|
| Installed, active, new enough | Green check — **Requirement met:** `Dep 1.2.0 (≥ 1.0.0)` |
| Installed but older than `min_version` | Amber warning — **Update needed:** `Dep — 0.9.0 installed, needs ≥ 1.0.0` (Installed offers **Update via Browse**) |
| Not installed | Red — **Requires:** / **Missing requirement:** (Installed offers **Install**) |
| Installed but disabled | Red — **Requirement disabled:** (Installed offers **Enable**) |

## Renamed and deprecated plugins

A successor declares the folder names it replaces in its `plugin.json` (for example,
`"replaces": ["ShadcnTheme"]` in Harbor). The old plugin declares its successor in
its own `plugin.json` (for example,
`"deprecated": {"superseded_by": "Harbor", "since": "1.3.0", "reason": "Renamed to Harbor"}`
in ShadcnTheme). Directory entries carry the same fields as the corresponding manifests.

ModMenu treats the old plugin and its successor as conflicting. An active successor
can satisfy a `requires` or `recommends` entry for the old name. The old entry's
`min_version` applies only to the old plugin.

On **Installed**, a deprecated plugin shows **Replaced by** and a **Migrate** button.
When you confirm, ModMenu installs the successor if needed, disables the old plugin,
and enables the successor. ModMenu never uninstalls plugins on its own. The old plugin
stays installed but disabled.

Deprecated plugins are hidden from **Browse** by default. Enter the exact plugin
folder name in search to show its card and install it.

## Recovering interrupted changes

A journal is ModMenu's record of an in-progress change. ModMenu uses it to
finish or undo the change after a crash. Open **Installed** or **Browse**, or
make another ModMenu change to trigger recovery.

The journal ID in a notice identifies `.modmenu-state/journal/<id>.php` in
the plugins folder. Plugin locks live in
`plugins/.modmenu-state/locks/` and the recovery lock is
`plugins/.modmenu-state/recover.lock`. ModMenu signs journals with
`plugins/.modmenu-journal-key.php`. Keep the state folder and signing key when
replacing or upgrading the plugins volume. If the state folder is lost, so are
the pending journals.

`DATA_DIR` is Kanboard's data folder (usually `data/`). When ModMenu sets
aside a damaged journal, it renames the file so recovery skips it and an
administrator can inspect it. A set-aside 1.10 journal is
`data/modmenu/journal/<id>.invalid`. A set-aside 1.11 journal is
`plugins/.modmenu-state/journal/<id>.invalid.php`.

| What ModMenu reports | What to do |
| --- | --- |
| An interrupted change was rolled back or finished | Recovery is complete for that change. Installed and Browse reload if this request's recovery changed the active plugins. |
| ModMenu changed plugins again while repairing. Reload this page. | After three automatic redirects, reload the page yourself. |
| ModMenu is still repairing an interrupted change | Another request holds a recovery or plugin lock. Wait a moment and try again. |
| ModMenu couldn't finish rolling back an interrupted change | Plugin changes are blocked. The notice names the affected plugins, journal ID and error. Move the obstruction or put back the missing copy as directed, then open **Installed** to retry. |
| Journals touch the same plugins | ModMenu leaves both changes pending and lists the journal IDs and file paths. Check the affected plugins, then move one of the listed files out of the plugins folder (keep a copy). Open **Installed** to retry the other journal. |
| An interrupted change finished, but ModMenu couldn't remove an old copy | ModMenu displays a warning with failure styling and retries cleanup on each visit. Other plugins can still be changed. If the notice asks you to delete a previous copy, verify that the active copy is correct, then delete the named copy and reload. |
| The migration finished, but ModMenu couldn't remove an old copy | The migration is complete. ModMenu displays the result as a warning with failure styling that gives the journal ID. ModMenu retries cleanup on each visit. Other plugins can still be changed. |
| A damaged ModMenu journal was set aside | Use the ID to find the renamed file for inspection. |
| ModMenu couldn't set aside a damaged journal | Plugin changes are blocked. Move the file named in the notice out of the plugins or data folder, as directed, then reload. |
| ModMenu couldn't use a path in the plugins or data folder | This can include the folder that holds the plugin locks. Check that the web server user owns the named path and that its permissions are private, then reload. |
| ModMenu couldn't import an interrupted 1.10 change | Fix the problem identified in the notice. The journal stays in the data folder and ModMenu retries the import on each visit. |
| ModMenu couldn't fully remove a leftover copy | The warning uses failure styling and names the hidden copy that is safe to delete. Follow any accompanying rollback instructions to complete the repair. |
| A migration, install or enable failed and ModMenu couldn't roll it back | Follow the journal notice and open **Installed** to retry the repair. |

ModMenu checks for pending journals after taking a plugin lock. If it says a
plugin has an interrupted change that must be repaired first, open **Installed**
to retry recovery.

### Data folder access and upgrade limits

Keeping journals and plugin locks inside the plugins folder protects recovery
from someone who can write only to `DATA_DIR`, provided Kanboard uses an external
database such as MySQL, MariaDB or PostgreSQL. With the default SQLite database
inside `DATA_DIR`, someone who can write there can grant themselves administrator
access and install plugins through ModMenu.

- Anyone who can write to `data/modmenu_disabled/` can modify disabled copies.
  Rolling back an interrupted Disable or Migrate can reactivate one of those
  copies without a new administrator action.
- When ModMenu deletes a disabled plugin, someone who can write to
  `data/modmenu_disabled/` can race the deletion and redirect it into the
  plugins folder. This has been possible since at least 1.10. Deleting by folder
  handle is planned for 1.12.
- A 1.10 request still running during ModMenu's self-update uses the old locks
  in the data folder. It can overlap a 1.11 request using the new locks.
- On upgrade, ModMenu imports pending 1.10 journals once under 1.10's rules.
  Until a journal is imported, someone who can write to the data folder can
  delete it or restore an earlier signed record of the same open change.

The catalog lock and private state still live in `DATA_DIR`. Write access there
can also disrupt ModMenu by damaging private state, deleting disabled copies or
filling the disk.

If an install fails, ModMenu disables the requirements it installed or enabled and
keeps their files. Requirements it updated keep the newer version. ModMenu also
re-enables any conflicting plugins it disabled for the install.

## Self-update

ModMenu updates itself the same way it updates any other plugin: **Browse → Update**
on the ModMenu entry. Every install and update (from Browse or Upload) is a staged,
verified swap:

1. **Stage.** The archive is extracted into `plugins/.modmenu-staging-<16 hex chars>/<Name>/`.
   The staging folder sits inside `plugins/`, so the later renames stay on one
   filesystem and are atomic. Its name starts with a dot, and Kanboard's plugin
   loader skips dot folders, so a half-written copy is never loaded. The staging
   folder is always removed afterwards.
2. **Verify.** The staged copy must have a `Plugin.php` that declares the namespace
   `Kanboard\Plugin\<Name>`, every `.php` file must parse, and its `plugin.json`
   `php_version` and `kanboard_version` (or the older `compatible_version`, when present) must match this server.
   The syntax check uses the tokenizer extension, or OPcache's compiler when PHP
   lacks tokenizer (as the official Kanboard Docker image does). With neither
   available the check is skipped; a copy that then fails to load is rolled back.
   For ModMenu itself the staged version must also be newer than the installed one.
   Any failure stops here with a message, and the installed copy is untouched.
3. **Rename aside.** The current `plugins/<Name>/` is renamed to
   `plugins/.modmenu-previous-<Name>/`.
4. **Rename in.** The staged copy is renamed to `plugins/<Name>/`. If that rename
   fails, the previous copy is renamed back (if even that fails, the message names
   the `.modmenu-previous-<Name>` folder to rename back by hand). After a swap or a
   rollback, every `.php` file of the copy now in place is invalidated in opcache
   (when PHP allows it), so the next request runs the new code.
5. **Clean up.** For other plugins the previous copy is deleted straight away. For
   ModMenu it is kept until the new version has loaded: on the next page load the new
   ModMenu registers, checks that the `plugin.json` on disk matches the version that
   is running, and deletes `.modmenu-previous-ModMenu`. While that folder exists the
   Installed tab says an update was just installed. An old copy that cannot be
   deleted (for example root-owned files) is moved to `plugins/.modmenu-trash-<16 hex
   chars>/` instead, so it never blocks a later update; delete those folders on the
   host when convenient.
6. **Rollback.** If the new ModMenu throws while loading, the old copy is restored:
   the new one is parked in `plugins/.modmenu-failed-ModMenu/`,
   `.modmenu-previous-ModMenu` is renamed back to `plugins/ModMenu/`, and a critical
   message is logged. The next request loads the old version again. Only the version
   that failed is rolled back, so two requests failing at once do not undo each other.
   If there is nothing to roll back to, or the rollback itself fails (both errors are
   logged), ModMenu throws a `RuntimeException`: Kanboard's loader catches it and the
   board keeps running without ModMenu instead of going down.

**Bind mounts.** A bind-mounted plugin folder cannot be renamed, so step 3 fails:
ModMenu reports that the folder may be a bind mount or read-only, and nothing is
changed. Update bind-mounted plugins on the host.

---

## PLUGIN_INSTALLER

Kanboard has its own built-in plugin installer, switched on by `PLUGIN_INSTALLER` in
`config.php`. It is `false` by default, and many hosted boards leave it off.

ModMenu is a separate installer for administrators. It works with either setting
when the plugins folder is writable and PHP's `zip` extension is loaded. Installed
and Browse show a warning when the built-in installer is enabled. ModMenu's locks
cover only its own changes, so use one installer at a time.

---

## Upgrading from ModMenu < 1.3.0

ModMenu before 1.3.0 refuses to install over itself, so it cannot update itself to
1.3.0. The companion plugin
[ModMenuUpdater](https://github.com/carmelosantana/kanboard-modmenu-updater) does
that one step:

1. In **Settings → ModMenu → Browse**, install **ModMenuUpdater**.
2. Open **Settings → ModMenu Updater** and click **Update ModMenu to &lt;version&gt;**.
3. In **Settings → ModMenu → Installed**, remove **ModMenuUpdater**.

From 1.3.0 on, ModMenu updates itself from Browse and the companion is no longer needed.

---

## Security posture

| Concern | What ModMenu does |
|---|---|
| **Admin-only** | Every controller action calls `isAdmin()` at the top; non-admins receive `AccessForbiddenException`. |
| **CSRF protection** | Every mutation POST is guarded by Kanboard's standard `checkCSRFForm()`. |
| **Zip validation (size)** | Archives larger than 50 MB are rejected before opening. |
| **Zip validation (entry count)** | Archives with more than 5 000 entries are rejected. |
| **Zip validation (structure)** | Archive must contain exactly one top-level directory, and that directory must contain a `Plugin.php`. Any other structure is rejected. |
| **Path-traversal protection** | Every zip entry name is checked: entries starting with `/`, containing `..`, or containing `\` are rejected. |
| **Private-source tokens** | The GitHub token lives only in Vault. ModMenu reads it for each request, sends it only to `raw.githubusercontent.com` and `api.github.com` on the first hop, and never stores, logs or shows it. See [Private sources](#private-sources). |
| **Self-protection** | ModMenu cannot disable or uninstall itself. It updates itself only to a newer version, through the staged swap described under [Self-update](#self-update). |

---

## Directory sources and `plugins.json` format

The **Browse** tab fetches a `plugins.json` file from each configured source URL
and displays the results. The **Sources** tab lets you add or remove source URLs.
ModMenu ships with one default source; you can point it at any `https://` URL that
returns a JSON array of plugin objects.

### Adding a custom source

1. Go to **Settings → ModMenu → Sources**.
2. Enter the full `https://` URL to a `plugins.json` file and click **Add source**.
3. Switch to the **Browse** tab. ModMenu merges results from `https://` sources
   (first source wins for duplicate plugin names). Re-add any saved `http://` sources over HTTPS.

ModMenu stores a source URL in a normal form: lowercase scheme and host, no `:443`.
Two spellings of one URL count as the same source, and a URL with userinfo or a
`#fragment` is refused. Once a [private source](#private-sources) is configured, a plugin
name listed by more than one source is no longer first-wins: it is removed from Browse and
shown as a source error naming the plugin.

### `plugins.json` field reference

Each entry in the JSON array is an object and must have a `name`. Entries offered
for installation or update also need a `download` URL and its `sha256` checksum.
Uploads and **Install from URL** accept archives without a directory checksum.

| Field | Type | Description |
|---|---|---|
| `name` | string | **Required.** Must match the plugin folder name exactly (case-sensitive) and use only letters, digits and `_` (at most 64). ModMenu compares names case-insensitively, so `Foo` and `foo` are the same plugin, but it installs or updates an entry only when the archive's folder is byte-for-byte the entry's `name` and, for an update, the installed folder is too: an entry `FOO` never installs a `Foo` archive or updates an installed `Foo`. An entry with any other name is left out and reported as a source error. |
| `title` | string | Human-readable display name shown in the Browse tab. Falls back to `name` if absent. |
| `category` | string | Browse category (e.g. `"Reporting"`). Any string is shown; a missing or empty one files the entry under `Other`. |
| `added` | string | `YYYY-MM-DD` the entry first appeared in the directory. Drives the **First submitted** sort. Ignored unless it is `YYYY-MM-DD`. |
| `last_updated` | string | `YYYY-MM-DD` the listed `version` was published. Drives the default **Last updated** sort and the card's "Updated" date. Ignored unless it is `YYYY-MM-DD`. |
| `author` | string | Plugin author name. |
| `description` | string | Short description shown under the title. |
| `version` | string | Semantic version string (e.g. `"1.2.0"`). Used for update detection: if this is greater than the installed version, an "Update available" badge appears. |
| `kanboard_version` (or `compatible_version`) | string | Minimum Kanboard version (e.g. `">=1.2.47"`). Checked against the plugin's own `plugin.json` on install and update: an incompatible plugin is refused. |
| `homepage` | string | URL to the plugin's home page or repository. |
| `download` | string | URL to the `.zip` archive. ModMenu downloads this URL when the admin clicks Install or Update. |
| `sha256` | string | **Required for installs and updates.** The 64-digit hexadecimal SHA-256 of the `download` archive. ModMenu checks the archive against this value before installing it from any public or private directory. |
| `screenshots` | array | List of screenshot URLs (or paths relative to the `plugins.json` URL). Displayed as thumbnails in the Browse tab. |
| `requires` | array | Hard dependencies — dep objects `{ "plugin": "Name", "min_version": "1.1.0" }`. ModMenu blocks activation until each is installed, active, and ≥ `min_version`, offering a one-click resolve. Reverse-protected: a required plugin can't be disabled/removed while an active dependent needs it. |
| `recommends` | array | Soft dependencies — same dep-object shape plus an optional `"reason"`. Non-blocking: ModMenu shows a "works better with" hint and a one-click install, but activation proceeds without them. |
| `conflicts` | array | Plugin names that should not run alongside this one (e.g. two themes), like `["ShadcnTheme"]`. Enabling or installing a plugin while a conflicting one is active asks first; ModMenu also flags active pairs on the Installed and Browse tabs. |

### Dependencies

A plugin declares dependencies on other plugins in its own `plugin.json` (authoritative) and, for directory listings, the same fields are mirrored into `plugins.json`:

```json
{
  "name": "DependencyPlugin",
  "requires":   [ { "plugin": "CalendarPlugin", "min_version": "1.1.0" } ],
  "recommends": [ { "plugin": "CalendarPlugin", "min_version": "1.1.0", "reason": "adds calendar badges" } ]
}
```

- **`requires`** blocks enable/install until satisfied (with a one-click resolve that installs/enables the chain), and blocks disable/uninstall of anything an active plugin still needs.
- **`recommends`** only prompts an easy install; it never blocks.
- **`conflicts`** asks before enable/install: "X conflicts with A, B. Disable them and continue?" Confirm disables them and carries on (dependency resolution included); Cancel leaves X inactive. Either side can declare the conflict, and for an install the directory entry's `conflicts` count too. Updates of already-active plugins are not gated; the Installed and Browse tabs flag active pairs.
- All three are optional and backward-compatible — a plugin without them behaves exactly as before.

Replace the `sha256` placeholder in this example with the hash of the exact ZIP
served by the `download` URL.

```json
[
  {
    "name": "BulkProjectDelete",
    "title": "Bulk Project Delete",
    "category": "Administration",
    "author": "Carmelo Santana",
    "description": "Delete multiple projects in one action.",
    "version": "1.0.1",
    "added": "2026-07-03",
    "last_updated": "2026-11-17",
    "compatible_version": ">=1.2.47",
    "homepage": "https://github.com/carmelosantana/BulkProjectDelete",
    "download": "https://github.com/carmelosantana/BulkProjectDelete/archive/refs/heads/main.zip",
    "sha256": "<64-digit SHA-256 of the download ZIP>",
    "screenshots": ["screenshots/list.png"]
  }
]
```

---

## Private sources

A private source is a registry site feed or a private GitHub directory. Its plugins show
up in Browse with a **Private** tag and install, update and resolve dependencies like any
other plugin. ModMenu reads the site or GitHub token from the [Vault](https://github.com/carmelosantana/kanboard-vault)
plugin for each request that needs it. The token is never stored in Kanboard's settings,
and ModMenu never logs it, shows it or puts it in an error message.

With no private source configured, ModMenu works exactly as before.

### Connect a registry site

1. Sign in at the registry's `/registry/account` page. Create a named site, save its one-time token and assign the offers or manual grants you want this server to use. Site limits apply to assigned sites. One feed combines all eligible repositories.
2. Install a compatible Vault with Server sharing enabled. Store the token in a Vault entry and share only that field with the `ModMenu` consumer. Allow enough reads for listing, history and downloads. The client needs no merchant keys or payment plugin.
3. In **Settings → ModMenu → Sources**, add the site's HTTPS URL ending in `/registry/v1/sites/<site>/plugins.json` and the Vault reference. Use the same hostname and path as the registry provides. The feed and ZIP requests must reach that origin directly. Resolve overlapping sources before installing.
4. Browse, install and update as a site administrator. Stable is the default. On the source card, enter a plugin name and choose **Include dev**, **Stable only** or **Release history**. Downloading an older archive leaves the installed copy unchanged.
5. To rotate a site token, replace it in the registry account and update the Vault entry. To retire a site, disconnect it at the registry to invalidate its credential and free its assignments. Removing a local source alone does not revoke the token. Losing eligibility leaves existing installations in place.

### Set up a private GitHub directory

1. **Create the private directory.** Make a private GitHub repository holding a
   `plugins.json` in the [usual format](#pluginsjson-field-reference):
   - Run `sha256sum Plugin-x.y.z.zip` on the release ZIP and copy the 64-character
     hash into the entry's `sha256` field. Update the hash whenever the archive changes.
   - `download` must be a release asset on `github.com` in the same owner as the
     directory repository:
     `https://github.com/<owner>/<repo>/releases/download/<tag>/<asset>.zip`.
2. **Create a token.** On GitHub, make a fine-grained personal access token with
   **Contents: read** only, on the directory repository and the private plugin
   repositories, and nothing else.
3. **Store it in Vault.** Add a Vault entry with a custom field named `token` holding the
   token. Open the entry's sharing dialog and share it with **Server**: consumer `ModMenu`,
   field `token`, and a rate that covers your heaviest operation (see [Vault reads](#vault-reads)).
   Server sharing must be turned on in Vault.
4. **Add the source.** Go to **Settings → ModMenu → Sources**. Under **Private sources**,
   fill in **Private directory URL (raw.githubusercontent.com)** with the raw URL of the
   file, for example
   `https://raw.githubusercontent.com/<owner>/<repo>/main/plugins.json`, and **Vault
   reference to the GitHub token** with `vault://<entry id>/token`. Click **Add private
   source**. ModMenu fetches the directory once before saving it; if that fetch fails,
   nothing is added and the message says why.
5. **Adopt hand-installed plugins.** If a plugin the source lists is already installed (for
   example one you installed from a zip), it appears under the source with an **Adopt**
   button. Adopt binds it to the source so it updates from there; **Dismiss** keeps it
   updating from public sources. Until you choose, ModMenu does not update it.

Each private source row shows its token reference and what Vault says about it: **shared
with Server**, **not shared with Server** or **Vault off**. Adding a source reads the token
for real, so a wrong consumer or field fails the add and nothing is saved. Vault cannot
tell ModMenu in advance whether `ModMenu` is still an allowed consumer, so a sharing change
made later only shows up as an error on the next Browse.

### Adoption is explicit

ModMenu never binds a plugin to a private source by itself. A bound plugin installs and
updates only from its source, and a public entry with the same name is ignored for it. If
the source is removed or cannot be reached, the plugin shows **Private source unavailable**
and is not updated. **Unbind** (under the source's **Bound plugins**) releases it. If the
source still lists it, the plugin goes back to waiting for a choice: **Adopt** it again or
**Dismiss** it to update from public sources. If the source was removed, it updates from
public sources. Removing a private source keeps its bindings, so you can add it back
without adopting again.

A private plugin's `requires` install only from the same private source. A requirement
that would come from anywhere else shows **Install it yourself first**; an
already-installed plugin, public or private, satisfies it.

### When a private source is down

While any private source cannot be reached, ModMenu installs and updates nothing, public
plugins included, and Browse says so. Browse still lists public plugins. ModMenu cannot
check a down directory for a plugin name that collides with a public one, so it waits
rather than guess.

Remove source, Unbind, uninstall and **Reset private state** still work while a source is
down, so a revoked token or a deleted repository never locks you in.

### Vault reads

ModMenu asks Vault for the token once per operation on one source: once per directory
fetch, and once per private plugin download. Vault limits reads per hour and per burst on
the Server share, so set them to cover your heaviest operation.

These actions fetch every private source once, one read each: Browse; install (from Browse,
or by URL once private state exists); update; **Update all**; enable; upload, once private
state exists; **Adopt**; **Dismiss**; the **Migrate** confirmation and the migration
itself; confirming a dependency plan; and answering a conflict prompt. Adding a private
source reads only that source's token once. The Sources page, **Unbind**, removing a
source and **Reset private state** read nothing. Each private plugin download reads once
more, so **Update all** adds one read for each private plugin it updates. For example, with one private source and five private plugins,
a full Update all needs about six reads at once; set the burst at least that high and the
hourly rate with room for Browse page loads. A refused read shows Vault's reason, for example
"ModMenu reached the token's Vault rate limit. Try again later".

### Trust limit

Vault's consumer name is a label, not a password. Any plugin running in the same
Kanboard can ask Vault for the `ModMenu` token, so only install plugins you trust, and keep
the token read-only and scoped to the private directory repository and the private plugin
repositories. If you suspect it leaked, revoke it on GitHub and make a new one.

### What the checksum proves

A directory entry's `sha256` checks that the download matches the archive listed
in the directory. Anyone who can edit the directory can replace both the download
URL and the checksum, so use directories you trust. If you re-upload an asset
under the same tag, update the checksum in the directory.

### Damaged state

ModMenu keeps private sources, bindings and dismissals in
`data/modmenu/private-state.json` (no secrets). If that file is missing or damaged,
ModMenu stops changing plugins, Browse shows public sources only, and the Sources tab
offers **Reset private state**. Reset sets the old file aside, drops every private
source, binding and dismissal, and leaves installed plugins as they are; add your private
sources again afterwards. If the `data/modmenu` folder itself has the wrong owner or
permissions, fix it by hand (owned by the web server user, folder `0700`, files `0600`).

---

## Development

Tests live in `Test/` and run against the Kanboard 1.2.47 core source:

```bash
# From the kanboard-plugins repo root:
./testing/run-plugin-tests.sh ModMenu
```

See [`CHANGELOG.md`](CHANGELOG.md) for what shipped in each release.

---

## License

MIT — see [LICENSE](LICENSE) for full text.

### Connect a ModMenu registry

Use Settings → ModMenu → Sources → Private sources. Enter the full HTTPS site feed ending in
`/registry/v1/sites/<site-id>/plugins.json` and the Vault Server reference to that site's token.
Keep the token separate from GitHub credentials. Review overlapping plugins and explicitly adopt
the desired source. If the registry mirrors the default feed, remove the mirrored source after
checking coverage. Use the plugin name on the source card to switch channels or inspect history.
Replace a rotated token in Vault. To disconnect, remove the source and revoke that site at the
registry. Removing the source preserves bindings until you unbind them.
