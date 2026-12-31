<?php
/**
 * Admin: settings, editor, overview of all sites (network), handling of a
 * physical robots.txt and SEO plugin detection.
 *
 * The page is in the shared shawesome menu: on a single site in the admin, in
 * a network in the network admin, and there also in the admin of each site
 * (editor of that site or a notice who manages it). Forms are posted to
 * admin-post.php in all cases.
 *
 * @package Shawesome_Robots_Txt
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The shared "shawesome" menu with its start page (git subtree, never change it here).
require_once __DIR__ . '/shawesome-wordpress-admin/loader.php';

/**
 * Capability needed to manage the plugin.
 *
 * @return string
 */
function shawesome_robots_txt_capability() {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * What the current user may change in the editor of a site: everything with
 * the capability of the plugin, only the rules text as an administrator of
 * the current network site if the settings allow it (and the site serves its
 * own robots.txt), nothing otherwise.
 *
 * @param int $site_id Site ID.
 * @return string 'all', 'rules' or ''.
 */
function shawesome_robots_txt_access( $site_id ) {
	if ( current_user_can( shawesome_robots_txt_capability() ) ) {
		return 'all';
	}

	$settings = shawesome_robots_txt_get_settings();
	if ( is_multisite() && $settings['site_admins'] && get_current_blog_id() === $site_id && current_user_can( 'manage_options' ) && shawesome_robots_txt_serves_own( $site_id ) ) {
		return 'rules';
	}

	return '';
}

/**
 * Sites per page of the network overview.
 */
define( 'SHAWESOME_ROBOTS_TXT_PER_PAGE', 50 );

/**
 * SEO plugins active on a site: those of the site and those active in the
 * whole network.
 *
 * @param array $facts Facts about the site.
 * @return string[] Plugin names.
 */
function shawesome_robots_txt_active_seo_plugins( $facts ) {
	$active = $facts['seo'];
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}

	return array_values( array_intersect_key( shawesome_robots_txt_seo_plugins(), array_flip( $active ) ) );
}

/**
 * URL of the settings page, optionally for one site's editor.
 *
 * @param array $args       Query arguments.
 * @param bool  $site_admin Whether to use the page in the admin of the current site (networks).
 * @return string
 */
function shawesome_robots_txt_page_url( $args = array(), $site_admin = false ) {
	$url = is_multisite() && ! $site_admin
		? network_admin_url( 'admin.php?page=shawesome-robots-txt' )
		: admin_url( 'admin.php?page=shawesome-robots-txt' );

	return add_query_arg( $args, $url );
}

/**
 * Add the page to the shared "shawesome" menu: in the network admin in a
 * network, in the admin otherwise.
 */
function shawesome_robots_txt_admin_menu() {
	$hook = add_submenu_page(
		'shawesome',
		__( 'robots.txt', 'shawesome-robots-txt' ),
		__( 'robots.txt', 'shawesome-robots-txt' ),
		shawesome_robots_txt_capability(),
		'shawesome-robots-txt',
		'shawesome_robots_txt_render_page'
	);

	add_action( 'load-' . $hook, 'shawesome_robots_txt_load_page' );
}
add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', 'shawesome_robots_txt_admin_menu' );

/**
 * Add the page to the shared "shawesome" menu in the admin of a network site,
 * for its administrators and super admins (see
 * shawesome_robots_txt_render_site_page()).
 */
function shawesome_robots_txt_site_admin_menu() {
	$hook = add_submenu_page(
		'shawesome',
		__( 'robots.txt', 'shawesome-robots-txt' ),
		__( 'robots.txt', 'shawesome-robots-txt' ),
		'manage_options',
		'shawesome-robots-txt',
		'shawesome_robots_txt_render_site_page'
	);

	add_action( 'load-' . $hook, 'shawesome_robots_txt_load_page' );
}
if ( is_multisite() ) {
	add_action( 'admin_menu', 'shawesome_robots_txt_site_admin_menu' );
}

/**
 * Load the styles and the script of the plugin page (only there).
 */
function shawesome_robots_txt_load_page() {
	// Site administrators cannot use the override files.
	if ( current_user_can( shawesome_robots_txt_capability() ) ) {
		shawesome_robots_txt_create_dir();
	}

	add_action(
		'admin_enqueue_scripts',
		function () {
			wp_enqueue_style( 'shawesome-robots-txt', plugins_url( 'admin.css', __FILE__ ), array(), SHAWESOME_ROBOTS_TXT_VERSION );
			wp_enqueue_script( 'shawesome-robots-txt', plugins_url( 'admin.js', __FILE__ ), array(), SHAWESOME_ROBOTS_TXT_VERSION, true );
			wp_localize_script(
				'shawesome-robots-txt',
				'shawesomeRobotsTxt',
				array(
					'url'      => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'shawesome_robots_txt_scan' ),
					'parallel' => shawesome_robots_txt_concurrency(),
					'preview'  => wp_create_nonce( 'shawesome_robots_txt_preview' ),
					'dismiss'  => wp_create_nonce( 'shawesome_robots_txt_dismiss' ),
					'scanning' => __( 'Checking …', 'shawesome-robots-txt' ),
					'failed'   => __( 'The check failed.', 'shawesome-robots-txt' ),
					'labels'   => array(
						'live'         => __( 'Currently live', 'shawesome-robots-txt' ),
						'liveError'    => __( '# The live robots.txt could not be loaded.', 'shawesome-robots-txt' ),
						/* translators: %s: names of the active SEO plugins */
						'seo'          => __( 'SEO plugins (%s)', 'shawesome-robots-txt' ),
						'seoText'      => __( '# May add, remove or rebuild lines in "Base" mode.', 'shawesome-robots-txt' ),
						'rules'        => __( 'Your rules', 'shawesome-robots-txt' ),
						'file'         => __( 'Override file (delivered instead of your rules)', 'shawesome-robots-txt' ),
						'empty'        => __( '# Empty – the robots.txt generated by WordPress and SEO plugins is used.', 'shawesome-robots-txt' ),
						'options'      => __( 'Crawler options', 'shawesome-robots-txt' ),
						'paths'        => __( 'Sites with a path', 'shawesome-robots-txt' ),
						'exactNote'    => __( '"Exact" mode: crawlers get these lines as shown.', 'shawesome-robots-txt' ),
						'baseNote'     => __( '"Base" mode: the SEO plugins may still change the result. "Currently live" shows what crawlers get now.', 'shawesome-robots-txt' ),
						'hiddenNote'   => __( 'This site is hidden from search engines, so all crawlers are blocked from all paths ("Blocking"). Your rules and options are kept, but not delivered.', 'shawesome-robots-txt' ),
						'fileNote'     => __( 'A physical robots.txt in the web root is delivered instead of all of this.', 'shawesome-robots-txt' ),
						'liveNote'     => __( 'What crawlers get now. Saved changes appear here after reloading the page.', 'shawesome-robots-txt' ),
						'block'        => __( 'Blocking mode', 'shawesome-robots-txt' ),
						'blockNote'    => __( '"Blocking" mode: all crawlers are blocked from all paths. Your rules and crawler options are kept, but not delivered.', 'shawesome-robots-txt' ),
						'noLimit'      => __( 'No limit', 'shawesome-robots-txt' ),
						/* translators: %d: seconds */
						'delay'        => __( '%d s delay', 'shawesome-robots-txt' ),
						/* translators: %d: number of blocked crawlers, paths or file types */
						'blocked'      => __( '%d blocked', 'shawesome-robots-txt' ),
						'noneBlocked'  => __( 'None blocked', 'shawesome-robots-txt' ),
						'added'        => __( 'Added', 'shawesome-robots-txt' ),
						'notAdded'     => __( 'Not added', 'shawesome-robots-txt' ),
						'confirmBlock' => __( 'Make "Blocking" the default mode? All crawlers will be blocked on every site that does not set its own mode, and search engines will drop these sites.', 'shawesome-robots-txt' ),
						'dirty'        => __( 'Unsaved changes', 'shawesome-robots-txt' ),
						/* translators: 1: number of checked sites, 2: number of sites to check */
						'progress'     => __( '%1$s of %2$s sites checked', 'shawesome-robots-txt' ),
						/* translators: %s: number of failed checks */
						'failedChecks' => __( 'Failed checks: %s', 'shawesome-robots-txt' ),
						'complete'     => __( 'Check complete.', 'shawesome-robots-txt' ),
						'stopped'      => __( 'Check stopped.', 'shawesome-robots-txt' ),
						'loopback'     => __( 'The server could not request its own robots.txt (loopback request), so the remaining sites were not checked. Some servers block such requests.', 'shawesome-robots-txt' ),
					),
				)
			);
		}
	);
}

/**
 * Tabs of the plugin page.
 *
 * @return array<string, string> Tab slug => label.
 */
function shawesome_robots_txt_tabs() {
	return array(
		'robots'   => __( 'robots.txt', 'shawesome-robots-txt' ),
		'settings' => __( 'Settings', 'shawesome-robots-txt' ),
		'faq'      => __( 'FAQ', 'shawesome-robots-txt' ),
	);
}

/**
 * Label of a mode.
 *
 * @param string $mode 'base', 'exact' or 'block'.
 * @return string
 */
function shawesome_robots_txt_mode_label( $mode ) {
	if ( 'block' === $mode ) {
		return _x( 'Blocking', 'robots.txt mode', 'shawesome-robots-txt' );
	}

	return 'exact' === $mode ? _x( 'Exact', 'robots.txt mode', 'shawesome-robots-txt' ) : _x( 'Base', 'robots.txt mode', 'shawesome-robots-txt' );
}

/**
 * Request the robots.txt of a site as crawlers get it.
 *
 * A redirect is followed like crawlers do; the target host is recorded if it
 * differs from the host of the site (http to https on the same host is fine).
 *
 * @param int $site_id Site ID.
 * @return array{body: string|null, error: string, unreachable: bool, redirect: string, type: string} Body, or null
 *               and an error (message or HTTP status code); unreachable if no HTTP response came back (timeout,
 *               connection or DNS error); redirect is the other host or ''; type is the media type of the response.
 */
function shawesome_robots_txt_fetch( $site_id ) {
	$url      = get_home_url( $site_id, 'robots.txt' );
	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 5,
			'redirection' => 0,
		)
	);
	$redirect = '';

	$location = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );
	if ( is_string( $location ) && '' !== $location ) {
		$location = WP_Http::make_absolute_url( $location, $url );
		$host     = strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) );
		$redirect = shawesome_robots_txt_host( $site_id ) === $host ? '' : $host;
		$response = wp_remote_get( $location, array( 'timeout' => 5 ) );
	}

	if ( is_wp_error( $response ) ) {
		return array(
			'body'        => null,
			'error'       => $response->get_error_message(),
			'unreachable' => true,
			'redirect'    => $redirect,
			'type'        => '',
		);
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		return array(
			'body'        => null,
			/* translators: %d: HTTP status code */
			'error'       => sprintf( __( 'HTTP status %d', 'shawesome-robots-txt' ), $code ),
			'unreachable' => false,
			'redirect'    => $redirect,
			'type'        => '',
		);
	}

	$type = wp_remote_retrieve_header( $response, 'content-type' );

	return array(
		'body'        => (string) wp_remote_retrieve_body( $response ),
		'error'       => '',
		'unreachable' => false,
		'redirect'    => $redirect,
		'type'        => is_string( $type ) ? strtolower( trim( explode( ';', $type )[0] ) ) : '',
	);
}

/**
 * Evaluate a robots.txt: are all crawlers blocked, how many sitemaps are
 * linked, how many AI training crawlers are blocked. A crawler follows the
 * group that names it, otherwise the group for "*"; "Disallow: /" blocks it
 * unless the same group allows "/".
 *
 * Also collects the sitemap URLs, the first syntax problem (with its line
 * number), whether Googlebot has its own group next to rules for all
 * crawlers and whether CSS or JavaScript is blocked for Googlebot.
 *
 * @param string $robots_txt robots.txt content.
 * @return array{all_blocked: bool, google_blocked: bool, sitemaps: int, sitemap_urls: string[], ai_blocked: int, ai_total: int, seo_blocked: int, seo_total: int, syntax: array{0: int, 1: string, 2: string}|null, google_group: bool, css_js_blocked: bool}
 *               syntax: line number, problem ('typo', 'colon', 'before_agent', 'noindex', 'host') and directive.
 */
function shawesome_robots_txt_analyze( $robots_txt ) {
	$groups    = array();
	$in_agents = false;
	$sitemaps  = array();
	$syntax    = null;
	$known     = array( 'user-agent', 'allow', 'disallow', 'sitemap', 'crawl-delay' );

	foreach ( preg_split( '/\r\n|\r|\n/', $robots_txt ) as $number => $line ) {
		if ( ! preg_match( '/^\s*([a-z-]+)\s*:\s*([^#]*)/i', $line, $match ) ) {
			if ( ! $syntax && '' !== trim( explode( '#', $line )[0] ) && false === strpos( $line, ':' ) ) {
				$syntax = array( $number + 1, 'colon', '' );
			}
			continue;
		}
		$key   = strtolower( $match[1] );
		$value = trim( $match[2] );

		if ( ! $syntax ) {
			if ( in_array( $key, array( 'noindex', 'host' ), true ) ) {
				$syntax = array( $number + 1, $key, $match[1] );
			} elseif ( ! $groups && in_array( $key, array( 'allow', 'disallow' ), true ) ) {
				$syntax = array( $number + 1, 'before_agent', $match[1] );
			} elseif ( ! in_array( $key, $known, true ) ) {
				foreach ( $known as $directive ) {
					if ( levenshtein( $key, $directive ) <= 2 ) {
						$syntax = array( $number + 1, 'typo', $match[1] );
						break;
					}
				}
			}
		}

		if ( 'sitemap' === $key ) {
			$sitemaps[] = $value;
		} elseif ( 'user-agent' === $key ) {
			if ( ! $in_agents ) {
				$groups[] = array(
					'agents' => array(),
					'rules'  => array(),
				);
			}
			$groups[ count( $groups ) - 1 ]['agents'][] = strtolower( $value );
			$in_agents                                  = true;
		} else {
			// Any other line ends the list of user agents of a group.
			$in_agents = false;
			if ( $groups && in_array( $key, array( 'allow', 'disallow' ), true ) ) {
				$groups[ count( $groups ) - 1 ]['rules'][] = $key . ':' . $value;
			}
		}
	}

	// Rules of the group a crawler follows: the one naming it, otherwise the one for "*".
	$rules_for = function ( $agent ) use ( $groups ) {
		$own = array();
		foreach ( array( strtolower( $agent ), '*' ) as $name ) {
			foreach ( $groups as $group ) {
				if ( in_array( $name, $group['agents'], true ) ) {
					$own = array_merge( $own, $group['rules'] );
				}
			}
			if ( $own ) {
				break;
			}
		}

		return $own;
	};

	$blocked = function ( $agent ) use ( $rules_for ) {
		$own = $rules_for( $agent );

		return in_array( 'disallow:/', $own, true ) && ! in_array( 'allow:/', $own, true );
	};

	$css_js_blocked = false;
	foreach ( $rules_for( 'googlebot' ) as $rule ) {
		$path = 0 === strpos( $rule, 'disallow:' ) ? substr( $rule, 9 ) : '';
		if ( in_array( untrailingslashit( $path ), array( '/wp-content', '/wp-includes', '/wp-content/themes', '/wp-content/plugins' ), true ) || preg_match( '/\.(css|js)\b/i', $path ) ) {
			$css_js_blocked = true;
		}
	}

	$google_group = false;
	$star_rules   = false;
	foreach ( $groups as $group ) {
		$google_group = $google_group || in_array( 'googlebot', $group['agents'], true );
		$star_rules   = $star_rules || ( in_array( '*', $group['agents'], true ) && $group['rules'] );
	}

	$ai_blocked = 0;
	foreach ( shawesome_robots_txt_ai_agents() as $agent ) {
		$ai_blocked += $blocked( $agent ) ? 1 : 0;
	}

	$seo_blocked = 0;
	foreach ( shawesome_robots_txt_group_agents( 'seo' ) as $agent ) {
		$seo_blocked += $blocked( $agent ) ? 1 : 0;
	}

	return array(
		'all_blocked'    => $blocked( '*' ),
		'google_blocked' => $blocked( 'Googlebot' ),
		'sitemaps'       => count( $sitemaps ),
		'sitemap_urls'   => $sitemaps,
		'ai_blocked'     => $ai_blocked,
		'ai_total'       => count( shawesome_robots_txt_ai_agents() ),
		'seo_blocked'    => $seo_blocked,
		'seo_total'      => count( shawesome_robots_txt_group_agents( 'seo' ) ),
		'syntax'         => $syntax,
		'google_group'   => $google_group && $star_rules,
		'css_js_blocked' => $css_js_blocked,
	);
}

/**
 * Allow and Disallow lines of a robots.txt, normalized ("disallow:/path").
 *
 * @param string $robots_txt robots.txt content.
 * @return string[]
 */
function shawesome_robots_txt_rule_lines( $robots_txt ) {
	preg_match_all( '/^\s*(allow|disallow)\s*:\s*([^#\r\n]*)/im', $robots_txt, $matches, PREG_SET_ORDER );

	return array_map(
		function ( $found ) {
			return strtolower( $found[1] ) . ':' . trim( $found[2] );
		},
		$matches
	);
}

/**
 * Lines of a robots.txt without trailing whitespace and trailing empty lines.
 *
 * @param string $robots_txt robots.txt content.
 * @return string[]
 */
function shawesome_robots_txt_text_lines( $robots_txt ) {
	return array_map( 'rtrim', preg_split( '/\r\n|\r|\n/', rtrim( $robots_txt ) ) );
}

/**
 * Whether the rules saved for a site are missing in its live robots.txt
 * (cache, CDN, physical file, another plugin). "Exact" compares the whole
 * file, "Base" only whether every own Allow and Disallow line is there, as
 * SEO plugins may change the rest. Not checked in "Blocking", for sites that
 * do not serve their own robots.txt and without own rules.
 *
 * @param int    $site_id Site ID.
 * @param string $live    Live robots.txt.
 * @return bool
 */
