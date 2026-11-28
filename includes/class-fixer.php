<?php
/**
 * Auto-fix: point a Wordfence "Extended Protection" setup back at this site's own
 * wordfence-waf.php (it often still points at another site after a copy/move).
 *
 * Only touches the auto_prepend_file line inside the block Wordfence wrote
 * ("; Wordfence WAF" in .user.ini / php.ini, "# Wordfence WAF" in .htaccess).
 * Everything it changes is backed up first and can be undone.
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Fixer {

	const OPTION = 'ns_site_scanner_fixes';

	private static function backup_dir() {
		$dir = Quarantine::dir() . '/backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		Scanner::protect_dir( Quarantine::dir() );
		Scanner::protect_dir( $dir );
		return $dir;
	}

	public static function fixes() {
		return (array) get_option( self::OPTION, array() );
	}

	/** Does this result row have an issue we can fix? */
	public static function fixable( $issues ) {
		foreach ( (array) $issues as $i ) {
			if ( isset( $i['fix'] ) && 'wordfence_path' === $i['fix'] ) {
				return true;
			}
		}
		return false;
	}

	/** Path as Wordfence writes it in wordfence-waf.php: relative to the site root, starting with "/". */
	private static function rel_from_root( $abs ) {
		$root = Scanner::root();
		$abs  = Scanner::norm( $abs );
		if ( 0 === strpos( $abs . '/', $root . '/' ) ) {
			return '/' . ltrim( substr( $abs, strlen( $root ) ), '/' );
		}
		$a = explode( '/', trim( $root, '/' ) );
		$b = explode( '/', trim( $abs, '/' ) );
		while ( $a && $b && $a[0] === $b[0] ) {
			array_shift( $a );
			array_shift( $b );
		}
		return '/' . str_repeat( '../', count( $a ) ) . implode( '/', $b );
	}

	/** Same text Wordfence's getWAFBootstrapContent() produces. */
	public static function bootstrap_content( $chain ) {
		$prev = '';
		if ( '' !== $chain ) {
			$prev = sprintf(
				"\n// This file was the current value of auto_prepend_file during the Wordfence WAF installation (%2\$s)\nif (file_exists(%1\$s)) {\n\tinclude_once %1\$s;\n}",
				var_export( $chain, true ), // phpcs:ignore
				gmdate( 'r' )
			);
		}
		return sprintf(
			"<?php\n// Before removing this file, please verify the PHP ini setting `auto_prepend_file` does not point to this.\n%3\$s\nif (file_exists(__DIR__.%1\$s)) {\n\tdefine(\"WFWAF_LOG_PATH\", __DIR__.%2\$s);\n\tinclude_once __DIR__.%1\$s;\n}",
			var_export( self::rel_from_root( Scanner::norm( WP_PLUGIN_DIR ) . '/wordfence/waf/bootstrap.php' ), true ), // phpcs:ignore
			var_export( rtrim( self::rel_from_root( Scanner::norm( WP_CONTENT_DIR ) . '/wflogs' ), '/' ) . '/', true ), // phpcs:ignore
			$prev
		);
	}

	/** Find the Wordfence block and the auto_prepend_file value(s) in it. */
	private static function parse_config( $content, $is_htaccess ) {
		$re = $is_htaccess
			? '/^[ \t]*#[ \t]*Wordfence WAF[ \t]*\r?$.*?^[ \t]*#[ \t]*END Wordfence WAF[ \t]*\r?$/ms'
			: '/^[ \t]*;[ \t]*Wordfence WAF[ \t]*\r?$.*?^[ \t]*;[ \t]*END Wordfence WAF[ \t]*\r?$/ms';
		if ( ! preg_match( $re, $content, $block, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$line = $is_htaccess
			? '/(\bphp_value[ \t]+auto_prepend_file[ \t]+)([\'"]?)([^\'"\r\n]+?)\2([ \t]*\r?$)/m'
			: '/(\bauto_prepend_file[ \t]*=[ \t]*)([\'"]?)([^\'"\r\n;]+?)\2([ \t]*(?:;[^\r\n]*)?\r?$)/m';
		if ( ! preg_match_all( $line, $block[0][0], $m, PREG_SET_ORDER ) ) {
			return null;
		}
		$targets = array();
		foreach ( $m as $one ) {
			$targets[] = trim( $one[3] );
		}
		return array(
			'block'   => $block[0][0],
			'offset'  => $block[0][1],
			'line_re' => $line,
			'targets' => array_values( array_unique( $targets ) ),
		);
	}

	/** Write a file atomically next to the original, keeping its permissions. */
	private static function write( $path, $content ) {
		$tmp = $path . '.ns-tmp-' . wp_generate_password( 6, false );
		if ( false === @file_put_contents( $tmp, $content ) ) { // phpcs:ignore
			return false;
		}
		if ( file_exists( $path ) ) {
			@chmod( $tmp, fileperms( $path ) & 0777 ); // phpcs:ignore
		} else {
			@chmod( $tmp, 0644 ); // phpcs:ignore
		}
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return false;
		}
		return true;
	}

	private static function backup( $path ) {
		if ( ! file_exists( $path ) ) {
			return '';
		}
		$dest = self::backup_dir() . '/' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false ) . '-' . sanitize_file_name( basename( $path ) ) . '.bak';
		return @copy( $path, $dest ) ? $dest : false; // phpcs:ignore
	}

	/**
	 * Point the Wordfence auto_prepend_file in a config file at this site's wordfence-waf.php.
	 *
	 * @return array|\WP_Error
	 */
	public static function fix_wordfence( $id ) {
		global $wpdb;
		$row = Scanner::get_row( $id );
		if ( ! $row || 'open' !== $row['status'] || ! self::fixable( json_decode( $row['issues'], true ) ) ) {
			return new \WP_Error( 'nss_fix', 'รายการนี้แก้อัตโนมัติไม่ได้' );
		}

		$root   = Scanner::root();
		$config = Scanner::real( Scanner::abs( $row['path'] ) );
		$name   = strtolower( basename( (string) $config ) );
		if ( ! $config || dirname( $config ) !== $root || ! in_array( $name, array( '.user.ini', 'php.ini', '.htaccess' ), true ) ) {
			return new \WP_Error( 'nss_fix', 'แก้อัตโนมัติได้เฉพาะ .user.ini / php.ini / .htaccess ที่ root ของเว็บนี้' );
		}
		if ( ! is_file( Scanner::norm( WP_PLUGIN_DIR ) . '/wordfence/waf/bootstrap.php' ) ) {
			return new \WP_Error( 'nss_fix', 'ไม่พบปลั๊กอิน Wordfence ในเว็บนี้ (wp-content/plugins/wordfence) จึงไม่แก้ให้' );
		}
		if ( ! is_writable( $config ) ) {
			return new \WP_Error( 'nss_fix', basename( $config ) . ' เขียนไม่ได้ (สิทธิ์ไฟล์)' );
		}

		$content = (string) file_get_contents( $config ); // phpcs:ignore
		$is_ht   = '.htaccess' === $name;
		$parsed  = self::parse_config( $content, $is_ht );
		if ( ! $parsed ) {
			return new \WP_Error( 'nss_fix', 'ไม่พบ block "Wordfence WAF" ที่ Wordfence เขียนไว้ใน ' . basename( $config ) . ' จึงไม่แก้ให้ (ควรตรวจและแก้เอง)' );
		}

		$own   = $root . '/wordfence-waf.php';
		$chain = '';
		foreach ( $parsed['targets'] as $target ) {
			if ( 'wordfence-waf.php' !== strtolower( basename( $target ) ) ) {
				return new \WP_Error( 'nss_fix', 'ใน block ของ Wordfence มี auto_prepend_file ที่ไม่ใช่ wordfence-waf.php (' . $target . ') จึงไม่แก้ให้' );
			}
			$real = Scanner::real( $target );
			if ( $real ) {
				$wf = Scanner::wordfence_bootstrap( $real );
				if ( ! $wf ) {
					return new \WP_Error( 'nss_fix', 'ไฟล์ปลายทาง ' . $target . ' ไม่ตรงกับ template ของ Wordfence จึงไม่แก้ให้' );
				}
				if ( '' !== $wf['chain'] ) {
					$chain = $wf['chain'];
				}
			}
		}
		if ( false !== strpos( $own, "'" ) || false !== strpos( $own, '"' ) ) {
			return new \WP_Error( 'nss_fix', 'path ของเว็บมีเครื่องหมายคำพูด แก้อัตโนมัติไม่ได้' );
		}

		// This site's own bootstrap: keep it if it's already right, never overwrite a file that isn't Wordfence's.
		$own_wf      = file_exists( $own ) ? Scanner::wordfence_bootstrap( $own ) : null;
		$write_own   = false;
		$own_content = '';
		if ( file_exists( $own ) && ! $own_wf ) {
			return new \WP_Error( 'nss_fix', 'wordfence-waf.php ของเว็บนี้ไม่ตรงกับ template ของ Wordfence จึงไม่เขียนทับ (ควรตรวจไฟล์นี้)' );
		}
		if ( ! $own_wf || ( '' !== $chain && $own_wf['chain'] !== $chain ) ) {
			$write_own   = true;
			$own_content = self::bootstrap_content( '' !== $chain ? $chain : ( $own_wf ? $own_wf['chain'] : '' ) );
			if ( ! is_writable( $root ) && ! ( file_exists( $own ) && is_writable( $own ) ) ) {
				return new \WP_Error( 'nss_fix', 'เขียน wordfence-waf.php ที่ root ของเว็บไม่ได้ (สิทธิ์ไฟล์)' );
			}
		}

		// New config: only the auto_prepend_file value(s) inside Wordfence's block change.
		$new_block  = preg_replace_callback(
			$parsed['line_re'],
			function ( $m ) use ( $own ) {
				$q = '' !== $m[2] ? $m[2] : "'";
				return $m[1] . $q . $own . $q . $m[4];
			},
			$parsed['block']
		);
		$new_config = substr( $content, 0, $parsed['offset'] ) . $new_block . substr( $content, $parsed['offset'] + strlen( $parsed['block'] ) );

		// Back up, then write.
		$record = array(
			'id'    => wp_generate_password( 10, false ),
			'time'  => time(),
			'label' => basename( $config ) . ' → ' . Scanner::rel( $own ),
			'from'  => implode( ', ', $parsed['targets'] ),
			'files' => array(),
		);
		$files = array( $config => $new_config );
		if ( $write_own ) {
			$files = array( $own => $own_content ) + $files; // bootstrap first, config last.
		}
		foreach ( $files as $path => $data ) {
			$bak = self::backup( $path );
			if ( false === $bak ) {
				return new \WP_Error( 'nss_fix', 'สำรองไฟล์ ' . basename( $path ) . ' ไม่สำเร็จ จึงยังไม่แก้อะไร' );
			}
			$record['files'][] = array(
				'path'   => $path,
				'backup' => $bak,
				'md5'    => md5( $data ),
			);
		}
		$written = array();
		foreach ( $files as $path => $data ) {
			if ( ! self::write( $path, $data ) ) {
				self::restore_files( $written );
				return new \WP_Error( 'nss_fix', 'เขียน ' . basename( $path ) . ' ไม่สำเร็จ คืนไฟล์เดิมให้แล้ว' );
			}
			foreach ( $record['files'] as $f ) {
				if ( $f['path'] === $path ) {
					$written[] = $f;
				}
			}
		}

		// Verify what we wrote reads back the way we expect.
		$check = self::parse_config( (string) file_get_contents( $config ), $is_ht ); // phpcs:ignore
		$ok    = $check && array( $own ) === $check['targets'] && Scanner::wordfence_bootstrap( $own );
		if ( ! $ok ) {
			self::restore_files( $written );
			return new \WP_Error( 'nss_fix', 'ตรวจผลหลังแก้ไม่ผ่าน คืนไฟล์เดิมให้แล้ว' );
		}

		$fixes                    = self::fixes();
		$fixes[ $record['id'] ]   = $record;
		update_option( self::OPTION, $fixes, false );
		$wpdb->delete( Scanner::table(), array( 'id' => (int) $id ) ); // phpcs:ignore

		return array(
			'message' => 'แก้แล้ว: ' . basename( $config ) . ' ชี้ไปที่ ' . Scanner::rel( $own ) . ( $write_own ? ' (เขียน wordfence-waf.php ของเว็บนี้ใหม่' . ( '' !== $chain ? ' โดยยัง include ' . $chain . ' เหมือนเดิม' : '' ) . ')' : '' ) . ' — PHP อาจใช้เวลาประมาณ 5 นาทีกว่าจะอ่านค่าใหม่ หลังจากนั้นให้สแกนอีกครั้ง',
		);
	}

	/** Put files back from their backups (or remove files that didn't exist before). */
	private static function restore_files( $files ) {
		foreach ( array_reverse( (array) $files ) as $f ) {
			if ( '' === $f['backup'] ) {
				@unlink( $f['path'] ); // phpcs:ignore
			} elseif ( is_file( $f['backup'] ) ) {
				self::write( $f['path'], (string) file_get_contents( $f['backup'] ) ); // phpcs:ignore
			}
		}
	}

	public static function undo( $fix_id ) {
		$fixes = self::fixes();
		if ( empty( $fixes[ $fix_id ] ) ) {
			return new \WP_Error( 'nss_undo', 'ไม่พบรายการนี้' );
		}
		$rec = $fixes[ $fix_id ];
		foreach ( $rec['files'] as $f ) {
			if ( ! file_exists( $f['path'] ) || md5_file( $f['path'] ) !== $f['md5'] ) {
				return new \WP_Error( 'nss_undo', basename( $f['path'] ) . ' ถูกแก้ไขหลังจากนั้นแล้ว จึงไม่ย้อนกลับให้ (ไฟล์สำรองอยู่ที่ ' . Scanner::rel( (string) $f['backup'] ) . ')' );
			}
			if ( '' !== $f['backup'] && ! is_file( $f['backup'] ) ) {
				return new \WP_Error( 'nss_undo', 'ไม่พบไฟล์สำรองของ ' . basename( $f['path'] ) );
			}
		}
		self::restore_files( $rec['files'] );
		unset( $fixes[ $fix_id ] );
		update_option( self::OPTION, $fixes, false );
		return array( 'message' => 'ย้อนกลับแล้ว — PHP อาจใช้เวลาประมาณ 5 นาทีกว่าจะอ่านค่าเดิม' );
	}

	/** Forget a fix (keeps backup files on disk). */
	public static function dismiss( $fix_id ) {
		$fixes = self::fixes();
		unset( $fixes[ $fix_id ] );
		update_option( self::OPTION, $fixes, false );
		return true;
	}
}
