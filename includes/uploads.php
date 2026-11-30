<?php
/**
 * Uploads: a ceiling on the largest image the site generates and lists,
 * GPS stripping, and (opt-in) deleting the uploaded original once a scaled
 * copy exists.
 *
 * @package NotForTraining
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'big_image_size_threshold', 'notfortraining_big_image_size_threshold', 999 );
add_filter( 'intermediate_image_sizes_advanced', 'notfortraining_intermediate_image_sizes', 999 );
add_filter( 'max_srcset_image_width', 'notfortraining_max_srcset_image_width', 999 );
add_filter( 'wp_handle_upload', 'notfortraining_handle_upload_strip_gps' );
add_filter( 'wp_generate_attachment_metadata', 'notfortraining_delete_original_image', 10, 3 );
add_filter( 'wp_generate_attachment_metadata', 'notfortraining_strip_gps_generated_files', 20, 3 );
add_filter( 'wp_handle_upload_prefilter', 'notfortraining_refuse_undecodable_heic' );
add_filter( 'wp_handle_sideload_prefilter', 'notfortraining_refuse_undecodable_heic' );

/**
 * The image cap in px, or 0 when it's off.
 *
 * @return int
 */
function notfortraining_image_cap() {
	return (int) notfortraining_get_option( 'max_image_size' );
}

/**
 * Uploads larger than the cap are scaled down to it (WordPress's "-scaled"
 * file), which becomes the "full" size. With the cap off, WordPress's own
 * threshold (2560 by default) applies.
 *
 * @param int|false $threshold Current threshold.
 * @return int|false
 */
function notfortraining_big_image_size_threshold( $threshold ) {
	$cap = notfortraining_image_cap();
	return $cap > 0 ? $cap : $threshold;
}

/**
 * Don't generate core's large sizes above the cap. WordPress makes
 * sub-sizes from the uploaded original, not the scaled file, so without
 * this 2048x2048 would be the largest file on the server. (1536x1536 goes
 * too when the cap is set below 1536.) Sizes registered by themes and
 * plugins are left alone.
 *
 * @param array<string, array{width: int, height: int, crop: bool|array}> $sizes Sizes to generate.
 * @return array
 */
function notfortraining_intermediate_image_sizes( $sizes ) {
	$cap = notfortraining_image_cap();
	if ( $cap <= 0 || ! is_array( $sizes ) ) {
		return $sizes;
	}
	unset( $sizes['2048x2048'] );
	if ( $cap < 1536 ) {
		unset( $sizes['1536x1536'] );
	}
	return $sizes;
}

/**
 * Srcset stops at the cap, so larger files made before the plugin was
 * active are never offered to browsers.
 *
 * @param int $max_width Current maximum.
 * @return int
 */
function notfortraining_max_srcset_image_width( $max_width ) {
	$cap = notfortraining_image_cap();
	return $cap > 0 ? min( (int) $max_width, $cap ) : $max_width;
}

/**
 * Strip GPS from new JPEG and HEIC/HEIF uploads before any size is made
 * from them, so no published file says where a photo was taken.
 * wp_handle_upload runs for uploads, sideloads and wp_upload_bits() (media
 * library, block editor, importers).
 *
 * @param array{file?: string, url?: string, type?: string, error?: string} $upload Upload result.
 * @return array
 */
function notfortraining_handle_upload_strip_gps( $upload ) {
	if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || ! notfortraining_get_option( 'strip_gps' ) ) {
		return $upload;
	}
	$format = notfortraining_gps_format( $upload['file'], (string) ( $upload['type'] ?? '' ) );
	if ( '' !== $format ) {
		notfortraining_strip_gps_file( $upload['file'], $format );
	}
	return $upload;
}

/**
 * Opt-in: don't keep the original of a new upload WordPress scaled or
 * rotated, so the "-scaled" file is the largest copy the server holds. New
 * uploads only ("create"), never edits or regeneration. The image editor's
 * "restore original" can't go back past the scaled file afterwards.
 *
 * @param array  $metadata      Attachment metadata.
 * @param int    $attachment_id Attachment ID.
 * @param string $context       "create" or "update".
 * @return array
 */
