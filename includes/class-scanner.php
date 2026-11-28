<?php
/**
 * Scan engine.
 *
 * A scan runs in short AJAX steps so it never hits PHP's time limit:
 *   1. checksums – core checksums + wordpress.org plugin checksums
 *   2. list      – walk the site and write the files worth checking to a list file
 *   3. scan      – check each file (checksum compare + heuristics), a batch per step
 *   4. done
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Scanner {

	const DB_VERSION     = '1';
	const JOB_OPTION     = 'ns_site_scanner_job';
	const LAST_OPTION    = 'ns_site_scanner_last';
	const IGNORE_OPTION  = 'ns_site_scanner_ignored';
	const MAX_READ_BYTES = 5242880; // 5 MB.

	const SEV_HIGH = 3;
	const SEV_MED  = 2;
	const SEV_LOW  = 1;

	/** Extensions treated as executable PHP. */
	const PHP_EXT = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'inc' );

	/* ------------------------------------------------------------------ */
	/* Install                                                             */
	/* ------------------------------------------------------------------ */

	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'ns_site_scanner_results';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				path text NOT NULL,
				severity tinyint(1) NOT NULL DEFAULT 1,
				issues longtext NOT NULL,
				md5 char(32) NOT NULL DEFAULT '',
				size bigint(20) unsigned NOT NULL DEFAULT 0,
				mtime bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'open',
				created datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY severity (severity),
				KEY status (status)
			) {$charset};"
		);
		update_site_option( 'ns_site_scanner_db', self::DB_VERSION );
	}

	public static function maybe_upgrade() {
		if ( get_site_option( 'ns_site_scanner_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Paths                                                               */
	/* ------------------------------------------------------------------ */

	public static function norm( $path ) {
		return rtrim( str_replace( '\\', '/', (string) $path ), '/' );
	}

	/**
	 * realpath() with a fallback: some shared hosts disable realpath() or it fails
	 * under open_basedir while is_file() still works. The fallback refuses
	 * relative paths and dot segments, so it can't be used to escape a folder.
	 *
	 * @return string|false
	 */
	public static function real( $path ) {
		$path = (string) $path;
		if ( function_exists( 'realpath' ) ) {
			$real = @realpath( $path ); // phpcs:ignore
			if ( $real ) {
				return self::norm( $real );
			}
		}
		$norm = str_replace( '\\', '/', $path );
		if ( '' === $norm || ( '/' !== $norm[0] && ! preg_match( '#^[A-Za-z]:/#', $norm ) ) || preg_match( '#(^|/)\.{1,2}(/|$)#', $norm ) ) {
			return false;
		}
		return @file_exists( $norm ) ? self::norm( preg_replace( '#/+#', '/', $norm ) ) : false; // phpcs:ignore
	}

	public static function root() {
		return self::norm( ABSPATH );
	}

	/** Display path: relative to ABSPATH when inside it, otherwise absolute. */
	public static function rel( $abs ) {
		$abs  = self::norm( $abs );
		$root = self::root() . '/';
		return 0 === strpos( $abs, $root ) ? substr( $abs, strlen( $root ) ) : $abs;
	}

	public static function abs( $rel ) {
		return ( '/' === substr( $rel, 0, 1 ) || preg_match( '#^[A-Za-z]:/#', $rel ) ) ? $rel : self::root() . '/' . $rel;
	}

	public static function uploads_dir() {
		$u = wp_upload_dir( null, false );
		return self::norm( $u['basedir'] );
	}

	/** Private working dir for job files. */
	public static function work_dir() {
		$dir = self::uploads_dir() . '/ns-site-scanner';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect_dir( $dir );
		return $dir;
	}

	public static function protect_dir( $dir ) {
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( // phpcs:ignore
				$dir . '/.htaccess',
				"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
			);
		}
	}

	/** Folders never walked (our own data, caches, VCS). */
	private static function skip_dirs() {
		$content = self::norm( WP_CONTENT_DIR );
		return array_filter(
			array(
				self::uploads_dir() . '/ns-site-scanner',
				Quarantine::dir(),
				self::norm( NS_SITE_SCANNER_DIR ),
				$content . '/cache',
				$content . '/upgrade',
				$content . '/upgrade-temp-backup',
			)
		);
	}

	private static function skip_names() {
		return array( '.git', '.svn', '.hg', 'node_modules', '.DS_Store' );
	}

	/* ------------------------------------------------------------------ */
	/* Job lifecycle                                                       */
	/* ------------------------------------------------------------------ */

	public static function job() {
		$job = get_option( self::JOB_OPTION );
		return is_array( $job ) ? $job : null;
	}

	private static function save_job( $job ) {
		update_option( self::JOB_OPTION, $job, false );
	}

	private static function job_file( $job, $name ) {
		return self::work_dir() . '/' . $name . '-' . $job['token'] . '.' . ( 'list' === $name ? 'txt' : 'json' );
	}

	private static function read_json( $job, $name ) {
		$file = self::job_file( $job, $name );
		if ( ! file_exists( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore
		return is_array( $data ) ? $data : array();
	}

	private static function write_json( $job, $name, $data ) {
		file_put_contents( self::job_file( $job, $name ), wp_json_encode( $data ) ); // phpcs:ignore
	}

	/** Remove any job files left from earlier scans. */
	private static function cleanup_files() {
		foreach ( (array) glob( self::work_dir() . '/{core,plugins,list}-*', GLOB_BRACE ) as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
	}

	public static function start() {
		global $wpdb;

		self::cleanup_files();
		$wpdb->query( 'DELETE FROM ' . self::table() . " WHERE status <> 'quarantined'" ); // phpcs:ignore

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$job = array(
			'token'        => wp_generate_password( 24, false ),
			'phase'        => 'checksums',
			'started'      => time(),
			'plugins_todo' => array_keys( get_plugins() ),
			'plugins_all'  => 0,
			'offset'       => 0,
			'total'        => 0,
			'found'        => 0,
			'notes'        => array(),
		);
		$job['plugins_all'] = count( $job['plugins_todo'] );

		$core = self::core_checksums( $job );
		self::write_json( $job, 'core', $core );
		self::write_json( $job, 'plugins', array() );
		self::save_job( $job );
		return $job;
	}

	public static function cancel() {
		self::cleanup_files();
		delete_option( self::JOB_OPTION );
	}

	/** Seconds one AJAX step may spend working. */
	private static function budget() {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 && $max < 20 ) {
			return max( 3, $max - 5 );
		}
		return 8;
	}

	/** Run one step of the current job. Returns the job (with 'phase' => 'done' when finished). */
	public static function step() {
		$job = self::job();
		if ( ! $job ) {
			return new \WP_Error( 'ns_site_scanner_no_job', 'ไม่มีการสแกนที่กำลังทำอยู่' );
		}
		$deadline = microtime( true ) + self::budget();

		if ( 'checksums' === $job['phase'] ) {
			$job = self::step_plugin_checksums( $job, $deadline );
		} elseif ( 'list' === $job['phase'] ) {
			$job = self::step_list( $job );
		} elseif ( 'scan' === $job['phase'] ) {
			$job = self::step_scan( $job, $deadline );
		}

		if ( 'done' === $job['phase'] ) {
			self::finish( $job );
		} else {
			self::save_job( $job );
		}
		return $job;
	}

	private static function finish( $job ) {
		global $wpdb;
		$counts = $wpdb->get_results( 'SELECT severity, COUNT(*) c FROM ' . self::table() . " WHERE status = 'open' GROUP BY severity", ARRAY_A ); // phpcs:ignore
		$by_sev = array( 3 => 0, 2 => 0, 1 => 0 );
		foreach ( (array) $counts as $row ) {
			$by_sev[ (int) $row['severity'] ] = (int) $row['c'];
		}
		update_option(
			self::LAST_OPTION,
			array(
				'time'     => time(),
				'duration' => time() - (int) $job['started'],
				'files'    => (int) $job['total'],
				'counts'   => $by_sev,
				'notes'    => $job['notes'],
			),
			false
		);
		self::cleanup_files();
		delete_option( self::JOB_OPTION );
	}

	/* ------------------------------------------------------------------ */
	/* Phase 1: checksums                                                  */
	/* ------------------------------------------------------------------ */

	private static function core_checksums( &$job ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$wp_version = '';
		include ABSPATH . WPINC . '/version.php'; // Real version, not a filtered one.

		$locale = get_locale();
		$sums   = get_core_checksums( $wp_version, $locale ? $locale : 'en_US' );
		if ( ! is_array( $sums ) && 'en_US' !== $locale ) {
			$sums = get_core_checksums( $wp_version, 'en_US' );
		}
		if ( ! is_array( $sums ) ) {
			$job['notes'][] = 'ดึง checksum ของ WordPress ' . $wp_version . ' จาก wordpress.org ไม่ได้ จึงตรวจไฟล์ core ด้วย pattern อย่างเดียว';
			return array();
		}
		$out = array();
		foreach ( $sums as $file => $md5 ) {
			// wp-content/ ships bundled themes/plugins that update on their own; skip them.
			if ( 0 === strpos( $file, 'wp-content/' ) ) {
				continue;
			}
			$out[ $file ] = (array) $md5;
		}
		return $out;
	}

	private static function step_plugin_checksums( $job, $deadline ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$maps    = self::read_json( $job, 'plugins' );

		while ( $job['plugins_todo'] && microtime( true ) < $deadline ) {
			$file = array_shift( $job['plugins_todo'] );
			$dir  = dirname( $file );
			if ( '.' === $dir || empty( $plugins[ $file ] ) ) {
				continue;
			}
			$data = $plugins[ $file ];
			// Plugins that update from elsewhere (GitHub, premium) aren't on wordpress.org; don't trust a same-named slug there.
			if ( ! empty( $data['UpdateURI'] ) && ! preg_match( '#^(https?://)?(w|wordpress)\.org/#i', $data['UpdateURI'] ) ) {
				continue;
			}
			$version = trim( ( isset( $data['Version'] ) ? (string) $data['Version'] : '' ) );
			if ( '' === $version ) {
				continue;
			}
			$res = wp_remote_get(
				'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $dir ) . '/' . rawurlencode( $version ) . '.json',
				array( 'timeout' => 10 )
			);
			if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
				continue;
			}
			$json = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( empty( $json['files'] ) || ! is_array( $json['files'] ) ) {
				continue;
			}
			$files = array();
			foreach ( $json['files'] as $path => $hashes ) {
				if ( isset( $hashes['md5'] ) ) {
					$files[ $path ] = (array) $hashes['md5'];
				}
			}
			$maps[ $dir ] = array(
				'name'    => (string) $data['Name'],
				'version' => $version,
				'files'   => $files,
			);
		}

		self::write_json( $job, 'plugins', $maps );
		if ( ! $job['plugins_todo'] ) {
			$job['phase'] = 'list';
		}
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* Phase 2: build the file list                                        */
	/* ------------------------------------------------------------------ */

	private static function step_list( $job ) {
		$core    = self::read_json( $job, 'core' );
		$plugins = self::verify_plugin_maps( $job, self::read_json( $job, 'plugins' ) );
		self::write_json( $job, 'plugins', $plugins );

		$roots   = array( self::root() );
		$content = self::norm( WP_CONTENT_DIR );
		if ( 0 !== strpos( $content . '/', self::root() . '/' ) ) {
			$roots[] = $content; // wp-content lives outside ABSPATH (e.g. Bedrock).
		}

		$plugin_root = self::norm( WP_PLUGIN_DIR ) . '/';
		$skip_dirs   = self::skip_dirs();
		$skip_names  = self::skip_names();

		$fh    = fopen( self::job_file( $job, 'list' ), 'w' ); // phpcs:ignore
		$total = 0;

		foreach ( $roots as $root ) {
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$dir_it = new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );
			$filter = new \RecursiveCallbackFilterIterator(
				$dir_it,
				function ( $current ) use ( $skip_dirs, $skip_names ) {
					$name = $current->getFilename();
					if ( in_array( $name, $skip_names, true ) ) {
						return false;
					}
					if ( $current->isDir() ) {
						return ! in_array( Scanner::norm( $current->getPathname() ), $skip_dirs, true );
					}
					return true;
				}
			);
			$it = new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );

			foreach ( $it as $info ) {
				if ( ! $info->isFile() || $info->isLink() ) {
					continue;
				}
				$abs = self::norm( $info->getPathname() );
				if ( ! self::wanted( $abs, $core, $plugins, $plugin_root ) ) {
					continue;
				}
				fwrite( $fh, $abs . "\n" ); // phpcs:ignore
				++$total;
			}
		}
		fclose( $fh ); // phpcs:ignore

		$job['total']  = $total;
		$job['offset'] = 0;
		$job['phase']  = 'scan';
		return $job;
	}

	/** Should this file be checked at all? */
	private static function wanted( $abs, $core, $plugins, $plugin_root ) {
		$name = strtolower( basename( $abs ) );
		$ext  = strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) );
		if ( in_array( $ext, self::PHP_EXT, true ) || '.htaccess' === $name || '.user.ini' === $name || 'php.ini' === $name || 'ico' === $ext ) {
			return true;
		}
		$rel = self::rel( $abs );
		if ( isset( $core[ $rel ] ) ) {
			return true; // Core JS/CSS too: tampering shows up as a checksum mismatch.
		}
		if ( 0 === strpos( $abs, $plugin_root ) ) {
			list( $dir, $file ) = array_pad( explode( '/', substr( $abs, strlen( $plugin_root ) ), 2 ), 2, '' );
			return isset( $plugins[ $dir ]['files'][ $file ] );
		}
		return false;
	}

	/**
	 * Drop checksum maps that clearly belong to a different plugin with the same slug
	 * (custom plugins named like a wordpress.org one), which would flag every file.
	 */
	private static function verify_plugin_maps( &$job, $maps ) {
		$plugin_root = self::norm( WP_PLUGIN_DIR ) . '/';
		foreach ( $maps as $dir => $map ) {
			$checked = 0;
			$bad     = 0;
			foreach ( $map['files'] as $file => $md5s ) {
				$abs = $plugin_root . $dir . '/' . $file;
				if ( ! is_file( $abs ) || 'php' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
					continue;
				}
				++$checked;
				if ( ! in_array( md5_file( $abs ), $md5s, true ) ) {
					++$bad;
				}
				if ( $checked >= 25 ) {
					break;
				}
			}
			if ( $checked >= 4 && $bad / $checked > 0.5 ) {
				unset( $maps[ $dir ] );
				$job['notes'][] = 'ปลั๊กอิน "' . $map['name'] . '" ไฟล์ส่วนใหญ่ไม่ตรงกับเวอร์ชัน ' . $map['version'] . ' บน wordpress.org (อาจเป็นปลั๊กอินชื่อซ้ำ หรือถูกแก้ทั้งชุด) จึงตรวจด้วย pattern อย่างเดียว ควรตรวจปลั๊กอินนี้ด้วยตัวเอง';
			}
		}
		return $maps;
	}

	/* ------------------------------------------------------------------ */
	/* Phase 3: scan                                                       */
	/* ------------------------------------------------------------------ */

	private static function step_scan( $job, $deadline ) {
		$list = self::job_file( $job, 'list' );
		if ( ! file_exists( $list ) || 0 === (int) $job['total'] ) {
			$job['phase'] = 'done';
			return $job;
		}
		$ctx = array(
			'core'        => self::read_json( $job, 'core' ),
			'plugins'     => self::read_json( $job, 'plugins' ),
			'plugin_root' => self::norm( WP_PLUGIN_DIR ) . '/',
			'uploads'     => self::uploads_dir() . '/',
			'ignored'     => (array) get_option( self::IGNORE_OPTION, array() ),
			'quarantined' => self::quarantined_paths(),
		);

		$file = new \SplFileObject( $list );
		$file->seek( (int) $job['offset'] );
		while ( ! $file->eof() && microtime( true ) < $deadline ) {
			$abs = rtrim( (string) $file->current(), "\r\n" );
			$file->next();
			++$job['offset'];
			if ( '' === $abs ) {
				continue;
			}
			if ( self::check_file( $abs, $ctx ) ) {
				++$job['found'];
			}
		}
		if ( $file->eof() || $job['offset'] >= $job['total'] ) {
			$job['offset'] = $job['total'];
			$job['phase']  = 'done';
		}
		return $job;
	}

	private static function quarantined_paths() {
		global $wpdb;
		return array_flip( (array) $wpdb->get_col( 'SELECT path FROM ' . self::table() . " WHERE status = 'quarantined'" ) ); // phpcs:ignore
	}

	/** Check one file and store a result row if anything looks wrong. */
	private static function check_file( $abs, $ctx ) {
		if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
			return false;
		}
		$rel    = self::rel( $abs );
		$name   = strtolower( basename( $abs ) );
		$ext    = strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) );
		$is_php = in_array( $ext, self::PHP_EXT, true );
		$issues = array();
		$md5    = null;

		if ( isset( $ctx['quarantined'][ $rel ] ) ) {
			return false;
		}

		// 1. Compare with the original from wordpress.org when we have one.
		$expected = null;
		$kind     = '';
		if ( isset( $ctx['core'][ $rel ] ) ) {
			$expected = $ctx['core'][ $rel ];
			$kind     = 'core';
		} elseif ( 0 === strpos( $abs, $ctx['plugin_root'] ) ) {
			list( $pdir, $pfile ) = array_pad( explode( '/', substr( $abs, strlen( $ctx['plugin_root'] ) ), 2 ), 2, '' );
			if ( isset( $ctx['plugins'][ $pdir ] ) ) {
				if ( isset( $ctx['plugins'][ $pdir ]['files'][ $pfile ] ) ) {
					$expected = $ctx['plugins'][ $pdir ]['files'][ $pfile ];
					$kind     = 'plugin';
				} elseif ( $is_php && ! self::is_inert_php( (string) @file_get_contents( $abs, false, null, 0, 4097 ) ) ) { // phpcs:ignore
					$issues[] = self::issue( 'extra_plugin_file', self::SEV_MED, 'ไฟล์ PHP ที่ไม่มีในปลั๊กอิน ' . $ctx['plugins'][ $pdir ]['name'] . ' ' . $ctx['plugins'][ $pdir ]['version'] . ' ต้นฉบับ' );
				}
			}
		}

		if ( null !== $expected ) {
			$md5 = md5_file( $abs );
			if ( in_array( $md5, $expected, true ) ) {
				return false; // Identical to the original: clean.
			}
			$issues[] = 'core' === $kind
				? self::issue( 'modified_core', self::SEV_HIGH, 'ไฟล์ WordPress core ถูกแก้ไข (ไม่ตรงกับต้นฉบับ)' )
				: self::issue( 'modified_plugin', self::SEV_HIGH, 'ไฟล์ปลั๊กอินถูกแก้ไข (ไม่ตรงกับต้นฉบับบน wordpress.org)' );
		} elseif ( $is_php || 'ico' === $ext ) {
			// 2. Files where they shouldn't be.
			if ( preg_match( '#^(wp-admin|wp-includes)/#', $rel ) && $ctx['core'] ) {
				$issues[] = self::issue( 'unknown_core_file', self::SEV_MED, 'ไฟล์ที่ไม่ใช่ของ WordPress อยู่ในโฟลเดอร์ core' );
			} elseif ( $is_php && false === strpos( $rel, '/' ) && $ctx['core'] && ! in_array( $name, array( 'wp-config.php', 'index.php' ), true ) && ! self::is_wordfence_bootstrap( $abs ) ) {
				$issues[] = self::issue( 'unknown_root_file', self::SEV_LOW, 'ไฟล์ PHP ที่ไม่ใช่ของ WordPress อยู่ที่ root ของเว็บ' );
			}
			if ( $is_php && 0 === strpos( $abs, $ctx['uploads'] ) ) {
				$kind = self::known_upload_php( $abs );
				if ( ! $kind ) {
					$issues[] = self::issue( 'php_in_uploads', self::SEV_HIGH, 'ไฟล์ PHP ในโฟลเดอร์ uploads (ปกติไม่ควรมี)' );
				}
			}
			if ( $is_php && '.' === substr( $name, 0, 1 ) && ! ( in_array( $name, array( '.phpstorm.meta.php', '.php-cs-fixer.php', '.php-cs-fixer.dist.php', '.php_cs', '.php_cs.dist' ), true ) && false === strpos( $abs, $ctx['uploads'] ) ) ) {
				$issues[] = self::issue( 'hidden_php', self::SEV_MED, 'ไฟล์ PHP ที่ซ่อนไว้ (ชื่อขึ้นต้นด้วยจุด)' );
			}
		}

		// 3. Content heuristics.
		if ( $is_php || '.htaccess' === $name || '.user.ini' === $name || 'php.ini' === $name || 'ico' === $ext ) {
			$size = filesize( $abs );
			if ( $size > self::MAX_READ_BYTES ) {
				if ( $is_php ) {
					$issues[] = self::issue( 'too_big', self::SEV_LOW, 'ไฟล์ PHP ใหญ่เกิน 5 MB ไม่ได้ตรวจเนื้อหา' );
				}
			} else {
				$content = (string) file_get_contents( $abs ); // phpcs:ignore
				if ( 'ico' === $ext ) {
					$issues = array_merge( $issues, self::check_ico( $content ) );
				} elseif ( $is_php ) {
					// Data files that start with exit()/die() never run the rest (e.g. Wordfence wflogs).
					if ( ! self::is_data_file( $content ) ) {
						$issues = array_merge( $issues, self::check_php( $content ) );
					}
				} else {
					$issues = array_merge( $issues, self::check_config( $content, $name, 0 === strpos( $abs, $ctx['uploads'] ) ) );
				}
			}
		}

		if ( ! $issues ) {
			return false;
		}

		$md5 = $md5 ? $md5 : md5_file( $abs );
		if ( isset( $ctx['ignored'][ $rel ] ) && $ctx['ignored'][ $rel ] === $md5 ) {
			return false;
		}

		global $wpdb;
		$wpdb->insert( // phpcs:ignore
			self::table(),
			array(
				'path'     => $rel,
				'severity' => max( wp_list_pluck( $issues, 'sev' ) ),
				'issues'   => wp_json_encode( $issues ),
				'md5'      => $md5,
				'size'     => (int) filesize( $abs ),
				'mtime'    => (int) filemtime( $abs ),
				'status'   => 'open',
				'created'  => current_time( 'mysql' ),
			)
		);
		return true;
	}

	private static function issue( $code, $sev, $label, $line = 0, $snippet = '' ) {
		return array(
			'code'    => $code,
			'sev'     => $sev,
			'label'   => $label,
			'line'    => $line,
			'snippet' => $snippet,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Heuristics                                                          */
	/* ------------------------------------------------------------------ */

	/** [code, regex, severity, Thai label] */
	public static function php_signatures() {
		$in = '\$_(?:POST|GET|REQUEST|COOKIE|SERVER)\b';
		return array(
			array( 'eval_decode', '/\b(?:eval|assert)\s*\(\s*@?\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|rawurldecode|urldecode|convert_uudecode)\s*\(/i', self::SEV_HIGH, 'eval() รันโค้ดที่ถูกถอดรหัส — รูปแบบมัลแวร์ที่พบบ่อยที่สุด' ),
			array( 'eval_input', '/\b(?:eval|assert|create_function)\s*\(\s*(?:@|stripslashes\s*\(|base64_decode\s*\(|trim\s*\(|urldecode\s*\()*\s*' . $in . '/i', self::SEV_HIGH, 'รันโค้ดที่ผู้เข้าชมส่งมาโดยตรง (backdoor)' ),
			array( 'remote_exec', '/\b(?:eval|assert)\s*\([^;]{0,60}?(?:file_get_contents|curl_exec|wp_remote_retrieve_body|fgets)\s*\(/i', self::SEV_HIGH, 'ดึงโค้ดจากภายนอกมารัน' ),
			array( 'exec_input', '/\b(?:system|exec|shell_exec|passthru|popen|proc_open|pcntl_exec)\s*\([^;]{0,60}?' . $in . '/i', self::SEV_HIGH, 'สั่งคำสั่ง shell ด้วยค่าจากผู้เข้าชม' ),
			array( 'input_call', '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[[^\]]{1,40}\]\s*\(/i', self::SEV_HIGH, 'เรียกฟังก์ชันจากชื่อที่ผู้เข้าชมส่งมา' ),
			array( 'backtick_input', '/^(?![ \t]*(?:\*|\/\/|#|\/\*))(?:(?!\/\/)[^\n`])*`[^`\n]{0,40}\$_(?:POST|GET|REQUEST|COOKIE)\b[^`\n]{0,80}`/m', self::SEV_HIGH, 'รันคำสั่ง shell ผ่าน backtick ด้วยค่าจากผู้เข้าชม' ),
			array( 'webshell', '/\b(?:FilesMan|b374k|c99shell|r57shell|IndoXploit|WSO\s?[0-9.]+|Alfa\s?(?:Shell|Team)|Mini\s?Shell|0x1999|Sh3ll)\b/i', self::SEV_HIGH, 'พบชื่อ web shell ที่รู้จัก' ),
			array( 'include_nonphp', '/\b(?:include|require)(?:_once)?\b\s*\(?\s*[^;\n]{0,120}?\.(?:ico|png|jpe?g|gif|bmp|webp|zip)[\'"]\s*\)?\s*;/i', self::SEV_HIGH, 'include ไฟล์รูป/ไอคอนเป็น PHP (ซ่อนโค้ดไว้ในไฟล์รูป)' ),
			array( 'include_txt', '/\b(?:include|require)(?:_once)?\b\s*\(?\s*[^;\n]{0,120}?\.txt[\'"]\s*\)?\s*;/i', self::SEV_LOW, 'include ไฟล์ .txt เป็น PHP (ปกติไม่ค่อยทำ ควรเปิดดู)' ),
			array( 'preg_e', '/preg_replace\s*\(\s*([\'"])([^\w\s\\\\]).{0,200}?\2[imsxuADSUXJ]*e[imsxuADSUXJ]*\1/', self::SEV_MED, 'preg_replace แบบ /e (รันโค้ดได้)' ),
			array( 'decode_chain', '/\b(?:gzinflate|gzuncompress|gzdecode|str_rot13|base64_decode)\s*\(\s*(?:base64_decode|str_rot13|strrev|gzinflate|gzuncompress)\s*\(/i', self::SEV_MED, 'ถอดรหัสซ้อนกันหลายชั้น (โค้ดถูกซ่อน)' ),
			array( 'long_base64', '/[\'"][A-Za-z0-9+\/]{800,}+={0,2}[\'"]/', self::SEV_MED, 'ข้อความ base64 ยาวผิดปกติ (อาจซ่อนโค้ด)' ),
			array( 'hex_escapes', '/(?:\\\\x[0-9a-fA-F]{2}){80,}+/', self::SEV_MED, 'ข้อความเข้ารหัสแบบ \\x ยาวผิดปกติ' ),
			array( 'chr_chain', '/(?:chr\s*\(\s*\d+\s*\)\s*\.\s*){12,}+/i', self::SEV_MED, 'ประกอบข้อความด้วย chr() ต่อกันยาว' ),
			array( 'globals_call', '/\$GLOBALS\s*\[\s*[\'"][^\'"]{1,40}[\'"]\s*\]\s*\[\s*\d+\s*\]\s*\(/', self::SEV_MED, 'เรียกฟังก์ชันผ่าน $GLOBALS แบบซ่อนชื่อ' ),
			array( 'var_func_decode', '/\$[a-z_]\w*\s*=\s*[\'"](?:base64_decode|gzinflate|str_rot13|assert|eval|create_function)[\'"]\s*;/i', self::SEV_MED, 'เก็บชื่อฟังก์ชันอันตรายในตัวแปรเพื่อเรียกแบบซ่อน' ),
			array( 'write_input', '/\b(?:file_put_contents|fwrite|fputs)\s*\([^;]{0,100}?\$_(?:POST|GET|REQUEST|COOKIE)\b/i', self::SEV_MED, 'เขียนไฟล์ด้วยค่าจากผู้เข้าชม' ),
			array( 'fromcharcode', '/String\.fromCharCode\s*\(\s*(?:\d+\s*,\s*){40,}+/i', self::SEV_MED, 'สคริปต์ JS ถูกเข้ารหัสด้วย fromCharCode' ),
			array( 'bad_script', '/<script[^>]+src\s*=\s*[\'"]?https?:\/\/[^\'"\s>]*\.(?:xyz|top|tk|ml|ga|cf|gq|icu|buzz|cyou|rest|monster)\//i', self::SEV_MED, 'ฝังสคริปต์จากโดเมนที่มักใช้ปล่อยมัลแวร์' ),
			array( 'hide_errors', '/error_reporting\s*\(\s*0\s*\)\s*;[^\n]{0,80}?(?:set_time_limit\s*\(\s*0|ignore_user_abort\s*\(\s*(?:1|true))/i', self::SEV_LOW, 'ปิด error + ไม่จำกัดเวลา (พบบ่อยในสคริปต์อันตราย)' ),
		);
	}

	public static function check_php( $content ) {
		$issues = array();
		foreach ( self::php_signatures() as $sig ) {
			if ( preg_match( $sig[1], $content, $m, PREG_OFFSET_CAPTURE ) ) {
				$off      = $m[0][1];
				$issues[] = self::issue( $sig[0], $sig[2], $sig[3], self::line_at( $content, $off ), self::snippet( $content, $off ) );
			}
		}
		// Decoding layers alone are common (plugins obscure stored data); suspicious when code is also run.
		foreach ( $issues as $k => $i ) {
			if ( 'decode_chain' === $i['code'] && ! preg_match( '/\b(?:eval|assert|create_function)\s*\(|\$[a-z_]\w*\s*\(\s*\$/i', $content ) ) {
				$issues[ $k ]['sev']   = self::SEV_LOW;
				$issues[ $k ]['label'] = 'ถอดรหัสซ้อนกันหลายชั้น แต่ไม่พบการรันโค้ดในไฟล์ (มักเป็นการเข้ารหัสข้อมูลของปลั๊กอิน)';
			}
		}

		// Whole payload squeezed into one huge line.
		if ( preg_match( '/^[^\n]{20000,}+/m', $content, $m, PREG_OFFSET_CAPTURE ) && substr_count( $m[0][0], ' ' ) < strlen( $m[0][0] ) / 50
			&& ( substr_count( $m[0][0], '"' ) + substr_count( $m[0][0], "'" ) ) < strlen( $m[0][0] ) / 50 ) {
			$off      = $m[0][1];
			$issues[] = self::issue( 'long_line', self::SEV_LOW, 'บรรทัดยาวผิดปกติแทบไม่มีช่องว่าง (โค้ดอาจถูกบีบ/ซ่อน)', self::line_at( $content, $off ), self::snippet( $content, $off ) );
		}
		return $issues;
	}

	public static function check_config( $content, $name, $in_uploads ) {
		$issues = array();
		if ( preg_match_all( '/\b(?:auto_prepend_file|auto_append_file)\b\s*=?\s*([\'"]?)([^\'"\r\n;]*)\1/i', $content, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $all as $m ) {
				$target = trim( $m[2][0] );
				if ( '' === $target || 'none' === strtolower( $target ) || self::trusted_prepend( $target ) ) {
					continue;
				}
				$off    = $m[0][1];
				$active = self::prepend_active( $target ) ? ' — PHP กำลังใช้ค่านี้อยู่' : '';
				if ( ! @is_file( $target ) ) { // phpcs:ignore
					$hint = 'wordfence-waf.php' === strtolower( basename( $target ) )
						? ' น่าจะเป็นค่าค้างของ Wordfence จากตอนย้ายเว็บ ให้เข้า Wordfence → Firewall แล้วตั้งค่า Extended Protection ใหม่ หรือแก้ path ในไฟล์นี้ให้ตรงกับที่อยู่ปัจจุบัน'
						: ' ถ้า PHP อ่านไฟล์นี้อยู่ ทุกหน้าจะ error';
					$issue = self::issue( 'prepend_missing', self::SEV_MED, 'auto_prepend/append ชี้ไปไฟล์ที่ไม่มีอยู่ หรือเปิดไม่ได้ (' . $target . ')' . $active . '.' . $hint, self::line_at( $content, $off ), self::snippet( $content, $off ) );
					if ( 'wordfence-waf.php' === strtolower( basename( $target ) ) ) {
						$issue['fix'] = 'wordfence_path';
					}
					$issues[] = $issue;
				} elseif ( $notes = self::wordfence_notes( $target ) ) { // phpcs:ignore
					$issue = self::issue( 'wordfence_prepend', self::SEV_LOW, 'Firewall ของ Wordfence (ของจริง): ' . $target . $active . ' — ' . implode( ' / ', $notes ), self::line_at( $content, $off ), self::snippet( $content, $off ) );
					$real  = self::real( $target );
					if ( $real && ! self::inside_site( $real ) ) {
						$issue['fix'] = 'wordfence_path';
					}
					$issues[] = $issue;
				} else {
					$why      = self::untrusted_reason( $target );
					$issues[] = self::issue( 'auto_prepend', self::SEV_HIGH, 'สั่งให้ PHP โหลดไฟล์แทรกเข้าทุกหน้า: ' . $target . $active . ( $why ? ' (' . $why . ')' : '' ), self::line_at( $content, $off ), self::snippet( $content, $off ) );
				}
				break;
			}
		}
		$sigs   = array(
			array( 'image_as_php', '/(?:AddHandler|AddType|SetHandler)\s+[^\n]*(?:php|x-httpd)[^\n]*\.(?:jpe?g|png|gif|ico|txt|html?|bmp)\b/i', self::SEV_HIGH, 'ตั้งให้ไฟล์รูป/ข้อความรันเป็น PHP' ),
			array( 'seo_redirect', '/RewriteCond\s+%\{HTTP_(?:USER_AGENT|REFERER)\}[^\n]*(?:google|bing|yahoo|yandex|baidu)/i', self::SEV_MED, 'redirect ตาม bot ของ search engine หรือ referer (SEO spam)' ),
		);
		if ( $in_uploads ) {
			$sigs[] = array( 'php_handler_uploads', '/(?:AddHandler|AddType|SetHandler)\s+[^\n]*(?:php|x-httpd)/i', self::SEV_HIGH, 'เปิดให้รัน PHP ในโฟลเดอร์ uploads' );
		}
		foreach ( $sigs as $sig ) {
			if ( preg_match( $sig[1], $content, $m, PREG_OFFSET_CAPTURE ) ) {
				$off      = $m[0][1];
				$issues[] = self::issue( $sig[0], $sig[2], $sig[3], self::line_at( $content, $off ), self::snippet( $content, $off ) );
			}
		}
		return $issues;
	}

	public static function check_ico( $content ) {
		if ( '' === $content ) {
			return array();
		}
		if ( preg_match( '/<\?php|\beval\s*\(|base64_decode\s*\(|\$_(?:POST|GET|REQUEST|COOKIE)/i', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			return array( self::issue( 'ico_code', self::SEV_HIGH, 'ไฟล์ .ico มีโค้ด PHP ซ่อนอยู่', self::line_at( $content, $m[0][1] ), self::snippet( $content, $m[0][1] ) ) );
		}
		// Real icons start with 00 00 01 00; many sites use PNG renamed to .ico, which is fine.
		$magic = substr( $content, 0, 4 );
		if ( "\x00\x00\x01\x00" !== $magic && "\x89PNG" !== $magic && 'GIF8' !== $magic && "\xFF\xD8\xFF" !== substr( $content, 0, 3 ) && 'BM' !== substr( $content, 0, 2 ) ) {
			return array( self::issue( 'ico_fake', self::SEV_MED, 'ไฟล์ .ico ไม่ใช่ไฟล์รูปจริง' ) );
		}
		return array();
	}

	/**
	 * PHP files plugins legitimately keep in uploads. Their content is still run
	 * through the code heuristics; this only drops the "PHP in uploads" flag.
	 *
	 * @return string '' when unknown, otherwise 'inert' | 'twig' | 'data'
	 */
	public static function known_upload_php( $abs ) {
		$size = (int) @filesize( $abs ); // phpcs:ignore
		if ( 0 === $size ) {
			return 'inert';
		}
		if ( $size > 2 * 1024 * 1024 ) {
			return '';
		}
		$content = (string) @file_get_contents( $abs ); // phpcs:ignore
		if ( $size <= 4096 && self::is_inert_php( $content ) ) {
			return 'inert';
		}
		if ( self::is_data_file( $content ) ) {
			return 'data';
		}
		// Twig compiled template cache (WPML, Timber, ...).
		if ( preg_match( '/^\s*class\s+__TwigTemplate_[0-9a-f]{32,64}\s+extends\s+[\\\\A-Za-z_]*Template\b/m', $content ) ) {
			return 'twig';
		}
		return '';
	}

	/** Only comments / whitespace (e.g. "<?php // Silence is golden"): nothing runs. */
	public static function is_inert_php( $content ) {
		if ( function_exists( 'token_get_all' ) ) {
			foreach ( token_get_all( $content ) as $t ) {
				if ( is_array( $t ) ) {
					if ( in_array( $t[0], array( T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ), true ) ) {
						continue;
					}
					if ( T_INLINE_HTML === $t[0] && false === strpos( $t[1], '<' ) ) {
						continue; // Plain text, no markup or script.
					}
					return false;
				}
				if ( '' !== trim( $t ) ) {
					return false;
				}
			}
			return true;
		}
		$c = preg_replace( '#/\*.*?\*/|//[^\n]*|\#[^\n]*#s', '', $content );
		$c = preg_replace( '#<\?(?:php)?|\?>#i', '', (string) $c );
		return '' === trim( (string) $c );
	}

	/**
	 * PHP file whose first statement is exit()/die(): nothing after it can run
	 * (plugins store data this way, e.g. Wordfence wflogs/*.php).
	 */
	public static function is_data_file( $content ) {
		return (bool) preg_match( '/\A(?:\xEF\xBB\xBF)?<\?php\s+(?:exit|die)\s*(?:\(\s*(?:\'[^\'\n]{0,200}\'|"[^"\n]{0,200}"|\d+)?\s*\))?\s*;/i', $content );
	}

	/**
	 * Parse a wordfence-waf.php written by Wordfence.
	 *
	 * @return array|null null if it isn't exactly Wordfence's template; otherwise
	 *                    array( 'chain' => '' ) or the path of the earlier auto_prepend_file
	 *                    Wordfence chained in when it was installed.
	 */
	public static function wordfence_bootstrap( $abs ) {
		if ( 'wordfence-waf.php' !== strtolower( basename( $abs ) ) || ! @is_file( $abs ) || @filesize( $abs ) > 4096 ) { // phpcs:ignore
			return null;
		}
		$code = preg_replace( '#^\s*//[^\n]*$#m', '', (string) @file_get_contents( $abs ) ); // phpcs:ignore
		$code = preg_replace( '/\s+/', '', $code );
		$path = '\'(?:[^\'\\\\]|\\\\.)*\'';
		$ok   = preg_match(
			'#\A<\?php(?:if\(file_exists\((' . $path . ')\)\){include_once\1;})?if\(file_exists\(__DIR__\.' . $path . '\)\){define\("WFWAF_LOG_PATH",__DIR__\.' . $path . '\);include_once__DIR__\.\'[^\'\\\\]*wordfence/waf/bootstrap\.php\';}\z#',
			$code,
			$m
		);
		if ( ! $ok ) {
			return null;
		}
		return array( 'chain' => empty( $m[1] ) ? '' : stripslashes( substr( $m[1], 1, -1 ) ) );
	}

	/** Exactly the wordfence-waf.php that Wordfence writes, with or without a chained earlier prepend. */
	public static function is_wordfence_bootstrap( $abs ) {
		return null !== self::wordfence_bootstrap( $abs );
	}

	/** Why a prepend target that exists isn't trusted — shown so a false positive can be diagnosed. */
	private static function untrusted_reason( $target ) {
		$real = self::real( $target );
		if ( ! $real ) {
			return 'is_file() เจอไฟล์ แต่ realpath() หาไม่เจอ';
		}
		if ( 'wordfence-waf.php' !== strtolower( basename( $real ) ) ) {
			return $real !== self::norm( $target ) ? 'ชี้ไปที่ ' . $real : '';
		}
		$size = (int) @filesize( $real ); // phpcs:ignore
		$code = $size > 0 && $size <= 4096 ? (string) @file_get_contents( $real ) : ''; // phpcs:ignore
		$code = trim( preg_replace( '/\s+/', ' ', preg_replace( '#^\s*//[^\n]*$#m', '', $code ) ) );
		$out  = 'ชื่อเหมือนไฟล์ของ Wordfence แต่เนื้อหาไม่ตรง template — ' . $size . ' bytes';
		if ( $real !== self::norm( $target ) ) {
			$out .= ', ไฟล์จริงอยู่ที่ ' . $real;
		}
		if ( '' !== $code ) {
			$code = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $code, 'UTF-8', 'UTF-8' ) : $code;
			$out .= ', เนื้อหา: ' . ( strlen( $code ) > 300 ? substr( $code, 0, 300 ) . '…' : $code );
		}
		return $out;
	}

	public static function inside_site( $real ) {
		$real = self::norm( $real ) . '/';
		return 0 === strpos( $real, self::root() . '/' ) || 0 === strpos( $real, self::norm( WP_CONTENT_DIR ) . '/' );
	}

	/** Genuine Wordfence firewall that's chained to another file or belongs to another site: low, with why. */
	private static function wordfence_notes( $target ) {
		$real = self::real( $target );
		$wf   = $real ? self::wordfence_bootstrap( $real ) : null;
		if ( ! $wf ) {
			return null;
		}
		$notes = array();
		if ( ! self::inside_site( $real ) ) {
			$notes[] = 'ไฟล์ firewall นี้อยู่นอกเว็บนี้ (น่าจะเป็นของ WordPress อีกเว็บบน server เดียวกัน) ทำให้เว็บนี้ใช้กฎและ log ของเว็บนั้น — กด "แก้ให้อัตโนมัติ" เพื่อชี้กลับมาที่ไฟล์ของเว็บนี้';
		}
		if ( $notes && '' !== $wf['chain'] ) {
			$notes[] = 'Wordfence include ไฟล์ ' . $wf['chain'] . ' ที่ถูกตั้งเป็น auto_prepend_file อยู่ก่อนติดตั้ง Wordfence (ถ้าอยู่ใน /var/www หรือ /usr มักเป็นของ host — ตรวจจากปลั๊กอินนี้ไม่ได้ ถ้าไม่แน่ใจให้ถาม host)';
		}
		return $notes;
	}

	/** Is PHP currently prepending/appending this file for this request? */
	private static function prepend_active( $target ) {
		foreach ( array( 'auto_prepend_file', 'auto_append_file' ) as $key ) {
			$cur = (string) ini_get( $key );
			if ( '' !== $cur && ( $cur === $target || ( self::real( $cur ) && self::real( $cur ) === self::real( $target ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** auto_prepend_file targets written by known firewalls. */
	private static function trusted_prepend( $target ) {
		$real = self::real( $target );
		if ( ! $real ) {
			return false;
		}
		$plugins = self::norm( WP_PLUGIN_DIR );
		$wf = self::wordfence_bootstrap( $real );
		if ( $wf ) {
			// A chained earlier prepend is something Wordfence itself recorded at install time.
			return self::inside_site( $real );
		}
		// Plugin files are checked against wordpress.org checksums separately.
		return in_array(
			$real,
			array(
				$plugins . '/wordfence/waf/bootstrap.php',
				$plugins . '/ninjafirewall/lib/firewall.php',
			),
			true
		);
	}

	/** 1-based line number of a byte offset. */
	private static function line_at( $content, $offset ) {
		return $offset > 0 ? substr_count( substr( $content, 0, $offset ), "\n" ) + 1 : 1;
	}

	/** One-line excerpt around a match. */
	private static function snippet( $content, $offset ) {
		$start = max( 0, $offset - 40 );
		$s     = substr( $content, $start, 180 );
		$s     = preg_replace( '/\s+/', ' ', $s );
		$s     = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $s, 'UTF-8', 'UTF-8' ) : $s;
		$s     = preg_replace( '/[^\P{C}\t ]/u', '?', (string) $s );
		return ( $start > 0 ? '…' : '' ) . trim( (string) $s ) . '…';
	}

	/* ------------------------------------------------------------------ */
	/* Results helpers                                                     */
	/* ------------------------------------------------------------------ */

	public static function get_row( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
	}

	public static function ignore( $id ) {
		global $wpdb;
		$row = self::get_row( $id );
		if ( ! $row ) {
			return new \WP_Error( 'ns_site_scanner_not_found', 'ไม่พบรายการนี้' );
		}
		$ignored                 = (array) get_option( self::IGNORE_OPTION, array() );
		$ignored[ $row['path'] ] = $row['md5'];
		update_option( self::IGNORE_OPTION, $ignored, false );
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore
		return true;
	}

	public static function clear_ignored() {
		delete_option( self::IGNORE_OPTION );
	}

	/** Lines around the first flagged line, for the code viewer. */
	public static function view( $id ) {
		$row = self::get_row( $id );
		if ( ! $row ) {
			return new \WP_Error( 'ns_site_scanner_not_found', 'ไม่พบรายการนี้' );
		}
		$abs = 'quarantined' === $row['status'] ? Quarantine::stored_path( $row['path'] ) : self::abs( $row['path'] );
		if ( ! $abs || ! is_file( $abs ) ) {
			return new \WP_Error( 'ns_site_scanner_missing', 'ไม่พบไฟล์นี้แล้ว' );
		}
		if ( filesize( $abs ) > self::MAX_READ_BYTES ) {
			return new \WP_Error( 'ns_site_scanner_big', 'ไฟล์ใหญ่เกินกว่าจะแสดง' );
		}
		$issues = json_decode( $row['issues'], true );
		$marks  = array_values( array_filter( array_map( 'intval', wp_list_pluck( (array) $issues, 'line' ) ) ) );
		$lines  = preg_split( '/\r\n|\n|\r/', (string) file_get_contents( $abs ) ); // phpcs:ignore
		$focus  = $marks ? min( $marks ) : 1;
		$from   = max( 1, $focus - 12 );
		$to     = min( count( $lines ), $focus + 25 );
		$out    = array();
		for ( $i = $from; $i <= $to; $i++ ) {
			$text = (string) $lines[ $i - 1 ];
			if ( strlen( $text ) > 400 ) {
				$text = substr( $text, 0, 400 ) . ' … (ตัดเหลือ 400 ตัวอักษร จาก ' . number_format( strlen( $lines[ $i - 1 ] ) ) . ')';
			}
			$text  = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : $text;
			$out[] = array( $i, $text );
		}
		return array(
			'path'  => $row['path'],
			'lines' => $out,
			'marks' => $marks,
			'total' => count( $lines ),
		);
	}
}
