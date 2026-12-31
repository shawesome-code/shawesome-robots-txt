<?php
/**
 * Network: every site reports the facts about its robots.txt to the site meta
 * when they change, so that the overview shows all sites without switching to
 * them. Loaded on every request, as changes also come from REST, WP-CLI and
 * the frontend.
 *
 * @package Shawesome_Robots_Txt
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Store the facts about a site, only if they differ from the stored ones.
 *
 * "changed" is the time of the last change, 0 after the first report. Not
 * noticed: override files deployed from outside and direct changes to the
 * database; every check of the site reports first and picks them up.
 *
 * @param int $site_id Site ID.
 * @return array|null Stored facts (shawesome_robots_txt_site_facts() plus "changed"), null if the site does not exist.
 */
function shawesome_robots_txt_report( $site_id ) {
	if ( ! get_site( $site_id ) ) {
		return null;
	}

	$old = shawesome_robots_txt_stored_facts( $site_id );
	$new = shawesome_robots_txt_site_facts( $site_id );

	$new['changed'] = $old ? $old['changed'] : 0;
	if ( $new === $old ) {
		return $old;
	}

	$new['changed'] = $old ? time() : 0;
	update_site_meta( $site_id, SHAWESOME_ROBOTS_TXT_FACTS_META, wp_slash( $new ) );

	return $new;
}

/**
 * Facts a site has reported.
 *
 * @param int $site_id Site ID.
 * @return array|null Facts, null if the site has not reported yet.
 */
function shawesome_robots_txt_stored_facts( $site_id ) {
	$facts = get_site_meta( $site_id, SHAWESOME_ROBOTS_TXT_FACTS_META, true );

	return is_array( $facts ) && isset( $facts['changed'] ) ? $facts : null;
}

/**
 * Remember a site for a report at the end of the request, so that several
 * changes lead to one report.
 *
 * @param int $site_id Site ID, the current site if 0.
 */
function shawesome_robots_txt_queue_report( $site_id = 0 ) {
	static $queue = array();

	if ( ! $queue ) {
		add_action(
			'shutdown',
			function () use ( &$queue ) {
				array_map( 'shawesome_robots_txt_report', array_keys( $queue ) );
				$queue = array();
			}
		);
	}

	$queue[ $site_id ? $site_id : get_current_blog_id() ] = true;
}

/**
 * Hook callback for the options the facts depend on: report the current site.
 */
function shawesome_robots_txt_option_changed() {
	shawesome_robots_txt_queue_report();
}
foreach ( array(
	'home',
	'blog_public',
	'active_plugins',
	SHAWESOME_ROBOTS_TXT_CONTENT_OPTION,
	SHAWESOME_ROBOTS_TXT_MODE_OPTION,
	SHAWESOME_ROBOTS_TXT_RULES_OPTION,
	SHAWESOME_ROBOTS_TXT_IGNORE_FILE_OPTION,
) as $shawesome_robots_txt_option ) {
	add_action( 'add_option_' . $shawesome_robots_txt_option, 'shawesome_robots_txt_option_changed', 10, 0 );
	add_action( 'update_option_' . $shawesome_robots_txt_option, 'shawesome_robots_txt_option_changed', 10, 0 );
	add_action( 'delete_option_' . $shawesome_robots_txt_option, 'shawesome_robots_txt_option_changed', 10, 0 );
}
unset( $shawesome_robots_txt_option );

/**
 * Hook callback for new and updated sites. WordPress also updates a site
 * whenever a post is published (only its date), which needs no report.
 *
 * @param WP_Site            $site New state of the site.
 * @param WP_Site|array|null $old  Previous state, or the arguments of a new site.
 */
function shawesome_robots_txt_site_changed( $site, $old = null ) {
	if ( $old instanceof WP_Site && $old->domain === $site->domain && $old->path === $site->path && $old->public === $site->public ) {
		return;
	}

	shawesome_robots_txt_queue_report( (int) $site->blog_id );
}
add_action( 'wp_initialize_site', 'shawesome_robots_txt_site_changed', 900, 2 );
add_action( 'wp_update_site', 'shawesome_robots_txt_site_changed', 10, 2 );