function notfortraining_delete_original_image( $metadata, $attachment_id, $context = 'create' ) {
	if ( 'create' !== $context || empty( $metadata['original_image'] ) || ! notfortraining_get_option( 'delete_originals' ) ) {
		return $metadata;
	}

	$attached = get_attached_file( $attachment_id );
	if ( ! $attached ) {
		return $metadata;
	}

	$original = path_join( dirname( $attached ), wp_basename( $metadata['original_image'] ) );
	if ( $original !== $attached && is_file( $original ) ) {
		wp_delete_file( $original );
	}
	if ( ! file_exists( $original ) ) {
		unset( $metadata['original_image'] );
	}
	return $metadata;
}

/**
 * Second GPS pass, after WordPress has made every size: the main file, each
 * file in "sizes", and original_image if it's still on disk. JPEGs and
 * HEIC/HEIF files are handled; a HEIC original WordPress kept after
 * converting it to JPEG is neutralized in place.
 *
 * The wp_handle_upload hook only sees the file as uploaded, so this catches what it
 * can't: HEIC (and other) uploads WordPress converts to JPEG while making
 * sizes, and sizes an image editor copied GPS into from an original that
 * reached the library some other way. Runs after the original-deletion
 * filter (priority 10), so a deleted original is skipped.
 *
 * Other formats are skipped by extension and mime type without being read.
 * Already-clean files are read once and never written, so a second pass is
 * cheap and changes nothing.
 *
 * @param array  $metadata      Attachment metadata.
 * @param int    $attachment_id Attachment ID.
 * @param string $context       "create" or "update".
 * @return array Metadata, unchanged.
 */
function notfortraining_strip_gps_generated_files( $metadata, $attachment_id, $context = 'create' ) {
	unset( $context );
	if ( is_array( $metadata ) && notfortraining_get_option( 'strip_gps' ) ) {
		notfortraining_strip_gps_attachment_files( $attachment_id, $metadata );
	}
	return $metadata;
}

/**
 * Strip GPS from every JPEG and HEIC/HEIF file of an attachment.
 *
 * @param int   $attachment_id Attachment ID.
 * @param array $metadata      Attachment metadata.
 * @return array<string, string> Absolute path => "stripped", "none" or "error".
 */
function notfortraining_strip_gps_attachment_files( $attachment_id, array $metadata ) {
	$main = get_attached_file( $attachment_id );
	if ( ! $main ) {
		return array();
	}
	$dir = dirname( $main );

	// path => mime type, when the metadata gives one.
	$files = array( $main => '' );
	if ( ! empty( $metadata['file'] ) && ! path_is_absolute( $metadata['file'] ) ) {
		$uploads = wp_get_upload_dir();
		$files[ path_join( $uploads['basedir'], $metadata['file'] ) ] = '';
	}
	foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
		if ( ! empty( $size['file'] ) ) {
			$files[ path_join( $dir, wp_basename( $size['file'] ) ) ] = (string) ( $size['mime-type'] ?? '' );
		}
	}
	if ( ! empty( $metadata['original_image'] ) ) {
		$files[ path_join( $dir, wp_basename( $metadata['original_image'] ) ) ] = '';
	}

	$results = array();
	foreach ( $files as $file => $mime ) {
		$format = notfortraining_gps_format( $file, $mime );
		if ( '' === $format || ! is_file( $file ) ) {
			continue;
		}
		$results[ $file ] = notfortraining_strip_gps_file( $file, $format );
	}
	return $results;
}

/**
 * Transient that caches whether this server can decode HEIC.
 *
 * @return string
 */
function notfortraining_heic_decode_transient() {
	return 'notfortraining_heic_decode';
}

/**
 * Whether this server can actually open a HEIC file, not just whether it
 * says it can. Some hosts' ImageMagick lists HEIC but fails with
 * "Unsupported codec" on load, so wp_image_editor_supports() is true while
 * every HEIC upload is stored full size with no smaller copies. This loads
 * a tiny HEIC shipped with the plugin (assets/heic-check.heic; only read,
 * never changed) the way an upload would.
 *
 * Cached for a day. The cached answer records the plugin version, so an
 * update (however it's installed) checks again.
 *
 * @return bool
 */
