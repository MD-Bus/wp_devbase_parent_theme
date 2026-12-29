<?php

// What a form's notification email looks like: a header with the site's logo or name, who sent what and when, one
// table with a row per field in alternating colours, and buttons to reply and to open the submission. The same for
// every form; smtp.php sends it.
//
// Email programs are not browsers: Outlook on Windows ignores most CSS, and Gmail drops what it does not know. So the
// layout is tables, every style is inline, every background is also a bgcolor, and there is no SVG and no WebP.
//
// Everything a visitor typed is escaped here, and nothing typed is ever made into a web link.

/**
 * The site's look in its form emails. Without the filter: WooCommerce's own email logo and colour when a logo is set
 * there, else the site's name in text, on a dark neutral.
 *
 * @param string $form_name The form.
 * @return array{name: string, logo: string, color: string, footer: string} `logo` is the address of a PNG, JPG or GIF ('' for
 *               the name in text), `color` is #rrggbb, `footer` is plain text.
 */
function devbase_forms_email_brand( $form_name = '' ) {
	$name  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	$brand = array( 'name' => $name, 'logo' => '', 'color' => '', 'footer' => '' );

	// Only with a logo: WooCommerce saves its own purple on every new shop, which is nobody's brand.
	if ( class_exists( 'WooCommerce' ) && '' !== (string) get_option( 'woocommerce_email_header_image', '' ) ) {
		$brand['logo']  = (string) get_option( 'woocommerce_email_header_image' );
		$brand['color'] = (string) get_option( 'woocommerce_email_base_color', '' );
	}

	$brand = array_merge( $brand, array_filter( (array) apply_filters( 'devbase/forms/email_brand', $brand, $form_name ), 'is_string' ) );

	if ( ! preg_match( '/\.(png|jpe?g|gif)$/i', (string) wp_parse_url( $brand['logo'], PHP_URL_PATH ) ) ) {
		$brand['logo'] = '';
	}

	if ( ! preg_match( '/^#[0-9a-f]{6}$/i', $brand['color'] ) ) {
		$brand['color'] = '#1d2327';
	}

	return $brand;
}

/** '#ffffff' or a near-black, whichever reads better on this #rrggbb. */
function devbase_forms_email_text_on( $color ) {
	$light = 0;

	foreach ( array( 1 => 0.2126, 3 => 0.7152, 5 => 0.0722 ) as $at => $weight ) {
		$part   = hexdec( substr( $color, $at, 2 ) ) / 255;
		$light += $weight * ( $part <= 0.03928 ? $part / 12.92 : pow( ( $part + 0.055 ) / 1.055, 2.4 ) );
	}

	return $light > 0.18 ? '#1d2327' : '#ffffff';
}

/** The form's name as people know it: the title of its Registered Form, else its machine name made readable. */
function devbase_forms_email_form_label( $form_name ) {
	$title = devbase_forms_get_registered_form_choices()[ $form_name ] ?? '';

	return '' !== trim( $title )
		? wp_specialchars_decode( $title, ENT_QUOTES )
		: ucwords( trim( str_replace( array( '_', '-' ), ' ', (string) $form_name ) ) );
}

/** Who filled in the form, on one line: the field `name` (or first and last name), '' when the form has none. */
function devbase_forms_email_sender( array $content ) {
	$value = function ( $key ) use ( $content ) {
		$value = is_array( $content[ $key ] ?? null ) ? ( $content[ $key ]['value'] ?? '' ) : '';

		return is_string( $value ) ? $value : '';
	};

	$name = '';

	foreach ( array( array( 'name' ), array( 'full_name' ), array( 'your_name' ), array( 'first_name', 'last_name' ) ) as $keys ) {
		$name = trim( sanitize_text_field( implode( ' ', array_map( $value, $keys ) ) ) );

		if ( '' !== $name ) {
			break;
		}
	}

	return mb_strlen( $name ) > 60 ? mb_substr( $name, 0, 59 ) . '…' : $name;
}

