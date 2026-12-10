(function () {
	'use strict';
	const SWIPE_DISTANCE = 50;

	function button(className, label, symbol) {
		const element = document.createElement('button');
		element.type = 'button';
		element.className = className;
		element.setAttribute('aria-label', label);
		const icon = document.createElement('span');
		icon.setAttribute('aria-hidden', 'true');
		icon.textContent = symbol;
		element.append(icon);
		return element;
	}

	function format(template, first, second) {
		return template.replace('%1$s', first).replace('%2$s', second);
	}

	// Without native modal dialogs the thumbnails stay plain links to the web-size image.
	function initialize(grid) {
		if (grid.dataset.galleryReady || typeof HTMLDialogElement !== 'function' || typeof HTMLDialogElement.prototype.showModal !== 'function') return;
		const links = Array.from(grid.querySelectorAll('a.js-tools-galleries__photo'));
		let messages;
		try {
			messages = JSON.parse(grid.dataset.messages || '');
		} catch (error) {
			return;
		}
		if (!links.length || !messages) return;
		grid.dataset.galleryReady = 'true';
		const total = Number(grid.dataset.total) || links.length;
		const locale = document.documentElement.lang || undefined;
		let current = 0;

		const dialog = document.createElement('dialog');
		dialog.className = 'js-tools-galleries__lightbox';
		dialog.setAttribute('aria-label', messages.dialog);
		const toolbar = document.createElement('div');
		toolbar.className = 'js-tools-galleries__toolbar';
		const counter = document.createElement('p');
		counter.className = 'js-tools-galleries__counter';
		counter.setAttribute('aria-live', 'polite');
		const download = document.createElement('a');
		download.className = 'js-tools-galleries__download';
		download.setAttribute('download', '');
		download.textContent = messages.download;
		const close = button('js-tools-galleries__close', messages.close, '×');
		toolbar.append(counter, download, close);
		const stage = document.createElement('figure');
		stage.className = 'js-tools-galleries__stage';
		const image = document.createElement('img');
		image.decoding = 'async';
		const failure = document.createElement('p');
		failure.className = 'js-tools-galleries__failure';
		failure.setAttribute('role', 'alert');
		failure.hidden = true;
		const previous = button('js-tools-galleries__previous', messages.previous, '‹');
		const next = button('js-tools-galleries__next', messages.next, '›');
		stage.append(image, failure, previous, next);
		dialog.append(toolbar, stage);
		grid.after(dialog);

		function show(index) {
			if (index < 0 || index >= links.length) return;
			current = index;
			const link = links[index];
			const thumbnail = link.querySelector('img');
			failure.hidden = true;
			image.hidden = false;
			image.removeAttribute('src');
			image.width = Number(link.dataset.width) || 0;
			image.height = Number(link.dataset.height) || 0;
			image.alt = thumbnail ? thumbnail.alt : '';
			image.src = link.href;
			download.href = link.dataset.download || link.href;
			counter.textContent = format(messages.counter, Number(link.dataset.position).toLocaleString(locale), total.toLocaleString(locale));
			previous.disabled = index === 0;
			next.disabled = index === links.length - 1;
			if (document.activeElement instanceof HTMLButtonElement && document.activeElement.disabled) close.focus();
			// Warm only the HTTP cache; no image data is copied into storage APIs.
			if (index + 1 < links.length) new Image().src = links[index + 1].href;
		}

		image.addEventListener('load', function () { failure.hidden = true; });
		image.addEventListener('error', function () {
			if (!image.getAttribute('src')) return;
			image.hidden = true;
			failure.textContent = messages.error;
			failure.hidden = false;
		});
		previous.addEventListener('click', function () { show(current - 1); });
		next.addEventListener('click', function () { show(current + 1); });
		// The browser restores focus to the opening thumbnail inside close(); refocus the one now shown.
		function closeViewer() {
			dialog.close();
			links[current].focus();
		}
		close.addEventListener('click', closeViewer);
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog || event.target === stage) closeViewer();
		});
		dialog.addEventListener('cancel', function (event) {
			event.preventDefault();
			closeViewer();
		});
		dialog.addEventListener('keydown', function (event) {
			if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
			if (event.key === 'ArrowLeft') { event.preventDefault(); show(current - 1); }
			if (event.key === 'ArrowRight') { event.preventDefault(); show(current + 1); }
		});
		dialog.addEventListener('close', function () { image.removeAttribute('src'); });

		let touch = null;
		stage.addEventListener('touchstart', function (event) {
			touch = event.touches.length === 1 ? {x: event.touches[0].clientX, y: event.touches[0].clientY} : null;
		}, {passive: true});
		stage.addEventListener('touchend', function (event) {
			if (!touch || event.changedTouches.length !== 1) return;
			const dx = event.changedTouches[0].clientX - touch.x;
			const dy = event.changedTouches[0].clientY - touch.y;
			touch = null;
			if (Math.abs(dx) < SWIPE_DISTANCE || Math.abs(dx) < Math.abs(dy) * 1.5) return;
			show(dx < 0 ? current + 1 : current - 1);
		}, {passive: true});

		links.forEach(function (link, index) {
			link.addEventListener('click', function (event) {
				// Modified clicks keep native behaviour (new tab, save link).
				if (event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
				event.preventDefault();
				show(index);
				dialog.showModal();
				close.focus();
			});
		});
	}

	function start() {
		document.querySelectorAll('[data-js-tools-gallery]').forEach(initialize);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
