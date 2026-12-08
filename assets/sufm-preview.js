(function () {
	'use strict';

	var doc = document;
	var preview = null;

	function config() {
		return window.sufmData || {};
	}

	function toast(message) {
		var box = doc.getElementById('sufm-preview-toast');

		if (!box) {
			box = doc.createElement('div');
			box.id = 'sufm-preview-toast';
			box.className = 'sufm-preview-toast';
			box.hidden = true;
			(doc.body || doc.documentElement).appendChild(box);
		}

		box.textContent = message;
		box.hidden = false;
		window.clearTimeout(toast.timer);
		toast.timer = window.setTimeout(function () {
			box.hidden = true;
		}, 2400);
	}

	function escapeHtml(value) {
		return String(value == null ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function featuredKind() {
		var node = doc.querySelector('.featured-edit');

		if (!node) {
			return '';
		}

		if (node.classList.contains('video')) {
			return 'video';
		}

		return node.classList.contains('image') ? 'image' : '';
	}

	function currentItem() {
		return preview && preview.items ? preview.items[preview.index] : null;
	}

	function stopMedia() {
		if (!preview) {
			return;
		}

		var media = preview.querySelector('video, audio');

		if (!media) {
			return;
		}

		try {
			media.pause();
		} catch (e) {}

		media.removeAttribute('src');

		try {
			media.load();
		} catch (e) {}
	}

	function close() {
		if (!preview) {
			return;
		}

		stopMedia();
		preview.classList.remove('is-open', 'is-loading', 'is-single');
		preview.hidden = true;
		preview.items = [];
		preview.index = 0;
		preview.loading = false;
		preview.nextCursor = 0;
		preview.source = null;
		preview.actions = false;
		preview.mode = '';
		preview.selectLabel = '';
		preview.wheelAccum = 0;
		preview.wheelLock = 0;
		window.clearTimeout(preview.wheelTimer);
	}

	function updateNav() {
		if (!preview) {
			return;
		}

		var total = preview.items ? preview.items.length : 0;
		var more = Boolean(preview.nextCursor);
		var count = preview.querySelector('[data-preview-count]');
		var prev = preview.querySelector('[data-preview-prev]');
		var next = preview.querySelector('[data-preview-next]');

		if (count) {
			count.textContent = (preview.index + 1) + ' / ' + total + (preview.loading ? ' · 加载中…' : '');
		}

		if (prev) {
			prev.disabled = preview.index <= 0;
		}

		if (next) {
			next.disabled = Boolean(preview.loading) || (preview.index >= total - 1 && !more);
		}

		preview.classList.toggle('is-single', total < 2 && !more);
		preview.classList.toggle('is-loading', Boolean(preview.loading));
	}

	function actionsHtml(item) {
		if (!preview || !item || !preview.mode) {
			return '';
		}

		var mime = String(item.mime || '');
		var html = '';

		if ('picker' === preview.mode) {
			return '<button type="button" data-preview-select>' + escapeHtml(preview.selectLabel || '选中') + '</button>';
		}

		if ('editor' !== preview.mode) {
			return '';
		}

		html = '<button type="button" data-preview-insert>插入正文</button>';
		var hasFeatured = Boolean(doc.querySelector('.featured-edit'));

		if (hasFeatured && 0 === mime.indexOf('image/')) {
			html += '<button type="button" data-preview-feature="image">' + (featuredKind() === 'image' ? '更换特色图' : '设为特色图') + '</button>';
		}

		if (hasFeatured && 0 === mime.indexOf('video/')) {
			html += '<button type="button" data-preview-feature="video">' + (featuredKind() === 'video' ? '更换特色视频' : '设为特色视频') + '</button>';
		}

		return html;
	}

	function updateActions() {
		if (!preview) {
			return;
		}

		var bar = preview.querySelector('[data-preview-actions]');

		if (!bar) {
			return;
		}

		var html = actionsHtml(currentItem());

		bar.innerHTML = html;
		bar.hidden = !html;
	}

	function preload(index) {
		[index - 1, index + 1].forEach(function (i) {
			var item = preview && preview.items && preview.items[i];

			if (item && 0 === String(item.mime || '').indexOf('image/')) {
				var image = new Image();
				image.src = item.url;
			}
		});
	}

	function renderAt(index) {
		var item = preview && preview.items ? preview.items[index] : null;

		if (!item) {
			return;
		}

		preview.index = index;
		stopMedia();

		var stage = preview.querySelector('.sufm-preview-body');
		var mime = String(item.mime || '');

		if (0 === mime.indexOf('image/')) {
			stage.innerHTML = '<img alt="">';
			var image = stage.querySelector('img');
			image.draggable = false;
			image.src = item.url;
		} else {
			stage.innerHTML = '<video controls autoplay playsinline></video>';
			stage.querySelector('video').src = item.url;
		}

		preview.querySelector('[data-preview-name]').textContent = item.name || '';
		updateNav();
		updateActions();
		preload(index);
	}

	function loadMore() {
		if (!preview || preview.loading || !preview.nextCursor) {
			return Promise.resolve(false);
		}

		var cfg = config();

		if (!cfg.restUrl) {
			preview.nextCursor = 0;
			updateNav();
			return Promise.resolve(false);
		}

		var source = preview.source || {};
		var start = preview.items.length;
		var seen = {};
		var attempts = 0;

		preview.items.forEach(function (item) {
			seen[item.url] = true;
		});

		preview.loading = true;
		updateNav();

		function page() {
			var params = new URLSearchParams();

			params.set('folder_id', String(source.folder || 0));

			if (source.filter && 'all' !== source.filter) {
				params.set('type', source.filter);
			}

			params.set('search', source.search || '');
			params.set('per_page', '40');
			params.set('cursor', String(preview.nextCursor || ''));

			return fetch(cfg.restUrl + 'items?' + params.toString(), {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce }
			}).then(function (response) {
				return response.json().then(function (payload) {
					if (!response.ok) {
						throw new Error((payload && payload.message) || 'error');
					}

					return payload;
				});
			}).then(function (payload) {
				(payload.files || []).forEach(function (item) {
					var mime = String(item.mime || '');

					if (!item.url || seen[item.url] || (0 !== mime.indexOf('image/') && 0 !== mime.indexOf('video/'))) {
						return;
					}

					seen[item.url] = true;
					preview.items.push({ id: item.id, url: item.url, mime: item.mime, name: item.name });
				});

				preview.nextCursor = Number(payload.next) || 0;
				attempts++;

				if (preview.items.length === start && preview.nextCursor && attempts < 3) {
					return page();
				}

				return preview.items.length > start;
			});
		}

		return page().catch(function (failure) {
			toast((failure && failure.message) || '加载更多媒体失败');
			return false;
		}).finally(function () {
			preview.loading = false;
			updateNav();
		});
	}

	function go(delta) {
		if (!preview || !preview.items) {
			return;
		}

		var next = preview.index + delta;

		if (next < 0) {
			return;
		}

		if (next >= preview.items.length) {
			if (delta > 0 && preview.nextCursor && !preview.loading) {
				loadMore().then(function () {
					if (preview.index < preview.items.length - 1) {
						renderAt(preview.index + 1);
					}
				});
			}

			return;
		}

		renderAt(next);
	}

	function onWheel(event) {
		if (!preview || preview.hidden) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		if (event.ctrlKey || preview.loading) {
			return;
		}

		var delta = event.deltaY;

		if (1 === event.deltaMode) {
			delta *= 16;
		} else if (2 === event.deltaMode) {
			delta *= 100;
		}

		var now = Date.now();

		if (now < (preview.wheelLock || 0)) {
			return;
		}

		preview.wheelAccum = (preview.wheelAccum || 0) + delta;
		window.clearTimeout(preview.wheelTimer);
		preview.wheelTimer = window.setTimeout(function () {
			preview.wheelAccum = 0;
		}, 180);

		if (Math.abs(preview.wheelAccum) < 40) {
			return;
		}

		var direction = preview.wheelAccum > 0 ? 1 : -1;

		preview.wheelAccum = 0;
		preview.wheelLock = now + 220;
		go(direction);
	}

	function onKey(event) {
		if (!preview || preview.hidden) {
			return;
		}

		if ('Escape' === event.key) {
			event.preventDefault();
			/*
			 * 灯箱可能盖在另一个弹窗上（后台选图器把文件管理卡片做成弹窗）。
			 * 关灯箱这一下必须被灯箱独占：只 stopPropagation 停不住同一节点上
			 * 后注册的监听器，那个监听器会看到 is-open 已被摘掉，顺手把下面的
			 * 弹窗也关了。stopImmediatePropagation 连同一节点的监听器一起拦住。
			 */
			event.stopImmediatePropagation();
			close();
			return;
		}

		if ('ArrowLeft' === event.key) {
			event.preventDefault();
			event.stopImmediatePropagation();
			go(-1);
			return;
		}

		if ('ArrowRight' === event.key) {
			event.preventDefault();
			event.stopImmediatePropagation();
			go(1);
		}
	}

	function build() {
		preview = doc.createElement('div');
		preview.className = 'sufm-preview';
		preview.hidden = true;
		preview.innerHTML = '<button type="button" class="sufm-preview-close" data-preview-close aria-label="关闭">×</button>' +
			'<button type="button" class="sufm-preview-nav is-prev" data-preview-prev aria-label="上一项">‹</button>' +
			'<button type="button" class="sufm-preview-nav is-next" data-preview-next aria-label="下一项">›</button>' +
			'<div class="sufm-preview-body"></div>' +
			'<div class="sufm-preview-actions" data-preview-actions hidden></div>' +
			'<div class="sufm-preview-meta"><strong data-preview-name></strong><span data-preview-count></span></div>';

		preview.addEventListener('click', function (event) {
			if (event.target.closest('[data-preview-close]') || (event.target === preview && Date.now() - (preview.openedAt || 0) > 350)) {
				close();
				return;
			}

			if (event.target.closest('[data-preview-prev]')) {
				go(-1);
				return;
			}

			if (event.target.closest('[data-preview-next]')) {
				go(1);
				return;
			}

			if (event.target.closest('[data-preview-insert]')) {
				var item = currentItem();

				if (item) {
					doc.dispatchEvent(new CustomEvent('sufm:editor-insert', { detail: { ids: [item.id] } }));
					close();
				}

				return;
			}

			if (event.target.closest('[data-preview-select]')) {
				var picked = currentItem();

				if (picked) {
					doc.dispatchEvent(new CustomEvent('sufm:picker-select', { detail: { file: picked } }));
					close();
				}

				return;
			}

			var feature = event.target.closest('[data-preview-feature]');

			if (feature) {
				item = currentItem();

				if (item) {
					doc.dispatchEvent(new CustomEvent('sufm:editor-featured', { detail: { type: feature.getAttribute('data-preview-feature'), url: item.url, name: item.name } }));
					close();
				}
			}
		});

		var swipe = null;

		preview.addEventListener('pointerdown', function (event) {
			if (0 !== event.button || event.target.closest('button')) {
				return;
			}

			swipe = { x: event.clientX, y: event.clientY, id: event.pointerId };

			try {
				preview.setPointerCapture(event.pointerId);
			} catch (e) {}
		});

		preview.addEventListener('pointerup', function (event) {
			if (!swipe || event.pointerId !== swipe.id) {
				return;
			}

			var dx = event.clientX - swipe.x;
			var dy = event.clientY - swipe.y;
			swipe = null;

			if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy)) {
				go(dx < 0 ? 1 : -1);
			}
		});

		preview.addEventListener('pointercancel', function () {
			swipe = null;
		});

		(doc.body || doc.documentElement).appendChild(preview);
	}

	function open(detail) {
		var data = detail || {};
		var file = data.file || data;
		var url = file.url;
		var mime = String(file.mime || '');

		if (!url) {
			toast('找不到可预览的地址');
			return;
		}

		if (0 !== mime.indexOf('image/') && 0 !== mime.indexOf('video/')) {
			window.open(url, '_blank', 'noopener');
			return;
		}

		var items = (Array.isArray(data.items) ? data.items : []).filter(function (item) {
			return item && item.url && /^(image|video)\//.test(String(item.mime || ''));
		});
		var index = -1;

		items.forEach(function (item, i) {
			if (item.url === url) {
				index = i;
			}
		});

		if (index < 0) {
			items.unshift({ id: file.id, url: url, mime: mime, name: file.name });
			index = 0;
		}

		if (!preview) {
			build();
		}

		preview.items = items;
		preview.index = index;
		preview.source = data.source || null;
		preview.nextCursor = Number(data.source && data.source.next) || 0;
		preview.loading = false;
		preview.mode = data.mode || (data.actions ? 'editor' : '');
		preview.selectLabel = data.selectLabel || '';
		preview.actions = Boolean(preview.mode);
		preview.wheelAccum = 0;
		preview.wheelLock = 0;
		preview.openedAt = Date.now();
		renderAt(index);
		preview.hidden = false;
		window.requestAnimationFrame(function () {
			preview.classList.add('is-open');
		});
	}

	doc.addEventListener('sufm:preview-open', function (event) {
		open(event.detail);
	});
	doc.addEventListener('wheel', onWheel, { passive: false, capture: true });
	/*
	 * window 捕获阶段早于 document 上的所有监听器，所以不管后台弹窗的
	 * keydown 是何时注册的，灯箱都能先一步吃掉 Escape / 方向键。
	 */
	window.addEventListener('keydown', onKey, true);

	window.SUFMPreview = { open: open, close: close };
}());
