<?php
/**
 * Uninstall: remove the plugin's options and transients, on every site of
 * a network, and its user meta. Page caches aren't purged.
 * Uploaded files the plugin changed (GPS stripped, originals deleted) stay
 * as they are.
 *
 * @package NotForTraining
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete this site's options and transients. The plugin's code isn't
 * loaded during uninstall, so the names are spelled out here.
 */
function notfortraining_uninstall_site() {
	delete_option( 'notfortraining_settings' );
	delete_option( 'notfortraining_rewrite_version' );
	delete_option( 'notfortraining_setup_notice' );

	delete_transient( 'notfortraining_status' );       // Status check results.
	delete_transient( 'notfortraining_cache_purged' ); // Time of the last page cache purge.
	delete_transient( 'notfortraining_heic_decode' );  // Whether the server can decode HEIC.
}

// Notice dismissals are user meta, shared by every site of a network.
delete_metadata( 'user', 0, 'notfortraining_notice_dismissed', '', true );

if ( is_multisite() ) {
	$notfortraining_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $notfortraining_site_ids as $notfortraining_site_id ) {
		switch_to_blog( $notfortraining_site_id );
		notfortraining_uninstall_site();
		restore_current_blog();
	}
} else {
	notfortraining_uninstall_site();
}
