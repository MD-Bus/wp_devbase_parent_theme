<?php

// The form_data CPT only supports 'title' (see post-types.php) — the
// actual submission lives entirely in postmeta ('form_name', 'content'),
// so opening a submission in wp-admin would otherwise show a blank edit
// screen with nothing but the title field. This adds a read-only meta box
// showing the submitted fields and, once dispatch has run, what happened
// when it tried to notify each configured destination.
add_action( 'add_meta_boxes_form_data', function () {
	add_meta_box(
		'devbase_form_data_submission',
		__( 'Submission', 'devbase_parent_theme' ),
		'devbase_forms_render_submission_meta_box',
		'form_data',
		'normal',
		'high'
	);
} );

function devbase_forms_render_submission_meta_box( $post ) {
	$form_name = get_post_meta( $post->ID, 'form_name', true );
	$content   = json_decode( (string) get_post_meta( $post->ID, 'content', true ), true );
	$log       = json_decode( (string) get_post_meta( $post->ID, '_devbase_dispatch_log', true ), true );

	echo '<p><strong>' . esc_html__( 'Form', 'devbase_parent_theme' ) . ':</strong> ' . esc_html( $form_name ?: '—' ) . '</p>';

	echo '<h3>' . esc_html__( 'Submitted Fields', 'devbase_parent_theme' ) . '</h3>';

	if ( empty( $content ) || ! is_array( $content ) ) {
		echo '<p>' . esc_html__( 'No submitted data recorded on this entry.', 'devbase_parent_theme' ) . '</p>';
	} else {
		echo '<table class="widefat striped"><tbody>';
		foreach ( $content as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$label = isset( $field['aria_label'] ) ? $field['aria_label'] : '';
			$value = isset( $field['value'] ) ? $field['value'] : '';

			if ( isset( $field['files'] ) ) {
				echo '<tr><td style="width:200px;font-weight:600;">' . esc_html( $label ) . '</td><td>' . devbase_form_files_html( $post->ID, $field ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.
				continue;
			}

			// A list (checkboxes, a custom sanitizer) is shown as one value per line.
			$value = is_array( $value ) ? implode( "\n", array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value;
			echo '<tr><td style="width:200px;font-weight:600;">' . esc_html( $label ) . '</td><td>' . nl2br( esc_html( $value ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	echo '<h3>' . esc_html__( 'Dispatch Log', 'devbase_parent_theme' ) . '</h3>';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says what the Resend link did.
	if ( isset( $_GET['devbase_resent'] ) && '1' === $_GET['devbase_resent'] ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Sent again to every destination. The log below is the new attempt.', 'devbase_parent_theme' ) . '</p></div>';
	}

	if ( current_user_can( 'manage_options' ) && '' !== (string) $form_name ) {
		$resent = (int) get_post_meta( $post->ID, '_devbase_resent_at', true );

		echo '<p><a class="button" href="' . esc_url( devbase_forms_resend_url( $post->ID ) ) . '">' . esc_html__( 'Resend', 'devbase_parent_theme' ) . '</a> ';
		echo '<span class="description">' . esc_html( $resent
			/* translators: %s: a date and time. */
			? sprintf( __( 'Sends this submission again to every destination that applies to its form. Last resent %s.', 'devbase_parent_theme' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $resent ) )
			: __( 'Sends this submission again to every destination that applies to its form.', 'devbase_parent_theme' ) ) . '</span></p>';
	}

	if ( empty( $log ) || ! is_array( $log ) ) {
		echo '<p>' . esc_html__( 'Not dispatched yet.', 'devbase_parent_theme' ) . '</p>';
		return;
	}

	echo '<table class="widefat striped"><thead><tr><th style="width:120px;">' . esc_html__( 'Status', 'devbase_parent_theme' ) . '</th><th style="width:200px;">' . esc_html__( 'Destination', 'devbase_parent_theme' ) . '</th><th>' . esc_html__( 'Detail', 'devbase_parent_theme' ) . '</th></tr></thead><tbody>';
	foreach ( $log as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$success = ! empty( $entry['success'] );
		$badge   = $success
			? '<span style="color:#008a20;font-weight:600;">' . esc_html__( 'Sent', 'devbase_parent_theme' ) . '</span>'
			: '<span style="color:#d63638;font-weight:600;">' . esc_html__( 'Failed', 'devbase_parent_theme' ) . '</span>';
		$tries   = (int) ( $entry['attempts'] ?? 0 );
		/* translators: %d: how many times the destination was tried. */
		$detail  = (string) ( $entry['message'] ?? '' ) . ( $tries > 1 ? ' ' . sprintf( __( '(tried %d times)', 'devbase_parent_theme' ), $tries ) : '' );
		echo '<tr><td>' . $badge . '</td><td>' . esc_html( $entry['label'] ?? '' ) . '</td><td>' . esc_html( $detail ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	echo '</tbody></table>';

	// A failed destination with tries left is sent again by WP-Cron (inc/forms/dispatch/orchestrator.php).
	if ( 'retry' === get_post_meta( $post->ID, '_devbase_dispatched', true ) ) {
		$next = wp_next_scheduled( DEVBASE_FORMS_RETRY_HOOK, array( (int) $post->ID ) );

		echo '<p class="description">' . esc_html( $next
			/* translators: %s: how long from now, e.g. "5 mins". */
			? sprintf( __( 'A destination that failed will be tried again in about %s.', 'devbase_parent_theme' ), human_time_diff( time(), $next ) )
			: __( 'A destination that failed will be tried again.', 'devbase_parent_theme' ) ) . '</p>';
	}
}
