<?php
/**
 * The "shawesome" menu in the network admin and the admin of each site, with
 * a start page: the installed shawesome plugins and recommendations from the
 * WordPress plugin directory.
 *
 * Loaded by loader.php, newest copy only. Plugins add their page with
 * add_submenu_page( 'shawesome', ... ), on 'network_admin_menu' for the
 * network admin and on 'admin_menu' for a site. In a network, the menu is not
 * shown without such a page.
 *
 * This code belongs to no single plugin, so it has no text domain: the texts
 * are the ones WordPress translates itself.
 *
 * @package Shawesome_Admin
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.I18n.MissingArgDomain -- texts of WordPress itself.

/**
 * Capability for the start page in the current admin.
 *
 * @return string
 */
function shawesome_admin_capability() {
	return is_network_admin() ? 'manage_network_options' : 'manage_options';
}

/**
 * The Bildmarke as a data URI.
 *
 * @param string $color  Color of the three fixed modules.
 * @param string $accent Color of the offset module.
 * @return string
 */
function shawesome_admin_icon( $color, $accent ) {
	$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48"><g fill="' . $color . '"><rect x="5" y="5" width="17" height="17" rx="4.5"/><rect x="26" y="5" width="17" height="17" rx="4.5"/><rect x="5" y="26" width="17" height="17" rx="4.5"/></g><rect x="28.5" y="28.5" width="17" height="17" rx="4.5" fill="' . $accent . '"/></svg>';

	return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
}

/**
 * Add the menu after Settings, before the plugins add their pages at the
 * default priority. WordPress repaints the icon to match the admin color
 * scheme, so it is in one color here.
 */
function shawesome_admin_menu() {
	$hook = add_menu_page(
		'shawesome',
		'shawesome',
		shawesome_admin_capability(),
		'shawesome',
		'shawesome_admin_render_page',
		shawesome_admin_icon( '#a7aaad', '#a7aaad' ),
		is_network_admin() ? 30 : 81
	);

	add_submenu_page( 'shawesome', 'shawesome', __( 'Overview' ), shawesome_admin_capability(), 'shawesome' );

	add_action( 'load-' . $hook, 'shawesome_admin_load_page' );
}
add_action( 'network_admin_menu', 'shawesome_admin_menu', 9 );
add_action( 'admin_menu', 'shawesome_admin_menu', 9 );

/**
 * Remove the menu in a network if no plugin added a page to it: network
 * plugins may have no page in the admin of a site. Outside of a network, every
 * plugin bundling this code is active here and the recommendations are useful.
 * The page is unregistered as well, so that its address is refused.
 */
function shawesome_admin_remove_empty_menu() {
	global $submenu, $_registered_pages;

	if ( is_multisite() && ( empty( $submenu['shawesome'] ) || 1 === count( $submenu['shawesome'] ) ) ) {
		remove_menu_page( 'shawesome' );
		unset( $submenu['shawesome'], $_registered_pages[ get_plugin_page_hookname( 'shawesome', '' ) ] );
	}
}
add_action( 'network_admin_menu', 'shawesome_admin_remove_empty_menu', 99 );
add_action( 'admin_menu', 'shawesome_admin_remove_empty_menu', 99 );

/**
 * Link the WordPress.org page and the reviews in the row of each shawesome
 * plugin on the plugins screen. Only plugins known to the plugin directory
 * have a slug in their data.
 *
 * @param string[] $meta Row meta links.
 * @param string   $file Plugin file.
 * @param array    $data Plugin data.
 * @return string[]
 */
function shawesome_admin_plugin_row_meta( $meta, $file, $data ) {
	if ( empty( $data['slug'] ) || 0 !== strcasecmp( $data['AuthorName'], 'shawesome' ) ) {
		return $meta;
	}

	$url    = __( 'https://wordpress.org/plugins/' ) . $data['slug'] . '/';
	$meta[] = '<a href="' . esc_url( $url ) . '" target="_blank">' . esc_html__( 'WordPress.org Plugin Page &#187;' ) . '</a>';
	$meta[] = '<a href="' . esc_url( $url . '#reviews' ) . '" target="_blank">' . esc_html__( 'Reviews' ) . '</a>';

	return $meta;
}
add_filter( 'plugin_row_meta', 'shawesome_admin_plugin_row_meta', 10, 3 );

