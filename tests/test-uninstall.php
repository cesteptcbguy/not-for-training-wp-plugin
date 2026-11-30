<?php
/**
 * Uninstall leaves nothing behind.
 *
 * @package NotForTraining
 */

/**
 * Tests for uninstall.php.
 */
class NotForTraining_Test_Uninstall extends NotForTraining_TestCase {

	/**
	 * Option names (transients included) containing "notfortraining".
	 *
	 * @return string[]
	 */
	private function plugin_options() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test checks the table itself.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'notfortraining' ) . '%' ) );
		sort( $names );
		return $names;
	}

	/**
	 * User meta keys containing "notfortraining", one per row.
	 *
	 * @return string[]
	 */
	private function plugin_user_meta() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test checks the table itself.
		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like( 'notfortraining' ) . '%' ) );
	}

	/**
	 * Everything the plugin stores, made the way the plugin makes it, is
	 * gone after uninstall; other options and user meta stay.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_full_uninstall() {
		$admins = self::factory()->user->create_many( 2, array( 'role' => 'administrator' ) );
		update_user_meta( $admins[0], 'nickname', 'Kept' );

		notfortraining_activate();
		$this->set_settings( array( 'noai_signals' => false ) );
		notfortraining_get_status( true );
		add_action( 'cache_enabler_clear_complete_cache', '__return_null' );
		notfortraining_purge_page_caches();
		notfortraining_can_decode_heic();
		foreach ( $admins as $admin ) {
			update_user_meta( $admin, notfortraining_notice_meta_key(), 1 );
		}

		$this->assertSame(
			array(
				'_transient_notfortraining_cache_purged',
				'_transient_notfortraining_heic_decode',
				'_transient_notfortraining_status',
				'_transient_timeout_notfortraining_cache_purged',
				'_transient_timeout_notfortraining_heic_decode',
				'_transient_timeout_notfortraining_status',
				'notfortraining_rewrite_version',
				'notfortraining_settings',
				'notfortraining_setup_notice',
			),
			$this->plugin_options(),
			'Every kind of plugin data exists before uninstall.'
		);
		$this->assertCount( 2, $this->plugin_user_meta() );

		define( 'WP_UNINSTALL_PLUGIN', plugin_basename( NOTFORTRAINING_FILE ) );
		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertSame( array(), $this->plugin_options() );
		$this->assertSame( array(), $this->plugin_user_meta() );
		foreach ( array( 'notfortraining_status', 'notfortraining_cache_purged', 'notfortraining_heic_decode' ) as $transient ) {
			$this->assertFalse( get_transient( $transient ), $transient );
		}
		$this->assertFalse( get_option( 'notfortraining_settings' ) );

		$this->assertNotFalse( get_option( 'blogname' ) );
		$this->assertSame( 'Kept', get_user_meta( $admins[0], 'nickname', true ) );
	}
}
