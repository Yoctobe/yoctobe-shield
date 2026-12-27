<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ysh\_%' OR option_name LIKE '\_transient\_ysh\_%' OR option_name LIKE '\_transient\_timeout\_ysh\_%'" ); // phpcs:ignore
