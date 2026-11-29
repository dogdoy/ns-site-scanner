<?php
/**
 * Admin screen (Tools → NS Site Scanner) and AJAX endpoints.
 */

namespace NSSiteScanner;

defined( 'ABSPATH' ) || exit;

class Admin {

	const SLUG = 'ns-site-scanner';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NS_SITE_SCANNER_FILE ), array( __CLASS__, 'action_link' ) );

		foreach ( array( 'start', 'step', 'cancel', 'ignore', 'clear_ignored', 'quarantine', 'restore', 'delete', 'view', 'fix', 'undo_fix', 'dismiss_fix', 'delete_folder', 'delete_plugin', 'save_schedule', 'test_mail' ) as $action ) {
			add_action( 'wp_ajax_ns_site_scanner_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	public static function can() {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
	}

	public static function menu() {
		if ( ! self::can() ) {
			return;
		}
		add_management_page( 'NS Site Scanner', 'NS Site Scanner', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function action_link( $links ) {
		if ( self::can() ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">สแกน</a>' );
		}
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		// Add the file time to the version so caches that keep old ?ver= copies still pick up changes.
		$css = NS_SITE_SCANNER_DIR . 'assets/admin.css';
		$js  = NS_SITE_SCANNER_DIR . 'assets/admin.js';
		wp_enqueue_style( 'ns-site-scanner', NS_SITE_SCANNER_URL . 'assets/admin.css', array(), NS_SITE_SCANNER_VERSION . '.' . (int) @filemtime( $css ) ); // phpcs:ignore
		wp_enqueue_script( 'ns-site-scanner', NS_SITE_SCANNER_URL . 'assets/admin.js', array(), NS_SITE_SCANNER_VERSION . '.' . (int) @filemtime( $js ), true ); // phpcs:ignore
		wp_localize_script(
			'ns-site-scanner',
			'NSSiteScanner',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ns_site_scanner' ),
				'running' => (bool) Scanner::job(),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public static function render() {
		global $wpdb;
		if ( ! self::can() ) {
			wp_die( 'ไม่มีสิทธิ์' );
		}
		$last        = get_option( Scanner::LAST_OPTION );
		$open        = $wpdb->get_results( 'SELECT * FROM ' . Scanner::table() . " WHERE status = 'open' ORDER BY severity DESC, path ASC LIMIT 2000", ARRAY_A ); // phpcs:ignore
		$quarantined = $wpdb->get_results( 'SELECT * FROM ' . Scanner::table() . " WHERE status = 'quarantined' ORDER BY id DESC", ARRAY_A ); // phpcs:ignore
		$ignored     = count( (array) get_option( Scanner::IGNORE_OPTION, array() ) );
		$unused      = Unused::find();
		$sev_label   = array( 3 => 'สูง', 2 => 'กลาง', 1 => 'ต่ำ' );
		$counts      = array( 3 => 0, 2 => 0, 1 => 0 );
		foreach ( $open as $r ) {
			++$counts[ (int) $r['severity'] ];
		}
		?>
		<div class="wrap ss-wrap">
			<h1>NS Site Scanner <span class="ss-ver">v<?php echo esc_html( NS_SITE_SCANNER_VERSION ); ?></span></h1>
			<p class="ss-lead">สแกนไฟล์ในเว็บหาโค้ดแปลกปลอม: เทียบไฟล์ WordPress core และปลั๊กอินจาก wordpress.org กับต้นฉบับ, ตรวจ pattern ของโค้ดอันตราย, หาไฟล์ PHP ใน uploads และตั้งค่า .htaccess ที่น่าสงสัย</p>

			<div class="ss-card ss-run">
				<div class="ss-run-main">
					<button type="button" class="button button-primary button-hero" id="ss-start">เริ่มสแกน</button>
					<button type="button" class="button" id="ss-cancel" hidden>หยุด</button>
				</div>
				<div class="ss-progress" id="ss-progress" hidden>
					<div class="ss-bar"><span id="ss-bar-fill"></span></div>
					<p id="ss-status">กำลังเริ่ม…</p>
				</div>
				<?php if ( $last ) : ?>
					<p class="ss-last" id="ss-last">
						สแกนล่าสุด <?php echo esc_html( self::date( 'j M Y H:i', $last['time'] ) ); ?>
						· ตรวจ <?php echo esc_html( number_format_i18n( $last['files'] ) ); ?> ไฟล์
						· ใช้เวลา <?php echo esc_html( self::duration( $last['duration'] ) ); ?>
					</p>
					<?php foreach ( (array) $last['notes'] as $note ) : ?>
						<div class="notice notice-warning inline"><p><?php echo esc_html( $note ); ?></p></div>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>

			<?php self::render_schedule(); ?>

			<?php if ( $last ) : ?>
				<div class="ss-summary">
					<button type="button" class="ss-pill is-active" data-filter="all">ทั้งหมด <b><?php echo (int) count( $open ); ?></b></button>
					<button type="button" class="ss-pill sev-3" data-filter="3">ความเสี่ยงสูง <b><?php echo (int) $counts[3]; ?></b></button>
					<button type="button" class="ss-pill sev-2" data-filter="2">กลาง <b><?php echo (int) $counts[2]; ?></b></button>
					<button type="button" class="ss-pill sev-1" data-filter="1">ต่ำ <b><?php echo (int) $counts[1]; ?></b></button>
				</div>

				<?php self::render_unused( $unused ); ?>

				<?php if ( ! $open ) : ?>
					<div class="ss-card ss-clean">
						<span class="dashicons dashicons-yes-alt"></span>
						<div><strong>ไม่พบไฟล์ที่น่าสงสัย</strong><br>ไฟล์ core และปลั๊กอินที่มี checksum ตรงกับต้นฉบับ และไม่พบ pattern อันตรายในไฟล์อื่น</div>
					</div>
				<?php else : ?>
					<table class="widefat ss-table" id="ss-results">
						<thead><tr><th class="ss-col-sev">ระดับ</th><th>ไฟล์และสิ่งที่พบ</th><th class="ss-col-meta">แก้ไขล่าสุด</th><th class="ss-col-act"></th></tr></thead>
						<tbody>
						<?php foreach ( $open as $r ) : ?>
							<?php self::row( $r, $sev_label, $unused ); ?>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description">ผลบางรายการอาจเป็นโค้ดปกติ (false positive) เช่น ปลั๊กอินแบบเสียเงินที่เข้ารหัสไฟล์ไว้ ให้กด "ดูโค้ด" ก่อนตัดสินใจ ถ้ามั่นใจว่าปลอดภัยให้กด "ไม่สนใจ" แล้วไฟล์นั้นจะไม่ถูกแจ้งอีกจนกว่าจะถูกแก้ไข</p>
				<?php endif; ?>
			<?php else : ?>
				<div class="ss-card"><p>ยังไม่เคยสแกน กด <strong>เริ่มสแกน</strong> เพื่อเริ่มตรวจ</p></div>
			<?php endif; ?>

			<?php if ( $quarantined ) : ?>
				<h2>ไฟล์ที่กักไว้</h2>
				<p class="description">ไฟล์ถูกย้ายไปที่ <code><?php echo esc_html( Scanner::rel( Quarantine::dir() ) ); ?></code> และเปลี่ยนนามสกุลเป็น .quarantined จึงรันไม่ได้แล้ว ถ้าเว็บพังหลังกักไฟล์ ให้กด "คืนไฟล์"</p>
				<table class="widefat ss-table" id="ss-quarantine">
					<thead><tr><th>ไฟล์เดิม</th><th class="ss-col-meta">กักเมื่อ</th><th class="ss-col-act"></th></tr></thead>
					<tbody>
					<?php
					$reg = (array) get_option( Quarantine::OPTION, array() );
					foreach ( $quarantined as $r ) :
						$when = isset( $reg[ $r['path'] ]['time'] ) ? self::date( 'j M Y H:i', $reg[ $r['path'] ]['time'] ) : '';
						?>
						<tr data-id="<?php echo (int) $r['id']; ?>">
							<td><code class="ss-path"><?php echo esc_html( $r['path'] ); ?></code></td>
							<td class="ss-col-meta"><?php echo esc_html( $when ); ?></td>
							<td class="ss-col-act">
								<button type="button" class="button button-small" data-act="view">ดูโค้ด</button>
								<button type="button" class="button button-small" data-act="restore">คืนไฟล์</button>
								<button type="button" class="button button-small ss-danger" data-act="delete">ลบถาวร</button>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php $fixes = Fixer::fixes(); ?>
			<?php if ( $fixes ) : ?>
				<h2>การแก้ไขอัตโนมัติที่ทำไป</h2>
				<p class="description">ไฟล์เดิมถูกสำรองไว้ใน <code><?php echo esc_html( Scanner::rel( Quarantine::dir() . '/backups' ) ); ?></code> ถ้าเว็บมีปัญหาหลังแก้ ให้กด "ย้อนกลับ"</p>
				<table class="widefat ss-table" id="ss-fixes">
					<thead><tr><th>สิ่งที่แก้</th><th class="ss-col-meta">เมื่อ</th><th class="ss-col-act"></th></tr></thead>
					<tbody>
					<?php foreach ( array_reverse( $fixes ) as $fx ) : ?>
						<tr data-fix="<?php echo esc_attr( $fx['id'] ); ?>">
							<td><code class="ss-path"><?php echo esc_html( $fx['label'] ); ?></code><br><span class="ss-muted">เดิมชี้ไปที่ <?php echo esc_html( $fx['from'] ); ?></span></td>
							<td class="ss-col-meta"><?php echo esc_html( self::date( 'j M Y H:i', $fx['time'] ) ); ?></td>
							<td class="ss-col-act">
								<button type="button" class="button button-small" data-act="undo_fix">ย้อนกลับ</button>
								<button type="button" class="button button-small" data-act="dismiss_fix">ซ่อน</button>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( $ignored ) : ?>
				<p class="ss-ignored">มี <?php echo (int) $ignored; ?> ไฟล์ที่ตั้งไว้ว่าไม่สนใจ · <a href="#" id="ss-clear-ignored">ล้างรายการนี้</a> (สแกนครั้งต่อไปจะแจ้งไฟล์เหล่านี้อีก)</p>
			<?php endif; ?>

			<div class="ss-modal" id="ss-modal" hidden>
				<div class="ss-modal-box" role="dialog" aria-modal="true" aria-labelledby="ss-modal-title">
					<div class="ss-modal-head"><code id="ss-modal-title"></code><button type="button" class="button-link" id="ss-modal-close" aria-label="ปิด"><span class="dashicons dashicons-no-alt"></span></button></div>
					<div class="ss-modal-body"><pre id="ss-code"></pre></div>
					<div class="ss-modal-foot" id="ss-modal-foot"></div>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_schedule() {
		$s     = Schedule::settings();
		$state = Schedule::state();
		$next  = wp_next_scheduled( Schedule::HOOK );
		$days  = array( 'อาทิตย์', 'จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์' );
		$on    = 'off' !== $s['frequency'];
		?>
		<details class="ss-card ss-schedule">
			<summary>
				<strong>สแกนอัตโนมัติ</strong>
				<span class="ss-sched-badge <?php echo $on ? 'is-on' : ''; ?>"><?php echo $on ? ( 'daily' === $s['frequency'] ? 'ทุกวัน ' : 'ทุกวัน' . $days[ (int) $s['weekday'] ] . ' ' ) . esc_html( $s['time'] ) : 'ปิดอยู่'; ?></span>
				<?php if ( $on && $next ) : ?>
					<span class="ss-muted">· ครั้งถัดไป <?php echo esc_html( self::date( 'j M Y H:i', $next ) ); ?></span>
				<?php endif; ?>
			</summary>
			<form id="ss-schedule-form" class="ss-sched-form" autocomplete="off">
				<div class="ss-sched-row">
					<label for="ss-frequency">สแกน</label>
					<div class="ss-sched-inline">
						<select id="ss-frequency" name="frequency">
							<option value="off" <?php selected( $s['frequency'], 'off' ); ?>>ปิด</option>
							<option value="daily" <?php selected( $s['frequency'], 'daily' ); ?>>ทุกวัน</option>
							<option value="weekly" <?php selected( $s['frequency'], 'weekly' ); ?>>ทุกสัปดาห์</option>
						</select>
						<select id="ss-weekday" name="weekday" <?php echo 'weekly' === $s['frequency'] ? '' : 'hidden'; ?>>
							<?php foreach ( $days as $i => $d ) : ?>
								<option value="<?php echo (int) $i; ?>" <?php selected( (int) $s['weekday'], $i ); ?>>วัน<?php echo esc_html( $d ); ?></option>
							<?php endforeach; ?>
						</select>
						<span>เวลา</span>
						<input type="time" id="ss-time" name="time" value="<?php echo esc_attr( $s['time'] ); ?>" step="60">
						<span class="ss-muted">(เวลาของเว็บ: <?php echo esc_html( self::date( 'H:i', time() ) ); ?>)</span>
					</div>
				</div>
				<div class="ss-sched-row">
					<label for="ss-emails">ส่งอีเมลถึง</label>
					<div>
						<input type="text" id="ss-emails" name="emails" class="regular-text" value="<?php echo esc_attr( $s['emails'] ); ?>" placeholder="you@example.com, team@example.com">
						<p class="description">ใส่ได้หลายอีเมล คั่นด้วยจุลภาค</p>
					</div>
				</div>
				<div class="ss-sched-row">
					<label for="ss-minsev">แจ้งเมื่อพบ</label>
					<div>
						<select id="ss-minsev" name="min_sev">
							<option value="3" <?php selected( (int) $s['min_sev'], 3 ); ?>>เฉพาะความเสี่ยงสูง</option>
							<option value="2" <?php selected( (int) $s['min_sev'], 2 ); ?>>ความเสี่ยงสูงและกลาง</option>
							<option value="1" <?php selected( (int) $s['min_sev'], 1 ); ?>>ทุกระดับ</option>
						</select>
						<label class="ss-check"><input type="checkbox" name="always" value="1" <?php checked( $s['always'] ); ?>> ส่งสรุปทุกครั้ง แม้ไม่พบรายการใหม่</label>
						<p class="description">ปกติจะส่งเฉพาะเมื่อพบรายการ<strong>ใหม่</strong> — รายการที่เคยแจ้งแล้วจะไม่ส่งซ้ำ</p>
					</div>
				</div>
				<div class="ss-sched-actions">
					<button type="submit" class="button button-primary">บันทึก</button>
					<button type="button" class="button" id="ss-test-mail">ส่งอีเมลทดสอบ</button>
					<span id="ss-sched-msg" class="ss-muted"></span>
				</div>
				<?php if ( ! empty( $state['last_start'] ) || ! empty( $state['last_note'] ) ) : ?>
					<p class="ss-sched-status">
						<?php if ( ! empty( $state['last_end'] ) ) : ?>
							สแกนอัตโนมัติล่าสุด <?php echo esc_html( self::date( 'j M Y H:i', $state['last_end'] ) ); ?>
							· พบรายการใหม่ <?php echo (int) $state['last_new']; ?>
							<?php if ( 'sent' === $state['last_mail'] ) : ?>· ส่งอีเมลแล้ว<?php elseif ( 'failed' === $state['last_mail'] ) : ?>· <span class="ss-err">ส่งอีเมลไม่สำเร็จ — กด "ส่งอีเมลทดสอบ" เพื่อดูสาเหตุ</span><?php endif; ?>
						<?php elseif ( ! empty( $state['last_start'] ) ) : ?>
							กำลังสแกนอัตโนมัติ (เริ่ม <?php echo esc_html( self::date( 'j M Y H:i', $state['last_start'] ) ); ?>)
						<?php endif; ?>
						<?php if ( ! empty( $state['last_note'] ) ) : ?>
							<br><?php echo esc_html( $state['last_note'] ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<p class="description ss-sched-note">
					ใช้ WP-Cron ของ WordPress ซึ่งทำงานเมื่อมีคนเข้าเว็บ — เว็บที่คนเข้าน้อยอาจสแกนช้ากว่าเวลาที่ตั้งเล็กน้อย
					<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
						<br><span class="ss-err">เว็บนี้ปิด WP-Cron ไว้ (DISABLE_WP_CRON) — ต้องมี cron ของ server เรียก wp-cron.php ไม่เช่นนั้นจะไม่สแกนอัตโนมัติ</span>
					<?php endif; ?>
				</p>
			</form>
		</details>
		<?php
	}

	private static function render_unused( $unused ) {
		if ( ! $unused['folders'] && ! $unused['inactive'] ) {
			return;
		}
		$count = count( $unused['folders'] ) + count( $unused['inactive'] );
		?>
		<details class="ss-card ss-unused" <?php echo $unused['folders'] ? 'open' : ''; ?>>
			<summary><strong>โค้ดที่ไม่ได้ใช้งาน</strong> <span class="ss-muted">(<?php echo (int) $count; ?> รายการ)</span> — ไฟล์ของปลั๊กอินที่ปิดไว้ยังเปิดผ่าน URL ได้ ถ้ามีช่องโหว่ก็ยังถูกโจมตีได้ ลบออกถ้าไม่ใช้แล้ว</summary>
			<table class="widefat ss-table" id="ss-unused">
				<tbody>
				<?php foreach ( $unused['folders'] as $f ) : ?>
					<tr data-unused="folder" data-key="<?php echo esc_attr( $f['name'] ); ?>">
						<td>
							<code class="ss-path"><?php echo esc_html( $f['path'] ); ?>/</code>
							<div>โฟลเดอร์ปลั๊กอินที่ปิดไว้ — มี <?php echo (int) count( $f['plugins'] ); ?> ปลั๊กอิน: <span class="ss-muted"><?php echo esc_html( implode( ', ', array_slice( $f['plugins'], 0, 12 ) ) . ( count( $f['plugins'] ) > 12 ? ' …' : '' ) ); ?></span></div>
						</td>
						<td class="ss-col-meta"><?php echo esc_html( size_format( $f['size'], 1 ) ); ?><br><span class="ss-muted"><?php echo esc_html( number_format_i18n( $f['files'] ) ); ?> ไฟล์</span></td>
						<td class="ss-col-act"><button type="button" class="button button-small ss-danger" data-unused-act="delete_folder">ลบโฟลเดอร์ (สำรองเป็น zip)</button></td>
					</tr>
				<?php endforeach; ?>
				<?php foreach ( $unused['inactive'] as $p ) : ?>
					<tr data-unused="plugin" data-key="<?php echo esc_attr( $p['file'] ); ?>">
						<td>
							<strong><?php echo esc_html( $p['name'] ); ?></strong> <span class="ss-muted"><?php echo esc_html( $p['version'] ); ?></span>
							<div>ปลั๊กอินที่ติดตั้งไว้แต่ไม่ได้เปิดใช้ — <code><?php echo esc_html( $p['path'] ); ?></code></div>
						</td>
						<td class="ss-col-meta"></td>
						<td class="ss-col-act"><button type="button" class="button button-small ss-danger" data-unused-act="delete_plugin">ลบปลั๊กอิน</button></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</details>
		<?php
	}

	private static function row( $r, $sev_label, $unused ) {
		$issues   = (array) json_decode( $r['issues'], true );
		$sev      = (int) $r['severity'];
		$codes    = wp_list_pluck( $issues, 'code' );
		$critical = array_intersect( $codes, array( 'modified_core', 'modified_plugin' ) )
			|| in_array( strtolower( basename( $r['path'] ) ), array( 'functions.php', 'index.php', 'wp-settings.php', 'wp-load.php' ), true );
		?>
		<tr data-id="<?php echo (int) $r['id']; ?>" data-sev="<?php echo (int) $sev; ?>"<?php echo $critical ? ' data-critical="1"' : ''; ?>>
			<td class="ss-col-sev"><span class="ss-badge sev-<?php echo (int) $sev; ?>"><?php echo esc_html( $sev_label[ $sev ] ); ?></span></td>
			<td>
				<code class="ss-path"><?php echo esc_html( $r['path'] ); ?></code>
				<?php $note = Unused::note_for( $r['path'], $unused ); ?>
				<?php if ( $note ) : ?>
					<span class="ss-unused-tag" title="<?php echo esc_attr( $note ); ?>">ไม่ได้ใช้งาน</span>
					<div class="ss-unused-note"><?php echo esc_html( $note ); ?></div>
				<?php endif; ?>
				<ul class="ss-issues">
					<?php foreach ( $issues as $i ) : ?>
						<li class="sev-<?php echo (int) $i['sev']; ?>">
							<?php echo esc_html( $i['label'] ); ?>
							<?php if ( ! empty( $i['line'] ) ) : ?>
								<span class="ss-line">บรรทัด <?php echo (int) $i['line']; ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $i['snippet'] ) ) : ?>
								<code class="ss-snippet"><?php echo esc_html( $i['snippet'] ); ?></code>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</td>
			<td class="ss-col-meta">
				<?php echo esc_html( self::date( 'j M Y H:i', (int) $r['mtime'] ) ); ?><br>
				<span class="ss-muted"><?php echo esc_html( size_format( (int) $r['size'], 1 ) ); ?></span>
			</td>
			<td class="ss-col-act">
				<?php if ( Fixer::fixable( $issues ) ) : ?>
					<button type="button" class="button button-small button-primary" data-act="fix">แก้ให้อัตโนมัติ</button><br>
				<?php endif; ?>
				<button type="button" class="button button-small" data-act="view">ดูโค้ด</button>
				<button type="button" class="button button-small" data-act="ignore">ไม่สนใจ</button>
				<button type="button" class="button button-small ss-danger" data-act="quarantine">กักไฟล์</button>
			</td>
		</tr>
		<?php
	}

	/** Local date; wp_date() only exists in WP 5.3+. */
	public static function date( $format, $ts ) {
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( $format, $ts );
		}
		return date_i18n( $format, $ts + (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
	}

	private static function duration( $sec ) {
		$sec = (int) $sec;
		return $sec < 60 ? $sec . ' วินาที' : floor( $sec / 60 ) . ' นาที ' . ( $sec % 60 ) . ' วินาที';
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	private static function guard() {
		if ( ! self::can() || ! check_ajax_referer( 'ns_site_scanner', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'ไม่มีสิทธิ์ หรือหน้าเว็บหมดอายุ ให้รีเฟรชหน้าแล้วลองใหม่' ), 403 );
		}
		@set_time_limit( 60 ); // phpcs:ignore
	}

	private static function id() {
		return isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore
	}

	private static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ) );
		}
		wp_send_json_success( true === $result ? array() : $result );
	}

	private static function job_status( $job ) {
		return array(
			'phase'        => $job['phase'],
			'offset'       => (int) $job['offset'],
			'total'        => (int) $job['total'],
			'found'        => (int) $job['found'],
			'plugins_done' => (int) $job['plugins_all'] - count( (array) $job['plugins_todo'] ),
			'plugins_all'  => (int) $job['plugins_all'],
		);
	}

	public static function ajax_start() {
		self::guard();
		if ( ! Scanner::signatures_ok() ) {
			wp_send_json_error( array( 'message' => 'ไฟล์ includes/signatures.json หายหรือเสีย — ติดตั้งปลั๊กอินใหม่' ) );
		}
		$job = Scanner::job();
		if ( ! $job || empty( $_POST['resume'] ) ) { // phpcs:ignore
			$job = Scanner::start();
		}
		wp_send_json_success( self::job_status( $job ) );
	}

	public static function ajax_step() {
		self::guard();
		$job = Scanner::step();
		if ( is_wp_error( $job ) ) {
			self::respond( $job );
		}
		wp_send_json_success( self::job_status( $job ) );
	}

	public static function ajax_cancel() {
		self::guard();
		Scanner::cancel();
		wp_send_json_success();
	}

	public static function ajax_ignore() {
		self::guard();
		self::respond( Scanner::ignore( self::id() ) );
	}

	public static function ajax_clear_ignored() {
		self::guard();
		Scanner::clear_ignored();
		wp_send_json_success();
	}

	public static function ajax_quarantine() {
		self::guard();
		self::respond( Quarantine::quarantine( self::id() ) );
	}

	public static function ajax_restore() {
		self::guard();
		self::respond( Quarantine::restore( self::id() ) );
	}

	public static function ajax_delete() {
		self::guard();
		self::respond( Quarantine::delete( self::id() ) );
	}

	private static function fix_id() {
		return isset( $_POST['fix'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['fix'] ) ) : ''; // phpcs:ignore
	}

	public static function ajax_fix() {
		self::guard();
		self::respond( Fixer::fix_wordfence( self::id() ) );
	}

	public static function ajax_undo_fix() {
		self::guard();
		self::respond( Fixer::undo( self::fix_id() ) );
	}

	public static function ajax_dismiss_fix() {
		self::guard();
		self::respond( Fixer::dismiss( self::fix_id() ) );
	}

	public static function ajax_delete_folder() {
		self::guard();
		$name = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore
		self::respond( Unused::delete_folder( $name, empty( $_POST['nobackup'] ) ) ); // phpcs:ignore
	}

	public static function ajax_delete_plugin() {
		self::guard();
		$file = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore
		self::respond( Unused::delete_plugin( $file ) );
	}

	private static function schedule_input() {
		$in = array();
		foreach ( array( 'frequency', 'weekday', 'time', 'emails', 'min_sev', 'always' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) { // phpcs:ignore
				$in[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore
			}
		}
		return $in;
	}

	public static function ajax_save_schedule() {
		self::guard();
		$saved = Schedule::save( self::schedule_input() );
		if ( is_wp_error( $saved ) ) {
			self::respond( $saved );
		}
		$next = wp_next_scheduled( Schedule::HOOK );
		wp_send_json_success(
			array(
				'message' => 'off' === $saved['frequency'] ? 'บันทึกแล้ว — ปิดการสแกนอัตโนมัติ' : 'บันทึกแล้ว — สแกนครั้งถัดไป ' . self::date( 'j M Y H:i', $next ),
			)
		);
	}

	public static function ajax_test_mail() {
		self::guard();
		$in = self::schedule_input();
		self::respond( Schedule::send_test( isset( $in['emails'] ) ? $in['emails'] : '' ) );
	}

	public static function ajax_view() {
		self::guard();
		self::respond( Scanner::view( self::id() ) );
	}
}
