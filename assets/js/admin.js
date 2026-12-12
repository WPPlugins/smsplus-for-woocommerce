/* global ewaSmsPlusAdmin */
(function () {
	'use strict';

	const admin = document.querySelector('.ewa-smsplus-admin');
	if (!admin || typeof ewaSmsPlusAdmin === 'undefined') {
		return;
	}

	const config = ewaSmsPlusAdmin;
	const allowedFields = new Set(['phone', 'message', 'order_id']);
	const connectionChecks = new Map();
	const getKeyInput = (key) => admin.querySelector('#ewa_smsplus_' + key);
	const periodPicker = admin.querySelector('[data-ewa-period-picker]');
	if (periodPicker) {
		periodPicker.hidden = false;
		admin.querySelector('[data-ewa-period-fallback]').hidden = true;
		periodPicker.querySelector('select').addEventListener('change', (event) => {
			window.location.assign(event.target.value);
		});
	}

	// Native settings render each controller before its dependent rows.
	const dependencies = [];
	const controllers = new Set();
	for (const field of admin.querySelectorAll('[data-ewa-depends-on]')) {
		const source = admin.querySelector('#' + field.dataset.ewaDependsOn);
		const row = field.closest('[data-ewa-row]') ?? field.closest('tr');
		if (source && row) {
			dependencies.push({ field, row, source, values: field.dataset.ewaShowFor.split(' ') });
			controllers.add(source);
		}
	}

	function updateFieldVisibility() {
		for (const { field, row, source, values } of dependencies) {
			const value = source.type === 'checkbox' ? (source.checked ? 'checked' : '') : source.value;
			const visible = !source.disabled && values.includes(value);
			row.hidden = !visible;
			field.disabled = !visible || field.dataset.ewaLocked === '1';
		}
	}

	for (const source of controllers) {
		source.addEventListener('change', updateFieldVisibility);
	}
	updateFieldVisibility();

	for (const actionBox of admin.querySelectorAll('[data-ewa-action]')) {
		const action = actionBox.dataset.ewaAction;
		const nonce = Object.prototype.hasOwnProperty.call(config.nonces, action) ? config.nonces[action] : '';
		const button = actionBox.querySelector('[data-ewa-submit]');
		const result = actionBox.querySelector('[data-ewa-result]');
		const refresh = actionBox.querySelector('[data-ewa-refresh]');
		if (!nonce || !button || !result) {
			continue;
		}

		for (const input of actionBox.querySelectorAll('input[data-ewa-field]')) {
			input.addEventListener('keydown', (event) => {
				if (event.key === 'Enter' && !event.isComposing) {
					event.preventDefault();
					button.click();
				}
			});
		}

		button.addEventListener('click', async () => {
			if (button.disabled || (actionBox.dataset.ewaConfirm && !window.confirm(actionBox.dataset.ewaConfirm))) {
				return;
			}

			const body = new URLSearchParams({ action, nonce });
			for (const field of actionBox.querySelectorAll('[data-ewa-field]')) {
				if (allowedFields.has(field.dataset.ewaField)) {
					body.set(field.dataset.ewaField, field.value);
				}
			}
			const keyMode = action === 'ewa_smsplus_test_connection'
				? actionBox.querySelector('[data-ewa-field="key_mode"]')?.value : undefined;
			const keyName = keyMode === 'live' ? 'api_key' : 'test_api_key';
			const draft = keyMode ? (getKeyInput(keyName)?.value ?? '').trim() : '';
			if (keyMode) {
				body.set('key_mode', keyMode);
				if (draft) {
					body.set('connection_key', draft);
				}
				connectionChecks.delete(keyName);
			}

			button.disabled = true;
			if (refresh) {
				refresh.hidden = true;
			}
			result.setAttribute('aria-busy', 'true');
			result.textContent = '';
			try {
				const response = await fetch(config.ajaxUrl, {
					method: 'POST',
					mode: 'same-origin',
					credentials: 'same-origin',
					body,
				});
				const payload = await response.json();
				if (typeof payload?.success !== 'boolean' || typeof payload.data?.message !== 'string') {
					throw new Error('Invalid response');
				}

				const details = Array.isArray(payload.data.details)
					? payload.data.details.filter((detail) => typeof detail === 'string')
					: [];
				result.textContent = [payload.data.message, ...details].join('\n');
				result.dataset.ewaStatus = payload.success ? 'success' : 'error';
				if (keyMode && payload.success) {
					connectionChecks.set(keyName, draft);
				}
				if (refresh && payload.success) {
					refresh.hidden = false;
				}
			} catch {
				result.textContent = config.strings.requestFailed;
				result.dataset.ewaStatus = 'error';
			} finally {
				button.disabled = false;
				result.setAttribute('aria-busy', 'false');
			}
		});
	}

	// The test-mode switch recolors its banner before the form is saved.
	const testMode = admin.querySelector('#ewa_smsplus_dry_run');
	const banner = admin.querySelector('[data-ewa-mode]');
	if (testMode && banner) {
		testMode.addEventListener('change', () => {
			banner.dataset.ewaMode = testMode.checked ? 'test' : 'live';
		});
	}

	// Pickup: the non-working-day settings show only while their switch is on, and stay visible without JavaScript.
	const skipToggle = admin.querySelector('[data-ewa-skip-toggle]');
	const skipPanel = admin.querySelector('[data-ewa-skip-panel]');
	if (skipToggle && skipPanel && typeof skipToggle.addEventListener === 'function') {
		const syncSkipPanel = () => {
			skipPanel.hidden = !skipToggle.checked;
		};
		skipToggle.addEventListener('change', syncSkipPanel);
		syncSkipPanel();
	}

	// Pickup repeats: the switch inside a summary must not open or close the row. The click never reaches the
	// summary's own toggle behaviour, while the checkbox itself still changes normally.
	for (const repeatSwitch of admin.querySelectorAll('[data-ewa-repeat-switch]')) {
		if (typeof repeatSwitch.addEventListener !== 'function') {
			continue;
		}
		repeatSwitch.addEventListener('click', (event) => event.stopPropagation?.());
		repeatSwitch.addEventListener('keydown', (event) => event.stopPropagation?.());
	}

	// Match TemplateRenderer's supported keys without recursively expanding values.
	const placeholders = /\{(order_number|order_status|items|tracking_number|courier_name|customer_name|first_name|site_name|total|days_waiting|pickup_location)\}/g;
	const parser = new DOMParser();
	const entityCache = new Map();
	const example = config.previewContext ?? {};

	function plainText(text) {
		const withoutTags = stripTags(text);
		const decoded = withoutTags.replace(/&(?:#[xX][a-f0-9]+|#[0-9]+|[a-z][a-z0-9]+);/gi, (entity) => {
			if (!entityCache.has(entity)) {
				// Parse one syntactically valid entity at a time, never a markup fragment.
				entityCache.set(entity, parser.parseFromString(entity, 'text/html').body.textContent);
			}
			return entityCache.get(entity);
		});
		return stripTags(decoded);
	}

	function stripTags(text) {
		return text
			.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, '')
			.replace(/<!--[\s\S]*?(?:-->|$)|<\/?[a-z!?](?:[^>"']|"[^"]*"|'[^']*')*>/gi, '')
			.replace(/^[ \t\n\r\u0000\u000b]+|[ \t\n\r\u0000\u000b]+$/g, '');
	}

	const latin = {
		'й': 'y', 'ѝ': 'i',
		а: 'a', б: 'b', в: 'v', г: 'g', д: 'd', е: 'e', ж: 'zh', з: 'z',
		и: 'i', й: 'y', к: 'k', л: 'l', м: 'm', н: 'n', о: 'o', п: 'p',
		р: 'r', с: 's', т: 't', у: 'u', ф: 'f', х: 'h', ц: 'ts', ч: 'ch',
		ш: 'sh', щ: 'sht', ъ: 'u', ь: 'y', ю: 'yu', я: 'ya', ѝ: 'i', '№': 'No',
		'„': '"', '“': '"', '”': '"', '‘': "'", '’': "'", '–': '-', '—': '-',
	};
	const protectedTokens = /(\b(?:https?:\/\/|www\.)[^\s<>]+|\{[\p{L}_][\p{L}\p{M}\p{N}_]*\})|([и][\u0300\u0306]|[а-яѝ№„“”‘’–—])/giu;

	function toLatin(text) {
		return text.replace(protectedTokens, (matched, protectedToken, letter) => {
			if (protectedToken) {
				return protectedToken;
			}
			const lowerCase = letter.toLowerCase();
			const value = latin[lowerCase];
			if (!value) {
				return matched;
			}
			return letter === lowerCase ? value : value[0].toUpperCase() + value.slice(1);
		});
	}

	// Mirror SegmentCounter's alphabet and preserve multi-unit characters at boundaries.
	const gsmBasic = new Set('@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà\n\r');
	const gsmExtension = new Set('^{}\\[~]|€\f');

	function analyze(text) {
		const characters = [...text];
		const isGsm = characters.every((character) => gsmBasic.has(character) || gsmExtension.has(character));
		const widths = characters.map((character) => isGsm ? (gsmExtension.has(character) ? 2 : 1) : character.length);
		const length = widths.reduce((total, width) => total + width, 0);
		let totalSegments = length === 0 ? 0 : 1;
		if (length > (isGsm ? 160 : 70)) {
			const limit = isGsm ? 153 : 67;
			let used = 0;
			for (const width of widths) {
				if (used + width > limit) {
					totalSegments++;
					used = 0;
				}
				used += width;
			}
		}

		return { characters: length, encoding: isGsm ? 'GSM-7' : 'UCS-2', segments: totalSegments };
	}

	const strings = config.strings ?? {};
	const transliterate = admin.querySelector('#ewa_smsplus_transliterate_latin');
	const isTransliterating = () => transliterate ? Boolean(transliterate.checked) : (admin.dataset?.ewaTransliterate === '1' || Boolean(config.transliterate));
	const canListen = (target) => target && typeof target.addEventListener === 'function';

	// Dirty state, shared by every editing feature below.
	const saveBar = admin.querySelector('[data-ewa-savebar]');
	let dirty = false;
	let submitting = false;
	function markDirty() {
		if (!saveBar || dirty) {
			return;
		}
		dirty = true;
		saveBar.classList.add('is-dirty');
	}

	// Insert-field menus that are open right now.
	const openMenus = new Set();
	function closeMenus(except = null) {
		for (const menu of openMenus) {
			if (menu !== except) {
				menu.close();
			}
		}
	}

	function wireMenu(group, editor) {
		const button = group.querySelector('[data-ewa-menu-button]');
		const menu = group.querySelector('[data-ewa-menu]');
		const items = [...group.querySelectorAll('[data-ewa-placeholder]')];

		const state = {
			close() {
				if (menu && button) {
					menu.hidden = true;
					button.setAttribute('aria-expanded', 'false');
				}
				openMenus.delete(state);
			},
			open() {
				closeMenus(state);
				menu.hidden = false;
				button.setAttribute('aria-expanded', 'true');
				openMenus.add(state);
				items[0]?.focus();
			},
		};
		const insert = (value) => {
			editor.setRangeText(value, editor.selectionStart, editor.selectionEnd, 'end');
			editor.focus();
			editor.dispatchEvent(new Event('input', { bubbles: true }));
			editor.dispatchEvent(new Event('change', { bubbles: true }));
		};
		for (const item of items) {
			item.addEventListener('click', () => {
				insert(item.dataset.ewaPlaceholder);
				state.close();
			});
		}
		if (!button || !menu) {
			return;
		}

		button.hidden = false;
		menu.hidden = true;
		button.addEventListener('click', (event) => {
			event.stopPropagation?.();
			if (menu.hidden) {
				state.open();
			} else {
				state.close();
			}
		});
		button.addEventListener('keydown', (event) => {
			if (event.key === 'ArrowDown' && menu.hidden) {
				event.preventDefault();
				state.open();
			}
		});
		menu.addEventListener('keydown', (event) => {
			const index = items.indexOf(event.target);
			const move = (next) => {
				event.preventDefault();
				items[(next + items.length) % items.length]?.focus();
			};
			if (event.key === 'ArrowDown') {
				move(index + 1);
			} else if (event.key === 'ArrowUp') {
				move(index - 1);
			} else if (event.key === 'Home') {
				move(0);
			} else if (event.key === 'End') {
				move(items.length - 1);
			} else if (event.key === 'Escape') {
				event.preventDefault();
				state.close();
				button.focus();
			} else if (event.key === 'Tab') {
				state.close();
			}
		});
	}

	// The row of a notification mirrors its message: preview text and SMS count.
	function syncRow(group, text, measures) {
		const row = typeof group.closest === 'function' ? group.closest('[data-ewa-item]') : null;
		if (!row) {
			return;
		}
		const preview = row.querySelector('[data-ewa-item-preview]');
		const count = row.querySelector('[data-ewa-item-count]');
		if (preview) {
			preview.textContent = text;
			preview.title = text;
		}
		if (count) {
			count.textContent = (strings.segmentCount ?? '{segments} SMS').replace('{segments}', String(measures.segments));
			count.dataset.tone = measures.segments > 1 ? 'warn' : 'ok';
		}
	}

	function refresh({ group, editor, preview, segments }) {
		let text = plainText(editor.value)
			.replace(placeholders, (token, key) => {
				const value = key === 'order_status' && group.dataset.ewaOrderStatus ? group.dataset.ewaOrderStatus : example[key];
				return typeof value === 'string' || typeof value === 'number' ? plainText(String(value)) : '';
			})
			.replace(/[ \t  ᠎ -   　]+/g, ' ')
			.replace(/^ +| +(?=\r?$)/gm, '');
		if (isTransliterating()) {
			text = toLatin(text);
		}

		const measures = analyze(text);
		preview.textContent = text;
		segments.textContent = config.strings.segmentSummary.replace(/\{(characters|encoding|segments)\}/g,
			(token, key) => String(measures[key]));
		segments.dataset.tone = measures.segments > 1 ? 'warn' : 'ok';
		syncRow(group, isTransliterating() ? toLatin(editor.value) : editor.value, measures);
		const repeatMeta = typeof group.closest === 'function' ? group.closest('[data-ewa-repeat]')?.querySelector('[data-ewa-repeat-meta]') : null;
		if (repeatMeta && strings.repeatMeta) {
			repeatMeta.textContent = strings.repeatMeta
				.replace('{characters}', String(measures.characters))
				.replace('{segments}', String(measures.segments));
		}
	}

	const messages = [];
	for (const group of admin.querySelectorAll('[data-ewa-message]')) {
		const editor = group.querySelector('[data-ewa-editor]');
		const preview = group.querySelector('[data-ewa-preview]');
		const segments = group.querySelector('[data-ewa-segments]');
		if (editor && preview && segments) {
			messages.push({ group, editor, preview, segments });
		}
	}
	for (const message of messages) {
		wireMenu(message.group, message.editor);
		message.editor.addEventListener('input', () => refresh(message));
		refresh(message);
	}
	transliterate?.addEventListener('change', () => messages.forEach(refresh));
	if (canListen(document)) {
		document.addEventListener('click', (event) => {
			if (!event.target?.closest?.('[data-ewa-menu-wrap]')) {
				closeMenus();
			}
		});
	}

	// Notification list: one open editor at a time, search, filter and bulk switches.
	const rows = [];
	for (const item of admin.querySelectorAll('[data-ewa-item]')) {
		rows.push({
			item,
			toggle: item.querySelector('[data-ewa-item-switch]'),
			edit: item.querySelector('[data-ewa-edit]'),
			panel: item.querySelector('[data-ewa-panel]'),
			done: item.querySelector('[data-ewa-done]'),
			cancel: item.querySelector('[data-ewa-item-cancel]'),
		});
	}
	const search = admin.querySelector('[data-ewa-search]');
	const filterButtons = [...admin.querySelectorAll('[data-ewa-filter]')];
	let filterMode = 'all';

	const isOn = (row) => Boolean(row.toggle?.checked);

	function setOpen(row, open) {
		if (!row.edit || !row.panel) {
			return;
		}
		row.item.classList.toggle('is-open', open);
		row.panel.hidden = !open;
		if (typeof row.panel.showModal === 'function') {
			if (open && !row.panel.open) {
				row.panel.showModal();
			} else if (!open && row.panel.open) {
				row.panel.close();
			}
		}
		row.edit.setAttribute('aria-expanded', String(open));
		row.edit.textContent = open ? (strings.close ?? 'Close') : (strings.edit ?? 'Edit');
		if (open) {
			const editor = row.panel.querySelector('textarea');
			row.openValue = editor?.value;
			editor?.focus();
		}
	}

	function openOnly(target) {
		for (const row of rows) {
			if (row !== target) {
				setOpen(row, false);
			}
		}
		setOpen(target, target.panel ? target.panel.hidden : false);
	}

	function updateCounts() {
		const on = rows.filter(isOn).length;
		const values = { all: rows.length, on, off: rows.length - on };
		for (const [name, value] of Object.entries(values)) {
			for (const output of admin.querySelectorAll('[data-ewa-count="' + name + '"]')) {
				output.textContent = String(value);
			}
		}
		for (const badge of admin.querySelectorAll('[data-ewa-tab-count="notifications"]')) {
			badge.textContent = (strings.switchedOn ?? '{count} on').replace('{count}', String(on));
			badge.hidden = on === 0;
		}
	}

	function applyFilters() {
		const query = (search?.value ?? '').trim().toLowerCase();
		const visibleByGroup = {};
		let visible = 0;
		for (const row of rows) {
			const name = row.item.dataset.ewaName ?? '';
			const matches = (query === '' || name.includes(query))
				&& (filterMode === 'all' || (filterMode === 'on' ? isOn(row) : !isOn(row)));
			row.item.hidden = !matches;
			if (matches) {
				visible++;
				const group = row.item.dataset.ewaGroup ?? '';
				visibleByGroup[group] = (visibleByGroup[group] ?? 0) + 1;
			}
		}
		for (const head of admin.querySelectorAll('[data-ewa-group-head]')) {
			const count = visibleByGroup[head.dataset.ewaGroupHead] ?? 0;
			head.hidden = count === 0;
			const output = head.querySelector('[data-ewa-group-count]');
			if (output) {
				output.textContent = String(count);
			}
		}
		for (const empty of admin.querySelectorAll('[data-ewa-empty]')) {
			empty.hidden = visible > 0;
		}
	}

	if (rows.length > 0) {
		for (const toolbar of admin.querySelectorAll('[data-ewa-toolbar]')) {
			toolbar.hidden = false;
		}
		for (const row of rows) {
			row.toggle?.addEventListener('change', () => {
				row.item.classList.toggle('is-off', !isOn(row));
				updateCounts();
				applyFilters();
			});
			if (row.edit && row.panel) {
				row.edit.hidden = false;
				if (typeof row.panel.showModal === 'function') {
					row.panel.removeAttribute('open');
					row.edit.setAttribute('aria-haspopup', 'dialog');
					row.panel.addEventListener('cancel', (event) => {
						event.preventDefault();
						row.cancel?.click();
					});
				}
				if (row.cancel) {
					row.cancel.hidden = false;
					row.cancel.addEventListener('click', () => {
						const message = messages.find(({ editor }) => row.panel.contains(editor));
						if (message && typeof row.openValue === 'string') {
							message.editor.value = row.openValue;
							refresh(message);
						}
						setOpen(row, false);
						row.edit.focus();
					});
				}
				if (row.done) {
					row.done.hidden = false;
					row.done.addEventListener('click', () => {
						setOpen(row, false);
						row.edit.focus();
					});
				}
				setOpen(row, false);
				row.edit.addEventListener('click', () => openOnly(row));
			}
		}
		search?.addEventListener('input', applyFilters);
		for (const button of filterButtons) {
			button.addEventListener('click', () => {
				filterMode = button.dataset.ewaFilter ?? 'all';
				for (const other of filterButtons) {
					other.setAttribute('aria-pressed', String(other === button));
				}
				applyFilters();
			});
		}
		for (const button of admin.querySelectorAll('[data-ewa-bulk]')) {
			button.addEventListener('click', () => {
				const on = button.dataset.ewaBulk === 'on';
				for (const row of rows) {
					if (row.toggle) {
						row.toggle.checked = on;
						row.item.classList.toggle('is-off', !on);
					}
				}
				updateCounts();
				applyFilters();
				markDirty();
			});
		}
		updateCounts();
		applyFilters();
	}

	// Configure credentials in a dialog without moving the card grid.
	function setCourierOpen(toggle, fields, open) {
		fields.hidden = !open;
		toggle.setAttribute('aria-expanded', String(open));
		toggle.textContent = open ? (strings.close ?? 'Close') : (strings.configure ?? 'Configure');
	}
	const courierCards = [];
	for (const card of admin.querySelectorAll('[data-ewa-courier]')) {
		const toggle = card.querySelector('[data-ewa-courier-toggle]');
		const fields = card.querySelector('[data-ewa-courier-fields]');
		if (toggle && fields) {
			if (typeof fields.showModal === 'function') {
				fields.removeAttribute('open');
				fields.classList.add('is-dialog');
				toggle.hidden = false;
				toggle.setAttribute('aria-expanded', 'false');
				let initialValues = [];
				const open = () => {
					if (fields.open) {
						return;
					}
					initialValues = Array.from(fields.querySelectorAll('input, select'), (input) => [input, input.value]);
					fields.showModal();
					toggle.setAttribute('aria-expanded', 'true');
				};
				const cancel = () => {
					for (const [input, value] of initialValues) {
						input.value = value;
					}
					updateFieldVisibility();
				};
				toggle.addEventListener('click', open);
				fields.querySelector('[data-ewa-courier-done]').addEventListener('click', () => fields.close());
				fields.querySelector('[data-ewa-courier-cancel]').addEventListener('click', () => {
					cancel();
					fields.close();
				});
				fields.addEventListener('cancel', cancel);
				fields.addEventListener('close', () => {
					toggle.setAttribute('aria-expanded', 'false');
					toggle.focus();
				});
				courierCards.push({ card, open });
				continue;
			}
			toggle.hidden = false;
			setCourierOpen(toggle, fields, false);
			toggle.addEventListener('click', () => setCourierOpen(toggle, fields, fields.hidden));
			courierCards.push({ card, open: () => setCourierOpen(toggle, fields, true) });
		}
	}

	// A hidden field that fails browser validation would block saving silently: show it.
	if (canListen(admin)) {
		admin.addEventListener('invalid', (event) => {
			const target = event.target;
			submitting = false;
			for (const { card, open } of courierCards) {
				if (card.contains?.(target)) {
					open();
				}
			}
			for (const row of rows) {
				if (row.panel?.contains?.(target)) {
					openOnly(row);
				}
			}
		}, true);
	}

	if (admin.hasAttribute?.('data-ewa-wizard')) {
		const steps = Array.from(admin.querySelectorAll('[data-ewa-wizard-step]'));
		const progress = admin.querySelectorAll('[data-ewa-wizard-progress]');
		const next = admin.querySelector('[data-ewa-wizard-next]');
		const back = admin.querySelector('[data-ewa-wizard-back]');
		const later = admin.querySelector('[data-ewa-wizard-later]');
		const finish = admin.querySelector('[data-ewa-wizard-finish]');
		const progressBar = admin.querySelector('[data-ewa-wizard-meter]');
		let step = 0;
		let visited = 0;

		function showStep(index, focus = true) {
			step = index;
			visited = Math.max(visited, index);
			progressBar.value = index + 1;
			steps.forEach((panel, position) => {
				panel.hidden = position !== index;
				progress[position].setAttribute('aria-current', position === index ? 'step' : 'false');
				progress[position].classList.toggle('is-done', position < index);
				progress[position].disabled = position > visited;
			});
			back.hidden = index === 0;
			later.hidden = index !== 1;
			next.hidden = index === steps.length - 1;
			finish.hidden = !next.hidden;
			if (focus) {
				steps[index].querySelector('h3')?.focus();
			}
			if (next.hidden) {
				const courierCount = admin.querySelectorAll('[data-ewa-courier] input[role="switch"]:checked').length;
				admin.querySelector('[data-ewa-review-couriers]').textContent = String(courierCount);
				admin.querySelector('[data-ewa-review-notifications]').textContent = String(rows.filter(isOn).length);
				const sources = [];
				const selectedStatus = admin.querySelector('#ewa_smsplus_store_pickup_status');
				if (admin.querySelector('#ewa_smsplus_pickup_use_store_status').checked && selectedStatus.value) {
					sources.push(selectedStatus.selectedOptions[0].textContent);
				}
				if (admin.querySelector('#ewa_smsplus_pickup_use_courier').checked && courierCount > 0) {
					const connected = admin.querySelector('[data-ewa-connected="1"] input[role="switch"]:checked');
					sources.push(connected ? strings.courierSource : strings.courierPending);
				}
				admin.querySelector('[data-ewa-review-pickup]').textContent = admin.querySelector('#ewa_smsplus_standard_reminders_enabled').checked
					? (sources.join(' · ') || strings.noSource) : strings.disabled;
				for (const output of admin.querySelectorAll('[data-ewa-review-key]')) {
					const key = output.dataset.ewaReviewKey;
					const draft = getKeyInput(key).value.trim();
					output.textContent = connectionChecks.get(key) === draft ? strings.verified
						: (draft ? strings.keyEntered : (output.dataset.ewaSaved === '1' ? strings.keySaved : strings.noKey));
				}
			}
		}

		function validateKeys() {
			for (const name of ['api_key', 'test_api_key']) {
				const field = getKeyInput(name);
				const value = field.value.trim();
				const mismatch = value && value.startsWith('sk_test_') !== (name === 'test_api_key');
				field.setCustomValidity(mismatch ? strings.keyModeError : '');
				if (mismatch) {
					field.reportValidity();
					return false;
				}
			}
			return true;
		}

		next.addEventListener('click', () => {
			if (step === 1) {
				if (!validateKeys()) {
					return;
				}
				const key = admin.dataset.ewaWizardKey;
				const input = getKeyInput(key);
				const saved = admin.querySelector('[data-ewa-review-key="' + key + '"]').dataset.ewaSaved === '1';
				if (!saved && !input.value.trim()) {
					input.setCustomValidity(strings.keyMissing);
					input.reportValidity();
					input.setCustomValidity('');
					return;
				}
			}
			showStep(step + 1);
		});
		later.addEventListener('click', () => {
			if (validateKeys()) {
				showStep(2);
			}
		});
		back.addEventListener('click', () => showStep(step - 1));
		progress.forEach((button, index) => button.addEventListener('click', () => {
			if (step !== 1 || index === 0 || validateKeys()) {
				showStep(index);
			}
		}));
		admin.addEventListener('invalid', (event) => {
			const index = steps.findIndex((panel) => panel.contains(event.target));
			if (index !== -1 && index !== step) {
				showStep(index, false);
			}
		}, true);
		admin.addEventListener('keydown', (event) => {
			if (event.key === 'Enter' && !event.isComposing && event.target instanceof HTMLInputElement
				&& !['button', 'submit'].includes(event.target.type)) {
				event.preventDefault();
			}
		});
		admin.closest('form').addEventListener('submit', (event) => {
			if (event.submitter?.value !== 'ewa_smsplus_wizard_skip' && step < steps.length - 1) {
				event.preventDefault();
			}
		});
		showStep(0, false);
	}

	// Dashboard history filter: the whole tab sits inside WooCommerce's POST form, so Apply and Enter build a
	// GET address themselves and never submit that form.
	const historyFields = [...admin.querySelectorAll('[data-ewa-history-field]')];
	const historyApply = admin.querySelector('[data-ewa-history-apply]');
	function historyUrl() {
		const location = window.location ?? {};
		const current = new URLSearchParams(location.search ?? '');
		const params = new URLSearchParams();
		params.set('page', current.get('page') || 'wc-settings');
		params.set('tab', current.get('tab') || 'ewa_smsplus');
		params.set('section', current.get('section') || 'dashboard');
		for (const field of historyFields) {
			let value = String(field.value ?? '').trim();
			if (field.name === 'ewa_smsplus_order') {
				value = value.replace(/^#+/, '').trim();
			}
			if (field.name && value !== '') {
				params.set(field.name, value);
			}
		}
		// The page number is left out, so a new filter always starts on the first page.
		return (location.pathname ?? '') + '?' + params.toString();
	}
	function applyHistory(event) {
		event.preventDefault?.();
		// A read-only search never loses settings; drop WooCommerce's leave-page warning first.
		window.onbeforeunload = null;
		window.location.assign(historyUrl());
	}
	for (const link of admin.querySelectorAll('.ewa-smsplus-pagination a, .ewa-smsplus-period a')) {
		link.addEventListener('click', () => {
			window.onbeforeunload = null;
		});
	}
	if (historyApply && historyFields.length > 0) {
		historyApply.addEventListener('click', applyHistory);
		for (const field of historyFields) {
			field.addEventListener('keydown', (event) => {
				if (event.key === 'Enter' && !event.isComposing) {
					applyHistory(event);
				}
			});
		}
	}

	// Unsaved changes: show the indicator and warn before leaving, but never when saving.
	// Controls that are not settings stop their input and change events here, below WooCommerce's own
	// listener, so neither this indicator nor WooCommerce's "Leave site?" warning is triggered.
	if (canListen(admin)) {
		const onEdit = (event) => {
			if (event.target?.closest?.('[data-ewa-nodirty], [data-ewa-action], [data-ewa-search]')) {
				event.stopPropagation?.();
				return;
			}
			markDirty();
		};
		admin.addEventListener('input', onEdit);
		admin.addEventListener('change', onEdit);
	}
	if (saveBar && canListen(admin)) {
		const form = typeof admin.closest === 'function' ? admin.closest('form') : null;
		if (canListen(form)) {
			form.addEventListener('submit', () => {
				submitting = true;
			});
		}
		for (const button of saveBar.querySelectorAll('button[type="submit"]')) {
			button.addEventListener('click', () => {
				submitting = true;
			});
		}
		if (canListen(window)) {
			window.addEventListener('beforeunload', (event) => {
				if (dirty && !submitting) {
					event.preventDefault();
					event.returnValue = '';
				}
			});
		}
	}
})();
