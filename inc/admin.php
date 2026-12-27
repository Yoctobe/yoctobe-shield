<?php
/**
 * Settings > Shield. Two keys, five switches, and a count of what was stopped.
 * Saving new keys runs a real Turnstile check in this browser; protection starts only when Cloudflare accepts both keys.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', function () {
	add_options_page( 'Yoctobe Shield', 'Shield', 'manage_options', 'yoctobe-shield', 'ysh_page' );
} );

add_action( 'admin_init', function () {
	register_setting( 'ysh', 'ysh_settings', array( 'sanitize_callback' => 'ysh_sanitize' ) );
} );

add_filter( 'plugin_action_links_' . plugin_basename( YSH_FILE ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=yoctobe-shield' ) ) . '">' . esc_html__( 'Settings', 'yoctobe-shield' ) . '</a>' );
	return $links;
} );

function ysh_sanitize( $in ) {
	$in  = (array) $in;
	$out = array_merge( ysh_defaults(), (array) get_option( 'ysh_settings', array() ) );
	$key = function ( $v ) {
		return is_string( $v ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', $v ) : '';
	};
	$out['sitekey'] = $key( isset( $in['sitekey'] ) ? $in['sitekey'] : '' );
	$secret         = $key( isset( $in['secret'] ) ? $in['secret'] : '' );
	if ( '' !== $secret ) { // left empty: the saved one stays
		$out['secret'] = $secret;
	}
	foreach ( array( 'login', 'comments', 'forms', 'checkout', 'xmlrpc' ) as $k ) {
		$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
	}
	$out['when']  = isset( $in['when'] ) && 'any' === $in['when'] ? 'any' : 'form';
	$out['rules'] = isset( $in['rules'] ) && is_string( $in['rules'] ) ? sanitize_textarea_field( $in['rules'] ) : '';
	return $out;
}

/** The settings page brings a Turnstile token made with the saved site key; Cloudflare must accept it with the saved secret. */
add_action( 'wp_ajax_ysh_arm', function () {
	check_ajax_referer( 'ysh_arm' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'You are not allowed to do this.', 'yoctobe-shield' ), 403 );
	}
	$answer = ysh_verify( isset( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : '', $why ); // phpcs:ignore WordPress.Security
	if ( true === $answer ) {
		update_option( 'ysh_armed', ysh_fingerprint(), true );
		delete_option( 'ysh_health' );
		wp_send_json_success();
	}
	if ( 'secret' === $why ) {
		wp_send_json_error( __( 'Cloudflare does not recognise the secret key. Copy it again from the widget and save.', 'yoctobe-shield' ) );
	}
	if ( 'unreachable' === $why ) {
		wp_send_json_error( __( 'This server could not reach challenges.cloudflare.com. Ask the host to allow outgoing HTTPS, then reload this page.', 'yoctobe-shield' ) );
	}
	/* translators: %s: error codes from Cloudflare */
	wp_send_json_error( sprintf( __( 'Cloudflare refused the check (%s). Reload this page to try again.', 'yoctobe-shield' ), $why ) );
} );

/** Until the keys are in, say so where an administrator will see it. */
add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ysh_on() || ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>' . wp_kses_post( sprintf(
		/* translators: %s: link to the settings page */
		__( 'Yoctobe Shield is installed but not protecting this site yet. <a href="%s">Finish the setup</a>.', 'yoctobe-shield' ),
		esc_url( admin_url( 'options-general.php?page=yoctobe-shield' ) )
	) ) . '</p></div>';
} );

/** Plugins that do the same job with a honeypot or a captcha. */
function ysh_replaced() {
	$found = array();
	$known = array(
		'honeypot/wp-armour.php'                         => 'WP Armour',
		'wp-armour-extended/wp-armour-extended.php'      => 'WP Armour Extended',
		'invisible-recaptcha/invisible-recaptcha.php'    => 'Invisible reCaptcha',
		'contact-form-7-honeypot/honeypot.php'           => 'Honeypot for Contact Form 7',
		'simple-cloudflare-turnstile/simple-cloudflare-turnstile.php' => 'Simple Cloudflare Turnstile',
		'antispam-bee/antispam_bee.php'                  => 'Antispam Bee',
	);
	foreach ( $known as $file => $name ) {
		if ( is_plugin_active( $file ) ) {
			$found[] = $name;
		}
	}
	return $found;
}

