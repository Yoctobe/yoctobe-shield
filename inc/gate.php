<?php
/**
 * Where a request without a pass is refused: login, registration, password reset, comments, forms and checkout.
 * Also closes the two XML-RPC doors that bots use to get around a protected login form.
 *
 * Nothing here asks Cloudflare anything. Each check reads one cookie and one signature.
 */
defined( 'ABSPATH' ) || exit;

/** A form sent by a browser: not XML-RPC, not the REST API, not cron, not the command line. */
function ysh_form_post() {
	return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
		&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
		&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		&& ! ( defined( 'WP_CLI' ) && WP_CLI )
		&& ! wp_doing_cron();
}

/* ---------- Login, registration, password reset ---------- */

add_filter( 'authenticate', 'ysh_login_first', 1 );
add_filter( 'authenticate', 'ysh_login_last', PHP_INT_MAX );

/**
 * Without a pass the password is not even looked up, so a flood of guesses costs the server next to nothing.
 * Through xmlrpc.php there is no browser and so never a pass: passwords are not accepted there at all.
 */
function ysh_login_first( $user ) {
	if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
		if ( ! ysh_xmlrpc_closed() ) {
			return $user;
		}
		ysh_refuse( 'login' );
	} elseif ( ! ysh_get( 'login' ) || ! ysh_form_post() || ! ysh_stop( 'login' ) ) {
		return $user;
	}
	remove_filter( 'authenticate', 'wp_authenticate_username_password', 20 );
	remove_filter( 'authenticate', 'wp_authenticate_email_password', 20 );
	remove_filter( 'authenticate', 'wp_authenticate_application_password', 20 );
	$GLOBALS['ysh_login_refused'] = true;
	return ysh_error();
}

function ysh_login_last( $user ) {
	return empty( $GLOBALS['ysh_login_refused'] ) ? $user : ysh_error();
}

add_filter( 'registration_errors', 'ysh_account_errors', 1 );
add_filter( 'woocommerce_process_registration_errors', 'ysh_account_errors', 1 );
add_action( 'lostpassword_post', 'ysh_account_errors', 1 );

function ysh_account_errors( $errors ) {
	if ( is_wp_error( $errors ) && ysh_get( 'login' ) && ysh_form_post() && ysh_stop( 'login' ) ) {
		$errors->add( 'ysh_denied', ysh_text( 'denied' ) );
	}
	return $errors;
}

/* ---------- Comments and reviews ---------- */

add_filter( 'preprocess_comment', 'ysh_comment', 1 );

function ysh_comment( $data ) {
	$type = isset( $data['comment_type'] ) ? (string) $data['comment_type'] : '';
	if ( ysh_get( 'comments' ) && ysh_form_post() && ! in_array( $type, array( 'pingback', 'trackback' ), true ) && ysh_stop( 'comment' ) ) {
		wp_die( esc_html( ysh_text( 'denied' ) ), '', array( 'response' => 403, 'back_link' => true ) );
	}
	return $data;
}

/* ---------- Forms that offer a hook of their own: the visitor sees the message inside the form ---------- */

function ysh_form_stop() {
	return ysh_get( 'forms' ) && ysh_stop( 'form' );
}

// Contact Form 7
add_filter( 'wpcf7_spam', function ( $spam ) {
	return $spam || ysh_form_stop();
}, 9 );
add_filter( 'wpcf7_display_message', function ( $message, $status = '' ) {
	return 'spam' === $status && ! empty( $GLOBALS['ysh_refused'] ) ? ysh_text( 'denied' ) : $message;
}, 10, 2 );

// Jetpack forms
add_filter( 'jetpack_contact_form_is_spam', function ( $spam ) {
	return ! is_wp_error( $spam ) && ysh_form_stop() ? ysh_error() : $spam;
}, 99 );

// Mailchimp for WordPress
add_filter( 'mc4wp_form_errors', function ( $errors ) {
	if ( ysh_form_stop() ) {
		$errors[] = 'ysh_denied';
	}
	return $errors;
} );
add_filter( 'mc4wp_form_messages', function ( $messages ) {
	$messages['ysh_denied'] = array( 'type' => 'error', 'text' => ysh_text( 'denied' ) );
	return $messages;
} );

// WP Job Openings (HireZoot)
add_action( 'awsm_job_application_submitting', function () {
	global $awsm_response;
	if ( ysh_form_stop() ) {
		$awsm_response['error'][] = ysh_text( 'denied' );
	}
}, 1 );

// Site Reviews
add_filter( 'site-reviews/validate/custom', function ( $valid ) {
	return true === $valid && ysh_form_stop() ? ysh_text( 'denied' ) : $valid;
} );

// WooCommerce checkout (classic form and express buttons)
add_action( 'woocommerce_after_checkout_validation', function ( $data, $errors ) {
	if ( is_wp_error( $errors ) && ysh_get( 'checkout' ) && ysh_stop( 'checkout' ) ) {
		$errors->add( 'ysh_denied', ysh_text( 'denied' ) );
	}
}, 1, 2 );

/* ---------- Everything else, by rule ---------- */

