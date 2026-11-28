<?php
/**
 * Code that isn't in use but can still be reached by URL:
 *  - folders in wp-content that hold plugins but aren't the plugins folder
 *    (e.g. "plugins_disabled", "plugins-old")
 *  - plugins that are installed but not active
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Unused {

	/** wp-content folders that are never treated as "disabled plugin folders". */
	private static function skip_folders() {
		return array(
			'plugins',
			'mu-plugins',
			'themes',
			'uploads',
			'languages',
			'upgrade',
			'upgrade-temp-backup',
			'cache',
			'wflogs',
			basename( Quarantine::dir() ),
			'site-scanner-quarantine',
		);
	}

	private static function load_wp_plugin_api() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/** Plugin names found one level down (dir/<plugin>/<main>.php), the way WordPress lays out plugins. */
	public static function plugins_in( $dir ) {
		$names = array();
		foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR ) as $sub ) {
			if ( is_link( $sub ) ) {
				continue;
			}
			foreach ( (array) glob( $sub . '/*.php' ) as $file ) {
				$head = get_file_data( $file, array( 'Name' => 'Plugin Name' ) );
				if ( ! empty( $head['Name'] ) ) {
					$names[] = $head['Name'];
					break;
				}
			}
			if ( count( $names ) >= 300 ) {
				break;
			}
		}
		return $names;
	}

	private static function dir_size( $dir ) {
		$size  = 0;
		$count = 0;
		try {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );
			foreach ( $it as $f ) {
				if ( $f->isFile() && ! $f->isLink() ) {
					$size += $f->getSize();
					++$count;
				}
			}
		} catch ( \Exception $e ) {
			return array( 0, 0 );
		}
		return array( $size, $count );
	}

	private static function is_active( $file ) {
		return is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) );
	}

	/** @return array { folders: [...], inactive: [...] } */
	public static function find() {
		self::load_wp_plugin_api();
		$out = array(
			'folders'  => array(),
			'inactive' => array(),
		);

		$content = Scanner::norm( WP_CONTENT_DIR );
		$skip    = self::skip_folders();
		foreach ( (array) glob( $content . '/*', GLOB_ONLYDIR ) as $dir ) {
			$name = basename( $dir );
			if ( in_array( $name, $skip, true ) || is_link( $dir ) ) {
				continue;
			}
			$plugins = self::plugins_in( $dir );
			if ( ! $plugins ) {
				continue;
			}
			list( $size, $files ) = self::dir_size( $dir );
			$out['folders'][]     = array(
				'name'    => $name,
				'path'    => Scanner::rel( Scanner::norm( $dir ) ),
				'plugins' => $plugins,
				'size'    => $size,
				'files'   => $files,
			);
		}

		$self = plugin_basename( NS_SITE_SCANNER_FILE );
		foreach ( get_plugins() as $file => $data ) {
			if ( $file === $self || self::is_active( $file ) ) {
				continue;
			}
			$dir               = dirname( $file );
			$out['inactive'][] = array(
				'file'    => $file,
				'name'    => (string) $data['Name'],
				'version' => (string) $data['Version'],
				'path'    => Scanner::rel( Scanner::norm( WP_PLUGIN_DIR ) . '/' . ( '.' === $dir ? $file : $dir ) ),
			);
		}
		return $out;
	}

	/** Note for a result row whose file sits in unused code, or ''. */
	public static function note_for( $rel, $unused ) {
		foreach ( $unused['folders'] as $f ) {
			if ( 0 === strpos( $rel, $f['path'] . '/' ) ) {
				return 'อยู่ในโฟลเดอร์ ' . $f['name'] . ' ซึ่งเป็นปลั๊กอินที่ปิดไว้ ไม่ได้ใช้งาน — ลบทั้งโฟลเดอร์ได้ในส่วน "โค้ดที่ไม่ได้ใช้งาน"';
			}
		}
		foreach ( $unused['inactive'] as $p ) {
			if ( $rel === $p['path'] || 0 === strpos( $rel, $p['path'] . '/' ) ) {
				return 'เป็นของปลั๊กอิน ' . $p['name'] . ' ที่ติดตั้งไว้แต่ไม่ได้เปิดใช้ — ลบได้ในส่วน "โค้ดที่ไม่ได้ใช้งาน"';
			}
		}
		return '';
	}

	/** Remove result rows for files under a path that's been deleted. */
	private static function forget_results( $rel_prefix ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Scanner::table() . " WHERE status = 'open' AND ( path = %s OR path LIKE %s )", $rel_prefix, $wpdb->esc_like( $rel_prefix . '/' ) . '%' ) ); // phpcs:ignore
	}

	private static function rrmdir( $dir ) {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$path = $f->getPathname();
			if ( $f->isLink() || $f->isFile() ) {
				if ( ! @unlink( $path ) ) { // phpcs:ignore
					return false;
				}
			} elseif ( $f->isDir() && ! @rmdir( $path ) ) { // phpcs:ignore
				return false;
			}
		}
		return @rmdir( $dir ); // phpcs:ignore
	}

	private static function zip_dir( $dir, $dest ) {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $dest, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return false;
		}
		$base = basename( $dir );
		$zip->addEmptyDir( $base );
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $f ) {
			if ( $f->isLink() ) {
				continue;
			}
			$local = $base . '/' . str_replace( '\\', '/', substr( $f->getPathname(), strlen( $dir ) + 1 ) );
			if ( $f->isDir() ) {
				$zip->addEmptyDir( $local );
			} elseif ( ! $zip->addFile( $f->getPathname(), $local ) ) {
				$zip->close();
				return false;
			}
		}
		return $zip->close() && is_file( $dest ) && filesize( $dest ) > 0;
	}

	/**
	 * Delete a disabled-plugin folder in wp-content (zip backup first unless $backup is false).
	 *
	 * @return array|\WP_Error
	 */
	public static function delete_folder( $name, $backup = true ) {
		$name = (string) $name;
		if ( ! preg_match( '/^[A-Za-z0-9._ -]+$/', $name ) || '.' === $name || '..' === $name || in_array( $name, self::skip_folders(), true ) ) {
			return new \WP_Error( 'nss_unused', 'ชื่อโฟลเดอร์ไม่ถูกต้อง' );
		}
		$dir = Scanner::norm( WP_CONTENT_DIR ) . '/' . $name;
		if ( ! is_dir( $dir ) || is_link( $dir ) || Scanner::real( $dir ) !== Scanner::norm( Scanner::real( WP_CONTENT_DIR ) ) . '/' . $name ) {
			return new \WP_Error( 'nss_unused', 'ไม่พบโฟลเดอร์นี้ (หรือเป็น symlink)' );
		}
		if ( ! self::plugins_in( $dir ) ) {
			return new \WP_Error( 'nss_unused', 'โฟลเดอร์นี้ไม่มีปลั๊กอินอยู่ข้างใน จึงไม่ลบให้' );
		}
		@set_time_limit( 300 ); // phpcs:ignore

		$saved = '';
		if ( $backup ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return new \WP_Error( 'nss_no_zip', 'เซิร์ฟเวอร์นี้ไม่มี ZipArchive จึงสำรองเป็น zip ไม่ได้' );
			}
			$dest_dir = Quarantine::dir() . '/backups';
			wp_mkdir_p( $dest_dir );
			Scanner::protect_dir( Quarantine::dir() );
			Scanner::protect_dir( $dest_dir );
			$saved = $dest_dir . '/' . gmdate( 'Ymd-His' ) . '-' . sanitize_file_name( $name ) . '-' . wp_generate_password( 6, false ) . '.zip';
			if ( ! self::zip_dir( $dir, $saved ) ) {
				@unlink( $saved ); // phpcs:ignore
				return new \WP_Error( 'nss_unused', 'สำรองเป็น zip ไม่สำเร็จ (พื้นที่หรือสิทธิ์ไม่พอ) จึงยังไม่ลบ' );
			}
		}

		if ( ! self::rrmdir( $dir ) ) {
			return new \WP_Error( 'nss_unused', 'ลบได้ไม่หมด (สิทธิ์ไฟล์) — บางไฟล์อาจยังอยู่' . ( $saved ? ' ไฟล์สำรองอยู่ที่ ' . Scanner::rel( $saved ) : '' ) );
		}
		self::forget_results( Scanner::rel( $dir ) );
		return array( 'message' => 'ลบโฟลเดอร์ ' . $name . ' แล้ว' . ( $saved ? ' — สำรองไว้ที่ ' . Scanner::rel( $saved ) : '' ) );
	}

	/**
	 * Delete an inactive plugin the WordPress way (runs its uninstall routine).
	 *
	 * @return array|\WP_Error
	 */
	public static function delete_plugin( $file ) {
		self::load_wp_plugin_api();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file    = (string) $file;
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			return new \WP_Error( 'nss_unused', 'ไม่พบปลั๊กอินนี้' );
		}
		if ( $file === plugin_basename( NS_SITE_SCANNER_FILE ) || self::is_active( $file ) ) {
			return new \WP_Error( 'nss_unused', 'ปลั๊กอินนี้เปิดใช้อยู่ จึงไม่ลบให้' );
		}
		if ( ! current_user_can( 'delete_plugins' ) ) {
			return new \WP_Error( 'nss_unused', 'บัญชีนี้ไม่มีสิทธิ์ลบปลั๊กอิน' );
		}
		$name = $plugins[ $file ]['Name'];
		$dir  = dirname( $file );
		$rel  = Scanner::rel( Scanner::norm( WP_PLUGIN_DIR ) . '/' . ( '.' === $dir ? $file : $dir ) );

		ob_start();
		$result = delete_plugins( array( $file ) );
		ob_end_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new \WP_Error( 'nss_unused', 'WordPress ลบไม่สำเร็จ (อาจต้องใช้รหัส FTP) — ให้ลบจากหน้า Plugins แทน' );
		}
		self::forget_results( $rel );
		return array( 'message' => 'ลบปลั๊กอิน ' . $name . ' แล้ว' );
	}
}
