<?php

// devbase_form_build_content() — turns $_POST (or any array of raw
// submitted values) into the $content shape devbase_form_log_submission()
// expects, so a form author never hand-writes that array structure or
// re-picks the right sanitizer per field.
//
// Can't be fully automatic: aria_label is an HTML attribute PHP never
// sees in $_POST, so the caller still supplies a field_name => label map
// — what this function automates is the array shaping and the
// sanitization, not label discovery.

/**
 * @param array $post   Usually $_POST. Read raw and unslashed here — do
 *                       not pre-sanitize before calling this.
 * @param array $fields Map of field_name => label, OR
 *                       field_name => [ 'label' => string, 'sanitize' => callable ].
 *                       Omitting 'sanitize' defaults to sanitize_text_field().
 *                       Example:
 *                       [
 *                           'name'    => 'Name',
 *                           'email'   => [ 'label' => 'Email Address', 'sanitize' => 'sanitize_email' ],
 *                           'message' => [ 'label' => 'Message', 'sanitize' => 'sanitize_textarea_field' ],
 *                       ]
 *                       A field with 'type' => 'file' takes the settings documented in files.php.
 * @param array|null $files The uploaded files, as in $_FILES. Null reads $_FILES.
 * @return array Shaped for devbase_form_log_submission()'s $content param. A file field's entry also has 'files', and
 *               'error' when a file was refused: the submission is then not stored.
 */
function devbase_form_build_content( array $post, array $fields, $files = null ) {
	$content = array();

	foreach ( $fields as $field_name => $spec ) {
		if ( devbase_form_is_file_field( $spec ) ) {
			$sent                   = devbase_form_collect_files( (string) $field_name, $spec, is_array( $files ) ? $files : $_FILES ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the callers verify it.
			$content[ $field_name ] = array(
				'aria_label' => $spec['label'] ?? $field_name,
				'value'      => wp_list_pluck( $sent['files'], 'name' ),
				'files'      => $sent['files'],
			) + ( '' !== $sent['error'] ? array( 'error' => $sent['error'] ) : array() );
			continue;
		}

		if ( is_array( $spec ) ) {
			$label    = isset( $spec['label'] ) ? $spec['label'] : $field_name;
			$sanitize = isset( $spec['sanitize'] ) && is_callable( $spec['sanitize'] ) ? $spec['sanitize'] : 'sanitize_text_field';
		} else {
			$label    = $spec;
			$sanitize = 'sanitize_text_field';
		}

		$raw = isset( $post[ $field_name ] ) ? wp_unslash( $post[ $field_name ] ) : '';

		// A field posted as an array (name[]=x) reaches a string sanitizer as an array, which is a
		// fatal error in PHP 8 (a visitor could make any form answer 500). WordPress's string
		// sanitizers get '' instead; a custom sanitize callable meant for a list receives it unchanged.
		$string_sanitizers = array( 'sanitize_text_field', 'sanitize_textarea_field', 'sanitize_email', 'sanitize_key', 'sanitize_title', 'sanitize_file_name', 'sanitize_user', 'esc_url_raw', 'sanitize_url', 'wp_kses_post', 'absint', 'intval' );

		if ( ! is_scalar( $raw ) && is_string( $sanitize ) && in_array( $sanitize, $string_sanitizers, true ) ) {
			$raw = '';
		}

		$content[ $field_name ] = array(
			'aria_label' => $label,
			'value'      => call_user_func( $sanitize, $raw ),
		);
	}

	return $content;
}
