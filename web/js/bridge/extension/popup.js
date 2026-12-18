'use strict';

var $ = document.getElementById.bind(document);

// Load saved config
chrome.storage.local.get(['bridgeUrl', 'bridgeToken'], function (data) {
	$('bridgeUrl').value = data.bridgeUrl || '';
	$('bridgeToken').value = data.bridgeToken || '';
});

// Save & test
$('saveBtn').addEventListener('click', function () {
	var url = $('bridgeUrl').value.trim().replace(/\/+$/, '');
	var token = $('bridgeToken').value.trim();
	if (!url || !token) {
		showMsg('configMsg', 'err', 'URL and token are required');
		return;
	}
	chrome.storage.local.set({ bridgeUrl: url, bridgeToken: token }, function () {
		chrome.runtime.sendMessage(
			{ type: 'test_connection', bridgeUrl: url, bridgeToken: token },
			function (result) {
				if (result && result.ok) {
					showMsg('configMsg', 'ok', 'Connected');
				} else {
					showMsg('configMsg', 'err', 'Failed: ' + (result && result.error || 'unknown'));
				}
			}
		);
	});
});

// Fetch public key
$('fetchKeyBtn').addEventListener('click', function () {
	var url = $('bridgeUrl').value.trim().replace(/\/+$/, '');
	if (!url) { showMsg('configMsg', 'err', 'Enter bridge URL first'); return; }
	chrome.runtime.sendMessage(
		{ type: 'qbridge_fetch_public_key', bridgeUrl: url },
		function (result) {
			if (result && result.ok) {
				showMsg('configMsg', 'ok', 'Key fetched (' + result.algorithm + ')');
			} else {
				showMsg('configMsg', 'err', 'Key fetch failed');
			}
		}
	);
});

// Fetch playbook
$('fetchPlaybookBtn').addEventListener('click', function () {
	var url = $('bridgeUrl').value.trim().replace(/\/+$/, '');
	var token = $('bridgeToken').value.trim();
	if (!url || !token) { showMsg('configMsg', 'err', 'Enter URL and token'); return; }
	chrome.runtime.sendMessage(
		{ type: 'qbridge_fetch_playbook', bridgeUrl: url, bridgeToken: token },
		function (result) {
			if (result && result.ok && result.playbook) {
				showMsg('configMsg', 'ok', 'Playbook installed: '
					+ result.playbook.key + ' v' + result.playbook.version);
				renderPlaybook(result.playbook);
			} else {
				showMsg('configMsg', 'err', 'Playbook fetch/verify failed');
			}
		}
	);
});

// Clear log
$('clearLogBtn').addEventListener('click', function () {
	chrome.runtime.sendMessage({ type: 'clear_log' }, function () {
		$('log-container').innerHTML = '<em style="color:#999">Log cleared</em>';
	});
});

// Status polling
function refresh() {
	chrome.runtime.sendMessage({ type: 'get_status' }, function (status) {
		if (!status) return;
		var list = $('adapterList');
		var adapters = status.adapters || {};
		var keys = Object.keys(adapters);
		if (!keys.length) {
			list.innerHTML = '<em style="color:#999">None active — open a messaging site</em>';
		} else {
			list.innerHTML = keys.map(function (tabId) {
				var a = adapters[tabId];
				return '<div class="row">'
					+ '<span class="status ok"></span>'
					+ '<span class="label">' + esc(a.host || a.platform) + '</span>'
					+ '<span class="mono">tab ' + tabId + '</span>'
					+ '</div>';
			}).join('');
		}
	});

	chrome.runtime.sendMessage({ type: 'get_log', limit: 20 }, function (data) {
		if (!data || !data.entries) return;
		var container = $('log-container');
		if (!data.entries.length) {
			container.innerHTML = '<em style="color:#999">No events yet</em>';
			return;
		}
		container.innerHTML = data.entries.map(function (e) {
			var time = new Date(e.receivedAt).toLocaleTimeString();
			var evt = e.event || e.type || '';
			var detail = e.identifier || e.host || '';
			return '<div class="log-entry">'
				+ '<span class="time">' + time + '</span> '
				+ '<span class="event">' + esc(evt) + '</span> '
				+ '<span class="mono">' + esc(detail) + '</span>'
				+ '</div>';
		}).join('');
	});

	chrome.runtime.sendMessage({ type: 'qbridge_get_playbook' }, function (data) {
		if (data && data.playbook) {
			renderPlaybook(data.playbook);
		}
	});
}

function renderPlaybook(pb) {
	$('playbookInfo').innerHTML =
		'<div class="row"><strong>' + esc(pb.key) + '</strong> v' + pb.version + '</div>'
		+ '<div class="mono">Handlers: ' + (pb.handlers || []).join(', ') + '</div>'
		+ '<div class="mono">Languages: ' + (pb.languages || []).join(', ') + '</div>';
}

function showMsg(id, type, text) {
	$(id).innerHTML = '<div class="msg ' + type + '">' + esc(text) + '</div>';
}

function esc(s) {
	var d = document.createElement('div');
	d.textContent = s || '';
	return d.innerHTML;
}

refresh();