function shawesome_robots_txt_not_live( $site_id, $live ) {
	$mode = shawesome_robots_txt_mode( $site_id );
	if ( 'block' === $mode || shawesome_robots_txt_hidden_blocked( $site_id ) || ! shawesome_robots_txt_serves_own( $site_id ) ) {
		return false;
	}

	$resolved = shawesome_robots_txt_resolve( $site_id );
	if ( null === $resolved['content'] || '' === $resolved['content'] ) {
		return false;
	}

	if ( 'exact' !== $mode ) {
		return (bool) array_diff( shawesome_robots_txt_rule_lines( $resolved['content'] ), shawesome_robots_txt_rule_lines( $live ) );
	}

	// The added rules depend on the current site.
	if ( is_multisite() ) {
		switch_to_blog( $site_id );
	}
	$expected = shawesome_robots_txt_filter_added_rules( $resolved['content'] );
	if ( is_multisite() ) {
		restore_current_blog();
	}

	return shawesome_robots_txt_text_lines( $expected ) !== shawesome_robots_txt_text_lines( $live );
}

/**
 * First host of a sitemap URL that is not the host of the site, or ''.
 *
 * @param int      $site_id Site ID.
 * @param string[] $urls    Sitemap URLs.
 * @return string
 */
function shawesome_robots_txt_foreign_sitemap_host( $site_id, $urls ) {
	foreach ( $urls as $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' !== $host && shawesome_robots_txt_host( $site_id ) !== $host ) {
			return $host;
		}
	}

	return '';
}

/**
 * Check the robots.txt of a site and store the result with a timestamp.
 * Results of sitemap checks are kept for sitemaps that are still linked,
 * unless $fresh is set.
 *
 * In a network the site reports its facts first. The timestamp is the start
 * of the check, so a change during the request counts as later than the check.
 *
 * @param int  $site_id Site ID.
 * @param bool $fresh   Whether to check all sitemaps again.
 * @return array{facts: array, status: array|null, live: string|null, unreachable: bool} Facts about the site, status (time,
 *               error, redirect, content type, the result of shawesome_robots_txt_analyze(), not_live, foreign_host and
 *               sitemap_checks), live robots.txt and whether no HTTP response came back. Without a status and without a
 *               request for a network site that does not get its own robots.txt.
 */
function shawesome_robots_txt_scan( $site_id, $fresh = false ) {
	$facts = is_multisite() ? shawesome_robots_txt_report( $site_id ) : shawesome_robots_txt_site_facts( $site_id );
	if ( is_multisite() && ! $facts['own'] ) {
		return array(
			'facts'       => $facts,
			'status'      => null,
			'live'        => null,
			'unreachable' => false,
		);
	}

	// Both from before the request, so that a change during it counts as later.
	$time    = time();
	$effect  = shawesome_robots_txt_settings_effect( $facts );
	$fetched = shawesome_robots_txt_fetch( $site_id );
	$status  = array(
		'time'     => $time,
		'error'    => $fetched['error'],
		'redirect' => $fetched['redirect'],
		'type'     => $fetched['type'],
	);
	if ( is_multisite() ) {
		$status['settings'] = $effect;
	}
	if ( null !== $fetched['body'] ) {
		$status += shawesome_robots_txt_analyze( $fetched['body'] );

		$old                      = $fresh ? null : shawesome_robots_txt_get_status( $site_id );
		$checks                   = $old && isset( $old['sitemap_checks'] ) ? $old['sitemap_checks'] : array();
		$status['not_live']       = shawesome_robots_txt_not_live( $site_id, $fetched['body'] );
		$status['foreign_host']   = shawesome_robots_txt_foreign_sitemap_host( $site_id, $status['sitemap_urls'] );
		$status['sitemap_checks'] = array_intersect_key( $checks, array_flip( $status['sitemap_urls'] ) );
	}

	shawesome_robots_txt_set_status( $site_id, $status );

	return array(
		'facts'       => $facts,
		'status'      => $status,
		'live'        => $fetched['body'],
		'unreachable' => $fetched['unreachable'],
	);
}

/**
 * Sitemaps of a status without a current check result.
 *
 * @param array|null $status Status.
 * @return string[]
 */
function shawesome_robots_txt_pending_sitemaps( $status ) {
	if ( ! $status || empty( $status['sitemap_urls'] ) ) {
		return array();
	}

	$settings = shawesome_robots_txt_get_settings();
	$checks   = isset( $status['sitemap_checks'] ) ? $status['sitemap_checks'] : array();

	return array_values(
		array_filter(
			$status['sitemap_urls'],
			function ( $url ) use ( $checks, $settings ) {
				return ! isset( $checks[ $url ] ) || $checks[ $url ]['time'] + $settings['status_hours'] * HOUR_IN_SECONDS < time();
			}
		)
	);
}

/**
 * Request a sitemap: HEAD, or GET if the server does not support HEAD.
 *
 * The URL comes from the robots.txt, which site administrators may edit, so
 * the safe request functions refuse local and private addresses. WordPress
 * itself allows the host of the site and, in a network, those of its sites.
 *
 * @param string $url Sitemap URL.
 * @return string '' if reachable, otherwise the error (message or HTTP status code).
 */
function shawesome_robots_txt_check_sitemap( $url ) {
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		return __( 'Invalid URL', 'shawesome-robots-txt' );
	}

	$response = wp_safe_remote_head( $url, array( 'timeout' => 5 ) );
	$code     = (int) wp_remote_retrieve_response_code( $response );
	if ( in_array( $code, array( 405, 501 ), true ) ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'limit_response_size' => 1024,
			)
		);
		$code     = (int) wp_remote_retrieve_response_code( $response );
	}

	if ( is_wp_error( $response ) ) {
		return $response->get_error_message();
	}

	/* translators: %d: HTTP status code */
	return 404 === $code || 410 === $code || $code >= 500 ? sprintf( __( 'HTTP status %d', 'shawesome-robots-txt' ), $code ) : '';
}

/**
 * Stored status of a site, or null if there is none: site meta in a network,
 * so that the overview reads all of them at once, an option on a single site.
 *
 * @param int $site_id Site ID.
 * @return array|null
 */
function shawesome_robots_txt_get_status( $site_id ) {
	$status = is_multisite() ? get_site_meta( $site_id, SHAWESOME_ROBOTS_TXT_STATUS_OPTION, true ) : get_option( SHAWESOME_ROBOTS_TXT_STATUS_OPTION );

	return is_array( $status ) && isset( $status['time'] ) ? $status : null;
}

/**
 * Store the status of a site (see shawesome_robots_txt_get_status()).
 *
 * @param int   $site_id Site ID.
 * @param array $status  Status.
 */
function shawesome_robots_txt_set_status( $site_id, $status ) {
	if ( ! is_multisite() ) {
		update_option( SHAWESOME_ROBOTS_TXT_STATUS_OPTION, $status, false );
		return;
	}

	update_site_meta( $site_id, SHAWESOME_ROBOTS_TXT_STATUS_OPTION, wp_slash( $status ) );
	// Up to 1.4.0 the status was an option of the site.
	delete_blog_option( $site_id, SHAWESOME_ROBOTS_TXT_STATUS_OPTION );
}

/**
 * What the network settings mean for a site. Stored with each check, so that
 * a change of the settings marks the sites it affects, and only those, as
 * changed. Turning the rules for sites with a path on or off affects every
 * site that is not blocked, as only a request shows whether it gets any.
 *
 * @param array $facts Facts about the site.
 * @return string Mode in effect, with "+paths" if the rules for sites with a path are added.
 */
function shawesome_robots_txt_settings_effect( $facts ) {
	$settings = shawesome_robots_txt_get_settings();
	$mode     = shawesome_robots_txt_visibility_blocked( $facts['public'] ) ? 'block' : shawesome_robots_txt_effective_mode( $facts['mode'] );

	return 'block' !== $mode && $settings['path_sites'] ? $mode . '+paths' : $mode;
}

/**
 * Whether a site, or the effect of the network settings on it, has changed
 * since its last check. Only known in a network.
 *
 * @param array      $facts  Facts about the site.
 * @param array|null $status Status.
 * @return bool
 */
function shawesome_robots_txt_changed_since( $facts, $status ) {
	if ( ! $status ) {
		return false;
	}

	return ( ! empty( $facts['changed'] ) && $facts['changed'] > $status['time'] )
		|| ( isset( $status['settings'] ) && shawesome_robots_txt_settings_effect( $facts ) !== $status['settings'] );
}

/**
 * What a check of outdated sites has to do for a network site.
 *
 * @param array $site Site as returned by shawesome_robots_txt_network_sites().
 * @return string 'site': never checked, changed since the check or older than the time in the settings; 'sitemaps': only
 *                sitemaps are left; '' if the site is up to date.
 */
function shawesome_robots_txt_outdated( $site ) {
	if ( ! $site['reported'] ) {
		return 'site';
	}
	if ( ! $site['facts']['own'] ) {
		return '';
	}

	$settings = shawesome_robots_txt_get_settings();
	$status   = $site['status'];
	if ( ! $status || $status['time'] + $settings['status_hours'] * HOUR_IN_SECONDS < time() || shawesome_robots_txt_changed_since( $site['facts'], $status ) ) {
		return 'site';
	}

	return shawesome_robots_txt_pending_sitemaps( $status ) ? 'sitemaps' : '';
}

/**
 * Network site with everything the overview shows, evaluated from the stored
 * facts and the stored status, without switching to the site.
 *
 * A site that has not reported yet (after the update to this version) shows
 * its address in the network and counts as not checked.
 *
 * @param WP_Site $site Site.
 * @return array{id: int, reported: bool, facts: array, status: array|null, items: array, level: string, host: string, label: string, listed: bool}
 *               level: 'error', 'warn', 'unchecked' or 'ok'; listed: whether a site with a path gets a Sitemap line (otherwise a Disallow line).
 */
function shawesome_robots_txt_network_site( $site ) {
	$site_id  = (int) $site->blog_id;
	$facts    = shawesome_robots_txt_stored_facts( $site_id );
	$reported = null !== $facts;
	if ( ! $reported ) {
		$facts = array(
			'home'         => set_url_scheme( 'http://' . $site->domain . untrailingslashit( $site->path ) ),
			'own'          => '/' === $site->path,
			'mode'         => '',
			'source'       => '',
			'file'         => '',
			'file_ignored' => false,
			'seo'          => array(),
			'public'       => '1' === (string) $site->public,
			'hash'         => '',
			'changed'      => 0,
		);
	}

	$own    = $facts['own'];
	$status = $own ? shawesome_robots_txt_get_status( $site_id ) : null;
	$items  = $own || ! $reported ? shawesome_robots_txt_status_items( $facts, $status ) : shawesome_robots_txt_hidden_items( $facts );
	$host   = strtolower( (string) wp_parse_url( $facts['home'], PHP_URL_HOST ) );

	return array(
		'id'       => $site_id,
		'reported' => $reported,
		'facts'    => $facts,
		'status'   => $status,
		'items'    => $items,
		'level'    => $reported && ( ! $own || $status ) ? shawesome_robots_txt_status_level( $items ) : 'unchecked',
		'host'     => $host,
		'label'    => untrailingslashit( $host . wp_parse_url( $facts['home'], PHP_URL_PATH ) ),
		'listed'   => '1' === (string) $site->public,
	);
}

/**
 * All sites of the network. The number of queries does not depend on the
 * number of sites: get_sites() loads the site meta of all of them at once.
 *
 * @return array[] Sites as returned by shawesome_robots_txt_network_site().
 */
function shawesome_robots_txt_network_sites() {
	return array_map(
		'shawesome_robots_txt_network_site',
		get_sites(
			array(
				'number'  => 0,
				'deleted' => 0,
			)
		)
	);
}

/**
 * Status item of a site that is hidden from search engines. For a site with a
 * path, whose robots.txt is served by its host, it is the only one.
 *
 * @param array $facts Facts about the site.
 * @return array<int, array{0: string, 1: string}> One item as in shawesome_robots_txt_status_items(), empty if the site is visible.
 */
function shawesome_robots_txt_hidden_items( $facts ) {
	return shawesome_robots_txt_visibility_blocked( $facts['public'] ) ? array( array( 'warn', esc_html__( 'Hidden from search engines', 'shawesome-robots-txt' ) ) ) : array();
}

/**
 * Items of a status: delivery problems, blocked crawlers, sitemaps and AI
 * training crawlers, each with a type (good, warn, bad, neutral). Warnings
 * that must not be missed are marked; the start page of the shared admin
 * shows them next to the problems.
 *
 * @param array      $facts  Facts about the site.
 * @param array|null $status Status.
 * @return array<int, array{0: string, 1: string, 2?: bool}> Type, escaped text and whether the warning is important.
 */
function shawesome_robots_txt_status_items( $facts, $status ) {
	$hidden = shawesome_robots_txt_hidden_items( $facts );
	$items  = array();

	if ( shawesome_robots_txt_has_physical() ) {
		$items[] = array( 'warn', esc_html__( 'Physical robots.txt in the web root is delivered', 'shawesome-robots-txt' ), true );
	}
	$items = array_merge( $items, $hidden );
	if ( shawesome_robots_txt_changed_since( $facts, $status ) ) {
		$items[] = array( 'neutral', esc_html__( 'Changed since last check', 'shawesome-robots-txt' ) );
	}

	if ( ! $status ) {
		$items[] = array( 'neutral', esc_html__( 'Not checked yet', 'shawesome-robots-txt' ) );
	} elseif ( '' !== $status['error'] ) {
		/* translators: %s: error message or HTTP status code */
		$items[] = array( 'bad', esc_html( sprintf( __( 'Not reachable (%s)', 'shawesome-robots-txt' ), $status['error'] ) ) );
	} else {
		if ( ! empty( $status['not_live'] ) ) {
			$items[] = array( 'bad', esc_html__( 'Your rules are not live', 'shawesome-robots-txt' ) );
		}
		if ( ! empty( $status['redirect'] ) ) {
			/* translators: %s: host name */
			$items[] = array( 'warn', esc_html( sprintf( __( 'Redirects to another host (%s)', 'shawesome-robots-txt' ), $status['redirect'] ) ) );
		}
		$wrong_type = ! empty( $status['type'] ) && 'text/plain' !== $status['type'];
		if ( $wrong_type ) {
			/* translators: %s: media type, e.g. text/html */
			$items[] = array( 'warn', esc_html( sprintf( __( 'Not delivered as text/plain (%s)', 'shawesome-robots-txt' ), $status['type'] ) ) );
		}

		if ( $status['all_blocked'] && ( $hidden || 'block' === shawesome_robots_txt_effective_mode( $facts['mode'] ) ) ) {
			$items[] = array( 'warn', esc_html__( 'All crawlers blocked ("Blocking")', 'shawesome-robots-txt' ), true );
		} elseif ( $status['all_blocked'] ) {
			$items[] = array( 'bad', esc_html__( 'All crawlers blocked', 'shawesome-robots-txt' ) );
		} elseif ( ! empty( $status['google_blocked'] ) ) {
			$items[] = array( 'bad', esc_html__( 'Googlebot blocked', 'shawesome-robots-txt' ) );
		} elseif ( ! empty( $status['css_js_blocked'] ) ) {
			$items[] = array( 'warn', esc_html__( 'CSS or JavaScript blocked for Google', 'shawesome-robots-txt' ) );
		}
		if ( ! empty( $status['google_group'] ) ) {
			$items[] = array( 'neutral', esc_html__( 'Googlebot has its own group and ignores the rules for all crawlers', 'shawesome-robots-txt' ) );
		}
		// An HTML page instead of a robots.txt would only add noise here.
		if ( ! empty( $status['syntax'] ) && ! $wrong_type ) {
			$items[] = array( 'warn', esc_html( shawesome_robots_txt_syntax_message( $status['syntax'] ) ) );
		}

		$items[] = $status['sitemaps']
			/* translators: %d: number of Sitemap lines */
			? array( 'good', esc_html( sprintf( _n( '%d sitemap linked', '%d sitemaps linked', $status['sitemaps'], 'shawesome-robots-txt' ), $status['sitemaps'] ) ) )
			: array( 'warn', esc_html__( 'No sitemap linked', 'shawesome-robots-txt' ) );

		if ( ! empty( $status['foreign_host'] ) ) {
			/* translators: %s: host name */
			$items[] = array( 'warn', esc_html( sprintf( __( 'Sitemap on another host (%s)', 'shawesome-robots-txt' ), $status['foreign_host'] ) ) );
		}

		$failed = array_filter( wp_list_pluck( isset( $status['sitemap_checks'] ) ? $status['sitemap_checks'] : array(), 'error' ) );
		if ( $failed ) {
			$items[] = array(
				'bad',
				esc_html(
					sprintf(
						/* translators: 1: number of sitemaps, 2: URL of the first one, 3: error message or HTTP status code */
						_n( '%1$d sitemap not reachable: %2$s (%3$s)', '%1$d sitemaps not reachable, e.g. %2$s (%3$s)', count( $failed ), 'shawesome-robots-txt' ),
						count( $failed ),
						array_key_first( $failed ),
						$failed[ array_key_first( $failed ) ]
					)
				),
			);
		}

		if ( $status['ai_blocked'] === $status['ai_total'] ) {
			$items[] = array( 'good', esc_html__( 'AI training blocked', 'shawesome-robots-txt' ) );
		} elseif ( $status['ai_blocked'] ) {
			/* translators: 1: number of blocked AI training crawlers, 2: number of known AI training crawlers */
			$items[] = array( 'warn', esc_html( sprintf( __( 'AI training partly blocked (%1$d of %2$d)', 'shawesome-robots-txt' ), $status['ai_blocked'], $status['ai_total'] ) ) );
		} else {
			$items[] = array( 'warn', esc_html__( 'AI training not blocked', 'shawesome-robots-txt' ) );
		}

		if ( ! empty( $status['seo_blocked'] ) ) {
			/* translators: 1: number of blocked SEO tools, 2: number of known SEO tools */
			$items[] = array( 'neutral', esc_html( sprintf( __( 'SEO tools blocked (%1$d of %2$d)', 'shawesome-robots-txt' ), $status['seo_blocked'], $status['seo_total'] ) ) );
		}
	}

	return $items;
}

/**
 * Message for the first syntax problem of a robots.txt.
 *
 * @param array{0: int, 1: string, 2: string} $syntax Line number, problem and directive, see shawesome_robots_txt_analyze().
 * @return string
 */
