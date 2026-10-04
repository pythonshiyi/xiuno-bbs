/*!
 * bootstrap5-compat.js —— Bootstrap 4 → 5 兼容桥
 *
 * 现有模板与插件按 Bootstrap 4 的「data-toggle/data-dismiss」与 jQuery 插件
 * （.modal()/.collapse()/.tab()/.dropdown()/.tooltip()/.popover()）编写。
 * Bootstrap 5 改名为 data-bs-* 且不再提供 jQuery 插件，本桥负责：
 *   1. 自动把 data-toggle/target/dismiss/... 映射为 data-bs-*（含动态插入节点）；
 *   2. 重新提供 jQuery 插件方法，转调 Bootstrap 5 原生实例；
 *   3. 兼容 BS4 特有的 data-toggle="buttons"/"button" 按钮组行为。
 * 不覆盖 Xiuno 自定义的 $.fn.button / $.fn.alert（加载态与提示）。
 */
(function (window, document) {
	'use strict';

	if (!window.bootstrap || !window.jQuery) {
		return;
	}
	var $ = window.jQuery;

	// 需要映射的 BS4 属性 → BS5 属性
	var ATTR_MAP = {
		'data-toggle': 'data-bs-toggle',
		'data-target': 'data-bs-target',
		'data-dismiss': 'data-bs-dismiss',
		'data-ride': 'data-bs-ride',
		'data-slide': 'data-bs-slide',
		'data-slide-to': 'data-bs-slide-to',
		'data-parent': 'data-bs-parent',
		'data-interval': 'data-bs-interval',
		'data-wrap': 'data-bs-wrap',
		'data-keyboard': 'data-bs-keyboard',
		'data-pause': 'data-bs-pause',
		'data-touch': 'data-bs-touch',
		'data-backdrop': 'data-bs-backdrop',
		'data-focus': 'data-bs-focus',
		'data-content': 'data-bs-content',
		'data-placement': 'data-bs-placement',
		'data-title': 'data-bs-title',
		'data-html': 'data-bs-html',
		'data-trigger': 'data-bs-trigger',
		'data-boundary': 'data-bs-boundary',
		'data-offset': 'data-bs-offset',
		'data-delay': 'data-bs-delay',
		'data-container': 'data-bs-container',
		'data-selector': 'data-bs-selector',
		'data-template': 'data-bs-template'
	};

	// BS4 支持、BS5 已不再识别的 toggle 取值（交由下面的按钮组 shim 处理）
	var LEGACY_BUTTON_TOGGLES = {'buttons': 1, 'button': 1};

	function mapOne(el) {
		if (!el || el.nodeType !== 1 || !el.attributes) return;
		for (var oldAttr in ATTR_MAP) {
			var newAttr = ATTR_MAP[oldAttr];
			if (el.hasAttribute(oldAttr) && !el.hasAttribute(newAttr)) {
				var val = el.getAttribute(oldAttr);
				if (oldAttr === 'data-toggle' && LEGACY_BUTTON_TOGGLES[val]) {
					continue;
				}
				el.setAttribute(newAttr, val);
			}
		}
	}

	function mapTree(root) {
		if (!root || root.nodeType !== 1) return;
		mapOne(root);
		var nodes = root.querySelectorAll('[data-toggle],[data-target],[data-dismiss],[data-ride],[data-parent],[data-slide],[data-interval]');
		for (var i = 0; i < nodes.length; i++) mapOne(nodes[i]);
	}

	// 首次映射
	$(function () { mapTree(document.documentElement); });

	// 动态节点映射
	if (window.MutationObserver) {
		var mo = new MutationObserver(function (mutations) {
			for (var i = 0; i < mutations.length; i++) {
				var added = mutations[i].addedNodes;
				for (var j = 0; j < added.length; j++) {
					if (added[j].nodeType === 1) mapTree(added[j]);
				}
			}
		});
		$(function () {
			mo.observe(document.body, {childList: true, subtree: true});
		});
	}

	function inst(Cls, el, opts) {
		if (opts) return Cls.getOrCreateInstance(el, opts);
		return Cls.getOrCreateInstance(el);
	}

	// ---- 新增的 jQuery 插件桥（BS5 不再提供） ----
	if (window.bootstrap.Modal) {
		$.fn.modal = function (action) {
			action = action || 'toggle';
			return this.each(function () {
				mapTree(this);
				var m = inst(window.bootstrap.Modal, this);
				if (action === 'show' || action === 'toggle') m.show();
				else if (action === 'hide') m.hide();
				else if (action === 'dispose') { try { m.dispose(); } catch (e) {} }
				else if (action === 'handleUpdate') { /* BS4 noop */ }
			});
		};
	}

	if (window.bootstrap.Collapse) {
		$.fn.collapse = function (action) {
			action = action || 'toggle';
			return this.each(function () {
				var c = inst(window.bootstrap.Collapse, this, {toggle: false});
				if (action === 'show') c.show();
				else if (action === 'hide') c.hide();
				else if (action === 'toggle') c.toggle();
				else if (action === 'dispose') { try { c.dispose(); } catch (e) {} }
			});
		};
	}

	if (window.bootstrap.Tab) {
		$.fn.tab = function (action) {
			return this.each(function () {
				var t = inst(window.bootstrap.Tab, this);
				action === 'show' ? t.show() : t.show();
			});
		};
	}

	if (window.bootstrap.Dropdown) {
		$.fn.dropdown = function (action) {
			action = action || 'toggle';
			return this.each(function () {
				var d = inst(window.bootstrap.Dropdown, this);
				if (action === 'toggle') d.toggle();
				else if (action === 'show') d.show();
				else if (action === 'hide') d.hide();
				else if (action === 'update') { /* noop */ }
			});
		};
	}

	if (window.bootstrap.Tooltip) {
		$.fn.tooltip = function (action) {
			return this.each(function () {
				try {
					var t = inst(window.bootstrap.Tooltip, this);
					if (action === 'show') t.show();
					else if (action === 'hide') t.hide();
					else if (action === 'dispose') t.dispose();
					else if (typeof action === 'object') inst(window.bootstrap.Tooltip, this, action);
				} catch (e) {}
			});
		};
	}

	if (window.bootstrap.Popover) {
		$.fn.popover = function (action) {
			return this.each(function () {
				try {
					var p = inst(window.bootstrap.Popover, this);
					if (action === 'show') p.show();
					else if (action === 'hide') p.hide();
					else if (action === 'dispose') p.dispose();
					else if (typeof action === 'object') inst(window.bootstrap.Popover, this, action);
				} catch (e) {}
			});
		};
	}

	if (window.bootstrap.Carousel) {
		$.fn.carousel = function (action) {
			return this.each(function () {
				var c = inst(window.bootstrap.Carousel, this);
				if (action === 'cycle') c.cycle();
				else if (action === 'pause') c.pause();
				else if (typeof action === 'number') c.to(action);
				else if (action === 'prev') c.prev();
				else if (action === 'next') c.next();
			});
		};
	}

	// ---- BS4 data-toggle="buttons"/"button" 行为 shim ----
	$(document)
		.on('click.bs5compat', '[data-toggle="buttons"] .btn', function (e) {
			var $btn = $(this);
			var $group = $btn.closest('[data-toggle="buttons"]');
			var $radio = $group.find('input[type="radio"]');
			if ($radio.length) {
				$group.find('.btn').removeClass('active');
				$btn.addClass('active');
				$btn.find('input').prop('checked', true).trigger('change');
			} else {
				$btn.toggleClass('active');
				$btn.find('input[type="checkbox"]').prop('checked', $btn.hasClass('active')).trigger('change');
			}
			// 交给原生 input 处理时避免重复切换
			if ($btn.find('input').length) e.preventDefault();
		})
		.on('click.bs5compat', '[data-toggle="button"]', function (e) {
			var $btn = $(this);
			if ($btn.find('input').length) e.preventDefault();
			$btn.toggleClass('active');
			$btn.find('input[type="checkbox"]').prop('checked', $btn.hasClass('active')).trigger('change');
		});

	// 暴露给需要手动调用的场景
	window.XnBs5 = {mapTree: mapTree};
})(window, document);
