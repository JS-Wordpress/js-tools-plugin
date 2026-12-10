(function () {
	'use strict';
	function initialize(form) {
		if (form.dataset.contactReady) return;
		const fields = form.querySelector('fieldset');
		const button = form.querySelector('button[type="submit"]');
		const feedback = form.querySelector('[data-feedback]');
		const messages = JSON.parse(form.dataset.messages);
		const endpoint = new URL(form.dataset.endpoint, location.href);
		if (!fields || !button || !feedback || endpoint.origin !== location.origin) return;
		form.dataset.contactReady = 'true';
		let sending = false;
		let uncertain = false;
		let blocked = false;
		let pending = null;
		function notify(message, error) {
			feedback.setAttribute('role', error ? 'alert' : 'status');
			feedback.textContent = message;
			feedback.hidden = false;
		}
		if (typeof crypto.randomUUID !== 'function') {
			notify(messages.secure, true);
			return;
		}
		let submissionId = crypto.randomUUID();
		button.disabled = false;
		form.addEventListener('input', function (event) {
			if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLSelectElement) event.target.setCustomValidity('');
		});
		window.addEventListener('beforeunload', function (event) {
			if (sending || uncertain) { event.preventDefault(); event.returnValue = ''; }
		});
		form.addEventListener('submit', async function (event) {
			event.preventDefault();
			if (sending || blocked) return;
			if (!uncertain) {
				const answers = {};
				for (const input of form.querySelectorAll('[data-answer]')) {
					answers[input.name] = input.type === 'checkbox' ? input.checked : input.value.trim();
					const limit = Number(input.dataset.limit || 0);
					input.setCustomValidity(limit && Array.from(input.value.trim()).length > limit ? messages.limits : '');
				}
				pending = {versionId: Number(form.dataset.version), answers, website: form.querySelector('[data-honeypot]').value, submissionId};
				if (!form.reportValidity()) return;
			}
			sending = true;
			fields.disabled = true;
			button.disabled = true;
			button.textContent = messages.sending;
			feedback.hidden = true;
			try {
				// Retries are explicit and retain this exact payload/key until receipt is confirmed.
				const response = await fetch(endpoint.href, {
					method: 'POST', credentials: 'omit', cache: 'no-store',
					headers: {'Content-Type': 'application/json', Accept: 'application/json'},
					body: JSON.stringify(pending)
				});
				const data = await response.json().catch(function () { return null; });
				if (response.ok && data && data.received === true) {
					form.reset();
					submissionId = crypto.randomUUID();
					pending = null;
					uncertain = false;
					notify(messages.received, false);
				} else if ([400, 413, 429].includes(response.status)) {
					if (uncertain) {
						notify(messages.uncertain, true);
					} else {
						pending = null;
						notify(data && typeof data.message === 'string' ? data.message : messages.invalid, true);
					}
				} else if (response.status === 409) {
					blocked = true;
					uncertain = false;
					notify(messages.conflict, true);
				} else {
					uncertain = true;
					notify(messages.uncertain, true);
				}
			} catch (_) {
				uncertain = true;
				notify(messages.uncertain, true);
			} finally {
				sending = false;
				fields.disabled = uncertain;
				button.disabled = blocked;
				button.textContent = uncertain ? messages.check : messages.send;
			}
		});
	}
	function start() { document.querySelectorAll('form[data-js-tools-contact]').forEach(initialize); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once: true});
	else start();
})();
