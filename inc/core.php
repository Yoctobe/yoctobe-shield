<?php
/**
 * Settings, the pass, and the one conversation with Cloudflare.
 *
 * A visitor's browser runs a Turnstile check once. The site confirms the result with Cloudflare and hands the browser a
 * signed cookie: the pass. Everything else only looks at the pass, so no page waits for Cloudflare, pages stay the same
 * for every visitor (page caches keep working) and nobody is checked twice in a row.
 */
defined( 'ABSPATH' ) || exit;

function ysh_defaults() {
	return array(
		'sitekey'  => '',
		'secret'   => '',
		'login'    => 1,
		'comments' => 1,
		'forms'    => 1,
		'checkout' => 1,
		'xmlrpc'   => 1,
		'when'     => 'form',
		'rules'    => '',
	);
}

/** One setting. The keys can also be set in wp-config.php with YSH_SITEKEY and YSH_SECRET. */
function ysh_get( $key ) {
	$s = array_merge( ysh_defaults(), (array) get_option( 'ysh_settings', array() ) );
	if ( defined( 'YSH_SITEKEY' ) ) {
		$s['sitekey'] = (string) YSH_SITEKEY;
	}
	if ( defined( 'YSH_SECRET' ) ) {
		$s['secret'] = (string) YSH_SECRET;
	}
	return isset( $s[ $key ] ) ? $s[ $key ] : null;
}

function ysh_fingerprint() {
	$k = (string) ysh_get( 'sitekey' );
	$s = (string) ysh_get( 'secret' );
	return '' !== $k && '' !== $s ? md5( $k . '|' . $s ) : '';
}

/**
 * Protection runs only after this pair of keys has passed a real check from the settings page.
 * Wrong keys can therefore never lock anyone out. define( 'YSH_OFF', true ) in wp-config.php switches everything off.
 */
function ysh_on() {
	if ( defined( 'YSH_OFF' ) && YSH_OFF ) {
		return false;
	}
	$f = ysh_fingerprint();
	return '' !== $f && hash_equals( $f, (string) get_option( 'ysh_armed', '' ) );
}

/* ---------- Page caches ---------- */

/**
 * A cached page was built either with the script or without it. So the page caches are emptied whenever protection
 * switches on or off, its settings change, or the plugin is updated: a visitor on a stale page without the script
 * would never get a pass.
 */
function ysh_purge() {
	do_action( 'litespeed_purge_all' ); // LiteSpeed Cache
	do_action( 'wpfc_clear_all_cache', false ); // WP Fastest Cache
	if ( function_exists( 'wp_cache_clear_cache' ) ) { // WP Super Cache
		wp_cache_clear_cache();
	}
	if ( function_exists( 'rocket_clean_domain' ) ) { // WP Rocket
		rocket_clean_domain();
	}
	if ( function_exists( 'w3tc_flush_all' ) ) { // W3 Total Cache
		w3tc_flush_all();
	}
	do_action( 'ysh_purge' );
}

foreach ( array( 'ysh_armed', 'ysh_settings' ) as $ysh_option ) {
	add_action( 'add_option_' . $ysh_option, 'ysh_purge', 10, 0 );
	add_action( 'update_option_' . $ysh_option, 'ysh_purge', 10, 0 );
	add_action( 'delete_option_' . $ysh_option, 'ysh_purge', 10, 0 );
}

add_action( 'init', function () {
	if ( YSH_VER !== get_option( 'ysh_version' ) ) {
		update_option( 'ysh_version', YSH_VER, true );
		ysh_purge();
	}
}, 20 );

/* ---------- The pass ---------- */

/** A pass is "expiry.id.signature". The signature ties it to this site and to the browser that earned it. */
function ysh_sig( $exp, $id ) {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
	return substr( hash_hmac( 'sha256', $exp . '|' . $id . '|' . $ua, wp_salt( 'nonce' ) . '|ysh' ), 0, 40 );
}

/**
 * A genuine, unexpired pass that still has uses left. Each pass covers a limited number of protected requests (30),
 * so one solved check cannot feed a bot for hours: after that the browser quietly gets a new one.
 */