function shawesome_robots_txt_syntax_message( $syntax ) {
	list( $line, $problem, $directive ) = $syntax;

	switch ( $problem ) {
		case 'colon':
			/* translators: %d: line number */
			return sprintf( __( 'Line %d: no ":" – crawlers ignore it', 'shawesome-robots-txt' ), $line );
		case 'before_agent':
			/* translators: 1: line number, 2: directive, e.g. Disallow */
			return sprintf( __( 'Line %1$d: "%2$s" before the first User-agent line – crawlers ignore it', 'shawesome-robots-txt' ), $line, $directive );
		case 'noindex':
			/* translators: %d: line number */
			return sprintf( __( 'Line %d: "Noindex" is not supported by Google', 'shawesome-robots-txt' ), $line );
		case 'host':
			/* translators: %d: line number */
			return sprintf( __( 'Line %d: "Host" is only read by Yandex', 'shawesome-robots-txt' ), $line );
		default:
			/* translators: 1: line number, 2: directive as written */
			return sprintf( __( 'Line %1$d: unknown directive "%2$s" – a typo?', 'shawesome-robots-txt' ), $line, $directive );
	}
}

/**
 * Overall level of a status for filtering and sorting: 'error' if one item
 * is bad, 'warn' if one item is a warning, otherwise 'ok'.
 *
 * @param array $items Result of shawesome_robots_txt_status_items().
 * @return string
 */
function shawesome_robots_txt_status_level( $items ) {
	$types = wp_list_pluck( $items, 0 );

	if ( in_array( 'bad', $types, true ) ) {
		return 'error';
	}

	return in_array( 'warn', $types, true ) ? 'warn' : 'ok';
}

/**
 * Facts and warnings for the card of this plugin on the start page of the
 * shared admin: on a single site those of the site, in the network admin a
 * summary of all sites. Uses the stored status only, no requests. Nothing in
 * the admin of a site in a network, where the plugin has no page.
 *
 * @param array<string, array> $cards Plugin file => facts and warnings.
 * @return array<string, array>
 */
function shawesome_robots_txt_admin_status( $cards ) {
	if ( is_multisite() && ! is_network_admin() ) {
		return $cards;
	}

	$link     = array( is_multisite() ? __( 'Show sites', 'shawesome-robots-txt' ) : __( 'Open editor', 'shawesome-robots-txt' ), shawesome_robots_txt_page_url() );
	$sites    = array();
	$facts    = array();
	$warnings = array();
	$oldest   = null;
	$checked  = true;
	$own      = 0;
	$files    = 0;
	$problems = 0;
	$notes    = array();

	if ( is_multisite() ) {
		$sites = shawesome_robots_txt_network_sites();
	} else {
		$site    = array(
			'facts'  => shawesome_robots_txt_site_facts( get_current_blog_id() ),
			'status' => shawesome_robots_txt_get_status( get_current_blog_id() ),
		);
		$sites[] = $site + array( 'items' => shawesome_robots_txt_status_items( $site['facts'], $site['status'] ) );
	}

	foreach ( $sites as $site ) {
		if ( ! $site['facts']['own'] ) {
			continue;
		}

		$status = $site['status'];
		$items  = $site['items'];
		++$own;
		$files    += 'file' === $site['facts']['source'] ? 1 : 0;
		$problems += 'error' === shawesome_robots_txt_status_level( $items ) ? 1 : 0;
		$checked   = $checked && null !== $status;
		$oldest    = $status && ( null === $oldest || $status['time'] < $oldest ) ? $status['time'] : $oldest;

		foreach ( $items as $item ) {
			if ( 'bad' === $item[0] || ! empty( $item[2] ) ) {
				$notes[ $item[1] ] = $item;
			}
		}
	}

	/* translators: %s: time since the check, e.g. "2 hours" */
	$last_check = $checked && null !== $oldest ? sprintf( __( '%s ago', 'shawesome-robots-txt' ), human_time_diff( $oldest ) ) : __( 'Not checked yet', 'shawesome-robots-txt' );

	if ( is_multisite() ) {
		$settings = shawesome_robots_txt_get_settings();
		/* translators: 1: number of sites, 2: number of sites with their own robots.txt */
		$facts[] = array( __( 'Sites', 'shawesome-robots-txt' ), sprintf( __( '%1$d (%2$d with their own robots.txt)', 'shawesome-robots-txt' ), count( $sites ), $own ) );
		$facts[] = array( __( 'Default mode', 'shawesome-robots-txt' ), shawesome_robots_txt_mode_label( $settings['mode'] ) );
		if ( $files ) {
			$facts[] = array( __( 'Override files', 'shawesome-robots-txt' ), number_format_i18n( $files ) );
		}
		$facts[] = array( __( 'Last check', 'shawesome-robots-txt' ), $last_check );

		if ( $problems ) {
			/* translators: %d: number of sites */
			$warnings[] = array( sprintf( _n( '%d site has problems.', '%d sites have problems.', $problems, 'shawesome-robots-txt' ), $problems ), $link[0], $link[1] );
		}
		// The physical robots.txt applies to all sites of the network.
		if ( shawesome_robots_txt_has_physical() ) {
			$warnings[] = array( __( 'Physical robots.txt in the web root is delivered', 'shawesome-robots-txt' ), $link[0], $link[1] );
		}
	} elseif ( $own ) {
		$status  = $sites[0]['status'];
		$sources = array(
			'file' => __( 'Override file', 'shawesome-robots-txt' ),
			'db'   => __( 'Your rules', 'shawesome-robots-txt' ),
			''     => __( 'WordPress default', 'shawesome-robots-txt' ),
		);
		$source  = shawesome_robots_txt_has_physical() ? __( 'Physical robots.txt', 'shawesome-robots-txt' ) : $sources[ $sites[0]['facts']['source'] ];
		$facts[] = array( __( 'Mode', 'shawesome-robots-txt' ), shawesome_robots_txt_mode_label( shawesome_robots_txt_effective_mode( $sites[0]['facts']['mode'] ) ) );
		$facts[] = array( __( 'Source', 'shawesome-robots-txt' ), $source );
		if ( $status && isset( $status['ai_total'] ) ) {
			if ( $status['ai_blocked'] === $status['ai_total'] ) {
				$ai = __( 'Blocked', 'shawesome-robots-txt' );
			} elseif ( $status['ai_blocked'] ) {
				/* translators: 1: number of blocked AI training crawlers, 2: number of known AI training crawlers */
				$ai = sprintf( __( 'Partly blocked (%1$d of %2$d)', 'shawesome-robots-txt' ), $status['ai_blocked'], $status['ai_total'] );
			} else {
				$ai = __( 'Not blocked', 'shawesome-robots-txt' );
			}
			$facts[] = array( __( 'AI training', 'shawesome-robots-txt' ), $ai );
		}
		$facts[] = array( __( 'Last check', 'shawesome-robots-txt' ), $last_check );

		foreach ( $notes as $note ) {
			// The items are escaped HTML; the start page escapes plain text itself.
			$warnings[] = array( html_entity_decode( $note[1], ENT_QUOTES, 'UTF-8' ), $link[0], $link[1] );
		}
	}

	// One link is enough: keep it on the last warning only.
	foreach ( array_slice( array_keys( $warnings ), 0, -1 ) as $key ) {
		$warnings[ $key ] = array( $warnings[ $key ][0] );
	}

	$cards[ plugin_basename( dirname( __DIR__ ) . '/shawesome-robots-txt.php' ) ] = array(
		'facts'    => $facts,
		'warnings' => $warnings,
	);

	return $cards;
}
add_filter( 'shawesome_admin_status', 'shawesome_robots_txt_admin_status' );

/**
 * HTML of a status, as lines (overview) or as badges (editor), followed by
 * the time of the check and a link to check again.
 *
 * @param array      $items  Result of shawesome_robots_txt_status_items().
 * @param array|null $status Status.
 * @param string     $format 'lines' or 'pills'.
 * @return string
 */
function shawesome_robots_txt_status_html( $items, $status, $format = 'lines' ) {
	$html = '';
	foreach ( $items as $item ) {
		$html .= 'pills' === $format
			? '<span class="shrt-pill shrt-pill--' . esc_attr( $item[0] ) . '">' . $item[1] . '</span>'
			: '<span class="shrt-line shrt-line--' . esc_attr( $item[0] ) . '">' . $item[1] . '</span>';
	}

	$meta = '';
	if ( $status ) {
		/* translators: %s: time since the check, e.g. "2 hours" */
		$meta = esc_html( sprintf( __( 'Checked %s ago', 'shawesome-robots-txt' ), human_time_diff( $status['time'] ) ) ) . ' · ';
	}
	$meta .= '<a href="#" data-shrt-scan="one">' . esc_html__( 'Check again', 'shawesome-robots-txt' ) . '</a>';

	return $html . '<span class="shrt-meta">' . $meta . '</span>';
}

/**
 * Send the result of an AJAX check: the status as badges for the editor, the
 * row of the site for the overview if it is visible there ("format").
 *
 * @param int        $site_id Site ID.
 * @param string     $access  Result of shawesome_robots_txt_check_access().
 * @param array      $facts   Facts about the site.
 * @param array|null $status  Status.
 * @param array      $data    Further values for the script.
 */
function shawesome_robots_txt_send_status( $site_id, $access, $facts, $status, $data = array() ) {
	$format = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.

	if ( 'pills' === $format ) {
		$data['html'] = shawesome_robots_txt_status_html( shawesome_robots_txt_status_items( $facts, $status ), $status, 'pills' );
	} elseif ( is_multisite() && 'all' === $access ) {
		$site          = shawesome_robots_txt_network_site( get_site( $site_id ) );
		$data['level'] = $site['level'];
		if ( 'row' === $format ) {
			ob_start();
			shawesome_robots_txt_render_site( $site );
			$data['html'] = ob_get_clean();
		}
	}

	// Sitemaps still to check; the script queues them.
	$data['sitemaps'] = count( shawesome_robots_txt_pending_sitemaps( $status ) );

	wp_send_json_success( $data );
}

/**
 * AJAX: check the robots.txt of a site and return its status.
 */
function shawesome_robots_txt_ajax_scan() {
	check_ajax_referer( 'shawesome_robots_txt_scan' );

	$site_id = shawesome_robots_txt_posted_site_id();
	$access  = shawesome_robots_txt_check_access( $site_id );
	$result  = shawesome_robots_txt_scan( $site_id, ! empty( $_POST['fresh'] ) );

	shawesome_robots_txt_send_status(
		$site_id,
		$access,
		$result['facts'],
		$result['status'],
		array(
			// The live robots.txt for the editor; null if it could not be loaded.
			'live'        => $result['live'],
			// No response at all: the script stops checking further sites (loopback requests are probably blocked).
			'unreachable' => $result['unreachable'],
		)
	);
}
add_action( 'wp_ajax_shawesome_robots_txt_scan', 'shawesome_robots_txt_ajax_scan' );

/**
 * AJAX: check the next sitemap of a site without a current result and return
 * the status. The URL comes from the stored status, never from the request.
 * The script calls it again while sitemaps are left, one request per site at
 * a time.
 */
function shawesome_robots_txt_ajax_sitemap() {
	check_ajax_referer( 'shawesome_robots_txt_scan' );

	$site_id = shawesome_robots_txt_posted_site_id();
	$access  = shawesome_robots_txt_check_access( $site_id );
	$status  = shawesome_robots_txt_get_status( $site_id );
	$pending = shawesome_robots_txt_pending_sitemaps( $status );

	if ( $pending ) {
		$status['sitemap_checks'][ $pending[0] ] = array(
			'error' => shawesome_robots_txt_check_sitemap( $pending[0] ),
			'time'  => time(),
		);
		shawesome_robots_txt_set_status( $site_id, $status );
	}

	shawesome_robots_txt_send_status( $site_id, $access, shawesome_robots_txt_site_facts( $site_id ), $status );
}
add_action( 'wp_ajax_shawesome_robots_txt_sitemap', 'shawesome_robots_txt_ajax_sitemap' );

/**
 * How many checks the page runs at the same time (sites and sitemaps).
 *
 * @return int
 */
function shawesome_robots_txt_concurrency() {
	return max( 1, (int) apply_filters( 'shawesome_robots_txt_concurrency', 2 ) );
}

/**
 * AJAX: hide the notice about SEO plugins in "Base" mode for the current user.
 */
function shawesome_robots_txt_ajax_dismiss() {
	shawesome_robots_txt_check_cap();
	check_ajax_referer( 'shawesome_robots_txt_dismiss' );

	update_user_meta( get_current_user_id(), 'shawesome_robots_txt_dismissed', 1 );
	wp_send_json_success();
}
add_action( 'wp_ajax_shawesome_robots_txt_dismiss', 'shawesome_robots_txt_ajax_dismiss' );

/**
 * Example rules for a site: the WordPress default plus its sitemap. Allow
 * comes first: crawlers do not care about the order (the most specific rule
 * wins), but Yoast SEO removes the default block in its exact order.
 *
 * @param int $site_id Site ID.
 * @return string
 */
function shawesome_robots_txt_example_rules( $site_id ) {
	return "User-agent: *\nAllow: /wp-admin/admin-ajax.php\nDisallow: /wp-admin/\n\nSitemap: " . get_home_url( $site_id, 'wp-sitemap.xml' );
}

/**
 * Add a "Settings" link to the plugin row.
 *
 * @param string[] $links Action links.
 * @return string[]
 */
function shawesome_robots_txt_action_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( shawesome_robots_txt_page_url() ) . '">' . esc_html__( 'Settings', 'shawesome-robots-txt' ) . '</a>' );

	return $links;
}
add_filter(
	( is_multisite() ? 'network_admin_plugin_action_links_' : 'plugin_action_links_' ) . plugin_basename( dirname( __DIR__ ) . '/shawesome-robots-txt.php' ),
	'shawesome_robots_txt_action_links'
);

/**
 * Link the plugin on the start page of the shared admin to its page.
 *
 * @param array<string, string> $pages Plugin file => page slug.
 * @return array<string, string>
 */
function shawesome_robots_txt_admin_pages( $pages ) {
	$pages[ plugin_basename( dirname( __DIR__ ) . '/shawesome-robots-txt.php' ) ] = 'shawesome-robots-txt';

	return $pages;
}
add_filter( 'shawesome_admin_pages', 'shawesome_robots_txt_admin_pages' );

/**
 * Check the capability for an action, die otherwise.
 */
