;(function ()
{
	'use strict';

	if (typeof BX === 'undefined' || !BX.Location || !BX.Location.Core || !BX.Location.Source)
	{
		return;
	}

	BX.namespace('BX.Fg');

	if (BX.Fg.ProektyMap)
	{
		return;
	}

	var Core = BX.Location.Core;
	var SourceFactory = BX.Location.Source.Factory;
	var Location = Core.Location;
	var ControlMode = Core.ControlMode;

	// Стартовый вид Россия целиком
	var DEFAULT_LAT = 61.5;
	var DEFAULT_LON = 99.0;
	var DEFAULT_ZOOM = 3;

	var CLUSTER_SIZE = 56;
	var ACTION_LIMIT = 3000;
	var MISSING_LIMIT = 200;

	var pickerUid = 0;

	/**
	 * Экранирование HTML-символов в строке
	 *
	 * @param {*} value исходное значение
	 * @returns {string}
	 */
	function escapeHtml(value)
	{
		return String(value === null || value === undefined ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	/**
	 * Приведение строки к нижнему регистру с заменой ё на е
	 *
	 * @param {*} value исходное значение
	 * @returns {string}
	 */
	function normalize(value)
	{
		return String(value === null || value === undefined ? '' : value)
			.toLowerCase()
			.replace(/ё/g, 'е')
			.trim();
	}

	/**
	 * Выбор правильной формы слова по числу
	 *
	 * @param {number} count количество
	 * @param {string} one форма для 1
	 * @param {string} few форма для 2-4
	 * @param {string} many форма для 5+
	 * @returns {string}
	 */
	function plural(count, one, few, many)
	{
		var mod10 = count % 10;
		var mod100 = count % 100;

		if (mod10 === 1 && mod100 !== 11)
		{
			return one;
		}

		if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20))
		{
			return few;
		}

		return many;
	}

	/**
	 * Создание debounce-обёртки над функцией
	 *
	 * @param {Function} fn целевая функция
	 * @param {number} delay задержка в мс
	 * @returns {Function}
	 */
	function debounce(fn, delay)
	{
		var timer = null;

		return function ()
		{
			var args = arguments;
			var context = this;

			clearTimeout(timer);
			timer = setTimeout(function ()
			{
				fn.apply(context, args);
			}, delay);
		};
	}

	/**
	 * Поиск ближайшего родителя по CSS-селектору
	 *
	 * @param {Element} node начальный узел
	 * @param {string} selector CSS-селектор
	 * @returns {?Element}
	 */
	function closest(node, selector)
	{
		while (node && node !== document)
		{
			if (node.nodeType === 1 && node.matches(selector))
			{
				return node;
			}

			node = node.parentNode;
		}

		return null;
	}

	/**
	 * Создание выпадающего выбора сущности с поиском
	 *
	 * @param {Element} root контейнер для контроля
	 * @param {Object} params параметры инициализации
	 */
	function Picker(root, params)
	{
		this.root = root;
		this.multiple = root.getAttribute('data-multiple') === '1';
		this.placeholder = String(root.getAttribute('data-placeholder') || 'Все');
		this.items = [];
		this.value = this.multiple ? [] : '';
		this.onChange = params && params.onChange ? params.onChange : function () {};
		this.dropdown = null;
		this.searchInput = null;
		this.itemsNode = null;
		this.externalFilter = null;
		this.isOpen = false;
		this.activeIndex = -1;
		this.uid = 'fg-picker-' + (++pickerUid);

		try
		{
			this.items = JSON.parse(root.getAttribute('data-items') || '[]');
		}
		catch (e)
		{
			this.items = [];
		}

		this.build();
	}

	/**
	 * Создание DOM-структуры контрола выбора
	 */
	Picker.prototype.build = function ()
	{
		var self = this;

		// Контрол в разметке Б24 из ui-ctl и уголка
		this.control = document.createElement('div');
		this.control.className = 'ui-ctl ui-ctl-after-icon ui-ctl-dropdown ui-ctl-w100 fg-map-picker__control';
		this.control.setAttribute('role', 'combobox');
		this.control.setAttribute('tabindex', '0');
		this.control.setAttribute('aria-haspopup', 'listbox');
		this.control.setAttribute('aria-expanded', 'false');
		this.control.setAttribute('aria-label', this.placeholder);

		this.label = document.createElement('input');
		this.label.type = 'text';
		this.label.readOnly = true;
		this.label.tabIndex = -1;
		this.label.className = 'ui-ctl-element fg-map-picker__label';
		this.label.value = this.placeholder;
		this.control.appendChild(this.label);

		var angle = document.createElement('span');
		angle.className = 'ui-ctl-after ui-ctl-icon-angle';
		angle.setAttribute('aria-hidden', 'true');
		this.control.appendChild(angle);

		/**
		 * Переключение открытия и закрытия дропдауна
		 *
		 * @param {Event} event событие мыши или клавиатуры
		 */
		var toggle = function (event)
		{
			event.preventDefault();
			event.stopPropagation();

			if (self.isOpen)
			{
				self.close();
			}
			else
			{
				self.open();
			}
		};

		this.control.addEventListener('click', toggle);
		this.control.addEventListener('keydown', function (event)
		{
			if (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown')
			{
				toggle(event);
			}
			else if (event.key === 'Escape')
			{
				self.close();
			}
		});

		this.root.appendChild(this.control);
	};

	/**
	 * Установка внешнего фильтра видимости элементов
	 *
	 * @param {Function} filter предикт для элемента
	 */
	Picker.prototype.setFilter = function (filter)
	{
		this.externalFilter = filter;
	};

	/**
	 * Получение списка видимых элементов с учётом внешнего фильтра
	 *
	 * @returns {Array}
	 */
	Picker.prototype.getVisibleItems = function ()
	{
		var filter = this.externalFilter;

		return this.items.filter(function (item)
		{
			return !filter || filter(item);
		});
	};

	/**
	 * Позиционирование дропдауна относительно контрола
	 */
	Picker.prototype.position = function ()
	{
		if (!this.dropdown)
		{
			return;
		}

		var rect = this.control.getBoundingClientRect();
		var width = Math.max(180, Math.round(rect.width));
		var left = Math.round(Math.min(rect.left, window.innerWidth - width - 8));

		this.dropdown.style.left = Math.max(8, left) + 'px';
		this.dropdown.style.width = width + 'px';

		var height = this.dropdown.getBoundingClientRect().height;
		var top = rect.bottom + 4;

		// Раскрытие вверх при нехватке места снизу
		if (top + height > window.innerHeight - 8)
		{
			top = Math.max(8, rect.top - 4 - height);
		}

		this.dropdown.style.top = Math.round(top) + 'px';
	};

	/**
	 * Открытие выпадающего списка с поиском
	 */
	Picker.prototype.open = function ()
	{
		var self = this;

		this.close();
		this.isOpen = true;
		this.activeIndex = -1;

		var dropdown = document.createElement('div');
		dropdown.className = 'fg-map-picker__dropdown';
		dropdown.id = this.uid + '-list';
		dropdown.setAttribute('role', 'listbox');

		var searchWrap = document.createElement('div');
		searchWrap.className = 'fg-map-picker__search';

		var input = document.createElement('input');
		input.type = 'search';
		input.className = 'ui-ctl-element';
		input.placeholder = 'Поиск';
		input.autocomplete = 'off';
		input.setAttribute('aria-label', 'Поиск по списку');
		searchWrap.appendChild(input);
		dropdown.appendChild(searchWrap);

		var list = document.createElement('div');
		list.className = 'fg-map-picker__list';
		list.setAttribute('role', 'presentation');
		dropdown.appendChild(list);

		this.searchInput = input;
		this.itemsNode = list;
		this.dropdown = dropdown;

		document.body.appendChild(dropdown);
		this.renderItems('');
		this.position();

		this.control.setAttribute('aria-expanded', 'true');
		this.control.setAttribute('aria-controls', dropdown.id);

		input.addEventListener('input', function ()
		{
			self.activeIndex = -1;
			self.renderItems(input.value);
		});

		input.addEventListener('keydown', function (event)
		{
			if (event.key === 'ArrowDown' || event.key === 'ArrowUp')
			{
				event.preventDefault();
				self.moveActive(event.key === 'ArrowDown' ? 1 : -1);
			}
			else if (event.key === 'Enter')
			{
				event.preventDefault();

				var active = self.itemsNode
					? self.itemsNode.querySelector('.fg-map-picker__item.is-active')
					: null;

				if (active)
				{
					active.click();
				}
			}
			else if (event.key === 'Escape')
			{
				event.preventDefault();
				self.close();
				self.control.focus();
			}
		});

		dropdown.addEventListener('click', function (event)
		{
			event.stopPropagation();
		});

		/**
		 * Перепозиционирование дропдауна при скролле и ресайзе
		 */
		this.repositionHandler = function ()
		{
			self.position();
		};
		window.addEventListener('resize', this.repositionHandler);
		document.addEventListener('scroll', this.repositionHandler, true);

		setTimeout(function ()
		{
			if (self.isOpen)
			{
				input.focus();
			}
		}, 50);

		/**
		 * Закрытие дропдауна кликом вне поля
		 *
		 * @param {Event} event событие клика
		 */
		this.outsideHandler = function (event)
		{
			if (
				self.dropdown
				&& !self.dropdown.contains(event.target)
				&& event.target !== self.control
				&& !self.control.contains(event.target)
			)
			{
				self.close();
			}
		};
		document.addEventListener('mousedown', this.outsideHandler);
	};

	/**
	 * Перемещение активной строки в списке по стрелкам
	 *
	 * @param {number} delta смещение
	 */
	Picker.prototype.moveActive = function (delta)
	{
		if (!this.itemsNode)
		{
			return;
		}

		var buttons = Array.prototype.slice.call(
			this.itemsNode.querySelectorAll('.fg-map-picker__item')
		);

		if (buttons.length === 0)
		{
			return;
		}

		this.activeIndex = (this.activeIndex + delta + buttons.length) % buttons.length;

		buttons.forEach(function (button, index)
		{
			button.classList.toggle('is-active', index === this.activeIndex);
		}, this);

		buttons[this.activeIndex].scrollIntoView({ block: 'nearest' });
	};

	/**
	 * Закрытие выпадающего списка и снятие обработчиков
	 */
	Picker.prototype.close = function ()
	{
		if (this.dropdown && this.dropdown.parentNode)
		{
			this.dropdown.parentNode.removeChild(this.dropdown);
		}

		this.dropdown = null;
		this.itemsNode = null;
		this.searchInput = null;
		this.isOpen = false;
		this.activeIndex = -1;

		if (this.control)
		{
			this.control.setAttribute('aria-expanded', 'false');
		}

		if (this.outsideHandler)
		{
			document.removeEventListener('mousedown', this.outsideHandler);
			this.outsideHandler = null;
		}

		if (this.repositionHandler)
		{
			window.removeEventListener('resize', this.repositionHandler);
			document.removeEventListener('scroll', this.repositionHandler, true);
			this.repositionHandler = null;
		}
	};

	/**
	 * Проверка выбранности значения
	 *
	 * @param {string} value проверяемое значение
	 * @returns {boolean}
	 */
	Picker.prototype.isSelected = function (value)
	{
		if (this.multiple)
		{
			return this.value.indexOf(value) !== -1;
		}

		return String(this.value) === String(value);
	};

	/**
	 * Обработка выбора или снятия выбора с элемента
	 *
	 * @param {string} value значение элемента
	 */
	Picker.prototype.pick = function (value)
	{
		var key = String(value);

		if (this.multiple)
		{
			var index = this.value.indexOf(key);

			if (index === -1)
			{
				this.value.push(key);
			}
			else
			{
				this.value.splice(index, 1);
			}
		}
		else
		{
			this.value = String(this.value) === key ? '' : key;
			this.close();
		}

		this.updateLabel();
		this.renderItems(this.searchInput ? this.searchInput.value : '');
		this.onChange(this.getValue());
	};

	/**
	 * Получение текущего значения
	 *
	 * @returns {Array|string}
	 */
	Picker.prototype.getValue = function ()
	{
		return this.multiple ? this.value.slice() : this.value;
	};

	/**
	 * Установка значения программно
	 *
	 * @param {Array|string} value новое значение
	 */
	Picker.prototype.setValue = function (value)
	{
		this.value = this.multiple
			? (Array.isArray(value) ? value.map(String) : [])
			: (value ? String(value) : '');

		this.updateLabel();

		if (this.isOpen)
		{
			this.renderItems(this.searchInput ? this.searchInput.value : '');
		}
	};

	/**
	 * Сброс значения на пустое
	 *
	 * @param {boolean} silent без вызова onChange
	 */
	Picker.prototype.reset = function (silent)
	{
		this.value = this.multiple ? [] : '';
		this.updateLabel();

		if (this.isOpen)
		{
			this.renderItems(this.searchInput ? this.searchInput.value : '');
		}

		if (!silent)
		{
			this.onChange(this.getValue());
		}
	};

	/**
	 * Обновление текстовой подписи контрола по текущему значению
	 */
	Picker.prototype.updateLabel = function ()
	{
		if (this.multiple)
		{
			if (this.value.length === 0)
			{
				this.label.value = this.placeholder;
				this.label.title = '';
				this.control.classList.remove('fg-map-picker__control--filled');
			}
			else
			{
				var names = [];

				for (var i = 0; i < this.value.length; i++)
				{
					var found = null;

					for (var j = 0; j < this.items.length; j++)
					{
						if (String(this.items[j].v) === String(this.value[i]))
						{
							found = this.items[j];
							break;
						}
					}

					names.push(found ? found.t : this.value[i]);
				}

				this.label.value = names.length > 2 ? (names.length + ' выбрано') : names.join(', ');
				this.label.title = names.join(', ');
				this.control.classList.add('fg-map-picker__control--filled');
			}

			return;
		}

		if (this.value === '' || this.value === null)
		{
			this.label.value = this.placeholder;
			this.label.title = '';
			this.control.classList.remove('fg-map-picker__control--filled');

			return;
		}

		var selected = null;

		for (var k = 0; k < this.items.length; k++)
		{
			if (String(this.items[k].v) === String(this.value))
			{
				selected = this.items[k];
				break;
			}
		}

		this.label.value = selected ? selected.t : this.placeholder;
		this.label.title = selected ? selected.t : '';
		this.control.classList.add('fg-map-picker__control--filled');
	};

	/**
	 * Отрисовка списка элементов дропдауна с фильтром по поиску
	 *
	 * @param {string} query строка поиска
	 */
	Picker.prototype.renderItems = function (query)
	{
		if (!this.itemsNode)
		{
			return;
		}

		var self = this;
		var search = normalize(query);
		var items = this.getVisibleItems();
		var fragment = document.createDocumentFragment();

		if (this.multiple && this.value.length > 0)
		{
			var clearButton = document.createElement('button');
			clearButton.type = 'button';
			clearButton.className = 'fg-map-picker__item fg-map-picker__clear';
			clearButton.innerHTML = '<span class="fg-map-picker__text">Сбросить выбор</span>';
			clearButton.addEventListener('click', function ()
			{
				self.value = [];
				self.updateLabel();
				self.renderItems(self.searchInput ? self.searchInput.value : '');
				self.onChange([]);
			});
			fragment.appendChild(clearButton);
		}

		if (!this.multiple)
		{
			var allButton = document.createElement('button');
			allButton.type = 'button';
			allButton.className = 'fg-map-picker__item' + (this.value === '' ? ' is-selected' : '');
			allButton.setAttribute('role', 'option');
			allButton.setAttribute('aria-selected', this.value === '' ? 'true' : 'false');
			allButton.innerHTML = '<span class="fg-map-picker__text">' + escapeHtml(this.placeholder) + '</span>';
			allButton.addEventListener('click', function ()
			{
				self.value = '';
				self.updateLabel();
				self.close();
				self.onChange('');
			});
			fragment.appendChild(allButton);
		}

		var shown = 0;

		items.forEach(function (item)
		{
			if (search !== '' && normalize(item.t).indexOf(search) === -1)
			{
				return;
			}

			shown++;

			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'fg-map-picker__item' + (self.isSelected(item.v) ? ' is-selected' : '');
			button.setAttribute('role', 'option');
			button.setAttribute('aria-selected', self.isSelected(item.v) ? 'true' : 'false');

			var text = document.createElement('span');
			text.className = 'fg-map-picker__text';
			text.textContent = item.t;
			button.appendChild(text);

			if (self.multiple && self.isSelected(item.v))
			{
				var check = document.createElement('span');
				check.className = 'fg-map-picker__check';
				check.setAttribute('aria-hidden', 'true');
				button.appendChild(check);
			}

			if (item.c)
			{
				var count = document.createElement('span');
				count.className = 'fg-map-picker__count';
				count.textContent = item.c;
				button.appendChild(count);
			}

			button.addEventListener('click', function ()
			{
				self.pick(item.v);
			});

			fragment.appendChild(button);
		});

		if (shown === 0)
		{
			var empty = document.createElement('div');
			empty.className = 'fg-map-picker__empty';
			empty.textContent = 'Ничего не найдено';
			fragment.appendChild(empty);
		}

		this.itemsNode.innerHTML = '';
		this.itemsNode.appendChild(fragment);
		this.activeIndex = -1;
	};

	/**
	 * Создание страницы карты объектов с фильтрами и карточкой
	 *
	 * @param {Object} params параметры инициализации
	 */
	function ProektyMap(params)
	{
		this.root = params.root;
		this.side = this.root.querySelector('[data-role="side"]');
		this.canvas = this.root.querySelector('[data-role="map"]');
		this.counterNode = this.root.querySelector('[data-role="counter"]');
		this.resultsNode = this.root.querySelector('[data-role="results"]');
		this.detailsNode = this.root.querySelector('[data-role="details"]');
		this.searchInput = this.root.querySelector('[data-role="search"]');
		this.resetButton = this.root.querySelector('[data-role="reset"]');
		this.resetCountNode = this.root.querySelector('[data-role="reset-count"]');
		this.activeNode = this.root.querySelector('[data-role="active"]');
		this.filtersToggle = this.root.querySelector('[data-role="filters-toggle"]');
		this.filtersCountNode = this.root.querySelector('[data-role="filters-count"]');
		this.fitButton = this.root.querySelector('[data-role="fit-all"]');
		this.legendNode = this.root.querySelector('[data-role="legend"]');
		this.noticeNode = this.root.querySelector('[data-role="notice"]');
		this.withoutCountNode = this.root.querySelector('[data-role="without-count"]');
		this.sumFromInput = this.root.querySelector('[data-role="sum-from"]');
		this.sumToInput = this.root.querySelector('[data-role="sum-to"]');
		this.modeButtons = Array.prototype.slice.call(
			this.root.querySelectorAll('[data-role="point-mode"] [data-mode]')
		);

		this.detailUrl = String(this.root.getAttribute('data-url-detail') || '');
		this.projectUrl = String(this.root.getAttribute('data-url-project') || '/page/proekty/proekty_2/type/185/details/#ID#/');
		this.requestsListUrl = String(this.root.getAttribute('data-url-requests-list') || '/page/proekty/proektnye_zaprosy/');
		this.proposalsListUrl = String(this.root.getAttribute('data-url-proposals-list') || '/page/proekty/proektnye_predlozheniya/');

		this.mapService = null;
		this.map = null;
		this.markerLayer = null;

		this.points = [];
		this.total = 0;
		this.truncated = false;
		this.missingTotal = parseInt(this.root.getAttribute('data-without-point') || '0', 10) || 0;
		this.requestId = 0;
		this.detailsRequestId = 0;
		this.searchTimer = null;
		this.sumTimer = null;
		this.pointMode = 'with';
		this.selectedId = 0;
		this.autoFit = true;
		this.detailsOpen = false;
		this.lastFocus = null;
		this.pointCache = {};
		this.pickers = {};

		this.bindFilters();
		this.restoreFromUrl();
		this.initMap();
		this.syncUi();
		this.load();
	}

	/**
	 * Инициализация обработчиков фильтров и кнопок страницы
	 */
	ProektyMap.prototype.bindFilters = function ()
	{
		var self = this;

		['project', 'responsible', 'region', 'locality', 'type', 'stage'].forEach(function (role)
		{
			var node = self.root.querySelector('[data-role="' + role + '"]');

			if (!node)
			{
				return;
			}

			self.pickers[role] = new Picker(node, {
				onChange: function ()
				{
					if (role === 'region')
					{
						self.syncLocalities();
					}

					if (role === 'locality')
					{
						self.applyCityRegion();
					}

					self.onFilterChange();
				}
			});
		});

		if (this.searchInput)
		{
			this.searchInput.addEventListener('input', debounce(function ()
			{
				self.onFilterChange();
			}, 350));
		}

		var onSumChange = debounce(function ()
		{
			self.onFilterChange();
		}, 500);

		if (this.sumFromInput)
		{
			this.sumFromInput.addEventListener('input', onSumChange);
		}

		if (this.sumToInput)
		{
			this.sumToInput.addEventListener('input', onSumChange);
		}

		if (this.resetButton)
		{
			this.resetButton.addEventListener('click', function ()
			{
				self.resetAll();
			});
		}

		this.modeButtons.forEach(function (button)
		{
			button.addEventListener('click', function ()
			{
				self.setPointMode(button.getAttribute('data-mode') || 'with');
			});
		});

		if (this.filtersToggle)
		{
			this.filtersToggle.addEventListener('click', function ()
			{
				var open = self.root.classList.toggle('fg-map-page--filters-open');
				self.filtersToggle.setAttribute('aria-expanded', open ? 'true' : 'false');

				if (window.innerWidth <= 900)
				{
					if (open)
					{
						document.body.classList.add('fg-map-body-lock');
					}
					else if (!self.detailsOpen)
					{
						document.body.classList.remove('fg-map-body-lock');
					}
				}
			});
		}

		var filtersClose = this.root.querySelector('[data-role="filters-close"]');

		if (filtersClose)
		{
			filtersClose.addEventListener('click', function ()
			{
				self.root.classList.remove('fg-map-page--filters-open');

				if (self.filtersToggle)
				{
					self.filtersToggle.setAttribute('aria-expanded', 'false');
				}

				if (!self.detailsOpen)
				{
					document.body.classList.remove('fg-map-body-lock');
				}
			});
		}

		if (this.fitButton)
		{
			this.fitButton.addEventListener('click', function ()
			{
				self.autoFit = true;
				self.fitToPoints(self.points);
				self.autoFit = false;
			});
		}

		if (this.activeNode)
		{
			this.activeNode.addEventListener('click', function (event)
			{
				var button = closest(event.target, '[data-clear]');

				if (!button)
				{
					return;
				}

				self.clearFilter(button.getAttribute('data-clear'));
			});
		}

		// Закрытие шторки фильтров кликом по затемнению
		this.root.addEventListener('click', function (event)
		{
			if (
				event.target === self.root
				&& self.root.classList.contains('fg-map-page--filters-open')
			)
			{
				self.root.classList.remove('fg-map-page--filters-open');

				if (self.filtersToggle)
				{
					self.filtersToggle.setAttribute('aria-expanded', 'false');
				}

				if (!self.detailsOpen)
				{
					document.body.classList.remove('fg-map-body-lock');
				}
			}
		});

		document.addEventListener('keydown', function (event)
		{
			if (event.key === 'Escape' && self.detailsOpen)
			{
				self.closeDetails();
			}
		});

		// Добавление rel noopener к ссылкам в карточке
		if (this.detailsNode)
		{
			this.detailsNode.addEventListener('click', function (event)
			{
				var link = closest(event.target, 'a[target="_blank"]');

				if (link)
				{
					link.setAttribute('rel', 'noopener');
				}
			});
		}
	};

	/**
	 * Восстановление состояния фильтров из URL
	 */
	ProektyMap.prototype.restoreFromUrl = function ()
	{
		var params;

		try
		{
			params = new URLSearchParams(window.location.search);
		}
		catch (e)
		{
			return;
		}

		/**
		 * Получение строкового параметра из query
		 *
		 * @param {string} name имя параметра
		 * @returns {string}
		 */
		var get = function (name)
		{
			return String(params.get(name) || '').trim();
		};
		/**
		 * Получение списка значений из параметра query
		 *
		 * @param {string} name имя параметра
		 * @returns {Array}
		 */
		var getList = function (name)
		{
			var raw = get(name);

			return raw === '' ? [] : raw.split(',').filter(function (value)
			{
				return value !== '';
			});
		};

		if (this.pickers.project)
		{
			this.pickers.project.setValue(get('project'));
		}

		if (this.pickers.responsible)
		{
			this.pickers.responsible.setValue(get('responsible'));
		}

		if (this.pickers.region)
		{
			this.pickers.region.setValue(get('region'));
			this.syncLocalities();
		}

		if (this.pickers.locality)
		{
			var localityValue = get('locality');
			var cityPicker = this.pickers.locality;

			if (localityValue !== '')
			{
				var exact = false;

				for (var i = 0; i < cityPicker.items.length; i++)
				{
					if (String(cityPicker.items[i].v) === localityValue)
					{
						exact = true;
						break;
					}
				}

				// Подбор варианта города по региону для старых ссылок
				if (!exact)
				{
					var regionValue = get('region');

					for (var j = 0; j < cityPicker.items.length; j++)
					{
						var cityItem = cityPicker.items[j];

						if (
							String(cityItem.n || '') === localityValue
							&& (regionValue === '' || String(cityItem.r) === regionValue)
						)
						{
							localityValue = cityItem.v;
							break;
						}
					}
				}
			}

			cityPicker.setValue(localityValue);
		}

		if (this.pickers.type)
		{
			this.pickers.type.setValue(getList('type'));
		}

		if (this.pickers.stage)
		{
			this.pickers.stage.setValue(getList('stage'));
		}

		if (this.searchInput)
		{
			this.searchInput.value = get('search');
		}

		if (this.sumFromInput)
		{
			this.sumFromInput.value = get('sumFrom');
		}

		if (this.sumToInput)
		{
			this.sumToInput.value = get('sumTo');
		}

		if (get('mode') === 'without')
		{
			this.setPointMode('without', true);
		}
		else
		{
			this.setPointMode('with', true);
		}
	};

	/**
	 * Синхронизация списка населённых пунктов с выбранным регионом
	 */
	ProektyMap.prototype.syncLocalities = function ()
	{
		var region = this.pickers.region ? String(this.pickers.region.getValue() || '') : '';
		var city = this.pickers.locality;

		if (!city)
		{
			return;
		}

		city.setFilter(function (item)
		{
			return region === '' || String(item.r) === region;
		});

		if (city.getValue() !== '')
		{
			var visible = city.getVisibleItems().some(function (item)
			{
				return String(item.v) === String(city.getValue());
			});

			if (!visible)
			{
				city.setValue('');
			}
		}
	};

	/**
	 * Подстановка региона из значения города при пустом регионе
	 */
	ProektyMap.prototype.applyCityRegion = function ()
	{
		var city = this.pickers.locality;
		var region = this.pickers.region;

		if (!city || !region)
		{
			return;
		}

		var value = String(city.getValue() || '');

		if (value === '' || String(region.getValue() || '') !== '')
		{
			return;
		}

		var item = null;

		for (var i = 0; i < city.items.length; i++)
		{
			if (String(city.items[i].v) === value)
			{
				item = city.items[i];
				break;
			}
		}

		if (item && item.r)
		{
			region.setValue(item.r);
			this.syncLocalities();
		}
	};

	/**
	 * Сборка объекта фильтров из текущих значений контролов
	 *
	 * @returns {Object}
	 */
	ProektyMap.prototype.getFilter = function ()
	{
		var sumFrom = this.sumFromInput ? String(this.sumFromInput.value || '').trim() : '';
		var sumTo = this.sumToInput ? String(this.sumToInput.value || '').trim() : '';
		var locality = this.pickers.locality ? String(this.pickers.locality.getValue() || '') : '';
		var localitySeparator = locality.lastIndexOf('|');

		// Отсечение кода региона из составного значения города
		if (localitySeparator !== -1)
		{
			locality = locality.slice(0, localitySeparator);
		}

		return {
			projectId: parseInt(this.pickers.project ? this.pickers.project.getValue() : 0, 10) || 0,
			responsibleId: parseInt(this.pickers.responsible ? this.pickers.responsible.getValue() : 0, 10) || 0,
			regionCode: this.pickers.region ? String(this.pickers.region.getValue() || '') : '',
			locality: locality,
			typeId: this.pickers.type ? (this.pickers.type.getValue() || []).map(function (value)
			{
				return parseInt(value, 10);
			}) : [],
			stageId: this.pickers.stage ? (this.pickers.stage.getValue() || []) : [],
			search: this.searchInput ? this.searchInput.value.trim() : '',
			sumFrom: sumFrom === '' ? '' : Number(sumFrom),
			sumTo: sumTo === '' ? '' : Number(sumTo)
		};
	};

	/**
	 * Обработка изменения любого фильтра с перезагрузкой данных
	 */
	ProektyMap.prototype.onFilterChange = function ()
	{
		this.autoFit = true;
		this.closeDetails();
		this.syncUi();
		this.load();

		if (this.root.classList.contains('fg-map-page--filters-open') && window.innerWidth > 900)
		{
			this.root.classList.remove('fg-map-page--filters-open');

			if (this.filtersToggle)
			{
				this.filtersToggle.setAttribute('aria-expanded', 'false');
			}
		}
	};

	/**
	 * Установка режима отображения точек с или без координат
	 *
	 * @param {string} mode режим with или without
	 * @param {boolean} silent без перезагрузки данных
	 */
	ProektyMap.prototype.setPointMode = function (mode, silent)
	{
		this.pointMode = mode === 'without' ? 'without' : 'with';

		this.modeButtons.forEach(function (button)
		{
			var active = button.getAttribute('data-mode') === this.pointMode;
			button.classList.toggle('is-active', active);
			button.setAttribute('aria-selected', active ? 'true' : 'false');
		}, this);

		this.root.classList.toggle('fg-map-page--without', this.pointMode === 'without');
		this.autoFit = true;
		this.closeDetails();

		if (!silent)
		{
			this.syncUi();
			this.load();
		}
	};

	/**
	 * Сброс отдельного фильтра по роли
	 *
	 * @param {string} role идентификатор фильтра
	 */
	ProektyMap.prototype.clearFilter = function (role)
	{
		if (role === 'search' && this.searchInput)
		{
			this.searchInput.value = '';
		}
		else if (role === 'sum')
		{
			if (this.sumFromInput)
			{
				this.sumFromInput.value = '';
			}

			if (this.sumToInput)
			{
				this.sumToInput.value = '';
			}
		}
		else if (this.pickers[role])
		{
			this.pickers[role].reset(true);
		}

		if (role === 'region')
		{
			var city = this.pickers.locality;

			// Сброс неоднозначного города при сбросе региона
			if (city && String(city.getValue() || '').indexOf('|') !== -1)
			{
				city.setValue('');
			}

			this.syncLocalities();
		}

		this.onFilterChange();
	};

	/**
	 * Сброс всех фильтров и перезагрузка данных
	 */
	ProektyMap.prototype.resetAll = function ()
	{
		Object.keys(this.pickers).forEach(function (role)
		{
			this.pickers[role].reset(true);
		}, this);

		if (this.searchInput)
		{
			this.searchInput.value = '';
		}

		if (this.sumFromInput)
		{
			this.sumFromInput.value = '';
		}

		if (this.sumToInput)
		{
			this.sumToInput.value = '';
		}

		this.setPointMode('with', true);
		this.syncLocalities();
		this.syncUi();
		this.load();
	};

	/**
	 * Получение человекочитаемой подписи выбранного значения пикера
	 *
	 * @param {string} role идентификатор пикера
	 * @returns {string}
	 */
	ProektyMap.prototype.getPickerLabel = function (role)
	{
		var picker = this.pickers[role];

		if (!picker)
		{
			return '';
		}

		var value = picker.getValue();

		if (Array.isArray(value))
		{
			return value.map(function (itemValue)
			{
				for (var i = 0; i < picker.items.length; i++)
				{
					if (String(picker.items[i].v) === String(itemValue))
					{
						return picker.items[i].t;
					}
				}

				return itemValue;
			}).join(', ');
		}

		for (var i = 0; i < picker.items.length; i++)
		{
			if (String(picker.items[i].v) === String(value))
			{
				return picker.items[i].t;
			}
		}

		return String(value || '');
	};

	/**
	 * Формирование списка активных фильтров для чипов
	 *
	 * @returns {Array}
	 */
	ProektyMap.prototype.getActiveFilters = function ()
	{
		var filters = [];
		/**
		 * Добавление фильтра в список при непустой подписи
		 *
		 * @param {string} role идентификатор фильтра
		 * @param {string} label подпись
		 */
		var add = function (role, label)
		{
			if (label === '')
			{
				return;
			}

			filters.push({ role: role, label: label });
		};

		var search = this.searchInput ? this.searchInput.value.trim() : '';

		if (search !== '')
		{
			add('search', 'Поиск: ' + search);
		}

		add('project', this.getPickerLabel('project'));
		add('responsible', this.getPickerLabel('responsible'));
		add('region', this.getPickerLabel('region'));
		add('locality', this.getPickerLabel('locality'));
		add('type', this.getPickerLabel('type'));
		add('stage', this.getPickerLabel('stage'));

		var sumFrom = this.sumFromInput ? String(this.sumFromInput.value || '').trim() : '';
		var sumTo = this.sumToInput ? String(this.sumToInput.value || '').trim() : '';

		if (sumFrom !== '' || sumTo !== '')
		{
			var from = sumFrom === '' ? '0' : sumFrom;
			var to = sumTo === '' ? '…' : sumTo;
			add('sum', 'Сумма проекта: ' + from + ' — ' + to);
		}

		return filters;
	};

	/**
	 * Обновление UI чипов фильтров и счётчиков
	 */
	ProektyMap.prototype.syncUi = function ()
	{
		var self = this;
		var filters = this.getActiveFilters();

		if (this.activeNode)
		{
			if (filters.length === 0)
			{
				this.activeNode.hidden = true;
				this.activeNode.innerHTML = '';
			}
			else
			{
				this.activeNode.hidden = false;
				this.activeNode.innerHTML = filters.map(function (filter)
				{
					return '<button type="button" class="fg-map-active__chip" data-clear="' + escapeHtml(filter.role) + '">'
						+ '<span>' + escapeHtml(filter.label) + '</span>'
						+ '<span class="fg-map-active__x" aria-hidden="true">×</span>'
						+ '</button>';
				}).join('');
			}
		}

		var count = filters.length + (this.pointMode === 'without' ? 1 : 0);

		if (this.resetCountNode)
		{
			this.resetCountNode.textContent = String(count);
			this.resetCountNode.hidden = count === 0;
		}

		if (this.resetButton)
		{
			this.resetButton.disabled = count === 0;
		}

		if (this.filtersCountNode)
		{
			this.filtersCountNode.textContent = String(count);
			this.filtersCountNode.hidden = count === 0;
		}

		if (this.withoutCountNode)
		{
			this.withoutCountNode.textContent = String(this.missingTotal);
		}

		this.syncUrl();
	};

	/**
	 * Сохранение состояния фильтров в URL через replaceState
	 */
	ProektyMap.prototype.syncUrl = function ()
	{
		var params = new URLSearchParams();
		var filter = this.getFilter();

		if (filter.projectId > 0)
		{
			params.set('project', String(filter.projectId));
		}

		if (filter.responsibleId > 0)
		{
			params.set('responsible', String(filter.responsibleId));
		}

		if (filter.regionCode !== '')
		{
			params.set('region', filter.regionCode);
		}

		if (filter.locality !== '')
		{
			params.set('locality', filter.locality);
		}

		if (filter.typeId.length > 0)
		{
			params.set('type', filter.typeId.join(','));
		}

		if (filter.stageId.length > 0)
		{
			params.set('stage', filter.stageId.join(','));
		}

		if (filter.search !== '')
		{
			params.set('search', filter.search);
		}

		if (filter.sumFrom !== '')
		{
			params.set('sumFrom', String(filter.sumFrom));
		}

		if (filter.sumTo !== '')
		{
			params.set('sumTo', String(filter.sumTo));
		}

		if (this.pointMode === 'without')
		{
			params.set('mode', 'without');
		}

		try
		{
			var query = params.toString();
			var url = window.location.pathname + (query !== '' ? '?' + query : '') + window.location.hash;
			window.history.replaceState(null, '', url);
		}
		catch (e)
		{
			// Молчаливый пропуск при отсутствии replaceState
		}
	};

	/**
	 * Инициализация картографического сервиса и слоя маркеров
	 */
	ProektyMap.prototype.initMap = function ()
	{
		var self = this;
		var sourceCode = BX.message('LOCATION_WIDGET_SOURCE_CODE');

		if (!sourceCode)
		{
			this.showError('Карта недоступна: модуль location не отдал источник.');

			return;
		}

		try
		{
			var source = SourceFactory.create(
				sourceCode,
				BX.message('LOCATION_WIDGET_LANGUAGE_ID'),
				BX.message('LOCATION_WIDGET_SOURCE_LANGUAGE_ID'),
				BX.message('LOCATION_WIDGET_SOURCE_PARAMS') || {}
			);

			this.mapService = source && source.map ? source.map : null;
		}
		catch (e)
		{
			this.mapService = null;
		}

		if (!this.mapService)
		{
			this.showError('Не удалось создать карту.');

			return;
		}

		var rendered = this.mapService.render({
			mapContainer: this.canvas,
			location: new Location({ latitude: DEFAULT_LAT, longitude: DEFAULT_LON }),
			mode: ControlMode.view
		});

		/**
		 * Настройка карты и обработчиков после готовности слоя
		 */
		var onMapReady = function ()
		{
			self.map = self.mapService ? self.mapService.map : null;

			if (!self.map)
			{
				self.showError('Не удалось создать карту.');

				return;
			}

			self.markerLayer = document.createElement('div');
			self.markerLayer.className = 'fg-map-markers';

			var pane = typeof self.map.getPane === 'function' ? self.map.getPane('markerPane') : null;
			(pane || self.map.getContainer()).appendChild(self.markerLayer);

			// Настройка плавного зума и инерции панорамирования
			self.map.options.zoomAnimation = true;
			self.map.options.zoomAnimationThreshold = 10;
			self.map.options.markerZoomAnimation = true;
			self.map.options.fadeAnimation = true;
			self.map.options.inertia = true;
			self.map.options.inertiaDeceleration = 3000;
			self.map.options.inertiaMaxSpeed = 1500;
			self.map.options.easeLinearity = 0.25;
			self.map.options.zoomSnap = 0.5;
			self.map.options.zoomDelta = 1;
			self.map.options.scrollWheelZoom = true;
			self.map.options.touchZoom = true;
			self.map.options.doubleClickZoom = true;
			self.map.options.wheelDebounceTime = 40;
			self.map.options.wheelPxPerZoomLevel = 100;
			self.map._zoomAnimated = true;

			if (self.map.scrollWheelZoom && typeof self.map.scrollWheelZoom.enable === 'function')
			{
				self.map.scrollWheelZoom.enable();
			}

			if (typeof self.map.setView === 'function')
			{
				self.map.setView([DEFAULT_LAT, DEFAULT_LON], DEFAULT_ZOOM);
			}

			// Компенсация масштаба пинов во время анимации зума
			self.map.on('zoomanim', function (event)
			{
				if (!self.markerLayer || typeof self.map.getZoomScale !== 'function')
				{
					return;
				}

				var scale = 1;

				try
				{
					scale = self.map.getZoomScale(event.zoom);
				}
				catch (e)
				{
					return;
				}

				if (!isFinite(scale) || scale <= 0 || scale === 1)
				{
					return;
				}

				var inverse = 1 / scale;

				self.markerLayer.classList.add('is-zooming');
				self.markerLayer.style.setProperty('--fg-zoom-inverse', String(inverse));
			});

			// Пересборка маркеров только при зуме и ресайзе
			self.map.on('zoomend viewreset resize', function ()
			{
				if (self.markerLayer)
				{
					self.markerLayer.classList.remove('is-zooming');
				}

				self.renderMarkers();
			});

			self.map.on('moveend', function ()
			{
				if (self.markerLayer)
				{
					self.markerLayer.classList.remove('is-zooming');
					self.markerLayer.style.setProperty('--fg-zoom-inverse', '1');
				}
			});

			self.map.on('zoomend', function ()
			{
				if (self.markerLayer)
				{
					self.markerLayer.classList.remove('is-zooming');
				}
			});

			self.map.on('dragstart zoomstart', function ()
			{
				self.autoFit = false;
			});

			self.map.on('click', function ()
			{
				self.closeDetails();
			});

			self.renderMarkers();
			self.buildLegend();

			if (self.autoFit && self.fitToPoints(self.points))
			{
				self.autoFit = false;
			}
		};

		if (rendered && typeof rendered.then === 'function')
		{
			rendered.then(onMapReady).catch(function () {});
		}
		else
		{
			setTimeout(onMapReady, 50);
		}
	};

	/**
	 * Вывод сообщения об ошибке в область карты
	 *
	 * @param {string} message текст ошибки
	 */
	ProektyMap.prototype.showError = function (message)
	{
		if (!this.canvas)
		{
			return;
		}

		this.canvas.innerHTML = '';

		var node = document.createElement('div');
		node.className = 'fg-map-error';
		node.textContent = message;
		this.canvas.appendChild(node);
	};

	/**
	 * Показ или скрытие индикатора загрузки
	 *
	 * @param {boolean} visible состояние видимости
	 */
	ProektyMap.prototype.showLoader = function (visible)
	{
		var loader = this.canvas ? this.canvas.querySelector('.fg-map-loader') : null;

		if (!loader)
		{
			return;
		}

		loader.style.display = visible ? '' : 'none';
		this.canvas.classList.toggle('is-loading', !!visible);
	};

	/**
	 * Отображение уведомления с опциональными кнопками
	 *
	 * @param {string} message текст уведомления
	 * @param {string} type тип уведомления
	 * @param {Object} options настройки кнопок
	 */
	ProektyMap.prototype.showNotice = function (message, type, options)
	{
		if (!this.noticeNode)
		{
			return;
		}

		var self = this;
		var actions = '';

		if (options && options.retry)
		{
			actions += '<button type="button" class="fg-map-notice__btn" data-role="notice-retry">Повторить</button>';
		}

		if (options && options.reset)
		{
			actions += '<button type="button" class="fg-map-notice__btn" data-role="notice-reset">Сбросить фильтры</button>';
		}

		this.noticeNode.hidden = false;
		this.noticeNode.className = 'fg-map-notice fg-map-notice--' + (type || 'info');
		this.noticeNode.innerHTML = '<span class="fg-map-notice__text">' + escapeHtml(message) + '</span>'
			+ (actions !== '' ? '<span class="fg-map-notice__actions">' + actions + '</span>' : '');

		var retry = this.noticeNode.querySelector('[data-role="notice-retry"]');

		if (retry)
		{
			retry.addEventListener('click', function ()
			{
				self.hideNotice();

				if (options && typeof options.onRetry === 'function')
				{
					options.onRetry();
				}
				else
				{
					self.load();
				}
			});
		}

		var reset = this.noticeNode.querySelector('[data-role="notice-reset"]');

		if (reset)
		{
			reset.addEventListener('click', function ()
			{
				self.resetAll();
			});
		}
	};

	/**
	 * Скрытие блока уведомления
	 */
	ProektyMap.prototype.hideNotice = function ()
	{
		if (!this.noticeNode)
		{
			return;
		}

		this.noticeNode.hidden = true;
		this.noticeNode.innerHTML = '';
	};

	/**
	 * Загрузка точек объектов через AJAX
	 */
	ProektyMap.prototype.load = function ()
	{
		if (this.pointMode === 'without')
		{
			this.loadMissing();

			return;
		}

		var self = this;
		var requestId = ++this.requestId;

		this.showLoader(true);
		this.hideNotice();

		BX.ajax.runComponentAction('fg:proekty.map', 'points', {
			mode: 'class',
			data: {
				filter: this.getFilter(),
				limit: ACTION_LIMIT
			}
		})
			.then(function (response)
			{
				if (requestId !== self.requestId)
				{
					return;
				}

				var data = response && response.data ? response.data : {};

				self.points = Array.isArray(data.items) ? data.items : [];
				self.total = Number(data.total) || self.points.length;
				self.truncated = !!data.truncated;
				self.updateCounter();
				self.updateResults();
				self.showLoader(false);
				self.renderMarkers();
				self.buildLegend();

				if (self.autoFit && self.fitToPoints(self.points))
				{
					self.autoFit = false;
				}

				if (self.points.length === 0)
				{
					self.showNotice('Ничего не найдено. Измените фильтры или сбросьте их.', 'empty', { reset: true });
				}
				else if (self.truncated)
				{
					self.showNotice(
						'Показаны первые ' + self.points.length + ' из ' + self.total + ' объектов. Уточните фильтры.',
						'warn'
					);
				}
			})
			.catch(function ()
			{
				if (requestId !== self.requestId)
				{
					return;
				}

				self.points = [];
				self.total = 0;
				self.truncated = false;
				self.updateCounter();
				self.updateResults();
				self.showLoader(false);
				self.renderMarkers();
				self.buildLegend();
				self.showNotice('Не удалось загрузить объекты. Проверьте соединение и повторите.', 'error', { retry: true });
			});
	};

	/**
	 * Загрузка объектов без координат через AJAX
	 */
	ProektyMap.prototype.loadMissing = function ()
	{
		var self = this;
		var requestId = ++this.requestId;

		this.showLoader(true);
		this.hideNotice();
		this.points = [];
		this.renderMarkers();
		this.buildLegend();

		BX.ajax.runComponentAction('fg:proekty.map', 'missing', {
			mode: 'class',
			data: {
				filter: this.getFilter(),
				limit: MISSING_LIMIT
			}
		})
			.then(function (response)
			{
				if (requestId !== self.requestId)
				{
					return;
				}

				var data = response && response.data ? response.data : {};
				var items = Array.isArray(data.items) ? data.items : [];

				self.total = Number(data.total) || items.length;
				self.missingTotal = self.total;
				self.showLoader(false);
				self.updateCounter();
				self.updateResults();
				self.syncUi();
				self.renderMissingList(items, self.total);
			})
			.catch(function ()
			{
				if (requestId !== self.requestId)
				{
					return;
				}

				self.showLoader(false);
				self.updateCounter();
				self.updateResults();
				self.showNotice('Не удалось загрузить объекты без координат.', 'error', { retry: true });
			});
	};

	/**
	 * Обновление счётчика объектов на карте
	 */
	ProektyMap.prototype.updateCounter = function ()
	{
		if (!this.counterNode)
		{
			return;
		}

		if (this.pointMode === 'without')
		{
			this.counterNode.textContent = this.total + ' ' + plural(this.total, 'объект', 'объекта', 'объектов')
				+ ' без координат';

			return;
		}

		if (this.truncated)
		{
			this.counterNode.textContent = 'Показано ' + this.points.length + ' из ' + this.total + ' на карте';

			return;
		}

		this.counterNode.textContent = this.points.length + ' '
			+ plural(this.points.length, 'объект', 'объекта', 'объектов') + ' на карте';
	};

	/**
	 * Обновление текстового результата поиска
	 */
	ProektyMap.prototype.updateResults = function ()
	{
		if (!this.resultsNode)
		{
			return;
		}

		if (this.pointMode === 'without')
		{
			this.resultsNode.textContent = this.total + ' ' + plural(this.total, 'объект', 'объекта', 'объектов')
				+ ' без координат';

			return;
		}

		if (this.truncated)
		{
			this.resultsNode.textContent = 'Показано ' + this.points.length + ' из ' + this.total + ' · лимит';

			return;
		}

		this.resultsNode.textContent = 'Найдено ' + this.total + ' '
			+ plural(this.total, 'объект', 'объекта', 'объектов');
	};

	/**
	 * Перерисовка маркеров с кластеризацией по ячейкам
	 */
	ProektyMap.prototype.renderMarkers = function ()
	{
		if (!this.map || !this.markerLayer)
		{
			return;
		}

		this.markerLayer.innerHTML = '';

		if (this.markerLayer)
		{
			this.markerLayer.style.setProperty('--fg-zoom-inverse', '1');
		}

		if (this.pointMode === 'without')
		{
			return;
		}

		var map = this.map;
		var groups = {};

		for (var i = 0; i < this.points.length; i++)
		{
			var point = this.points[i];
			var lat = Number(point.lat);
			var lon = Number(point.lon);

			if (!isFinite(lat) || !isFinite(lon) || (lat === 0 && lon === 0))
			{
				continue;
			}

			var layerPoint;

			try
			{
				layerPoint = map.latLngToLayerPoint([lat, lon]);
			}
			catch (e)
			{
				continue;
			}

			var key = Math.floor(layerPoint.x / CLUSTER_SIZE) + ':' + Math.floor(layerPoint.y / CLUSTER_SIZE);

			if (!groups[key])
			{
				groups[key] = { x: 0, y: 0, items: [] };
			}

			groups[key].x += layerPoint.x;
			groups[key].y += layerPoint.y;
			groups[key].items.push(point);
		}

		// Склейка соседних ячеек для исключения наложения точек на кластеры
		var threshold = CLUSTER_SIZE * 0.75;
		var merged = [];

		Object.keys(groups).forEach(function (key)
		{
			var group = groups[key];
			var x = group.x / group.items.length;
			var y = group.y / group.items.length;

			for (var j = 0; j < merged.length; j++)
			{
				var target = merged[j];

				if (Math.abs(target.x - x) < threshold && Math.abs(target.y - y) < threshold)
				{
					var total = target.items.length + group.items.length;
					target.x = (target.x * target.items.length + x * group.items.length) / total;
					target.y = (target.y * target.items.length + y * group.items.length) / total;
					target.items = target.items.concat(group.items);

					return;
				}
			}

			merged.push({ x: x, y: y, items: group.items });
		});

		var fragment = document.createDocumentFragment();
		var self = this;

		merged.forEach(function (group)
		{
			fragment.appendChild(
				group.items.length === 1
					? self.buildPin(group.items[0], group.x, group.y)
					: self.buildCluster(group.items, group.x, group.y)
			);
		});

		this.markerLayer.appendChild(fragment);
	};

	/**
	 * Создание DOM-узла одиночного пина
	 *
	 * @param {Object} point данные точки
	 * @param {number} x координата в слое
	 * @param {number} y координата в слое
	 * @returns {Element}
	 */
	ProektyMap.prototype.buildPin = function (point, x, y)
	{
		var self = this;
		var color = point.stageColor || '';

		var node = document.createElement('button');
		node.type = 'button';
		node.className = 'fg-map-pin' + (Number(point.id) === Number(this.selectedId) ? ' is-selected' : '');
		node.style.left = x + 'px';
		node.style.top = y + 'px';
		node.setAttribute('data-id', String(point.id));

		if (color !== '')
		{
			node.style.setProperty('--pin-color', color);
		}

		var label = point.title || 'Объект';

		if (point.typeName)
		{
			label += ', ' + point.typeName;
		}

		if (point.stageName)
		{
			label += ', ' + point.stageName;
		}

		node.setAttribute('aria-label', label);
		node.setAttribute('title', label);

		node.addEventListener('click', function (event)
		{
			event.preventDefault();
			event.stopPropagation();
			self.selectPoint(point);
		});

		return node;
	};

	/**
	 * Создание DOM-узла кластера с подсчётом по стадиям
	 *
	 * @param {Array} items массив точек кластера
	 * @param {number} x координата в слое
	 * @param {number} y координата в слое
	 * @returns {Element}
	 */
	ProektyMap.prototype.buildCluster = function (items, x, y)
	{
		var self = this;
		var counts = {};
		var color = '';

		items.forEach(function (item)
		{
			var name = item.stageName || 'Без стадии';
			counts[name] = (counts[name] || 0) + 1;

			if (color === '' && item.stageColor)
			{
				color = item.stageColor;
			}
		});

		var node = document.createElement('button');
		node.type = 'button';
		node.className = 'fg-map-cluster';
		node.style.left = x + 'px';
		node.style.top = y + 'px';
		node.textContent = String(items.length);

		if (color !== '')
		{
			node.style.setProperty('--cluster-color', color);
		}

		var composition = Object.keys(counts).map(function (name)
		{
			return name + ': ' + counts[name];
		}).join(', ');

		node.title = items.length + ' ' + plural(items.length, 'объект', 'объекта', 'объектов')
			+ (composition !== '' ? ' · ' + composition : '');
		node.setAttribute('aria-label', node.title);

		node.addEventListener('click', function (event)
		{
			event.preventDefault();
			event.stopPropagation();

			var minLat = Infinity;
			var minLon = Infinity;
			var maxLat = -Infinity;
			var maxLon = -Infinity;

			items.forEach(function (item)
			{
				var lat = Number(item.lat);
				var lon = Number(item.lon);

				minLat = Math.min(minLat, lat);
				maxLat = Math.max(maxLat, lat);
				minLon = Math.min(minLon, lon);
				maxLon = Math.max(maxLon, lon);
			});

			var samePoint = Math.abs(maxLat - minLat) < 0.0001 && Math.abs(maxLon - minLon) < 0.0001;
			var zoomBefore = self.map.getZoom ? self.map.getZoom() : 10;

			if (self.map && typeof self.map.fitBounds === 'function' && !samePoint)
			{
				self.map.fitBounds([[minLat, minLon], [maxLat, maxLon]], {
					padding: [48, 48],
					maxZoom: 17
				});

				if (self.map.getZoom && self.map.getZoom() >= zoomBefore + 3)
				{
					return;
				}

				self.map.setView(
					[(minLat + maxLat) / 2, (minLon + maxLon) / 2],
					Math.min(zoomBefore + 3, 17)
				);

				if (self.map.getZoom && self.map.getZoom() < 17)
				{
					return;
				}
			}

			self.openCluster(items);
		});

		return node;
	};

	/**
	 * Подгонка вида карты под границы набора точек
	 *
	 * @param {Array} points массив точек
	 * @returns {boolean}
	 */
	ProektyMap.prototype.fitToPoints = function (points)
	{
		if (!this.map || !Array.isArray(points) || points.length === 0)
		{
			return false;
		}

		var first = null;
		var minLat = Infinity;
		var minLon = Infinity;
		var maxLat = -Infinity;
		var maxLon = -Infinity;

		points.forEach(function (point)
		{
			var lat = Number(point.lat);
			var lon = Number(point.lon);

			if (!isFinite(lat) || !isFinite(lon) || (lat === 0 && lon === 0))
			{
				return;
			}

			if (first === null)
			{
				first = [lat, lon];
			}

			minLat = Math.min(minLat, lat);
			maxLat = Math.max(maxLat, lat);
			minLon = Math.min(minLon, lon);
			maxLon = Math.max(maxLon, lon);
		});

		if (first === null)
		{
			return false;
		}

		var panel = this.detailsOpen && window.innerWidth > 1100 ? 440 : 20;
		var options = {
			paddingTopLeft: [20, 20],
			paddingBottomRight: [panel, 20],
			maxZoom: 15
		};

		if (Math.abs(maxLat - minLat) < 0.0001 && Math.abs(maxLon - minLon) < 0.0001)
		{
			this.map.setView(first, 14);
		}
		else if (typeof this.map.fitBounds === 'function')
		{
			this.map.fitBounds([[minLat, minLon], [maxLat, maxLon]], options);
		}
		else
		{
			return false;
		}

		return true;
	};

	/**
	 * Отрисовка легенды стадий под картой
	 */
	ProektyMap.prototype.buildLegend = function ()
	{
		if (!this.legendNode)
		{
			return;
		}

		if (this.pointMode === 'without' || this.points.length === 0)
		{
			this.legendNode.hidden = true;
			this.legendNode.innerHTML = '';

			return;
		}

		var seen = {};
		var items = [];

		this.points.forEach(function (point)
		{
			if (!point.stageName)
			{
				return;
			}

			var key = point.stageName;

			if (seen[key])
			{
				return;
			}

			seen[key] = true;
			items.push({
				name: point.stageName,
				color: point.stageColor || '#2067b0'
			});
		});

		if (items.length === 0)
		{
			this.legendNode.hidden = true;
			this.legendNode.innerHTML = '';

			return;
		}

		this.legendNode.innerHTML = items.slice(0, 8).map(function (item)
		{
			return '<span class="fg-map-legend__item">'
				+ '<i class="fg-map-legend__dot" style="background:' + escapeHtml(item.color) + '"></i>'
				+ escapeHtml(item.name)
				+ '</span>';
		}).join('');

		this.legendNode.hidden = false;
	};

	/**
	 * Выбор точки с переходом к ней и открытием карточки
	 *
	 * @param {Object} point данные точки
	 */
	ProektyMap.prototype.selectPoint = function (point)
	{
		this.selectedId = Number(point.id);
		this.renderMarkers();
		this.openPoint(point.id);
		this.flyToPoint(point);
	};

	/**
	 * Перемещение карты к выбранной точке с анимацией
	 *
	 * @param {Object} point данные точки
	 */
	ProektyMap.prototype.flyToPoint = function (point)
	{
		if (!this.map || !this.map.project || !this.map.unproject)
		{
			return;
		}

		var lat = Number(point.lat);
		var lon = Number(point.lon);

		if (!isFinite(lat) || !isFinite(lon))
		{
			return;
		}

		var current = this.map.getZoom ? this.map.getZoom() : 13;
		var zoom = Math.max(current, 13);
		var projected = this.map.project([lat, lon], zoom);

		// Сдвиг центра вправо при открытой панели деталей
		var offset = this.detailsOpen && window.innerWidth > 1100 ? 210 : 0;
		var center = this.map.unproject([projected.x + offset, projected.y], zoom);

		if (typeof this.map.flyTo === 'function')
		{
			this.map.flyTo(center, zoom, { duration: 0.35 });
		}
		else
		{
			this.map.setView(center, zoom);
		}
	};

	/**
	 * Загрузка и отображение карточки объекта по идентификатору
	 *
	 * @param {number|string} id идентификатор объекта
	 */
	ProektyMap.prototype.openPoint = function (id)
	{
		var self = this;
		var numericId = Number(id) || 0;

		if (numericId <= 0 || !this.detailsNode)
		{
			return;
		}

		this.selectedId = numericId;
		this.renderMarkers();

		var requestId = ++this.detailsRequestId;

		if (this.pointCache[numericId])
		{
			this.renderDetails(this.pointCache[numericId]);

			return;
		}

		this.showDetailsLoading();

		BX.ajax.runComponentAction('fg:proekty.map', 'point', {
			mode: 'class',
			data: { id: numericId }
		})
			.then(function (response)
			{
				if (requestId !== self.detailsRequestId)
				{
					return;
				}

				if (response && response.data)
				{
					self.pointCache[numericId] = response.data;
					self.renderDetails(response.data);
				}
				else
				{
					self.closeDetails();
					self.showNotice('Объект не найден или недоступен.', 'error');
				}
			})
			.catch(function ()
			{
				if (requestId !== self.detailsRequestId)
				{
					return;
				}

				self.closeDetails();
				self.showNotice('Не удалось загрузить карточку объекта.', 'error', {
					retry: true,
					onRetry: function ()
					{
						self.openPoint(numericId);
					}
				});
			});
	};

	/**
	 * Вывод состояния загрузки в панель деталей
	 */
	ProektyMap.prototype.showDetailsLoading = function ()
	{
		if (!this.detailsNode)
		{
			return;
		}

		this.setDetailsHtml(
			'<div class="fg-map-details__body">'
			+ '<div class="fg-map-details__head">'
			+ '<div class="fg-map-details__title">Загрузка…</div>'
			+ '<button type="button" class="fg-map-details__close fg-map-details__close--inline"'
			+ ' data-role="details-close" aria-label="Закрыть"></button>'
			+ '</div>'
			+ '<div class="fg-map-details__address">Получаем данные объекта</div>'
			+ '</div>'
		);
		this.openDetails();
	};

	/**
	 * Вставка HTML в панель деталей и привязка кнопки закрытия
	 *
	 * @param {string} html содержимое панели
	 */
	ProektyMap.prototype.setDetailsHtml = function (html)
	{
		if (!this.detailsNode)
		{
			return;
		}

		this.detailsNode.innerHTML = html;

		var close = this.detailsNode.querySelector('[data-role="details-close"]');

		if (close)
		{
			close.addEventListener('click', this.closeDetails.bind(this));
		}
	};

	/**
	 * Открытие панели деталей объекта
	 */
	ProektyMap.prototype.openDetails = function ()
	{
		if (!this.detailsNode)
		{
			return;
		}

		if (!this.detailsOpen)
		{
			this.lastFocus = document.activeElement;
		}

		this.detailsOpen = true;
		this.detailsNode.inert = false;
		this.detailsNode.classList.add('is-open');
		this.detailsNode.setAttribute('aria-hidden', 'false');
		this.detailsNode.focus();

		this.root.classList.remove('fg-map-page--filters-open');

		if (this.filtersToggle)
		{
			this.filtersToggle.setAttribute('aria-expanded', 'false');
		}

		if (window.innerWidth <= 900)
		{
			document.body.classList.add('fg-map-body-lock');
		}
	};

	/**
	 * Закрытие панели деталей с возвратом фокуса
	 */
	ProektyMap.prototype.closeDetails = function ()
	{
		if (!this.detailsNode)
		{
			return;
		}

		var wasOpen = this.detailsOpen;
		var returnFocus = this.lastFocus;
		var pinId = returnFocus && returnFocus.classList && returnFocus.classList.contains('fg-map-pin')
			? returnFocus.getAttribute('data-id')
			: null;

		this.detailsOpen = false;
		this.detailsRequestId++;
		this.selectedId = 0;
		this.detailsNode.classList.remove('is-open');
		this.detailsNode.setAttribute('aria-hidden', 'true');
		this.detailsNode.inert = true;
		document.body.classList.remove('fg-map-body-lock');
		this.renderMarkers();

		if (wasOpen)
		{
			var nextFocus = null;

			if (pinId && this.markerLayer)
			{
				nextFocus = this.markerLayer.querySelector('.fg-map-pin[data-id="' + pinId + '"]');
			}

			if (!nextFocus && returnFocus && document.contains(returnFocus))
			{
				nextFocus = returnFocus;
			}

			if (!nextFocus && this.searchInput)
			{
				nextFocus = this.searchInput;
			}

			if (nextFocus && typeof nextFocus.focus === 'function')
			{
				nextFocus.focus();
			}
		}
	};

	/**
	 * Отрисовка содержимого карточки объекта
	 *
	 * @param {Object} point данные объекта
	 */
	ProektyMap.prototype.renderDetails = function (point)
	{
		var self = this;
		var node = this.detailsNode;

		if (!node)
		{
			return;
		}

		var cardUrl = this.detailUrl.replace('#ID#', String(point.id));
		var projects = Array.isArray(point.projects) && point.projects.length > 0
			? point.projects
			: (point.project && point.project.title ? [point.project] : []);
		var responsible = projects.length > 0 && projects[0].assigned && projects[0].assigned.name
			? projects[0].assigned
			: point.assigned;
		var projectSum = projects.length > 0 && projects[0].opportunity && projects[0].opportunity.formatted
			? projects[0].opportunity.formatted
			: '—';
		var created = point.createdFormatted || point.created || '—';

		var html = '';

		html += '<div class="fg-map-details__banner' + (point.mapUrl ? '' : ' fg-map-details__banner--empty') + '">';

		if (point.mapUrl)
		{
			html += '<img class="fg-map-details__banner-img" src="' + escapeHtml(point.mapUrl) + '" alt="">';
			html += '<a class="fg-map-details__banner-credit" href="https://www.openstreetmap.org/copyright"'
				+ ' target="_blank" rel="noopener">© OpenStreetMap</a>';
			html += '<span class="fg-map-details__banner-note" hidden>Точка на карте не указана</span>';
		}
		else
		{
			html += '<span class="fg-map-details__banner-note">Точка на карте не указана</span>';
		}

		html += '<button type="button" class="fg-map-details__close" data-role="details-close" aria-label="Закрыть"></button>';
		html += '</div>';

		html += '<div class="fg-map-details__body">';

		html += '<div class="fg-map-details__title">' + escapeHtml(point.title || ('Объект #' + point.id)) + '</div>';

		if (point.address)
		{
			html += '<div class="fg-map-details__address">' + escapeHtml(point.address) + '</div>';
		}

		html += '<div class="fg-map-details__chips">';

		if (point.type && point.type.name)
		{
			html += '<span class="fg-map-chip">' + escapeHtml(point.type.name) + '</span>';
		}

		if (point.stage && point.stage.name)
		{
			html += '<span class="fg-map-chip fg-map-chip--stage">'
				+ '<span class="fg-map-chip__dot" style="background:' + escapeHtml(point.stage.color || '#8b97a8') + '"></span>'
				+ escapeHtml(point.stage.name)
				+ '</span>';
		}

		html += '</div>';

		html += '<div class="fg-map-facts">';
		html += '<div class="fg-map-fact"><span class="fg-map-fact__label">Сумма проекта</span>'
			+ '<span class="fg-map-fact__value">' + escapeHtml(projectSum) + '</span></div>';

		if (responsible && responsible.name)
		{
			html += '<div class="fg-map-fact"><span class="fg-map-fact__label">Ответственный</span>'
				+ '<span class="fg-map-fact__value">' + self.userHtml(responsible) + '</span></div>';
		}

		html += '<div class="fg-map-fact"><span class="fg-map-fact__label">Создан</span>'
			+ '<span class="fg-map-fact__value">' + escapeHtml(created) + '</span></div>';
		html += '</div>';

		// Вывод всех привязанных проектов объекта
		if (projects.length > 0)
		{
			html += '<section class="fg-map-block">';
			html += '<div class="fg-map-block__title">' + (projects.length > 1 ? 'Проекты' : 'Проект') + '</div>';

			projects.forEach(function (project)
			{
				var projectUrl = project.id ? self.projectUrl.replace('#ID#', String(project.id)) : '';
				var projectSum = project.opportunity && project.opportunity.formatted
					? project.opportunity.formatted
					: '';

				html += '<div class="fg-map-project">';
				html += projectUrl !== ''
					? '<a class="fg-map-block__link" href="' + escapeHtml(projectUrl) + '">'
						+ escapeHtml(project.title) + '</a>'
					: '<span class="fg-map-block__link">' + escapeHtml(project.title) + '</span>';

				if (projectSum !== '' && projects.length > 1)
				{
					html += '<div class="fg-map-project__sum">Сумма проекта: <b>' + escapeHtml(projectSum) + '</b></div>';
				}

				html += '</div>';
			});

			html += '</section>';
		}

		// Вывод блока клиента компания и контакт
		if (point.client)
		{
			html += '<section class="fg-map-block">';
			html += '<div class="fg-map-block__title">Клиент</div>';

			['company', 'contact'].forEach(function (key)
			{
				var item = point.client[key];

				if (!item)
				{
					return;
				}

				html += '<div class="fg-map-client">';
				html += '<a class="fg-map-block__link" href="' + escapeHtml(item.url) + '">' + escapeHtml(item.name) + '</a>';

				if (item.phones && item.phones.length)
				{
					html += '<div class="fg-map-client__row">' + escapeHtml(item.phones.join(', ')) + '</div>';
				}

				if (item.emails && item.emails.length)
				{
					html += '<div class="fg-map-client__row">' + escapeHtml(item.emails.join(', ')) + '</div>';
				}

				html += '</div>';
			});

			html += '</section>';
		}

		if (point.requests && point.requests.length)
		{
			html += '<section class="fg-map-block">';
			html += '<div class="fg-map-block__title">Проектные запросы</div>';
			html += self.listHtml(point.requests, '/page/proekty/proektnye_zaprosy/type/1204/details/', this.requestsListUrl, point.requestsTotal);
			html += '</section>';
		}

		if (point.proposals && point.proposals.length)
		{
			html += '<section class="fg-map-block">';
			html += '<div class="fg-map-block__title">Проектные предложения</div>';
			html += self.listHtml(point.proposals, '/page/proekty/proektnye_predlozheniya/type/1246/details/', this.proposalsListUrl, point.proposalsTotal);
			html += '</section>';
		}

		// Вывод административной иерархии без адреса
		html += '<section class="fg-map-block fg-map-block--muted">';
		html += '<div class="fg-map-block__title">Расположение</div>';
		html += '<div class="fg-map-details__grid">';
		html += this.fieldHtml('Страна', point.country || '—');
		html += this.fieldHtml('Регион', point.region || '—');
		html += this.fieldHtml('Город', point.locality || '—');
		html += '</div>';
		html += '</section>';

		html += '<div class="fg-map-details__footer">';
		html += '<a class="ui-btn ui-btn-primary ui-btn-sm fg-map-details__open" target="_blank" rel="noopener"'
			+ ' href="' + escapeHtml(cardUrl) + '">Открыть объект</a>';
		html += '<span class="fg-map-details__id">#' + escapeHtml(point.id) + '</span>';
		html += '</div>';

		html += '</div>';

		this.setDetailsHtml(html);
		this.openDetails();

		var bannerImg = node.querySelector('.fg-map-details__banner-img');

		if (bannerImg)
		{
			bannerImg.addEventListener('error', function ()
			{
				var banner = bannerImg.parentNode;

				banner.classList.add('fg-map-details__banner--empty');
				bannerImg.remove();

				var note = banner.querySelector('.fg-map-details__banner-note');

				if (note)
				{
					note.hidden = false;
				}
			});
		}

		this.renderMarkers();
	};

	/**
	 * Отрисовка списка объектов без координат
	 *
	 * @param {Array} items массив объектов
	 * @param {number} total общее количество
	 */
	ProektyMap.prototype.renderMissingList = function (items, total)
	{
		var self = this;

		if (!this.detailsNode)
		{
			return;
		}

		var html = '';

		html += '<div class="fg-map-details__banner fg-map-details__banner--empty">'
			+ '<span class="fg-map-details__banner-note">Без координат</span>'
			+ '<button type="button" class="fg-map-details__close" data-role="details-close" aria-label="Закрыть"></button>'
			+ '</div>';

		html += '<div class="fg-map-details__body">';
		html += '<div class="fg-map-details__title">Объекты без координат</div>';
		html += '<div class="fg-map-details__address">'
			+ escapeHtml(total + ' ' + plural(total, 'объект', 'объекта', 'объектов'))
			+ '. Заполните адрес в карточке, чтобы точка появилась на карте.</div>';

		if (items.length === 0)
		{
			html += '<div class="fg-map-empty">Объектов без координат нет — отлично.</div>';
		}
		else
		{
			html += '<div class="fg-map-list">';

			items.forEach(function (item)
			{
				var url = self.detailUrl.replace('#ID#', String(item.id));

				html += '<div class="fg-map-list__item">';
				html += '<a class="fg-map-list__title" target="_blank" rel="noopener" href="' + escapeHtml(url) + '">'
					+ escapeHtml(item.title || ('#' + item.id)) + '</a>';

				if (item.address)
				{
					html += '<div class="fg-map-list__address">' + escapeHtml(item.address) + '</div>';
				}

				var meta = [];

				if (item.stage && item.stage.name)
				{
					meta.push('<span class="fg-map-chip fg-map-chip--sm">'
						+ '<span class="fg-map-chip__dot" style="background:' + escapeHtml(item.stage.color || '#8b97a8') + '"></span>'
						+ escapeHtml(item.stage.name) + '</span>');
				}

				if (item.type)
				{
					meta.push('<span class="fg-map-list__muted">' + escapeHtml(item.type) + '</span>');
				}

				if (item.sum)
				{
					meta.push('<span class="fg-map-list__muted">Сумма проекта:</span>'
						+ '<span class="fg-map-list__sum">' + escapeHtml(item.sum) + '</span>');
				}

				if (meta.length > 0)
				{
					html += '<div class="fg-map-list__meta">' + meta.join('') + '</div>';
				}

				var where = [item.locality, item.region].filter(function (value)
				{
					return !!value;
				}).join(', ');

				if (where !== '')
				{
					html += '<div class="fg-map-list__muted">' + escapeHtml(where) + '</div>';
				}

				if (item.project && item.project.title)
				{
					html += '<div class="fg-map-list__muted">Проект: ' + escapeHtml(item.project.title) + '</div>';
				}

				html += '</div>';
			});

			html += '</div>';

			if (total > items.length)
			{
				html += '<div class="fg-map-list__more">Показаны первые ' + items.length + ' из ' + total + '</div>';
			}
		}

		html += '</div>';

		this.setDetailsHtml(html);
		this.openDetails();
	};

	/**
	 * Открытие списка объектов в кластере
	 *
	 * @param {Array} items массив точек кластера
	 */
	ProektyMap.prototype.openCluster = function (items)
	{
		var self = this;

		if (!this.detailsNode)
		{
			return;
		}

		var html = '<div class="fg-map-details__body">';
		html += '<div class="fg-map-details__head">'
			+ '<div class="fg-map-details__title">Объекты на карте</div>'
			+ '<button type="button" class="fg-map-details__close fg-map-details__close--inline"'
			+ ' data-role="details-close" aria-label="Закрыть"></button>'
			+ '</div>';
		html += '<div class="fg-map-details__address">' + items.length + ' '
			+ plural(items.length, 'объект', 'объекта', 'объектов') + ' в этой группе</div>';
		html += '<div class="fg-map-list">';

		items.slice(0, 50).forEach(function (item)
		{
			html += '<div class="fg-map-list__item">';
			html += '<button type="button" class="fg-map-list__title fg-map-list__title--button" data-open="'
				+ escapeHtml(item.id) + '">' + escapeHtml(item.title || ('#' + item.id)) + '</button>';

			var meta = [];

			if (item.stageName)
			{
				meta.push('<span class="fg-map-chip fg-map-chip--sm">'
					+ '<span class="fg-map-chip__dot" style="background:' + escapeHtml(item.stageColor || '#8b97a8') + '"></span>'
					+ escapeHtml(item.stageName) + '</span>');
			}

			if (item.typeName)
			{
				meta.push('<span class="fg-map-list__muted">' + escapeHtml(item.typeName) + '</span>');
			}

			if (meta.length > 0)
			{
				html += '<div class="fg-map-list__meta">' + meta.join('') + '</div>';
			}

			html += '</div>';
		});

		if (items.length > 50)
		{
			html += '<div class="fg-map-list__more">Показаны первые 50 из ' + items.length + '</div>';
		}

		html += '</div></div>';

		this.setDetailsHtml(html);
		this.openDetails();

		var buttons = this.detailsNode.querySelectorAll('[data-open]');

		Array.prototype.forEach.call(buttons, function (button)
		{
			button.addEventListener('click', function ()
			{
				var id = button.getAttribute('data-open');
				var point = null;

				for (var i = 0; i < self.points.length; i++)
				{
					if (String(self.points[i].id) === String(id))
					{
						point = self.points[i];
						break;
					}
				}

				if (point)
				{
					self.selectPoint(point);
				}
				else
				{
					self.openPoint(id);
				}
			});
		});
	};

	/**
	 * Формирование HTML-списка элементов смарт-процесса
	 *
	 * @param {Array} items массив элементов
	 * @param {string} baseUrl шаблон URL детальной страницы
	 * @param {string} listUrl ссылка на полный список
	 * @param {number} total общее количество
	 * @returns {string}
	 */
	ProektyMap.prototype.listHtml = function (items, baseUrl, listUrl, total)
	{
		var self = this;
		var html = '<div class="fg-map-list">';

		items.forEach(function (item)
		{
			var url = baseUrl + item.id + '/';
			var stage = item.stage || {};
			var sum = item.opportunity && item.opportunity.formatted ? item.opportunity.formatted : '';

			html += '<div class="fg-map-list__item">';
			html += '<a class="fg-map-list__title" href="' + escapeHtml(url) + '">' + escapeHtml(item.title || ('#' + item.id)) + '</a>';

			html += '<div class="fg-map-list__meta">';

			if (stage.name)
			{
				html += '<span class="fg-map-chip fg-map-chip--sm">'
					+ '<span class="fg-map-chip__dot" style="background:' + escapeHtml(stage.color || '#8b97a8') + '"></span>'
					+ escapeHtml(stage.name) + '</span>';
			}

			if (sum)
			{
				html += '<span class="fg-map-list__sum">' + escapeHtml(sum) + '</span>';
			}

			html += '</div>';

			if (item.assigned && item.assigned.name)
			{
				html += '<div class="fg-map-list__user">' + self.userHtml(item.assigned) + '</div>';
			}

			html += '</div>';
		});

		html += '</div>';

		if (total && total > items.length)
		{
			html += '<a class="fg-map-list__more" href="' + escapeHtml(listUrl) + '">Ещё '
				+ (total - items.length) + ' →</a>';
		}

		return html;
	};

	/**
	 * Формирование HTML строки поля метка значение
	 *
	 * @param {string} label метка поля
	 * @param {string} value значение поля
	 * @returns {string}
	 */
	ProektyMap.prototype.fieldHtml = function (label, value)
	{
		return '<div class="fg-map-details__field">'
			+ '<span class="fg-map-details__field-label">' + escapeHtml(label) + '</span>'
			+ '<span class="fg-map-details__field-value">' + escapeHtml(value) + '</span>'
			+ '</div>';
	};

	/**
	 * Формирование HTML ссылки на пользователя с аватаром
	 *
	 * @param {Object} user данные пользователя
	 * @returns {string}
	 */
	ProektyMap.prototype.userHtml = function (user)
	{
		var avatar = user.avatar
			? '<img class="fg-map-user__avatar" src="' + escapeHtml(user.avatar) + '" alt="">'
			: '<span class="fg-map-user__avatar fg-map-user__avatar--empty"></span>';

		return '<a class="fg-map-user" href="' + escapeHtml(user.url || '#') + '">'
			+ avatar
			+ '<span class="fg-map-user__name">' + escapeHtml(user.name) + '</span>'
			+ '</a>';
	};

	BX.Fg.ProektyMap = ProektyMap;

	BX.ready(function ()
	{
		var root = document.getElementById('fg-map-page');

		if (!root)
		{
			return;
		}

		// Сохранение экземпляра для отладки и внешних сценариев
		BX.Fg.proektyMapInstance = new ProektyMap({ root: root });
	});
})();