/**
 * Prepare the start page: the install buttons and the details modal of the
 * recommended plugins need WordPress' plugin installer.
 */
function shawesome_admin_load_page() {
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

	add_thickbox();
	wp_enqueue_script( 'plugin-install' );
	wp_enqueue_style( 'shawesome-admin', plugins_url( 'admin.css', __FILE__ ), array(), $GLOBALS['shawesome_admin']['version'] );
}

/**
 * Plugins by shawesome in the current admin. Active means network-activated in
 * the network admin and active in any way in the admin of a site. In the admin
 * of a site in a network, inactive ones are left out unless the user can
 * activate them there; network-only plugins never can be.
 *
 * @return array<string, array> Plugin file => plugin data, plus 'Active', 'Page',
 *                              the menu slug of its settings page or '', and
 *                              'Update', whether the user can get a new version.
 */
function shawesome_admin_plugins() {
	global $submenu;

	/**
	 * Filter the settings pages of the plugins on the start page.
	 *
	 * @param array<string, string> $pages Plugin file => menu slug.
	 */
	$pages   = (array) apply_filters( 'shawesome_admin_pages', array() );
	$slugs   = isset( $submenu['shawesome'] ) ? wp_list_pluck( $submenu['shawesome'], 2 ) : array();
	$in_site = is_multisite() && ! is_network_admin();
	$updates = current_user_can( 'update_plugins' ) && ! $in_site ? get_site_transient( 'update_plugins' ) : null;
	$plugins = array();

	foreach ( get_plugins() as $file => $data ) {
		$active = is_network_admin() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );

		if ( 0 !== strcasecmp( $data['Author'], 'shawesome' ) ) {
			continue;
		}

		if ( ! $active && $in_site && ( is_network_only_plugin( $file ) || ! current_user_can( 'activate_plugin', $file ) ) ) {
			continue;
		}

		// Unlike get_plugins(), this translates the name and the description.
		$plugins[ $file ]           = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false );
		$plugins[ $file ]['Active'] = $active;
		$plugins[ $file ]['Page']   = isset( $pages[ $file ] ) && in_array( $pages[ $file ], $slugs, true ) ? $pages[ $file ] : '';
		$plugins[ $file ]['Update'] = isset( $updates->response[ $file ] );
	}

	return $plugins;
}

/**
 * Plugins by shawesome in the WordPress plugin directory, keyed by slug. Asked
 * once a day where plugins can be installed (users who can install plugins,
 * not in the admin of a site in a network); elsewhere the last result is used
 * for the icons. The last result is kept if the directory cannot be reached.
 *
 * @return array<string, array> Slug => plugin data of the directory.
 */
