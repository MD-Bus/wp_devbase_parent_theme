<?php

// Sends a submission to a single SMTP destination row — formats the
// generic $content map as an HTML key/value table (no per-form templates;
// that's the whole point of a shared dispatch layer) and sends via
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
 * @return array{success: bool, label: string, message: string}
 */
function devbase_forms_dispatch_smtp( array $row, $form_name, array $content ) {
	if ( empty( $row['to_email'] ) ) {
		$message = sprintf( 'Email destination "%s" has no To address.', $row['label'] ?? '' );
		error_log( '[Dev Base Forms] ' . $message );
		return array( 'success' => false, 'label' => __( 'Email', 'devbase_parent_theme' ), 'message' => $message );
	}

	$label = ! empty( $row['label'] ) ? $row['label'] : $row['to_email'];

	$rows = '';
	foreach ( $content as $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}
		$field_label = isset( $field['aria_label'] ) ? $field['aria_label'] : '';
		$value       = isset( $field['value'] ) ? $field['value'] : '';

		if ( isset( $field['files'] ) ) {
			$rows .= sprintf( '<tr><td style="padding:6px 12px;font-weight:bold;vertical-align:top;">%s</td><td style="padding:6px 12px;">%s</td></tr>', esc_html( $field_label ), devbase_forms_email_files( (array) $field['files'] ) );
			continue;
		}

		$value       = is_array( $value ) ? implode( "\n", array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value;

		$rows .= sprintf(
			'<tr><td style="padding:6px 12px;font-weight:bold;vertical-align:top;">%s</td><td style="padding:6px 12px;">%s</td></tr>',
			esc_html( $field_label ),
			nl2br( esc_html( $value ) )
		);
	}

	$html = sprintf(
		'<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;">%s</table>',
		$rows
	);

	$subject = sprintf(
		/* translators: %s: form name */
		__( 'New submission: %s', 'devbase_parent_theme' ),
		$form_name
	);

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

/** The files of one field, for the email: a line and a "View file" button each. Not attached: a few photos would be refused by the receiving server. */
function devbase_forms_email_files( array $files ) {
	$html = '';

	foreach ( $files as $file ) {
		$html .= sprintf(
			'<div style="margin:0 0 12px;">%s <span style="color:#666;">(%s)</span><br><a href="%s" style="display:inline-block;margin-top:4px;padding:7px 14px;background:#1d2327;color:#ffffff;text-decoration:none;border-radius:4px;font-size:13px;">%s</a></div>',
			esc_html( (string) ( $file['name'] ?? '' ) ),
			esc_html( (string) size_format( (int) ( $file['size'] ?? 0 ) ) ),
			esc_url( (string) ( $file['url'] ?? '' ) ),
			esc_html__( 'View file', 'devbase_parent_theme' )
		);
	}

	if ( '' !== $html ) {
		$days  = devbase_form_file_link_days();
		$html .= '<div style="color:#666;font-size:12px;">' . esc_html( sprintf(
			/* translators: %d: a number of days. */
			_n( 'Anyone with this email can open these files for %d day. After that, open them from Submissions on the site.', 'Anyone with this email can open these files for %d days. After that, open them from Submissions on the site.', $days, 'devbase_parent_theme' ),
			$days
		) ) . '</div>';
	}

	return $html;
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
