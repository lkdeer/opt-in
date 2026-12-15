/**
 * Cookie Opt-in 同意记录审计埋点
 *
 * 监听 opt-in.js 发出的 beOptInConsentChanged 事件，
 * 将非必要 Cookie 选择发送到 REST 接口。
 * 不读取、修改原有 Cookie 许可读写逻辑。
 */

(function () {
	'use strict';

	var config = window.beOptIn || {};

	function randomId() {
		var bytes = new Uint8Array(16);
		if (window.crypto && window.crypto.getRandomValues) {
			window.crypto.getRandomValues(bytes);
		} else {
			for (var i = 0; i < bytes.length; i += 1) {
				bytes[i] = Math.floor(Math.random() * 256);
			}
		}
		return Array.prototype.map.call(bytes, function (byte) {
			return ('0' + byte.toString(16)).slice(-2);
		}).join('');
	}

	function setVisitorCookie(id) {
		var secure = window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = 'beoptin_visitor_id=' + encodeURIComponent(id) +
			'; Max-Age=' + (365 * 24 * 60 * 60) +
			'; Path=/; SameSite=Lax' + secure;
	}

	function getVisitorId() {
		var id = '';
		try {
			id = window.localStorage.getItem('beoptin_visitor_id') || '';
		} catch (error) {
			id = '';
		}

		if (!id) {
			var parts = document.cookie ? document.cookie.split(';') : [];
			for (var i = 0; i < parts.length; i += 1) {
				var part = parts[i].trim();
				if (part.indexOf('beoptin_visitor_id=') === 0) {
					id = decodeURIComponent(part.substring('beoptin_visitor_id='.length));
					break;
				}
			}
		}

		if (!id) {
			id = randomId();
			try {
				window.localStorage.setItem('beoptin_visitor_id', id);
			} catch (error) {
				// 存储不可用时仍写入 Cookie。
			}
		}

		setVisitorCookie(id);
		return id;
	}

	function send(payload, done) {
		if (!config.auditRestUrl || !config.auditNonce) {
			done();
			return;
		}

		var body = JSON.stringify({
			visitor_id: getVisitorId(),
			action: payload.action || 'change',
			consent: payload.consent || '',
			consent_scope: payload.consent_scope || [],
			version: payload.version || config.auditVersion || '',
			previous: payload.previous || '',
			nonce: config.auditNonce
		});

		if (window.fetch) {
			window.fetch(config.auditRestUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.auditNonce
				},
				body: body,
				keepalive: true
			}).then(done, done);
			return;
		}

		if (navigator.sendBeacon) {
			var blob = new Blob([body], { type: 'application/json' });
			navigator.sendBeacon(config.auditRestUrl, blob);
			window.setTimeout(done, 100);
			return;
		}

		window.setTimeout(done, 0);
	}

	document.addEventListener('beOptInConsentChanged', function (event) {
		var detail = event.detail || {};

		send(detail, function () {
			if (typeof detail.onComplete === 'function') {
				detail.onComplete();
			}
		});
	});
})();