function shawesome_admin_directory() {
	$key = 'shawesome_admin_recommended_' . get_user_locale();

	// The transient only says when to ask again, the option holds the result.
	if ( shawesome_admin_can_install() && false === get_site_transient( $key ) ) {
		$response = plugins_api(
			'query_plugins',
			array(
				'author'   => 'shawesome',
				'per_page' => 30,
				'fields'   => array( 'icons' => true ),
			)
		);
		// Anything but an object with a plugin list counts as failed, so the last result stays.
		$failed = ! is_object( $response ) || ! isset( $response->plugins );

		if ( ! $failed ) {
			update_site_option( $key, (array) $response->plugins );
		}

		set_site_transient( $key, 1, $failed ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
	}

	$directory = array();
	foreach ( (array) get_site_option( $key, array() ) as $plugin ) {
		$plugin                       = (array) $plugin;
		$directory[ $plugin['slug'] ] = $plugin;
	}

	return $directory;
}

/**
 * Whether the current user can install plugins here: not in the admin of a
 * site in a network, where plugins are managed in the network admin.
 *
 * @return bool
 */
function shawesome_admin_can_install() {
	return current_user_can( 'install_plugins' ) && ! ( is_multisite() && ! is_network_admin() );
}

/**
 * Icon of a plugin: the one of the plugin directory, the shawesome mark
 * otherwise.
 *
 * @param array|null $plugin Plugin data of the directory, null if not listed.
 * @return string Icon URL or data URI.
 */
function shawesome_admin_plugin_icon( $plugin ) {
	foreach ( array( 'svg', '2x', '1x' ) as $size ) {
		if ( ! empty( $plugin['icons'][ $size ] ) ) {
			return $plugin['icons'][ $size ];
		}
	}

	return shawesome_admin_icon( '#1f2328', '#1f2328' );
}

/**
 * Link that opens the details of a plugin of the directory in a modal.
 *
 * @param string $name Plugin name, plain text.
 * @param string $slug Plugin slug.
 * @return string Escaped HTML.
 */
function shawesome_admin_details_link( $name, $slug ) {
	return sprintf(
		'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
		esc_url( self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . $slug . '&TB_iframe=true&width=600&height=550' ) ),
		/* translators: %s: Plugin name and version. */
		esc_attr( sprintf( __( 'More information about %s' ), $name ) ),
		esc_attr( $name ),
		esc_html__( 'More Details' )
	);
}

/**
 * Rating (linked to the reviews) and active installations of a plugin of the
 * directory, with the texts of WordPress' plugin installer. Left out below a
 * first rating and below 10 installations.
 *
 * @param array|null $plugin Plugin data of the directory, null if not listed.
 * @return string Escaped HTML, '' if there is nothing to show.
 */
function shawesome_admin_directory_line( $plugin ) {
	$parts = array();

	if ( ! empty( $plugin['num_ratings'] ) ) {
		$parts[] = sprintf(
			'<a href="%s" target="_blank" class="shawesome-admin-rating">%s<span aria-hidden="true">(%s)</span></a>',
			esc_url( __( 'https://wordpress.org/plugins/' ) . $plugin['slug'] . '/#reviews' ),
			wp_star_rating(
				array(
					'rating' => $plugin['rating'],
					'type'   => 'percent',
					'number' => $plugin['num_ratings'],
					'echo'   => false,
				)
			),
			esc_html( number_format_i18n( $plugin['num_ratings'] ) )
		);
	}

	if ( ! empty( $plugin['active_installs'] ) ) {
		if ( $plugin['active_installs'] >= 1000000 ) {
			$millions = floor( $plugin['active_installs'] / 1000000 );
			/* translators: %s: Number of millions. */
			$installs = sprintf( _nx( '%s+ Million', '%s+ Million', (int) $millions, 'Active plugin installations' ), number_format_i18n( $millions ) );
		} else {
			$installs = number_format_i18n( $plugin['active_installs'] ) . '+';
		}
		/* translators: %s: Number of installations. */
		$parts[] = '<span>' . esc_html( sprintf( __( '%s Active Installations' ), $installs ) ) . '</span>';
	}

	return $parts ? '<div class="shawesome-admin-directory">' . implode( '', $parts ) . '</div>' : '';
}

/**
 * Render a plugin card. A name of the form "shawesome Name – Subtitle" is shown
 * as the title "Name" with the subtitle below it.
 *
 * @param array $card {
 *     Card data, plain text unless noted.
 *
 *     @type string   $name        Name.
 *     @type string   $icon        Icon URL or data URI.
 *     @type string   $description Description.
 *     @type string   $state       'active', 'installed' or 'recommended'.
 *     @type string   $label       Label of the state.
 *     @type string   $version     Version line.
 *     @type bool     $update      Whether a new version is available.
 *     @type string   $directory   Rating and installations, escaped HTML.
 *     @type array    $status      Facts and warnings (see shawesome_admin_status()).
 *     @type string[] $actions     Main action first, then links; escaped HTML.
 * }
 */
