(function () {
	'use strict';

	if (BX.Fg && BX.Fg.ElementTypeCrmChild) {
		BX.Fg.ElementTypeCrmChild.initAll();
		return;
	}

	BX.namespace('BX.Fg');

	BX.loadCSS('/local/js/fg/elementtypecrmchild/style.css');

	var SELECTOR = '[data-fg-crmchild]';
	var INIT_FLAG = 'data-fg-crmchild-init';

	/**
	 * Управление полем привязки к дочерним элементам CRM
	 */
	function FgCrmChild() {}

	/**
	 * Инициализация всех полей на странице
	 */
	FgCrmChild.prototype.initAll = function () {
		var nodes = document.querySelectorAll(SELECTOR);
		for (var i = 0; i < nodes.length; i++) {
			this.init(nodes[i]);
		}
	};

	/**
	 * Инициализация одного поля в контейнере
	 *
	 * @param {Element} root контейнер поля
	 */
	FgCrmChild.prototype.init = function (root) {
		if (!root || root.getAttribute(INIT_FLAG) === 'Y') {
			return;
		}

		var control = root.querySelector('[data-role="control"]');
		var inputs = root.querySelector('[data-role="inputs"]');
		var createLink = root.querySelector('[data-role="create"]');
		if (!control || !inputs) {
			return;
		}

		root.setAttribute(INIT_FLAG, 'Y');

		var cfg = {};
		try {
			cfg = JSON.parse(root.getAttribute('data-config') || '{}') || {};
		} catch (e) {
			cfg = {};
		}

		var state = {
			items: null,
			values: (cfg.items || []).slice(),
			loading: false,
			popup: null,
			query: '',
			noParent: false,
			parentIds: [],
			saveSequence: 0
		};

		/**
		 * Получение активного редактора карточки
		 */
		var getEditor = function () {
			try {
				return (window.BX && BX.Crm && BX.Crm.EntityEditor) ? BX.Crm.EntityEditor.getDefault() : null;
			} catch (e) {
				return null;
			}
		};

		/**
		 * Чтение родителя из модели карточки до сохранения
		 */
		var readParentFromModel = function () {
			try {
				var editor = getEditor();
				if (!editor || typeof editor.getModel !== 'function') {
					return 0;
				}
				var model = editor.getModel();
				if (!model || typeof model.getField !== 'function') {
					return 0;
				}
				var fieldName = 'PARENT_ID_' + cfg.parentTypeId;
				var value = model.getField(fieldName);
				if (!value) {
					value = model.getField(fieldName.toLowerCase());
				}
				return parseInt(value, 10) || 0;
			} catch (e) {
				return 0;
			}
		};

		/**
		 * Чтение родителя из контрола редактора карточки
		 */
		var readParentFromControl = function () {
			try {
				var editor = getEditor();
				if (!editor || typeof editor.getControlById !== 'function') {
					return 0;
				}
				var widget = editor.getControlById('PARENT_ID_' + cfg.parentTypeId);
				if (!widget) {
					return 0;
				}
				var value = null;
				if (typeof widget.getRuntimeValue === 'function') {
					value = widget.getRuntimeValue();
				}
				if (value === null && typeof widget.getValue === 'function') {
					value = widget.getValue();
				}
				if (Array.isArray(value)) {
					value = value.length ? value[0] : null;
				}
				if (value && typeof value === 'object') {
					value = value.VALUE || value.value || null;
				}
				if (value === null || value === undefined || value === '') {
					return 0;
				}
				var id = parseInt(value, 10) || 0;
				if (!id) {
					var raw = String(value);
					var pos = raw.lastIndexOf('_');
					id = parseInt(pos >= 0 ? raw.slice(pos + 1) : raw, 10) || 0;
				}
				return id;
			} catch (e) {
				return 0;
			}
		};

		/**
		 * Чтение родителя из полей формы карточки
		 */
		var readParentFromDom = function () {
			try {
				var fieldName = 'PARENT_ID_' + cfg.parentTypeId;
				var list = document.querySelectorAll(
					'input[name="' + fieldName + '"], input[name="' + fieldName + '[]"]'
				);
				var i, value;
				for (i = 0; i < list.length; i++) {
					value = parseInt(list[i].value, 10) || 0;
					if (value > 0) {
						return value;
					}
				}
				for (i = 0; i < list.length; i++) {
					var raw = String(list[i].value || '');
					var pos = raw.lastIndexOf('_');
					value = parseInt(pos >= 0 ? raw.slice(pos + 1) : raw, 10) || 0;
					if (value > 0) {
						return value;
					}
				}
			} catch (e) {}
			return 0;
		};

		/**
		 * Чтение родителя из ссылки на карточку
		 */
		var readParentFromLink = function () {
			var t = cfg.parentTypeId;
			var re = new RegExp('/type/' + t + '/details/(\\d+)');
			var links = document.querySelectorAll('a[href*="/type/' + t + '/details/"]');
			var fallback = 0;
			for (var i = 0; i < links.length; i++) {
				var href = String(links[i].getAttribute('href') || '');
				var m = href.match(re);
				if (!m) {
					continue;
				}
				var id = parseInt(m[1], 10) || 0;
				if (id <= 0) {
					continue;
				}
				var text = String(links[i].textContent || '').replace(/^\s+/, '');
				if (/^ID:\s*\d+/.test(text)) {
					return id;
				}
				if (!fallback) {
					fallback = id;
				}
			}
			return fallback;
		};

		/**
		 * Чтение родителя из визуального поля карточки
		 */
		var readParentFromVisual = function () {
			var t = cfg.parentTypeId;
			/**
			 * Извлечение идентификатора из текста поля
			 *
			 * @param {string} value значение поля
			 * @returns {number}
			 */
			var parseId = function (value) {
				var m = String(value || '').match(/ID:\s*(\d+)/);
				return m ? (parseInt(m[1], 10) || 0) : 0;
			};
			var i, j, id;

			// Поиск поля внутри обёртки родителя
			var wrappers = document.querySelectorAll('[id*="parent_id_' + t + '"]');
			for (i = 0; i < wrappers.length; i++) {
				var nodes = wrappers[i].querySelectorAll('input');
				for (j = 0; j < nodes.length; j++) {
					id = parseId(nodes[j].value);
					if (id > 0) {
						return id;
					}
				}
			}

			// Поиск текстового поля с идентификатором
			var inputs = document.querySelectorAll('input.ui-ctl-textbox[type="text"]');
			for (i = 0; i < inputs.length; i++) {
				id = parseId(inputs[i].value);
				if (id > 0) {
					return id;
				}
			}

			return 0;
		};

		/**
		 * Поиск родителя по всем возможным местам карточки
		 */
		var readParentBroad = function () {
			var t = cfg.parentTypeId;
			var variants = ['PARENT_ID_' + t, 'PARENT_ID_' + t + '[]', 'parent_id_' + t, 'parentId' + t];
			var i, j, nodes, v;

			for (i = 0; i < variants.length; i++) {
				nodes = document.querySelectorAll('[name="' + variants[i] + '"]');
				for (j = 0; j < nodes.length; j++) {
					v = parseInt(nodes[j].value, 10) || 0;
					if (v > 0) {
						return v;
					}
				}
			}

			for (i = 0; i < variants.length; i++) {
				try {
					var ts = (window.BX && BX.UI && BX.UI.TileSelector) ? BX.UI.TileSelector.getById(variants[i]) : null;
					if (ts) {
						var tiles = ts.getTiles() || [];
						if (tiles.length) {
							v = parseInt(tiles[0].id, 10) || 0;
							if (v > 0) {
								return v;
							}
						}
					}
				} catch (e) {}
			}

			try {
				var editor = getEditor();
				if (editor && typeof editor.getControlById === 'function') {
					for (i = 0; i < variants.length; i++) {
						var w = editor.getControlById(variants[i]);
						if (!w) {
							continue;
						}
						var val = (typeof w.getRuntimeValue === 'function') ? w.getRuntimeValue() : (typeof w.getValue === 'function' ? w.getValue() : null);
						if (Array.isArray(val)) {
							val = val.length ? val[0] : null;
						}
						if (val && typeof val === 'object') {
							val = val.VALUE || val.value || null;
						}
						v = parseInt(val, 10) || 0;
						if (v > 0) {
							return v;
						}
					}
				}
			} catch (e) {}

			nodes = document.querySelectorAll('[id*="parent_id_' + t + '"]');
			for (j = 0; j < nodes.length; j++) {
				v = parseInt(nodes[j].value, 10) || 0;
				if (v > 0) {
					return v;
				}
			}

			return 0;
		};

		/**
		 * Получение контекста карточки для загрузки списка
		 */
		var getContext = function () {
			// Текущий родитель из карточки имеет приоритет
			var parentFromCard = readParentFromLink();
			if (parentFromCard <= 0) {
				parentFromCard = readParentFromVisual();
			}
			if (parentFromCard <= 0) {
				parentFromCard = readParentFromControl();
			}
			if (parentFromCard <= 0) {
				parentFromCard = readParentFromDom();
			}
			if (parentFromCard <= 0) {
				parentFromCard = readParentFromModel();
			}
			if (parentFromCard <= 0) {
				parentFromCard = readParentBroad();
			}
			if (parentFromCard > 0) {
				return { typeId: cfg.parentTypeId, id: parentFromCard };
			}

			// Идентификатор карточки даёт родителя по сохранённой связи
			var result = { typeId: 0, id: 0 };
			try {
				var editor = getEditor();
				if (editor) {
					if (typeof editor.getEntityTypeId === 'function') {
						result.typeId = parseInt(editor.getEntityTypeId(), 10) || 0;
					}
					if (typeof editor.getEntityId === 'function') {
						result.id = parseInt(editor.getEntityId(), 10) || 0;
					}
				}
			} catch (e) {}

			if (result.id) {
				return result;
			}

			// Контекст из адреса страницы
			try {
				var params = new URLSearchParams(window.location.search);
				var pt = parseInt(params.get('parentTypeId'), 10) || 0;
				var pid = parseInt(params.get('parentId'), 10) || 0;
				if (pid > 0 && (pt === 0 || pt === cfg.parentTypeId)) {
					result.typeId = pt || cfg.parentTypeId;
					result.id = pid;
				}
			} catch (e) {}

			return result;
		};
		/**
		 * Оповещение карточки об изменении значения поля
		 */
		var notify = function () {
			try {
				BX.fireEvent(inputs, 'bxchange');
			} catch (e) {}
			try {
				BX.onCustomEvent(window, 'onUIEntityEditorUserFieldExternalChanged', [cfg.fieldName || '']);
			} catch (e) {}
		};

		/**
		 * Получение адреса тайла карты по координатам
		 *
		 * @param {number|string} lat широта
		 * @param {number|string} lon долгота
		 */
		var tileUrl = function (lat, lon) {
			lat = parseFloat(lat);
			lon = parseFloat(lon);
			if (!isFinite(lat) || !isFinite(lon) || (lat === 0 && lon === 0)) {
				return '';
			}
			var z = 15;
			var n = Math.pow(2, z);
			var x = Math.floor((lon + 180) / 360 * n);
			var latRad = lat * Math.PI / 180;
			var y = Math.floor((1 - Math.log(Math.tan(latRad) + 1 / Math.cos(latRad)) / Math.PI) / 2 * n);
			return 'https://tile.openstreetmap.org/' + z + '/' + x + '/' + y + '.png';
		};

		/**
		 * Создание плитки элемента с картой адресом и стадией
		 *
		 * @param {Object} item данные элемента
		 */
		var buildTile = function (item, linkable) {
			var tile = BX.create('span', { props: { className: 'fg-crmchild-tile' } });
			var itemUrl = (linkable === false) ? '' : (item.url || '');

			var url = tileUrl(item.latitude, item.longitude);
			var avatarClass = 'fg-crmchild-tile__avatar' + (url ? '' : ' fg-crmchild-tile__avatar--empty');
			var avatar;

			if (itemUrl) {
				avatar = BX.create('a', {
					props: { className: avatarClass },
					attrs: { href: itemUrl, target: '_blank', rel: 'noopener' }
				});
				BX.bind(avatar, 'click', function (event) {
					event.preventDefault();
					event.stopPropagation();
					if (window.BX && BX.SidePanel && BX.SidePanel.Instance) {
						BX.SidePanel.Instance.open(itemUrl);
					} else {
						window.open(itemUrl, '_blank');
					}
				});
			} else {
				avatar = BX.create('span', { props: { className: avatarClass } });
			}

			if (url) {
				avatar.style.backgroundImage = 'url("' + url + '")';
			}
			tile.appendChild(avatar);

			var body = BX.create('span', { props: { className: 'fg-crmchild-tile__body' } });
			if (itemUrl) {
				var titleLink = BX.create('a', {
					props: { className: 'fg-crmchild-tile__title' },
					attrs: { href: itemUrl, target: '_blank', rel: 'noopener' },
					text: item.title || ''
				});
				BX.bind(titleLink, 'click', function (event) {
					event.preventDefault();
					event.stopPropagation();
					if (window.BX && BX.SidePanel && BX.SidePanel.Instance) {
						BX.SidePanel.Instance.open(itemUrl);
					} else {
						window.open(itemUrl, '_blank');
					}
				});
				body.appendChild(titleLink);
			} else {
				body.appendChild(BX.create('span', {
					props: { className: 'fg-crmchild-tile__title' },
					text: item.title || ''
				}));
			}

			if (item.address) {
				body.appendChild(BX.create('span', {
					props: { className: 'fg-crmchild-tile__address' },
					text: item.address
				}));
			}

			if (item.stageName) {
				var meta = BX.create('span', { props: { className: 'fg-crmchild-tile__meta' } });
				var total = parseInt(item.stageTotal, 10) || 0;
				var index = parseInt(item.stageIndex, 10) || 0;

				if (total > 0 && index > 0) {
					var bar = BX.create('span', { props: { className: 'fg-crmchild-tile__stagebar' } });
					for (var seg = 1; seg <= total; seg++) {
						var filled = seg <= index;
						var node = BX.create('i', {
							props: { className: 'fg-crmchild-tile__stagebar-seg' + (filled ? ' is-filled' : '') }
						});
						if (filled && item.stageColor) {
							node.style.backgroundColor = item.stageColor;
						}
						bar.appendChild(node);
					}
					meta.appendChild(bar);
				}

				meta.appendChild(BX.create('span', {
					props: { className: 'fg-crmchild-tile__stagename' },
					text: item.stageName
				}));
				body.appendChild(meta);
			}

			tile.appendChild(body);

			return tile;
		};

		/**
		 * Приведение данных элемента к значению поля
		 *
		 * @param {Object} item данные элемента
		 */
		var toValueItem = function (item) {
			if (!item) {
				return null;
			}
			return {
				id: item.id,
				value: item.value || (cfg.abbr + '_' + item.id),
				title: item.title || '',
				address: item.address || '',
				latitude: item.latitude || '',
				longitude: item.longitude || '',
				stageName: item.stageName || '',
				stageColor: item.stageColor || '',
				stageIndex: item.stageIndex || 0,
				stageTotal: item.stageTotal || 0,
				url: item.url || ''
			};
		};

		/**
		 * Перестроение скрытых полей со значениями
		 */
		var syncInputs = function () {
			inputs.innerHTML = '';
			var inputName = (cfg.fieldName || '') + (cfg.multiple ? '[]' : '');
			for (var i = 0; i < state.values.length; i++) {
				inputs.appendChild(BX.create('input', {
					props: { type: 'hidden', name: inputName, value: state.values[i].value }
				}));
			}
		};

		/**
		 * Обновление значения в модели карточки чтобы сохранить его при отправке
		 *
		 * @param {Array} values значения поля
		 */
		var syncModelValue = function (values) {
			try {
				var editor = getEditor();
				var model = editor && editor.getModel ? editor.getModel() : null;
				if (!model) {
					return;
				}
				var value = cfg.multiple ? values.slice() : (values[0] || '');
				if (typeof model.setField === 'function') {
					model.setField(cfg.fieldName, value);
				} else if (typeof model.setFieldValue === 'function') {
					model.setFieldValue(cfg.fieldName, value);
				}
			} catch (e) {}
		};

		/**
		 * Сохранение значения поля на сервере
		 */
		/**
		 * Текущая карточка (сущность/ID), а не родитель из поля карточки.
		 */
		var getCardEntity = function () {
			try {
				var editor = getEditor();
				if (editor) {
					var typeId = (typeof editor.getEntityTypeId === 'function') ? (parseInt(editor.getEntityTypeId(), 10) || 0) : 0;
					var id = (typeof editor.getEntityId === 'function') ? (parseInt(editor.getEntityId(), 10) || 0) : 0;
					if (id > 0) {
						return { typeId: typeId, id: id };
					}
				}
			} catch (e) {}
			try {
				var m = String(window.location.href).match(/\/type\/(\d+)\/details\/(\d+)/);
				if (m) {
					return { typeId: parseInt(m[1], 10) || 0, id: parseInt(m[2], 10) || 0 };
				}
			} catch (e) {}
			return { typeId: 0, id: 0 };
		};

		var syncAndSave = function () {
			syncInputs();
			notify();

			var ctx = getContext();
			var card = getCardEntity();
			if (card.id > 0) {
				ctx = card;
			}
			var values = [];
			for (var i = 0; i < state.values.length; i++) {
				values.push(state.values[i].value);
			}

			// Модель обновляется всегда даже для несохранённой карточки
			syncModelValue(values);

			if (!ctx.id || !cfg.fieldName) {
				return;
			}

			// Каждое сохранение получает номер; ответ устаревшего запроса игнорируется,
			// чтобы параллельные delete/add не перезаписали друг друга.
			var saveSequence = ++state.saveSequence;

			BX.ajax.runComponentAction('fg:crm.field.element.child', 'saveValue', {
				mode: 'class',
				data: {
					entityTypeId: ctx.typeId,
					entityId: ctx.id,
					fieldName: cfg.fieldName,
					values: values
				}
			}).then(function () {
				if (saveSequence !== state.saveSequence) {
					return;
				}
				syncModelValue(values);
			}).catch(function (error) {
				if (window.console && console.error) {
					console.error('fg:crmchild saveValue', error);
				}
			});
		};

		/**
		 * Отрисовка выбранных значений
		 */
		var renderValues = function () {
			control.innerHTML = '';

			if (state.values.length === 0) {
				control.className = 'fg-crmchild__values fg-crmchild__values--empty';
				return;
			}

			control.className = 'fg-crmchild__values';

			for (var i = 0; i < state.values.length; i++) {
				(function (item) {
					var row = BX.create('span', { props: { className: 'fg-crmchild__value' } });
					row.appendChild(buildTile(item, false));

					if (cfg.canRemove) {
						var remove = BX.create('span', {
							props: { className: 'fg-crmchild__remove' },
							attrs: { title: 'Убрать', role: 'button', tabindex: '0' }
						});
						BX.bind(remove, 'click', function (event) {
							if (event) {
								event.preventDefault();
								event.stopPropagation();
							}
							removeValue(item.value);
						});
						row.appendChild(remove);
					}

					control.appendChild(row);
				})(state.values[i]);
			}
		};

		/**
		 * Добавление значения в поле
		 *
		 * @param {Object} item данные элемента
		 */
		var addValue = function (item) {
			if (!item) {
				return;
			}
			for (var i = 0; i < state.values.length; i++) {
				if (String(state.values[i].value) === String(item.value)) {
					// значение уже выбрано (например, показано из связей) —
					// всё равно сохраняем, чтобы оно попало в поле карточки
					syncAndSave();
					return;
				}
			}
			if (!cfg.multiple) {
				state.values = [];
			}
			state.values.push(item);
			renderValues();
			syncAndSave();
		};

		/**
		 * Удаление значения из поля
		 *
		 * @param {string} value значение поля
		 */
		var removeValue = function (value) {
			var next = [];
			for (var i = 0; i < state.values.length; i++) {
				if (state.values[i].value !== value) {
					next.push(state.values[i]);
				}
			}
			state.values = next;
			renderValues();
			syncAndSave();
		};

		/**
		 * Закрытие окна выбора элементов
		 */
		var closePopup = function () {
			if (state.popup) {
				state.popup.destroy();
				state.popup = null;
			}
		};

		/**
		 * Открытие окна выбора элементов
		 */
		var openPopup = function () {
			closePopup();

			var content = BX.create('div', { props: { className: 'fg-crmchild-popup' } });

			var search = BX.create('input', {
				props: { className: 'fg-crmchild-popup__search', type: 'text' },
				attrs: { placeholder: 'Поиск по названию или адресу' }
			});
			search.value = state.query || '';
			content.appendChild(search);

			var list = BX.create('div', { props: { className: 'fg-crmchild-popup__list' } });
			content.appendChild(list);

			var renderRows = function () {
				list.innerHTML = '';

				if (!state.items || state.items.length === 0) {
					list.appendChild(BX.create('div', {
						props: { className: 'fg-crmchild-popup__empty' },
						text: state.query ? 'Ничего не найдено' : 'Нет доступных объектов'
					}));

					return;
				}

				for (var i = 0; i < state.items.length; i++) {
					(function (item) {
						var row = BX.create('div', { props: { className: 'fg-crmchild-popup__row' } });
						row.appendChild(buildTile(item, false));
						BX.bind(row, 'click', function () {
							addValue(toValueItem(item));
							closePopup();
						});
						list.appendChild(row);
					})(state.items[i]);
				}
			};

			renderRows();

			var footer = BX.create('div', { props: { className: 'fg-crmchild-popup__footer' } });
			var createButton = BX.create('button', {
				props: { className: 'fg-crmchild-popup__create', type: 'button' },
				text: '+ Создать новый объект'
			});
			BX.bind(createButton, 'click', function () {
				closePopup();
				openCreate();
			});
			footer.appendChild(createButton);
			footer.appendChild(BX.create('span', {
				props: { className: 'fg-crmchild-popup__hint' },
				text: 'Если нужного элемента нет в списке'
			}));
			content.appendChild(footer);

			var searchTimer = null;
			BX.bind(search, 'input', function () {
				if (searchTimer) {
					clearTimeout(searchTimer);
				}
				searchTimer = setTimeout(function () {
					state.query = search.value;
					load(function () {
						renderRows();
					});
				}, 300);
			});

			var options = {
				id: 'fg-crmchild-popup-' + Math.random().toString(36).slice(2),
				bindElement: control,
				content: content,
				autoHide: true,
				closeByEsc: true,
				offsetTop: 4,
				width: 460,
				events: {
					onPopupClose: function () {
						state.popup = null;
					}
				}
			};

			if (BX.Main && BX.Main.Popup) {
				state.popup = new BX.Main.Popup(options);
			} else {
				state.popup = new BX.PopupWindow(options.id, control, options);
			}
			state.popup.show();

			setTimeout(function () {
				try {
					search.focus();
				} catch (e) {}
			}, 50);
		};

		var loadCallbacks = [];
		/**
		 * Вызов накопленных обработчиков после загрузки
		 */
		var flushCallbacks = function () {
			var callbacks = loadCallbacks;
			loadCallbacks = [];
			for (var i = 0; i < callbacks.length; i++) {
				try {
					callbacks[i]();
				} catch (e) {}
			}
		};

		/**
		 * Загрузка списка доступных элементов
		 *
		 * @param {Function} callback обработчик после загрузки
		 */
		var load = function (callback) {
			if (typeof callback === 'function') {
				loadCallbacks.push(callback);
			}
			if (state.loading) {
				return;
			}

			var ctx = getContext();

			// Родитель выбранный в самой карточке
			var parentIds = [];
			try {
				var cardParentId = readParentFromLink();
				if (cardParentId <= 0) {
					cardParentId = readParentFromVisual();
				}
				if (cardParentId <= 0) {
					cardParentId = readParentFromControl();
				}
				if (cardParentId <= 0) {
					cardParentId = readParentFromDom();
				}
				if (cardParentId <= 0) {
					cardParentId = readParentFromModel();
				}
				if (cardParentId <= 0) {
					cardParentId = readParentBroad();
				}
				if (cardParentId > 0) {
					parentIds.push(cardParentId);
				}
			} catch (e) {}

			state.loading = true;

			BX.ajax.runComponentAction('fg:crm.field.element.child', 'getList', {
				mode: 'class',
				data: {
					entityTypeId: cfg.entityTypeId,
					parentTypeId: cfg.parentTypeId,
					currentEntityTypeId: ctx.typeId,
					currentEntityId: ctx.id,
					query: state.query || '',
					parentIds: parentIds
				}
			}).then(function (response) {
				state.loading = false;
				state.items = (response && response.data && response.data.items) ? response.data.items : [];
				state.parentIds = (response && response.data && response.data.parentIds) ? response.data.parentIds : [];
				state.noParent = (state.parentIds.length === 0);
				updateSelectLabel();
				flushCallbacks();
			}).catch(function (error) {
				state.loading = false;
				state.items = [];
				if (window.console && console.error) {
					console.error('fg:crmchild getList', error);
				}
				flushCallbacks();
			});
		};

		/**
		 * Перечитывание списка с выбором нового элемента
		 */
		var reloadAndSelectNew = function () {
			var before = {};
			(state.items || []).forEach(function (it) {
				before[String(it.id)] = true;
			});

			load(function () {
				var newItem = null;
				for (var i = 0; i < state.items.length; i++) {
					if (!before[String(state.items[i].id)]) {
						if (!newItem || Number(state.items[i].id) > Number(newItem.id)) {
							newItem = state.items[i];
						}
					}
				}
				if (newItem) {
					addValue(toValueItem(newItem));
				}
			});
		};

		/**
		 * Запрос последнего созданного элемента
		 *
		 * @param {Function} callback обработчик с данными элемента
		 */
		var fetchNewest = function (callback) {
			var ctx = getContext();
			var parentId = 0;
			if (ctx.id && ctx.typeId === cfg.parentTypeId) {
				parentId = ctx.id;
			} else if (state.parentIds && state.parentIds.length) {
				parentId = state.parentIds[0];
			}

			BX.ajax.runComponentAction('fg:crm.field.element.child', 'getNewest', {
				mode: 'class',
				data: { entityTypeId: cfg.entityTypeId, parentTypeId: cfg.parentTypeId || 0, parentId: parentId }
			}).then(function (response) {
				callback((response && response.data && response.data.item) ? response.data.item : null);
			}).catch(function () {
				callback(null);
			});
		};

		/**
		 * Добавление созданного элемента в поле
		 *
		 * @param {number} baselineId идентификатор до создания
		 */
		var insertCreated = function (baselineId) {
			fetchNewest(function (newest) {
				if (newest && Number(newest.id) > Number(baselineId)) {
					addValue(toValueItem(newest));
					return;
				}
				reloadAndSelectNew();
			});
		};

		/**
		 * Открытие формы создания элемента
		 */
		var openCreate = function () {
			if (!cfg.createUrl) {
				return;
			}

			var ctx = getContext();
			var url = cfg.createUrl;
			var parentId = 0;
			if (ctx.id && ctx.typeId === cfg.parentTypeId) {
				parentId = ctx.id;
			} else if (state.parentIds && state.parentIds.length) {
				parentId = state.parentIds[0];
			}
			if (parentId) {
				url += (url.indexOf('?') >= 0 ? '&' : '?')
					+ 'parentTypeId=' + encodeURIComponent(cfg.parentTypeId)
					+ '&parentId=' + encodeURIComponent(parentId);
			}

			if (!(window.BX && BX.SidePanel && BX.SidePanel.Instance)) {
				window.open(url, '_blank');
				return;
			}

			fetchNewest(function (baseline) {
				var baselineId = baseline ? Number(baseline.id) : 0;

				BX.SidePanel.Instance.open(url, {
					cacheable: false,
					events: {
						onClose: function () {
							insertCreated(baselineId);
						}
					}
				});
			});
		};

		if (createLink) {
			BX.bind(createLink, 'click', function (event) {
				if (event) {
					event.preventDefault();
				}
				openCreate();
			});
		}

		/**
		 * Подпись кнопки: без родителя предлагаем сразу создать элемент.
		 */
		var updateSelectLabel = function () {
			var label = root.querySelector('[data-role="select"] .ui-tile-selector-select');
			if (!label) {
				label = root.querySelector('[data-role="select"]');
			}
			if (!label) {
				return;
			}
			label.textContent = state.noParent ? 'Создать объект' : 'Выбрать';
		};

		/**
		 * Открытие выбора или создание, если родителя ещё нет.
		 */
		var openSelect = function () {
			if (state.noParent) {
				openCreate();
				return;
			}
			load(function () {
				openPopup();
			});
		};

		var selectLink = root.querySelector('[data-role="select"]');
		if (selectLink) {
			BX.bind(selectLink, 'click', function (event) {
				if (event) {
					event.preventDefault();
					event.stopPropagation();
				}
				openSelect();
			});
		}

		// Клик по полю открывает выбор уже существующих элементов с учётом родителя
		if (control)
		{
			BX.bind(control, 'click', function (event) {
				if (event) {
					event.preventDefault();
					event.stopPropagation();
				}
				openSelect();
			});
		}

		// Перечитывание списка при смене родителя в карточке
		try {
			var editor = getEditor();
			if (editor) {
				BX.addCustomEvent(editor, 'onControlChanged', function () {
					load(function () {
						renderValues();
					});
				});
			}
		} catch (e) {}

		renderValues();
		syncInputs();
		load(function () {
			renderValues();
			syncInputs();
			var currentValues = [];
			for (var vi = 0; vi < state.values.length; vi++) {
				currentValues.push(state.values[vi].value);
			}
			// Значение из связей (когда в БД поле пустое) кладём в модель карточки,
			// чтобы оно сохранилось при сохранении карточки.
			syncModelValue(currentValues);
		});
	};

	var instance = new FgCrmChild();
	BX.Fg.ElementTypeCrmChild = instance;

	/**
	 * Запуск инициализации с отслеживанием появления полей
	 */
	var startAll = function () {
		instance.initAll();

		if (window.MutationObserver) {
			var scheduled = false;
			var observer = new MutationObserver(function () {
				if (scheduled) {
					return;
				}
				scheduled = true;
				window.setTimeout(function () {
					scheduled = false;
					instance.initAll();
				}, 50);
			});
			observer.observe(document.body, { childList: true, subtree: true });
		}
	};

	if (window.BX && BX.ready) {
		BX.ready(startAll);
	} else if (document.readyState !== 'loading') {
		startAll();
	} else {
		document.addEventListener('DOMContentLoaded', startAll);
	}
})();
