<?php
/**
 * Plugin Name:       Yoctobe Shield
 * Plugin URI:        https://github.com/yoctobe/yoctobe-shield
 * Description:       Stops bots and spam with Cloudflare Turnstile. A visitor is checked once, in the background, and gets a pass; login, comments, forms and checkout refuse anything that arrives without one. Nothing to set up per form, and pages stay cacheable.
 * Version:           1.0.2
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * Author:            Yoctobe
 * Author URI:        https://yoctobe.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       yoctobe-shield
 * Update URI:        https://github.com/yoctobe/yoctobe-shield
 */
defined( 'ABSPATH' ) || exit;

if ( defined( 'YSH_VER' ) ) {
	return;
}
define( 'YSH_VER', '1.0.2' );
define( 'YSH_FILE', __FILE__ );
define( 'YSH_DIR', plugin_dir_path( __FILE__ ) );
define( 'YSH_URL', plugin_dir_url( __FILE__ ) );

require YSH_DIR . 'inc/core.php';
require YSH_DIR . 'inc/gate.php';
require YSH_DIR . 'inc/update.php';
require YSH_DIR . 'inc/admin.php';