function ysh_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s = array();
	foreach ( array_keys( ysh_defaults() ) as $k ) {
		$s[ $k ] = ysh_get( $k );
	}
	$off    = defined( 'YSH_OFF' ) && YSH_OFF;
	$on     = ysh_on();
	$keys   = '' !== ysh_fingerprint();
	$health = (array) get_option( 'ysh_health', array() );
	$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	?>
	<div class="wrap">
		<h1>Yoctobe Shield</h1>

		<?php if ( $off ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Switched off by YSH_OFF in wp-config.php.', 'yoctobe-shield' ); ?></p></div>
		<?php elseif ( $on ) : ?>
			<div class="notice notice-success inline"><p><strong><?php esc_html_e( 'Protection is on.', 'yoctobe-shield' ); ?></strong>
			<?php esc_html_e( 'Cloudflare accepted both keys from this site.', 'yoctobe-shield' ); ?></p></div>
			<?php if ( ! empty( $health['at'] ) && $health['at'] > time() - DAY_IN_SECONDS ) : ?>
				<div class="notice notice-error inline"><p>
				<?php
				echo 'secret' === $health['why']
					? esc_html__( 'In the last 24 hours Cloudflare rejected the secret key. Visitors are being let through unchecked: paste the current secret key and save.', 'yoctobe-shield' )
					: esc_html__( 'In the last 24 hours this server could not reach Cloudflare at least once. Visitors were let through while it lasted.', 'yoctobe-shield' );
				?>
				</p></div>
			<?php endif; ?>
		<?php elseif ( $keys ) : ?>
			<div class="notice notice-info inline" id="ysh-arm"><p id="ysh-arm-text"><?php esc_html_e( 'Checking the keys with Cloudflare…', 'yoctobe-shield' ); ?></p><div id="ysh-arm-box"></div></div>
			<script>
			function yshArm() {
				var text = document.getElementById('ysh-arm-text'), box = document.getElementById('ysh-arm');
				function bad(m) { box.className = 'notice notice-error inline'; text.textContent = m; }
				turnstile.render('#ysh-arm-box', {
					sitekey: <?php echo wp_json_encode( (string) $s['sitekey'] ); ?>,
					action: 'setup',
					retry: 'never',
					callback: function (token) {
						var body = new URLSearchParams({ action: 'ysh_arm', _wpnonce: <?php echo wp_json_encode( wp_create_nonce( 'ysh_arm' ) ); ?>, token: token });
						fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
							.then(function (r) { return r.json(); })
							.then(function (j) { if (j && j.success) { location.reload(); } else { bad(j && j.data ? j.data : <?php echo wp_json_encode( __( 'The check failed. Reload this page to try again.', 'yoctobe-shield' ) ); ?>); } })
							.catch(function () { bad(<?php echo wp_json_encode( __( 'The check failed. Reload this page to try again.', 'yoctobe-shield' ) ); ?>); });
					},
					'error-callback': function (code) {
						code = String(code);
						bad(code.indexOf('1102') === 0
							? <?php echo wp_json_encode( sprintf( /* translators: %s: this site's host name */ __( 'Cloudflare does not allow this site key on %s. Add that hostname to the widget (Cloudflare dashboard > Turnstile > the widget > Hostnames), then reload this page.', 'yoctobe-shield' ), $host ) ); ?>
							: code.indexOf('1101') === 0
								? <?php echo wp_json_encode( __( 'Cloudflare does not recognise the site key. Copy it again from the widget and save.', 'yoctobe-shield' ) ); ?>
								: <?php echo wp_json_encode( __( 'Turnstile could not run in this browser. Error code:', 'yoctobe-shield' ) ); ?> + ' ' + code);
						return true;
					}
				});
			}
			</script>
			<script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=yshArm" async defer></script><?php // phpcs:ignore WordPress.WP.EnqueuedResources ?>
		<?php else : ?>
			<div class="notice notice-warning inline"><p>
			<?php
			echo wp_kses_post( sprintf(
				/* translators: %s: this site's host name */
				__( 'Not set up yet, so nothing is being checked. In the Cloudflare dashboard open <strong>Turnstile</strong>, create a widget (mode: Managed) with <code>%s</code> among its hostnames, and paste its two keys below. One widget can serve all your sites.', 'yoctobe-shield' ),
				esc_html( $host )
			) );
			?>
			</p></div>
		<?php endif; ?>

		<form method="post" action="options.php">
			<?php settings_fields( 'ysh' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ysh-sitekey"><?php esc_html_e( 'Site key', 'yoctobe-shield' ); ?></label></th>
					<td><input type="text" class="regular-text code" id="ysh-sitekey" name="ysh_settings[sitekey]" value="<?php echo esc_attr( $s['sitekey'] ); ?>" autocomplete="off" spellcheck="false"<?php disabled( defined( 'YSH_SITEKEY' ) ); ?>></td>
				</tr>
				<tr>
					<th scope="row"><label for="ysh-secret"><?php esc_html_e( 'Secret key', 'yoctobe-shield' ); ?></label></th>
					<td><input type="password" class="regular-text code" id="ysh-secret" name="ysh_settings[secret]" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' !== (string) $s['secret'] ? __( 'Saved. Paste a new one to replace it.', 'yoctobe-shield' ) : '' ); ?>"<?php disabled( defined( 'YSH_SECRET' ) ); ?>></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Ask for a pass on', 'yoctobe-shield' ); ?></th>
					<td><fieldset>
						<label><input type="checkbox" name="ysh_settings[login]" value="1"<?php checked( $s['login'] ); ?>> <?php esc_html_e( 'Login, registration and password reset', 'yoctobe-shield' ); ?></label><br>
						<label><input type="checkbox" name="ysh_settings[comments]" value="1"<?php checked( $s['comments'] ); ?>> <?php esc_html_e( 'Comments and reviews', 'yoctobe-shield' ); ?></label><br>
						<label><input type="checkbox" name="ysh_settings[forms]" value="1"<?php checked( $s['forms'] ); ?>> <?php esc_html_e( 'Contact, newsletter, job and review forms, and the AI chatbot', 'yoctobe-shield' ); ?></label><br>
						<label><input type="checkbox" name="ysh_settings[checkout]" value="1"<?php checked( $s['checkout'] ); ?>> <?php esc_html_e( 'WooCommerce checkout', 'yoctobe-shield' ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row">XML-RPC</th>
					<td><label><input type="checkbox" name="ysh_settings[xmlrpc]" value="1"<?php checked( $s['xmlrpc'] ); ?>> <?php esc_html_e( 'Refuse password logins through xmlrpc.php, and close pingbacks and trackbacks', 'yoctobe-shield' ); ?></label>
					<p class="description"><?php esc_html_e( 'Jetpack and the WordPress.com apps keep working: they sign their requests instead of sending a password.', 'yoctobe-shield' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Check a visitor', 'yoctobe-shield' ); ?></th>
					<td><fieldset>
						<label><input type="radio" name="ysh_settings[when]" value="form"<?php checked( 'any' !== $s['when'] ); ?>> <?php esc_html_e( 'When they start using a form (lightest: readers are never checked)', 'yoctobe-shield' ); ?></label><br>
						<label><input type="radio" name="ysh_settings[when]" value="any"<?php checked( 'any', $s['when'] ); ?>> <?php esc_html_e( 'As soon as they move the mouse, scroll, tap or type (for shops with express payment buttons such as Apple Pay)', 'yoctobe-shield' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Login, cart, checkout and account pages are always checked as soon as they open. A pass lasts 12 hours or 30 submissions, then the browser gets a new one by itself.', 'yoctobe-shield' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="ysh-rules"><?php esc_html_e( 'More forms', 'yoctobe-shield' ); ?></label></th>
					<td><textarea class="large-text code" rows="3" id="ysh-rules" name="ysh_settings[rules]" spellcheck="false" placeholder="ajax:my_form_action&#10;post:my_field_name&#10;rest:/my-plugin/v1/submit"><?php echo esc_textarea( $s['rules'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line, for a form that is not covered yet: ajax: and the admin-ajax action, post: and the name of a field the form always sends, or rest: and the start of the REST route.', 'yoctobe-shield' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<?php
		if ( $on ) {
			$log   = (array) get_option( 'ysh_stats', array() );
			$names = array(
				'login'    => __( 'Logins, registrations and password resets', 'yoctobe-shield' ),
				'comment'  => __( 'Comments', 'yoctobe-shield' ),
				'form'     => __( 'Form submissions', 'yoctobe-shield' ),
				'checkout' => __( 'Checkouts', 'yoctobe-shield' ),
			);
			$today = isset( $log[ gmdate( 'Y-m-d' ) ] ) ? (array) $log[ gmdate( 'Y-m-d' ) ] : array();
			echo '<h2>' . esc_html__( 'Stopped', 'yoctobe-shield' ) . '</h2><table class="widefat striped" style="max-width:640px"><thead><tr><th></th><th>' . esc_html__( 'Today', 'yoctobe-shield' ) . '</th><th>' . esc_html__( 'Last 30 days', 'yoctobe-shield' ) . '</th></tr></thead><tbody>';
			foreach ( $names as $k => $name ) {
				echo '<tr><td>' . esc_html( $name ) . '</td><td>' . (int) ( isset( $today[ $k ] ) ? $today[ $k ] : 0 ) . '</td><td>' . (int) array_sum( array_column( $log, $k ) ) . '</td></tr>';
			}
			echo '</tbody></table>';

			$old = ysh_replaced();
			if ( $old ) {
				/* translators: %s: plugin names */
				echo '<p>' . esc_html( sprintf( __( 'Now doing the same job, and safe to deactivate: %s.', 'yoctobe-shield' ), implode( ', ', $old ) ) ) . '</p>';
			}
		}
		?>
		<p class="description"><?php echo wp_kses_post( __( 'Locked out? Add <code>define( \'YSH_OFF\', true );</code> to wp-config.php, or deactivate the plugin from WordPress.com.', 'yoctobe-shield' ) ); ?></p>
	</div>
	<?php
}
