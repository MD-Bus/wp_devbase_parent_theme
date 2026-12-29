<?php

// Files sent with a form (a field of 'type' => 'file', inc/helpers/forms/files.php), once the submission is accepted.
//
//   Kept      in uploads/devbase-form-files/, each under a long random name with no extension. The folder is closed to the
//             web (.htaccess). Nginx ignores that, so the name ('key') is never shown: a link carries the file's 'id', which
//             says nothing about where it is, and an expired link leads nowhere. Not in the Media Library: a visitor's photo or CV is not site content. An administrator can copy an image there from the submission.
//   Opened    only through admin-ajax.php?action=devbase_form_file. Either with a signed link, which works without logging
//             in for devbase_form_file_link_days() days (the email's button, the webhook's url), or by a logged-in
//             administrator at any time. A link is made when a submission is sent, so Resend sends fresh ones.
//   Deleted   with the submission: by hand, by the Retention Policy, or by an Erase Personal Data request.
//
// In the submission's stored content, a file field is
//   'photos' => [ 'aria_label' => 'Photos', 'value' => [ 'kim.jpg' ], 'files' => [ [ 'id', 'key', 'name', 'type', 'size' ] ] ]
// so everything that shows a submission still finds a readable 'value'.

/** Where the files are kept. Created, closed to the web, on first use. '' when it cannot be. */
function devbase_form_files_dir() {
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( $uploads['basedir'] ) . 'devbase-form-files';

	if ( ! wp_mkdir_p( $dir ) ) {
		return '';
	}

	if ( ! file_exists( $dir . '/.htaccess' ) ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		// phpcs:enable
	}

	return $dir;
}

/** A stored file's path, or '' (a key is 40 hexadecimal characters, so it can never leave the folder). */
function devbase_form_file_path( $key ) {
	return is_string( $key ) && preg_match( '/^[a-f0-9]{40}$/D', $key ) ? devbase_form_files_dir() . '/' . $key : '';
}

/**
 * Moves the files of an accepted submission into the folder. All or nothing.
 *
 * @param array $content As built by devbase_form_build_content().
 * @return array|false The content to store, or false when a file could not be kept.
 */
