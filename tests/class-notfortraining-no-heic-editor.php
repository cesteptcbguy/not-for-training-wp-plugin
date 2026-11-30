<?php
/**
 * Test double: an Imagick editor that claims every format, as DreamHost's
 * does, but fails to load HEIC with "Unsupported codec". It counts load
 * attempts so tests can see when the decode check really runs.
 *
 * @package NotForTraining
 */

defined( 'ABSPATH' ) || exit;

/**
 * Imagick stand-in that lists HEIC but can't decode it.
 */
class NotForTraining_No_Heic_Editor extends NotForTraining_Fake_Imagick_Editor {

	/**
	 * Load attempts since the last reset.
	 *
	 * @var int
	 */
	public static $loads = 0;

	/**
	 * Fails for HEIC/HEIF files, loads anything else.
	 *
	 * @return true|WP_Error
	 */
	public function load() {
		++self::$loads;
		if ( in_array( strtolower( pathinfo( $this->file, PATHINFO_EXTENSION ) ), array( 'heic', 'heif' ), true ) ) {
			return new WP_Error( 'invalid_image', 'no decode delegate for this image format `HEIC\' (Unsupported codec)' );
		}
		return parent::load();
	}
}
