<?php

// The form notification email (inc/forms/dispatch/email.php).

class Test_Form_Email extends WP_UnitTestCase {

	private function content( array $more = array() ) {
		return array_merge( array(
			'name'    => array( 'aria_label' => 'Name', 'value' => 'Jane Doe' ),
			'email'   => array( 'aria_label' => 'Email', 'value' => 'jane@example.com' ),
			'phone'   => array( 'aria_label' => 'Phone', 'value' => '' ),
			'message' => array( 'aria_label' => 'Message', 'value' => "One\nTwo" ),
		), $more );
	}

	public function test_rows_alternate_colours_and_keep_every_field() {
		$html = devbase_forms_email_html( 'quote_request', $this->content() );
		preg_match_all( '/<tr><td width="32%" valign="top" bgcolor="(#[0-9a-f]{6})"/', $html, $m );

		$this->assertSame( array( '#f3f4f6', '#ffffff', '#f3f4f6', '#ffffff' ), $m[1] );
		$this->assertStringContainsString( "One<br />\nTwo", $html );
		$this->assertStringContainsString( esc_html__( 'Not filled in', 'devbase_parent_theme' ), $html );
	}

	public function test_what_a_visitor_types_stays_text() {
		$html = devbase_forms_email_html( 'f', $this->content( array(
			'name'    => array( 'aria_label' => 'Name', 'value' => '<script>x</script>"><img src=x>' ),
			'message' => array( 'aria_label' => '<i>M</i>', 'value' => '<a href="https://bad.test">here</a> https://bad.test' ),
		) ) );

		foreach ( array( '<script', '<img', '<i>', 'href="https://bad.test' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $html );
		}
	}

	public function test_a_zero_is_an_answer_and_a_list_has_a_line_each() {
		$this->assertSame( '0', devbase_forms_email_value( array( 'value' => '0' ), '#000000' ) );
		$this->assertSame( "a<br />\nb", devbase_forms_email_value( array( 'value' => array( 'a', 'b', array( 'c' ) ) ), '#000000' ) );
	}

	public function test_the_subject_has_the_forms_title_and_the_sender_on_one_line() {
		$form = self::factory()->post->create( array( 'post_type' => 'registered_form', 'post_title' => 'Ask & Tell' ) );
		update_post_meta( $form, 'form_name', 'ask_form' );
		$subject = devbase_forms_email_subject( 'ask_form', $this->content( array( 'name' => array( 'value' => "Jane\r\nBcc: x@y.test" ) ) ) );

		$this->assertStringContainsString( 'Ask & Tell (Jane', $subject );
		$this->assertStringNotContainsString( "\n", $subject );
		$this->assertStringNotContainsString( "\r", $subject );
		$this->assertStringEndsWith( 'Quote Request', devbase_forms_email_subject( 'quote_request', array() ) );
	}

	public function test_the_sender_can_be_a_first_and_last_name() {
		$this->assertSame( 'Jane Doe', devbase_forms_email_sender( array( 'first_name' => array( 'value' => 'Jane' ), 'last_name' => array( 'value' => 'Doe' ) ) ) );
		$this->assertSame( '', devbase_forms_email_sender( array( 'name' => array( 'value' => array( 'x' ) ) ) ) );
	}

	public function test_buttons_only_when_they_lead_somewhere() {
		$post = self::factory()->post->create( array( 'post_type' => 'form_data', 'meta_input' => array( '_devbase_dispatched' => 'done' ) ) );
		$with = devbase_forms_email_html( 'f', $this->content(), $post );
		$this->assertStringContainsString( 'href="mailto:jane@example.com?subject=', $with );
		$this->assertStringContainsString( 'sub=' . $post, $with );

		$without = devbase_forms_email_html( 'f', array( 'message' => array( 'aria_label' => 'M', 'value' => 'x' ) ) );
		$this->assertStringNotContainsString( 'mailto:', $without );
		$this->assertStringNotContainsString( 'sub=', $without );
	}

	public function test_a_child_theme_sets_the_brand_and_a_bad_value_is_ignored() {
		$brand = array( 'logo' => 'https://site.test/logo.png', 'color' => '#ffd400', 'footer' => 'Foot <b>' );
		add_filter( 'devbase/forms/email_brand', function ( $b ) use ( &$brand ) {
			return $brand + $b;
		} );
		$html = devbase_forms_email_html( 'f', $this->content() );
		$this->assertStringContainsString( 'src="https://site.test/logo.png"', $html );
		$this->assertStringContainsString( 'Foot &lt;b&gt;', $html );
		$this->assertStringContainsString( 'background:#ffd400;padding:22px 24px;border-radius:10px 10px 0 0;color:#1d2327', $html, 'Dark text on a light colour.' );

		$brand = array( 'logo' => 'https://site.test/logo.svg', 'color' => 'red;}', 'footer' => null );
		$this->assertSame( array( '', '#1d2327', '' ), array_values( array_intersect_key( devbase_forms_email_brand(), array( 'logo' => 1, 'color' => 1, 'footer' => 1 ) ) ) );
	}
}
