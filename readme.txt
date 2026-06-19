=== Simple Reset ===
Contributors: stephanfromloftnine
Tags: reset, database, clean, development, staging
Requires at least: 5.0
Tested up to: 7.0
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight one-click nuclear reset. Wipes content, uploads, plugins and themes — keeps your admin accounts.

== Description ==

Simple Reset is a simple, lightweight tool that resets your WordPress installation to a clean state with a single click. No bloat, no settings pages, no subscription — just a button.

**What gets wiped:**

* All posts, pages, custom post types and revisions
* All comments
* All categories, tags and custom taxonomies
* All media and uploaded files
* All non-administrator user accounts
* All plugins (except Simple Reset and All-in-One WP Migration)
* All themes (one default theme is kept)
* All plugin and theme database tables
* Transients, cron jobs and stale options

**What stays:**

* Administrator accounts and login credentials
* Core WordPress options (site URL, admin email, timezone)
* wp-config.php
* All-in-One WP Migration plugin and its backups
* One default theme (Hello Elementor if installed, otherwise latest Twenty* theme)
* WordPress core files

After the reset you log back in with your existing admin credentials and land on a clean dashboard. No reinstallation required.

**Built for developers and agencies** who spin up and tear down WordPress sites regularly. Install it once, nuke as many times as you need.

= Security =

Simple Reset includes three layers of protection against accidental or unauthorized use:

* **Capability check** — only users with `manage_options` (administrators) can see or use the plugin
* **Nonce verification** — prevents cross-site request forgery
* **Typed confirmation** — you must type RESET and confirm a browser dialog before detonation

= Use Cases =

* Resetting a development or staging site between projects
* Clearing a demo site back to a blank slate
* Starting fresh after testing plugins or themes
* Quickly cleaning up a site before restoring from a migration backup

== Installation ==

1. Upload the `simple-reset` folder to `/wp-content/plugins/`
2. Activate the plugin through the Plugins menu
3. Go to **Simple Reset** in the admin sidebar (at the bottom)
4. Type `RESET` and click Detonate

Or install directly from the WordPress plugin directory: search for **Simple Reset** and click Install.

== Frequently Asked Questions ==

= Will this delete my admin account? =

No. All administrator accounts are preserved with their passwords, emails and roles intact. Only non-administrator users (editors, authors, subscribers, etc.) are removed.

= Can I undo a reset? =

No. The reset is permanent and irreversible. Always back up your site first. Simple Reset preserves All-in-One WP Migration and its backups specifically so you can restore from a backup after a reset if needed.

= Will this break my WordPress installation? =

No. Simple Reset keeps the core WordPress tables needed to run (`wp_options`, `wp_users`, `wp_usermeta`) and only empties or drops content and plugin tables. WordPress continues to function normally after the reset — you just log in and start fresh.

= Does it work on managed hosting? =

Yes. Simple Reset does not depend on `install.php` or any reinstallation step. It works on any host including managed WordPress hosts like Hostpoint, SiteGround, WP Engine, Kinsta, etc.

= Why are All-in-One WP Migration and Hello Elementor preserved? =

Simple Reset is built by LOFTNINE GmbH for a workflow where sites are frequently reset and restored from migration backups. These defaults reflect that workflow. Future versions may make the preserved plugins and themes configurable.

= Is it safe to leave Simple Reset installed on a production site? =

Simple Reset is designed for development and staging environments. While the security measures (capability check, nonce, typed confirmation) prevent accidental use, we recommend deactivating it on live production sites as a precaution.

== Screenshots ==

1. The Simple Reset admin page with the confirmation form and danger zone
2. The success screen after a completed reset with a login link

== Changelog ==

= 1.0.0 =
* Initial release
* Wipes all content tables (posts, comments, terms, meta)
* Drops custom plugin and theme database tables
* Removes non-administrator user accounts
* Clears uploads directory
* Removes all plugins except Simple Reset and All-in-One WP Migration
* Removes all themes except Hello Elementor or latest Twenty* default
* Cleans options table (transients, cron, widget settings)
* Resets .htaccess to WordPress default
* Preserves administrator accounts with full credentials
* Preserves All-in-One WP Migration backups
* Redirects to login page after successful reset
* Three-layer security: capability check, nonce, typed confirmation

== Upgrade Notice ==

= 1.0.0 =
Initial release.
