/**
 * 邮件表单 Opt-in 勾选框自动注入
 * 只处理包含联系表单常见结构；已有 consent 字段时跳过，避免重复。
 */

(function () {
	'use strict';

	var config = window.beoptinContact || {};
	if (parseInt(config.skipInject, 10)) {
		return;
	}

	function makeCheckbox(className, name, text, required, id) {
		var wrap = document.createElement('div');
		wrap.className = 'item item-' + className;

		var label = document.createElement('label');
		label.className = className === 'consent' ? 'consent-caption' : 'subscribe-caption';
		label.setAttribute('for', id);

		var input = document.createElement('input');
		input.type = 'checkbox';
		input.id = id;
		input.className = className;
		input.name = name;
		input.value = '1';
		if (required) {
			input.required = true;
		}

		var span = document.createElement('span');
		span.appendChild(document.createTextNode(text + ' '));

		var link = document.createElement('a');
		link.href = config.policyUrl || '#';
		link.textContent = config.policyText || '隐私及Cookie政策';
		span.appendChild(link);

		label.appendChild(input);
		label.appendChild(span);
		wrap.appendChild(label);

		return wrap;
	}

	function inject(form) {
		if (!form || form.querySelector('input.consent')) {
			return;
		}

		var submit = form.querySelector('.item-submit, button[type="submit"], input[type="submit"], button.submit');
		var consent = makeCheckbox('consent', 'consent', config.consentText || '我已阅读并同意', true, 'beoptin-consent');
		var subscribe = makeCheckbox('subscribe', 'subscribe', config.subscribeText || '我已阅读并同意接收营销邮件，并同意', false, 'beoptin-subscribe');

		if (submit && submit.parentNode) {
			submit.parentNode.insertBefore(consent, submit);
			submit.parentNode.insertBefore(subscribe, submit);
		} else {
			form.appendChild(consent);
			form.appendChild(subscribe);
		}
	}

	function init() {
		var forms = document.querySelectorAll('#be-contact-form form, form.contact-form, form.be-contact-form');
		for (var i = 0; i < forms.length; i += 1) {
			inject(forms[i]);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		window.setTimeout(init, 100);
	}
})();
