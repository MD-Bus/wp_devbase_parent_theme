<?php

// Sends a submission to a single SMTP destination row — the
// email itself is email.php's (one template for every form, no per-form
// ones; that's the whole point of a shared dispatch layer), sent via
// wp_mail(). wp_mail() automatically routes through this theme's existing
// SMTP transport (inc/theme-settings/smtp/mailer.php's phpmailer_init
// hook) whenever smtp_enabled is on, or through the Email API
// (inc/theme-settings/smtp/api.php's pre_wp_mail filter) when that is on —
// no mail-transport code here. The type is still called `smtp` in saved
// rows; the admin sees it as "Email".

/**
 * @param array  $row       A single row from Form Destinations' `destinations`
 *                           repeater (type === 'smtp'): label, to_email.
 * @param string $form_name
 * @param array  $content   The submission's field => [aria_label, value] map.
 * @param int    $post_id   The submission, for the email's date and its link to Submissions.
 * @return array{success: bool, label: string, message: string}
 */
function devbase_forms_dispatch_smtp( array $row, $form_name, array $content, $post_id = 0 ) {
	if ( empty( $row['to_email'] ) ) {
		$message = sprintf( 'Email destination "%s" has no To address.', $row['label'] ?? '' );
		error_log( '[Dev Base Forms] ' . $message );
		return array( 'success' => false, 'label' => __( 'Email', 'devbase_parent_theme' ), 'message' => $message );
	}

	$label = ! empty( $row['label'] ) ? $row['label'] : $row['to_email'];

	$html    = devbase_forms_email_html( $form_name, $content, $post_id );
	$subject = devbase_forms_email_subject( $form_name, $content );

	$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
	$reply_to = devbase_forms_reply_to( $content, $form_name );

	// Pressing Reply answers the person who filled in the form, not the site's own From address.
	if ( '' !== $reply_to ) {
		$headers[] = 'Reply-To: ' . $reply_to;
	}

	$sent = wp_mail( $row['to_email'], $subject, $html, $headers );

	$message = sprintf( 'Email "%s" (%s): %s', $label, $row['to_email'], $sent ? 'sent' : 'failed' );
	error_log( '[Dev Base Forms] ' . $message );

	return array( 'success' => $sent, 'label' => $label, 'message' => $message );
}

/**
 * The submitter's address for a notification's Reply-To: the field named `email`, else the first
 * field whose name contains "email", when its value is a valid address. '' when there is none.
 *
 * Only a value that passes is_email() is used, and it is re-checked after the filter, so a
 * submitted value can never carry a line break into the mail headers.
 *
 * @param array  $content   The submission's field => [aria_label, value] map.
 * @param string $form_name The form.
 * @return string
 */
function devbase_forms_reply_to( array $content, $form_name = '' ) {
	$names = array_keys( $content );
	usort( $names, function ( $a, $b ) {
		return ( 'email' !== strtolower( (string) $a ) ) <=> ( 'email' !== strtolower( (string) $b ) );
	} );

	$found = '';

	foreach ( $names as $name ) {
		if ( false === stripos( (string) $name, 'email' ) || ! is_array( $content[ $name ] ) ) {
			continue;
		}

		$value = $content[ $name ]['value'] ?? '';

		if ( is_string( $value ) && is_email( trim( $value ) ) ) {
			$found = trim( $value );
			break;
		}
	}

	$found = (string) apply_filters( 'devbase/forms/reply_to', $found, $content, $form_name );

	return ( '' !== $found && is_email( $found ) && ! preg_match( '/[\r\n,;<>]/', $found ) ) ? $found : '';
}
