<?php

namespace ASENHA\Classes;

use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * Class for Password Policy module.
 *
 * Free rules: minimum length, character classes, unique characters, silent max-length cap.
 * Extra rules can be attached via asenha_password_policy_evaluate / asenha_password_policy_get_policy.
 *
 * @since 9.0.2
 */
class Password_Policy {

	/**
	 * Silent maximum password length to limit hashing DoS. Not shown in the settings UI.
	 *
	 * @since 9.0.2
	 */
	const SILENT_MAX_LENGTH = 4096;

	/**
	 * Plugin basenames that conflict with this module.
	 *
	 * @since 9.0.2
	 * @var string[]
	 */
	const CONFLICT_PLUGINS = array(
		'password-requirements/password-requirements.php',
		'cn-password-policy/cn-password-policy.php',
	);

	/**
	 * Allowed values for the complexity checkbox group.
	 *
	 * @since 9.0.2
	 * @var string[]
	 */
	const REQUIRE_KEYS = array( 'uppercase', 'lowercase', 'digit', 'special' );

	/**
	 * Resolve the active policy for a password-set context.
	 *
	 * @since 9.0.2
	 * @param array $context Evaluation context (username, user, requested role, etc.).
	 * @return array {
	 *     @type bool $enabled
	 *     @type int  $min_length
	 *     @type int  $max_length
	 *     @type bool $require_uppercase
	 *     @type bool $require_lowercase
	 *     @type bool $require_digit
	 *     @type bool $require_special
	 *     @type int  $min_unique_chars
	 * }
	 */
	public function get_policy( $context = array() ) {
		$options = get_option( ASENHA_SLUG_U, array() );
		$require = ( isset( $options['password_policy_require'] ) && is_array( $options['password_policy_require'] ) )
			? $options['password_policy_require']
			: array();

		$min_length = isset( $options['password_policy_min_length'] ) ? absint( $options['password_policy_min_length'] ) : 8;
		if ( $min_length < 1 ) {
			$min_length = 1;
		}

		$policy = array(
			'enabled'            => true,
			'min_length'         => $min_length,
			'max_length'         => self::SILENT_MAX_LENGTH,
			'require_uppercase'  => in_array( 'uppercase', $require, true ),
			'require_lowercase'  => in_array( 'lowercase', $require, true ),
			'require_digit'      => in_array( 'digit', $require, true ),
			'require_special'    => in_array( 'special', $require, true ),
			'min_unique_chars'   => isset( $options['password_policy_min_unique_chars'] ) ? absint( $options['password_policy_min_unique_chars'] ) : 0,
		);

		/**
		 * Filter the resolved password policy.
		 *
		 * Pro attaches per-role resolution and extra rule flags here.
		 *
		 * @since 9.0.2
		 * @param array $policy  Resolved policy.
		 * @param array $context Evaluation context.
		 * @param array $options ASE options.
		 */
		return apply_filters( 'asenha_password_policy_get_policy', $policy, $context, $options );
	}

	/**
	 * Evaluate a password against the active policy.
	 *
	 * @since 9.0.2
	 * @param string $password Password in plaintext.
	 * @param array  $context  Evaluation context.
	 * @return true|WP_Error True when the password passes. WP_Error with one message per failed rule otherwise.
	 */
	public function evaluate( $password, $context = array() ) {
		$errors  = new WP_Error();
		$policy  = $this->get_policy( $context );
		$length  = $this->get_password_length( $password );
		$max_len = isset( $policy['max_length'] ) ? absint( $policy['max_length'] ) : self::SILENT_MAX_LENGTH;

		if ( $max_len > 0 && $length > $max_len ) {
			$errors->add(
				'asenha_password_policy_max_length',
				sprintf(
					/* translators: %d: maximum password length */
					_n(
						'The password must not be longer than %d character.',
						'The password must not be longer than %d characters.',
						$max_len,
						'admin-site-enhancements'
					),
					$max_len
				)
			);
		}

		$min_length = isset( $policy['min_length'] ) ? absint( $policy['min_length'] ) : 0;
		if ( $min_length > 0 && $length < $min_length ) {
			$errors->add(
				'asenha_password_policy_min_length',
				sprintf(
					/* translators: %d: minimum password length */
					_n(
						'The password must be at least %d character long.',
						'The password must be at least %d characters long.',
						$min_length,
						'admin-site-enhancements'
					),
					$min_length
				)
			);
		}

		if ( ! empty( $policy['require_uppercase'] ) && ! preg_match( '/[A-Z]/', $password ) ) {
			$errors->add(
				'asenha_password_policy_uppercase',
				__( 'The password must include an uppercase letter.', 'admin-site-enhancements' )
			);
		}

		if ( ! empty( $policy['require_lowercase'] ) && ! preg_match( '/[a-z]/', $password ) ) {
			$errors->add(
				'asenha_password_policy_lowercase',
				__( 'The password must include a lowercase letter.', 'admin-site-enhancements' )
			);
		}

		if ( ! empty( $policy['require_digit'] ) && ! preg_match( '/[0-9]/', $password ) ) {
			$errors->add(
				'asenha_password_policy_digit',
				__( 'The password must include a digit.', 'admin-site-enhancements' )
			);
		}

		if ( ! empty( $policy['require_special'] ) && ! preg_match( '/[^a-zA-Z0-9]/', $password ) ) {
			$errors->add(
				'asenha_password_policy_special',
				__( 'The password must include a special character.', 'admin-site-enhancements' )
			);
		}

		$min_unique = isset( $policy['min_unique_chars'] ) ? absint( $policy['min_unique_chars'] ) : 0;
		if ( $min_unique > 0 && $this->get_unique_character_count( $password ) < $min_unique ) {
			$errors->add(
				'asenha_password_policy_unique_chars',
				sprintf(
					/* translators: %d: minimum unique character count */
					_n(
						'The password must contain at least %d unique character.',
						'The password must contain at least %d unique characters.',
						$min_unique,
						'admin-site-enhancements'
					),
					$min_unique
				)
			);
		}

		/**
		 * Filter evaluation errors so Pro can append extra rule failures.
		 *
		 * @since 9.0.2
		 * @param WP_Error $errors   Accumulated errors.
		 * @param string   $password Password in plaintext.
		 * @param array    $policy   Resolved policy.
		 * @param array    $context  Evaluation context.
		 */
		$errors = apply_filters( 'asenha_password_policy_evaluate', $errors, $password, $policy, $context );

		if ( ! is_wp_error( $errors ) ) {
			$errors = new WP_Error();
		}

		return $errors->has_errors() ? $errors : true;
	}