function shawesome_admin_render_card( $card ) {
	$parts  = explode( ' – ', preg_replace( '/^shawesome /i', '', $card['name'] ), 2 );
	$facts  = isset( $card['status']['facts'] ) ? (array) $card['status']['facts'] : array();
	$alerts = isset( $card['status']['warnings'] ) ? (array) $card['status']['warnings'] : array();
	?>
	<article class="shawesome-admin-card is-<?php echo esc_attr( $card['state'] ); ?>" aria-label="<?php echo esc_attr( $parts[0] ); ?>">
		<div class="shawesome-admin-card-body">
			<div class="shawesome-admin-card-head">
				<img src="<?php echo esc_url( $card['icon'], array( 'http', 'https', 'data' ) ); ?>" class="shawesome-admin-card-icon" alt="">
				<div class="shawesome-admin-card-text">
					<div class="shawesome-admin-card-title">
						<h3><?php echo esc_html( $parts[0] ); ?></h3>
						<span class="shawesome-admin-pill"><?php echo esc_html( $card['label'] ); ?></span>
					</div>
					<?php if ( isset( $parts[1] ) ) : ?>
						<p class="shawesome-admin-card-subtitle"><?php echo esc_html( $parts[1] ); ?></p>
					<?php endif; ?>
					<p><?php echo esc_html( $card['description'] ); ?></p>
					<?php echo $card['directory']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shawesome_admin_directory_line(). ?>
				</div>
			</div>
			<?php if ( $facts ) : ?>
				<dl class="shawesome-admin-facts">
					<?php foreach ( $facts as $fact ) : ?>
						<div><dt><?php echo esc_html( $fact[0] ); ?></dt><dd><?php echo esc_html( $fact[1] ); ?></dd></div>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>
			<?php foreach ( $alerts as $alert ) : ?>
				<p class="shawesome-admin-warning">
					<?php echo esc_html( $alert[0] ); ?>
					<?php if ( ! empty( $alert[1] ) && ! empty( $alert[2] ) ) : ?>
						<a href="<?php echo esc_url( $alert[2] ); ?>"><?php echo esc_html( $alert[1] ); ?></a>
					<?php endif; ?>
				</p>
			<?php endforeach; ?>
			<?php if ( $card['update'] ) : ?>
				<p class="shawesome-admin-update">
					<span class="shawesome-admin-pill"><?php esc_html_e( 'Update Available' ); ?></span>
					<a href="<?php echo esc_url( self_admin_url( 'plugins.php?plugin_status=upgrade' ) ); ?>"><?php echo esc_html_x( 'Update Now', 'plugin' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<div class="shawesome-admin-card-foot">
			<?php echo implode( '', $card['actions'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the callers. ?>
			<span class="shawesome-admin-card-version"><?php echo esc_html( $card['version'] ); ?></span>
		</div>
	</article>
	<?php
}

/**
 * Card of an installed plugin: "Settings" for an active plugin with a page,
 * "Activate" for an inactive one. Updates and activation run on WordPress'
 * plugins screen.
 *
 * @param string     $file      Plugin file.
 * @param array      $plugin    Plugin data.
 * @param array|null $directory Plugin data of the directory, null if not listed.
 * @param array      $status    Facts and warnings of the plugin.
 * @return array Card data for shawesome_admin_render_card().
 */
function shawesome_admin_installed_card( $file, $plugin, $directory, $status ) {
	$actions = array();

	if ( ! $plugin['Active'] && current_user_can( 'activate_plugin', $file ) ) {
		$actions[] = sprintf(
			'<a class="button button-primary" href="%s">%s</a>',
			esc_url( wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $file ) ), 'activate-plugin_' . $file ) ),
			is_network_admin() ? esc_html_x( 'Network Activate', 'plugin' ) : esc_html_x( 'Activate', 'plugin' )
		);
	} elseif ( '' !== $plugin['Page'] ) {
		$actions[] = sprintf(
			'<a class="button button-primary" href="%s">%s</a>',
			esc_url( self_admin_url( 'admin.php?page=' . $plugin['Page'] ) ),
			esc_html__( 'Settings' )
		);
	}

	if ( $directory ) {
		$actions[] = shawesome_admin_details_link( $plugin['Name'], $directory['slug'] );
	}

	return array(
		'name'        => $plugin['Name'],
		'icon'        => shawesome_admin_plugin_icon( $directory ),
		'directory'   => shawesome_admin_directory_line( $directory ),
		'description' => $plugin['Description'],
		'state'       => $plugin['Active'] ? 'active' : 'installed',
		'label'       => shawesome_admin_filters()[ $plugin['Active'] ? 'active' : 'installed' ],
		/* translators: %s: Plugin version number. */
		'version'     => sprintf( __( 'Version %s' ), $plugin['Version'] ),
		'update'      => $plugin['Update'],
		'status'      => $plugin['Active'] && isset( $status[ $file ] ) ? (array) $status[ $file ] : array(),
		'actions'     => $actions,
	);
}