function devbase_form_keep_files( array $content ) {
	$kept = array();

	foreach ( $content as $name => $field ) {
		if ( ! is_array( $field ) || ! isset( $field['files'] ) ) {
			continue;
		}

		$files = array();

		foreach ( (array) $field['files'] as $file ) {
			$key  = bin2hex( random_bytes( 20 ) );
			$path = '' !== devbase_form_files_dir() ? devbase_form_file_path( $key ) : '';
			$tmp  = (string) ( $file['tmp'] ?? '' );
			$ok   = '' !== $path && devbase_form_is_upload( $tmp ) && ( is_uploaded_file( $tmp ) ? move_uploaded_file( $tmp, $path ) : copy( $tmp, $path ) );

			if ( ! $ok ) {
				array_map( 'devbase_form_delete_file', $kept );
				error_log( '[Dev Base Forms] A file sent with a form could not be saved in uploads/devbase-form-files.' );

				return false;
			}

			chmod( $path, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			$kept[]  = $key;
			$files[] = array( 'id' => bin2hex( random_bytes( 10 ) ), 'key' => $key, 'name' => $file['name'], 'type' => $file['type'], 'size' => (int) $file['size'] );
		}

		$content[ $name ] = array( 'aria_label' => $field['aria_label'], 'value' => wp_list_pluck( $files, 'name' ), 'files' => $files );
	}

	return $content;
}

function devbase_form_delete_file( $key ) {
	$path = devbase_form_file_path( $key );

	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Every file of some submission content, in order.
 *
 * @return array<int, array{id: string, key: string, name: string, type: string, size: int}>
 */
function devbase_form_content_files( $content ) {
	$files = array();

	foreach ( is_array( $content ) ? $content : array() as $field ) {
		foreach ( is_array( $field ) && is_array( $field['files'] ?? null ) ? $field['files'] : array() as $file ) {
			if ( is_array( $file ) && ! empty( $file['id'] ) && '' !== devbase_form_file_path( $file['key'] ?? '' ) ) {
				$files[] = array( 'id' => (string) $file['id'], 'key' => $file['key'], 'name' => (string) ( $file['name'] ?? '' ), 'type' => (string) ( $file['type'] ?? '' ), 'size' => (int) ( $file['size'] ?? 0 ) );
			}
		}
	}

	return $files;
}

/** The files of a stored submission. */
function devbase_form_submission_files( $post_id ) {
	return 'form_data' === get_post_type( $post_id ) ? devbase_form_content_files( json_decode( (string) get_post_meta( $post_id, 'content', true ), true ) ) : array();
}

// Deleting a submission for good deletes its files, whoever does it.
add_action( 'before_delete_post', function ( $post_id ) {
	foreach ( devbase_form_submission_files( $post_id ) as $file ) {
		devbase_form_delete_file( $file['key'] );
	}
} );

// ---- Links ----

/** How many days a signed link works without logging in. */
function devbase_form_file_link_days() {
	return max( 1, (int) apply_filters( 'devbase/forms/file_link_days', 30 ) );
}

function devbase_form_file_signature( $post_id, $id, $expires ) {
	return hash_hmac( 'sha256', 'devbase_form_file|' . (int) $post_id . '|' . $id . '|' . (int) $expires, wp_salt( 'auth' ) );
}

/**
 * The address of a file.
 *
 * @param int    $post_id The submission.
 * @param string $id      The file's ID.
 * @param bool   $signed  True: for an email or a webhook, opens without logging in until it expires.
 *                        False: for the admin screens, opens for an administrator only.
 */
function devbase_form_file_url( $post_id, $id, $signed = true ) {
	$args = array( 'action' => 'devbase_form_file', 's' => (int) $post_id, 'f' => $id );

	if ( $signed ) {
		$args['e'] = time() + devbase_form_file_link_days() * DAY_IN_SECONDS;
		$args['k'] = devbase_form_file_signature( $post_id, $id, $args['e'] );
	}

	return add_query_arg( $args, admin_url( 'admin-ajax.php' ) );
}

/**
 * The content as a destination receives it: each file with its link, and 'value' the plain list of those links, for a
 * receiver that only reads 'value'.
 */
function devbase_form_content_with_links( $post_id, array $content ) {
	foreach ( $content as $name => $field ) {
		if ( ! is_array( $field ) || ! isset( $field['files'] ) ) {
			continue;
		}

		$files = array();

		foreach ( devbase_form_content_files( array( $field ) ) as $file ) {
			$files[] = array( 'name' => $file['name'], 'type' => $file['type'], 'size' => $file['size'], 'url' => devbase_form_file_url( $post_id, $file['id'] ) );
		}

		$content[ $name ]['value'] = wp_list_pluck( $files, 'url' );
		$content[ $name ]['files'] = $files;
	}

	return $content;
}

/** 'signed' | 'admin' when this request may open the file, 'expired' for a genuine link that is too old, else ''. */
function devbase_form_file_access( $post_id, $id, $expires, $signature ) {
	$genuine = '' !== $signature && hash_equals( devbase_form_file_signature( $post_id, $id, $expires ), $signature );

	if ( $genuine && $expires >= time() ) {
		return 'signed';
	}

	if ( current_user_can( 'manage_options' ) ) {
		return 'admin';
	}

	return $genuine ? 'expired' : '';
}

add_action( 'wp_ajax_devbase_form_file', 'devbase_form_serve_file' );
add_action( 'wp_ajax_nopriv_devbase_form_file', 'devbase_form_serve_file' );

function devbase_form_serve_file() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signature, or the capability, is the check. Nothing is changed.
	$text      = function ( $key ) {
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	};
	$post_id   = absint( $text( 's' ) );
	$id        = $text( 'f' );
	$access    = devbase_form_file_access( $post_id, $id, (int) $text( 'e' ), $text( 'k' ) );
	$found     = wp_list_filter( devbase_form_submission_files( $post_id ), array( 'id' => $id ) );
	$file      = reset( $found );
	$path      = $file ? devbase_form_file_path( $file['key'] ) : '';
	// phpcs:enable

	nocache_headers();
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Referrer-Policy: no-referrer' ); // the link is the key: it is not passed on

	if ( 'expired' === $access ) {
		wp_die( esc_html__( 'This link has expired. An administrator can still open the file from Theme Settings > Submissions.', 'devbase_parent_theme' ), esc_html__( 'Link expired', 'devbase_parent_theme' ), array( 'response' => 410 ) );
	}

	// The same answer for a wrong link and a deleted file.
	if ( '' === $access || ! $file || ! is_file( $path ) ) {
		wp_die( esc_html__( 'This file does not exist, or was deleted.', 'devbase_parent_theme' ), esc_html__( 'File not found', 'devbase_parent_theme' ), array( 'response' => 404 ) );
	}

	$inline = 0 === strpos( $file['type'], 'image/' ) || 'application/pdf' === $file['type'];

	header( 'Content-Type: ' . ( in_array( $file['type'], DEVBASE_FORM_FILE_TYPES, true ) ? $file['type'] : 'application/octet-stream' ) );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( array( '"', '\\', "\r", "\n" ), '', remove_accents( $file['name'] ) ) . '"; filename*=UTF-8\'\'' . rawurlencode( $file['name'] ) );
	header( 'Content-Length: ' . filesize( $path ) );

	if ( 'application/pdf' !== $file['type'] ) { // a browser's PDF viewer does not open in a sandbox
		header( "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox" );
	}

	while ( ob_get_level() ) {
		ob_end_clean();
	}

	readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
	exit;
}

