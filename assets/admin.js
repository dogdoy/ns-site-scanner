(function () {
	'use strict';

	var cfg = window.NSSiteScanner || {};
	var $ = function (id) { return document.getElementById(id); };
	var stopped = false;

	/* In-page dialogs: browsers can silently block window.confirm()/alert()
	   ("don't let this page create more dialogs"), which made buttons look dead. */
	function dialog(message, withCancel, okLabel) {
		return new Promise(function (resolve) {
			var wrap = document.createElement('div');
			wrap.className = 'ss-modal ss-dialog';
			var box = document.createElement('div');
			box.className = 'ss-modal-box';
			box.setAttribute('role', 'dialog');
			box.setAttribute('aria-modal', 'true');
			var body = document.createElement('div');
			body.className = 'ss-dialog-body';
			body.textContent = message;
			var foot = document.createElement('div');
			foot.className = 'ss-dialog-foot';
			var ok = document.createElement('button');
			ok.type = 'button';
			ok.className = 'button button-primary';
			ok.textContent = okLabel || 'ตกลง';
			var done = function (v) {
				document.removeEventListener('keydown', onKey);
				wrap.remove();
				resolve(v);
			};
			var onKey = function (e) {
				if (e.key === 'Escape') { done(false); }
			};
			if (withCancel) {
				var cancel = document.createElement('button');
				cancel.type = 'button';
				cancel.className = 'button';
				cancel.textContent = 'ยกเลิก';
				cancel.addEventListener('click', function () { done(false); });
				foot.appendChild(cancel);
			}
			ok.addEventListener('click', function () { done(true); });
			foot.appendChild(ok);
			box.appendChild(body);
			box.appendChild(foot);
			wrap.appendChild(box);
			wrap.addEventListener('click', function (e) { if (e.target === wrap && withCancel) { done(false); } });
			document.addEventListener('keydown', onKey);
			document.body.appendChild(wrap);
			ok.focus();
		});
	}
	function ask(message, okLabel) { return dialog(message, true, okLabel); }
	function tell(message) { return dialog(message, false); }

	function post(action, data) {
		var body = new FormData();
		body.append('action', 'ns_site_scanner_' + action);
		body.append('nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) {
				return r.json().catch(function () {
					throw new Error('เซิร์ฟเวอร์ตอบกลับผิดรูปแบบ (HTTP ' + r.status + ')');
				});
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error((json && json.data && json.data.message) || 'เกิดข้อผิดพลาด');
				}
				return json.data;
			});
	}

	/* ---------------- Scan ---------------- */

	var startBtn = $('ss-start');
	var cancelBtn = $('ss-cancel');
	var progress = $('ss-progress');
	var statusEl = $('ss-status');
	var fill = $('ss-bar-fill');

	function fmt(n) { return Number(n).toLocaleString(); }

	function show(s) {
		var pct = 0;
		var text = '';
		if (s.phase === 'checksums') {
			pct = s.plugins_all ? 10 * s.plugins_done / s.plugins_all : 0;
			text = 'ดึง checksum ต้นฉบับจาก wordpress.org… (ปลั๊กอิน ' + s.plugins_done + '/' + s.plugins_all + ')';
		} else if (s.phase === 'list') {
			pct = 12;
			text = 'กำลังรวบรวมรายการไฟล์…';
		} else if (s.phase === 'scan') {
			pct = 12 + (s.total ? 88 * s.offset / s.total : 0);
			text = 'ตรวจแล้ว ' + fmt(s.offset) + ' / ' + fmt(s.total) + ' ไฟล์ · พบที่น่าสงสัย ' + fmt(s.found);
		} else if (s.phase === 'done') {
			pct = 100;
			text = 'เสร็จแล้ว ตรวจ ' + fmt(s.total) + ' ไฟล์ พบ ' + fmt(s.found) + ' รายการ กำลังโหลดผล…';
		}
		fill.style.width = Math.min(100, pct).toFixed(1) + '%';
		statusEl.textContent = text;
	}

	function running(on) {
		startBtn.disabled = on;
		cancelBtn.hidden = !on;
		progress.hidden = false;
		progress.classList.remove('is-error');
	}

	function loop() {
		if (stopped) { return; }
		post('step').then(function (s) {
			show(s);
			if (s.phase === 'done') {
				setTimeout(function () { window.location.reload(); }, 600);
			} else {
				loop();
			}
		}).catch(fail);
	}

	function fail(err) {
		progress.classList.add('is-error');
		statusEl.textContent = 'สแกนสะดุด: ' + err.message + ' — กด "สแกนต่อ" เพื่อทำต่อจากจุดเดิม';
		startBtn.disabled = false;
		startBtn.textContent = 'สแกนต่อ';
		startBtn.dataset.resume = '1';
	}

	function begin(resume) {
		stopped = false;
		running(true);
		statusEl.textContent = resume ? 'กำลังสแกนต่อ…' : 'กำลังเริ่ม…';
		fill.style.width = '0%';
		post('start', resume ? { resume: 1 } : {}).then(function (s) { show(s); loop(); }).catch(fail);
	}

	if (startBtn) {
		startBtn.addEventListener('click', function () {
			var resume = startBtn.dataset.resume === '1';
			startBtn.dataset.resume = '';
			startBtn.textContent = 'เริ่มสแกน';
			begin(resume);
		});
		cancelBtn.addEventListener('click', function () {
			stopped = true;
			post('cancel').finally(function () {
				startBtn.disabled = false;
				cancelBtn.hidden = true;
				statusEl.textContent = 'หยุดการสแกนแล้ว';
			});
		});
		if (cfg.running) {
			begin(true); // A scan was left running (page reloaded): carry on.
		}
	}

	/* ---------------- Filters ---------------- */

	document.querySelectorAll('.ss-pill').forEach(function (pill) {
		pill.addEventListener('click', function () {
			document.querySelectorAll('.ss-pill').forEach(function (p) { p.classList.remove('is-active'); });
			pill.classList.add('is-active');
			var f = pill.dataset.filter;
			document.querySelectorAll('#ss-results tbody tr').forEach(function (tr) {
				tr.hidden = f !== 'all' && tr.dataset.sev !== f;
			});
		});
	});

	/* ---------------- Row actions ---------------- */

	var confirms = {
		quarantine: 'กักไฟล์นี้? ไฟล์จะถูกย้ายออกและรันไม่ได้\nถ้าเป็นไฟล์ที่เว็บใช้งานอยู่ เว็บอาจแสดงผลผิด (กดคืนไฟล์ได้ภายหลัง)',
		'delete': 'ลบไฟล์ที่กักไว้นี้ถาวร? ลบแล้วกู้คืนไม่ได้',
		ignore: null,
		restore: 'คืนไฟล์กลับไปที่ตำแหน่งเดิม? ไฟล์จะรันได้อีกครั้ง',
		fix: 'แก้ให้ Wordfence ชี้ไปที่ wordfence-waf.php ของเว็บนี้?\n\nไฟล์ที่ถูกแก้จะถูกสำรองไว้ก่อน และกด "ย้อนกลับ" ได้ภายหลัง\nหลังแก้ PHP อาจใช้เวลาประมาณ 5 นาทีกว่าจะอ่านค่าใหม่',
		undo_fix: 'ย้อนกลับไฟล์เป็นแบบก่อนแก้?',
		dismiss_fix: null
	};

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-act]');
		if (!btn) { return; }
		var tr = btn.closest('tr');
		var act = btn.dataset.act;
		var isFix = act === 'undo_fix' || act === 'dismiss_fix';
		var id = tr && (isFix ? tr.dataset.fix : tr.dataset.id);
		if (!id) { return; }

		if (act === 'view') {
			openView(id, tr);
			return;
		}
		var msg = confirms[act];
		if (act === 'quarantine' && tr.dataset.critical === '1') {
			msg = 'ไฟล์นี้เป็นไฟล์ที่เว็บใช้งานอยู่ (มีโค้ดปกติปนกับโค้ดแปลกปลอม) ถ้ากัก เว็บน่าจะใช้งานไม่ได้\n\n' +
				'แนะนำ: แก้ไขลบเฉพาะโค้ดแปลกปลอมออก หรือติดตั้ง WordPress / ปลั๊กอิน / ธีมนั้นใหม่เพื่อให้ได้ไฟล์ต้นฉบับ\n\nยังต้องการกักไฟล์นี้อยู่ไหม?';
		}
		(msg ? ask(msg) : Promise.resolve(true)).then(function (yes) {
			if (yes) { doAction(act, id, tr, btn); }
		});
	});

	function doAction(act, id, tr, btn) {
		var buttons = tr ? tr.querySelectorAll('button') : [];
		buttons.forEach(function (b) { b.disabled = true; });
		if (btn) { btn.classList.add('is-busy'); }
		return post(act, (act === 'undo_fix' || act === 'dismiss_fix') ? { fix: id } : { id: id }).then(function (res) {
			closeView();
			return (res && res.message ? tell(res.message) : Promise.resolve()).then(function () { return res; });
		}).then(function () {
			if (tr) {
				tr.classList.add('ss-done');
				setTimeout(function () {
					if (act === 'quarantine' || act === 'restore' || act === 'fix' || act === 'undo_fix') {
						window.location.reload();
					} else {
						tr.remove();
					}
				}, 300);
			}
		}).catch(function (err) {
			buttons.forEach(function (b) { b.disabled = false; });
			if (btn) { btn.classList.remove('is-busy'); }
			tell(err.message);
		});
	}

	/* ---------------- Unused code ---------------- */

	function postErr(action, data) {
		var body = new FormData();
		body.append('action', 'ns_site_scanner_' + action);
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-unused-act]');
		if (!btn) { return; }
		var tr = btn.closest('tr');
		var act = btn.dataset.unusedAct;
		var key = tr.dataset.key;
		var msg = act === 'delete_folder'
			? 'ลบโฟลเดอร์ ' + key + ' ทั้งหมด?\n\nจะสำรองเป็นไฟล์ zip ไว้ในโฟลเดอร์กักไฟล์ก่อนลบ'
			: 'ลบปลั๊กอินนี้? WordPress จะรันขั้นตอน uninstall ของปลั๊กอิน (อาจลบข้อมูลตั้งค่าของปลั๊กอินด้วย) แบบเดียวกับกดลบในหน้า Plugins\n\nลบแล้วกู้คืนไม่ได้';
		var label = btn.textContent;
		var buttons = tr.querySelectorAll('button');
		ask(msg, 'ลบ').then(function (yes) {
			if (!yes) { return; }
			buttons.forEach(function (b) { b.disabled = true; });
			btn.textContent = 'กำลังลบ…';
			var run = function (extra) {
				var data = { key: key };
				if (extra) { Object.keys(extra).forEach(function (k) { data[k] = extra[k]; }); }
				return postErr(act, data).then(function (json) {
					if (json && json.success) {
						return tell(json.data.message).then(function () { window.location.reload(); });
					}
					var d = (json && json.data) || {};
					if (d.code === 'nss_no_zip') {
						return ask(d.message + '\n\nลบโดยไม่สำรองไหม? ลบแล้วกู้คืนไม่ได้', 'ลบโดยไม่สำรอง').then(function (again) {
							if (again) { return run({ nobackup: 1 }); }
							throw new Error('ยกเลิกแล้ว ไม่ได้ลบอะไร');
						});
					}
					throw new Error(d.message || 'เกิดข้อผิดพลาด');
				});
			};
			return run().catch(function (err) {
				buttons.forEach(function (b) { b.disabled = false; });
				btn.textContent = label;
				return tell(err.message);
			});
		});
	});

	var clearIgnored = $('ss-clear-ignored');
	if (clearIgnored) {
		clearIgnored.addEventListener('click', function (e) {
			e.preventDefault();
			post('clear_ignored').then(function () { clearIgnored.parentNode.textContent = 'ล้างแล้ว — สแกนครั้งต่อไปจะตรวจไฟล์เหล่านั้นอีกครั้ง'; });
		});
	}

	/* ---------------- Code viewer ---------------- */

	var modal = $('ss-modal');
	var code = $('ss-code');
	var title = $('ss-modal-title');
	var foot = $('ss-modal-foot');

	function closeView() { if (modal) { modal.hidden = true; } }

	function openView(id, tr) {
		modal.hidden = false;
		title.textContent = tr.querySelector('.ss-path').textContent;
		code.textContent = 'กำลังโหลด…';
		foot.innerHTML = '';
		post('view', { id: id }).then(function (d) {
			code.textContent = '';
			var frag = document.createDocumentFragment();
			d.lines.forEach(function (l) {
				var row = document.createElement('span');
				row.className = 'ss-code-line' + (d.marks.indexOf(l[0]) > -1 ? ' is-mark' : '');
				var n = document.createElement('i');
				n.textContent = l[0];
				row.appendChild(n);
				row.appendChild(document.createTextNode(l[1] + '\n'));
				frag.appendChild(row);
			});
			code.appendChild(frag);
			var marked = code.querySelector('.is-mark');
			if (marked) { marked.scrollIntoView({ block: 'center' }); }
			foot.textContent = 'แสดงบรรทัด ' + d.lines[0][0] + '–' + d.lines[d.lines.length - 1][0] + ' จาก ' + fmt(d.total) + ' บรรทัด (แสดงเท่านั้น ไม่รันโค้ด)';
		}).catch(function (err) { code.textContent = err.message; });
	}

	if (modal) {
		$('ss-modal-close').addEventListener('click', closeView);
		modal.addEventListener('click', function (e) { if (e.target === modal) { closeView(); } });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeView(); } });
	}
})();