/**
 * Card of a plugin of the directory that is not installed.
 *
 * @param array $plugin Plugin data of the directory.
 * @return array Card data for shawesome_admin_render_card().
 */
function shawesome_admin_recommended_card( $plugin ) {
	$name = html_entity_decode( wp_strip_all_tags( $plugin['name'] ), ENT_QUOTES, 'UTF-8' );

	$actions = array(
		// WordPress 6.5+. Before, the details link offers the install button.
		function_exists( 'wp_get_plugin_action_button' ) ? wp_get_plugin_action_button(
			$name,
			$plugin,
			is_php_version_compatible( isset( $plugin['requires_php'] ) ? $plugin['requires_php'] : null ),
			is_wp_version_compatible( isset( $plugin['requires'] ) ? $plugin['requires'] : null )
		) : '',
		shawesome_admin_details_link( $name, $plugin['slug'] ),
	);

	return array(
		'name'        => $name,
		'icon'        => shawesome_admin_plugin_icon( $plugin ),
		'directory'   => shawesome_admin_directory_line( $plugin ),
		'description' => wp_strip_all_tags( $plugin['short_description'] ),
		'state'       => 'recommended',
		'label'       => shawesome_admin_filters()['recommended'],
		/* translators: %s: Plugin version number. */
		'version'     => isset( $plugin['version'] ) ? sprintf( __( 'Version %s' ), $plugin['version'] ) : '',
		'update'      => false,
		'status'      => array(),
		'actions'     => array_filter( $actions ),
	);
}

/**
 * Filters of the start page, in the order of the cards.
 *
 * @return array<string, string> Key => label (texts of WordPress itself).
 */
function shawesome_admin_filters() {
	return array(
		'all'         => __( 'All' ),
		'active'      => is_network_admin() ? __( 'Network Active' ) : _x( 'Active', 'plugin' ),
		'installed'   => _x( 'Installed', 'plugin' ),
		'recommended' => _x( 'Recommended', 'Plugin Installer' ),
		'update'      => __( 'Update Available' ),
	);
}

/**
 * Facts and warnings of the active plugins, from the plugins themselves.
 *
 * @return array<string, array> Plugin file => array( 'facts' => array( array( label, value ) ),
 *                              'warnings' => array( array( text, link label, URL ) ) ), all plain text.
 */
function shawesome_admin_status() {
	/**
	 * Filter the facts and warnings shown on the cards of the active plugins.
	 * Keep it cheap: it runs on every visit of the start page.
	 *
	 * @param array<string, array> $status Plugin file => array( 'facts' => array( array( label, value ) ),
	 *                                     'warnings' => array( array( text, link label, URL ) ) ).
	 */
	return (array) apply_filters( 'shawesome_admin_status', array() );
}