// ---- The submission's screen ----

/** A file field, for the two screens that show a submission: a thumbnail, View file, and Add to Media Library. */
function devbase_form_files_html( $post_id, array $field ) {
	$media = (array) get_post_meta( $post_id, '_devbase_file_media', true );
	$html  = '';

	foreach ( devbase_form_content_files( array( $field ) ) as $file ) {
		$url   = devbase_form_file_url( $post_id, $file['id'], false );
		$image = 0 === strpos( $file['type'], 'image/' );
		$html .= '<li style="display:flex;align-items:center;gap:12px;margin:0 0 10px">';

		if ( $image ) {
			$html .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $url ) . '" alt="" loading="lazy" style="display:block;width:64px;height:64px;object-fit:cover;border-radius:6px"></a>';
		}

		$html .= '<span><strong style="word-break:break-word">' . esc_html( $file['name'] ) . '</strong> <span class="description">' . esc_html( (string) size_format( $file['size'] ) ) . '</span><br>'
			. '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View file', 'devbase_parent_theme' ) . '</a>';

		$copy = (int) ( $media[ $file['id'] ] ?? 0 );

		if ( $copy && 'attachment' === get_post_type( $copy ) ) {
			$html .= ' · <a href="' . esc_url( (string) get_edit_post_link( $copy, 'url' ) ) . '">' . esc_html__( 'In the Media Library', 'devbase_parent_theme' ) . '</a>';
		} elseif ( $image && current_user_can( 'upload_files' ) ) {
			$html .= ' · <a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'devbase_form_file_media', 's' => (int) $post_id, 'f' => $file['id'] ), admin_url( 'admin-post.php' ) ), 'devbase_form_file_media_' . $file['id'] ) ) . '">' . esc_html__( 'Add to Media Library', 'devbase_parent_theme' ) . '</a>';
		}

		$html .= '</span></li>';
	}

	return '' === $html ? '—' : '<ul style="margin:0;padding:0;list-style:none">' . $html . '</ul>';
}

/**
 * Copies a submitted image into the Media Library, for use on the site. The copy is the site's own: it stays when the
 * submission is deleted.
 *
 * @return int|WP_Error The attachment.
 */
function devbase_form_file_to_media( $post_id, $id ) {
	$found = wp_list_filter( devbase_form_submission_files( $post_id ), array( 'id' => $id ) );
	$file  = reset( $found );
	$path  = $file ? devbase_form_file_path( $file['key'] ) : '';

	if ( ! $file || 0 !== strpos( $file['type'], 'image/' ) || ! is_file( $path ) ) {
		return new WP_Error( 'devbase_no_file', __( 'This file does not exist, or was deleted.', 'devbase_parent_theme' ) );
	}

	$media = array_filter( (array) get_post_meta( $post_id, '_devbase_file_media', true ) );

	if ( 'attachment' === get_post_type( (int) ( $media[ $id ] ?? 0 ) ) && ! empty( $media[ $id ] ) ) {
		return (int) $media[ $id ];
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$tmp = wp_tempnam( $file['name'] );
	copy( $path, $tmp );
	$attachment = media_handle_sideload( array( 'name' => $file['name'], 'tmp_name' => $tmp ), 0 );

	if ( is_wp_error( $attachment ) ) {
		wp_delete_file( $tmp );

		return $attachment;
	}

	$media[ $id ] = $attachment;
	update_post_meta( $post_id, '_devbase_file_media', $media );

	return $attachment;
}

add_action( 'admin_post_devbase_form_file_media', function () {
	$post_id = isset( $_GET['s'] ) ? absint( $_GET['s'] ) : 0;
	$id      = isset( $_GET['f'] ) && is_string( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : '';

	check_admin_referer( 'devbase_form_file_media_' . $id );

	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'devbase_parent_theme' ), 403 );
	}

	$result = devbase_form_file_to_media( $post_id, $id );

	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
	}

	wp_safe_redirect( wp_get_referer() ?: (string) get_edit_post_link( $result, 'url' ) );
	exit;
} );
