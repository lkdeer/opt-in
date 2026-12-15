/**
 * Opt-in 合规弹窗前端逻辑（原生 JS，无 jQuery 依赖）
 *
 * 严格 opt-in：
 * - 追踪脚本不再下发给前端 JS，仅在用户同意后的页面加载中由 PHP 输出。
 * - 用户点击后立即关闭弹窗，再异步刷新以应用服务端脚本状态，避免点击后长时间无反馈。
 * - 拒绝状态下不会加载追踪脚本；若此前为 accepted，刷新会立即停止加载。
 */

(function () {
	'use strict';

	var config = window.beOptIn || {};
	var cookieName = config.cookieName || 'beoptin_consent';
	var days = parseInt(config.days, 10) || 180;

	var dialog = document.getElementById('be-optin-dialog');
	if (!dialog) {
		return;
	}

	var acceptButton = dialog.querySelector('.be-optin-accept');
	var rejectButton = dialog.querySelector('.be-optin-reject');
	var settingsLink = document.getElementById('be-optin-settings-link');
	var isModal = dialog.classList.contains('be-optin-modal');

	function readCookie(name) {
		var parts = document.cookie ? document.cookie.split(';') : [];
		var prefix = name + '=';

		for (var i = 0; i < parts.length; i += 1) {
			var part = parts[i].trim();
			if (part.indexOf(prefix) === 0) {
				try {
					return decodeURIComponent(part.substring(prefix.length));
				} catch (error) {
					return part.substring(prefix.length);
				}
			}
		}

		return '';
	}

	function writeCookie(value) {
		var maxAge = days * 24 * 60 * 60;
		var secure = window.location.protocol === 'https:' ? '; Secure' : '';

		document.cookie = cookieName + '=' + encodeURIComponent(value) +
			'; Max-Age=' + maxAge +
			'; Path=/; SameSite=Lax' + secure;

		return readCookie() === value;
	}

	function setOpenState(open) {
		dialog.classList.toggle('is-open', open);
		dialog.setAttribute('aria-hidden', open ? 'false' : 'true');
		document.body.classList.toggle('be-optin-visible', open);
		document.body.classList.toggle('be-optin-open', open && isModal);
	}

	function openDialog() {
		setOpenState(true);
		if (isModal && acceptButton) {
			acceptButton.focus();
		}
	}

	function closeDialog() {
		setOpenState(false);
	}

	function choose(value, fallbackUrl) {
		var previous = readCookie() || config.current || '';
		var written = writeCookie(value);
		var needsReload = value === 'accepted' || previous === 'accepted';
		var reloaded = false;

		function reloadOnce() {
			if (reloaded) {
				return;
			}
			reloaded = true;
			window.location.reload();
		}

		config.current = value;
		closeDialog();

		var dispatched = false;
		if (written && typeof document.dispatchEvent === 'function' && typeof window.CustomEvent === 'function') {
			var action = (previous && previous !== value) ? 'change' : (value === 'accepted' ? 'accept' : 'reject');
			dispatched = true;
			document.dispatchEvent(new CustomEvent('beOptInConsentChanged', {
				detail: {
					action: action,
					consent: value,
					previous: previous,
					consent_scope: value === 'accepted' ? (config.auditScopes || ['analytics', 'marketing']) : [],
					version: config.auditVersion || '',
					onComplete: function () {
						if (needsReload) {
							window.setTimeout(reloadOnce, 50);
						}
					}
				}
			}));
		}

		if (!written) {
			if (fallbackUrl) {
				window.location.href = fallbackUrl;
			}
			return;
		}

		if (needsReload && !dispatched) {
			window.setTimeout(reloadOnce, 500);
		}

		if (needsReload) {
			window.setTimeout(reloadOnce, 1500);
		}
	}

	function bindChoice(button, value) {
		if (!button) {
			return;
		}

		button.addEventListener('click', function (event) {
			if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (typeof event.button === 'number' && event.button !== 0)) {
				return;
			}

			event.preventDefault();
			choose(value, button.href);
		});
	}

	function init() {
		var current = readCookie() || config.current || '';
		var preview = parseInt(config.preview, 10) || 0;

		if (!current || preview) {
			openDialog();
		} else {
			closeDialog();
		}

		bindChoice(acceptButton, 'accepted');
		bindChoice(rejectButton, 'rejected');

		if (settingsLink) {
			settingsLink.addEventListener('click', function (event) {
				event.preventDefault();
				openDialog();
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