/** The subject: "New submission: Contact Form (Jane Doe)". */
function devbase_forms_email_subject( $form_name, array $content ) {
	$subject = sprintf(
		/* translators: %s: form name */
		__( 'New submission: %s', 'devbase_parent_theme' ),
		devbase_forms_email_form_label( $form_name )
	);
	$sender = devbase_forms_email_sender( $content );

	return '' === $sender ? $subject : $subject . ' (' . $sender . ')';
}

/** A button that Outlook also draws: the colour is on the cell, not only on the link. */
function devbase_forms_email_button( $url, $text, $background, $color, $border = '' ) {
	return sprintf(
		'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;margin:0 8px 8px 0;"><tr><td bgcolor="%1$s" style="background:%1$s;border:1px solid %2$s;border-radius:6px;"><a href="%3$s" style="display:inline-block;padding:10px 18px;font-size:14px;line-height:18px;font-weight:bold;color:%4$s;text-decoration:none;">%5$s</a></td></tr></table>',
		esc_attr( $background ),
		esc_attr( '' !== $border ? $border : $background ),
		esc_url( $url ),
		esc_attr( $color ),
		esc_html( $text )
	);
}

/** One field's value as HTML. */
function devbase_forms_email_value( array $field, $color ) {
	if ( isset( $field['files'] ) ) {
		$html = devbase_forms_email_files( (array) $field['files'], $color );
	} else {
		$value = $field['value'] ?? '';
		$value = trim( is_array( $value ) ? implode( "\n", array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value );
		$html  = is_email( $value )
			? sprintf( '<a href="%s" style="color:%s;">%s</a>', esc_url( 'mailto:' . $value ), '#ffffff' === devbase_forms_email_text_on( $color ) ? esc_attr( $color ) : '#1d2327', esc_html( $value ) )
			: nl2br( esc_html( $value ) );
	}

	return '' !== $html ? $html : '<span style="color:#6b7280;">' . esc_html__( 'Not filled in', 'devbase_parent_theme' ) . '</span>';
}

/** The files of one field: name, size and a "View file" button each. Not attached: a few photos would be refused by the receiving server. */
function devbase_forms_email_files( array $files, $color = '#1d2327' ) {
	$html = '';

	foreach ( $files as $file ) {
		$html .= sprintf(
			'<div style="margin:0 0 10px;"><div style="margin:0 0 5px;">%s <span style="color:#6b7280;">(%s)</span></div>%s</div>',
			esc_html( (string) ( $file['name'] ?? '' ) ),
			esc_html( (string) size_format( (int) ( $file['size'] ?? 0 ) ) ),
			devbase_forms_email_button( (string) ( $file['url'] ?? '' ), __( 'View file', 'devbase_parent_theme' ), $color, devbase_forms_email_text_on( $color ) )
		);
	}

	if ( '' !== $html ) {
		$days  = devbase_form_file_link_days();
		$html .= '<div style="color:#6b7280;font-size:12px;line-height:18px;">' . esc_html( sprintf(
			/* translators: %d: a number of days. */
			_n( 'Anyone with this email can open these files for %d day. After that, open them from Submissions on the site.', 'Anyone with this email can open these files for %d days. After that, open them from Submissions on the site.', $days, 'devbase_parent_theme' ),
			$days
		) ) . '</div>';
	}

	return $html;
}

/**
 * The whole email.
 *
 * @param string $form_name The form.
 * @param array  $content   The submission's field => [aria_label, value] map, files with their links.
 * @param int    $post_id   The submission, for its date and its link (0: neither).
 * @return string
 */
function devbase_forms_email_html( $form_name, array $content, $post_id = 0 ) {
	$brand    = devbase_forms_email_brand( $form_name );
	$color    = $brand['color'];
	$on_color = devbase_forms_email_text_on( $color );
	$label    = devbase_forms_email_form_label( $form_name );
	$sender   = devbase_forms_email_sender( $content );
	$reply_to = devbase_forms_reply_to( $content, $form_name );
	$post_id  = 'form_data' === get_post_type( $post_id ) ? (int) $post_id : 0;
	$font     = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";

	$rows = '';
	$odd  = false;

	foreach ( $content as $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}

		$odd   = ! $odd;
		$cell  = sprintf( 'bgcolor="%1$s" style="background:%1$s;border-bottom:1px solid #e5e7eb;padding:14px 16px;vertical-align:top;font-size:15px;line-height:23px;', $odd ? '#f3f4f6' : '#ffffff' );
		$rows .= sprintf(
			'<tr><td width="32%%" valign="top" %1$sfont-weight:bold;color:#374151;">%2$s</td><td valign="top" %1$scolor:#111827;word-break:break-word;overflow-wrap:anywhere;">%3$s</td></tr>',
			$cell,
			esc_html( (string) ( $field['aria_label'] ?? '' ) ),
			devbase_forms_email_value( $field, $color )
		);
	}

	$buttons = '';

	if ( '' !== $reply_to ) {
		$buttons .= devbase_forms_email_button(
			'mailto:' . $reply_to . '?subject=' . rawurlencode( 'Re: ' . $label ),
			/* translators: %s: a person's name or email address. */
			sprintf( __( 'Reply to %s', 'devbase_parent_theme' ), '' !== $sender ? $sender : $reply_to ),
			$color,
			$on_color
		);
	}

	if ( $post_id && function_exists( 'devbase_app_url' ) ) {
		$buttons .= devbase_forms_email_button( devbase_app_url( 'submissions', array( 'sub' => $post_id ) ), __( 'Open in Submissions', 'devbase_parent_theme' ), '#ffffff', '#1d2327', '#9ca3af' );
	}

	$date = $post_id ? (string) get_the_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $post_id ) : '';
	$line = implode( ' · ', array_diff( array( $sender, $date ), array( '' ) ) );
	$head = '' !== $brand['logo']
		? sprintf( '<img src="%s" alt="%s" width="150" style="display:inline-block;width:150px;max-width:100%%;height:auto;border:0;">', esc_url( $brand['logo'] ), esc_attr( $brand['name'] ) )
		: '<span style="font-size:19px;line-height:26px;font-weight:bold;color:#1d2327;">' . esc_html( $brand['name'] ) . '</span>';
	$foot = '' !== $brand['footer'] ? $brand['footer'] : sprintf(
		/* translators: 1: site name, 2: site address without https://. */
		__( 'Sent by the website of %1$s, %2$s', 'devbase_parent_theme' ),
		$brand['name'],
		preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) )
	);

	return '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', determine_locale() ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . esc_html( $label ) . '</title></head>'
		. '<body style="margin:0;padding:0;background:#eceef1;" bgcolor="#eceef1">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eceef1" style="background:#eceef1;"><tr><td align="center" style="padding:24px 12px;' . $font . '">'
		. '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;">'
		. '<tr><td align="center" style="padding:4px 0 20px;' . $font . '">' . $head . '</td></tr>'
		. '<tr><td bgcolor="' . $color . '" style="background:' . $color . ';padding:22px 24px;border-radius:10px 10px 0 0;color:' . $on_color . ';' . $font . '">'
		. '<div style="font-size:22px;line-height:28px;font-weight:bold;">' . esc_html( $label ) . '</div>'
		. ( '' !== $line ? '<div style="margin-top:4px;font-size:14px;line-height:20px;">' . esc_html( $line ) . '</div>' : '' )
		. '</td></tr>'
		. '<tr><td bgcolor="#ffffff" style="background:#ffffff;"><table width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;' . $font . '">' . $rows . '</table></td></tr>'
		. '<tr><td bgcolor="#ffffff" style="background:#ffffff;padding:' . ( '' !== $buttons ? '22px 16px 14px' : '6px' ) . ';border-radius:0 0 10px 10px;' . $font . '">' . $buttons . '</td></tr>'
		. '<tr><td align="center" style="padding:18px 12px 0;font-size:12px;line-height:18px;color:#5b6472;' . $font . '">' . esc_html( $foot ) . '</td></tr>'
		. '</table></td></tr></table></body></html>';
}