/**
 * Render the start page: tiles with the number of plugins per filter, which
 * filter the cards (?filter=), and the cards, active ones first. The admin of
 * a site in a network only gets the tiles that can apply there.
 */
function shawesome_admin_render_page() {
	if ( ! current_user_can( shawesome_admin_capability() ) ) {
		return;
	}

	$filters   = shawesome_admin_filters();
	$plugins   = shawesome_admin_plugins();
	$directory = shawesome_admin_directory();
	$status    = shawesome_admin_status();
	$cards     = array();

	foreach ( wp_list_sort( $plugins, 'Active', 'DESC', true ) as $file => $plugin ) {
		$slug    = dirname( $file );
		$cards[] = shawesome_admin_installed_card( $file, $plugin, isset( $directory[ $slug ] ) ? $directory[ $slug ] : null, $status );
		unset( $directory[ $slug ] );
	}
	if ( shawesome_admin_can_install() ) {
		foreach ( $directory as $plugin ) {
			$cards[] = shawesome_admin_recommended_card( $plugin );
		}
	}

	$counts = array(
		'all'    => count( $cards ),
		'update' => count( wp_list_filter( $cards, array( 'update' => true ) ) ),
	);
	foreach ( array( 'active', 'installed', 'recommended' ) as $state ) {
		$counts[ $state ] = count( wp_list_filter( $cards, array( 'state' => $state ) ) );
	}

	// Plugins are installed and updated in the network admin, not in the admin of a site.
	if ( is_multisite() && ! is_network_admin() ) {
		unset( $filters['recommended'], $filters['update'] );
		if ( ! $counts['installed'] ) {
			unset( $filters['installed'] );
		}
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
	$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
	if ( ! isset( $filters[ $filter ] ) ) {
		$filter = 'all';
	}
	if ( 'update' === $filter ) {
		$cards = wp_list_filter( $cards, array( 'update' => true ) );
	} elseif ( 'all' !== $filter ) {
		$cards = wp_list_filter( $cards, array( 'state' => $filter ) );
	}

	$base = self_admin_url( 'admin.php?page=shawesome' );
	?>
	<div class="wrap shawesome-admin">
		<h1>shawesome</h1>

		<?php if ( count( $filters ) > 2 ) : // "All" and "Active" alone show the same. ?>
			<nav class="shawesome-admin-filters" aria-label="<?php esc_attr_e( 'Filter plugins list' ); ?>">
				<?php foreach ( $filters as $key => $label ) : ?>
					<?php $current = $key === $filter; ?>
					<a href="<?php echo esc_url( $current || 'all' === $key ? $base : add_query_arg( 'filter', $key, $base ) ); ?>" class="shawesome-admin-filter<?php echo 'update' === $key && $counts[ $key ] ? ' has-updates' : ''; ?>"<?php echo $current ? ' aria-current="page"' : ''; ?>>
						<span class="shawesome-admin-filter-count"><?php echo esc_html( number_format_i18n( $counts[ $key ] ) ); ?></span>
						<span class="shawesome-admin-filter-label"><?php echo esc_html( $label ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>

		<h2><?php echo esc_html( $filters[ $filter ] ); ?></h2>
		<?php if ( $cards ) : ?>
			<div class="shawesome-admin-cards">
				<?php
				foreach ( $cards as $card ) {
					shawesome_admin_render_card( $card );
				}
				?>
			</div>
		<?php else : ?>
			<p class="shawesome-admin-empty"><?php esc_html_e( 'No plugins found.' ); ?></p>
		<?php endif; ?>

		<p class="shawesome-admin-links">
			<a href="https://shawesome.de/" target="_blank">shawesome.de</a>
			<a href="https://profiles.wordpress.org/shawesome/" target="_blank">profiles.wordpress.org/shawesome</a>
		</p>
	</div>
	<?php
}