function shawesome_robots_txt_check_cap() {
	if ( ! current_user_can( shawesome_robots_txt_capability() ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage the robots.txt.', 'shawesome-robots-txt' ) );
	}
}

/**
 * Check that the current user may use the editor of a site, die otherwise.
 *
 * @param int $site_id Site ID.
 * @return string 'all' or 'rules' (see shawesome_robots_txt_access()).
 */
function shawesome_robots_txt_check_access( $site_id ) {
	$access = shawesome_robots_txt_access( $site_id );
	if ( '' === $access ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage the robots.txt.', 'shawesome-robots-txt' ) );
	}

	return $access;
}

/**
 * Site posted to a per-site action, die if it does not exist. On a single
 * site this is always the current site.
 *
 * @return int Site ID.
 */
function shawesome_robots_txt_posted_site_id() {
	if ( ! is_multisite() ) {
		return get_current_blog_id();
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
	$site = isset( $_POST['site_id'] ) ? get_site( absint( $_POST['site_id'] ) ) : null;

	if ( ! $site ) {
		wp_die( esc_html__( 'Site not found.', 'shawesome-robots-txt' ) );
	}

	return (int) $site->blog_id;
}

/**
 * Hidden fields that send a form to admin-post.php.
 *
 * @param string $action Action name without prefix.
 * @param string $nonce  Nonce action.
 */
function shawesome_robots_txt_form_fields( $action, $nonce ) {
	echo '<input type="hidden" name="action" value="' . esc_attr( 'shawesome_robots_txt_' . $action ) . '">';
	wp_nonce_field( $nonce );
}

/**
 * Save the settings.
 */
function shawesome_robots_txt_save_settings() {
	shawesome_robots_txt_check_cap();
	check_admin_referer( 'shawesome_robots_txt_save' );

	$mode     = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
	$settings = shawesome_robots_txt_get_settings();

	update_site_option(
		SHAWESOME_ROBOTS_TXT_OPTION,
		array(
			// The default mode is only shown in networks; keep it otherwise.
			'mode'           => in_array( $mode, array( 'exact', 'base', 'block' ), true ) ? $mode : $settings['mode'],
			'respect_public' => ! empty( $_POST['respect_public'] ),
			// The option is only shown in networks with subdirectories; keep it otherwise.
			'path_sites'     => isset( $_POST['path_sites_shown'] ) ? ! empty( $_POST['path_sites'] ) : $settings['path_sites'],
			'status_hours'   => isset( $_POST['status_hours'] ) ? min( 720, max( 1, absint( $_POST['status_hours'] ) ) ) : $settings['status_hours'],
			// The option is only shown in networks; keep it otherwise.
			'site_admins'    => isset( $_POST['site_admins_shown'] ) ? ! empty( $_POST['site_admins'] ) : $settings['site_admins'],
		)
	);

	wp_safe_redirect(
		shawesome_robots_txt_page_url(
			array(
				'tab'     => 'settings',
				'updated' => 'settings',
			)
		)
	);
	exit;
}
add_action( 'admin_post_shawesome_robots_txt_save', 'shawesome_robots_txt_save_settings' );

/**
 * Redirect back to the editor of a site after an action: in the admin of the
 * site if the form came from there, otherwise in the network admin.
 *
 * @param int    $site_id Site ID.
 * @param string $updated Result of the action.
 */
function shawesome_robots_txt_redirect_to_site( $site_id, $updated ) {
	$site_admin = ! empty( $_POST['site_admin'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
	$args       = array( 'updated' => $updated );
	if ( is_multisite() && ! $site_admin ) {
		$args['site'] = $site_id;
	}

	wp_safe_redirect( shawesome_robots_txt_page_url( $args, $site_admin ) );
	exit;
}

/**
 * Save a site's robots.txt content.
 */
function shawesome_robots_txt_save_site() {
	$site_id = shawesome_robots_txt_posted_site_id();
	$access  = shawesome_robots_txt_check_access( $site_id );
	check_admin_referer( 'shawesome_robots_txt_save_site_' . $site_id );

	// robots.txt is served as text/plain and may contain characters such as
	// "%" or "*" that sanitize_textarea_field() would alter, so only invalid
	// UTF-8 and NUL bytes are removed.
	// While an override file is delivered, the editor shows the rules read-only and sends no content.
	if ( isset( $_POST['content'] ) ) {
		$content = wp_unslash( $_POST['content'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		shawesome_robots_txt_set_db_content( $site_id, str_replace( "\0", '', wp_check_invalid_utf8( (string) $content, true ) ) );
	}

	// Site administrators change only the rules text; mode, options and the override file stay as they are.
	if ( 'all' !== $access ) {
		shawesome_robots_txt_redirect_to_site( $site_id, 'site' );
	}

	// The switch is only shown while an override file exists; keep the stored value otherwise.
	if ( isset( $_POST['ignore_file_shown'] ) ) {
		shawesome_robots_txt_set_site_option( $site_id, SHAWESOME_ROBOTS_TXT_IGNORE_FILE_OPTION, empty( $_POST['ignore_file'] ) ? '' : 1 );
	}

	$mode = isset( $_POST['site_mode'] ) ? sanitize_key( wp_unslash( $_POST['site_mode'] ) ) : '';
	$mode = in_array( $mode, array( 'base', 'exact', 'block' ), true ) ? $mode : '';
	// A single site has no default mode apart from its own: the editor sets the mode of the settings.
	if ( ! is_multisite() && '' !== $mode ) {
		update_site_option( SHAWESOME_ROBOTS_TXT_OPTION, array_merge( shawesome_robots_txt_get_settings(), array( 'mode' => $mode ) ) );
		$mode = '';
	}
	shawesome_robots_txt_set_site_option( $site_id, SHAWESOME_ROBOTS_TXT_MODE_OPTION, $mode );

	shawesome_robots_txt_set_site_option( $site_id, SHAWESOME_ROBOTS_TXT_RULES_OPTION, shawesome_robots_txt_posted_rules() );

	shawesome_robots_txt_redirect_to_site( $site_id, 'site' );
}
add_action( 'admin_post_shawesome_robots_txt_save_site', 'shawesome_robots_txt_save_site' );

/**
 * Crawler options posted with the editor. Only values that differ from the
 * defaults are returned, as they are stored.
 *
 * @return array
 */
function shawesome_robots_txt_posted_rules() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by the caller.

	// Lists of keys; unknown keys are dropped by shawesome_robots_txt_parse_rules().
	$keys = function ( $name ) {
		return isset( $_POST[ $name ] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $name ] ) ) : array();
	};

	$rules = array_filter(
		array(
			'crawl_delay' => empty( $_POST['crawl_delay_on'] ) ? 0 : min( 60, max( 1, absint( $_POST['crawl_delay'] ?? 10 ) ) ),
			'css_js'      => empty( $_POST['css_js'] ) ? null : 1,
			'images'      => empty( $_POST['images'] ) ? null : 1,
			'pdfs'        => empty( $_POST['pdfs'] ) ? null : 1,
			'bots'        => array_values( array_intersect( $keys( 'bots' ), array_keys( shawesome_robots_txt_bot_index() ) ) ),
			'cleanup'     => array_values( array_intersect( $keys( 'cleanup' ), array_keys( shawesome_robots_txt_cleanup_lines() ) ) ),
			'woo'         => array_values( array_intersect( $keys( 'woo' ), shawesome_robots_txt_woo_keys() ) ),
			'no_sitemap'  => empty( $_POST['no_sitemap'] ) ? null : 1,
		),
		function ( $value, $key ) {
			if ( 'crawl_delay' === $key ) {
				return $value > 0;
			}
			return null !== $value && array() !== $value;
		},
		ARRAY_FILTER_USE_BOTH
	);
	// phpcs:enable

	return $rules;
}

/**
 * AJAX: the block the plugin would add with the posted crawler options, for
 * the preview in the editor. Built by the same function as the robots.txt.
 */
function shawesome_robots_txt_ajax_preview() {
	check_ajax_referer( 'shawesome_robots_txt_preview' );

	$site_id = shawesome_robots_txt_posted_site_id();
	$access  = shawesome_robots_txt_check_access( $site_id );
	$output  = isset( $_POST['rules_text'] ) ? (string) wp_unslash( $_POST['rules_text'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched for the sitemap URL.

	// Site administrators do not see the options, so the stored ones apply.
	$rules = 'all' === $access ? shawesome_robots_txt_parse_rules( shawesome_robots_txt_posted_rules() ) : null;

	wp_send_json_success( shawesome_robots_txt_added_block( $site_id, $output, $rules ) );
}
add_action( 'wp_ajax_shawesome_robots_txt_preview', 'shawesome_robots_txt_ajax_preview' );

/**
 * Report a network site after a change of its override file, which no hook notices.
 *
 * @param int $site_id Site ID.
 */
function shawesome_robots_txt_report_files( $site_id ) {
	if ( is_multisite() ) {
		shawesome_robots_txt_report( $site_id );
	}
}

/**
 * Copy a site's override file into the database.
 */
function shawesome_robots_txt_import_file() {
	shawesome_robots_txt_check_cap();
	$site_id = shawesome_robots_txt_posted_site_id();
	check_admin_referer( 'shawesome_robots_txt_import_' . $site_id );

	$file    = shawesome_robots_txt_find_file( shawesome_robots_txt_host( $site_id ) );
	$content = null === $file ? null : shawesome_robots_txt_read_file( $file );

	// An empty file would delete the database rules; the editor offers no copy for it.
	if ( null === $content || '' === trim( $content ) ) {
		shawesome_robots_txt_redirect_to_site( $site_id, 'import-failed' );
	}

	shawesome_robots_txt_set_db_content( $site_id, $content );
	shawesome_robots_txt_report_files( $site_id );
	shawesome_robots_txt_redirect_to_site( $site_id, 'imported' );
}
add_action( 'admin_post_shawesome_robots_txt_import', 'shawesome_robots_txt_import_file' );

/**
 * Path of a physical robots.txt in the web root, which the web server
 * delivers instead of WordPress. In a network all sites share it.
 *
 * @return string Absolute path (the file may not exist).
 */
function shawesome_robots_txt_physical_file() {
	if ( ! function_exists( 'get_home_path' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	return get_home_path() . 'robots.txt';
}

/**
 * Whether a physical robots.txt exists, checked once per request (the
 * overview needs it for every site).
 *
 * @return bool
 */
function shawesome_robots_txt_has_physical() {
	static $exists = null;
	if ( null === $exists ) {
		$exists = is_file( shawesome_robots_txt_physical_file() );
	}

	return $exists;
}

/**
 * Whether WordPress may rename files in the web root.
 *
 * @return bool
 */
function shawesome_robots_txt_can_rename_physical() {
	return shawesome_robots_txt_can_write( dirname( shawesome_robots_txt_physical_file() ) );
}

/**
 * Rename the physical robots.txt to _old-robots.txt (with a date suffix if
 * that name is taken), optionally after copying its content into the
 * database of the main site or the single site.
 */
function shawesome_robots_txt_rename_physical() {
	shawesome_robots_txt_check_cap();
	check_admin_referer( 'shawesome_robots_txt_physical' );

	$file   = shawesome_robots_txt_physical_file();
	$copy   = ! empty( $_POST['copy'] );
	$result = 'rename-failed';
	$target = '';

	global $wp_filesystem;

	if ( is_file( $file ) && shawesome_robots_txt_can_rename_physical() && WP_Filesystem() ) {
		$target = dirname( $file ) . '/_old-robots.txt';
		if ( $wp_filesystem->exists( $target ) ) {
			$target = dirname( $file ) . '/_old-robots-' . gmdate( 'Y-m-d-His' ) . '.txt';
		}

		$content = $copy ? shawesome_robots_txt_read_file( $file ) : '';

		if ( null !== $content && ! $wp_filesystem->exists( $target ) && $wp_filesystem->move( $file, $target ) ) {
			if ( $copy ) {
				shawesome_robots_txt_set_db_content( is_multisite() ? get_main_site_id() : get_current_blog_id(), $content );
			}
			$result = $copy ? 'copied-renamed' : 'renamed';
		}
	}

	wp_safe_redirect(
		shawesome_robots_txt_page_url(
			array(
				'updated' => $result,
				'renamed' => 'rename-failed' === $result ? false : basename( $target ),
			)
		)
	);
	exit;
}
add_action( 'admin_post_shawesome_robots_txt_physical', 'shawesome_robots_txt_rename_physical' );

/**
 * Whether the plugin may create files in a directory without asking for
 * FTP credentials.
 *
 * @param string $dir Absolute directory path.
 * @return bool
 */
function shawesome_robots_txt_can_write( $dir ) {
	if ( ! wp_is_file_mod_allowed( 'shawesome_robots_txt_write' ) || ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
		return false;
	}
	if ( ! function_exists( 'get_filesystem_method' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	return 'direct' === get_filesystem_method( array(), $dir );
}

/**
 * Override file to write a site's saved rules to. Only offered if the site
 * gets its own robots.txt, has saved rules, no override file exists and the
 * directory is writable.
 *
 * @param int $site_id Site ID (ignored on a single site).
 * @return string Absolute file path, '' if not offered.
 */
function shawesome_robots_txt_override_target( $site_id ) {
	$files = shawesome_robots_txt_candidate_files( shawesome_robots_txt_host( $site_id ) );
	if ( ! shawesome_robots_txt_serves_own( $site_id ) || '' === trim( shawesome_robots_txt_get_db_content( $site_id ) ) || array_filter( $files, 'is_file' ) || ! shawesome_robots_txt_can_write( shawesome_robots_txt_dir() ) ) {
		return '';
	}

	return reset( $files );
}

/**
 * Physical robots.txt to freeze the live robots.txt in. Only offered on a
 * single site at the root of its host, if no physical robots.txt exists,
 * the web root is writable and the live robots.txt does not block all
 * crawlers ("Blocking" mode or hidden from search engines).
 *
 * @param int $site_id Site ID.
 * @return string Absolute file path, '' if not offered.
 */
function shawesome_robots_txt_physical_target( $site_id ) {
	$file = shawesome_robots_txt_physical_file();
	if ( is_multisite() || ! shawesome_robots_txt_serves_own( $site_id ) || 'block' === shawesome_robots_txt_mode( $site_id ) || ! shawesome_robots_txt_is_public( $site_id ) || is_file( $file ) || ! shawesome_robots_txt_can_write( dirname( $file ) ) ) {
		return '';
	}

	return $file;
}

/**
 * Write a site's saved rules as its override file, or (with "physical")
 * the live robots.txt as a physical robots.txt in the web root. Never
 * overwrites a file; nothing is written if the live request fails.
 */
function shawesome_robots_txt_write_file() {
	shawesome_robots_txt_check_cap();
	$site_id = shawesome_robots_txt_posted_site_id();
	check_admin_referer( 'shawesome_robots_txt_write_' . $site_id );

	$physical = ! empty( $_POST['physical'] );
	$file     = $physical ? shawesome_robots_txt_physical_target( $site_id ) : shawesome_robots_txt_override_target( $site_id );
	$content  = null;
	if ( '' !== $file && $physical ) {
		$fetched = shawesome_robots_txt_fetch( $site_id );
		// A redirect to another host would freeze the robots.txt of that host.
		$content = '' === $fetched['redirect'] ? $fetched['body'] : null;
	} elseif ( '' !== $file ) {
		$content = shawesome_robots_txt_get_db_content( $site_id );
	}

	global $wp_filesystem;
	if ( null === $content || ! WP_Filesystem() || $wp_filesystem->exists( $file ) || ! $wp_filesystem->put_contents( $file, $content, FS_CHMOD_FILE ) ) {
		shawesome_robots_txt_redirect_to_site( $site_id, 'write-failed' );
	}

	if ( ! $physical ) {
		// The new file is meant to be delivered.
		shawesome_robots_txt_set_site_option( $site_id, SHAWESOME_ROBOTS_TXT_IGNORE_FILE_OPTION, '' );
		shawesome_robots_txt_report_files( $site_id );
	}
	shawesome_robots_txt_redirect_to_site( $site_id, $physical ? 'physical-written' : 'override-written' );
}
add_action( 'admin_post_shawesome_robots_txt_write', 'shawesome_robots_txt_write_file' );

/**
 * Delete a site's override file, so that its database rules are delivered
 * again.
 */
function shawesome_robots_txt_delete_file() {
	shawesome_robots_txt_check_cap();
	$site_id = shawesome_robots_txt_posted_site_id();
	check_admin_referer( 'shawesome_robots_txt_delete_' . $site_id );

	// A site with a path shares the file of its host.
	$file = shawesome_robots_txt_serves_own( $site_id ) ? shawesome_robots_txt_find_file( shawesome_robots_txt_host( $site_id ) ) : null;

	global $wp_filesystem;
	if ( null === $file || ! shawesome_robots_txt_can_write( dirname( $file ) ) || ! WP_Filesystem() || ! $wp_filesystem->delete( $file ) ) {
		shawesome_robots_txt_redirect_to_site( $site_id, 'delete-failed' );
	}

	shawesome_robots_txt_report_files( $site_id );
	shawesome_robots_txt_redirect_to_site( $site_id, 'deleted' );
}
add_action( 'admin_post_shawesome_robots_txt_delete', 'shawesome_robots_txt_delete_file' );

/**
 * Render the settings page: in a network the overview or, with ?site=ID,
 * the editor of one site; on a single site settings and editor.
 */
function shawesome_robots_txt_render_page() {
	if ( ! current_user_can( shawesome_robots_txt_capability() ) ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
	$site    = is_multisite() && isset( $_GET['site'] ) ? get_site( absint( $_GET['site'] ) ) : null;
	$updated = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : '';
	$renamed = isset( $_GET['renamed'] ) ? sanitize_text_field( wp_unslash( $_GET['renamed'] ) ) : '';
	$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
	// phpcs:enable

	$tabs = shawesome_robots_txt_tabs();
	if ( ! isset( $tabs[ $tab ] ) || $site ) {
		$tab = 'robots';
	}

	echo '<div class="wrap">';
	shawesome_robots_txt_render_title();

	echo '<nav class="nav-tab-wrapper">';
	foreach ( $tabs as $slug => $label ) {
		printf(
			'<a href="%s" class="%s"%s>%s</a>',
			esc_url( shawesome_robots_txt_page_url( 'robots' === $slug ? array() : array( 'tab' => $slug ) ) ),
			esc_attr( $slug === $tab ? 'nav-tab nav-tab-active' : 'nav-tab' ),
			$slug === $tab ? ' aria-current="page"' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed string.
			esc_html( $label )
		);
	}
	echo '</nav>';

	shawesome_robots_txt_render_result( $updated, $renamed );

	if ( 'settings' === $tab ) {
		shawesome_robots_txt_render_settings( $updated );
	} elseif ( 'faq' === $tab ) {
		shawesome_robots_txt_render_faq();
	} elseif ( $site ) {
		shawesome_robots_txt_render_editor( (int) $site->blog_id, $updated );
	} else {
		$sites = is_multisite() ? shawesome_robots_txt_network_sites() : null;
		shawesome_robots_txt_render_warnings( $sites );

		if ( null !== $sites ) {
			shawesome_robots_txt_render_sites( $sites );
		} else {
			shawesome_robots_txt_render_editor( get_current_blog_id(), $updated );
		}
	}

	echo '</div>';
}

/**
 * Render the title of the page with the version.
 */
function shawesome_robots_txt_render_title() {
	// Same text as the plugin name in the header, so it shares its translation.
	echo '<h1>' . esc_html__( 'shawesome robots.txt – Per-Site Rules for Single Sites and Multisite', 'shawesome-robots-txt' ) . '</h1>';
	/* translators: %s: version number of the plugin */
	echo '<p class="shrt-version">' . esc_html( sprintf( __( 'Version %s', 'shawesome-robots-txt' ), SHAWESOME_ROBOTS_TXT_VERSION ) ) . '</p>';
}

/**
 * Render the page in the admin of a network site: the editor of the site
 * (all of it for super admins, the rules text for its administrators if the
 * settings allow it) or a notice who manages its robots.txt.
 */
function shawesome_robots_txt_render_site_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$site_id  = get_current_blog_id();
	$access   = shawesome_robots_txt_access( $site_id );
	$settings = shawesome_robots_txt_get_settings();
	$updated  = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

	echo '<div class="wrap">';
	shawesome_robots_txt_render_title();
	shawesome_robots_txt_render_result( $updated, '' );

	if ( '' !== $access ) {
		shawesome_robots_txt_render_editor( $site_id, $updated, true );
	} elseif ( ! shawesome_robots_txt_serves_own( $site_id ) ) {
		shawesome_robots_txt_notice(
			sprintf(
				/* translators: %s: URL of the robots.txt at the root of the host */
				esc_html__( 'Crawlers only request the robots.txt at the root of the host, so %s applies to this site as well.', 'shawesome-robots-txt' ),
				'<code>' . esc_html( set_url_scheme( 'http://' . shawesome_robots_txt_host( $site_id ) . '/robots.txt' ) ) . '</code>'
			) . ' ' . ( $settings['site_admins']
				? esc_html__( 'It is managed in the admin of the site at that address.', 'shawesome-robots-txt' )
				: esc_html__( 'It is managed by the network administrator.', 'shawesome-robots-txt' ) ),
			'info',
			true
		);
	} else {
		shawesome_robots_txt_notice( esc_html__( 'The robots.txt of this site is managed by the network administrator.', 'shawesome-robots-txt' ), 'info', true );
		echo '<p><a class="button" href="' . esc_url( get_home_url( $site_id, 'robots.txt' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open live robots.txt', 'shawesome-robots-txt' ) . ' <span aria-hidden="true">&#8599;</span><span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'shawesome-robots-txt' ) . '</span></a></p>';
	}

	echo '</div>';
}

/**
 * Render a notice.
 *
 * @param string $message Message, may contain <code>.
 * @param string $type    'success', 'info', 'warning' or 'error'.
 * @param bool   $inline  Whether the notice stays in place (not moved below the heading).
 */
function shawesome_robots_txt_notice( $message, $type = 'success', $inline = false ) {
	printf(
		'<div class="notice notice-%s%s"><p>%s</p></div>',
		esc_attr( $type ),
		$inline ? ' inline' : ' is-dismissible',
		wp_kses( $message, array( 'code' => array() ) )
	);
}

/**
 * Render the result of the last action.
 *
 * @param string $updated Result of the last action.
 * @param string $renamed New name of the physical robots.txt, if renamed.
 */
function shawesome_robots_txt_render_result( $updated, $renamed ) {
	/* translators: %s: new file name of the physical robots.txt */
	$renamed_text = sprintf( esc_html__( 'The physical robots.txt was renamed to %s.', 'shawesome-robots-txt' ), '<code>' . esc_html( $renamed ) . '</code>' );

	$messages = array(
		'settings'         => array( esc_html__( 'Settings saved.', 'shawesome-robots-txt' ), 'success' ),
		'site'             => array( esc_html__( 'robots.txt saved.', 'shawesome-robots-txt' ), 'success' ),
		'imported'         => array( esc_html__( 'File copied into the database. Delete the file to make the database content active.', 'shawesome-robots-txt' ), 'success' ),
		'import-failed'    => array( esc_html__( 'The file could not be read.', 'shawesome-robots-txt' ), 'error' ),
		'renamed'          => array( $renamed_text, 'success' ),
		'copied-renamed'   => array( $renamed_text . ' ' . esc_html__( 'Its content is now stored in the database.', 'shawesome-robots-txt' ), 'success' ),
		'rename-failed'    => array( esc_html__( 'The physical robots.txt could not be renamed. Rename or delete it via FTP or your hosting panel.', 'shawesome-robots-txt' ), 'error' ),
		'override-written' => array( esc_html__( 'Override file written. It is now delivered instead of your database rules.', 'shawesome-robots-txt' ), 'success' ),
		'physical-written' => array( esc_html__( 'robots.txt written to the web root. From now on the web server delivers it; mode, options and sitemap of this plugin no longer apply.', 'shawesome-robots-txt' ), 'success' ),
		'write-failed'     => array( esc_html__( 'The file was not written. It may exist already, or the live robots.txt could not be loaded.', 'shawesome-robots-txt' ), 'error' ),
		'deleted'          => array( esc_html__( 'Override file removed.', 'shawesome-robots-txt' ), 'success' ),
		'delete-failed'    => array( esc_html__( 'The override file could not be removed. Delete it via FTP or your hosting panel.', 'shawesome-robots-txt' ), 'error' ),
	);

	if ( isset( $messages[ $updated ] ) ) {
		shawesome_robots_txt_notice( $messages[ $updated ][0], $messages[ $updated ][1] );
	}
}

/**
 * Render warnings about the installation: a physical robots.txt, a single
 * site with a path in its home URL, SEO plugins in "Base" mode.
 *
 * @param array[]|null $sites Sites of the network (shawesome_robots_txt_network_sites()), null on a single site.
 */
function shawesome_robots_txt_render_warnings( $sites = null ) {
	if ( ! is_multisite() && ! shawesome_robots_txt_serves_own( get_current_blog_id() ) ) {
		shawesome_robots_txt_notice(
			sprintf(
				/* translators: %s: URL of the robots.txt at the root of the host */
				esc_html__( 'The address of this site contains a path. Crawlers only request the robots.txt at the root of the host (%s), which WordPress cannot deliver here, so the plugin does nothing.', 'shawesome-robots-txt' ),
				'<code>' . esc_html( set_url_scheme( 'http://' . shawesome_robots_txt_host( get_current_blog_id() ) . '/robots.txt' ) ) . '</code>'
			),
			'error',
			true
		);
	}

	shawesome_robots_txt_render_physical();

	$sites = null === $sites ? array( array( 'facts' => shawesome_robots_txt_site_facts( get_current_blog_id() ) ) ) : $sites;
	$count = 0;
	foreach ( $sites as $site ) {
		if ( 'base' === shawesome_robots_txt_effective_mode( $site['facts']['mode'] ) && shawesome_robots_txt_active_seo_plugins( $site['facts'] ) ) {
			++$count;
		}
	}

	// Each user can hide this notice; it then stays hidden.
	if ( $count && ! get_user_meta( get_current_user_id(), 'shawesome_robots_txt_dismissed', true ) ) :
		?>
		<div class="shrt-notice">
			<div>
				<?php /* translators: %d: number of sites */ ?>
				<strong><?php echo esc_html( sprintf( _n( '%d site uses "Base" mode with an SEO plugin', '%d sites use "Base" mode with an SEO plugin', $count, 'shawesome-robots-txt' ), $count ) ); ?></strong>
				<span><?php esc_html_e( 'Yoast SEO removes the WordPress default rules and appends its own; All in One SEO rebuilds the robots.txt and drops comments and Sitemap lines. Switch to "Exact" to deliver your rules unchanged.', 'shawesome-robots-txt' ); ?></span>
			</div>
			<button type="button" class="shrt-notice__dismiss" data-shrt-dismiss><span aria-hidden="true">&times;</span><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'shawesome-robots-txt' ); ?></span></button>
		</div>
		<?php
	endif;
}

/**
 * Render the warning about a physical robots.txt with its content, a link
 * and the buttons to rename it.
 */
function shawesome_robots_txt_render_physical() {
	$file = shawesome_robots_txt_physical_file();
	if ( ! is_file( $file ) ) {
		return;
	}

	$content = shawesome_robots_txt_read_file( $file );
	?>
	<div class="notice notice-warning inline">
		<p>
			<?php
			printf(
				/* translators: %s: path of the physical robots.txt file */
				esc_html__( 'A physical robots.txt exists at %s. The web server delivers it directly, so WordPress and this plugin are never asked.', 'shawesome-robots-txt' ),
				'<code>' . esc_html( $file ) . '</code>'
			);
			?>
			<a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View it', 'shawesome-robots-txt' ); ?></a>
		</p>
		<?php if ( null !== $content ) : ?>
			<textarea class="large-text code" rows="8" readonly><?php echo esc_textarea( $content ); ?></textarea>
		<?php endif; ?>
		<?php if ( shawesome_robots_txt_can_rename_physical() ) : ?>
			<p><?php esc_html_e( 'Rename it to use the robots.txt of this plugin. The renamed file stays in the web root and can be restored at any time.', 'shawesome-robots-txt' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php shawesome_robots_txt_form_fields( 'physical', 'shawesome_robots_txt_physical' ); ?>
				<p>
					<?php if ( null !== $content ) : ?>
						<button type="submit" name="copy" value="1" class="button button-primary"><?php echo esc_html( is_multisite() ? __( 'Copy into the editor of the main site and rename', 'shawesome-robots-txt' ) : __( 'Copy into the editor and rename', 'shawesome-robots-txt' ) ); ?></button>
					<?php endif; ?>
					<button type="submit" class="button"><?php esc_html_e( 'Rename to _old-robots.txt', 'shawesome-robots-txt' ); ?></button>
				</p>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'WordPress cannot rename it on this server. Rename or delete it via FTP or your hosting panel.', 'shawesome-robots-txt' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Number of sites that follow the default mode, out of all sites that serve
 * their own robots.txt (only for those the mode matters). Sites that have not
 * reported yet count as following the default mode.
 *
 * @return array{0: int, 1: int, 2: int} Sites following the default mode, sites that serve their own robots.txt, sites
 *                                       among them that have not reported yet.
 */
function shawesome_robots_txt_default_mode_sites() {
	$counts = array( 0, 0, 0 );
	foreach ( shawesome_robots_txt_network_sites() as $site ) {
		if ( $site['facts']['own'] ) {
			$counts[0] += '' === $site['facts']['mode'] ? 1 : 0;
			++$counts[1];
			$counts[2] += $site['reported'] ? 0 : 1;
		}
	}

	return $counts;
}

/**
 * Render the settings: default mode as cards (networks), behaviour as switches, and a
 * bar to save.
 *
 * @param string $updated Result of the last action.
 */
function shawesome_robots_txt_render_settings( $updated = '' ) {
	$settings = shawesome_robots_txt_get_settings();
	$modes    = array(
		'base'  => array(
			'desc'   => __( 'Your rules replace the WordPress default. SEO plugins may add their rules and sitemap.', 'shawesome-robots-txt' ),
			'rec'    => true,
			'points' => array(
				array( true, __( 'Works with Yoast SEO, All in One SEO …', 'shawesome-robots-txt' ) ),
				array( true, __( 'Duplicate Sitemap lines are removed', 'shawesome-robots-txt' ) ),
			),
		),
		'exact' => array(
			'desc'   => __( 'Your robots.txt is delivered as is. SEO plugins cannot change it.', 'shawesome-robots-txt' ),
			'rec'    => false,
			'points' => array(
				array( true, __( 'Full control over the output', 'shawesome-robots-txt' ) ),
				array( false, __( 'Sites without own rules keep the robots.txt of WordPress and the SEO plugins', 'shawesome-robots-txt' ) ),
			),
		),
		'block' => array(
			'desc'   => __( 'All crawlers are blocked from all paths. Rules and options of the sites are kept, but not delivered.', 'shawesome-robots-txt' ),
			'rec'    => false,
			'points' => array(
				array( true, __( 'For staging and development sites', 'shawesome-robots-txt' ) ),
				array( false, __( 'Not for live sites: they disappear from search engines', 'shawesome-robots-txt' ) ),
			),
		),
	);
	// On a single site the mode is chosen in the editor only.
	$sites = is_multisite() ? shawesome_robots_txt_default_mode_sites() : null;
	// Changing the default mode asks first if it switches more than one site.
	$confirm = $sites && $sites[0] > 1
		/* translators: 1: number of sites, 2: name of the new mode (the script fills it in) */
		? sprintf( _n( 'Switch %1$s site to "%2$s"?', 'Switch %1$s sites to "%2$s"?', $sites[0], 'shawesome-robots-txt' ), number_format_i18n( $sites[0] ), '%s' )
		: '';
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="shrt-settings shrt-dirty" data-confirm-sites="<?php echo esc_attr( $confirm ); ?>">
		<?php shawesome_robots_txt_form_fields( 'save', 'shawesome_robots_txt_save' ); ?>

		<?php if ( $sites ) : ?>
		<section class="shrt-card">
			<header class="shrt-card__head">
				<div class="shrt-card__title">
					<h2><?php esc_html_e( 'Default mode', 'shawesome-robots-txt' ); ?></h2>
					<span>
						<?php esc_html_e( 'Used by every site that does not set its own mode in the editor.', 'shawesome-robots-txt' ); ?>
						<?php /* translators: 1: number of sites following the default mode, 2: number of sites that serve their own robots.txt */ ?>
						<?php echo esc_html( sprintf( _n( 'Used by %1$s of %2$s site.', 'Used by %1$s of %2$s sites.', $sites[1], 'shawesome-robots-txt' ), number_format_i18n( $sites[0] ), number_format_i18n( $sites[1] ) ) ); ?>
						<?php if ( $sites[2] ) : ?>
							<?php /* translators: %s: number of sites */ ?>
							<?php echo esc_html( sprintf( _n( '%s of them has not been checked yet; its mode is assumed to be the default.', '%s of them have not been checked yet; their mode is assumed to be the default.', $sites[2], 'shawesome-robots-txt' ), number_format_i18n( $sites[2] ) ) ); ?>
						<?php endif; ?>
					</span>
				</div>
			</header>
			<fieldset class="shrt-modes shrt-modes--wide">
				<legend class="screen-reader-text"><?php esc_html_e( 'Default mode', 'shawesome-robots-txt' ); ?></legend>
				<?php foreach ( $modes as $value => $mode ) : ?>
					<label class="shrt-mode<?php echo 'block' === $value ? ' shrt-mode--block' : ''; ?>">
						<span class="shrt-mode__title">
							<input type="radio" name="mode" value="<?php echo esc_attr( $value ); ?>" data-label="<?php echo esc_attr( shawesome_robots_txt_mode_label( $value ) ); ?>" <?php checked( $settings['mode'], $value ); ?>>
							<?php echo esc_html( shawesome_robots_txt_mode_label( $value ) ); ?>
							<?php if ( $mode['rec'] ) : ?>
								<span class="shrt-tag"><?php esc_html_e( 'recommended', 'shawesome-robots-txt' ); ?></span>
							<?php endif; ?>
						</span>
						<span class="shrt-mode__desc"><?php echo esc_html( $mode['desc'] ); ?></span>
						<span class="shrt-points">
							<?php foreach ( $mode['points'] as $point ) : ?>
								<span class="<?php echo esc_attr( $point[0] ? 'is-yes' : 'is-no' ); ?>"><?php echo esc_html( $point[1] ); ?></span>
							<?php endforeach; ?>
						</span>
					</label>
				<?php endforeach; ?>
			</fieldset>
		</section>
		<?php endif; ?>

		<section class="shrt-card">
			<header class="shrt-card__head">
				<div class="shrt-card__title"><h2><?php esc_html_e( 'Behaviour', 'shawesome-robots-txt' ); ?></h2></div>
			</header>
			<div class="shrt-row">
				<div>
					<label for="shrt-respect-public" class="shrt-row__title"><?php esc_html_e( 'Block sites hidden from search engines', 'shawesome-robots-txt' ); ?></label>
					<p><?php esc_html_e( 'Sites set to "Discourage search engines from indexing this site" get "Blocking": all crawlers are blocked from all paths, whatever their mode. WordPress itself no longer blocks these sites in its robots.txt, and SEO plugins may even allow everything.', 'shawesome-robots-txt' ); ?></p>
				</div>
				<input type="checkbox" role="switch" class="shrt-switch-toggle" id="shrt-respect-public" name="respect_public" value="1" <?php checked( $settings['respect_public'] ); ?>>
			</div>
			<?php if ( is_multisite() && ! is_subdomain_install() ) : ?>
				<div class="shrt-row">
					<div>
						<label for="shrt-path-sites" class="shrt-row__title"><?php esc_html_e( 'Rules for sites with a path', 'shawesome-robots-txt' ); ?></label>
						<p><?php esc_html_e( 'Adds rules for sites whose address contains a path (example.com/blog/) to the robots.txt of their host, also in "Exact" mode: Disallow for sites hidden from search engines, Sitemap for public sites. The Disallow lines form a group for all crawlers, which crawlers with a group of their own do not read.', 'shawesome-robots-txt' ); ?></p>
					</div>
					<input type="hidden" name="path_sites_shown" value="1">
					<input type="checkbox" role="switch" class="shrt-switch-toggle" id="shrt-path-sites" name="path_sites" value="1" <?php checked( $settings['path_sites'] ); ?>>
				</div>
			<?php endif; ?>
			<?php if ( is_multisite() ) : ?>
				<div class="shrt-row">
					<div>
						<label for="shrt-site-admins" class="shrt-row__title"><?php esc_html_e( 'Site administrators edit their rules', 'shawesome-robots-txt' ); ?></label>
						<p><?php esc_html_e( 'Administrators of a site can edit the rules text of their own site in its admin. Mode, crawler options, override files and the other sites stay with the network administrators. Without this, they only see who manages the robots.txt.', 'shawesome-robots-txt' ); ?></p>
					</div>
					<input type="hidden" name="site_admins_shown" value="1">
					<input type="checkbox" role="switch" class="shrt-switch-toggle" id="shrt-site-admins" name="site_admins" value="1" <?php checked( $settings['site_admins'] ); ?>>
				</div>
			<?php endif; ?>
			<div class="shrt-row">
				<div>
					<label for="shrt-status-hours" class="shrt-row__title"><?php echo esc_html( is_multisite() ? __( 'Status outdated after', 'shawesome-robots-txt' ) : __( 'Re-check status after', 'shawesome-robots-txt' ) ); ?></label>
					<p><?php echo esc_html( is_multisite() ? __( 'After this time, the overview counts the status of a site as outdated. "Check outdated sites" checks these sites again; nothing is checked automatically.', 'shawesome-robots-txt' ) : __( 'Sitemaps, blocked crawlers and AI training are checked again when the overview is opened after this time. "Check again" works at any time.', 'shawesome-robots-txt' ) ); ?></p>
				</div>
				<span class="shrt-row__control">
					<input type="number" id="shrt-status-hours" name="status_hours" min="1" max="720" step="1" class="small-text" value="<?php echo esc_attr( (string) $settings['status_hours'] ); ?>">
					<?php esc_html_e( 'hours', 'shawesome-robots-txt' ); ?>
				</span>
			</div>
		</section>

		<div class="shrt-bar">
			<span class="shrt-bar__state"><?php echo esc_html( 'settings' === $updated ? __( 'Saved', 'shawesome-robots-txt' ) : __( 'No changes', 'shawesome-robots-txt' ) ); ?></span>
			<button type="button" class="button-link shrt-bar__discard" hidden><?php esc_html_e( 'Discard', 'shawesome-robots-txt' ); ?></button>
			<?php submit_button( __( 'Save settings', 'shawesome-robots-txt' ), 'primary', 'submit', false ); ?>
		</div>
	</form>
	<?php
}

/**
 * Render the editor of one site: a header with the status, cards for the
 * mode, the rules and the crawler options, the output (preview and live) and
 * a bar to save.
 *
 * Site administrators get only the rules text, the status and the output
 * (shawesome_robots_txt_access()).
 *
 * @param int    $site_id    Site ID.
 * @param string $updated    Result of the last action.
 * @param bool   $site_admin Whether the editor is shown in the admin of the site (networks).
 */
function shawesome_robots_txt_render_editor( $site_id, $updated = '', $site_admin = false ) {
	if ( ! shawesome_robots_txt_serves_own( $site_id ) ) {
		if ( is_multisite() ) {
			shawesome_robots_txt_render_served_by( $site_id );
		}
		return;
	}

	$full     = 'all' === shawesome_robots_txt_access( $site_id );
	$resolved = shawesome_robots_txt_resolve( $site_id );
	$on_disk  = shawesome_robots_txt_resolve( $site_id, false );
	$has_file = 'file' === $on_disk['source'];
	$ignored  = $has_file && 'file' !== $resolved['source'];
	$settings = shawesome_robots_txt_get_settings();
	$mode     = shawesome_robots_txt_mode( $site_id );
	$facts    = shawesome_robots_txt_site_facts( $site_id );
	$seo      = shawesome_robots_txt_active_seo_plugins( $facts );
	$hidden   = shawesome_robots_txt_hidden_blocked( $site_id );
	// The live robots.txt is loaded by the script, so the page does not wait for it.
	$status = shawesome_robots_txt_get_status( $site_id );

	if ( $hidden ) {
		shawesome_robots_txt_notice( esc_html__( 'This site is set to "Discourage search engines", so all crawlers are blocked from all paths ("Blocking"), whatever the mode below. This can be changed in the settings.', 'shawesome-robots-txt' ), 'warning', true );
	}

	// Yoast SEO removes this block wherever it is (same pattern as in its robots.txt integration).
	$yoast_block = '`User-agent: \*[\r\n]+Disallow: /wp-admin/[\r\n]+Allow: /wp-admin/admin-ajax\.php[\r\n]+`';
	if ( 'base' === $mode && in_array( 'Yoast SEO', $seo, true ) && preg_match( $yoast_block, (string) $resolved['content'] . "\n" ) ) {
		shawesome_robots_txt_notice( esc_html__( 'In "Base" mode, Yoast SEO removes the lines "User-agent: *", "Disallow: /wp-admin/" and "Allow: /wp-admin/admin-ajax.php" when they appear in this order. Put the Allow line first (crawlers do not care about the order) or use "Exact" mode.', 'shawesome-robots-txt' ), 'warning', true );
	}

	$db_content = shawesome_robots_txt_get_db_content( $site_id );

	if ( 'file' === $resolved['source'] ) :
		shawesome_robots_txt_notice(
			sprintf(
				'' === $resolved['content']
					/* translators: %s: file path */
					? esc_html__( 'This site is overridden by the empty file %s, so the robots.txt generated by WordPress and SEO plugins is delivered. Your rules below are only used once the file is removed.', 'shawesome-robots-txt' )
					/* translators: %s: file path */
					: esc_html__( 'This site is overridden by the file %s. The file is delivered; your rules below are only used once the file is removed.', 'shawesome-robots-txt' ),
				'<code>' . esc_html( $resolved['file'] ) . '</code>'
			),
			'info',
			true
		);
	endif;

	if ( $ignored ) {
		shawesome_robots_txt_notice(
			sprintf(
				/* translators: %s: file path */
				esc_html__( 'The override file %s is ignored for this site, so your rules below are delivered. Turn off "Ignore the override file" to deliver the file again.', 'shawesome-robots-txt' ),
				'<code>' . esc_html( $on_disk['file'] ) . '</code>'
			),
			'info',
			true
		);
	}

	// On a single site the editor sets the mode itself, without "Default".
	$site_mode = is_multisite() ? shawesome_robots_txt_site_mode( $site_id ) : $mode;
	$rules     = shawesome_robots_txt_site_rules( $site_id );
	$modes     = array(
		'base'  => array( shawesome_robots_txt_mode_label( 'base' ), __( 'Your rules replace the WordPress default; SEO plugins may still change them.', 'shawesome-robots-txt' ) ),
		'exact' => array( shawesome_robots_txt_mode_label( 'exact' ), __( 'Delivered exactly as written. SEO plugins cannot change it.', 'shawesome-robots-txt' ) ),
		'block' => array( shawesome_robots_txt_mode_label( 'block' ), __( 'Blocks all crawlers from all paths. Your rules and crawler options are kept, but not delivered. Not for live sites.', 'shawesome-robots-txt' ) ),
	);
	if ( is_multisite() ) {
		$modes = array(
			'' => array(
				__( 'Default', 'shawesome-robots-txt' ),
				/* translators: %s: name of the default mode */
				sprintf( __( 'Uses the "%s" mode from the settings.', 'shawesome-robots-txt' ), shawesome_robots_txt_mode_label( $settings['mode'] ) ),
			),
		) + $modes;
	}
	$woo_active = shawesome_robots_txt_plugin_active( $site_id, 'woocommerce/woocommerce.php' );

	$resource_lines = array();
	foreach ( array( 'css_js', 'images', 'pdfs' ) as $key ) {
		$resource_lines[ $key ] = shawesome_robots_txt_site_rule_lines_for( $key );
	}
	$file_content    = 'file' === $resolved['source'] ? $resolved['content'] : null;
	$file_switch     = $has_file ? $on_disk['content'] : null;
	$sitemap_url     = shawesome_robots_txt_sitemap_url( $site_id );
	$override_target = shawesome_robots_txt_override_target( $site_id );
	$physical_target = shawesome_robots_txt_physical_target( $site_id );
	$can_import      = 'file' === $resolved['source'] && '' !== $resolved['content'];
	$can_delete      = $has_file && shawesome_robots_txt_can_write( dirname( $on_disk['file'] ) );
	$data            = array(
		// Without the mode cards the script uses this mode.
		'defaultMode' => $full ? $settings['mode'] : $mode,
		'seo'         => wp_sprintf( '%l', $seo ),
		// Content of the override file, also while it is ignored (the switch can be turned off before saving).
		'file'        => $file_switch,
		'physical'    => shawesome_robots_txt_has_physical(),
		'hidden'      => $hidden,
		'paths'       => $settings['path_sites'] ? shawesome_robots_txt_path_rules( shawesome_robots_txt_host( $site_id ) ) : '',
		// Block of the stored options; the script asks for a new one when they change.
		'added'       => shawesome_robots_txt_added_block( $site_id, null === $file_content ? $db_content : $file_content ),
		'saved'       => 'site' === $updated,
	);
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="shrt-editor shrt-dirty" data-shrt="<?php echo esc_attr( wp_json_encode( $data ) ); ?>">
		<?php shawesome_robots_txt_form_fields( 'save_site', 'shawesome_robots_txt_save_site_' . $site_id ); ?>
		<input type="hidden" name="site_id" value="<?php echo esc_attr( (string) $site_id ); ?>">
		<?php if ( $site_admin ) : ?>
			<input type="hidden" name="site_admin" value="1">
		<?php endif; ?>

		<div class="shrt-card shrt-head">
			<div class="shrt-head__site">
				<?php if ( is_multisite() && $full ) : ?>
					<a href="<?php echo esc_url( shawesome_robots_txt_page_url() ); ?>">&larr; <?php esc_html_e( 'All sites', 'shawesome-robots-txt' ); ?></a>
				<?php endif; ?>
				<h2><?php echo esc_html( shawesome_robots_txt_host( $site_id ) ); ?></h2>
			</div>
			<div class="shrt-head__actions">
				<div class="shrt-head__status" data-shrt-status="<?php echo esc_attr( (string) $site_id ); ?>" data-shrt-format="pills">
					<?php echo shawesome_robots_txt_status_html( shawesome_robots_txt_status_items( $facts, $status ), $status, 'pills' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shawesome_robots_txt_status_html(). ?>
				</div>
				<a class="button" href="<?php echo esc_url( get_home_url( $site_id, 'robots.txt' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open live robots.txt', 'shawesome-robots-txt' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'shawesome-robots-txt' ); ?></span></a>
			</div>
		</div>

		<div class="shrt-layout">
			<div class="shrt-main">
				<?php if ( $full ) : ?>
				<section class="shrt-card">
					<header class="shrt-card__head">
						<div class="shrt-card__title">
							<h3>1 &middot; <?php esc_html_e( 'Mode', 'shawesome-robots-txt' ); ?></h3>
							<span><?php esc_html_e( 'How your rules are combined with WordPress and SEO plugins.', 'shawesome-robots-txt' ); ?></span>
						</div>
					</header>
					<fieldset class="shrt-modes">
						<legend class="screen-reader-text"><?php esc_html_e( 'Mode', 'shawesome-robots-txt' ); ?></legend>
						<?php foreach ( $modes as $value => $texts ) : ?>
							<label class="shrt-mode<?php echo 'block' === $value ? ' shrt-mode--block' : ''; ?>">
								<span class="shrt-mode__title"><input type="radio" name="site_mode" value="<?php echo esc_attr( $value ); ?>" <?php checked( $site_mode, $value ); ?>> <?php echo esc_html( $texts[0] ); ?></span>
								<span class="shrt-mode__desc"><?php echo esc_html( $texts[1] ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</section>
				<?php endif; ?>

				<p class="shrt-blocked-note"<?php echo 'block' === $mode || $hidden ? '' : ' hidden'; ?>><?php esc_html_e( '"Blocking" mode: all crawlers are blocked from all paths. The options below are kept, but not delivered.', 'shawesome-robots-txt' ); ?></p>
				<div class="shrt-blockable"<?php echo 'block' === $mode || $hidden ? ' inert' : ''; ?>>
				<section class="shrt-card">
					<?php if ( 'file' === $resolved['source'] ) : ?>
						<?php // Read-only while a file exists: the form sends no content, saving keeps the database rules. ?>
						<header class="shrt-card__head">
							<div class="shrt-card__title">
								<h3><?php echo $full ? '2 &middot; ' : ''; ?><?php esc_html_e( 'Your rules', 'shawesome-robots-txt' ); ?></h3>
								<span><?php echo esc_html( $full ? __( 'Read-only while an override file exists. Mode and options can still be changed.', 'shawesome-robots-txt' ) : __( 'Read-only while an override file exists.', 'shawesome-robots-txt' ) ); ?></span>
							</div>
							<div class="shrt-card__actions">
								<div class="shrt-switch" role="group" aria-label="<?php esc_attr_e( 'Your rules', 'shawesome-robots-txt' ); ?>">
									<button type="button" data-shrt-tab="file" aria-pressed="true"><?php esc_html_e( 'Override file (delivered)', 'shawesome-robots-txt' ); ?></button>
									<button type="button" data-shrt-tab="db" aria-pressed="false"><?php esc_html_e( 'Your database rules (not delivered)', 'shawesome-robots-txt' ); ?></button>
								</div>
							</div>
						</header>
						<textarea class="shrt-rules" data-shrt-panel="file" readonly aria-label="<?php esc_attr_e( 'Override file (delivered)', 'shawesome-robots-txt' ); ?>" placeholder="<?php esc_attr_e( '# Empty – the robots.txt generated by WordPress and SEO plugins is used.', 'shawesome-robots-txt' ); ?>"><?php echo esc_textarea( $resolved['content'] ); ?></textarea>
						<textarea class="shrt-rules" data-shrt-panel="db" readonly hidden aria-label="<?php esc_attr_e( 'Your database rules (not delivered)', 'shawesome-robots-txt' ); ?>" placeholder="<?php esc_attr_e( '# Empty – the robots.txt generated by WordPress and SEO plugins is used.', 'shawesome-robots-txt' ); ?>"><?php echo esc_textarea( $db_content ); ?></textarea>
					<?php else : ?>
						<header class="shrt-card__head">
							<div class="shrt-card__title">
								<h3><?php echo $full ? '2 &middot; ' : ''; ?><label for="shrt-content"><?php esc_html_e( 'Your rules', 'shawesome-robots-txt' ); ?></label></h3>
								<span><?php esc_html_e( 'Leave empty to keep the robots.txt generated by WordPress and SEO plugins.', 'shawesome-robots-txt' ); ?></span>
							</div>
							<div class="shrt-card__actions">
								<button type="button" class="button button-small" aria-controls="shrt-content" data-shrt-insert="replace" data-text="<?php echo esc_attr( shawesome_robots_txt_example_rules( $site_id ) ); ?>" data-confirm="<?php esc_attr_e( 'Replace the current content with the example rules?', 'shawesome-robots-txt' ); ?>">+ <?php esc_html_e( 'Example rules', 'shawesome-robots-txt' ); ?></button>
							</div>
						</header>
						<textarea id="shrt-content" name="content" class="shrt-rules" spellcheck="false" placeholder="<?php echo esc_attr( shawesome_robots_txt_example_rules( $site_id ) ); ?>"><?php echo esc_textarea( $db_content ); ?></textarea>
					<?php endif; ?>
					<?php if ( $has_file && $full ) : ?>
						<div class="shrt-option">
							<input type="hidden" name="ignore_file_shown" value="1">
							<input type="checkbox" id="shrt-ignore-file" name="ignore_file" value="1" <?php checked( $ignored ); ?>>
							<div>
								<label for="shrt-ignore-file" class="shrt-option__title"><?php esc_html_e( 'Ignore the override file', 'shawesome-robots-txt' ); ?></label>
								<p><?php esc_html_e( 'Deliver your rules from the database instead of the file, e.g. while a deployment cannot remove it. Stays on if the file is deployed again.', 'shawesome-robots-txt' ); ?></p>
							</div>
						</div>
					<?php endif; ?>
				</section>

				<?php if ( $full ) : ?>
				<section class="shrt-card">
					<header class="shrt-card__head">
						<div class="shrt-card__title">
							<h3>3 &middot; <?php esc_html_e( 'Crawlers', 'shawesome-robots-txt' ); ?></h3>
							<span><?php echo wp_kses( __( 'Checked crawlers are blocked. They get a group of their own at the end of the robots.txt, in both modes. The Crawl-delay goes into the <code>User-agent: *</code> group.', 'shawesome-robots-txt' ), array( 'code' => array() ) ); ?></span>
						</div>
					</header>

					<details class="shrt-group"<?php echo $rules['crawl_delay'] ? ' open' : ''; ?>>
						<summary>
							<span class="shrt-group__text"><strong><?php esc_html_e( 'Crawl rate', 'shawesome-robots-txt' ); ?></strong><span><?php esc_html_e( 'Ask crawlers to wait between requests.', 'shawesome-robots-txt' ); ?></span></span>
							<?php /* translators: %d: seconds */ ?>
							<span class="shrt-badge<?php echo $rules['crawl_delay'] ? ' is-active' : ''; ?>" data-shrt-summary="rate"><?php echo esc_html( $rules['crawl_delay'] ? sprintf( __( '%d s delay', 'shawesome-robots-txt' ), $rules['crawl_delay'] ) : __( 'No limit', 'shawesome-robots-txt' ) ); ?></span>
						</summary>
						<div class="shrt-option">
							<input type="checkbox" id="shrt-crawl-delay-on" name="crawl_delay_on" value="1" <?php checked( $rules['crawl_delay'] > 0 ); ?>>
							<div>
								<label for="shrt-crawl-delay-on" class="shrt-option__title"><?php esc_html_e( 'Crawl-delay', 'shawesome-robots-txt' ); ?></label>
								<input type="number" name="crawl_delay" min="1" max="60" step="1" class="small-text" value="<?php echo esc_attr( (string) ( $rules['crawl_delay'] ? $rules['crawl_delay'] : 10 ) ); ?>" aria-label="<?php esc_attr_e( 'Crawl-delay in seconds', 'shawesome-robots-txt' ); ?>"<?php disabled( 0, $rules['crawl_delay'] ); ?>>
								<?php esc_html_e( 'seconds', 'shawesome-robots-txt' ); ?>
								<p><?php esc_html_e( 'Ignored by Google; followed by Bing and Yandex, for example.', 'shawesome-robots-txt' ); ?></p>
							</div>
						</div>
					</details>

					<?php
					shawesome_robots_txt_render_bot_group(
						__( 'AI crawlers', 'shawesome-robots-txt' ),
						__( 'Crawlers of AI companies.', 'shawesome-robots-txt' ),
						array(
							'ai_training' => array( __( 'Training', 'shawesome-robots-txt' ), __( 'Collect content to train AI models. Blocking them does not affect search engines.', 'shawesome-robots-txt' ) ),
							'ai_search'   => array( __( 'AI search', 'shawesome-robots-txt' ), __( 'Find content for answers with sources in AI search. Blocked, the site does not appear there.', 'shawesome-robots-txt' ) ),
							'ai_user'     => array( __( 'Requests on behalf of users', 'shawesome-robots-txt' ), __( 'Fetch a page when a user asks for it. Some of them, such as Perplexity-User and meta-externalfetcher, may ignore robots.txt.', 'shawesome-robots-txt' ) ),
						),
						$rules
					);
					shawesome_robots_txt_render_bot_group(
						__( 'SEO tools', 'shawesome-robots-txt' ),
						__( 'Crawlers of SEO tools that analyze links and content. Your own audits with these tools stop working as well.', 'shawesome-robots-txt' ),
						array( 'seo' => array( '', '' ) ),
						$rules
					);
					shawesome_robots_txt_render_bot_group(
						__( 'Web archives', 'shawesome-robots-txt' ),
						__( 'Crawlers that save copies of pages. The Internet Archive does not promise to follow robots.txt in every case.', 'shawesome-robots-txt' ),
						array( 'archive' => array( '', '' ) ),
						$rules
					);
					shawesome_robots_txt_render_bot_group(
						__( 'Social media', 'shawesome-robots-txt' ),
						__( 'Crawlers that build link previews (title, image, description) when your pages are shared. Blocked, shared links look plain or broken.', 'shawesome-robots-txt' ),
						array( 'social' => array( '', '' ) ),
						$rules,
						true
					);
					shawesome_robots_txt_render_bot_group(
						__( 'Search engines', 'shawesome-robots-txt' ),
						__( 'Blocked, the site disappears from the results of that search engine. To keep a site out of all search engines, use "Discourage search engines from indexing this site" in the reading settings of WordPress instead.', 'shawesome-robots-txt' ),
						array( 'search' => array( '', '' ) ),
						$rules,
						true
					);
					?>
				</section>

				<section class="shrt-card">
					<header class="shrt-card__head">
						<div class="shrt-card__title">
							<h3>4 &middot; <?php esc_html_e( 'Paths and files', 'shawesome-robots-txt' ); ?></h3>
							<span><?php echo wp_kses( __( 'Checked paths and file types are blocked for all crawlers. Added at the end of the robots.txt as a <code>User-agent: *</code> group, in both modes; crawlers with a group of their own ignore it.', 'shawesome-robots-txt' ), array( 'code' => array() ) ); ?></span>
						</div>
					</header>

					<?php
					shawesome_robots_txt_render_path_group(
						'',
						__( 'Resources and assets', 'shawesome-robots-txt' ),
						__( 'File types crawlers may fetch. All are allowed unless checked.', 'shawesome-robots-txt' ),
						array(
							'css_js' => array( __( 'CSS and JavaScript', 'shawesome-robots-txt' ), __( 'Google needs these to render your pages and to check whether they work on mobile devices.', 'shawesome-robots-txt' ), 'not' ),
							'images' => array( __( 'Images', 'shawesome-robots-txt' ), __( 'Blocked, your images no longer appear in Google Images and other image searches.', 'shawesome-robots-txt' ), 'not' ),
							'pdfs'   => array( __( 'PDF files', 'shawesome-robots-txt' ), __( 'Blocked, PDF documents no longer appear in search results.', 'shawesome-robots-txt' ), '' ),
						),
						$resource_lines,
						array_keys( array_filter( array_intersect_key( $rules, $resource_lines ) ) )
					);
					shawesome_robots_txt_render_path_group(
						'cleanup',
						__( 'WordPress cleanup', 'shawesome-robots-txt' ),
						__( 'Pages without value in search results that waste crawl budget.', 'shawesome-robots-txt' ),
						array(
							'search'     => array( __( 'Internal search results', 'shawesome-robots-txt' ), __( 'Google recommends keeping search result pages out of the crawl.', 'shawesome-robots-txt' ), 'rec' ),
							'replytocom' => array( __( 'Reply links of comments', 'shawesome-robots-txt' ), __( 'Copies of a post for every comment reply (?replytocom=).', 'shawesome-robots-txt' ), 'rec' ),
							'feeds'      => array( __( 'Feeds of posts, archives and comments', 'shawesome-robots-txt' ), __( 'The main feed /feed/ stays open.', 'shawesome-robots-txt' ), '' ),
						),
						shawesome_robots_txt_cleanup_lines(),
						$rules['cleanup']
					);
					if ( $woo_active ) {
						shawesome_robots_txt_render_path_group(
							'woo',
							__( 'WooCommerce', 'shawesome-robots-txt' ),
							__( 'Shop pages that belong to a single visitor.', 'shawesome-robots-txt' ),
							array(
								'cart'        => array( __( 'Cart', 'shawesome-robots-txt' ), '', 'rec' ),
								'checkout'    => array( __( 'Checkout', 'shawesome-robots-txt' ), '', 'rec' ),
								'account'     => array( __( 'My account', 'shawesome-robots-txt' ), '', 'rec' ),
								'add_to_cart' => array( __( '"Add to cart" links', 'shawesome-robots-txt' ), __( 'Links with ?add-to-cart= create a new cart for every crawler request.', 'shawesome-robots-txt' ), 'rec' ),
								'uploads'     => array( __( 'Log and file folders', 'shawesome-robots-txt' ), __( 'Folders for logs and downloadable files in the uploads folder. Tells crawlers there is nothing to find; it does not protect the files.', 'shawesome-robots-txt' ), 'rec' ),
							),
							shawesome_robots_txt_woo_lines( $site_id ),
							$rules['woo']
						);
					}
					?>

					<details class="shrt-group"<?php echo $rules['no_sitemap'] ? ' open' : ''; ?>>
						<summary>
							<span class="shrt-group__text"><strong><?php esc_html_e( 'Sitemap', 'shawesome-robots-txt' ); ?></strong><span><?php esc_html_e( 'The sitemap of this site is linked at the end of the robots.txt unless checked.', 'shawesome-robots-txt' ); ?></span></span>
							<span class="shrt-badge" data-shrt-summary="sitemap"></span>
						</summary>
						<div class="shrt-option">
							<input type="checkbox" id="shrt-no-sitemap" name="no_sitemap" value="1" <?php checked( $rules['no_sitemap'] ); ?>>
							<div>
								<label for="shrt-no-sitemap" class="shrt-option__title"><?php esc_html_e( 'Do not add the sitemap', 'shawesome-robots-txt' ); ?></label>
								<?php if ( '' !== $sitemap_url ) : ?>
									<code><?php echo esc_html( $sitemap_url ); ?></code>
								<?php endif; ?>
								<p><?php esc_html_e( 'The sitemap of WordPress, or the one of Yoast SEO, Rank Math or All in One SEO while it replaces the WordPress sitemap. It is not added twice if the robots.txt already links it.', 'shawesome-robots-txt' ); ?></p>
							</div>
						</div>
					</details>
				</section>
				<?php endif; ?>
				</div>
			</div>

			<aside class="shrt-side">
				<section class="shrt-card">
					<header class="shrt-card__head shrt-card__head--row">
						<h3><?php esc_html_e( 'Output', 'shawesome-robots-txt' ); ?></h3>
						<div class="shrt-switch" role="group" aria-label="<?php esc_attr_e( 'Output', 'shawesome-robots-txt' ); ?>">
							<button type="button" data-shrt-view="preview" aria-pressed="true"><?php esc_html_e( 'Preview after save', 'shawesome-robots-txt' ); ?></button>
							<button type="button" data-shrt-view="live" aria-pressed="false"><?php esc_html_e( 'Currently live', 'shawesome-robots-txt' ); ?></button>
						</div>
					</header>
					<div class="shrt-output" aria-live="polite"></div>
					<p class="shrt-output__note" hidden></p>
				</section>

				<?php if ( $full ) : ?>
				<section class="shrt-card shrt-files">
					<header class="shrt-card__head">
						<h3><?php esc_html_e( 'Files', 'shawesome-robots-txt' ); ?></h3>
					</header>
					<div class="shrt-files__item">
						<button type="button" class="button" data-shrt-download disabled><?php esc_html_e( 'Download robots.txt', 'shawesome-robots-txt' ); ?></button>
						<p><?php esc_html_e( 'The live robots.txt as a file.', 'shawesome-robots-txt' ); ?></p>
					</div>
					<?php if ( $can_import ) : ?>
						<div class="shrt-files__item">
							<button type="submit" form="shrt-import" class="button"<?php echo '' === trim( $db_content ) ? '' : ' data-shrt-confirm="' . esc_attr__( 'Replace your database rules with the content of the file?', 'shawesome-robots-txt' ) . '"'; ?>><?php esc_html_e( 'Copy file into your rules', 'shawesome-robots-txt' ); ?></button>
							<p><?php esc_html_e( 'Copies the override file into your database rules.', 'shawesome-robots-txt' ); ?></p>
						</div>
					<?php endif; ?>
					<?php if ( $can_delete ) : ?>
						<div class="shrt-files__item">
							<button type="submit" form="shrt-delete" class="button" data-shrt-confirm="<?php echo esc_attr( trim( (string) $on_disk['content'] ) === trim( $db_content ) ? __( 'Delete the override file? Your database rules are delivered again.', 'shawesome-robots-txt' ) : __( 'Delete the override file? Its content differs from your database rules and is lost. Use "Copy file into your rules" first to keep it.', 'shawesome-robots-txt' ) ); ?>"><?php esc_html_e( 'Remove override file', 'shawesome-robots-txt' ); ?></button>
							<p><?php esc_html_e( 'Deletes the override file, so that your database rules are delivered again.', 'shawesome-robots-txt' ); ?></p>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $override_target ) : ?>
						<div class="shrt-files__item">
							<button type="submit" form="shrt-write" class="button" data-shrt-confirm="<?php esc_attr_e( 'Write your saved rules to the override file? It is then delivered, and your rules are read-only here until the file is removed.', 'shawesome-robots-txt' ); ?>"><?php esc_html_e( 'Save as override file', 'shawesome-robots-txt' ); ?></button>
							<?php /* translators: %s: file path */ ?>
							<p><?php echo wp_kses( sprintf( __( 'Writes your saved rules to %s. Crawler options, paths and sitemap are still added.', 'shawesome-robots-txt' ), '<code>' . esc_html( $override_target ) . '</code>' ), array( 'code' => array() ) ); ?></p>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $physical_target ) : ?>
						<div class="shrt-files__item">
							<button type="submit" form="shrt-write" name="physical" value="1" class="button" data-shrt-confirm="<?php esc_attr_e( 'Write the live robots.txt to the web root? From then on the web server delivers it, and this plugin no longer applies.', 'shawesome-robots-txt' ); ?>"><?php esc_html_e( 'Save as robots.txt in the web root', 'shawesome-robots-txt' ); ?></button>
							<p><?php esc_html_e( 'Freezes the live robots.txt as a physical file. From then on the web server delivers it; mode, options and sitemap of this plugin no longer apply.', 'shawesome-robots-txt' ); ?></p>
						</div>
					<?php endif; ?>
				</section>
				<?php endif; ?>
			</aside>
		</div>

		<div class="shrt-bar">
			<span class="shrt-bar__state"><?php echo esc_html( 'site' === $updated ? __( 'Saved', 'shawesome-robots-txt' ) : __( 'No changes', 'shawesome-robots-txt' ) ); ?></span>
			<button type="button" class="button-link shrt-bar__discard" hidden><?php esc_html_e( 'Discard', 'shawesome-robots-txt' ); ?></button>
			<?php submit_button( __( 'Save robots.txt', 'shawesome-robots-txt' ), 'primary', 'submit', false ); ?>
		</div>
	</form>
	<?php
	// Outside the editor, as forms cannot be nested; the buttons in the "Files" card send them.
	$file_forms = $full ? array(
		'write'  => '' !== $override_target || '' !== $physical_target,
		'import' => $can_import,
		'delete' => $can_delete,
	) : array();
	foreach ( array_keys( array_filter( $file_forms ) ) as $file_action ) :
		?>
		<form id="<?php echo esc_attr( 'shrt-' . $file_action ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php shawesome_robots_txt_form_fields( $file_action, 'shawesome_robots_txt_' . $file_action . '_' . $site_id ); ?>
			<input type="hidden" name="site_id" value="<?php echo esc_attr( (string) $site_id ); ?>">
			<?php if ( $site_admin ) : ?>
				<input type="hidden" name="site_admin" value="1">
			<?php endif; ?>
		</form>
	<?php endforeach; ?>
	<?php
}

/**
 * Render a group of crawlers that can be blocked one by one.
 *
 * @param string $title           Title.
 * @param string $desc            Description.
 * @param array  $sections        Group key of shawesome_robots_txt_bots() => array( heading, note ); empty strings for none.
 * @param array  $rules           Options of the site (shawesome_robots_txt_site_rules()).
 * @param bool   $not_recommended Whether to mark the group as not recommended.
 */
function shawesome_robots_txt_render_bot_group( $title, $desc, $sections, $rules, $not_recommended = false ) {
	$bots = shawesome_robots_txt_bots();
	$open = false;
	foreach ( array_keys( $sections ) as $group ) {
		$open = $open || array_intersect( array_keys( $bots[ $group ] ), $rules['bots'] );
	}
	?>
	<details class="shrt-group"<?php echo $open ? ' open' : ''; ?>>
		<summary>
			<span class="shrt-group__text">
				<strong>
					<?php echo esc_html( $title ); ?>
					<?php if ( $not_recommended ) : ?>
						<span class="shrt-tag shrt-tag--warn"><?php esc_html_e( 'Not recommended', 'shawesome-robots-txt' ); ?></span>
					<?php endif; ?>
				</strong>
				<span><?php echo esc_html( $desc ); ?></span>
			</span>
			<span class="shrt-badge" data-shrt-summary="block"></span>
		</summary>
		<?php foreach ( $sections as $group => $texts ) : ?>
			<?php if ( '' !== $texts[0] ) : ?>
				<p class="shrt-subhead"><strong><?php echo esc_html( $texts[0] ); ?></strong> – <?php echo esc_html( $texts[1] ); ?></p>
			<?php endif; ?>
			<?php foreach ( $bots[ $group ] as $key => $bot ) : ?>
				<div class="shrt-option shrt-option--compact">
					<input type="checkbox" id="shrt-bot-<?php echo esc_attr( $key ); ?>" name="bots[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $rules['bots'], true ) ); ?>>
					<div>
						<?php if ( array( '*' ) === $bot[1] ) : ?>
							<label for="shrt-bot-<?php echo esc_attr( $key ); ?>" class="shrt-option__title"><?php esc_html_e( 'All crawlers', 'shawesome-robots-txt' ); ?></label>
							<code>*</code>
							<p class="shrt-option__warn"><?php esc_html_e( 'Blocks every crawler, including all search engines. Only for sites that must not be crawled at all.', 'shawesome-robots-txt' ); ?></p>
						<?php else : ?>
							<label for="shrt-bot-<?php echo esc_attr( $key ); ?>" class="shrt-option__title"><?php echo esc_html( $bot[1][0] ); ?></label>
							<span class="shrt-option__by"><?php echo esc_html( $bot[0] ); ?></span>
							<?php if ( count( $bot[1] ) > 1 ) : ?>
								<?php /* translators: %s: further user agent tokens of the same operator */ ?>
								<p><?php echo esc_html( sprintf( __( 'Also: %s', 'shawesome-robots-txt' ), implode( ', ', array_slice( $bot[1], 1 ) ) ) ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		<?php endforeach; ?>
	</details>
	<?php
}

/**
 * Render a group of paths that can be blocked one by one.
 *
 * @param string $name     Field name ('cleanup' or 'woo'), or '' for one field per item.
 * @param string $title    Title.
 * @param string $desc     Description.
 * @param array  $items    Key => array( label, description, tag ); tag 'rec', 'not' or ''.
 * @param array  $lines    Key => Disallow lines.
 * @param array  $selected Blocked keys.
 */
function shawesome_robots_txt_render_path_group( $name, $title, $desc, $items, $lines, $selected ) {
	?>
	<details class="shrt-group"<?php echo $selected ? ' open' : ''; ?>>
		<summary>
			<span class="shrt-group__text"><strong><?php echo esc_html( $title ); ?></strong><span><?php echo esc_html( $desc ); ?></span></span>
			<span class="shrt-badge" data-shrt-summary="block"></span>
		</summary>
		<?php foreach ( $items as $key => $texts ) : ?>
			<div class="shrt-option shrt-option--compact">
				<input type="checkbox" id="shrt-<?php echo esc_attr( $name . '-' . $key ); ?>" name="<?php echo esc_attr( '' === $name ? $key : $name . '[]' ); ?>" value="<?php echo esc_attr( '' === $name ? '1' : $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?>>
				<div>
					<label for="shrt-<?php echo esc_attr( $name . '-' . $key ); ?>" class="shrt-option__title"><?php echo esc_html( $texts[0] ); ?></label>
					<?php if ( 'rec' === ( $texts[2] ?? '' ) ) : ?>
						<span class="shrt-tag"><?php esc_html_e( 'recommended', 'shawesome-robots-txt' ); ?></span>
					<?php elseif ( 'not' === ( $texts[2] ?? '' ) ) : ?>
						<span class="shrt-tag shrt-tag--warn"><?php esc_html_e( 'Not recommended', 'shawesome-robots-txt' ); ?></span>
					<?php endif; ?>
					<span class="shrt-option__by"><?php echo esc_html( implode( ' ', str_replace( 'Disallow: ', '', $lines[ $key ] ) ) ); ?></span>
					<?php if ( '' !== $texts[1] ) : ?>
						<p><?php echo esc_html( $texts[1] ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
	</details>
	<?php
}

/**
 * Render the hint for a network site with a path in its address, whose
 * robots.txt comes from its host.
 *
 * @param int $site_id Site ID.
 */
function shawesome_robots_txt_render_served_by( $site_id ) {
	$url = set_url_scheme( 'http://' . shawesome_robots_txt_host( $site_id ) . '/robots.txt' );

	shawesome_robots_txt_notice(
		sprintf(
			/* translators: %s: URL of the robots.txt at the root of the host */
			esc_html__( 'The address of this site contains a path. Crawlers only request the robots.txt at the root of the host, so the rules for this site belong in %s.', 'shawesome-robots-txt' ),
			'<code>' . esc_html( $url ) . '</code>'
		),
		'info',
		true
	);
}

/**
 * Labels of the levels a site can have, in the order of the overview.
 *
 * @return array<string, string> Level => label.
 */
function shawesome_robots_txt_levels() {
	return array(
		'error'     => __( 'Errors', 'shawesome-robots-txt' ),
		'warn'      => __( 'Warnings', 'shawesome-robots-txt' ),
		'unchecked' => __( 'Not checked', 'shawesome-robots-txt' ),
		'ok'        => __( 'OK', 'shawesome-robots-txt' ),
	);
}

/**
 * Sites for the batch check in the browser, the oldest check first. The site
 * the admin is open on comes before them: if the server cannot request its
 * own robots.txt, the script stops after it.
 *
 * @param array[] $sites Result of shawesome_robots_txt_network_sites().
 * @return array<int, array{id: int, level: string, time: int, todo: string, main: bool}>
 */
function shawesome_robots_txt_batch( $sites ) {
	$host  = strtolower( (string) wp_parse_url( network_admin_url(), PHP_URL_HOST ) );
	$batch = array();
	foreach ( $sites as $site ) {
		$batch[] = array(
			'id'    => $site['id'],
			'level' => $site['level'],
			'time'  => $site['status'] ? $site['status']['time'] : 0,
			'todo'  => shawesome_robots_txt_outdated( $site ),
			'main'  => $site['facts']['own'] && $host === $site['host'],
		);
	}

	return $batch;
}

/**
 * Render the overview of all sites of the network: filters by status, a
 * search, the batch check and a table sorted by status (errors first), all
 * from stored data. Nothing is requested until the user starts a check.
 *
 * @param array[] $sites Result of shawesome_robots_txt_network_sites().
 */
function shawesome_robots_txt_render_sites( $sites ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only; "check" only starts the check in the browser.
	$levels    = shawesome_robots_txt_levels();
	$filter    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
	$filter    = isset( $levels[ $filter ] ) ? $filter : '';
	$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$paged     = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? (int) $_GET['paged'] : 1;
	$check_all = isset( $_GET['check'] );
	// phpcs:enable

	$batch    = shawesome_robots_txt_batch( $sites );
	$outdated = count( array_filter( wp_list_pluck( $batch, 'todo' ) ) );
	$counts   = array_merge( array_fill_keys( array_keys( $levels ), 0 ), array_count_values( wp_list_pluck( $sites, 'level' ) ) );

	$rows = array_filter(
		$sites,
		function ( $site ) use ( $filter, $search ) {
			return ( '' === $filter || $site['level'] === $filter ) && ( '' === $search || false !== stripos( $site['label'], $search ) );
		}
	);

	// By level; the order of the network otherwise (sorting is not stable before PHP 8.0).
	$order = array_flip( array_keys( $levels ) );
	usort(
		$rows,
		function ( $a, $b ) use ( $order ) {
			return array( $order[ $a['level'] ], $a['id'] ) <=> array( $order[ $b['level'] ], $b['id'] );
		}
	);

	$total = count( $rows );
	$pages = max( 1, (int) ceil( $total / SHAWESOME_ROBOTS_TXT_PER_PAGE ) );
	$paged = min( $pages, max( 1, $paged ) );
	$rows  = array_slice( $rows, ( $paged - 1 ) * SHAWESOME_ROBOTS_TXT_PER_PAGE, SHAWESOME_ROBOTS_TXT_PER_PAGE );
	$args  = array(
		// False leaves an argument out.
		'status' => '' === $filter ? false : $filter,
		's'      => '' === $search ? false : rawurlencode( $search ),
	);
	?>
	<div class="shrt-toolbar">
		<h2><?php esc_html_e( 'Sites', 'shawesome-robots-txt' ); ?></h2>
		<nav class="shrt-chips" aria-label="<?php esc_attr_e( 'Filter sites by status', 'shawesome-robots-txt' ); ?>">
			<?php foreach ( array( '' => __( 'All', 'shawesome-robots-txt' ) ) + $levels as $level => $label ) : ?>
				<a class="shrt-chip" href="<?php echo esc_url( shawesome_robots_txt_page_url( array_merge( $args, array( 'status' => '' === $level ? false : $level ) ) ) ); ?>"<?php echo $level === $filter ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span data-shrt-count="<?php echo esc_attr( $level ); ?>"><?php echo esc_html( (string) ( '' === $level ? count( $sites ) : $counts[ $level ] ) ); ?></span></a>
			<?php endforeach; ?>
		</nav>
		<span class="shrt-toolbar__space"></span>
		<form class="shrt-search" method="get" action="<?php echo esc_url( network_admin_url( 'admin.php' ) ); ?>" role="search">
			<input type="hidden" name="page" value="shawesome-robots-txt">
			<?php if ( '' !== $filter ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $filter ); ?>">
			<?php endif; ?>
			<label class="screen-reader-text" for="shrt-search"><?php esc_html_e( 'Search sites', 'shawesome-robots-txt' ); ?></label>
			<input type="search" id="shrt-search" name="s" value="<?php echo esc_attr( $search ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Search sites', 'shawesome-robots-txt' ); ?></button>
		</form>
	</div>

	<div class="shrt-batch"<?php echo $check_all ? ' data-shrt-start' : ''; ?>>
		<button type="button" class="button" data-shrt-batch="outdated"<?php disabled( 0, $outdated ); ?>>
			<?php
			/* translators: %s: number of sites */
			printf( esc_html__( 'Check outdated sites (%s)', 'shawesome-robots-txt' ), '<span data-shrt-count="todo">' . esc_html( (string) $outdated ) . '</span>' );
			?>
		</button>
		<button type="button" class="button" data-shrt-batch="all"><?php esc_html_e( 'Check all sites', 'shawesome-robots-txt' ); ?></button>
		<button type="button" class="button" data-shrt-stop hidden><?php esc_html_e( 'Stop', 'shawesome-robots-txt' ); ?></button>
		<progress value="0" aria-label="<?php esc_attr_e( 'Checked sites', 'shawesome-robots-txt' ); ?>" hidden></progress>
		<span class="shrt-batch__text"></span>
		<span class="screen-reader-text" role="status"></span>
	</div>
	<?php
	wp_print_inline_script_tag(
		(string) wp_json_encode( $batch, JSON_HEX_TAG | JSON_HEX_AMP ),
		array(
			'type' => 'application/json',
			'id'   => 'shrt-sites',
		)
	);
	?>

	<div class="shrt-table-wrap">
		<table class="shrt-sites">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Site', 'shawesome-robots-txt' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mode', 'shawesome-robots-txt' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'Source', 'where the robots.txt comes from', 'shawesome-robots-txt' ); ?></th>
					<th scope="col"><?php esc_html_e( 'SEO plugin', 'shawesome-robots-txt' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'shawesome-robots-txt' ); ?></th>
				</tr>
			</thead>
			<?php array_map( 'shawesome_robots_txt_render_site', $rows ); ?>
			<?php if ( ! $rows ) : ?>
				<tbody class="shrt-empty"><tr><td colspan="5"><?php esc_html_e( 'No sites match.', 'shawesome-robots-txt' ); ?></td></tr></tbody>
			<?php endif; ?>
		</table>
	</div>
	<?php shawesome_robots_txt_render_pagination( $total, $paged, $pages, $args ); ?>
	<?php /* translators: %s: name of the directory for override files */ ?>
	<p class="shrt-footnote"><?php echo wp_kses( sprintf( __( 'Override files live in %s. Use "File override" in a row for the exact file name.', 'shawesome-robots-txt' ), '<code>' . esc_html( str_replace( ABSPATH, '', shawesome_robots_txt_dir() ) ) . '</code>' ), array( 'code' => array() ) ); ?></p>
	<?php
}

/**
 * Render the pagination of the overview, with the markup of the list tables
 * of WordPress.
 *
 * @param int   $total Number of matching sites.
 * @param int   $paged Current page.
 * @param int   $pages Number of pages.
 * @param array $args  Query arguments of the filter and the search.
 */
function shawesome_robots_txt_render_pagination( $total, $paged, $pages, $args ) {
	$links = array(
		array( 1, 'first-page', '«', __( 'First page', 'shawesome-robots-txt' ) ),
		array( $paged - 1, 'prev-page', '‹', __( 'Previous page', 'shawesome-robots-txt' ) ),
		null,
		array( $paged + 1, 'next-page', '›', __( 'Next page', 'shawesome-robots-txt' ) ),
		array( $pages, 'last-page', '»', __( 'Last page', 'shawesome-robots-txt' ) ),
	);
	?>
	<div class="tablenav bottom">
		<nav class="tablenav-pages<?php echo 1 === $pages ? ' one-page' : ''; ?>" aria-label="<?php esc_attr_e( 'Pages of the site list', 'shawesome-robots-txt' ); ?>">
			<?php /* translators: %s: number of sites */ ?>
			<span class="displaying-num"><?php echo esc_html( sprintf( _n( '%s site', '%s sites', $total, 'shawesome-robots-txt' ), number_format_i18n( $total ) ) ); ?></span>
			<span class="pagination-links">
				<?php foreach ( $links as $link ) : ?>
					<?php if ( ! $link ) : ?>
						<?php /* translators: 1: current page, 2: number of pages */ ?>
						<span class="paging-input"><span class="tablenav-paging-text"><?php echo esc_html( sprintf( _x( '%1$s of %2$s', 'page of pages', 'shawesome-robots-txt' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) ); ?></span></span>
					<?php elseif ( $link[0] < 1 || $link[0] > $pages || $link[0] === $paged ) : ?>
						<span class="tablenav-pages-navspan button disabled" aria-hidden="true"><?php echo esc_html( $link[2] ); ?></span>
					<?php else : ?>
						<a class="<?php echo esc_attr( $link[1] ); ?> button" href="<?php echo esc_url( shawesome_robots_txt_page_url( $args + array( 'paged' => $link[0] ) ) ); ?>"><span class="screen-reader-text"><?php echo esc_html( $link[3] ); ?></span><span aria-hidden="true"><?php echo esc_html( $link[2] ); ?></span></a>
					<?php endif; ?>
				<?php endforeach; ?>
			</span>
		</nav>
	</div>
	<?php
}

/**
 * Render the row of a site in the overview. The script replaces it with a
 * new one after a check.
 *
 * @param array $site Site as returned by shawesome_robots_txt_network_site().
 */
function shawesome_robots_txt_render_site( $site ) {
	$site_id  = $site['id'];
	$facts    = $site['facts'];
	$settings = shawesome_robots_txt_get_settings();
	$seo      = shawesome_robots_txt_active_seo_plugins( $facts );
	$hidden   = shawesome_robots_txt_visibility_blocked( $facts['public'] );
	$edit_url = shawesome_robots_txt_page_url( array( 'site' => $site_id ) );
	$files    = array_map( 'basename', shawesome_robots_txt_candidate_files( $site['host'] ) );
	?>
	<tbody class="shrt-site is-<?php echo esc_attr( $site['level'] ); ?>">
		<tr>
			<td>
				<?php if ( $facts['own'] ) : ?>
					<a class="shrt-site__name" href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $site['label'] ); ?></a>
					<span class="shrt-site__actions">
						<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit rules', 'shawesome-robots-txt' ); ?></a>
						<a href="<?php echo esc_url( untrailingslashit( $facts['home'] ) . '/robots.txt' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'shawesome-robots-txt' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'shawesome-robots-txt' ); ?></span></a>
						<button type="button" class="button-link" aria-expanded="false" aria-controls="shrt-file-<?php echo esc_attr( (string) $site_id ); ?>"><?php esc_html_e( 'File override', 'shawesome-robots-txt' ); ?></button>
					</span>
				<?php else : ?>
					<span class="shrt-site__name"><?php echo esc_html( $site['label'] ); ?></span>
				<?php endif; ?>
			</td>
			<td>
				<?php
				if ( ! $facts['own'] || ! $site['reported'] ) {
					echo '–';
				} else {
					$mode = shawesome_robots_txt_effective_mode( $facts['mode'] );
					/* translators: %s: name of the default mode */
					$text = '' === $facts['mode'] ? sprintf( __( '%s (default)', 'shawesome-robots-txt' ), shawesome_robots_txt_mode_label( $mode ) ) : shawesome_robots_txt_mode_label( $mode );
					if ( $hidden ) {
						$text = __( 'Blocking (hidden site)', 'shawesome-robots-txt' );
					}
					echo '<span class="shrt-mode-badge' . ( 'block' === $mode || $hidden ? ' is-block' : '' ) . '">' . esc_html( $text ) . '</span>';
				}
				?>
			</td>
			<td>
				<?php
				if ( ! $facts['own'] ) {
					esc_html_e( 'Served by its host', 'shawesome-robots-txt' );
					/* translators: %s: host name */
					echo '<span class="shrt-sub">' . esc_html( sprintf( __( 'robots.txt of %s', 'shawesome-robots-txt' ), $site['host'] ) ) . '</span>';
					if ( $settings['path_sites'] ) {
						echo '<span class="shrt-sub">' . esc_html( $site['listed'] ? __( 'Sitemap line added', 'shawesome-robots-txt' ) : __( 'Disallow line added', 'shawesome-robots-txt' ) ) . '</span>';
					}
				} elseif ( ! $site['reported'] ) {
					echo '–';
				} else {
					if ( 'file' === $facts['source'] ) {
						echo esc_html_x( 'File', 'where the robots.txt comes from', 'shawesome-robots-txt' );
						echo '<span class="shrt-sub">' . esc_html( $facts['file'] ) . '</span>';
					} elseif ( 'db' === $facts['source'] ) {
						echo esc_html_x( 'Database', 'where the robots.txt comes from', 'shawesome-robots-txt' );
					} else {
						echo esc_html_x( 'Generated', 'where the robots.txt comes from', 'shawesome-robots-txt' );
						/* translators: %s: names of the active SEO plugins */
						echo '<span class="shrt-sub">' . esc_html( $seo ? sprintf( __( 'WordPress + %s', 'shawesome-robots-txt' ), wp_sprintf( '%l', $seo ) ) : __( 'WordPress', 'shawesome-robots-txt' ) ) . '</span>';
					}
					if ( $facts['file_ignored'] ) {
						echo '<span class="shrt-sub">' . esc_html__( 'Override file ignored', 'shawesome-robots-txt' ) . '</span>';
					}
					if ( $hidden ) {
						echo '<span class="shrt-sub">' . esc_html__( 'Not delivered – site hidden from search engines', 'shawesome-robots-txt' ) . '</span>';
					}
				}
				?>
			</td>
			<td><?php echo $seo ? esc_html( implode( ', ', $seo ) ) : '–'; ?></td>
			<td class="shrt-status" data-shrt-status="<?php echo esc_attr( (string) $site_id ); ?>" data-shrt-format="row">
				<?php echo $site['items'] ? shawesome_robots_txt_status_html( $site['items'], $site['status'] ) : '–'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in shawesome_robots_txt_status_html(). ?>
			</td>
		</tr>
		<?php if ( $facts['own'] ) : ?>
			<tr class="shrt-file" id="shrt-file-<?php echo esc_attr( (string) $site_id ); ?>" hidden>
				<td colspan="5">
					<strong><?php esc_html_e( 'File override', 'shawesome-robots-txt' ); ?></strong>
					<span class="shrt-sub-inline"><?php esc_html_e( '– a file here replaces the database content, e.g. for deployments', 'shawesome-robots-txt' ); ?></span>
					<div class="shrt-file__paths">
						<code>&hellip;/<?php echo esc_html( basename( untrailingslashit( shawesome_robots_txt_dir() ) ) ); ?>/<strong><?php echo esc_html( $files[0] ); ?></strong></code>
						<?php if ( isset( $files[1] ) ) : ?>
							<span><?php esc_html_e( 'or', 'shawesome-robots-txt' ); ?></span>
							<code><?php echo esc_html( $files[1] ); ?></code>
						<?php endif; ?>
						<span>
							<?php
							/* translators: %s: file name */
							echo esc_html( '– ' . __( 'hyphenated name wins', 'shawesome-robots-txt' ) . ( $site['reported'] ? ' · ' . ( '' !== $facts['file'] ? sprintf( __( 'file found: %s', 'shawesome-robots-txt' ), $facts['file'] ) : __( 'no file found', 'shawesome-robots-txt' ) ) : '' ) );
							?>
						</span>
					</div>
				</td>
			</tr>
		<?php endif; ?>
	</tbody>
	<?php
}

/**
 * Render the FAQ: questions grouped by topic as cards that expand, and a
 * sidebar with help. The questions match the FAQ in readme.txt.
 */
function shawesome_robots_txt_render_faq() {
	$check = shawesome_robots_txt_page_url( array( 'check' => 'all' ) );
	$run   = array(
		'url'  => $check,
		'text' => __( 'Run status check', 'shawesome-robots-txt' ),
	);

	$groups = array(
		array(
			'title' => __( 'Troubleshooting', 'shawesome-robots-txt' ),
			'desc'  => __( 'When the robots.txt does not look right', 'shawesome-robots-txt' ),
			'items' => array(
				array(
					'id'     => 'not-delivered',
					'q'      => __( 'My robots.txt is not delivered.', 'shawesome-robots-txt' ),
					'a'      => __( 'WordPress only delivers its robots.txt when no physical robots.txt file exists in the web root. If one exists, the web server delivers it directly and the plugin is never asked – the robots.txt tab shows the file and offers to rename it. Also check that the site is not set to "Discourage search engines" and that override files are readable by the web server.', 'shawesome-robots-txt' ),
					'action' => $run,
				),
				array(
					'id' => 'old-content',
					'q'  => __( 'I changed the content in the editor, but the old one is still delivered.', 'shawesome-robots-txt' ),
					'a'  => __( 'A file in the override directory takes precedence over your rules – remove it with "Remove override file" in the editor (copy it into your rules first to keep its content), or switch on "Ignore the override file" in the editor. Otherwise it is almost always a cache: purge your page cache plugin, your CDN and the server cache, then reload /robots.txt in a private window.', 'shawesome-robots-txt' ),
				),
			),
		),
		array(
			'title' => __( 'Configuration', 'shawesome-robots-txt' ),
			'desc'  => __( 'Modes and checks', 'shawesome-robots-txt' ),
			'items' => array(
				array(
					'id'   => 'modes',
					'q'    => __( 'What is the difference between "Base", "Exact" and "Blocking"?', 'shawesome-robots-txt' ),
					'a'    => __( 'In "Base" mode, your rules replace the WordPress default and SEO plugins may still change them: Yoast SEO removes the WordPress default rules and appends its own rules and sitemap, All in One SEO rebuilds the robots.txt. In "Exact" mode, your rules are delivered as written, after all SEO plugins have run. The crawler options and the rules for sites with a path are added in both modes. "Blocking" mode blocks all crawlers from all paths – for example for a staging site.', 'shawesome-robots-txt' ),
					'code' => __( "Base:     your rules, then SEO plugins may change them\nExact:    your rules as written, SEO plugins cannot change them\nBlocking: User-agent: * / Disallow: / for all crawlers", 'shawesome-robots-txt' ),
				),
				array(
					'id'     => 'status',
					'q'      => __( 'What does the status check?', 'shawesome-robots-txt' ),
					'a'      => __( 'It requests the robots.txt of the site as crawlers get it and shows whether all crawlers are blocked, how many sitemaps are linked and whether crawlers that collect content for AI training are blocked. It also reports when the robots.txt cannot be loaded, when a physical file is delivered and when the site is hidden from search engines. The result is kept for the time set in the settings. In a network, the overview shows the last result and starts no checks on its own.', 'shawesome-robots-txt' ),
					'action' => $run,
				),
			),
		),
		array(
			'title' => __( 'Compatibility', 'shawesome-robots-txt' ),
			'desc'  => __( 'Setup and removal', 'shawesome-robots-txt' ),
			'items' => array(
				array(
					'id' => 'subdirectory',
					'q'  => __( 'Does it work if WordPress is installed in a subdirectory?', 'shawesome-robots-txt' ),
					'a'  => __( 'Crawlers only read the robots.txt at the root of a domain. If the address of the site contains a path (example.com/blog/), WordPress cannot deliver it there, so the plugin does nothing and says so. If only the WordPress files are in a subdirectory and the address is the root of the domain, it works.', 'shawesome-robots-txt' ),
				),
				array(
					'id' => 'uninstall',
					'q'  => __( 'What happens on uninstall?', 'shawesome-robots-txt' ),
					'a'  => __( 'The settings and everything stored per site – rules, mode, crawler options and status – are deleted from the database, on every site of a network. Files on the server are never touched: override files and a renamed _old-robots.txt are kept.', 'shawesome-robots-txt' ),
				),
			),
		),
	);
	?>
	<div class="shrt-faq">
		<div class="shrt-faq__groups">
			<?php foreach ( $groups as $g => $group ) : ?>
				<section class="shrt-faq__group">
					<header>
						<h2><?php echo esc_html( $group['title'] ); ?></h2>
						<span><?php echo esc_html( $group['desc'] ); ?></span>
					</header>
					<?php foreach ( $group['items'] as $i => $item ) : ?>
						<details class="shrt-faq__item" id="faq-<?php echo esc_attr( $item['id'] ); ?>"<?php echo 0 === $g && 0 === $i ? ' open' : ''; ?>>
							<summary><span class="shrt-faq__icon" aria-hidden="true"></span><span class="shrt-faq__q"><?php echo esc_html( $item['q'] ); ?></span></summary>
							<div class="shrt-faq__body">
								<p><?php echo esc_html( $item['a'] ); ?></p>
								<?php if ( ! empty( $item['code'] ) ) : ?>
									<code class="shrt-faq__code"><?php echo esc_html( $item['code'] ); ?></code>
								<?php endif; ?>
								<?php if ( ! empty( $item['action'] ) ) : ?>
									<a href="<?php echo esc_url( $item['action']['url'] ); ?>"><?php echo esc_html( $item['action']['text'] ); ?> &rarr;</a>
								<?php endif; ?>
							</div>
						</details>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>
		</div>

		<aside class="shrt-faq__help">
			<h2><?php esc_html_e( 'Need more help?', 'shawesome-robots-txt' ); ?></h2>
			<p><?php esc_html_e( 'Run the status check first – it detects most delivery problems automatically.', 'shawesome-robots-txt' ); ?></p>
			<a class="button button-primary" href="<?php echo esc_url( $check ); ?>"><?php esc_html_e( 'Run status check', 'shawesome-robots-txt' ); ?></a>
			<?php
			/*
			 * Placeholders for the first update after the plugin is approved on
			 * WordPress.org – the support forum and a documentation page do not
			 * exist yet:
			 *
			 * <a href="https://wordpress.org/support/plugin/shawesome-robots-txt/">Support forum</a>
			 * <a href="…">Documentation</a>
			 */
			?>
		</aside>
	</div>
	<?php
}