/**
 * Requests that need a pass and have no hook of their own.
 * ajax: an admin-ajax action. post: a field name in a posted form. rest: the start of a REST route (POST only).
 * An array is the answer the form's own script understands, with %s for the message; '' gives a plain refusal.
 * More can be added on the settings page, one per line (ajax:my_action, post:my_field, rest:/my/v1/route), or with the ysh_rules filter.
 */
function ysh_rules() {
	$r = array( 'ajax' => array(), 'post' => array(), 'rest' => array() );
	if ( ysh_get( 'forms' ) ) {
		$r['ajax'] = array(
			'nf_ajax_submit'                      => array( 'data' => array(), 'errors' => array( 'form' => array( 'ysh' => '%s' ) ), 'debug' => array() ), // Ninja Forms
			'send_sc_form'                        => array( 'error' => '%s' ), // ThemeREX Addons
			'wpforms_submit'                      => array( 'success' => false, 'data' => array( 'errors' => array( 'general' => array( 'footer' => '%s' ) ) ) ),
			'elementor_pro_forms_send_form'       => '',
			'fluentform_submit'                   => '',
			'forminator_submit_form_custom-forms' => '',
		);
		$r['post'] = array(
			'wpmtst_form_nonce' => '', // Strong Testimonials
			'gform_submit'      => '', // Gravity Forms
		);
		$r['rest'] = array(
			'/metform/v1/entries/', // MetForm
			'/mwai-ui/v1/chats/submit', // AI Engine chatbot: every message costs API credit
			'/mwai-ui/v1/files/upload',
		);
	}
	if ( ysh_get( 'checkout' ) ) {
		$r['rest'][] = '/wc/store/v1/checkout'; // WooCommerce checkout block
		$r['rest'][] = '/wc/store/checkout';
	}
	foreach ( preg_split( '/\R/', (string) ysh_get( 'rules' ) ) as $line ) {
		if ( preg_match( '/^\s*(ajax|post|rest)\s*:\s*(\S+)\s*$/', $line, $m ) ) {
			if ( 'rest' === $m[1] ) {
				$r['rest'][] = '/' . ltrim( $m[2], '/' );
			} else {
				$r[ $m[1] ][ $m[2] ] = '';
			}
		}
	}
	return (array) apply_filters( 'ysh_rules', $r );
}

add_action( 'init', 'ysh_gate', 1 );

function ysh_gate() {
	if ( ! ysh_form_post() || ! ysh_on() ) {
		return;
	}
	$rules  = ysh_rules();
	$answer = null;
	$action = wp_doing_ajax() && isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : ''; // phpcs:ignore WordPress.Security
	if ( '' !== $action && array_key_exists( $action, $rules['ajax'] ) ) {
		$answer = $rules['ajax'][ $action ];
	} else {
		foreach ( $rules['post'] as $field => $a ) {
			if ( isset( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security
				$answer = $a;
				break;
			}
		}
	}
	if ( null === $answer || ! ysh_stop( 'form' ) ) {
		return;
	}
	$text = ysh_text( 'denied' );
	if ( is_array( $answer ) ) {
		array_walk_recursive( $answer, function ( &$v ) use ( $text ) {
			if ( '%s' === $v ) {
				$v = $text;
			}
		} );
		wp_send_json( $answer );
	}
	if ( wp_doing_ajax() ) {
		wp_send_json( array( 'success' => false, 'data' => array( 'message' => $text ), 'message' => $text ), 403 );
	}
	wp_die( esc_html( $text ), '', array( 'response' => 403, 'back_link' => true ) );
}

add_filter( 'rest_request_before_callbacks', 'ysh_rest_gate', 1, 3 );

function ysh_rest_gate( $response, $handler, $request ) {
	if ( is_wp_error( $response ) || 'POST' !== $request->get_method() || ! ysh_on() ) {
		return $response;
	}
	$route = (string) $request->get_route();
	foreach ( ysh_rules()['rest'] as $start ) {
		if ( 0 === strpos( $route, $start ) ) {
			return ysh_stop( 0 === strpos( $route, '/wc/' ) ? 'checkout' : 'form' ) ? ysh_error() : $response;
		}
	}
	return $response;
}

/* ---------- XML-RPC ---------- */

/**
 * xmlrpc.php lets a bot try hundreds of passwords in one request and never shows a login form, so passwords are
 * refused there (see ysh_login_first). Jetpack and the WordPress.com apps are untouched: for its own signed requests
 * Jetpack replaces every 'authenticate' filter, this one included, with its signature check.
 * Pingbacks and trackbacks, which today carry little but spam, are closed with it.
 */
function ysh_xmlrpc_closed() {
	return ysh_on() && ysh_get( 'xmlrpc' );
}

add_filter( 'xmlrpc_methods', function ( $methods ) {
	if ( ysh_xmlrpc_closed() ) {
		unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
	}
	return $methods;
}, 99 );
add_filter( 'wp_headers', function ( $headers ) {
	if ( ysh_xmlrpc_closed() ) {
		unset( $headers['X-Pingback'] );
	}
	return $headers;
}, 99 );
add_filter( 'pings_open', function ( $open ) {
	return ysh_xmlrpc_closed() ? false : $open;
}, 99 );
