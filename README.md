# shawesome WordPress admin

Shared admin code of the shawesome WordPress plugins: the **shawesome** menu in the network admin and the admin of each site, with a start page. Plugins bundle a copy of this repository, so the menu comes with each of them and appears only once.

The start page shows the plugins with the author `shawesome` as cards, active ones first:

- **Active** – with a link to their settings page
- **Installed** – the inactive ones, with an activate button; in a network, the admin of a site shows only those the user can activate there, so no network-only plugins
- **Recommended** – the other plugins of the author `shawesome` in the WordPress plugin directory, with an install button; only for users who can install plugins and, in a network, only in the network admin; refreshed once a day, and the last result stays if the directory cannot be reached

Tiles at the top count the plugins per state and filter the cards; in a network, the admin of a site has no tiles for recommended plugins and updates, and no tiles at all without inactive plugins to activate. Each card shows the icon from the plugin directory, the state, the version and one main action; plugins listed in the directory also get a link to their details and, once they have them, their rating (linked to the reviews) and active installations (from 10). Below the cards are links to shawesome.de and the shawesome profile on WordPress.org. Plugins with a new version are marked and link to the WordPress plugins screen, where updates and activation run.

On the plugins screen, each shawesome plugin listed in the plugin directory gets links to its WordPress.org page and its reviews.

## Add to a plugin

The code lives in the plugin's repository as a [git subtree](https://git-scm.com/docs/git-subtree), so ZIPs and releases need no extra step:

```sh
git subtree add --prefix=<plugin>/includes/shawesome-wordpress-admin https://github.com/shawesome-code/shawesome-wordpress-admin.git main --squash
```

Load it in the admin and add the settings page to the menu:

```php
require_once __DIR__ . '/shawesome-wordpress-admin/loader.php';

add_submenu_page( 'shawesome', $title, $title, 'manage_network_options', 'my-plugin', 'my_plugin_render_page' );
```

Use `network_admin_menu` for a page in the network admin and `admin_menu` for a page in the admin of a site, at the default priority. The plugin's `Author` header must be `shawesome`.

In a network, the menu only appears where a plugin added a page. On a WordPress installation without a network it always appears, with the start page and its recommendations, even if the plugin has no page of its own.

Link the plugin on the start page to its settings page:

```php
function my_plugin_admin_pages( $pages ) {
	$pages['my-plugin/my-plugin.php'] = 'my-plugin';

	return $pages;
}
add_filter( 'shawesome_admin_pages', 'my_plugin_admin_pages' );
```

Optionally, show facts and warnings on the card of an active plugin. Keep it cheap, the filter runs on every visit of the start page:

```php
function my_plugin_admin_status( $status ) {
	$status['my-plugin/my-plugin.php'] = array(
		'facts'    => array( array( __( 'Mode', 'my-plugin' ), __( 'Strict', 'my-plugin' ) ) ),
		'warnings' => array( array( __( 'Not configured yet.', 'my-plugin' ), __( 'Set up', 'my-plugin' ), admin_url( 'admin.php?page=my-plugin' ) ) ),
	);

	return $status;
}
add_filter( 'shawesome_admin_status', 'my_plugin_admin_status' );
```

All values are plain text; the start page escapes them.

## Update a plugin

```sh
git subtree pull --prefix=<plugin>/includes/shawesome-wordpress-admin https://github.com/shawesome-code/shawesome-wordpress-admin.git main --squash
```

## Versions

Active plugins may bundle different versions of this code. `loader.php` makes sure that the newest one runs, so:

- Raise `$shawesome_admin_version` in `loader.php` with every change.
- Leave the rest of `loader.php` alone: its copies live on in released plugins.
- `admin.php` must keep working with plugins that were built against an older version.

## License

Copyright © shawesome.

This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later version. See [LICENSE](LICENSE).
