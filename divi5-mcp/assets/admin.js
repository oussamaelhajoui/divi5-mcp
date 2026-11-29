/* Settings > Divi 5 MCP: tabs, the app chooser and copy buttons. Without this script every section is simply shown. */
(function () {
	'use strict';
	var root = document.querySelector('.d5m');
	if (!root) {
		return;
	}
	root.classList.add('d5m-js');

	function remember(key, value) {
		try {
			window.sessionStorage.setItem(key, value);
		} catch (e) {}
	}
	function recall(key) {
		try {
			return window.sessionStorage.getItem(key);
		} catch (e) {
			return null;
		}
	}

	// Tabs
	var links = Array.prototype.slice.call(root.querySelectorAll('[data-d5m-tab]'));
	var panels = Array.prototype.slice.call(root.querySelectorAll('.d5m-panel'));
	// The panels lose their ids, so the browser has no anchor to jump to when the address names a tab.
	panels.forEach(function (panel) {
		panel.setAttribute('data-d5m-panel', panel.id.replace('d5m-', ''));
		panel.removeAttribute('id');
	});
	function show(id) {
		var found = false;
		panels.forEach(function (panel) {
			var on = panel.getAttribute('data-d5m-panel') === id;
			panel.classList.toggle('is-active', on);
			found = found || on;
		});
		if (!found) {
			return false;
		}
		links.forEach(function (link) {
			var on = link.getAttribute('data-d5m-tab') === id;
			link.classList.toggle('is-active', on);
			if (on) {
				link.setAttribute('aria-current', 'page');
			} else {
				link.removeAttribute('aria-current');
			}
		});
		remember('d5mTab', id);
		return true;
	}
	links.forEach(function (link) {
		link.addEventListener('click', function (event) {
			event.preventDefault();
			var id = link.getAttribute('data-d5m-tab');
			show(id);
			if (window.history && window.history.replaceState) {
				window.history.replaceState(null, '', '#d5m-' + id);
			}
		});
	});
	var query = window.location.search;
	var wanted = (window.location.hash || '').replace('#d5m-', '');
	if (!wanted && /[?&]log_(tool|user|outcome)=/.test(query)) {
		wanted = 'activity';
	} else if (!wanted && /[?&]divi5_mcp_update=/.test(query)) {
		wanted = 'system';
	} else if (!wanted && /[?&]divi5_mcp_(saved|refused)=/.test(query)) {
		wanted = 'groups';
	} else if (!wanted && /[?&]divi5_mcp_psi=/.test(query)) {
		wanted = 'plugins';
	} else if (!wanted && /[?&]divi5_mcp_oauth=/.test(query)) {
		wanted = 'connect';
	}
	if (!show(wanted) && !show(recall('d5mTab') || '')) {
		show('connect');
	}
	// A tab opened through its address must start at the top of the page, not at the panel.
	if (window.location.hash.indexOf('#d5m-') === 0) {
		window.scrollTo(0, 0);
		window.addEventListener('load', function () {
			window.scrollTo(0, 0);
		});
	}

	// App chooser inside "Connect an app"
	Array.prototype.slice.call(root.querySelectorAll('.d5m-apps')).forEach(function (group) {
		var apps = Array.prototype.slice.call(group.querySelectorAll('.d5m-app'));
		if (apps.length < 2) {
			return;
		}
		var bar = document.createElement('div');
		bar.className = 'd5m-app-tabs';
		bar.setAttribute('role', 'tablist');
		var buttons = apps.map(function (app, index) {
			var heading = app.querySelector('h3');
			var button = document.createElement('button');
			button.type = 'button';
			button.setAttribute('role', 'tab');
			button.textContent = heading ? heading.textContent : 'App ' + (index + 1);
			button.addEventListener('click', function () {
				pick(index);
			});
			bar.appendChild(button);
			return button;
		});
		function pick(index) {
			apps.forEach(function (app, i) {
				app.classList.toggle('is-active', i === index);
				buttons[i].classList.toggle('is-active', i === index);
				buttons[i].setAttribute('aria-selected', i === index ? 'true' : 'false');
			});
			remember('d5mApp', String(index));
		}
		group.parentNode.insertBefore(bar, group);
		var saved = parseInt(recall('d5mApp') || '0', 10);
		pick(saved >= 0 && saved < apps.length ? saved : 0);
	});

	// Copy buttons
	Array.prototype.slice.call(root.querySelectorAll('.d5m-cmd')).forEach(function (block) {
		var text = block.textContent;
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'd5m-copy';
		button.textContent = 'Copy';
		button.addEventListener('click', function () {
			var done = function () {
				button.textContent = 'Copied';
				window.setTimeout(function () {
					button.textContent = 'Copy';
				}, 1600);
			};
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(done, function () {});
				return;
			}
			var area = document.createElement('textarea');
			area.value = text;
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			try {
				document.execCommand('copy');
				done();
			} catch (e) {}
			document.body.removeChild(area);
		});
		block.appendChild(button);
	});
})();
