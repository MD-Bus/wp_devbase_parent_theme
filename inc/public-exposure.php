<?php

// Three things WordPress shows or offers to any visitor that our sites do not need. Only filters: nothing is stored, so
// switching away from this theme restores WordPress's own behaviour with nothing to clean up. Each has a filter, because
// a site can have a good reason to want it back (a headless front end that prints authors, a blog that uses pingbacks):
//
//     add_filter( 'devbase/public_exposure/users', '__return_true' );
//     add_filter( 'devbase/public_exposure/feed_authors', '__return_true' );
//     add_filter( 'devbase/public_exposure/pingbacks', '__return_true' );

/**
 * USERS. The REST API gives anyone the display name of every user who has published something (/wp-json/wp/v2/users/1).
 * ASE hides the slug, not the name. Here only people who can write content may read users; anyone logged in may still read
 * their own account (/users/me). `rest_pre_dispatch` also covers a request made inside another one (`?_embed=author`).
 */
function devbase_public_exposure_guard_users( $result, $server, $request ) {
	if ( null !== $result ) {
		return $result;
	}

	$route = $request->get_route(); // REST routes match in any letter case, so this does too.

	if ( ! preg_match( '#^/wp/v2/users(/|$)#i', $route ) || preg_match( '#^/wp/v2/users/me/?$#i', $route ) ) {
		return $result;
	}

	if ( current_user_can( 'edit_posts' ) || apply_filters( 'devbase/public_exposure/users', false ) ) {
		return $result;
	}

	// WordPress's own sentence, so it comes translated with WordPress.
	return new WP_Error( 'rest_user_cannot_view', __( 'Sorry, you are not allowed to list users.' ), array( 'status' => rest_authorization_required_code() ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
}
add_filter( 'rest_pre_dispatch', 'devbase_public_exposure_guard_users', 10, 3 );

/**
 * FEED AUTHORS. Every item of an RSS or Atom feed names its author (dc:creator, <name>), which is the login name for anyone
 * who never changed their display name. Feeds name the site instead. Pages keep the real name: a site prints it on purpose.
 */
function devbase_public_exposure_feed_author( $name ) {
	if ( ! is_feed() || apply_filters( 'devbase/public_exposure/feed_authors', false ) ) {
		return $name;
	}

	return get_bloginfo_rss( 'name' ); // As the feed's own title prints it, safe in XML.
}
add_filter( 'the_author', 'devbase_public_exposure_feed_author', 99 );

/**
 * PINGBACKS. Anyone can use them to make the site send requests to other addresses. XML-RPC itself stays ON on purpose:
 * Jetpack needs it, and the WooCommerce mobile app may connect through Jetpack.
 */
function devbase_public_exposure_xmlrpc_methods( $methods ) {
	if ( ! apply_filters( 'devbase/public_exposure/pingbacks', false ) ) {
		unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
	}

	return $methods;
}
add_filter( 'xmlrpc_methods', 'devbase_public_exposure_xmlrpc_methods' );

/** The header that announces the pingback address on each page. */
function devbase_public_exposure_headers( $headers ) {
	if ( ! apply_filters( 'devbase/public_exposure/pingbacks', false ) ) {
		unset( $headers['X-Pingback'] );
	}

	return $headers;
}
add_filter( 'wp_headers', 'devbase_public_exposure_headers' );
