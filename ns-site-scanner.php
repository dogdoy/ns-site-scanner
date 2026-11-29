<?php
/**
 * Plugin Name:       NS Site Scanner
 * Plugin URI:        https://github.com/dogdoy/ns-site-scanner
 * Description:       สแกนไฟล์ WordPress หาโค้ดแปลกปลอม มัลแวร์ และไฟล์ที่ถูกแก้ไข — เทียบ checksum ของ core/plugin จาก wordpress.org ตรวจ pattern โค้ดอันตราย และกักไฟล์ที่น่าสงสัยได้
 * Version:           1.4.0
 * Requires at least: 4.1
 * Requires PHP:      5.6
 * Author:            นพ
 * License:           GPL-2.0-or-later
 * Text Domain:       ns-site-scanner
 * Update URI:        https://github.com/dogdoy/ns-site-scanner
 */

defined( 'ABSPATH' ) || exit;

define( 'NS_SITE_SCANNER_VERSION', '1.4.0' );
define( 'NS_SITE_SCANNER_FILE', __FILE__ );
define( 'NS_SITE_SCANNER_DIR', plugin_dir_path( __FILE__ ) );
define( 'NS_SITE_SCANNER_URL', plugin_dir_url( __FILE__ ) );

require_once NS_SITE_SCANNER_DIR . 'includes/class-updater.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-scanner.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-quarantine.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-fixer.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-unused.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-schedule.php';
require_once NS_SITE_SCANNER_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( '\NSSiteScanner\Scanner', 'install' ) );
register_deactivation_hook( __FILE__, array( '\NSSiteScanner\Schedule', 'unschedule' ) );

add_action(
	'plugins_loaded',
	function () {
		\NSSiteScanner\Updater::init();
		\NSSiteScanner\Schedule::init();
		\NSSiteScanner\Scanner::maybe_upgrade();
		if ( is_admin() ) {
			\NSSiteScanner\Admin::init();
		}
	}
);
