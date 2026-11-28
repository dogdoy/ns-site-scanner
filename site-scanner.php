<?php
/**
 * Plugin Name:       Site Scanner
 * Plugin URI:        https://github.com/dogdoy/site-scanner
 * Description:       สแกนไฟล์ WordPress หาโค้ดแปลกปลอม มัลแวร์ และไฟล์ที่ถูกแก้ไข — เทียบ checksum ของ core/plugin จาก wordpress.org ตรวจ pattern โค้ดอันตราย และกักไฟล์ที่น่าสงสัยได้
 * Version:           1.0.1
 * Requires at least: 4.1
 * Requires PHP:      5.6
 * Author:            นพ
 * License:           GPL-2.0-or-later
 * Text Domain:       site-scanner
 * Update URI:        https://github.com/dogdoy/site-scanner
 */

defined( 'ABSPATH' ) || exit;

define( 'SITE_SCANNER_VERSION', '1.0.1' );
define( 'SITE_SCANNER_FILE', __FILE__ );
define( 'SITE_SCANNER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_SCANNER_URL', plugin_dir_url( __FILE__ ) );

require_once SITE_SCANNER_DIR . 'includes/class-updater.php';
require_once SITE_SCANNER_DIR . 'includes/class-scanner.php';
require_once SITE_SCANNER_DIR . 'includes/class-quarantine.php';
require_once SITE_SCANNER_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( '\SiteScanner\Scanner', 'install' ) );

add_action(
	'plugins_loaded',
	function () {
		\SiteScanner\Updater::init();
		\SiteScanner\Scanner::maybe_upgrade();
		if ( is_admin() ) {
			\SiteScanner\Admin::init();
		}
	}
);
