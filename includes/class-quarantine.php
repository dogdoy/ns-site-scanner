<?php
/**
 * Quarantine: move a suspicious file out of the way (renamed so it can't run),
 * with restore and permanent delete.
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Quarantine {

	const OPTION = 'ns_site_scanner_quarantine';

	public static function dir() {
		return Scanner::norm( WP_CONTENT_DIR ) . '/ns-site-scanner-quarantine';
	}

	private static function ensure_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		Scanner::protect_dir( $dir );
		return is_dir( $dir ) && is_writable( $dir );
	}

	private static function registry() {
		return (array) get_option( self::OPTION, array() );
	}

	public static function stored_path( $rel ) {
		$reg = self::registry();
		return isset( $reg[ $rel ] ) ? $reg[ $rel ]['stored'] : '';
	}

	/** Files that would break the site (or this plugin) if moved. */
	private static function protected_file( $abs ) {
		$abs  = Scanner::norm( $abs );
		$name = strtolower( basename( $abs ) );
		if ( 'wp-config.php' === $name ) {
			return 'ไม่กัก wp-config.php เพราะเว็บจะใช้งานไม่ได้ ให้เปิดแก้ไขด้วยตัวเองแทน';
		}
		if ( 0 === strpos( $abs, Scanner::norm( NS_SITE_SCANNER_DIR ) . '/' ) ) {
			return 'ไม่สามารถกักไฟล์ของ NS Site Scanner เอง';
		}
		return '';
	}

	public static function quarantine( $id ) {
		global $wpdb;
		$row = Scanner::get_row( $id );
		if ( ! $row || 'open' !== $row['status'] ) {
			return new \WP_Error( 'ns_site_scanner_not_found', 'ไม่พบรายการนี้' );
		}
		$abs = Scanner::abs( $row['path'] );
		$abs_real = realpath( $abs );
		if ( ! $abs_real || ! is_file( $abs_real ) ) {
			return new \WP_Error( 'ns_site_scanner_missing', 'ไม่พบไฟล์นี้แล้ว' );
		}
		$abs_real = Scanner::norm( $abs_real );
		$inside   = 0 === strpos( $abs_real, Scanner::root() . '/' ) || 0 === strpos( $abs_real, Scanner::norm( WP_CONTENT_DIR ) . '/' );
		if ( ! $inside ) {
			return new \WP_Error( 'ns_site_scanner_outside', 'ไฟล์อยู่นอกโฟลเดอร์ WordPress' );
		}
		$why = self::protected_file( $abs_real );
		if ( $why ) {
			return new \WP_Error( 'ns_site_scanner_protected', $why );
		}
		if ( ! self::ensure_dir() ) {
			return new \WP_Error( 'ns_site_scanner_dir', 'สร้างโฟลเดอร์กักไฟล์ไม่ได้ (ตรวจสิทธิ์เขียนของ wp-content)' );
		}
		$stored = self::dir() . '/' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 8, false ) . '-' . sanitize_file_name( basename( $abs_real ) ) . '.quarantined';
		if ( ! @rename( $abs_real, $stored ) ) { // phpcs:ignore
			return new \WP_Error( 'ns_site_scanner_move', 'ย้ายไฟล์ไม่สำเร็จ (สิทธิ์ไฟล์ไม่พอ)' );
		}
		@chmod( $stored, 0600 ); // phpcs:ignore

		$reg                 = self::registry();
		$reg[ $row['path'] ] = array(
			'stored' => $stored,
			'md5'    => $row['md5'],
			'time'   => time(),
		);
		update_option( self::OPTION, $reg, false );
		$wpdb->update( Scanner::table(), array( 'status' => 'quarantined' ), array( 'id' => (int) $id ) ); // phpcs:ignore
		return true;
	}

	public static function restore( $id ) {
		global $wpdb;
		$row = Scanner::get_row( $id );
		if ( ! $row || 'quarantined' !== $row['status'] ) {
			return new \WP_Error( 'ns_site_scanner_not_found', 'ไม่พบรายการนี้' );
		}
		$reg = self::registry();
		if ( empty( $reg[ $row['path'] ] ) || ! is_file( $reg[ $row['path'] ]['stored'] ) ) {
			return new \WP_Error( 'ns_site_scanner_missing', 'ไม่พบไฟล์ที่กักไว้' );
		}
		$abs = Scanner::abs( $row['path'] );
		if ( file_exists( $abs ) ) {
			return new \WP_Error( 'ns_site_scanner_exists', 'มีไฟล์ชื่อนี้อยู่ที่ตำแหน่งเดิมแล้ว จึงไม่คืนทับ' );
		}
		if ( ! is_dir( dirname( $abs ) ) ) {
			wp_mkdir_p( dirname( $abs ) );
		}
		if ( ! @rename( $reg[ $row['path'] ]['stored'], $abs ) ) { // phpcs:ignore
			return new \WP_Error( 'ns_site_scanner_move', 'คืนไฟล์ไม่สำเร็จ (สิทธิ์ไฟล์ไม่พอ)' );
		}
		@chmod( $abs, 0644 ); // phpcs:ignore
		unset( $reg[ $row['path'] ] );
		update_option( self::OPTION, $reg, false );
		$wpdb->update( Scanner::table(), array( 'status' => 'open' ), array( 'id' => (int) $id ) ); // phpcs:ignore
		return true;
	}

	public static function delete( $id ) {
		global $wpdb;
		$row = Scanner::get_row( $id );
		if ( ! $row || 'quarantined' !== $row['status'] ) {
			return new \WP_Error( 'ns_site_scanner_not_found', 'ไม่พบรายการนี้' );
		}
		$reg = self::registry();
		if ( ! empty( $reg[ $row['path'] ] ) && is_file( $reg[ $row['path'] ]['stored'] ) ) {
			if ( ! @unlink( $reg[ $row['path'] ]['stored'] ) ) { // phpcs:ignore
				return new \WP_Error( 'ns_site_scanner_delete', 'ลบไฟล์ไม่สำเร็จ' );
			}
		}
		unset( $reg[ $row['path'] ] );
		update_option( self::OPTION, $reg, false );
		$wpdb->delete( Scanner::table(), array( 'id' => (int) $id ) ); // phpcs:ignore
		return true;
	}
}
