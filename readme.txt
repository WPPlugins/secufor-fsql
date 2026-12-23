=== Secufor FSQL ===
Contributors: secufor
Tags: forms, database, mysql, form entries, export
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send Forminator, Formidable Forms, WPForms and Gravity Forms submissions straight to an external MySQL database instead of leaving them in WordPress.

== Description ==

Secufor FSQL intercepts form submissions and writes them to one or more MySQL
databases of your choice, so that personal data collected through your forms
never has to sit in your WordPress installation.

Features:

* Works with Forminator, Formidable Forms, WPForms and Gravity Forms.
* Connect several external databases and route each form plugin to the ones you pick.
* Optionally keep a copy inside the WordPress database.
* Optionally delete the entries the form plugin stored on its own side.
* Export any connected database to CSV from the admin.

Connection credentials are encrypted at rest with AES-256-GCM, using a key
derived from your site's WordPress salts.

== Installation ==

1. Upload the `secufor-fsql` folder to `/wp-content/plugins/`, or install the plugin through the Plugins screen.
2. Activate the plugin through the Plugins screen.
3. Go to **Secufor FSQL > Database connection** and add the MySQL database you want to write to.
4. Open the screen of each form plugin you use and tick the databases that should receive its submissions.

== Frequently Asked Questions ==

= Which databases are supported? =

MySQL and MariaDB. The plugin routes its queries through the WordPress database
layer, which only speaks MySQL.

= What happens to entries already stored by my form plugin? =

Nothing, unless you tick "Delete the entries stored by the form plugin" on that
module's screen. That action is irreversible.

= Do I need a Secufor account? =

No. The plugin is fully functional without one. The account screen is purely
informational: it displays the name and email of a secufor.net account if you
choose to sign in, and no feature depends on it.

= Where are my database passwords stored? =

In the WordPress options table, encrypted with AES-256-GCM. The key is derived
from the salts in your `wp-config.php`, so a database dump alone does not reveal
them. If you regenerate your salts, you will need to re-enter the credentials.

== External services ==

Every feature of this plugin runs locally and is available without an account.
The plugin contacts no external service on its own: the only requests it makes
are the ones you trigger yourself by submitting the optional account form.

If, and only if, you fill in that form, the plugin connects to secufor.net, the
service that hosts Secufor accounts, for two things:

* Logging in: the Secufor username and password you typed are sent to `https://secufor.net/wp-json/jwt-auth/v1/token` in exchange for an access token.
* Reading your profile, using that token, from `https://secufor.net/wp-json/wp/v2/users/me`. The name and email address it returns are displayed on the account screen.

The account is informational only. Logging in unlocks nothing, and logging out
or never logging in disables nothing: the form modules, the database
connections, the exports and every setting behave identically either way.

No form submission and no database credential is ever sent to secufor.net.

Service provided by Secufor: [terms of use](https://secufor.net/cgu/), [data protection](https://secufor.net/privacy/).

== Changelog ==

= 1.0.2 =
* Multi-choice fields are stored as JSON instead of the word "Array".
* The CSV export quotes values the standard way, so a backslash followed by a
  quote no longer shifts the following columns.
* When a form gains a field, the matching column is now added to the external
  tables, instead of every following insert failing.
* Added developer hooks so that extensions can add database types or transform
  entries: `secuforfsql_supported_db_types`, `secuforfsql_db_type_labels`,
  `secuforfsql_pre_test_connection`, `secuforfsql_pre_create_table`,
  `secuforfsql_pre_insert_entry`, `secuforfsql_pre_export_tables`,
  `secuforfsql_table_columns`, `secuforfsql_entry_values` and
  `secuforfsql_db_form_after_fields`. They do nothing on their own.

= 1.0.1 =
* Removed the remote installation check and every option derived from it. The
  module screens and the database-connection screen are now always available,
  independently of any network call.
* Removed the remote deregistration call previously made on uninstall.
* Removed the subscription label from the account screen.
* The plugin no longer contacts any external service unless the user submits
  the optional account form.

= 1.0.0 =
* First public release.
* Forminator, Formidable Forms, WPForms and Gravity Forms modules.
* Multiple external MySQL destinations per module.
* CSV export of a connected database.
* Encrypted storage of database credentials.

== Upgrade Notice ==

= 1.0.2 =
Fixes inserts after a form gains a field, and stores multi-choice fields as JSON.

= 1.0.1 =
All features are unconditionally available; no installation check is performed.