function ysh_has_pass() {
	static $ok = null;
	if ( null !== $ok ) {
		return $ok;
	}
	$c  = isset( $_COOKIE['ysh_pass'] ) && is_string( $_COOKIE['ysh_pass'] ) ? $_COOKIE['ysh_pass'] : '';
	$ok = 1 === preg_match( '/^(\d{10})\.([0-9a-f]{20})\.([0-9a-f]{40})$/', $c, $m ) && (int) $m[1] > time() && hash_equals( ysh_sig( $m[1], $m[2] ), $m[3] );
	if ( $ok ) {
		$key  = 'ysh_use_' . $m[2];
		$max  = max( 1, (int) apply_filters( 'ysh_pass_uses', 30 ) );
		$used = (int) get_transient( $key );
		$ok   = $used < $max;
		if ( $ok ) {
			set_transient( $key, $used + 1, max( 60, (int) $m[1] - time() ) );
			if ( $used + 1 >= $max ) { // last use: the browser fetches a new pass before its next request
				ysh_cookie( 'ysh_ok', '', time() - DAY_IN_SECONDS, false );
			}
		}
	}
	return $ok;
}

function ysh_cookie( $name, $value, $expires, $http_only ) {
	if ( headers_sent() ) {
		return;
	}
	setcookie( $name, $value, array(
		'expires'  => $expires,
		'path'     => '/',
		'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
		'secure'   => is_ssl(),
		'httponly' => $http_only,
		'samesite' => 'Lax',
	) );
}

/** ysh_pass is the pass itself and cannot be read by scripts. ysh_ok only tells the page's script that a pass exists. */
function ysh_grant() {
	$exp = time() + max( 300, (int) apply_filters( 'ysh_pass_ttl', 12 * HOUR_IN_SECONDS ) );
	$id  = bin2hex( random_bytes( 10 ) );
	ysh_cookie( 'ysh_pass', $exp . '.' . $id . '.' . ysh_sig( $exp, $id ), $exp, true );
	ysh_cookie( 'ysh_ok', '1', $exp - 60, false );
}

/** People who write on the site are not checked. */
function ysh_staff() {
	return is_user_logged_in() && current_user_can( 'edit_posts' );
}

/**
 * True when this request has to be refused: protection is on and the visitor has no valid pass.
 * Counts the refusal once and tells the browser to run the check again before the next try.
 */
function ysh_stop( $what ) {
	if ( ! ysh_on() || ysh_staff() || ysh_has_pass() ) {
		return false;
	}
	ysh_refuse( $what );
	return true;
}

function ysh_refuse( $what ) {
	static $counted = array();
	$GLOBALS['ysh_refused'] = true;
	if ( isset( $counted[ $what ] ) ) {
		return;
	}
	$counted[ $what ] = 1;
	$day              = gmdate( 'Y-m-d' );
	$log              = (array) get_option( 'ysh_stats', array() );
	$log[ $day ][ $what ] = ( isset( $log[ $day ][ $what ] ) ? (int) $log[ $day ][ $what ] : 0 ) + 1;
	if ( count( $log ) > 30 ) {
		ksort( $log );
		$log = array_slice( $log, -30, null, true );
	}
	update_option( 'ysh_stats', $log, false );
	ysh_cookie( 'ysh_ok', '', time() - DAY_IN_SECONDS, false );
}

function ysh_error() {
	return new WP_Error( 'ysh_denied', ysh_text( 'denied' ), array( 'status' => 403 ) );
}

/* ---------- Cloudflare ---------- */

/**
 * Asks Cloudflare whether a Turnstile token is genuine.
 * true: a real visitor. false: not one. null: no answer could be had ($why says which: 'unreachable' or 'secret').
 */
