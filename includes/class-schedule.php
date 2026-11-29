<?php
/**
 * Scheduled scans (WP-Cron) and e-mail alerts.
 *
 * A scheduled scan runs the same steps as the admin page, in the background.
 * If it can't finish inside one cron request it queues a follow-up event and
 * carries on there. When it finishes, findings that weren't there last time
 * are e-mailed (short summary + link to the scan page).
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Schedule {

	const OPTION        = 'ns_site_scanner_schedule';
	const STATE_OPTION  = 'ns_site_scanner_schedule_state';
	const SEEN_OPTION   = 'ns_site_scanner_seen';
	const HOOK          = 'ns_site_scanner_cron';
	const HOOK_CONTINUE = 'ns_site_scanner_cron_continue';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_CONTINUE, array( __CLASS__, 'run_continue' ) );
		add_action( 'ns_site_scanner_finished', array( __CLASS__, 'on_finished' ) );
	}

	/** WordPress only has 'weekly' since 5.4; add our own so older sites work too. */
	public static function cron_schedules( $schedules ) {
		$schedules['nss_weekly'] = array(
			'interval' => 7 * DAY_IN_SECONDS,
			'display'  => 'Once weekly (NS Site Scanner)',
		);
		return $schedules;
	}

	public static function defaults() {
		return array(
			'frequency' => 'off',       // off | daily | weekly
			'weekday'   => 1,           // 0 = Sunday … 6 = Saturday
			'time'      => '03:00',     // site-local HH:MM
			'emails'    => get_option( 'admin_email' ),
			'min_sev'   => 2,           // 3 high only, 2 high+medium, 1 all
			'always'    => false,       // send a summary even when nothing new
		);
	}

	public static function settings() {
		return array_merge( self::defaults(), (array) get_option( self::OPTION, array() ) );
	}

	public static function state() {
		return (array) get_option( self::STATE_OPTION, array() );
	}

	private static function set_state( $changes ) {
		update_option( self::STATE_OPTION, array_merge( self::state(), $changes ), false );
	}

	/** Valid e-mail addresses from a comma / space / newline separated list. */
	public static function parse_emails( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $raw ) as $e ) {
			$e = sanitize_email( $e );
			if ( $e && is_email( $e ) ) {
				$out[ strtolower( $e ) ] = $e;
			}
		}
		return array_values( $out );
	}

	/**
	 * @return array|\WP_Error saved settings
	 */
	public static function save( $input ) {
		$s = self::defaults();

		$s['frequency'] = isset( $input['frequency'] ) && in_array( $input['frequency'], array( 'off', 'daily', 'weekly' ), true ) ? $input['frequency'] : 'off';
		$s['weekday']   = isset( $input['weekday'] ) ? max( 0, min( 6, (int) $input['weekday'] ) ) : 1;
		$time           = isset( $input['time'] ) ? trim( (string) $input['time'] ) : '03:00';
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m ) ) {
			return new \WP_Error( 'nss_schedule', 'เวลาไม่ถูกต้อง (ใช้รูปแบบ HH:MM เช่น 03:00)' );
		}
		$s['time']    = sprintf( '%02d:%02d', $m[1], $m[2] );
		$s['min_sev'] = isset( $input['min_sev'] ) ? max( 1, min( 3, (int) $input['min_sev'] ) ) : 2;
		$s['always']  = ! empty( $input['always'] );

		$emails = self::parse_emails( isset( $input['emails'] ) ? $input['emails'] : '' );
		if ( 'off' !== $s['frequency'] && ! $emails ) {
			return new \WP_Error( 'nss_schedule', 'ใส่อีเมลที่ถูกต้องอย่างน้อย 1 อีเมล' );
		}
		$s['emails'] = implode( ', ', $emails );

		update_option( self::OPTION, $s, false );
		self::reschedule( $s );
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Timing                                                              */
	/* ------------------------------------------------------------------ */

	/** The site's time zone (wp_timezone() only exists since WP 5.3). */
	public static function timezone() {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}
		$tz = get_option( 'timezone_string' );
		if ( $tz ) {
			try {
				return new \DateTimeZone( $tz );
			} catch ( \Exception $e ) { // phpcs:ignore
				// Fall through to the offset.
			}
		}
		$offset = (float) get_option( 'gmt_offset' );
		$sign   = $offset < 0 ? '-' : '+';
		$abs    = abs( $offset );
		return new \DateTimeZone( sprintf( '%s%02d:%02d', $sign, floor( $abs ), round( ( $abs - floor( $abs ) ) * 60 ) ) );
	}

	/** Next run as a Unix timestamp, at the chosen local time (and weekday), strictly after $now. */
	public static function next_run( $s, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		list( $h, $i ) = array_map( 'intval', explode( ':', $s['time'] ) );
		$dt = new \DateTime( '@' . $now, new \DateTimeZone( 'UTC' ) );
		$dt->setTimezone( self::timezone() );
		$dt->setTime( $h, $i, 0 );
		if ( 'weekly' === $s['frequency'] ) {
			$diff = ( (int) $s['weekday'] - (int) $dt->format( 'w' ) + 7 ) % 7;
			if ( $diff > 0 ) {
				$dt->modify( '+' . $diff . ' days' );
			}
			if ( $dt->getTimestamp() <= $now ) {
				$dt->modify( '+7 days' );
			}
		} elseif ( $dt->getTimestamp() <= $now ) {
			$dt->modify( '+1 day' );
		}
		$dt->setTime( $h, $i, 0 ); // keep the wall-clock time across DST changes.
		return $dt->getTimestamp();
	}

	public static function reschedule( $s = null ) {
		$s = $s ? $s : self::settings();
		wp_clear_scheduled_hook( self::HOOK );
		if ( 'off' === $s['frequency'] ) {
			return;
		}
		wp_schedule_event( self::next_run( $s ), 'weekly' === $s['frequency'] ? 'nss_weekly' : 'daily', self::HOOK );
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK_CONTINUE );
	}

	/* ------------------------------------------------------------------ */
	/* Background scan                                                     */
	/* ------------------------------------------------------------------ */

	/** Seconds one cron request may spend scanning. */
	private static function cron_budget() {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return 50;
		}
		return max( 10, min( 50, $max - 10 ) );
	}

	public static function run() {
		$s = self::settings();
		if ( 'off' === $s['frequency'] ) {
			return;
		}
		$job = Scanner::job();
		if ( $job ) {
			$age = time() - (int) $job['started'];
			if ( isset( $job['origin'] ) && 'cron' === $job['origin'] ) {
				self::work(); // An earlier scheduled scan is still going: carry on with it.
				return;
			}
			if ( $age < 2 * HOUR_IN_SECONDS ) {
				// Someone is scanning from the admin page right now; try again in 15 minutes.
				wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::HOOK_CONTINUE );
				self::set_state( array( 'last_note' => 'เลื่อนไป 15 นาที เพราะมีการสแกนจากหน้าแอดมินอยู่' ) );
				return;
			}
			Scanner::cancel(); // Abandoned manual scan.
		}
		if ( ! Scanner::signatures_ok() ) {
			self::set_state( array( 'last_note' => 'ไม่ได้สแกน: ไฟล์ signatures.json หายหรือเสีย' ) );
			return;
		}
		self::set_state(
			array(
				'last_start' => time(),
				'last_note'  => '',
			)
		);
		Scanner::start( 'cron' );
		self::work();
	}

	public static function run_continue() {
		$job = Scanner::job();
		if ( ! $job ) {
			self::run(); // Postponed start.
			return;
		}
		self::work();
	}

	private static function work() {
		@set_time_limit( 0 ); // phpcs:ignore
		$deadline = microtime( true ) + self::cron_budget();
		while ( microtime( true ) < $deadline ) {
			$job = Scanner::step();
			if ( is_wp_error( $job ) || 'done' === $job['phase'] ) {
				return; // Finished (on_finished() sends the e-mail) or nothing to do.
			}
		}
		if ( ! wp_next_scheduled( self::HOOK_CONTINUE ) ) {
			wp_schedule_single_event( time() + 10, self::HOOK_CONTINUE );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Findings and e-mail                                                 */
	/* ------------------------------------------------------------------ */

	private static function open_rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT id, path, severity, issues, md5 FROM ' . Scanner::table() . " WHERE status = 'open' ORDER BY severity DESC, path ASC", ARRAY_A ); // phpcs:ignore
	}

	private static function row_key( $r ) {
		$codes = wp_list_pluck( (array) json_decode( $r['issues'], true ), 'code' );
		sort( $codes );
		return md5( $r['path'] . '|' . $r['md5'] . '|' . implode( ',', $codes ) );
	}

	/** After every scan: remember what's open; after a scheduled one, e-mail what's new. */
	public static function on_finished( $job ) {
		$rows = self::open_rows();
		$seen = (array) get_option( self::SEEN_OPTION, array() );
		$now  = array();
		$new  = array();
		foreach ( $rows as $r ) {
			$k         = self::row_key( $r );
			$now[ $k ] = 1;
			if ( ! isset( $seen[ $k ] ) ) {
				$new[] = $r;
			}
		}
		update_option( self::SEEN_OPTION, $now, false );

		if ( ! isset( $job['origin'] ) || 'cron' !== $job['origin'] ) {
			return;
		}
		$s       = self::settings();
		$min     = (int) $s['min_sev'];
		$new     = array_values( array_filter( $new, function ( $r ) use ( $min ) { return (int) $r['severity'] >= $min; } ) );
		$all     = array_values( array_filter( $rows, function ( $r ) use ( $min ) { return (int) $r['severity'] >= $min; } ) );
		$state   = array(
			'last_end'  => time(),
			'last_new'  => count( $new ),
			'last_mail' => '',
			'last_note' => '',
		);
		if ( $new || $s['always'] ) {
			$sent               = self::send( $s, $new, $all, (int) $job['total'] );
			$state['last_mail'] = $sent ? 'sent' : 'failed';
		}
		self::set_state( $state );
	}

	private static function sev_name( $sev ) {
		$names = array( 3 => 'สูง', 2 => 'กลาง', 1 => 'ต่ำ' );
		return isset( $names[ (int) $sev ] ) ? $names[ (int) $sev ] : '';
	}

	private static function count_line( $rows ) {
		$c = array( 3 => 0, 2 => 0, 1 => 0 );
		foreach ( $rows as $r ) {
			++$c[ (int) $r['severity'] ];
		}
		$parts = array();
		foreach ( $c as $sev => $n ) {
			if ( $n ) {
				$parts[] = self::sev_name( $sev ) . ' ' . $n;
			}
		}
		return implode( ' · ', $parts );
	}

	private static function site_label() {
		$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : parse_url( home_url(), PHP_URL_HOST ); // phpcs:ignore
		return $host ? $host : get_bloginfo( 'name' );
	}

	/** Most telling finding for one file: highest severity, preferring what's in the code over where it is. */
	private static function headline( $issues ) {
		$best = null;
		foreach ( $issues as $i ) {
			$score = (int) $i['sev'] * 10 + ( empty( $i['line'] ) ? 0 : 1 );
			if ( null === $best || $score > $best[0] ) {
				$best = array( $score, $i['label'] );
			}
		}
		return $best ? $best[1] : '';
	}

	/** Build the short e-mail. Public for the preview / test. */
	public static function compose( $new, $all, $files, $is_test = false ) {
		$site = self::site_label();
		$link = admin_url( 'tools.php?page=ns-site-scanner' );
		$when = Admin::date( 'j M Y H:i', time() );

		if ( $is_test ) {
			$subject = '[NS Site Scanner] ' . $site . ': อีเมลทดสอบ';
		} elseif ( $new ) {
			$subject = '[NS Site Scanner] ' . $site . ': พบรายการใหม่ ' . count( $new ) . ' (' . self::count_line( $new ) . ')';
		} else {
			$subject = '[NS Site Scanner] ' . $site . ': สแกนแล้ว ไม่พบรายการใหม่';
		}

		$lines   = array();
		$lines[] = 'NS Site Scanner — ' . $site;
		$lines[] = $is_test
			? 'อีเมลทดสอบ ส่งเมื่อ ' . $when . ' — ถ้าได้รับอีเมลนี้ แปลว่าเว็บส่งอีเมลแจ้งเตือนได้'
			: 'สแกนอัตโนมัติเมื่อ ' . $when . ' (ตรวจ ' . number_format_i18n( $files ) . ' ไฟล์)';
		$lines[] = '';
		if ( ! $is_test ) {
			if ( $new ) {
				$lines[] = 'พบรายการใหม่ ' . count( $new ) . ' รายการ (' . self::count_line( $new ) . ')';
				foreach ( array_slice( $new, 0, 10 ) as $r ) {
					$first = self::headline( (array) json_decode( $r['issues'], true ) );
					$first   = function_exists( 'mb_substr' ) && mb_strlen( $first ) > 90 ? mb_substr( $first, 0, 90 ) . '…' : $first;
					$lines[] = '• [' . self::sev_name( $r['severity'] ) . '] ' . $r['path'] . ( $first ? ' — ' . $first : '' );
				}
				if ( count( $new ) > 10 ) {
					$lines[] = '(และอีก ' . ( count( $new ) - 10 ) . ' รายการ)';
				}
			} else {
				$lines[] = 'ไม่พบรายการใหม่';
			}
			$lines[] = '';
			$lines[] = 'ยังเปิดอยู่ทั้งหมด: ' . ( $all ? self::count_line( $all ) : 'ไม่มี' );
		}
		$lines[] = 'ดูรายละเอียด: ' . $link;
		$lines[] = '';
		$lines[] = '— ส่งจากปลั๊กอิน NS Site Scanner (ตั้งค่าได้ที่หน้าสแกน)';

		return array(
			'subject' => $subject,
			'body'    => implode( "\n", $lines ),
		);
	}

	private static function send( $s, $new, $all, $files, $is_test = false ) {
		$to = self::parse_emails( $s['emails'] );
		if ( ! $to ) {
			return false;
		}
		$mail = self::compose( $new, $all, $files, $is_test );
		return (bool) wp_mail( $to, $mail['subject'], $mail['body'], array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	/** @return array|\WP_Error */
	public static function send_test( $emails ) {
		$to = self::parse_emails( $emails );
		if ( ! $to ) {
			return new \WP_Error( 'nss_mail', 'ใส่อีเมลที่ถูกต้องก่อน' );
		}
		$error = '';
		$catch = function ( $e ) use ( &$error ) {
			$error = is_wp_error( $e ) ? $e->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $catch );
		$ok = self::send( array( 'emails' => implode( ',', $to ) ), array(), array(), 0, true );
		remove_action( 'wp_mail_failed', $catch );
		if ( ! $ok ) {
			return new \WP_Error( 'nss_mail', 'ส่งอีเมลไม่สำเร็จ' . ( $error ? ': ' . $error : '' ) . ' — เซิร์ฟเวอร์อาจส่งเมลจาก PHP ไม่ได้ ลองติดตั้งปลั๊กอิน SMTP (เช่น WP Mail SMTP) แล้วทดสอบใหม่' );
		}
		return array( 'message' => 'ส่งอีเมลทดสอบไปที่ ' . implode( ', ', $to ) . ' แล้ว — ถ้าไม่เห็นใน Inbox ให้ดูในโฟลเดอร์ Spam' );
	}
}