function notfortraining_can_decode_heic() {
	$cached = get_transient( notfortraining_heic_decode_transient() );
	if ( is_array( $cached ) && NOTFORTRAINING_VERSION === ( $cached['version'] ?? '' ) ) {
		return ! empty( $cached['ok'] );
	}

	$ok     = false;
	$editor = wp_get_image_editor( NOTFORTRAINING_DIR . 'assets/heic-check.heic' );
	if ( ! is_wp_error( $editor ) && true === $editor->load() ) {
		$size = $editor->get_size();
		$ok   = ! empty( $size['width'] ) && ! empty( $size['height'] );
	}

	set_transient(
		notfortraining_heic_decode_transient(),
		array(
			'version' => NOTFORTRAINING_VERSION,
			'ok'      => $ok,
		),
		DAY_IN_SECONDS
	);
	return $ok;
}

/**
 * Whether a file is HEIC/HEIF by its contents, whatever its name. AVIF uses
 * the same container (and the mif1 brand), so it's ruled out by brand.
 *
 * @param string $file Path.
 * @return bool
 */
function notfortraining_is_heic_file( $file ) {
	if ( ! is_string( $file ) || '' === $file || ! is_readable( $file ) ) {
		return false;
	}
	$head = file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file, first bytes only.
	if ( ! is_string( $head ) || ! notfortraining_is_heif_ftyp( $head ) ) {
		return false;
	}
	$size = notfortraining_read_uint( $head, 0, 4, false );
	for ( $i = 8; $i + 4 <= $size; $i += 4 ) {
		if ( in_array( substr( $head, $i, 4 ), array( 'avif', 'avis' ), true ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Refuse a HEIC/HEIF upload the server can't decode while the size cap is
 * on: WordPress would keep it full size, with no resized copies, and the
 * cap would never apply. With the cap off it goes through as before.
 *
 * Runs for media uploads and for sideloads (the REST API's raw-body
 * uploads, media_sideload_image()).
 *
 * @param array{name?: string, tmp_name?: string, error?: mixed} $file Uploaded file.
 * @return array
 */
function notfortraining_refuse_undecodable_heic( $file ) {
	if ( ! is_array( $file ) || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) ) {
		return $file;
	}
	if ( notfortraining_image_cap() <= 0 || ! notfortraining_is_heic_file( $file['tmp_name'] ) || notfortraining_can_decode_heic() ) {
		return $file;
	}
	$file['error'] = __( "Your server can't convert iPhone photos (HEIC), so this one can't be resized to protect it. On your iPhone, go to Settings > Camera > Formats and choose Most Compatible, or save the photo as a JPEG first, then upload it again.", 'not-for-training' );
	return $file;
}

/**
 * How many HEIC/HEIF attachments have no generated sizes, i.e. are stored
 * only as the uploaded file.
 *
 * @return int
 */
function notfortraining_count_unresized_heic() {
	$ids = get_posts(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'post_mime_type'         => array( 'image/heic', 'image/heif' ),
			'fields'                 => 'ids',
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);
	if ( ! $ids ) {
		return 0;
	}
	update_meta_cache( 'post', $ids );
	$count = 0;
	foreach ( $ids as $id ) {
		$meta = wp_get_attachment_metadata( $id );
		if ( empty( $meta['sizes'] ) ) {
			++$count;
		}
	}
	return $count;
}

/**
 * How many attachments still have their full-size original on disk: the
 * metadata names an original_image and that file exists next to the
 * attached file.
 *
 * @return int
 */
function notfortraining_count_kept_originals() {
	$ids = get_posts(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Status check, cached for 10 minutes.
			'meta_query'             => array(
				array(
					'key'     => '_wp_attachment_metadata',
					'value'   => '"original_image"',
					'compare' => 'LIKE',
				),
			),
		)
	);
	if ( ! $ids ) {
		return 0;
	}
	update_meta_cache( 'post', $ids );
	$count = 0;
	foreach ( $ids as $id ) {
		$meta     = wp_get_attachment_metadata( $id );
		$attached = get_attached_file( $id );
		if ( empty( $meta['original_image'] ) || ! $attached ) {
			continue;
		}
		if ( is_file( path_join( dirname( $attached ), wp_basename( $meta['original_image'] ) ) ) ) {
			++$count;
		}
	}
	return $count;
}
