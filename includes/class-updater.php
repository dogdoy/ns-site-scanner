<?php
/**
 * Updates from GitHub Releases, through WordPress' normal update screen.
 * Reads the latest release of dogdoy/ns-site-scanner (public repo, no token) and offers its
 * attached zip (ns-site-scanner-x.y.z.zip) as the update package.
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Updater {

	const REPO      = 'dogdoy/ns-site-scanner';
	const SLUG      = 'ns-site-scanner';
	const CACHE_KEY = 'ns_site_scanner_gh_release';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/** Why the last GitHub lookup failed, per method ('api', 'redirect'). */
	private static $errors = array();

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'update_uri_filter' ), 10, 2 );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 2 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'manual_check' ) );
		add_action( 'admin_init', array( __CLASS__, 'after_version_change' ) );
		add_action( 'admin_notices', array( __CLASS__, 'check_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'check_notice' ) );
	}

	/** After install / manual zip upload: force a fresh core check so the auto-update link appears now. */
	public static function after_version_change() {
		$opt = self::SLUG . '_updater_seen';
		if ( get_site_option( $opt ) === NS_SITE_SCANNER_VERSION ) {
			return;
		}
		update_site_option( $opt, NS_SITE_SCANNER_VERSION );
		delete_site_transient( self::CACHE_KEY );
		delete_site_transient( 'update_plugins' );
	}

	private static function basename() {
		return plugin_basename( NS_SITE_SCANNER_FILE );
	}

	/** @return array|null ['version','package','url','notes','published'] */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached ? $cached : null;
			}
		}
		$data = self::from_api();
		if ( ! $data ) {
			$data = self::from_redirect();
		}
		set_site_transient( self::CACHE_KEY, $data ? $data : array(), $data ? self::CACHE_TTL : 15 * MINUTE_IN_SECONDS );
		return $data;
	}

	private static function request_args() {
		return array(
			'timeout' => 10,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . self::SLUG,
			),
		);
	}

	private static function from_api() {
		$res = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', self::request_args() );
		if ( is_wp_error( $res ) ) {
			self::$errors['api'] = $res->get_error_message();
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$remaining = wp_remote_retrieve_header( $res, 'x-ratelimit-remaining' );
			if ( ( 403 === $code || 429 === $code ) && '0' === (string) $remaining ) {
				self::$errors['api'] = 'GitHub API จำกัดจำนวนครั้งต่อ IP (rate limit, HTTP ' . $code . ')';
			} elseif ( 404 === $code ) {
				self::$errors['api'] = 'ไม่พบ release ใน repo (HTTP 404)';
			} else {
				self::$errors['api'] = 'HTTP ' . $code;
			}
			return null;
		}
		$json    = json_decode( wp_remote_retrieve_body( $res ), true );
		$version = isset( $json['tag_name'] ) ? ltrim( (string) $json['tag_name'], 'vV' ) : '';
		$package = '';
		foreach ( ( isset( $json['assets'] ) ? (array) $json['assets'] : array() ) as $asset ) {
			if ( preg_match( '/^' . preg_quote( self::SLUG, '/' ) . '-[\d.]+.*\.zip$/', ( isset( $asset['name'] ) ? (string) $asset['name'] : '' ) ) ) {
				$package = (string) $asset['browser_download_url'];
				break;
			}
		}
		if ( ! $version || ! $package || ! empty( $json['draft'] ) || ! empty( $json['prerelease'] ) ) {
			self::$errors['api'] = 'release ล่าสุดไม่มีไฟล์ ' . self::SLUG . '-x.y.z.zip';
			return null;
		}
		return array(
			'version'   => $version,
			'package'   => $package,
			'url'       => ( isset( $json['html_url'] ) ? (string) $json['html_url'] : '' ),
			'notes'     => ( isset( $json['body'] ) ? (string) $json['body'] : '' ),
			'published' => ( isset( $json['published_at'] ) ? (string) $json['published_at'] : '' ),
		);
	}

	/** API rate-limit fallback: releases/latest redirects to releases/tag/vX.Y.Z. */
	private static function from_redirect() {
		$args                = self::request_args();
		$args['redirection'] = 0;
		$res = wp_remote_head( 'https://github.com/' . self::REPO . '/releases/latest', $args );
		if ( is_wp_error( $res ) ) {
			self::$errors['redirect'] = $res->get_error_message();
			return null;
		}
		$location = (string) wp_remote_retrieve_header( $res, 'location' );
		if ( ! preg_match( '#/releases/tag/v?([0-9][0-9A-Za-z.\-]*)$#', $location, $m ) ) {
			self::$errors['redirect'] = 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ( $location ? ' → ' . $location : '' );
			return null;
		}
		$version = $m[1];
		return array(
			'version'   => $version,
			'package'   => 'https://github.com/' . self::REPO . '/releases/download/v' . $version . '/' . self::SLUG . '-' . $version . '.zip',
			'url'       => 'https://github.com/' . self::REPO . '/releases/tag/v' . $version,
			'notes'     => '',
			'published' => '',
		);
	}

	/** When GitHub can't be reached, report the installed version (keeps the auto-update link). */
	private static function release_or_current() {
		$release = self::latest();
		return $release ? $release : array( 'version' => NS_SITE_SCANNER_VERSION, 'package' => '' );
	}

	public static function update_uri_filter( $update, $plugin_data ) {
		if ( empty( $plugin_data['UpdateURI'] ) || false === strpos( $plugin_data['UpdateURI'], self::REPO ) ) {
			return $update;
		}
		$release = self::release_or_current();
		return array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'tested'       => get_bloginfo( 'version' ),
			'requires_php' => '5.6',
		);
	}

	public static function inject_update( $transient ) {
		// Don't require ->checked: before WP 4.4ish core only fills it when nothing changed,
		// so a fresh check would never show our update on old sites.
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}
		$release = self::release_or_current();
		$item    = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => self::basename(),
			'new_version'  => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'tested'       => get_bloginfo( 'version' ),
			'requires'     => '4.1',
			'requires_php' => '5.6',
			'icons'        => array(),
		);
		if ( version_compare( $release['version'], NS_SITE_SCANNER_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
			unset( $transient->no_update[ self::basename() ] );
		} else {
			$transient->no_update[ self::basename() ] = $item;
			unset( $transient->response[ self::basename() ] );
		}
		return $transient;
	}

	/** "View details" popup. */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::latest();
		if ( ! $release ) {
			return $result;
		}
		$notes = esc_html( $release['notes'] );
		$notes = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $notes );
		$notes = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $notes );
		$notes = nl2br( $notes );
		return (object) array(
			'name'          => 'NS Site Scanner',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'นพ',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release['package'],
			'requires'      => '4.1',
			'requires_php'  => '5.6',
			'tested'        => get_bloginfo( 'version' ),
			'last_updated'  => $release['published'],
			'sections'      => array(
				'description' => '<p>สแกนไฟล์ WordPress หาโค้ดแปลกปลอม มัลแวร์ และไฟล์ที่ถูกแก้ไข เทียบกับต้นฉบับจาก wordpress.org และกักไฟล์ที่น่าสงสัยได้</p>',
				'changelog'   => '<h4>v' . esc_html( $release['version'] ) . '</h4><p>' . $notes . '</p><p><a href="' . esc_url( $release['url'] ) . '" target="_blank" rel="noopener">ดูบน GitHub</a></p>',
			),
		);
	}

	/** Keep the folder name so the update replaces this plugin instead of adding a copy. */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		global $wp_filesystem;
		$wanted = trailingslashit( $remote_source ) . dirname( self::basename() ) . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new \WP_Error( 'ns_site_scanner_update_folder', 'ย้ายโฟลเดอร์อัปเดตไม่สำเร็จ' );
	}

	public static function clear_cache( $upgrader, $options ) {
		if ( isset( $options['type'] ) && 'plugin' === $options['type'] ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	public static function row_meta( $links, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		$url     = wp_nonce_url( admin_url( 'plugins.php?ns_site_scanner_check_update=1' ), 'ns_site_scanner_check_update' );
		$links[] = '<a href="' . esc_url( $url ) . '">ตรวจสอบอัปเดต</a>';
		return $links;
	}

	/** Is github.com blocked by WP_HTTP_BLOCK_EXTERNAL? */
	private static function http_blocked() {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		$allowed = defined( 'WP_ACCESSIBLE_HOSTS' ) ? (string) WP_ACCESSIBLE_HOSTS : '';
		return false === strpos( $allowed, 'github.com' ) && false === strpos( $allowed, '*' );
	}

	/** Result of the last "ตรวจสอบอัปเดต" click, shown once on the Plugins screen. */
	public static function check_notice() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$key    = 'ns_site_scanner_check_result_' . get_current_user_id();
		$result = get_site_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_site_transient( $key );

		$name     = '<strong>NS Site Scanner</strong>';
		$releases = 'https://github.com/' . self::REPO . '/releases';

		if ( '' === $result['latest'] ) {
			$lines = array();
			if ( $result['blocked'] ) {
				$lines[] = 'wp-config.php ตั้ง <code>WP_HTTP_BLOCK_EXTERNAL</code> ไว้ ทำให้เว็บเชื่อมต่อภายนอกไม่ได้ ให้เพิ่ม <code>github.com</code> และ <code>api.github.com</code> ใน <code>WP_ACCESSIBLE_HOSTS</code>';
			}
			foreach ( array( 'api' => 'api.github.com', 'redirect' => 'github.com' ) as $k => $host ) {
				if ( ! empty( $result['errors'][ $k ] ) ) {
					$lines[] = '<code>' . $host . '</code>: ' . esc_html( $result['errors'][ $k ] );
				}
			}
			echo '<div class="notice notice-error is-dismissible"><p>' . $name . ': ตรวจสอบอัปเดตไม่สำเร็จ เพราะเซิร์ฟเวอร์ดึงข้อมูลจาก GitHub ไม่ได้</p>'; // phpcs:ignore
			if ( $lines ) {
				echo '<ul style="list-style:disc;margin-left:2em">';
				foreach ( $lines as $line ) {
					echo '<li>' . $line . '</li>'; // phpcs:ignore
				}
				echo '</ul>';
			}
			echo '<p>ถ้า host บล็อกการเชื่อมต่อออกภายนอก ให้ติดต่อ host ให้อนุญาต <code>api.github.com</code> และ <code>github.com</code> หรือดาวน์โหลด zip จาก <a href="' . esc_url( $releases ) . '" target="_blank" rel="noopener">GitHub Releases</a> มาอัปโหลดเอง</p></div>';
			return;
		}

		$via = empty( $result['errors']['api'] ) ? '' : ' <span style="color:#646970">(GitHub API ใช้ไม่ได้: ' . esc_html( $result['errors']['api'] ) . ' — ใช้ทางสำรองแทน)</span>';
		if ( version_compare( $result['latest'], $result['installed'], '>' ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . $name . ': มีเวอร์ชันใหม่ <strong>' . esc_html( $result['latest'] ) . '</strong> (เว็บนี้ติดตั้ง ' . esc_html( $result['installed'] ) . ') กด <em>update now</em> ใต้ชื่อปลั๊กอินได้เลย' . $via . '</p></div>'; // phpcs:ignore
		} else {
			echo '<div class="notice notice-success is-dismissible"><p>' . $name . ': เป็นเวอร์ชันล่าสุดแล้ว (' . esc_html( $result['installed'] ) . ') — ล่าสุดบน GitHub คือ <a href="' . esc_url( $result['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $result['latest'] ) . '</a>' . $via . '</p></div>'; // phpcs:ignore
		}
	}

	/** "ตรวจสอบอัปเดต" link: skip the 6-hour cache and the 12-hour core check. */
	public static function manual_check() {
		if ( empty( $_GET['ns_site_scanner_check_update'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		check_admin_referer( 'ns_site_scanner_check_update' );
		delete_site_transient( self::CACHE_KEY );
		self::$errors = array();
		$release      = self::latest( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		set_site_transient(
			'ns_site_scanner_check_result_' . get_current_user_id(),
			array(
				'latest'    => $release ? $release['version'] : '',
				'url'       => $release ? $release['url'] : '',
				'installed' => NS_SITE_SCANNER_VERSION,
				'errors'    => self::$errors,
				'blocked'   => self::http_blocked(),
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'plugins.php?plugin_status=all' ) );
		exit;
	}
}
