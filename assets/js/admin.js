/**
 * Opt-in 后台设置页辅助脚本
 * - 初始化 WordPress 取色器
 * - 一键清除当前管理员浏览器中的测试 Cookie
 */

(function ($) {
	'use strict';

	$(function () {
		$('.be-opt-in-color').wpColorPicker();

		$('#be-opt-in-clear-cookie').on('click', function () {
			var cookieName = (window.beOptInAdmin && beOptInAdmin.cookieName) || 'beoptin_consent';
			var secure = window.location.protocol === 'https:' ? '; Secure' : '';

			document.cookie = cookieName + '=; Max-Age=0; Path=/; SameSite=Lax' + secure;

			var message = (window.beOptInAdmin && beOptInAdmin.cleared) || '已清除当前浏览器测试 Cookie。';
			$('#be-opt-in-clear-cookie-result').text(message);
		});
	});
})(jQuery);
