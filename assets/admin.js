(function () {
	'use strict';

	var cfg = window.NSSiteScanner || {};
	var $ = function (id) { return document.getElementById(id); };
	var stopped = false;

	/* In-page dialogs. Browsers can silently block window.confirm()/alert()
	   ("don't let this page create more dialogs"), which made buttons look dead.
	   Styles are injected from here so the dialog never depends on a cached CSS file. */
	var DLG_CSS = '' +
		'.nssd-back{position:fixed;inset:0;z-index:100100;display:flex;align-items:center;justify-content:center;padding:20px;' +
		'background:rgba(15,23,42,.45);-webkit-backdrop-filter:blur(2px);backdrop-filter:blur(2px);opacity:0;transition:opacity .15s ease}' +
		'.nssd-back.is-in{opacity:1}' +
		'.nssd{box-sizing:border-box;width:min(460px,100%);background:#fff;border-radius:14px;box-shadow:0 24px 60px rgba(15,23,42,.28),0 2px 6px rgba(15,23,42,.08);' +
		'padding:24px 24px 20px;transform:translateY(8px) scale(.98);transition:transform .15s ease;font-size:14px;color:#1d2327}' +
		'.nssd-back.is-in .nssd{transform:none}' +
		'.nssd-head{display:flex;gap:14px;align-items:flex-start}' +
		'.nssd-icon{flex:0 0 40px;height:40px;border-radius:50%;display:flex;align-items:center;justify-content:center}' +
		'.nssd-icon svg{width:20px;height:20px}' +
		'.nssd-icon.t-danger{background:#fcf0f1;color:#d63638}.nssd-icon.t-info{background:#f0f6fc;color:#2271b1}' +
		'.nssd-icon.t-success{background:#edfaef;color:#00a32a}.nssd-icon.t-error{background:#fcf0f1;color:#d63638}' +
		'.nssd-title{margin:8px 0 6px;font-size:16px;font-weight:600;line-height:1.4;color:#1d2327}' +
		'.nssd-msg{margin:0;color:#50575e;line-height:1.65;white-space:pre-line;word-break:break-word}' +
		'.nssd-foot{display:flex;justify-content:flex-end;gap:8px;margin-top:22px}' +
		'.nssd-btn{appearance:none;border-radius:8px;padding:8px 16px;font-size:13px;font-weight:600;line-height:1.4;cursor:pointer;border:1px solid #c3c4c7;background:#fff;color:#1d2327;min-width:84px}' +
		'.nssd-btn:hover{background:#f6f7f7}' +
		'.nssd-btn:focus-visible{outline:2px solid #2271b1;outline-offset:2px}' +
		'.nssd-btn.p-info{background:#2271b1;border-color:#2271b1;color:#fff}.nssd-btn.p-info:hover{background:#135e96}' +
		'.nssd-btn.p-danger{background:#d63638;border-color:#d63638;color:#fff}.nssd-btn.p-danger:hover{background:#b32d2e}';
	var ICONS = {
		danger: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg>',
		info: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>',
		success: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
		error: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M15 9l-6 6M9 9l6 6"/></svg>'
	};
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}
	/** opts: { title, message, ok, cancel (bool), tone: danger|info|success|error } → Promise<bool> */
	function dialog(opts) {
		if (!document.getElementById('nssd-style')) {
			var st = el('style');
			st.id = 'nssd-style';
			st.textContent = DLG_CSS;
			document.head.appendChild(st);
		}
		var tone = opts.tone || 'info';
		return new Promise(function (resolve) {
			var back = el('div', 'nssd-back');
			var box = el('div', 'nssd');
			box.setAttribute('role', opts.cancel ? 'alertdialog' : 'dialog');
			box.setAttribute('aria-modal', 'true');
			var head = el('div', 'nssd-head');
			var icon = el('div', 'nssd-icon t-' + tone);
			icon.innerHTML = ICONS[tone] || ICONS.info; // static SVG markup only
			var text = el('div');
			var title = el('h2', 'nssd-title', opts.title || '');
			title.id = 'nssd-title';
			box.setAttribute('aria-labelledby', 'nssd-title');
			text.appendChild(title);
			if (opts.message) { text.appendChild(el('p', 'nssd-msg', opts.message)); }
			head.appendChild(icon);
			head.appendChild(text);
			var foot = el('div', 'nssd-foot');
			var ok = el('button', 'nssd-btn ' + (tone === 'danger' ? 'p-danger' : 'p-info'), opts.ok || 'ตกลง');
			ok.type = 'button';
			var done = function (v) {
				document.removeEventListener('keydown', onKey, true);
				back.classList.remove('is-in');
				setTimeout(function () { back.remove(); }, 150);
				resolve(v);
			};
			var onKey = function (e) {
				if (e.key === 'Escape') { e.preventDefault(); done(false); }
				if (e.key === 'Tab') { // keep focus inside the dialog
					var f = foot.querySelectorAll('button');
					if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
					else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
				}
			};
			var cancel = null;
			if (opts.cancel) {
				cancel = el('button', 'nssd-btn', 'ยกเลิก');
				cancel.type = 'button';
				cancel.addEventListener('click', function () { done(false); });
				foot.appendChild(cancel);
			}
			ok.addEventListener('click', function () { done(true); });
			foot.appendChild(ok);
			box.appendChild(head);
			box.appendChild(foot);
			back.appendChild(box);
			back.addEventListener('mousedown', function (e) { if (e.target === back) { done(false); } });
			document.addEventListener('keydown', onKey, true);
			document.body.appendChild(back);
			requestAnimationFrame(function () { back.classList.add('is-in'); });
			// Destructive actions focus "ยกเลิก" so Enter doesn't delete by accident.
			(tone === 'danger' && cancel ? cancel : ok).focus();
		});
	}
	function ask(opts) { opts.cancel = true; return dialog(opts); }
	function tell(message, ok) {
		return dialog({ title: ok === false ? 'ทำไม่สำเร็จ' : 'เรียบร้อย', message: message, tone: ok === false ? 'error' : 'success' });
	}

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
		quarantine: { title: 'กักไฟล์นี้?', message: 'ไฟล์จะถูกย้ายไปที่โฟลเดอร์กักไฟล์และรันไม่ได้\nถ้าเว็บใช้ไฟล์นี้อยู่ อาจแสดงผลผิด — กด "คืนไฟล์" ได้ภายหลัง', ok: 'กักไฟล์', tone: 'danger' },
		'delete': { title: 'ลบไฟล์ที่กักไว้ถาวร?', message: 'ลบแล้วกู้คืนไม่ได้', ok: 'ลบถาวร', tone: 'danger' },
		restore: { title: 'คืนไฟล์กลับที่เดิม?', message: 'ไฟล์จะกลับไปอยู่ตำแหน่งเดิมและรันได้อีกครั้ง', ok: 'คืนไฟล์', tone: 'info' },
		fix: { title: 'แก้การตั้งค่า Wordfence?', message: 'ให้ Wordfence ชี้ไปที่ wordfence-waf.php ของเว็บนี้\nไฟล์ที่ถูกแก้จะถูกสำรองไว้ก่อน และกด "ย้อนกลับ" ได้\n\nหลังแก้ PHP อาจใช้เวลาประมาณ 5 นาทีกว่าจะอ่านค่าใหม่', ok: 'แก้เลย', tone: 'info' },
		undo_fix: { title: 'ย้อนกลับการแก้ไข?', message: 'ไฟล์จะกลับไปเป็นแบบก่อนแก้', ok: 'ย้อนกลับ', tone: 'info' }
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
			msg = { title: 'ไฟล์นี้เว็บใช้งานอยู่', message: 'มีโค้ดปกติปนกับโค้ดแปลกปลอม ถ้ากักทั้งไฟล์ เว็บน่าจะใช้งานไม่ได้\n\nแนะนำให้ลบเฉพาะโค้ดแปลกปลอมออก หรือติดตั้ง WordPress / ปลั๊กอิน / ธีมนั้นใหม่เพื่อให้ได้ไฟล์ต้นฉบับ', ok: 'ยังจะกักไฟล์', tone: 'danger' };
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
			tell(err.message, false);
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
		var name = tr.querySelector('strong') ? tr.querySelector('strong').textContent : key;
		var msg = act === 'delete_folder'
			? { title: 'ลบโฟลเดอร์ ' + key + '?', message: 'ลบทั้งโฟลเดอร์และปลั๊กอินที่อยู่ข้างใน\nจะสำรองเป็นไฟล์ zip ไว้ในโฟลเดอร์กักไฟล์ก่อนลบ', ok: 'ลบโฟลเดอร์', tone: 'danger' }
			: { title: 'ลบปลั๊กอิน ' + name + '?', message: 'WordPress จะรันขั้นตอน uninstall ของปลั๊กอิน (อาจลบข้อมูลตั้งค่าของปลั๊กอินด้วย) แบบเดียวกับกดลบในหน้า Plugins\n\nลบแล้วกู้คืนไม่ได้', ok: 'ลบปลั๊กอิน', tone: 'danger' };
		var label = btn.textContent;
		var buttons = tr.querySelectorAll('button');
		ask(msg).then(function (yes) {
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
						return ask({ title: 'สำรองเป็น zip ไม่ได้', message: d.message + '\n\nลบโดยไม่สำรองไหม? ลบแล้วกู้คืนไม่ได้', ok: 'ลบโดยไม่สำรอง', tone: 'danger' }).then(function (again) {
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
				return tell(err.message, false);
			});
		});
	});

	/* ---------------- Scheduled scans ---------------- */

	var schedForm = $('ss-schedule-form');
	if (schedForm) {
		var freq = $('ss-frequency');
		var weekday = $('ss-weekday');
		var schedMsg = $('ss-sched-msg');
		freq.addEventListener('change', function () { weekday.hidden = freq.value !== 'weekly'; });
		var fields = function () {
			var d = {};
			['frequency', 'weekday', 'time', 'emails', 'min_sev'].forEach(function (k) { d[k] = schedForm.elements[k].value; });
			if (schedForm.elements.always.checked) { d.always = '1'; }
			return d;
		};
		var busy = function (btn, on, text) {
			btn.disabled = on;
			if (text) { btn.dataset.label = btn.dataset.label || btn.textContent; btn.textContent = text; }
			if (!on && btn.dataset.label) { btn.textContent = btn.dataset.label; }
		};
		schedForm.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = schedForm.querySelector('button[type=submit]');
			busy(btn, true, 'กำลังบันทึก…');
			post('save_schedule', fields()).then(function (res) {
				busy(btn, false);
				return tell(res.message).then(function () { window.location.reload(); });
			}).catch(function (err) {
				busy(btn, false);
				tell(err.message, false);
			});
		});
		$('ss-test-mail').addEventListener('click', function () {
			var btn = this;
			busy(btn, true, 'กำลังส่ง…');
			schedMsg.textContent = '';
			post('test_mail', fields()).then(function (res) {
				busy(btn, false);
				tell(res.message);
			}).catch(function (err) {
				busy(btn, false);
				tell(err.message, false);
			});
		});
	}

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
