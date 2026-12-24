/**
 * Kreebi Product Manager admin. Plain JavaScript (jQuery only where WordPress's own widgets need
 * it); no build step. The screens work without it; this adds:
 *  - lists: click a row to open it, list/grid layout, "/" to search, row menus, dialogs, toasts;
 *  - product form: photos (Media Library, drag or arrow keys to reorder, star for the main one),
 *    live price and shop previews, tabs, stock fields, attribute cards with value chips,
 *    category filter, tags, and the bar that shows unsaved changes (⌘S / Ctrl+S saves);
 *  - orders: note type, copy address, "Cancel order?" check, hiding the setup checklist.
 */
(function ($) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var TD = 'kreebi-product-manager-for-woocommerce';
	var root = document.querySelector('.krepm');
	if (!root) {
		return;
	}
	root.classList.add('krepm-js');

	function store(key, value) {
		try {
			if (value === undefined) {
				return window.localStorage.getItem(key);
			}
			window.localStorage.setItem(key, value);
		} catch (e) {
			// Storage blocked: nothing is remembered.
		}
		return null;
	}

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	// Order notes come from customers and payment gateways: the handlers below never act on markup
	// inside them, and only follow same-site http(s) links.
	function ours(node) {
		return !!node && !node.closest('.krepm-timeline');
	}
	function safeUrl(href) {
		try {
			var url = new URL(href, window.location.href);
			return (url.protocol === 'https:' || url.protocol === 'http:') && url.origin === window.location.origin ? url.href : '';
		} catch (e) {
			return '';
		}
	}

	var ICON = {
		x: '<path d="M18 6 6 18M6 6l12 12"/>',
		plus: '<path d="M12 5v14M5 12h14"/>',
		check: '<path d="m5 12 5 5L20 7"/>',
		alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/>',
		eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
		info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 7.5v.01"/>',
		trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/>'
	};
	function icon(name, small) {
		return '<svg class="krepm-i' + (small ? ' krepm-i-sm' : '') + '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + (ICON[name] || '') + '</svg>';
	}

	/* Toasts --------------------------------------------------------------------------------- */
	var toasts = root.querySelector('.krepm-toasts');

	function hookToast(toast) {
		var close = function () {
			toast.remove();
		};
		var button = toast.querySelector('.krepm-toast-close');
		if (button) {
			button.addEventListener('click', close);
		}
		setTimeout(close, 6000);
	}

	function toast(text, type) {
		var t = el('div', 'krepm-toast is-' + (type || 'success'));
		t.setAttribute('role', 'status');
		t.innerHTML = icon(type === 'error' ? 'alert' : 'check') + '<span></span><button type="button" class="krepm-toast-close">' + icon('x', true) + '</button>';
		t.querySelector('span').textContent = text;
		t.querySelector('button').setAttribute('aria-label', __('Dismiss', TD));
		toasts.appendChild(t);
		hookToast(t);
	}

	root.querySelectorAll('.krepm-toast').forEach(function (t) {
		if (toasts && t.parentNode !== toasts) {
			toasts.appendChild(t);
		}
		hookToast(t);
	});
	// Don't show the same message again on reload.
	if (window.history.replaceState && /[?&]krepm_notice=/.test(window.location.search)) {
		window.history.replaceState(null, '', window.location.href.replace(/([?&])krepm_notice=[^&]*&?/, '$1').replace(/([?&])order=\d+&?/, '$1').replace(/[?&]$/, ''));
	}

	/* Confirmation dialog -------------------------------------------------------------------- */
	function confirmBox(opts) {
		return new Promise(function (resolve) {
			var back = el('div', 'krepm-modal-back');
			var box = el('div', 'krepm-modal');
			box.setAttribute('role', 'alertdialog');
			box.setAttribute('aria-modal', 'true');
			box.setAttribute('aria-labelledby', 'krepm-modal-title');
			box.innerHTML = '<div class="krepm-modal-icon">' + icon(opts.icon || 'trash') + '</div><h2 id="krepm-modal-title"></h2><p></p>'
				+ '<div class="krepm-modal-actions"><button type="button" class="krepm-btn" data-no></button><button type="button" class="krepm-btn is-danger" data-yes></button></div>';
			box.querySelector('h2').textContent = opts.title;
			box.querySelector('p').textContent = opts.text || '';
			box.querySelector('[data-no]').textContent = opts.no || __('Cancel', TD);
			box.querySelector('[data-yes]').textContent = opts.yes || __('OK', TD);
			back.appendChild(box);
			// Outside .krepm on purpose (fixed over the whole screen), so it carries the styles' scope.
			back.classList.add('krepm');
			document.body.appendChild(back);
			var last = document.activeElement;
			function done(answer) {
				document.removeEventListener('keydown', onKey, true);
				back.remove();
				if (last && last.focus) {
					last.focus();
				}
				resolve(answer);
			}
			function onKey(e) {
				if (e.key === 'Escape') {
					e.preventDefault();
					done(false);
				}
			}
			document.addEventListener('keydown', onKey, true);
			back.addEventListener('click', function (e) {
				if (e.target === back || e.target.closest('[data-no]')) {
					done(false);
				} else if (e.target.closest('[data-yes]')) {
					done(true);
				}
			});
			box.querySelector('[data-no]').focus();
		});
	}

	/* Unsaved changes (product form) --------------------------------------------------------- */
	var form = root.querySelector('[data-krepm-form]');
	var touched = false;
	var baseline = null;

	function serialize() {
		if (!form) {
			return '';
		}
		if (window.tinymce && window.tinymce.triggerSave) {
			window.tinymce.triggerSave();
		}
		var data = new FormData(form);
		data.delete('_wpnonce');
		data.delete('_wp_http_referer');
		return new URLSearchParams(data).toString();
	}

	function isDirty() {
		return !!form && touched && baseline !== null && serialize() !== baseline;
	}

	function warn(e) {
		if (isDirty()) {
			e.preventDefault();
			e.returnValue = '';
		}
	}

	var bar = root.querySelector('[data-krepm-savebar]');
	var state = bar ? bar.querySelector('[data-krepm-save-state]') : null;
	var discard = bar ? bar.querySelector('[data-krepm-discard]') : null;
	var isNew = form ? form.hasAttribute('data-krepm-new') : false;
	var stateDefault = state ? state.innerHTML : '';
	var mod = /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl';

	function updateBar() {
		if (!bar) {
			return;
		}
		var dirty = isDirty();
		bar.classList.toggle('is-dirty', dirty);
		if (discard) {
			discard.hidden = !dirty;
		}
		if (dirty) {
			state.innerHTML = '<i></i><span></span><kbd>' + mod + ' S</kbd>';
			state.querySelector('span').textContent = state.getAttribute('data-dirty');
		} else if (!isNew) {
			state.innerHTML = '<i></i><span></span>';
			state.querySelector('span').textContent = state.getAttribute('data-saved');
		} else {
			state.innerHTML = stateDefault;
		}
		updateDots();
	}

	var pending = null;
	function changed() {
		touched = true;
		clearTimeout(pending);
		pending = setTimeout(updateBar, 120);
	}

	if (form) {
		form.addEventListener('input', changed);
		form.addEventListener('change', changed);
		$(form).on('change', 'select', changed);
		form.addEventListener('submit', function (e) {
			window.removeEventListener('beforeunload', warn);
			var button = e.submitter;
			if (button) {
				// The clicked button's name/value must still be sent: mark it busy after this tick.
				setTimeout(function () {
					button.classList.add('is-busy');
				}, 0);
			}
		});
		window.addEventListener('beforeunload', warn);

		// The baseline is taken once the editors have loaded (they tidy the HTML a little).
		var takeBaseline = function () {
			if (!touched) {
				baseline = serialize();
				updateBar();
			}
		};
		window.addEventListener('load', takeBaseline);
		$(document).on('tinymce-editor-init', function (event, editor) {
			editor.on('input change undo redo keyup', function () {
				if (editor.isDirty()) {
					changed();
				}
			});
			setTimeout(takeBaseline, 0);
		});

		if (discard) {
			discard.addEventListener('click', function () {
				confirmBox({ title: __('Discard your changes?', TD), text: __('The product goes back to how it was when you last saved it.', TD), yes: __('Discard changes', TD), no: __('Keep editing', TD), icon: 'alert' }).then(function (yes) {
					if (yes) {
						window.removeEventListener('beforeunload', warn);
						window.location.href = form.getAttribute('action');
					}
				});
			});
		}

		document.addEventListener('keydown', function (e) {
			if ((e.metaKey || e.ctrlKey) && !e.altKey && String(e.key || '').toLowerCase() === 's') {
				var primary = form.querySelector('[data-krepm-primary]');
				if (primary) {
					e.preventDefault();
					primary.click();
				}
			}
		});
	}

	/* Lists: rows, menus, layout, "/" -------------------------------------------------------- */
	root.addEventListener('click', function (e) {
		var row = e.target.closest('.krepm-table > tbody > tr[data-href]');
		if (!row || !ours(row) || e.target.closest('a, button, summary, details, form, input, select, label')) {
			return;
		}
		var href = safeUrl(row.getAttribute('data-href'));
		if (!href) {
			return;
		}
		if (e.metaKey || e.ctrlKey) {
			window.open(href, '_blank', 'noopener');
		} else {
			window.location.href = href;
		}
	});

	// One row menu open at a time; close on a click elsewhere or Escape.
	root.querySelectorAll('details.krepm-menu').forEach(function (menu) {
		menu.addEventListener('toggle', function () {
			if (menu.open) {
				root.querySelectorAll('details.krepm-menu[open]').forEach(function (other) {
					if (other !== menu) {
						other.open = false;
					}
				});
			}
		});
	});
	document.addEventListener('click', function (e) {
		root.querySelectorAll('details.krepm-menu[open]').forEach(function (menu) {
			if (!menu.contains(e.target)) {
				menu.open = false;
			}
		});
	});
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			root.querySelectorAll('details.krepm-menu[open]').forEach(function (menu) {
				menu.open = false;
				menu.querySelector('summary').focus();
			});
		}
		var slash = root.querySelector('[data-krepm-slash]');
		if (e.key === '/' && slash && !e.target.closest('input, textarea, select, [contenteditable="true"]')) {
			e.preventDefault();
			slash.focus();
		}
	});

	var layout = root.querySelector('[data-krepm-layout]');
	if (layout && root.querySelector('[data-krepm-view]')) {
		layout.hidden = false;
		var setLayout = function (name) {
			root.querySelectorAll('[data-krepm-view]').forEach(function (view) {
				view.hidden = view.getAttribute('data-krepm-view') !== name;
			});
			layout.querySelectorAll('button').forEach(function (b) {
				var on = b.getAttribute('data-layout') === name;
				b.classList.toggle('is-on', on);
				b.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			store('krepm-layout', name);
		};
		setLayout(store('krepm-layout') === 'grid' ? 'grid' : 'table');
		layout.addEventListener('click', function (e) {
			var b = e.target.closest('[data-layout]');
			if (b) {
				setLayout(b.getAttribute('data-layout'));
			}
		});
	}

	/* "Move to trash?" and other confirmations ---------------------------------------------- */
	document.addEventListener('click', function (e) {
		var link = e.target.closest('a[data-krepm-confirm]');
		if (!link || !ours(link) || !safeUrl(link.getAttribute('href'))) {
			return;
		}
		e.preventDefault();
		confirmBox({
			title: link.getAttribute('data-krepm-confirm'),
			text: link.getAttribute('data-krepm-confirm-text'),
			yes: link.getAttribute('data-krepm-confirm-yes')
		}).then(function (yes) {
			if (yes) {
				window.removeEventListener('beforeunload', warn);
				window.location.href = safeUrl(link.getAttribute('href'));
			}
		});
	});

	// Changing an order to Cancelled asks first.
	root.querySelectorAll('.krepm-status-change [data-krepm-cancel-check]').forEach(function (button) {
		var statusForm = button.form;
		if (!statusForm) {
			return;
		}
		var select = statusForm.querySelector('select[name="status"]');
		var confirmed = false;
		statusForm.addEventListener('submit', function (e) {
			if (confirmed || !select || select.value !== button.getAttribute('data-krepm-cancel-check')) {
				return;
			}
			e.preventDefault();
			confirmBox({
				title: button.getAttribute('data-krepm-confirm-title'),
				text: button.getAttribute('data-krepm-confirm-text'),
				yes: button.getAttribute('data-krepm-confirm-yes'),
				no: button.getAttribute('data-krepm-confirm-no'),
				icon: 'x'
			}).then(function (yes) {
				if (yes) {
					confirmed = true;
					statusForm.submit();
				}
			});
		});
	});

	// Jump to the field with the mistake (opening its tab).
	root.querySelectorAll('.krepm-alert [data-krepm-jump]').forEach(function (link) {
		link.addEventListener('click', function (e) {
			var target = document.querySelector(link.getAttribute('href'));
			if (!target) {
				return;
			}
			e.preventDefault();
			var panel = target.closest('[data-panel]') || (target.hasAttribute('data-panel') ? target : null);
			if (panel) {
				showTab(panel.getAttribute('data-panel'), false);
			}
			target.scrollIntoView({ behavior: 'smooth', block: 'center' });
			var focusable = target.matches('input, textarea, select') ? target : target.querySelector('input, textarea, select');
			if (focusable) {
				focusable.focus({ preventScroll: true });
			}
		});
	});

	/* Tabs ----------------------------------------------------------------------------------- */
	var tabs = root.querySelector('[data-krepm-tabs]');

	function showTab(name, remember) {
		if (!tabs) {
			return;
		}
		tabs.querySelectorAll('[data-tab]').forEach(function (t) {
			var on = t.getAttribute('data-tab') === name;
			t.classList.toggle('is-on', on);
			t.setAttribute('aria-selected', on ? 'true' : 'false');
			t.tabIndex = on ? 0 : -1;
		});
		tabs.querySelectorAll('[data-panel]').forEach(function (p) {
			p.classList.toggle('is-on', p.getAttribute('data-panel') === name);
		});
		if (remember) {
			store('krepm-tab', name);
		}
	}

	if (tabs) {
		var remembered = store('krepm-tab');
		var known = Array.prototype.some.call(tabs.querySelectorAll('[data-tab]'), function (t) {
			return t.getAttribute('data-tab') === remembered;
		});
		if (!tabs.hasAttribute('data-forced') && known) {
			showTab(remembered, false);
		} else {
			showTab((tabs.querySelector('[data-tab].is-on') || tabs.querySelector('[data-tab]')).getAttribute('data-tab'), false);
		}
		tabs.addEventListener('click', function (e) {
			var t = e.target.closest('[data-tab]');
			if (t) {
				showTab(t.getAttribute('data-tab'), true);
			}
		});
		tabs.addEventListener('keydown', function (e) {
			if (!e.target.matches('[data-tab]') || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) {
				return;
			}
			var all = Array.prototype.slice.call(tabs.querySelectorAll('[data-tab]'));
			var next = all[(all.indexOf(e.target) + (e.key === 'ArrowRight' ? 1 : -1) + all.length) % all.length];
			showTab(next.getAttribute('data-tab'), true);
			next.focus();
		});
	}

	// A dot on each tab that has something in it.
	function updateDots() {
		if (!tabs) {
			return;
		}
		var set = function (name, has) {
			var t = tabs.querySelector('[data-tab="' + name + '"]');
			if (t) {
				t.classList.toggle('has-content', !!has);
			}
		};
		var short = window.tinymce && window.tinymce.get('krepm_short_description');
		var shortText = short && !short.isHidden() ? short.getContent({ format: 'text' }) : ((document.getElementById('krepm_short_description') || {}).value || '');
		set('short', shortText.replace(/<[^>]*>/g, '').trim() !== '');
		var sku = root.querySelector('[data-krepm-sku]');
		var manage = root.querySelector('[data-krepm-manage-stock]');
		set('inventory', (sku && sku.value.trim() !== '') || (manage && manage.checked));
		set('attributes', root.querySelectorAll('.krepm-attr-cards [data-krepm-attr]').length > 0 || root.querySelectorAll('.krepm-attr-list li').length > 0);
		var linked = false;
		root.querySelectorAll('[data-krepm-linked] select').forEach(function (s) {
			linked = linked || s.selectedOptions.length > 0;
		});
		set('linked', linked);
	}

	/* Prices: parse like the server, format like the store ----------------------------------- */
	var P = window.krepmPrice || { symbol: '$', position: 'left', decimals: 2, decimal: '.', thousand: ',' };

	// Same rules as KREPM_Text::parse_price(): '' when empty, null when not a price.
	function parsePrice(raw) {
		var text = String(raw || '').replace(/\s+/g, '');
		if (text === '') {
			return '';
		}
		var dec = P.decimal || '.';
		var thou = P.thousand || '';
		if (thou && thou !== dec) {
			text = text.split(thou).join('');
		}
		if (dec !== '.') {
			text = text.split(dec).join('.');
		}
		var m = /^(\d*)(?:\.(\d+))?$/.exec(text);
		if (!m || (m[1] === '' && m[2] === undefined)) {
			return null;
		}
		return parseFloat((m[1] || '0') + '.' + (m[2] || '0'));
	}

	function formatPrice(n) {
		var fixed = Number(n).toFixed(Math.max(0, parseInt(P.decimals, 10) || 0));
		var parts = fixed.split('.');
		parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, P.thousand || '');
		var num = parts.join(P.decimal || '.');
		switch (P.position) {
			case 'right':
				return num + P.symbol;
			case 'left_space':
				return P.symbol + ' ' + num;
			case 'right_space':
				return num + ' ' + P.symbol;
			default:
				return P.symbol + num;
		}
	}

	var regularInput = root.querySelector('[data-krepm-regular]');
	var saleInput = root.querySelector('[data-krepm-sale]');
	var pricePreview = root.querySelector('[data-krepm-price-preview]');
	var saleError = root.querySelector('[data-krepm-sale-error]');
	var preview = root.querySelector('[data-krepm-preview]');

	function priceHTML(regular, sale) {
		var box = el('span', 'krepm-price');
		if (sale !== null) {
			box.appendChild(el('del', '', formatPrice(regular)));
			box.appendChild(el('ins', '', formatPrice(sale)));
		} else {
			box.textContent = formatPrice(regular);
		}
		return box;
	}

	function updatePrices() {
		if (!regularInput || !saleInput) {
			return;
		}
		var regular = parsePrice(regularInput.value);
		var sale = parsePrice(saleInput.value);
		var problem = '';
		if (sale === null) {
			problem = sprintf(__('Enter the sale price as a number, like %s.', TD), '14' + P.decimal + '99');
		} else if (sale !== '' && regular === '') {
			problem = __('Add a regular price before a sale price.', TD);
		} else if (sale !== '' && typeof regular === 'number' && sale >= regular) {
			problem = __('The sale price must be lower than the regular price.', TD);
		}
		if (saleError) {
			saleError.hidden = problem === '';
			saleError.querySelector('span').textContent = problem;
			saleInput.closest('.krepm-money').classList.toggle('is-error', problem !== '');
		}
		var onSale = typeof regular === 'number' && typeof sale === 'number' && sale < regular;

		if (pricePreview) {
			pricePreview.hidden = false;
			pricePreview.textContent = '';
			if (typeof regular !== 'number') {
				pricePreview.innerHTML = icon('info', true);
				pricePreview.appendChild(document.createTextNode(regular === null ? sprintf(__('Enter the price as a number, like %s.', TD), '19' + P.decimal + '99') : __('Add a price so shoppers can buy it.', TD)));
			} else {
				pricePreview.appendChild(document.createTextNode(__('Shoppers see', TD) + ' '));
				pricePreview.appendChild(priceHTML(regular, onSale ? sale : null));
				if (onSale) {
					pricePreview.appendChild(el('span', 'krepm-save-chip', sprintf(__('Save %s%%', TD), Math.round((1 - sale / regular) * 100))));
				}
			}
		}
		if (preview && preview.getAttribute('data-own-price') === '1') {
			var slot = preview.querySelector('.krepm-preview-price');
			slot.textContent = '';
			if (typeof regular === 'number') {
				slot.appendChild(priceHTML(regular, onSale ? sale : null));
			}
			preview.querySelector('.krepm-preview-sale').hidden = !onSale;
		}
	}

	[regularInput, saleInput].forEach(function (input) {
		if (!input) {
			return;
		}
		input.addEventListener('input', function () {
			var server = input.closest('.krepm-field').querySelector('[data-krepm-server-error]');
			if (server) {
				server.remove();
				input.closest('.krepm-money').classList.remove('is-error');
			}
			updatePrices();
		});
	});
	updatePrices();

	// The name, in the shop preview.
	var nameInput = root.querySelector('[data-krepm-name]');
	if (nameInput && preview) {
		nameInput.addEventListener('input', function () {
			var h = preview.querySelector('.krepm-preview-name');
			var value = nameInput.value.trim();
			h.textContent = value || h.getAttribute('data-placeholder');
			h.classList.toggle('is-empty', !value);
			if (value) {
				nameInput.classList.remove('is-error');
				var err = nameInput.parentNode.querySelector('.krepm-err');
				if (err) {
					err.remove();
				}
			}
		});
	}

	/* Photos --------------------------------------------------------------------------------- */
	root.querySelectorAll('[data-krepm-photos]').forEach(function (field) {
		var list = field.querySelector('.krepm-photo-list');
		var addItem = list.querySelector('.krepm-photo-add-item');
		var template = field.querySelector('.krepm-photo-template');
		var imageInput = field.querySelector('input[name="image_id"]');
		var galleryInput = field.querySelector('input[name="gallery_ids"]');
		var max = parseInt(field.getAttribute('data-max') || '51', 10);
		var frame = null;

		function items() {
			return Array.prototype.slice.call(list.querySelectorAll('.krepm-photo'));
		}

		function sync() {
			var ids = items().map(function (li) {
				return li.getAttribute('data-id');
			});
			imageInput.value = ids.length ? ids[0] : '';
			galleryInput.value = ids.slice(1).join(',');
			list.classList.toggle('has-main', ids.length > 0);
			list.classList.toggle('is-empty', ids.length === 0);
			var addLabel = addItem.querySelector('span');
			addLabel.textContent = ids.length ? __('Add', TD) : __('Add photos', TD);
			addItem.hidden = ids.length >= max;
			if (preview) {
				var slot = preview.querySelector('.krepm-preview-photo');
				var first = items()[0];
				var old = slot.querySelector('img, svg');
				if (old) {
					old.remove();
				}
				if (first) {
					var img = el('img');
					img.alt = '';
					img.src = first.querySelector('img').src;
					slot.insertBefore(img, slot.firstChild);
				} else {
					slot.insertAdjacentHTML('afterbegin', '<svg class="krepm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2.5"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/></svg>');
				}
			}
			changed();
		}

		function make(id, url) {
			var holder = document.createElement('ul');
			holder.innerHTML = template.innerHTML.trim();
			var li = holder.firstElementChild;
			li.setAttribute('data-id', String(id));
			li.querySelector('img').src = url;
			return li;
		}

		function imageUrl(attachment) {
			var sizes = attachment.sizes || {};
			return (sizes.medium || sizes.thumbnail || sizes.full || {}).url || attachment.url;
		}

		function open() {
			if (!window.wp || !wp.media) {
				return;
			}
			if (!frame) {
				frame = wp.media({
					title: __('Add photos', TD),
					button: { text: __('Add to product', TD) },
					library: { type: 'image' },
					multiple: 'add'
				});
				frame.on('select', function () {
					frame.state().get('selection').each(function (model) {
						var a = model.toJSON();
						if (items().length < max && !list.querySelector('.krepm-photo[data-id="' + a.id + '"]')) {
							list.insertBefore(make(a.id, imageUrl(a)), addItem);
						}
					});
					sync();
				});
				// Open with nothing selected, so earlier picks aren't added twice.
				frame.on('open', function () {
					frame.state().get('selection').reset();
				});
			}
			frame.open();
		}

		list.addEventListener('click', function (e) {
			if (e.target.closest('.krepm-photo-add')) {
				open();
				return;
			}
			var li = e.target.closest('.krepm-photo');
			if (!li) {
				return;
			}
			if (e.target.closest('.krepm-photo-remove')) {
				var next = li.nextElementSibling;
				li.remove();
				sync();
				(next && next.classList.contains('krepm-photo') ? next : addItem.querySelector('button')).focus();
			} else if (e.target.closest('.krepm-photo-make-main')) {
				list.insertBefore(li, list.firstChild);
				sync();
				li.focus();
			}
		});

		list.addEventListener('keydown', function (e) {
			var li = e.target.closest('.krepm-photo');
			if (!li || e.target !== li) {
				return;
			}
			if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
				var prev = li.previousElementSibling;
				if (prev) {
					list.insertBefore(li, prev);
					sync();
					li.focus();
				}
				e.preventDefault();
			} else if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
				var after = li.nextElementSibling;
				if (after && after.classList.contains('krepm-photo')) {
					list.insertBefore(li, after.nextElementSibling);
					sync();
					li.focus();
				}
				e.preventDefault();
			} else if (e.key === 'Delete' || e.key === 'Backspace') {
				e.preventDefault();
				li.querySelector('.krepm-photo-remove').click();
			}
		});

		if ($.fn.sortable) {
			$(list).sortable({
				items: '.krepm-photo',
				cursor: 'move',
				tolerance: 'pointer',
				placeholder: 'krepm-photo-placeholder',
				cancel: 'button',
				start: function (event, ui) {
					ui.placeholder.css({ width: ui.item.outerWidth(), height: ui.item.outerHeight() });
				},
				update: sync
			});
		}
	});

	/* Stock ---------------------------------------------------------------------------------- */
	var manage = root.querySelector('[data-krepm-manage-stock]');
	if (manage) {
		var stockUpdate = function () {
			root.querySelectorAll('[data-krepm-stock]').forEach(function (block) {
				block.hidden = (block.getAttribute('data-krepm-stock') === 'managed') !== manage.checked;
			});
		};
		manage.addEventListener('change', stockUpdate);
		stockUpdate();
	}
	root.querySelectorAll('.krepm-stepper').forEach(function (stepper) {
		var input = stepper.querySelector('input');
		stepper.addEventListener('click', function (e) {
			var b = e.target.closest('[data-step]');
			if (!b) {
				return;
			}
			input.value = String((parseInt(input.value, 10) || 0) + parseInt(b.getAttribute('data-step'), 10));
			input.dispatchEvent(new Event('input', { bubbles: true }));
		});
	});

	/* Lists in one field, like the server's split_list() / join_list() ---------------------- */
	function splitList(text) {
		text = String(text || '');
		var parts = text.indexOf('|') !== -1 ? text.split('|') : text.split(',');
		var out = [];
		parts.forEach(function (p) {
			p = p.replace(/\s+/g, ' ').trim();
			if (p && out.indexOf(p) === -1) {
				out.push(p);
			}
		});
		return out;
	}

	function joinList(items) {
		return items.join(items.some(function (i) {
			return i.indexOf(',') !== -1;
		}) ? ' | ' : ', ');
	}

	/**
	 * Turn a text field of comma-separated values into chips. The field stays in the form (hidden)
	 * and always holds join_list() of the chips.
	 */
	function chips(input, options, onChange) {
		var values = splitList(input.value);
		var box = el('div', 'krepm-chips');
		var typing = el('input');
		typing.type = 'text';
		typing.autocomplete = 'off';
		typing.setAttribute('aria-label', input.getAttribute('placeholder') || '');
		if (input.id) {
			typing.id = input.id;
			input.removeAttribute('id');
		}
		var suggest = el('div', 'krepm-suggest');
		suggest.hidden = true;
		input.hidden = true;
		input.parentNode.insertBefore(box, input.nextSibling);
		var hi = 0;
		var shown = [];

		function save() {
			input.value = joinList(values);
			input.dispatchEvent(new Event('input', { bubbles: true }));
			if (onChange) {
				onChange(values);
			}
		}

		function draw() {
			box.textContent = '';
			values.forEach(function (v, i) {
				var chip = el('span', 'krepm-chip');
				chip.appendChild(el('span', '', v));
				var x = el('button');
				x.type = 'button';
				x.setAttribute('aria-label', sprintf(__('Remove %s', TD), v));
				x.setAttribute('data-i', String(i));
				x.innerHTML = icon('x', true);
				chip.appendChild(x);
				box.appendChild(chip);
			});
			typing.placeholder = values.length ? '' : (input.getAttribute('placeholder') || '');
			box.appendChild(typing);
			box.appendChild(suggest);
		}

		function add(v) {
			splitList(v).forEach(function (item) {
				if (values.indexOf(item) === -1) {
					values.push(item);
				}
			});
			typing.value = '';
			draw();
			save();
			typing.focus();
			showSuggest();
		}

		function showSuggest() {
			var q = typing.value.trim().toLowerCase();
			var all = options();
			shown = all.filter(function (o) {
				return values.indexOf(o) === -1 && o.toLowerCase().indexOf(q) !== -1;
			}).slice(0, 8);
			if (!all.length || (!shown.length && !q)) {
				suggest.hidden = true;
				return;
			}
			suggest.textContent = '';
			hi = Math.min(hi, Math.max(0, shown.length - 1));
			shown.forEach(function (o, i) {
				var b = el('button', i === hi ? 'is-hi' : '', o);
				b.type = 'button';
				b.setAttribute('data-pick', o);
				suggest.appendChild(b);
			});
			if (q && all.map(function (o) {
				return o.toLowerCase();
			}).indexOf(q) === -1 && values.map(function (v) {
				return v.toLowerCase();
			}).indexOf(q) === -1) {
				var n = el('button', 'is-new');
				n.type = 'button';
				n.setAttribute('data-pick', typing.value.trim());
				n.innerHTML = icon('plus', true);
				n.appendChild(document.createTextNode(' ' + sprintf(__('Add “%s”', TD), typing.value.trim())));
				suggest.appendChild(n);
			}
			suggest.hidden = !suggest.children.length;
		}

		box.addEventListener('click', function (e) {
			var x = e.target.closest('[data-i]');
			if (x) {
				values.splice(parseInt(x.getAttribute('data-i'), 10), 1);
				draw();
				save();
				typing.focus();
				return;
			}
			var pick = e.target.closest('[data-pick]');
			if (pick) {
				add(pick.getAttribute('data-pick'));
				return;
			}
			typing.focus();
		});
		typing.addEventListener('focus', showSuggest);
		typing.addEventListener('blur', function () {
			setTimeout(function () {
				if (!box.contains(document.activeElement)) {
					suggest.hidden = true;
					if (typing.value.trim()) {
						add(typing.value);
					}
				}
			}, 150);
		});
		typing.addEventListener('input', function () {
			hi = 0;
			if (typing.value.indexOf(',') !== -1) {
				add(typing.value);
				return;
			}
			showSuggest();
		});
		typing.addEventListener('keydown', function (e) {
			var picks = suggest.querySelectorAll('[data-pick]');
			if (e.key === 'Enter') {
				e.preventDefault();
				if (!suggest.hidden && picks[hi] && (typing.value.trim() || hi > 0)) {
					add(picks[hi].getAttribute('data-pick'));
				} else if (typing.value.trim()) {
					add(typing.value);
				}
			} else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				e.preventDefault();
				hi = Math.max(0, Math.min(picks.length - 1, hi + (e.key === 'ArrowDown' ? 1 : -1)));
				picks.forEach(function (p, i) {
					p.classList.toggle('is-hi', i === hi);
				});
			} else if (e.key === 'Backspace' && !typing.value && values.length) {
				values.pop();
				draw();
				save();
				typing.focus();
			} else if (e.key === 'Escape') {
				suggest.hidden = true;
			}
		});
		draw();
		return {
			add: add,
			values: function () {
				return values.slice();
			}
		};
	}

	/* Attributes ----------------------------------------------------------------------------- */
	root.querySelectorAll('[data-krepm-attrs]').forEach(function (field) {
		var cards = field.querySelector('.krepm-attr-cards');
		var template = field.querySelector('.krepm-attr-template');
		var empty = field.querySelector('.krepm-attr-empty');
		var addRow = field.querySelector('.krepm-attr-add');
		var previewBox = field.querySelector('[data-krepm-attr-preview]');
		var next = parseInt(field.getAttribute('data-next') || '0', 10);
		var storeAttrs = [];
		try {
			storeAttrs = JSON.parse(field.getAttribute('data-store') || '[]');
		} catch (e) {
			storeAttrs = [];
		}

		function info(tax) {
			for (var i = 0; i < storeAttrs.length; i++) {
				if (storeAttrs[i].tax === tax) {
					return storeAttrs[i];
				}
			}
			return null;
		}

		function used() {
			return Array.prototype.map.call(cards.querySelectorAll('.krepm-attr-tax'), function (i) {
				return i.value;
			}).filter(Boolean);
		}

		function label(card) {
			var tax = card.querySelector('.krepm-attr-tax').value;
			return tax ? (info(tax) || { label: tax }).label : card.querySelector('.krepm-attr-name-input').value.trim();
		}

		function drawPills() {
			var taken = used();
			field.querySelectorAll('[data-krepm-attr-pills]').forEach(function (slot) {
				slot.textContent = '';
				storeAttrs.forEach(function (a) {
					if (taken.indexOf(a.tax) !== -1) {
						return;
					}
					var b = el('button', 'krepm-pill');
					b.type = 'button';
					b.setAttribute('data-add-tax', a.tax);
					b.innerHTML = icon('plus', true);
					b.appendChild(document.createTextNode(a.label));
					slot.appendChild(b);
				});
				var custom = el('button', 'krepm-pill is-custom');
				custom.type = 'button';
				custom.setAttribute('data-add-tax', '');
				custom.innerHTML = icon('plus', true);
				custom.appendChild(document.createTextNode(__('Custom attribute', TD)));
				slot.appendChild(custom);
			});
			var count = cards.querySelectorAll('[data-krepm-attr]').length;
			empty.hidden = count > 0;
			addRow.hidden = count === 0;
		}

		function drawPreview() {
			var all = Array.prototype.slice.call(cards.querySelectorAll('[data-krepm-attr]'));
			previewBox.hidden = all.length === 0;
			if (!all.length) {
				return;
			}
			var shown = all.filter(function (c) {
				return c.querySelector('input[type="checkbox"]').checked;
			});
			previewBox.innerHTML = '<div class="krepm-attr-preview-head">' + icon('eye', true) + '<span></span><small></small></div>';
			previewBox.querySelector('span').textContent = __('On the product page', TD);
			previewBox.querySelector('small').textContent = __('Additional information', TD);
			if (shown.length) {
				var table = el('table');
				shown.forEach(function (c) {
					var tr = el('tr');
					var name = label(c);
					var values = splitList(c.querySelector('.krepm-attr-values').value);
					tr.appendChild(el('th', name ? '' : 'is-empty', name || __('No name yet', TD)));
					tr.appendChild(el('td', values.length ? '' : 'is-empty', values.length ? values.join(', ') : __('No values yet', TD)));
					table.appendChild(tr);
				});
				previewBox.appendChild(table);
			} else {
				previewBox.appendChild(el('p', 'krepm-attr-preview-none', __('Nothing shown to shoppers yet.', TD)));
			}
			if (all.length > shown.length) {
				previewBox.appendChild(el('p', 'krepm-attr-preview-note', sprintf(__('%d hidden from shoppers', TD), all.length - shown.length)));
			}
		}

		// A custom name that matches a store attribute: offer the store's one, so values are shared.
		function hint(card) {
			var box = card.querySelector('.krepm-attr-hint');
			var name = card.querySelector('.krepm-attr-name-input').value.trim().toLowerCase();
			var match = null;
			if (!card.querySelector('.krepm-attr-tax').value && name) {
				storeAttrs.forEach(function (a) {
					if (a.label.toLowerCase() === name && used().indexOf(a.tax) === -1) {
						match = a;
					}
				});
			}
			box.hidden = !match;
			if (!match) {
				return;
			}
			box.innerHTML = icon('info', true) + '<span></span><button type="button"></button>';
			box.querySelector('span').textContent = sprintf(__('Your store already has a “%s” attribute.', TD), match.label);
			box.querySelector('button').textContent = __('Use it', TD);
			box.querySelector('button').onclick = function () {
				setTax(card, match.tax);
				box.hidden = true;
				changed();
			};
		}

		function setTax(card, tax) {
			var a = info(tax);
			card.querySelector('.krepm-attr-tax').value = tax;
			var title = card.querySelector('.krepm-attr-title');
			title.textContent = a ? a.label : '';
			title.hidden = !tax;
			card.querySelector('.krepm-tag.is-store').hidden = !tax;
			var name = card.querySelector('.krepm-attr-name-input');
			name.hidden = !!tax;
			if (tax) {
				name.value = '';
			}
			card.querySelector('.krepm-attr-help').textContent = tax
				? __('New values are added to your store’s list too.', TD)
				: __('Press Enter or a comma after each value.', TD);
			drawSuggestions(card);
			drawPills();
			drawPreview();
		}

		function drawSuggestions(card) {
			var tax = card.querySelector('.krepm-attr-tax').value;
			var box = card.querySelector('.krepm-attr-sugg');
			var a = info(tax);
			var current = card._chips ? card._chips.values() : [];
			var left = a ? a.values.filter(function (v) {
				return current.indexOf(v) === -1;
			}).slice(0, 12) : [];
			box.hidden = !left.length;
			box.textContent = '';
			if (!left.length) {
				return;
			}
			box.appendChild(el('span', '', __('In your store:', TD)));
			left.forEach(function (v) {
				var b = el('button', 'krepm-pill is-sm');
				b.type = 'button';
				b.innerHTML = icon('plus', true);
				b.appendChild(document.createTextNode(v));
				b.onclick = function () {
					card._chips.add(v);
				};
				box.appendChild(b);
			});
		}

		function setup(card) {
			var valuesInput = card.querySelector('.krepm-attr-values');
			card._chips = chips(valuesInput, function () {
				var a = info(card.querySelector('.krepm-attr-tax').value);
				return a ? a.values : [];
			}, function () {
				drawSuggestions(card);
				drawPreview();
			});
			var tax = card.querySelector('.krepm-attr-tax').value;
			card.querySelector('.krepm-attr-help').textContent = tax
				? __('New values are added to your store’s list too.', TD)
				: __('Press Enter or a comma after each value.', TD);
			drawSuggestions(card);
			card.querySelector('.krepm-attr-name-input').addEventListener('input', function () {
				hint(card);
				drawPreview();
			});
			card.querySelector('input[type="checkbox"]').addEventListener('change', function (e) {
				card.classList.toggle('is-off', !e.target.checked);
				drawPreview();
			});
			card.querySelector('.krepm-attr-remove').addEventListener('click', function () {
				card.remove();
				drawPills();
				drawPreview();
				changed();
				var first = field.querySelector('[data-add-tax]');
				if (first) {
					first.focus();
				}
			});
			hint(card);
		}

		cards.querySelectorAll('[data-krepm-attr]').forEach(setup);

		field.addEventListener('click', function (e) {
			var b = e.target.closest('[data-add-tax]');
			if (!b) {
				return;
			}
			var holder = el('div');
			holder.innerHTML = template.innerHTML.replace(/__i__/g, String(next++)).trim();
			var card = holder.firstElementChild;
			cards.appendChild(card);
			setup(card);
			var tax = b.getAttribute('data-add-tax');
			setTax(card, tax);
			(tax ? card.querySelector('.krepm-chips input') : card.querySelector('.krepm-attr-name-input')).focus();
			changed();
		});

		drawPills();
		drawPreview();
	});

	/* Categories and tags -------------------------------------------------------------------- */
	var catFilter = root.querySelector('[data-krepm-cat-filter]');
	if (catFilter) {
		var cats = root.querySelector('.krepm-cats');
		catFilter.addEventListener('input', function () {
			var q = catFilter.value.trim().toLowerCase();
			var any = false;
			// Bottom-up, so a parent stays when one of its children matches.
			Array.prototype.slice.call(cats.querySelectorAll('li')).reverse().forEach(function (li) {
				var own = (li.querySelector('label') || li).textContent.toLowerCase().indexOf(q) !== -1;
				var child = !!li.querySelector('li:not([hidden])');
				li.hidden = q !== '' && !own && !child;
				any = any || !li.hidden;
			});
			cats.querySelector('[data-krepm-cat-none]').hidden = any;
		});
		catFilter.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
			}
		});
	}

	var newCat = root.querySelector('[data-krepm-new-cat]');
	var newCatOpen = root.querySelector('[data-krepm-new-cat-open]');
	if (newCat && newCatOpen && newCat.getAttribute('data-typed') !== '1') {
		newCat.hidden = true;
		newCatOpen.hidden = false;
		newCatOpen.addEventListener('click', function () {
			newCat.hidden = false;
			newCatOpen.hidden = true;
			newCat.querySelector('input').focus();
		});
	}

	if ($.fn.selectWoo) {
		$('.krepm-tags').each(function () {
			$(this).selectWoo({
				tags: String($(this).data('new-tags')) === '1',
				tokenSeparators: [','],
				width: '100%',
				placeholder: $(this).data('placeholder') || '',
				createTag: function (params) {
					var term = $.trim(params.term);
					return term === '' ? null : { id: term, text: term, newTag: true };
				}
			});
		});
	}

	/* Orders --------------------------------------------------------------------------------- */
	var noteForm = root.querySelector('[data-krepm-note-form]');
	if (noteForm) {
		var submit = noteForm.querySelector('[data-krepm-note-submit]');
		var noteWarn = noteForm.querySelector('[data-krepm-note-warn]');
		var noteMode = function () {
			var checked = noteForm.querySelector('input[name="note_type"]:checked');
			var customer = checked && checked.value === 'customer';
			submit.textContent = submit.getAttribute(customer ? 'data-customer' : 'data-private');
			var blocked = customer && submit.hasAttribute('data-blocked');
			submit.disabled = blocked;
			if (noteWarn) {
				noteWarn.hidden = !blocked;
			}
		};
		noteForm.addEventListener('change', noteMode);
		noteMode();
		noteForm.addEventListener('submit', function (e) {
			if (!noteForm.querySelector('textarea').value.trim()) {
				e.preventDefault();
				noteForm.querySelector('textarea').focus();
				return;
			}
			submit.classList.add('is-busy');
		});
	}

	root.querySelectorAll('.krepm-card-title [data-krepm-copy]').forEach(function (button) {
		if (!ours(button)) {
			return;
		}
		button.addEventListener('click', function () {
			var target = document.querySelector(button.getAttribute('data-krepm-copy'));
			if (!target || !navigator.clipboard) {
				return;
			}
			navigator.clipboard.writeText(target.innerText.trim()).then(function () {
				toast(button.getAttribute('data-copied'));
			});
		});
	});

	root.querySelectorAll('.krepm-inline-form').forEach(function (f) {
		f.addEventListener('submit', function () {
			var b = f.querySelector('button');
			if (b) {
				b.classList.add('is-busy');
			}
		});
	});

	var ready = root.querySelector('[data-krepm-ready]');
	if (ready) {
		if (store('krepm-ready-hidden') === '1') {
			ready.hidden = true;
		}
		var hide = ready.querySelector('[data-krepm-ready-hide]');
		if (hide) {
			hide.addEventListener('click', function () {
				ready.hidden = true;
				store('krepm-ready-hidden', '1');
				toast(__('Checklist hidden in this browser. Anything that isn’t set up still shows where it matters.', TD));
			});
		}
	}

	updateBar();
})(jQuery);