	/**
	 * Evaluate a password and merge failures into an existing errors object.
	 *
	 * @since 9.0.2
	 * @param WP_Error $errors   Existing errors.
	 * @param string   $password Password in plaintext.
	 * @param array    $context  Evaluation context.
	 * @return WP_Error
	 */
	public function apply_to_errors( $errors, $password, $context = array() ) {
		if ( ! is_wp_error( $errors ) ) {
			$errors = new WP_Error();
		}

		return $this->merge_errors( $errors, $this->evaluate( $password, $context ) );
	}

	/**
	 * Replace the default WordPress password hint with a policy-specific sentence.
	 *
	 * Used by the password_hint filter.
	 *
	 * @since 9.0.2
	 * @param string $hint Default WordPress hint.
	 * @return string
	 */
	public function filter_password_hint( $hint ) {
		$context = $this->get_hint_context();

		// Live checklist replaces the static sentence on the login reset form.
		if ( $this->is_login_password_reset_request() ) {
			$rules = $this->get_checklist_rules( $context );
			if ( ! empty( $rules ) ) {
				return '';
			}
		}

		$built = $this->build_hint( $context );

		return ( '' !== $built ) ? $built : $hint;
	}

	/**
	 * Build a policy-specific hint from active rules.
	 *
	 * @since 9.0.2
	 * @param array $context Evaluation context.
	 * @return string Empty string when no rules produce a hint.
	 */
	public function build_hint( $context = array() ) {
		$policy = $this->get_policy( $context );
		$parts  = $this->get_hint_parts( $policy );

		/**
		 * Filter hint fragments so Pro can append extra-rule phrases.
		 *
		 * @since 9.0.2
		 * @param string[] $parts   Sentence fragments (e.g. "be at least 8 characters long").
		 * @param array    $policy  Resolved policy.
		 * @param array    $context Evaluation context.
		 */
		$parts = apply_filters( 'asenha_password_policy_hint_parts', $parts, $policy, $context );

		if ( ! is_array( $parts ) ) {
			$parts = array();
		}

		$parts = array_values( array_filter( array_map( 'strval', $parts ) ) );

		if ( empty( $parts ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: joined list of password requirements, e.g. "be at least 8 characters long and include an uppercase letter" */
			__( 'The password must %s.', 'admin-site-enhancements' ),
			$this->join_list( $parts )
		);
	}

	/**
	 * Structured checklist rules for live admin password feedback.
	 *
	 * @since 9.0.2
	 * @param array $context Evaluation context.
	 * @return array[] {
	 *     @type string $id    Stable rule key.
	 *     @type string $label Short standalone label.
	 *     @type string $check How JS evaluates the rule.
	 *     @type int    $min   Optional minimum (length / unique / edit distance).
	 *     @type int    $max   Optional maximum length.
	 *     @type string $pattern Optional regex body for character-class checks.
	 *     @type int    $window Optional username consecutive-character window.
	 *     @type string[] $words Optional restricted words.
	 * }
	 */
	public function get_checklist_rules( $context = array() ) {
		$policy = $this->get_policy( $context );
		$rules  = array();

		if ( ! is_array( $policy ) || empty( $policy['enabled'] ) ) {
			/**
			 * Filter checklist rules so Pro can append or replace items.
			 *
			 * @since 9.0.2
			 * @param array $rules   Checklist rule objects.
			 * @param array $policy  Resolved policy.
			 * @param array $context Evaluation context.
			 */
			$filtered = apply_filters( 'asenha_password_policy_checklist_rules', $rules, $policy, $context );
			return is_array( $filtered ) ? array_values( $filtered ) : array();
		}

		$min_length = isset( $policy['min_length'] ) ? absint( $policy['min_length'] ) : 0;
		if ( $min_length > 0 ) {
			$rules[] = array(
				'id'    => 'min_length',
				'label' => sprintf(
					/* translators: %d: minimum password length */
					_n(
						'At least %d character',
						'At least %d characters',
						$min_length,
						'admin-site-enhancements'
					),
					$min_length
				),
				'check' => 'min_length',
				'min'   => $min_length,
			);
		}

		$max_length = isset( $policy['max_length'] ) ? absint( $policy['max_length'] ) : 0;
		if ( $max_length > 0 && $max_length < self::SILENT_MAX_LENGTH ) {
			$rules[] = array(
				'id'    => 'max_length',
				'label' => sprintf(
					/* translators: %d: maximum password length */
					_n(
						'At most %d character',
						'At most %d characters',
						$max_length,
						'admin-site-enhancements'
					),
					$max_length
				),
				'check' => 'max_length',
				'max'   => $max_length,
			);
		}

		if ( ! empty( $policy['require_uppercase'] ) ) {
			$rules[] = array(
				'id'      => 'uppercase',
				'label'   => __( 'An uppercase letter', 'admin-site-enhancements' ),
				'check'   => 'regex',
				'pattern' => '[A-Z]',
			);
		}

		if ( ! empty( $policy['require_lowercase'] ) ) {
			$rules[] = array(
				'id'      => 'lowercase',
				'label'   => __( 'A lowercase letter', 'admin-site-enhancements' ),
				'check'   => 'regex',
				'pattern' => '[a-z]',
			);
		}

		if ( ! empty( $policy['require_digit'] ) ) {
			$rules[] = array(
				'id'      => 'digit',
				'label'   => __( 'A digit', 'admin-site-enhancements' ),
				'check'   => 'regex',
				'pattern' => '[0-9]',
			);
		}

		if ( ! empty( $policy['require_special'] ) ) {
			$rules[] = array(
				'id'      => 'special',
				'label'   => __( 'A special character', 'admin-site-enhancements' ),
				'check'   => 'regex',
				'pattern' => '[^a-zA-Z0-9]',
			);
		}

		$min_unique = isset( $policy['min_unique_chars'] ) ? absint( $policy['min_unique_chars'] ) : 0;
		if ( $min_unique > 0 ) {
			$rules[] = array(
				'id'    => 'unique_chars',
				'label' => sprintf(
					/* translators: %d: minimum unique character count */
					_n(
						'At least %d unique character',
						'At least %d unique characters',
						$min_unique,
						'admin-site-enhancements'
					),
					$min_unique
				),
				'check' => 'unique_chars',
				'min'   => $min_unique,
			);
		}

		/**
		 * Filter checklist rules so Pro can append extra-rule items.
		 *
		 * @since 9.0.2
		 * @param array $rules   Checklist rule objects.
		 * @param array $policy  Resolved policy.
		 * @param array $context Evaluation context.
		 */
		$rules = apply_filters( 'asenha_password_policy_checklist_rules', $rules, $policy, $context );

		if ( ! is_array( $rules ) ) {
			return array();
		}

		return array_values( $rules );
	}

	/**
	 * Print the live policy checklist on admin password screens.
	 *
	 * @since 9.0.2
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin_password_hint( $hook ) {
		if ( ! in_array( $hook, array( 'user-new.php', 'user-edit.php', 'profile.php' ), true ) ) {
			return;
		}

		wp_enqueue_style( 'forms' );
		$this->enqueue_password_checklist_assets( 'forms' );
	}

	/**
	 * Print the live policy checklist on the wp-login.php password reset form.
	 *
	 * @since 9.0.2
	 * @return void
	 */
	public function enqueue_login_password_checklist() {
		if ( ! $this->is_login_password_reset_request() ) {
			return;
		}

		$this->enqueue_password_checklist_assets( 'login' );
	}

	/**
	 * Shared enqueue for the live checklist (admin forms or login stylesheet).
	 *
	 * @since 9.0.2
	 * @param string $style_handle Stylesheet handle for inline CSS (`forms` or `login`).
	 * @return void
	 */
	private function enqueue_password_checklist_assets( $style_handle ) {
		$context = $this->get_hint_context();
		$rules   = $this->get_checklist_rules( $context );

		if ( empty( $rules ) ) {
			return;
		}

		$username = isset( $context['username'] ) ? (string) $context['username'] : '';

		wp_enqueue_script( 'user-profile' );

		$css = $this->get_password_checklist_css();
		if ( 'login' === $style_handle ) {
			// Hide empty/static core hint when the checklist is present.
			$css .= '.login p.indicator-hint:empty{display:none;}'
				. '.login p.indicator-hint.asenha-password-policy-hint-hidden{display:none;}';
		}

		wp_add_inline_style( $style_handle, $css );

		wp_localize_script(
			'user-profile',
			'asenhaPasswordPolicy',
			array(
				'rules'    => $rules,
				'username' => $username,
			)
		);

		wp_add_inline_script(
			'user-profile',
			$this->get_admin_password_hint_script(),
			'after'
		);
	}

	/**
	 * Inline CSS for checklist met / unmet / server / pending states.
	 *
	 * @since 9.0.2
	 * @return string
	 */
	private function get_password_checklist_css() {
		return '.wp-pwd .asenha-password-policy-checklist{display:block;clear:both;margin:8px 0 0;padding:0;list-style:none;}'
			. '.wp-pwd .asenha-password-policy-checklist{margin-bottom:16px;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule{position:relative;margin:0 0 4px;padding-left:1.4em;color:#646970;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule:before{position:absolute;left:0;content:"\\2022";}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-met{color:#007017;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-met:before{content:"\\2713";}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-unmet{color:#646970;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-server{color:#646970;font-style:italic;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-server:before{content:"\\2013";}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-pending{color:#646970;font-style:italic;}'
			. '.wp-pwd .asenha-password-policy-checklist .asenha-password-policy-rule.is-pending:before{content:"\\2013";}';
	}

	/**
	 * Inline JS to render and live-update the policy checklist under the password field.
	 *
	 * @since 9.0.2
	 * @return string
	 */
	private function get_admin_password_hint_script() {
		return <<<'JS'
( function ( $ ) {
	'use strict';

	function getPasswordLength( value ) {
		if ( typeof value !== 'string' || '' === value ) {
			return 0;
		}
		if ( typeof Array.from === 'function' ) {
			return Array.from( value ).length;
		}
		return value.length;
	}

	function getUniqueCharCount( value ) {
		var seen = {};
		var count = 0;
		var chars;
		var i;
		var ch;

		if ( typeof value !== 'string' || '' === value ) {
			return 0;
		}

		chars = ( typeof Array.from === 'function' ) ? Array.from( value ) : value.split( '' );
		for ( i = 0; i < chars.length; i++ ) {
			ch = chars[ i ];
			if ( ! Object.prototype.hasOwnProperty.call( seen, ch ) ) {
				seen[ ch ] = true;
				count++;
			}
		}
		return count;
	}

	function lowercase( value ) {
		return ( typeof value === 'string' ) ? value.toLowerCase() : '';
	}

	function passesUsernameWindow( password, username, windowSize ) {
		var allowed;
		var needleLen;
		var userLower;
		var passLower;
		var i;
		var needle;

		allowed = parseInt( windowSize, 10 ) || 0;
		if ( allowed < 1 || ! password || ! username ) {
			return true;
		}

		needleLen = allowed + 1;
		userLower = lowercase( username );
		passLower = lowercase( password );

		if ( userLower.length < needleLen || passLower.length < needleLen ) {
			return true;
		}

		for ( i = 0; i <= userLower.length - needleLen; i++ ) {
			needle = userLower.substr( i, needleLen );
			if ( needle && passLower.indexOf( needle ) !== -1 ) {
				return false;
			}
		}
		return true;
	}

	function passesRestrictedWords( password, words ) {
		var passLower;
		var i;
		var word;

		if ( ! password || ! words || ! words.length ) {
			return true;
		}

		passLower = lowercase( password );
		for ( i = 0; i < words.length; i++ ) {
			word = lowercase( String( words[ i ] || '' ) );
			if ( word.length < 2 ) {
				continue;
			}
			if ( passLower.indexOf( word ) !== -1 ) {
				return false;
			}
		}
		return true;
	}

	function levenshtein( a, b ) {
		var matrix;
		var i;
		var j;
		var cost;

		a = String( a || '' ).substring( 0, 255 );
		b = String( b || '' ).substring( 0, 255 );

		if ( a === b ) {
			return 0;
		}
		if ( ! a.length ) {
			return b.length;
		}
		if ( ! b.length ) {
			return a.length;
		}

		matrix = [];
		for ( i = 0; i <= b.length; i++ ) {
			matrix[ i ] = [ i ];
		}
		for ( j = 0; j <= a.length; j++ ) {
			matrix[ 0 ][ j ] = j;
		}
		for ( i = 1; i <= b.length; i++ ) {
			for ( j = 1; j <= a.length; j++ ) {
				cost = ( b.charAt( i - 1 ) === a.charAt( j - 1 ) ) ? 0 : 1;
				matrix[ i ][ j ] = Math.min(
					matrix[ i - 1 ][ j ] + 1,
					matrix[ i ][ j - 1 ] + 1,
					matrix[ i - 1 ][ j - 1 ] + cost
				);
			}
		}
		return matrix[ b.length ][ a.length ];
	}

	function ruleIsMet( rule, password, username, currentPassword ) {
		var check = rule.check || '';
		var min;
		var max;
		var pattern;
		var re;

		if ( 'server' === check ) {
			return null;
		}

		if ( '' === password ) {
			return false;
		}

		switch ( check ) {
			case 'min_length':
				min = parseInt( rule.min, 10 ) || 0;
				return getPasswordLength( password ) >= min;
			case 'max_length':
				max = parseInt( rule.max, 10 ) || 0;
				return max < 1 || getPasswordLength( password ) <= max;
			case 'regex':
				pattern = rule.pattern || '';
				if ( ! pattern ) {
					return true;
				}
				try {
					re = new RegExp( pattern );
				} catch ( e ) {
					return true;
				}
				return re.test( password );
			case 'unique_chars':
				min = parseInt( rule.min, 10 ) || 0;
				return getUniqueCharCount( password ) >= min;
			case 'username_window':
				return passesUsernameWindow( password, username, rule.window );
			case 'restricted_words':
				return passesRestrictedWords( password, rule.words || [] );
			case 'edit_distance':
				if ( ! currentPassword ) {
					return null;
				}
				min = parseInt( rule.min, 10 ) || 0;
				return levenshtein( currentPassword, password ) >= min;
			default:
				return null;
		}
	}

	function resolveUsername( data ) {
		var $login = $( '#user_login' );
		if ( $login.length ) {
			return String( $login.val() || '' );
		}
		return ( data && data.username ) ? String( data.username ) : '';
	}

	function isPasswordUiOpen() {
		var $pass1 = $( '#pass1' );
		var $pwd = $( '.wp-pwd' ).first();
		var $body = $( 'body' );

		if ( ! $pass1.length ) {
			return false;
		}

		// Add User and login reset always have an active password field.
		if (
			$body.hasClass( 'user-new-php' ) ||
			$body.hasClass( 'login-action-resetpass' ) ||
			$body.hasClass( 'login-action-rp' )
		) {
			return true;
		}

		return $pwd.length && $pwd.is( ':visible' ) && ! $pass1.prop( 'disabled' );
	}

	function policyAllowsSubmit( $list ) {
		var password;
		var $live;

		if ( ! isPasswordUiOpen() ) {
			return true;
		}

		password = String( $( '#pass1' ).val() || '' );
		if ( '' === password ) {
			return false;
		}

		$live = $list.find( '.asenha-password-policy-rule' ).not( '.is-server' );
		if ( ! $live.length ) {
			return true;
		}

		return $live.length === $live.filter( '.is-met' ).length;
	}

	function weakPasswordBlocks() {
		var $weakRow = $( '.pw-weak' );

		if ( ! $weakRow.length || ! $weakRow.is( ':visible' ) ) {
			return false;
		}

		return ! $weakRow.find( '.pw-checkbox' ).prop( 'checked' );
	}

	function syncSubmitFromChecklist( $list ) {
		var $submit = $( '#submit, #createusersub, #wp-submit' );

		if ( ! $submit.length ) {
			return;
		}

		$submit.prop( 'disabled', ! policyAllowsSubmit( $list ) || weakPasswordBlocks() );
	}

	function updateChecklist( $list, data ) {
		var password = String( $( '#pass1' ).val() || '' );
		var username = resolveUsername( data );
		var currentPassword = String( $( '#pass0' ).val() || '' );
		var rules = ( data && data.rules ) ? data.rules : [];

		$list.find( '.asenha-password-policy-rule' ).each( function ( index ) {
			var $item = $( this );
			var rule = rules[ index ] || {};
			var met = ruleIsMet( rule, password, username, currentPassword );

			$item.removeClass( 'is-met is-unmet is-server is-pending' );
			$item.removeAttr( 'title' );

			if ( 'server' === rule.check ) {
				$item.addClass( 'is-server' );
				return;
			}

			if ( null === met ) {
				if ( 'edit_distance' === rule.check ) {
					$item.addClass( 'is-pending' );
					if ( rule.pendingNote ) {
						$item.attr( 'title', rule.pendingNote );
					}
					return;
				}
				$item.addClass( 'is-server' );
				return;
			}

			$item.addClass( met ? 'is-met' : 'is-unmet' );
		} );

		syncSubmitFromChecklist( $list );
	}

	$( function () {
		var data = ( typeof asenhaPasswordPolicy !== 'undefined' ) ? asenhaPasswordPolicy : null;
		var rules;
		var $pwd;
		var hintId;
		var $list;
		var $pass;
		var describedBy;
		var i;
		var rule;
		var $item;

		if ( ! data || ! data.rules || ! data.rules.length ) {
			return;
		}

		rules = data.rules;
		$pwd = $( '.wp-pwd' ).first();
		if ( ! $pwd.length ) {
			return;
		}

		hintId = 'asenha-password-policy-hint';
		if ( $( '#' + hintId ).length ) {
			return;
		}

		$list = $( '<ul></ul>' )
			.attr( {
				id: hintId,
				role: 'list'
			} )
			.addClass( 'description asenha-password-policy-checklist' );

		for ( i = 0; i < rules.length; i++ ) {
			rule = rules[ i ] || {};
			$item = $( '<li></li>' )
				.attr( 'data-rule', rule.id || '' )
				.addClass( 'asenha-password-policy-rule' )
				.text( rule.label || '' );

			if ( 'server' === rule.check ) {
				$item.addClass( 'is-server' );
			} else {
				$item.addClass( 'is-unmet' );
			}

			$list.append( $item );
		}

		$pwd.append( $list );

		$( 'p.indicator-hint' ).addClass( 'asenha-password-policy-hint-hidden' );

		$pass = $( '#pass1' );
		if ( $pass.length ) {
			describedBy = ( $pass.attr( 'aria-describedby' ) || '' )
				.split( /\s+/ )
				.filter( function ( id ) {
					return '' !== id;
				} );

			if ( -1 === describedBy.indexOf( hintId ) ) {
				describedBy.push( hintId );
				$pass.attr( 'aria-describedby', describedBy.join( ' ' ) );
			}

			$pass.on( 'input keyup pwupdate', function () {
				updateChecklist( $list, data );
			} );
		}

		$( document ).on( 'input keyup change', '#user_login, #pass0', function () {
			updateChecklist( $list, data );
		} );

		$( document ).on( 'change', '.pw-weak .pw-checkbox', function () {
			syncSubmitFromChecklist( $list );
		} );

		$( document ).on( 'click', '.wp-generate-pw, .wp-cancel-pw', function () {
			window.setTimeout( function () {
				updateChecklist( $list, data );
			}, 0 );
		} );

		updateChecklist( $list, data );
	} );
} )( jQuery );
JS;
	}

	/**
	 * Validate password on wp-login.php registration.
	 *
	 * @since 9.0.2
	 * @param WP_Error $errors               Registration errors.
	 * @param string   $sanitized_user_login Sanitized username.
	 * @param string   $user_email           User email.
	 * @return WP_Error
	 */
	public function validate_registration( $errors, $sanitized_user_login, $user_email ) {
		$password = $this->get_submitted_password();

		if ( '' === $password ) {
			return $errors;
		}

		if ( ! is_wp_error( $errors ) ) {
			$errors = new WP_Error();
		}

		return $this->merge_errors(
			$errors,
			$this->evaluate(
				$password,
				array(
					'username' => $sanitized_user_login,
					'email'    => $user_email,
					'roles'    => $this->get_roles_for_context(),
					'source'   => 'registration',
				)
			)
		);
	}

	/**
	 * Validate password on profile.php, user-edit.php, and user-new.php.
	 *
	 * @since 9.0.2
	 * @param WP_Error $errors Errors object, passed by reference by WordPress.
	 * @param bool     $update Whether this is an existing user update.
	 * @param object   $user   User object being saved.
	 * @return void
	 */
	public function validate_profile_update( $errors, $update, $user ) {
		$password = $this->get_submitted_password();

		if ( '' === $password ) {
			return;
		}

		if ( ! is_wp_error( $errors ) ) {
			$errors = new WP_Error();
		}

		$username = '';
		if ( is_object( $user ) && ! empty( $user->user_login ) ) {
			$username = $user->user_login;
		}

		$wp_user = null;
		if ( is_object( $user ) && ! empty( $user->ID ) ) {
			$wp_user = get_userdata( (int) $user->ID );
		}

		$extra_roles = array();
		if ( is_object( $user ) && ! empty( $user->role ) ) {
			$extra_roles[] = $user->role;
		}

		$posted_role = $this->get_posted_role();
		if ( '' !== $posted_role ) {
			$extra_roles[] = $posted_role;
		}

		$this->merge_errors(
			$errors,
			$this->evaluate(
				$password,
				array(
					'username'          => $username,
					'user'              => $wp_user instanceof WP_User ? $wp_user : null,
					'roles'             => $this->get_roles_for_context( $wp_user instanceof WP_User ? $wp_user : null, $extra_roles ),
					'source'            => $update ? 'profile' : 'user-new',
					'current_password'  => $this->get_submitted_current_password(),
				)
			)
		);
	}

	/**
	 * Validate password on the reset form.
	 *
	 * @since 9.0.2
	 * @param WP_Error      $errors Errors object.
	 * @param WP_User|false $user   User whose password is being reset.
	 * @return void
	 */
	public function validate_password_reset( $errors, $user ) {
		$password = $this->get_submitted_password();

		if ( '' === $password ) {
			return;
		}

		if ( ! is_wp_error( $errors ) ) {
			return;
		}

		$username = ( $user instanceof WP_User ) ? $user->user_login : '';

		$this->merge_errors(
			$errors,
			$this->evaluate(
				$password,
				array(
					'username' => $username,
					'user'     => ( $user instanceof WP_User ) ? $user : null,
					'roles'    => $this->get_roles_for_context( ( $user instanceof WP_User ) ? $user : null ),
					'source'   => 'reset',
				)
			)
		);
	}

	/**
	 * Validate password on multisite signup.
	 *
	 * @since 9.0.2
	 * @param array $result {
	 *     @type string   $user_name
	 *     @type string   $orig_username
	 *     @type string   $user_email
	 *     @type WP_Error $errors
	 * }
	 * @return array
	 */
	public function validate_mu_signup( $result ) {
		if ( ! is_array( $result ) ) {
			return $result;
		}

		$password = $this->get_submitted_password();

		if ( '' === $password ) {
			return $result;
		}

		if ( ! isset( $result['errors'] ) || ! is_wp_error( $result['errors'] ) ) {
			$result['errors'] = new WP_Error();
		}

		$username = isset( $result['user_name'] ) ? $result['user_name'] : '';

		$this->merge_errors(
			$result['errors'],
			$this->evaluate(
				$password,
				array(
					'username' => $username,
					'email'    => isset( $result['user_email'] ) ? $result['user_email'] : '',
					'roles'    => $this->get_roles_for_context(),
					'source'   => 'mu-signup',
				)
			)
		);

		return $result;
	}

	/**
	 * Validate password on REST user create/update.
	 *
	 * @since 9.0.2
	 * @param object|WP_Error     $prepared_user User data for insert/update.
	 * @param WP_REST_Request     $request       Request.
	 * @return object|WP_Error
	 */
	public function validate_rest_user( $prepared_user, $request ) {
		if ( is_wp_error( $prepared_user ) ) {
			return $prepared_user;
		}

		$password = '';

		if ( $request instanceof WP_REST_Request ) {
			$maybe_password = $request->get_param( 'password' );
			if ( is_string( $maybe_password ) ) {
				$password = $maybe_password;
			}
		}

		if ( '' === $password ) {
			return $prepared_user;
		}

		$username = '';
		if ( is_object( $prepared_user ) && ! empty( $prepared_user->user_login ) ) {
			$username = $prepared_user->user_login;
		} elseif ( $request instanceof WP_REST_Request ) {
			$username = (string) $request->get_param( 'username' );
		}

		$user = null;
		if ( is_object( $prepared_user ) && ! empty( $prepared_user->ID ) ) {
			$maybe_user = get_userdata( (int) $prepared_user->ID );
			if ( $maybe_user instanceof WP_User ) {
				$user = $maybe_user;
			}
		}

		$extra_roles = array();
		if ( $request instanceof WP_REST_Request ) {
			$maybe_roles = $request->get_param( 'roles' );
			if ( is_array( $maybe_roles ) ) {
				$extra_roles = $maybe_roles;
			} elseif ( is_string( $maybe_roles ) && '' !== $maybe_roles ) {
				$extra_roles[] = $maybe_roles;
			}
		}

		$result = $this->evaluate(
			$password,
			array(
				'username'         => $username,
				'user'             => $user,
				'roles'            => $this->get_roles_for_context( $user, $extra_roles ),
				'source'           => 'rest',
				'current_password' => $this->get_submitted_current_password(),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $prepared_user;
	}

	/**
	 * Admin notice when another password-policy plugin is active.
	 *
	 * @since 9.0.2
	 * @return void
	 */
	public function maybe_show_conflict_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->has_conflicting_plugin() ) {
			return;
		}

		$message = __( 'Admin and Site Enhancements: Password Policy is active alongside another password-policy plugin. Please deactivate one of them to avoid conflicting validation.', 'admin-site-enhancements' );

		echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Whether a known conflicting plugin is active.
	 *
	 * @since 9.0.2
	 * @return bool
	 */
	public function has_conflicting_plugin() {
		$active_plugins = (array) get_option( 'active_plugins', array() );
		$network_active = (array) get_site_option( 'active_sitewide_plugins', array() );

		foreach ( self::CONFLICT_PLUGINS as $basename ) {
			if ( in_array( $basename, $active_plugins, true ) ) {
				return true;
			}

			if ( isset( $network_active[ $basename ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Submitted password from the current request, unsanitized except for unslashing.
	 *
	 * @since 9.0.2
	 * @return string
	 */
	public function get_submitted_password() {
		$candidates = array( 'pass1', 'password_1', 'password', 'user_pass', 'account_password', 'customer_password' );

		foreach ( $candidates as $key ) {
			if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			if ( ! is_string( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			$password = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( '' !== $password ) {
				return $password;
			}
		}

		$request = apply_filters( 'asenha_password_policy_rest_request', null );
		if ( $request instanceof WP_REST_Request ) {
			foreach ( array( 'password', 'customer_password', 'account_password' ) as $key ) {
				$maybe_password = $request->get_param( $key );
				if ( is_string( $maybe_password ) && '' !== $maybe_password ) {
					return $maybe_password;
				}
			}

			$json = $request->get_json_params();
			if ( is_array( $json ) ) {
				foreach ( array( 'password', 'customer_password', 'account_password' ) as $key ) {
					if ( isset( $json[ $key ] ) && is_string( $json[ $key ] ) && '' !== $json[ $key ] ) {
						return $json[ $key ];
					}
				}
			}
		}

		return '';
	}

	/**
	 * Submitted current password from the current request, if any.
	 *
	 * Used by Pro edit-distance. Not treated as the new password.
	 *
	 * @since 9.0.2
	 * @return string
	 */
	public function get_submitted_current_password() {
		$candidates = array( 'pass0', 'password_current', 'pwd' );

		foreach ( $candidates as $key ) {
			if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			if ( ! is_string( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			$password = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			if ( '' !== $password ) {
				return $password;
			}
		}

		$request = apply_filters( 'asenha_password_policy_rest_request', null );
		if ( $request instanceof WP_REST_Request ) {
			foreach ( array( 'current_password', 'password_current' ) as $key ) {
				$maybe_password = $request->get_param( $key );
				if ( is_string( $maybe_password ) && '' !== $maybe_password ) {
					return $maybe_password;
				}
			}

			$json = $request->get_json_params();
			if ( is_array( $json ) ) {
				foreach ( array( 'current_password', 'password_current' ) as $key ) {
					if ( isset( $json[ $key ] ) && is_string( $json[ $key ] ) && '' !== $json[ $key ] ) {
						return $json[ $key ];
					}
				}
			}
		}

		return '';
	}

	/**
	 * Context for hint generation on admin/login screens.
	 *
	 * @since 9.0.2
	 * @return array
	 */
	private function get_hint_context() {
		$context = array(
			'source' => 'hint',
		);

		$is_login_reset = $this->is_login_password_reset_request();
		if ( $is_login_reset ) {
			$context['source'] = 'reset';
		}

		$user_id = 0;

		if ( isset( $_GET['user_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$user_id = absint( $_GET['user_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( $user_id < 1 && isset( $_GET['login'] ) && is_string( $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$login = sanitize_user( wp_unslash( $_GET['login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $login ) {
				$by_login = get_user_by( 'login', $login );
				if ( $by_login instanceof WP_User ) {
					$user_id = (int) $by_login->ID;
				}
			}
		}

		if ( $user_id < 1 && $is_login_reset ) {
			$user_id = $this->get_user_id_from_resetpass_cookie();
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		if ( $user_id < 1 && ! $is_login_reset && 'user-new.php' !== $pagenow && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof WP_User ) {
				$context['user']     = $user;
				$context['username'] = $user->user_login;
				$context['roles']    = $this->get_roles_for_context( $user );
			}
		}

		if ( empty( $context['roles'] ) ) {
			$context['roles'] = $this->get_roles_for_context();
		}

		/**
		 * Filter hint context so Pro can attach WooCommerce / per-role data.
		 *
		 * @since 9.0.2
		 * @param array $context Hint context.
		 */
		return apply_filters( 'asenha_password_policy_hint_context', $context );
	}

	/**
	 * Whether the current request is the wp-login.php password reset UI.
	 *
	 * @since 9.0.2
	 * @return bool
	 */
	private function is_login_password_reset_request() {
		$action = '';
		if ( isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( ! in_array( $action, array( 'rp', 'resetpass' ), true ) ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		if ( 'wp-login.php' === $pagenow ) {
			return true;
		}

		return doing_action( 'login_enqueue_scripts' );
	}

	/**
	 * User ID from the WordPress reset-password cookie (`wp-resetpass-{COOKIEHASH}`).
	 *
	 * @since 9.0.2
	 * @return int
	 */
	private function get_user_id_from_resetpass_cookie() {
		if ( ! defined( 'COOKIEHASH' ) ) {
			return 0;
		}

		$rp_cookie = 'wp-resetpass-' . COOKIEHASH;
		if ( empty( $_COOKIE[ $rp_cookie ] ) || ! is_string( $_COOKIE[ $rp_cookie ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			return 0;
		}

		$cookie_value = wp_unslash( $_COOKIE[ $rp_cookie ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( false === strpos( $cookie_value, ':' ) ) {
			return 0;
		}

		list( $rp_login ) = explode( ':', $cookie_value, 2 );
		$rp_login         = sanitize_user( $rp_login );
		if ( '' === $rp_login ) {
			return 0;
		}

		$user = get_user_by( 'login', $rp_login );
		if ( ! ( $user instanceof WP_User ) ) {
			return 0;
		}

		return (int) $user->ID;
	}

	/**
	 * Hint fragments for free rules. Skip off/zero values. Do not include the silent max-length cap.
	 *
	 * @since 9.0.2
	 * @param array $policy Resolved policy.
	 * @return string[]
	 */
	private function get_hint_parts( $policy ) {
		$parts = array();

		$min_length = isset( $policy['min_length'] ) ? absint( $policy['min_length'] ) : 0;
		if ( $min_length > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: minimum password length */
				_n(
					'be at least %d character long',
					'be at least %d characters long',
					$min_length,
					'admin-site-enhancements'
				),
				$min_length
			);
		}

		$max_length = isset( $policy['max_length'] ) ? absint( $policy['max_length'] ) : 0;
		if ( $max_length > 0 && $max_length < self::SILENT_MAX_LENGTH ) {
			$parts[] = sprintf(
				/* translators: %d: maximum password length */
				_n(
					'not be longer than %d character',
					'not be longer than %d characters',
					$max_length,
					'admin-site-enhancements'
				),
				$max_length
			);
		}

		$include = array();

		if ( ! empty( $policy['require_uppercase'] ) ) {
			$include[] = __( 'an uppercase letter', 'admin-site-enhancements' );
		}

		if ( ! empty( $policy['require_lowercase'] ) ) {
			$include[] = __( 'a lowercase letter', 'admin-site-enhancements' );
		}

		if ( ! empty( $policy['require_digit'] ) ) {
			$include[] = __( 'a digit', 'admin-site-enhancements' );
		}

		if ( ! empty( $policy['require_special'] ) ) {
			$include[] = __( 'a special character', 'admin-site-enhancements' );
		}

		if ( ! empty( $include ) ) {
			$parts[] = sprintf(
				/* translators: %s: joined list of character-class requirements */
				__( 'include %s', 'admin-site-enhancements' ),
				$this->join_list( $include )
			);
		}

		$min_unique = isset( $policy['min_unique_chars'] ) ? absint( $policy['min_unique_chars'] ) : 0;
		if ( $min_unique > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: minimum unique character count */
				_n(
					'contain at least %d unique character',
					'contain at least %d unique characters',
					$min_unique,
					'admin-site-enhancements'
				),
				$min_unique
			);
		}

		return $parts;
	}

	/**
	 * Role slugs for a password-set context.
	 *
	 * @since 9.0.2
	 * @param WP_User|null $user        User if available.
	 * @param string[]     $extra_roles Additional role slugs (posted role, REST roles, etc.).
	 * @return string[]
	 */
	private function get_roles_for_context( $user = null, $extra_roles = array() ) {
		$roles = array();

		if ( $user instanceof WP_User ) {
			$roles = (array) $user->roles;
		}

		foreach ( (array) $extra_roles as $role ) {
			$role = sanitize_key( (string) $role );
			if ( '' !== $role ) {
				$roles[] = $role;
			}
		}

		$roles = array_values( array_unique( array_filter( $roles ) ) );

		if ( empty( $roles ) ) {
			$default_role = sanitize_key( (string) get_option( 'default_role', 'subscriber' ) );
			if ( '' !== $default_role ) {
				$roles[] = $default_role;
			}
		}

		return $roles;
	}

	/**
	 * Posted role slug from user-new / user-edit.
	 *
	 * @since 9.0.2
	 * @return string
	 */
	private function get_posted_role() {
		if ( ! isset( $_POST['role'] ) || ! is_string( $_POST['role'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}

		return sanitize_key( wp_unslash( $_POST['role'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Join a list of phrases with "and" for the last item.
	 *
	 * @since 9.0.2
	 * @param string[] $items Phrases.
	 * @return string
	 */
	private function join_list( $items ) {
		$items = array_values( $items );
		$count = count( $items );

		if ( 0 === $count ) {
			return '';
		}

		if ( 1 === $count ) {
			return $items[0];
		}

		if ( 2 === $count ) {
			return sprintf(
				/* translators: 1: first item, 2: second item */
				__( '%1$s and %2$s', 'admin-site-enhancements' ),
				$items[0],
				$items[1]
			);
		}

		$last = array_pop( $items );

		return sprintf(
			/* translators: 1: comma-separated items, 2: last item */
			__( '%1$s, and %2$s', 'admin-site-enhancements' ),
			implode( ', ', $items ),
			$last
		);
	}

	/**
	 * Merge WP_Error messages from evaluation into an existing errors object.
	 *
	 * @since 9.0.2
	 * @param WP_Error      $errors Existing errors.
	 * @param true|WP_Error $result Evaluation result.
	 * @return WP_Error
	 */
	private function merge_errors( $errors, $result ) {
		if ( ! is_wp_error( $result ) ) {
			return $errors;
		}

		foreach ( $result->get_error_codes() as $code ) {
			foreach ( $result->get_error_messages( $code ) as $message ) {
				$errors->add( $code, $message );
			}
		}

		return $errors;
	}

	/**
	 * Password length, Unicode-aware when mbstring is available.
	 *
	 * @since 9.0.2
	 * @param string $password Password.
	 * @return int
	 */
	private function get_password_length( $password ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $password, 'UTF-8' );
		}

		return strlen( $password );
	}

	/**
	 * Count unique characters, Unicode-aware when possible.
	 *
	 * @since 9.0.2
	 * @param string $password Password.
	 * @return int
	 */
	private function get_unique_character_count( $password ) {
		if ( function_exists( 'mb_str_split' ) ) {
			$chars = mb_str_split( $password, 1, 'UTF-8' );
		} else {
			$chars = preg_split( '//u', $password, -1, PREG_SPLIT_NO_EMPTY );
			if ( ! is_array( $chars ) ) {
				$chars = str_split( $password );
			}
		}

		return count( array_unique( $chars ) );
	}

}