function ysh_verify( $token, &$why = '' ) {
	$why = 'token';
	if ( ! is_string( $token ) || 1 !== preg_match( '/^[A-Za-z0-9._\-]{20,2048}$/', $token ) ) {
		return false;
	}
	$r = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
		'timeout' => 8,
		'body'    => array(
			'secret'   => (string) ysh_get( 'secret' ),
			'response' => $token,
		),
	) );
	$j = is_wp_error( $r ) ? null : json_decode( (string) wp_remote_retrieve_body( $r ), true );
	if ( ! is_array( $j ) || ! isset( $j['success'] ) ) {
		$why = 'unreachable';
		return null;
	}
	if ( true === $j['success'] ) {
		$why = '';
		return true;
	}
	$codes = isset( $j['error-codes'] ) ? (array) $j['error-codes'] : array();
	if ( array_intersect( $codes, array( 'invalid-input-secret', 'missing-input-secret' ) ) ) {
		$why = 'secret';
		return null;
	}
	if ( in_array( 'internal-error', $codes, true ) ) { // Cloudflare's own fault, not the visitor's
		$why = 'unreachable';
		return null;
	}
	$why = implode( ', ', array_map( 'sanitize_key', $codes ) );
	return false;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'ysh/v1', '/pass', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => 'ysh_rest_pass',
	) );
} );

/** The page's script brings the Turnstile token here and leaves with the pass. */
function ysh_rest_pass( $request ) {
	$ok = false;
	if ( ysh_on() ) {
		$answer = ysh_verify( $request->get_param( 'token' ), $why );
		if ( null === $answer ) {
			// Cloudflare is down or the secret key was revoked: let people through rather than lock everyone out, and say so in the admin.
			update_option( 'ysh_health', array( 'why' => $why, 'at' => time() ), false );
		}
		$ok = false !== $answer;
		if ( $ok ) {
			ysh_grant();
		}
	}
	$r = new WP_REST_Response( array( 'ok' => $ok ), $ok ? 200 : 403 );
	$r->header( 'Cache-Control', 'no-store' );
	$r->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
	return $r;
}

/* ---------- The page's script ---------- */

add_action( 'wp_enqueue_scripts', 'ysh_script' );
add_action( 'login_enqueue_scripts', 'ysh_script' );

function ysh_script() {
	if ( ! ysh_on() ) {
		return;
	}
	// Pages where a visitor may send something within a second of arriving: check at once instead of at the first keystroke.
	$now = 'login_enqueue_scripts' === current_action()
		|| ( function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() || is_account_page() ) );
	$min = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
	wp_enqueue_script( 'ysh', YSH_URL . 'assets/shield' . $min . '.js', array(), YSH_VER, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_add_inline_script( 'ysh', 'window.yshConfig=' . wp_json_encode( array(
		'k' => (string) ysh_get( 'sitekey' ),
		'u' => wp_make_link_relative( rest_url( 'ysh/v1/pass' ) ),
		'e' => $now ? 1 : 0,
		'a' => 'any' === ysh_get( 'when' ) ? 1 : 0,
		't' => array( ysh_text( 'wait' ), ysh_text( 'fail' ) ),
	) ) . ';', 'before' );
}

/* ---------- Words shown to visitors ---------- */

function ysh_lang() {
	if ( function_exists( 'pll_current_language' ) && pll_current_language() ) {
		return (string) pll_current_language();
	}
	$wpml = apply_filters( 'wpml_current_language', null );
	return $wpml ? (string) $wpml : substr( determine_locale(), 0, 2 );
}

function ysh_text( $key ) {
	$t = array(
		'wait'   => array( 'Checking your browser…', 'Vérification de votre navigateur…' ),
		'fail'   => array(
			'The security check could not run. Reload the page or pause your ad blocker, then try again.',
			'La vérification de sécurité n’a pas pu s’exécuter. Rechargez la page ou mettez votre bloqueur de publicité en pause, puis réessayez.',
		),
		'denied' => array(
			'The security check did not finish. Please wait a second and send it again.',
			'La vérification de sécurité n’était pas terminée. Patientez une seconde, puis renvoyez.',
		),
	);
	return (string) apply_filters( 'ysh_text', $t[ $key ][ 0 === strpos( ysh_lang(), 'fr' ) ? 1 : 0 ], $key );
}
