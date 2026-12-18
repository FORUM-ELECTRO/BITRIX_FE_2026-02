;(function ()
{
	'use strict';

	if (typeof BX === 'undefined' || !BX.Location || !BX.Location.Widget || !BX.Location.Source)
	{
		return;
	}

	BX.namespace('BX.Fg');

	if (BX.Fg.AddressTypeMapAddressDaData)
	{
		return;
	}

	var Core = BX.Location.Core;
	var Widget = BX.Location.Widget;

	var ControlMode = Core.ControlMode;
	var Address = Core.Address;
	var Location = Core.Location;
	var Format = Core.Format;
	var AddressStringConverter = Core.AddressStringConverter;
	var AddressType = Core.AddressType;
	var WidgetFactory = Widget.Factory;
	var SourceFactory = BX.Location.Source.Factory;

	// Москва как центр карты для пустого поля
	var DEFAULT_LAT = '55.7558';
	var DEFAULT_LON = '37.6176';

	// Поля Dadata, которые показываем при разворачивании
	var DADATA_FIELDS = [
		['regionCode', 'Код региона'],
		['okato', 'ОКАТО'],
		['oktmo', 'ОКТМО'],
		['taxCode', 'Код налоговой'],
		['municipality', 'Муниципальное образование'],
		['street', 'Улица'],
		['cadastral', 'Кадастровый номер']
	];

	// Смарт-процесс проектных запросов
	var PROJECT_ENTITY_TYPE_ID = 164; // смарт-процесс объектов на карте

	var defaultFormat = null;

	/**
	 * Получение формата адреса по умолчанию
	 *
	 * @returns {Object}
	 */
	function getDefaultFormat()
	{
		if (!defaultFormat)
		{
			var raw = BX.message('LOCATION_WIDGET_DEFAULT_FORMAT');
			if (raw)
			{
				try
				{
					defaultFormat = new Format(JSON.parse(raw));
				}
				catch (e)
				{
					defaultFormat = null;
				}
			}
		}

		return defaultFormat;
	}

	/**
	 * Получение текстового представления адреса
	 *
	 * @param {Object} address объект адреса
	 * @returns {string}
	 */
	function getAddressText(address)
	{
		var format = getDefaultFormat();
		if (!format || !address)
		{
			return '';
		}

		try
		{
			return address.toString(format, AddressStringConverter.STRATEGY_TYPE_TEMPLATE_COMMA) || '';
		}
		catch (e)
		{
			return '';
		}
	}

	/**
	 * Получение координат адреса
	 *
	 * @param {Object} address объект адреса
	 * @returns {Object|null}
	 */
	function getAddressCoords(address)
	{
		if (!address)
		{
			return null;
		}

		var lat = address.latitude;
		var lon = address.longitude;

		if ((!lat || !lon) && address.location)
		{
			lat = address.location.latitude;
			lon = address.location.longitude;
		}

		if (!lat || !lon || String(lat) === '' || String(lon) === '' || String(lat) === '0' || String(lon) === '0')
		{
			return null;
		}

		return { lat: lat, lon: lon };
	}

	/**
	 * Проверка наличия координат у адреса
	 *
	 * @param {Object} address объект адреса
	 * @returns {boolean}
	 */
	function hasCoordinates(address)
	{
		return getAddressCoords(address) !== null;
	}

	/**
	 * Проверка полноты адреса для сохранения
	 *
	 * @param {Object} address объект адреса
	 * @returns {boolean}
	 */
	function isComplete(address)
	{
		if (!address || !hasCoordinates(address))
		{
			return false;
		}

		var country = address.getFieldValue(AddressType.COUNTRY);
		var region = address.getFieldValue(AddressType.ADM_LEVEL_1);
		var locality = address.getFieldValue(AddressType.LOCALITY);
		var line1 = String(address.getFieldValue(AddressType.ADDRESS_LINE_1) || '');

		var hasStreet = /[а-яёa-z]/i.test(line1);

		return !!(country && region && locality && hasStreet);
	}

	/**
	 * Получение списка незаполненных обязательных полей адреса
	 *
	 * @param {Object|null} address объект адреса
	 * @returns {Array<string>}
	 */
	function getMissingList(address)
	{
		var missing = [];

		if (!address)
		{
			return ['coords', 'country', 'region', 'locality', 'street'];
		}

		if (!hasCoordinates(address))
		{
			missing.push('coords');
		}

		if (!address.getFieldValue(AddressType.COUNTRY))
		{
			missing.push('country');
		}
		if (!address.getFieldValue(AddressType.ADM_LEVEL_1))
		{
			missing.push('region');
		}
		if (!address.getFieldValue(AddressType.LOCALITY))
		{
			missing.push('locality');
		}

		var line1 = String(address.getFieldValue(AddressType.ADDRESS_LINE_1) || '');
		if (!/[а-яёa-z]/i.test(line1))
		{
			missing.push('street');
		}

		return missing;
	}

	/**
	 * Создание сервиса карты модуля location
	 *
	 * @returns {Object}
	 */
	function createMapService()
	{
		var sourceCode = BX.message('LOCATION_WIDGET_SOURCE_CODE');
		var languageId = BX.message('LOCATION_WIDGET_LANGUAGE_ID');
		var sourceLanguageId = BX.message('LOCATION_WIDGET_SOURCE_LANGUAGE_ID');
		var sourceParams = BX.message('LOCATION_WIDGET_SOURCE_PARAMS') || {};

		if (!sourceCode)
		{
			return null;
		}

		try
		{
			var source = SourceFactory.create(sourceCode, languageId, sourceLanguageId, Object.assign({}, sourceParams));
			return source && source.map;
		}
		catch (e)
		{
			return null;
		}
	}

	/**
	 * Создание readonly-поля в стиле штатных доп-полей
	 *
	 * @param {string} title название поля
	 * @param {string} value значение поля
	 */
	function createReadonlyField(title, value)
	{
		var block = document.createElement('div');
		block.className = 'map-address-info-item';

		var label = document.createElement('span');
		label.className = 'map-address-info-label';
		label.textContent = title + ': ';

		var valueEl = document.createElement('span');
		valueEl.className = 'map-address-info-value';
		valueEl.textContent = value || '';

		block.appendChild(label);
		block.appendChild(valueEl);

		return { block: block, input: valueEl };
	}

	/**
	 * Экранирование спецсимволов для вывода в разметку
	 *
	 * @param {string} value исходный текст
	 * @returns {string}
	 */
	function escapeHtml(value)
	{
		return String(value || '').replace(/[&<>"']/g, function (ch)
		{
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
		});
	}
	/**
	 * Разбор строки адреса на улицу и дом
	 *
	 * @param {string} line1 строка адреса
	 * @returns {Object}
	 */
	function splitStreetHouse(line1)
	{
		var text = String(line1 || '').trim();
		if (!text)
		{
			return { street: '', house: '' };
		}

		var m = text.match(/^(.*?)(?:,\s*|\s+)([0-9][^\s,]*)\s*$/);
		var street = m ? m[1].trim() : text;
		var house = m ? m[2].trim() : '';

		street = street.replace(/^(улица|ул|переулок|пер|проспект|пр-т|пр|шоссе|ш|бульвар|б-р|проезд|пр-д|набережная|наб|площадь|пл|тупик|туп|микрорайон|мкр)\.?\s+/i, '');

		return { street: street, house: house };
	}

	/**
	 * Создание редактируемого поля в стиле штатных доп-полей
	 *
	 * @param {string} title название поля
	 * @param {string} value значение поля
	 * @param {boolean} required обязательное поле
	 */
	function createEditableField(title, value, required)
	{
		var block = document.createElement('div');
		block.className = 'ui-entity-editor-content-block ui-entity-editor-field-text';

		var titleBlock = document.createElement('div');
		titleBlock.className = 'ui-entity-editor-block-title';
		var label = document.createElement('label');
		label.className = 'ui-entity-editor-block-title-text';
		label.textContent = title + ':';
		if (required)
		{
			var star = document.createElement('span');
			star.className = 'map-address-required';
			star.textContent = ' *';
			label.appendChild(star);
		}
		titleBlock.appendChild(label);

		var contentBlock = document.createElement('div');
		contentBlock.className = 'ui-entity-editor-content-block';
		var ctl = document.createElement('div');
		ctl.className = 'ui-ctl ui-ctl-textbox ui-ctl-w100';
		var input = document.createElement('input');
		input.type = 'text';
		input.className = 'ui-ctl-element';
		input.value = value || '';
		ctl.appendChild(input);

		contentBlock.appendChild(ctl);
		block.appendChild(titleBlock);
		block.appendChild(contentBlock);

		return { block: block, input: input };
	}
	/**
	 * Отметка обязательных штатных полей адреса звёздочкой
	 *
	 * @param {Element} container контейнер полей
	 */
	function processStateFields(container)
	{
		if (!container)
		{
			return;
		}

		var required = ['Страна', 'Регион', 'Населенный пункт'];
		var hiddenTitle = 'Улица, номер дома';
		var labels = container.querySelectorAll('.ui-entity-editor-block-title-text');

		for (var i = 0; i < labels.length; i++)
		{
			var text = (labels[i].textContent || '').replace(/:\s*$/, '').trim();

			if (text === hiddenTitle)
			{
				// Скрытие объединённого штатного поля улицы и дома
				var fieldBlock = labels[i].parentNode ? labels[i].parentNode.parentNode : null;
				if (fieldBlock)
				{
					fieldBlock.style.display = 'none';
				}

				continue;
			}

			for (var j = 0; j < required.length; j++)
			{
				if (text === required[j])
				{
					var star = document.createElement('span');
					star.className = 'map-address-required';
					star.textContent = ' *';
					labels[i].appendChild(star);
					break;
				}
			}
		}
	}
	/**
	 * Разбор номера дома на корпус и строение
	 *
	 * @param {string} building номер дома
	 * @returns {Object}
	 */
	function splitHouseParts(building)
	{
		building = String(building || '').trim();
		if (!building)
		{
			return { house: '', building: '', block: '' };
		}

		var original = building;
		var block = '';
		var buildingPart = '';

		var mBlock = building.match(/(?:стр|строение|с)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/i);
		if (mBlock && typeof mBlock.index === 'number')
		{
			block = building.slice(mBlock.index).trim();
			building = building.slice(0, mBlock.index).trim();
		}

		var mBuilding = building.match(/(?:корп|корпус|к)\.?\s*[0-9][0-9A-Za-zА-Яа-яЁё\/\-]*\s*$/i);
		if (mBuilding && typeof mBuilding.index === 'number')
		{
			buildingPart = building.slice(mBuilding.index).trim();
			building = building.slice(0, mBuilding.index).trim();
		}

		var house = building.trim();
		if (house === '' || !/\d/.test(house))
		{
			return { house: original, building: '', block: '' };
		}

		return { house: house, building: buildingPart, block: block };
	}
	/**
	 * Разбор первой строки адреса на части
	 *
	 * @param {string} line1 строка адреса
	 * @returns {Object}
	 */
	function splitLine1House(line1)
	{
		var text = String(line1 || '').trim();
		if (!text)
		{
			return { street: '', house: '', building: '', block: '' };
		}

		// Отделение улицы от дома с корпусом и строением
		var m = text.match(/^(.*?)(?:,\s*|\s+)([0-9].*)\s*$/);
		if (!m)
		{
			return { street: text, house: '', building: '', block: '' };
		}

		var parts = splitHouseParts(m[2]);

		return { street: m[1].trim(), house: parts.house, building: parts.building, block: parts.block };
	}
	/**
	 * Сборка адреса из ответа Dadata
	 *
	 * @param {Object} data ответ сервиса
	 * @param {number} lat широта
	 * @param {number} lon долгота
	 * @returns {Object}
	 */
	function buildAddressFromDadata(data, lat, lon)
	{
		var init = {
			languageId: BX.message('LOCATION_WIDGET_LANGUAGE_ID') || 'ru'
		};
		if (lat && lon)
		{
			init.latitude = String(lat);
			init.longitude = String(lon);
		}

		var address = new Address(init);

		var country = data.country || '';
		var region = data.region || '';
		var locality = data.city || data.settlement || '';
		var street = data.street_with_type || data.street || '';
		var house = data.house || '';
		var blockType = String(data.block_type || '').toLowerCase();
		var block = data.block || '';
		var flat = data.flat || '';
		var postal = data.postal_code || '';

		// Полный номер дома для поля BUILDING
		var building = house;
		if (block)
		{
			if (blockType === 'к' || blockType === 'корп' || blockType === 'корпус')
			{
				building = building ? building + ' к' + block : 'к' + block;
			}
			else
			{
				building = building ? building + ' с' + block : 'с' + block;
			}
		}

		// Дополнительная строка адреса без корпуса и строения
		var line1 = street;
		if (house)
		{
			line1 = line1 ? line1 + ', ' + house : house;
		}

		address.setFieldValue(AddressType.COUNTRY, country);
		address.setFieldValue(AddressType.ADM_LEVEL_1, region);
		address.setFieldValue(AddressType.ADM_LEVEL_2, data.city_district_with_type || data.city_district || '');
		address.setFieldValue(AddressType.LOCALITY, locality);
		address.setFieldValue(AddressType.STREET, street);
		address.setFieldValue(AddressType.BUILDING, building);
		address.setFieldValue(AddressType.ADDRESS_LINE_1, line1);
		address.setFieldValue(AddressType.POSTAL_CODE, postal);
		if (flat)
		{
			address.setFieldValue(AddressType.ADDRESS_LINE_2, flat);
		}

		return address;
	}
	/**
	 * Создание контрола поля адреса с картой
	 *
	 * @param {Object} params параметры поля
	 */
	function MapEntry(params)
	{
		this.fieldName = params.fieldName;
		this.fieldFormName = params.fieldFormName;
		this.address = params.address || null;

		this.layoutNode = null;
		this.widget = null;
		this.mapService = null;
		this.mapContainer = null;
		this.userInput = null;
		this.fieldsContainer = null;
		this.detailsToggle = null;
		this.coordsBlock = null;
		this.latInput = null;
		this.lonInput = null;
		this.coordJsonInput = null;
		this.dadataBlock = null;
		this.copyButton = null;
		this.dadataFields = [];
		this.valueInput = null;
		this.formattedInput = null;
		this.fieldWrapper = null;
		this.fieldErrorObserver = null;
		this.fieldErrorObserverTimer = null;
		this.fieldErrorObserverAttempts = 0;

		this.dadataRequestCount = 0;
		this.dadataRequestLimit = 50;
		this.dadataCache = {};
		this.dadataTimer = null;

		this.suggestDropdown = null;
		this.suggestTimer = null;
		this.suggestRequestId = 0;

		this.pointDataCache = {};
		this.pointDataLoading = {};
	}

	/**
	 * Отрисовка разметки поля
	 */
	MapEntry.prototype.layout = function ()
	{
		var self = this;

		this.widget = (new WidgetFactory()).createAddressWidget({
			address: this.address,
			mode: ControlMode.edit,
			mapBehavior: 'manual',
			useFeatures: {
				fields: true,
				map: false,
				autocomplete: false
			}
		});

		this.userInput = document.createElement('input');
		this.userInput.type = 'text';
		this.userInput.className = 'ui-ctl-element';
		this.userInput.setAttribute('autocomplete', 'off');

		var clearButton = document.createElement('button');
		clearButton.type = 'button';
		clearButton.className = 'ui-ctl-after ui-ctl-icon-clear';
		clearButton.addEventListener('click', function ()
		{
			self.clearAddress();
		});

		// Обёртка инпута только с полем и кнопкой очистки
		var inputWrapper = document.createElement('div');
		inputWrapper.className = 'ui-ctl ui-ctl-w100 ui-ctl-after-icon';
		inputWrapper.style.position = 'relative';
		inputWrapper.appendChild(this.userInput);
		inputWrapper.appendChild(clearButton);

		this.suggestDropdown = document.createElement('div');
		this.suggestDropdown.className = 'map-address-suggest';
		inputWrapper.appendChild(this.suggestDropdown);

		// Серые readonly-данные, координаты и Dadata
		this.mapInfoOverlay = document.createElement('div');
		this.mapInfoOverlay.className = 'map-address-map-overlay';

		// Штатные доп-поля + координаты и Dadata
		this.fieldsContainer = document.createElement('div');
		this.fieldsContainer.className = 'location-fields-control-block';

		this.osmFieldsContainer = document.createElement('div');
		this.osmFieldsContainer.className = 'map-address-osm-fields';

		var latField = createReadonlyField('Широта', this.address ? this.address.latitude : '');
		this.latInput = latField.input;

		var lonField = createReadonlyField('Долгота', this.address ? this.address.longitude : '');
		this.lonInput = lonField.input;

		var coordJsonField = createReadonlyField('Координаты (JSON)', '');
		this.coordJsonInput = coordJsonField.input;

		this.coordsBlock = document.createElement('div');
		this.coordsBlock.className = 'map-address-coords';
		this.coordsBlock.appendChild(latField.block);
		this.coordsBlock.appendChild(lonField.block);
		this.coordsBlock.appendChild(coordJsonField.block);

		this.dadataBlock = document.createElement('div');
		this.dadataBlock.className = 'map-address-dadata';


		for (var i = 0; i < DADATA_FIELDS.length; i++)
		{
			var fieldKey = DADATA_FIELDS[i][0];
			var f = createReadonlyField(DADATA_FIELDS[i][1], '');
			this.dadataBlock.appendChild(f.block);
			this.dadataFields.push({ key: fieldKey, input: f.input });
		}

		this.detailsToggle = document.createElement('span');
		this.detailsToggle.className = 'ui-link ui-link-secondary address-control-mode-switch';
		this.detailsToggle.textContent = 'подробно';
		this.detailsToggle.addEventListener('click', function ()
		{
			self.onDetailsToggleClick();
		});

		var detailsToggleWrapper = document.createElement('div');
		detailsToggleWrapper.className = 'address-control-mode-switch-wrapper';
		detailsToggleWrapper.appendChild(this.detailsToggle);

		this.valueInput = document.createElement('input');
		this.valueInput.type = 'hidden';
		this.valueInput.name = this.fieldFormName;
		this.valueInput.value = this.getInitialValue();

		var manualEditFlag = document.createElement('input');
		manualEditFlag.type = 'hidden';
		manualEditFlag.name = this.fieldName + '_manual_edit';
		manualEditFlag.value = 'Y';

		this.formattedInput = document.createElement('input');
		this.formattedInput.type = 'hidden';
		this.formattedInput.name = this.fieldName + '_formatted';
		this.formattedInput.value = this.getRawFormattedValue();

		this.mapContainer = document.createElement('div');
		this.mapContainer.className = 'map-address-map';

		var savedMapHeight = 0;
		try
		{
			savedMapHeight = parseInt(localStorage.getItem('fgMapAddressHeight') || '', 10) || 0;
		}
		catch (e) {}

		if (savedMapHeight >= 150 && savedMapHeight <= 900)
		{
			this.mapContainer.style.height = savedMapHeight + 'px';
		}

		this.resizeHandle = document.createElement('div');
		this.resizeHandle.className = 'map-address-resize';
		this.resizeHandle.title = 'Потяните, чтобы изменить высоту карты';
		this.resizeHandle.setAttribute('role', 'separator');
		this.resizeHandle.setAttribute('aria-label', 'Изменить высоту карты');

		this.layoutNode = document.createElement('div');
		this.layoutNode.className = 'map-address-entry';
		this.layoutNode.appendChild(detailsToggleWrapper);
		this.layoutNode.appendChild(inputWrapper);
		this.layoutNode.appendChild(this.fieldsContainer);
		this.layoutNode.appendChild(this.mapContainer);
		this.layoutNode.appendChild(this.resizeHandle);
		this.layoutNode.appendChild(this.valueInput);
		this.layoutNode.appendChild(manualEditFlag);
		this.layoutNode.appendChild(this.formattedInput);

		// Штатные OSM-поля
		this.fieldsContainer.appendChild(this.osmFieldsContainer);

		this.widget.render({
			inputNode: this.userInput,
			controlWrapper: this.layoutNode,
			fieldsContainer: this.osmFieldsContainer
		});

		var initialBuilding = this.address ? (this.address.getFieldValue(AddressType.BUILDING) || '') : '';
		var initialParts = splitHouseParts(initialBuilding);
		var initialStreet = this.address ? (this.address.getFieldValue(AddressType.STREET) || '') : '';

		this.streetField = createEditableField('Улица', initialStreet, true);
		this.houseField = createEditableField('Номер дома', initialParts.house, false);
		this.buildingField = createEditableField('Корпус', initialParts.building || '');
		this.blockField = createEditableField('Строение', initialParts.block || '');
		this.osmFieldsContainer.appendChild(this.streetField.block);
		this.osmFieldsContainer.appendChild(this.houseField.block);
		this.osmFieldsContainer.appendChild(this.buildingField.block);
		this.osmFieldsContainer.appendChild(this.blockField.block);

		this.streetField.input.addEventListener('change', function () { self.updateHouseAndBlock(); });
		this.houseField.input.addEventListener('change', function () { self.updateHouseAndBlock(); });
		this.buildingField.input.addEventListener('change', function () { self.updateHouseAndBlock(); });
		this.blockField.input.addEventListener('change', function () { self.updateHouseAndBlock(); });
		this.mapInfoOverlay.appendChild(this.coordsBlock);
		this.mapInfoOverlay.appendChild(this.dadataBlock);

		this.copyButton = document.createElement('button');
		this.copyButton.type = 'button';
		this.copyButton.className = 'map-address-overlay-copy';
		this.copyButton.title = 'Скопировать данные';
		this.copyButton.innerHTML = '<span class="map-address-overlay-copy-text">Копировать</span>';
		this.copyButton.addEventListener('click', function (event)
		{
			event.preventDefault();
			event.stopPropagation();
			self.copyOverlayData();
		});
		this.mapInfoOverlay.appendChild(this.copyButton);

		this.widget.subscribeOnAddressChangedEvent(function (event)
		{
			self.applyAddress(event.getData().address);
		});

		this.initMap();
		this.initMapResize();
		this.updateCoords();

		// Overlay с координатами
		if (this.mapInfoOverlay && this.mapContainer)
		{
			this.mapContainer.appendChild(this.mapInfoOverlay);
		}

		if (this.address)
		{
			this.syncDadataFromAddress(this.address);
		}

		if (this.address && hasCoordinates(this.address))
		{
			this.requestDadata(parseFloat(this.address.latitude), parseFloat(this.address.longitude), getAddressText(this.address));
		}

		this.initSuggest();
		processStateFields(this.osmFieldsContainer);
		this.refreshRequiredHighlight();

		return this.layoutNode;
	};

	/**
	 * Подключение вертикального изменения размера карты
	 */
	MapEntry.prototype.initMapResize = function ()
	{
		var self = this;
		var handle = this.resizeHandle;

		if (!handle || !this.mapContainer)
		{
			return;
		}

		var dragging = false;
		var startY = 0;
		var startHeight = 0;

		/**
		 * Перемещение карты при перетаскивании
		 *
		 * @param {Event} event событие мыши
		 */
		var onMove = function (event)
		{
			if (!dragging)
			{
				return;
			}

			var height = startHeight + (event.clientY - startY);
			height = Math.max(150, Math.min(900, height));
			self.mapContainer.style.height = height + 'px';

			if (self.mapService && self.mapService.map && typeof self.mapService.map.invalidateSize === 'function')
			{
				self.mapService.map.invalidateSize();
			}
		};

		/**
		 * Завершение перетаскивания карты
		 */
		var onUp = function ()
		{
			if (!dragging)
			{
				return;
			}

			dragging = false;
			document.body.style.cursor = '';
			document.body.style.userSelect = '';

			try
			{
				localStorage.setItem('fgMapAddressHeight', String(self.mapContainer.offsetHeight));
			}
			catch (e) {}

			document.removeEventListener('mousemove', onMove);
			document.removeEventListener('mouseup', onUp);
		};

		handle.addEventListener('mousedown', function (event)
		{
			event.preventDefault();
			dragging = true;
			startY = event.clientY;
			startHeight = self.mapContainer.offsetHeight;
			document.body.style.cursor = 'ns-resize';
			document.body.style.userSelect = 'none';

			document.addEventListener('mousemove', onMove);
			document.addEventListener('mouseup', onUp);
		});
	};
	/**
	 * Заполнение полей улицы дома и строения данными штатных полей
	 *
	 * @param {Object} address объект адреса
	 */
	MapEntry.prototype.syncDadataFromAddress = function (address)
	{
		if (!address || !this.dadataFields.length)
		{
			return;
		}

		var line1 = address.getFieldValue(AddressType.ADDRESS_LINE_1) || '';
		var parts = splitLine1House(line1);
		var street = parts.street.replace(/^(улица|ул|переулок|пер|проспект|пр-т|пр|шоссе|ш|бульвар|б-р|проезд|пр-д|набережная|наб|площадь|пл|тупик|туп|микрорайон|мкр)\.?\s+/i, '');
		var values = { street: street, house: parts.house };

		for (var i = 0; i < this.dadataFields.length; i++)
		{
			var key = this.dadataFields[i].key;
			if (values.hasOwnProperty(key))
			{
				this.dadataFields[i].input.textContent = values[key];
			}
		}
	};

	/**
	 * Перемещение карты на точку выбранного адреса
	 *
	 * @param {Object} address объект адреса
	 */
	MapEntry.prototype.moveMapToAddress = function (address)
	{
		if (!this.mapService)
		{
			return;
		}

		var coords = getAddressCoords(address);
		if (!coords)
		{
			return;
		}

		var lat = parseFloat(coords.lat);
		var lon = parseFloat(coords.lon);
		var current = this.mapService.location;

		if (current && Math.abs(parseFloat(current.latitude) - lat) < 1e-7 && Math.abs(parseFloat(current.longitude) - lon) < 1e-7)
		{
			return;
		}

		this.mapService.location = new Location({ latitude: lat, longitude: lon });
	};
	/**
	 * Получение координат по тексту адреса через подсказки Dadata
	 *
	 * @param {Object} address объект адреса
	 */
	MapEntry.prototype.geocodeTextAddress = function (address)
	{
		var self = this;
		var text = getAddressText(address);

		if (!text || text.length < 5 || this.geocodeTextInFlight === text)
		{
			return;
		}

		this.geocodeTextInFlight = text;

		BX.ajax.runComponentAction('fg:fileman.field.address.dadata', 'geolocate', {
			mode: 'class',
			data: { lat: 0, lon: 0, query: text }
		}).then(function (response)
		{
			var data = response && response.data ? response.data : null;
			if (!data || !data.coordinates || !data.coordinates.lat)
			{
				return;
			}

			address.latitude = data.coordinates.lat;
			address.longitude = data.coordinates.lng;
			self.address = address;
			self.updateCoords();
			self.moveMapToAddress(address);
			self.valueInput.value = isComplete(address) ? address.toJson() : '';
		}).catch(function () {});
	};
	/**
	 * Обновление дома и корпуса по введённым полям
	 */
	MapEntry.prototype.updateHouseAndBlock = function ()
	{
		if (!this.address || !this.houseField || !this.blockField)
		{
			return;
		}

		var house = this.houseField.input.value.trim();
		var building = this.buildingField ? this.buildingField.input.value.trim() : '';
		var block = this.blockField.input.value.trim();
		var street = this.streetField ? this.streetField.input.value.trim() : (this.address.getFieldValue(AddressType.STREET) || '');

		var housePart = house;
		if (building)
		{
			housePart = housePart ? housePart + ' к' + building : 'к' + building;
		}
		if (block)
		{
			housePart = housePart ? housePart + ' с' + block : 'с' + block;
		}

		var line1 = street;
		if (house)
		{
			line1 = line1 ? line1 + ', ' + house : house;
		}

		this.address.setFieldValue(AddressType.STREET, street);
		this.address.setFieldValue(AddressType.BUILDING, housePart);
		if (line1)
		{
			this.address.setFieldValue(AddressType.ADDRESS_LINE_1, line1);
		}

		this.widget.address = this.address;
		this.valueInput.value = isComplete(this.address) ? this.address.toJson() : '';
		this.formattedInput.value = this.getRawFormattedValue();
		this.refreshRequiredHighlight();

		BX.onCustomEvent(window, 'onUIEntityEditorUserFieldExternalChanged', [this.fieldName]);
		BX.onCustomEvent(window, 'onCrmEntityEditorUserFieldExternalChanged', [this.fieldName]);
	};
	/**
	 * Подсветка конкретных незаполненных обязательных полей адреса.
	 * Работает только когда штатная валидация CRM пометила поле ошибкой.
	 */
	MapEntry.prototype.refreshRequiredHighlight = function ()
	{
		var active = !!(this.fieldWrapper && this.fieldWrapper.classList.contains('ui-entity-editor-field-error'));
		var missing = active ? (this.address ? getMissingList(this.address) : getMissingList(null)) : [];
		var flags = {};
		for (var i = 0; i < missing.length; i++)
		{
			flags[missing[i]] = true;
		}

		this.setFieldError(this.mapContainer, !!flags['coords']);
		this.setStandardFieldError('Страна', !!flags['country']);
		this.setStandardFieldError('Регион', !!flags['region']);
		this.setStandardFieldError('Населенный пункт', !!flags['locality']);
		this.setFieldError(this.streetField ? this.streetField.block : null, !!flags['street']);
	};

	/**
	 * Наблюдение за штатной ошибкой поля в редакторе карточки
	 */
	MapEntry.prototype.initValidationObserver = function ()
	{
		var self = this;

		if (this.fieldErrorObserver)
		{
			return;
		}

		var node = this.layoutNode;
		var wrapper = null;
		while (node && node !== document.body)
		{
			if (node.classList && node.classList.contains('ui-entity-editor-content-block'))
			{
				for (var i = 0; i < node.children.length; i++)
				{
					if (node.children[i].classList && node.children[i].classList.contains('ui-entity-editor-block-title'))
					{
						wrapper = node;
						break;
					}
				}
				if (wrapper)
				{
					break;
				}
			}
			node = node.parentElement;
		}

		if (!wrapper)
		{
			this.fieldErrorObserverAttempts++;
			if (this.fieldErrorObserverAttempts < 20)
			{
				this.fieldErrorObserverTimer = window.setTimeout(function ()
				{
					self.initValidationObserver();
				}, 200);
			}
			return;
		}

		this.fieldWrapper = wrapper;
		if (typeof MutationObserver !== 'undefined')
		{
			this.fieldErrorObserver = new MutationObserver(function ()
			{
				self.refreshRequiredHighlight();
			});
			this.fieldErrorObserver.observe(wrapper, { attributes: true, attributeFilter: ['class'] });
		}

		this.refreshRequiredHighlight();
	};

	/**
	 * Подсветка штатного поля по заголовку
	 */
	MapEntry.prototype.setStandardFieldError = function (title, flag)
	{
		if (!this.osmFieldsContainer)
		{
			return;
		}

		var labels = this.osmFieldsContainer.querySelectorAll('.ui-entity-editor-block-title-text');
		for (var i = 0; i < labels.length; i++)
		{
			var text = (labels[i].textContent || '').trim();
			if (text.indexOf(title) === 0)
			{
				var block = labels[i].parentNode ? labels[i].parentNode.parentNode : null;
				this.setFieldError(block, flag);
				break;
			}
		}
	};

	/**
	 * Подсветка произвольного узла
	 */
	MapEntry.prototype.setFieldError = function (node, flag)
	{
		if (!node)
		{
			return;
		}

		if (flag)
		{
			node.classList.add('map-address-field-error');
		}
		else
		{
			node.classList.remove('map-address-field-error');
		}
	};

	/**
	 * Переключение блока дополнительных полей
	 */
	MapEntry.prototype.onDetailsToggleClick = function ()
	{
		if (!this.fieldsContainer || !this.detailsToggle)
		{
			return;
		}

		var shown = this.fieldsContainer.classList.contains('visible');
		if (shown)
		{
			this.fieldsContainer.classList.remove('visible');
			this.detailsToggle.textContent = 'подробно';
		}
		else
		{
			this.fieldsContainer.classList.add('visible');
			this.detailsToggle.textContent = 'кратко';
		}
	};

	/**
	 * Раскрытие блока дополнительных полей
	 */
	MapEntry.prototype.showDetails = function ()
	{
		if (this.fieldsContainer && !this.fieldsContainer.classList.contains('visible'))
		{
			this.fieldsContainer.classList.add('visible');
			if (this.detailsToggle)
			{
				this.detailsToggle.textContent = 'кратко';
			}
		}
	};

	/**
	 * Инициализация карты и виджета адреса
	 */
	MapEntry.prototype.initMap = function ()
	{
		var self = this;

		this.mapService = createMapService();
		if (!this.mapService)
		{
			this.mapContainer.style.display = 'none';
			return;
		}

		this.mapService.onLocationChangedEventSubscribe(function (event)
		{
			var location = event.getData().location;
			if (!location)
			{
				self.clearAutoFields();
				return;
			}

			var address = location.toAddress();
			self.widget.address = address;
			self.applyAddress(address);
		});

		this.mapService.render({
			mapContainer: this.mapContainer,
			location: this.getInitialLocation(),
			mode: ControlMode.edit
		});

		setTimeout(function ()
		{
			if (self.mapService && self.mapService.map && typeof self.mapService.map.invalidateSize === 'function')
			{
				self.mapService.map.invalidateSize();
			}
		}, 300);

		if (typeof ResizeObserver !== 'undefined')
		{
			var ro = new ResizeObserver(function ()
			{
				if (self.mapService && self.mapService.map && typeof self.mapService.map.invalidateSize === 'function')
				{
					self.mapService.map.invalidateSize();
				}

				if (typeof self.positionProjectMarkers === 'function')
				{
					self.positionProjectMarkers();
				}
			});
			ro.observe(self.mapContainer);
		}

		this.loadProjectMarkers();
	};

	/**
	 * Получение начального положения карты
	 *
	 * @returns {Object}
	 */
	MapEntry.prototype.getInitialLocation = function ()
	{
		if (hasCoordinates(this.address))
		{
			return new Location({
				latitude: this.address.latitude,
				longitude: this.address.longitude
			});
		}

		return new Location({ latitude: DEFAULT_LAT, longitude: DEFAULT_LON });
	};

	/**
	 * Применение адреса к карте и полям
	 *
	 * @param {Object} address объект адреса
	 */
	MapEntry.prototype.applyAddress = function (address)
	{
		if (!address)
		{
			return;
		}

		this.address = address;

		// Сброс автополей чтобы не остались старые значения
		this.fillDadata({});
		this.updateCoords();
		this.syncDadataFromAddress(address);
		this.moveMapToAddress(address);

		if (!hasCoordinates(address))
		{
			this.geocodeTextAddress(address);
		}

		if (this.streetField)
		{
			this.streetField.input.value = address.getFieldValue(AddressType.STREET) || '';
		}

		if (this.houseField)
		{
			var houseParts = splitHouseParts(address.getFieldValue(AddressType.BUILDING) || "");
			this.houseField.input.value = houseParts.house;
			if (this.buildingField)
			{
				this.buildingField.input.value = houseParts.building;
			}
			if (this.blockField)
			{
				this.blockField.input.value = houseParts.block;
			}
		}

		if (isComplete(address))
		{
			this.valueInput.value = address.toJson();
			this.requestDadata(parseFloat(address.latitude), parseFloat(address.longitude), getAddressText(address));
		}
		else
		{
			this.valueInput.value = '';
			this.showDetails();
		}

		this.formattedInput.value = this.getRawFormattedValue();
		this.refreshRequiredHighlight();

		BX.onCustomEvent(window, 'onUIEntityEditorUserFieldExternalChanged', [this.fieldName]);
		BX.onCustomEvent(window, 'onCrmEntityEditorUserFieldExternalChanged', [this.fieldName]);
	};

	/**
	 * Обновление координат в скрытом поле
	 */
	MapEntry.prototype.updateCoords = function ()
	{
		var coords = getAddressCoords(this.address);
		var lat = coords ? coords.lat : '';
		var lon = coords ? coords.lon : '';

		if (this.latInput)
		{
			this.latInput.textContent = lat;
		}
		if (this.lonInput)
		{
			this.lonInput.textContent = lon;
		}
		if (this.coordJsonInput)
		{
			this.coordJsonInput.textContent = coords ? JSON.stringify({ lat: parseFloat(lat), lng: parseFloat(lon) }) : '';
		}
	};

	/**
	 * Копирование данных блока координат и Dadata в буфер обмена
	 */
	MapEntry.prototype.copyOverlayData = function ()
	{
		if (!this.mapInfoOverlay)
		{
			return;
		}

		var items = this.mapInfoOverlay.querySelectorAll('.map-address-info-item');
		var lines = [];

		for (var i = 0; i < items.length; i++)
		{
			var label = items[i].querySelector('.map-address-info-label');
			var value = items[i].querySelector('.map-address-info-value');
			var text = value ? String(value.textContent || '').trim() : '';

			if (text === '')
			{
				continue;
			}

			var name = label ? String(label.textContent || '').trim() : '';
			if (name.charAt(name.length - 1) === ':')
			{
				name = name.slice(0, -1).trim();
			}

			lines.push(name !== '' ? name + ': ' + text : text);
		}

		var text = lines.join('\n');

		if (text === '')
		{
			return;
		}

		var self = this;
		var done = function ()
		{
			if (self.copyButton)
			{
				var copyText = self.copyButton.querySelector('.map-address-overlay-copy-text');
				if (copyText)
				{
					copyText.textContent = 'Скопировано';
				}
				window.setTimeout(function ()
				{
					if (copyText)
					{
						copyText.textContent = 'Копировать';
					}
				}, 1500);
			}
		};

		if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function')
		{
			navigator.clipboard.writeText(text).then(done).catch(function ()
			{
				self.copyOverlayTextFallback(text, done);
			});
		}
		else
		{
			this.copyOverlayTextFallback(text, done);
		}
	};

	/**
	 * Резервное копирование текста через скрытую textarea
	 *
	 * @param {string} text текст
	 * @param {Function} done callback успеха
	 */
	MapEntry.prototype.copyOverlayTextFallback = function (text, done)
	{
		var textarea = document.createElement('textarea');
		textarea.value = text;
		textarea.setAttribute('readonly', '');
		textarea.style.position = 'fixed';
		textarea.style.opacity = '0';
		document.body.appendChild(textarea);
		textarea.select();

		try
		{
			document.execCommand('copy');
			if (typeof done === 'function')
			{
				done();
			}
		}
		catch (e)
		{
		}

		document.body.removeChild(textarea);
	};

	/**
	 * Запрос к Dadata по координатам, дебаунс, кэш по точке и лимиты
	 */
	MapEntry.prototype.requestDadata = function (lat, lon, query)
	{
		if (!lat || !lon)
		{
			return;
		}

		var key = Math.round(lat * 100000) + ',' + Math.round(lon * 100000);

		if (this.dadataCache.hasOwnProperty(key))
		{
			this.fillDadata(this.dadataCache[key]);
			return;
		}

		if (this.dadataRequestCount >= this.dadataRequestLimit)
		{
			return;
		}

		var self = this;
		clearTimeout(this.dadataTimer);
		this.dadataTimer = setTimeout(function ()
		{
			self.doDadataRequest(lat, lon, key, query);
		}, 350);
	};

	/**
	 * Запрос подсказок Dadata по координатам
	 *
	 * @param {number} lat широта
	 * @param {number} lon долгота
	 * @param {string} key ключ запроса
	 * @param {string} query текст адреса
	 */
	MapEntry.prototype.doDadataRequest = function (lat, lon, key, query)
	{
		var self = this;
		this.dadataRequestCount++;

		BX.ajax.runComponentAction('fg:fileman.field.address.dadata', 'geolocate', {
			mode: 'class',
			data: { lat: lat, lon: lon, query: query || '' }
		})
			.then(function (response) { return response.data; })
			.then(function (data)
			{
				if (data && typeof data === 'object' && !data.error)
				{
					self.dadataCache[key] = data;
					self.fillDadata(data);
				}
				else
				{
					self.fillDadata({});
				}
			})
			.catch(function ()
			{
				self.fillDadata({});
			});
	};

	/**
	 * Заполнение полей данными Dadata
	 *
	 * @param {Object} data ответ сервиса
	 */
	MapEntry.prototype.fillDadata = function (data)
	{
		for (var i = 0; i < this.dadataFields.length; i++)
		{
			var key = this.dadataFields[i].key;

			if (key === 'street' || key === 'house')
			{
				continue;
			}

			var value = data ? data[key] : '';
			this.dadataFields[i].input.textContent = (value !== undefined && value !== null) ? value : '';
		}

		// Заполняем Район из Dadata, если OSM его не дал
		if (this.address && data && data.cityDistrict && !this.address.getFieldValue(AddressType.ADM_LEVEL_2))
		{
			this.address.setFieldValue(AddressType.ADM_LEVEL_2, data.cityDistrict);
			this.widget.address = this.address;
		}
	};

	/**
	 * Очистка автоматически заполненных полей
	 */
	MapEntry.prototype.clearAutoFields = function ()
	{
		this.fillDadata({});
		this.updateCoords();
	};

	/**
	 * Очистка адреса и координат поля
	 */
	MapEntry.prototype.clearAddress = function ()
	{
		this.widget.resetView();
		this.widget.address = null;
		this.address = null;
		this.userInput.value = '';
		this.valueInput.value = '';
		this.formattedInput.value = '';

		if (this.mapService)
		{
			this.mapService.location = this.getInitialLocation();
		}

		this.clearAutoFields();
		this.userInput.focus();

		BX.onCustomEvent(window, 'onUIEntityEditorUserFieldExternalChanged', [this.fieldName]);
		BX.onCustomEvent(window, 'onCrmEntityEditorUserFieldExternalChanged', [this.fieldName]);
	};

	/**
	 * Получение значения поля для сохранения
	 *
	 * @returns {string}
	 */
	MapEntry.prototype.getRawFormattedValue = function ()
	{
		var formatted = this.address ? getAddressText(this.address) : '';
		if (hasCoordinates(this.address))
		{
			return formatted + '|' + this.address.latitude + ';' + this.address.longitude;
		}

		return formatted;
	};

	/**
	 * Получение начального значения поля
	 *
	 * @returns {string}
	 */
	MapEntry.prototype.getInitialValue = function ()
	{
		if (!this.address)
		{
			return '';
		}

		var id = parseInt(this.address.id, 10) || 0;

		if (id === 0)
		{
			if (this.address.location)
			{
				return this.address.toJson();
			}

			var line2 = this.address.getFieldValue(AddressType.ADDRESS_LINE_2) || '';
			return line2 + '|' + (this.address.latitude || '') + ';' + (this.address.longitude || '');
		}

		return getAddressText(this.address) + '|' +
			(this.address.latitude || '') + ';' + (this.address.longitude || '') +
			'|' + id;
	};

	/**
	 * Загрузка точек проектов для карты
	 */
	MapEntry.prototype.loadProjectMarkers = function ()
	{
		var self = this;

		if (!PROJECT_ENTITY_TYPE_ID || !this.mapService || !this.mapService.map)
		{
			return;
		}

		BX.ajax.runComponentAction('fg:fileman.field.address.dadata', 'points', {
			mode: 'class',
			data: { entityTypeId: PROJECT_ENTITY_TYPE_ID }
		})
			.then(function (response) { return response.data; })
			.then(function (points)
			{
				if (!Array.isArray(points) || points.length === 0)
				{
					return;
				}

				self.renderProjectMarkers(points);
			})
			.catch(function () {});
	};

	/**
	 * Отрисовка точек других проектов поверх карты
	 *
	 * @param {Array} points точки проектов
	 */
	MapEntry.prototype.renderProjectMarkers = function (points)
	{
		var self = this;
		var map = this.mapService && this.mapService.map;

		if (
			!map
			|| typeof map.getContainer !== 'function'
			|| typeof map.latLngToContainerPoint !== 'function'
			|| typeof map.on !== 'function'
		)
		{
			return;
		}

		var container = map.getContainer();
		if (!container)
		{
			return;
		}

		this.closeProjectPopup();

		if (this.projectMarkersLayer && this.projectMarkersLayer.parentNode)
		{
			this.projectMarkersLayer.parentNode.removeChild(this.projectMarkersLayer);
		}

		var layer = document.createElement('div');
		layer.className = 'map-address-project-markers';
		container.appendChild(layer);

		this.projectMarkersLayer = layer;
		this.projectMarkers = [];

		points.forEach(function (point)
		{
			if (!point || !point.lat || !point.lon)
			{
				return;
			}

			var title = typeof point.title === 'string' ? point.title : '';
			var marker = document.createElement('div');
			marker.className = 'map-address-project-marker';
			marker.setAttribute('role', 'button');
			marker.setAttribute('tabindex', '0');
			marker.setAttribute('aria-label', title !== '' ? title : 'Проект');

			if (title !== '')
			{
				marker.title = title;
			}
			if (point.stageColor)
			{
				marker.style.background = point.stageColor;
			}

			marker.addEventListener('click', function (event)
			{
				event.stopPropagation();
				self.toggleProjectPopup(this);
			});

			marker.addEventListener('keydown', function (event)
			{
				if (event.key === 'Enter' || event.key === ' ')
				{
					event.preventDefault();
					event.stopPropagation();
					self.toggleProjectPopup(this);
				}
			});

			layer.appendChild(marker);
			self.projectMarkers.push({
				el: marker,
				lat: parseFloat(point.lat),
				lon: parseFloat(point.lon),
				data: point
			});
		});

		/**
		 * Обновление положения точек проектов
		 */
		this.updateProjectMarkersPosition = function ()
		{
			self.positionProjectMarkers();
		};

		map.on('move zoom viewreset resize', this.updateProjectMarkersPosition);

		/**
		 * Закрытие подсказки точки проекта
		 */
		this.projectPopupCloseHandler = function ()
		{
			self.closeProjectPopup();
		};
		map.on('click', this.projectPopupCloseHandler);

		/**
		 * Пересчёт точек при изменении масштаба
		 *
		 * @param {Event} event событие карты
		 */
		this.projectMarkersZoomHandler = function (event)
		{
			self.animateProjectMarkersZoom(event);
		};
		map.on('zoomanim', this.projectMarkersZoomHandler);

		this.positionProjectMarkers();

		// Досчёт позиций точек пока карта получает реальные размеры
		var attempts = 0;
		/**
		 * Досчёт положения точек после анимации слайдера
		 */
		var tick = function ()
		{
			self.positionProjectMarkers();
			attempts++;
			self.projectMarkersTimer = attempts < 20 ? setTimeout(tick, 250) : null;
		};
		tick();
	};

	/**
	 * Расстановка точек проектов на карте
	 */
	MapEntry.prototype.positionProjectMarkers = function ()
	{
		var map = this.mapService && this.mapService.map;

		if (!map || !this.projectMarkers || this.projectMarkers.length === 0)
		{
			return;
		}

		var container = map.getContainer();
		if (!container)
		{
			return;
		}

		var width = container.clientWidth;
		var height = container.clientHeight;

		if ((!width || !height) && typeof map.getSize === 'function')
		{
			var size = map.getSize();
			width = size ? size.x : width;
			height = size ? size.y : height;
		}

		if (!width || !height)
		{
			return;
		}

		var radius = 8;

		for (var i = 0; i < this.projectMarkers.length; i++)
		{
			var item = this.projectMarkers[i];
			var point = map.latLngToContainerPoint([item.lat, item.lon]);
			var visible = point.x >= -20 && point.y >= -20 && point.x <= width + 20 && point.y <= height + 20;

			item.el.style.transition = '';
			item.el.style.display = visible ? 'block' : 'none';

			if (visible)
			{
				item.el.style.transform = 'translate3d('
					+ (point.x - radius) + 'px,'
					+ (point.y - radius) + 'px,0)';
			}
		}

		if (this.projectPopup && this.projectPopup.marker)
		{
			var activePoint = map.latLngToContainerPoint([
				this.projectPopup.marker.lat,
				this.projectPopup.marker.lon
			]);

			this.projectPopup.el.style.transition = '';
			this.projectPopup.el.style.transform = 'translate3d('
				+ activePoint.x + 'px,'
				+ (activePoint.y - 10) + 'px,0) translate(-50%, -100%)';
		}
	};

	/**
	 * Анимация точек проектов при изменении зума
	 *
	 * @param {Event} event событие карты
	 */
	MapEntry.prototype.animateProjectMarkersZoom = function (event)
	{
		var map = this.mapService && this.mapService.map;

		if (
			!map
			|| !this.projectMarkers
			|| this.projectMarkers.length === 0
			|| !event
			|| typeof event.zoom !== 'number'
			|| typeof map.project !== 'function'
			|| typeof map.getSize !== 'function'
		)
		{
			return;
		}

		var size = map.getSize();
		if (!size || !size.x || !size.y)
		{
			return;
		}

		var centerPoint = map.project(event.center, event.zoom);
		var halfWidth = size.x / 2;
		var halfHeight = size.y / 2;
		var radius = 8;

		for (var i = 0; i < this.projectMarkers.length; i++)
		{
			var item = this.projectMarkers[i];
			var point = map.project([item.lat, item.lon], event.zoom);
			var x = point.x - centerPoint.x + halfWidth;
			var y = point.y - centerPoint.y + halfHeight;
			var visible = x >= -20 && y >= -20 && x <= size.x + 20 && y <= size.y + 20;

			item.el.style.transition = 'transform 250ms ease-out';
			item.el.style.display = visible ? 'block' : 'none';

			if (visible)
			{
				item.el.style.transform = 'translate3d('
					+ (x - radius) + 'px,'
					+ (y - radius) + 'px,0)';
			}
		}

		if (this.projectPopup && this.projectPopup.marker)
		{
			var activePoint = map.project(
				[this.projectPopup.marker.lat, this.projectPopup.marker.lon],
				event.zoom
			);

			this.projectPopup.el.style.transition = 'transform 250ms ease-out';
			this.projectPopup.el.style.transform = 'translate3d('
				+ (activePoint.x - centerPoint.x + halfWidth) + 'px,'
				+ (activePoint.y - centerPoint.y + halfHeight - 10) + 'px,0) translate(-50%, -100%)';
		}
	};

	/**
	 * Открытие и закрытие подсказки точки проекта
	 *
	 * @param {Element} markerEl элемент точки
	 */
	MapEntry.prototype.toggleProjectPopup = function (markerEl)
	{
		if (!this.projectMarkersLayer)
		{
			return;
		}

		if (this.projectPopup && this.projectPopup.anchor === markerEl)
		{
			this.closeProjectPopup();

			return;
		}

		this.closeProjectPopup();

		var marker = null;
		for (var i = 0; i < this.projectMarkers.length; i++)
		{
			if (this.projectMarkers[i].el === markerEl)
			{
				marker = this.projectMarkers[i];
				break;
			}
		}

		if (!marker || !marker.data)
		{
			return;
		}

		this.openProjectPopup(markerEl, marker, marker.data);
	};

	/**
	 * Открытие карточки точки с догрузкой полных данных объекта
	 *
	 * @param {Element} markerEl элемент точки
	 * @param {Object} marker данные маркера
	 * @param {Object} point данные точки
	 */
	MapEntry.prototype.openProjectPopup = function (markerEl, marker, point)
	{
		var self = this;
		var popup = document.createElement('div');
		popup.className = 'map-address-project-popup';
		popup.innerHTML = this.buildProjectPopupHtml(point, true);

		this.bindProjectPopupEvents(popup);
		this.projectMarkersLayer.appendChild(popup);
		this.projectPopup = { el: popup, anchor: markerEl, marker: marker };
		this.positionProjectMarkers();

		var id = Number(point.id) || 0;
		if (id <= 0)
		{
			return;
		}

		var cache = this.pointDataCache[id] || null;
		if (cache)
		{
			this.renderProjectPopupData(popup, point, cache);

			return;
		}

		if (this.pointDataLoading[id])
		{
			return;
		}

		this.pointDataLoading[id] = true;

		BX.ajax.runComponentAction('fg:fileman.field.address.dadata', 'point', {
			mode: 'class',
			data: { id: id, entityTypeId: PROJECT_ENTITY_TYPE_ID }
		}).then(function (response)
		{
			self.pointDataLoading[id] = false;

			var data = response && response.data ? response.data : null;
			if (data && typeof data === 'object')
			{
				self.pointDataCache[id] = data;

				if (self.projectPopup && self.projectPopup.anchor === markerEl)
				{
					self.renderProjectPopupData(self.projectPopup.el, point, data);
				}
			}
			else if (self.projectPopup && self.projectPopup.anchor === markerEl)
			{
				self.renderProjectPopupData(self.projectPopup.el, point, null);
			}
		}).catch(function ()
		{
			self.pointDataLoading[id] = false;

			if (self.projectPopup && self.projectPopup.anchor === markerEl)
			{
				self.renderProjectPopupData(self.projectPopup.el, point, null);
			}
		});
	};

	/**
	 * Перерисовка содержимого карточки точки после загрузки данных
	 *
	 * @param {Element} popup элемент карточки
	 * @param {Object} point базовые данные точки
	 * @param {Object|null} detail полные данные точки
	 */
	MapEntry.prototype.renderProjectPopupData = function (popup, point, detail)
	{
		if (!popup || !document.contains(popup))
		{
			return;
		}

		var merged = point || {};

		if (detail && typeof detail === 'object')
		{
			merged = Object.assign({}, merged, detail);
		}

		popup.innerHTML = this.buildProjectPopupHtml(merged, false);
		this.bindProjectPopupEvents(popup);
		this.positionProjectMarkers();
	};

	/**
	 * Формирование HTML всплывающей карточки точки
	 *
	 * @param {Object} point данные точки
	 * @param {boolean} loading признак загрузки полных данных
	 * @returns {string}
	 */
	MapEntry.prototype.buildProjectPopupHtml = function (point, loading)
	{
		var html = '';

		if (point.title)
		{
			html += '<div class="map-address-project-popup-title">' + escapeHtml(point.title) + '</div>';
		}
		if (point.address)
		{
			html += '<div class="map-address-project-popup-address">' + escapeHtml(point.address) + '</div>';
		}

		var chips = '';
		if (point.type && point.type.name)
		{
			chips += '<span class="map-address-project-popup-chip">' + escapeHtml(point.type.name) + '</span>';
		}
		if (point.stage && point.stage.name)
		{
			chips += '<span class="map-address-project-popup-chip">'
				+ '<span class="map-address-project-popup-dot" style="background:'
				+ escapeHtml(point.stage.color || '#8b97a8') + '"></span>'
				+ escapeHtml(point.stage.name)
				+ '</span>';
		}
		if (chips !== '')
		{
			html += '<div class="map-address-project-popup-chips">' + chips + '</div>';
		}

		if (point.project && point.project.title)
		{
			html += '<a class="map-address-project-popup-project" href="/page/proekty/proekty_2/type/185/details/'
				+ encodeURIComponent(point.project.id) + '/">' + escapeHtml(point.project.title) + '</a>';
		}

		var assigned = point.assigned || (point.project && point.project.assigned) || null;
		if (assigned && assigned.name)
		{
			var avatar = assigned.avatar
				? '<img class="map-address-project-popup-avatar" src="' + escapeHtml(assigned.avatar) + '" alt="">'
				: '<span class="map-address-project-popup-avatar map-address-project-popup-avatar-empty"></span>';

			html += '<a class="map-address-project-popup-user" href="' + escapeHtml(assigned.url || '#') + '">'
				+ avatar
				+ '<span class="map-address-project-popup-name">' + escapeHtml(assigned.name) + '</span>'
				+ '</a>';
		}

		var hasRequests = (Number(point.requestsTotal) || 0) > 0
			|| (Array.isArray(point.requests) && point.requests.length > 0);
		if (hasRequests)
		{
			html += '<div class="map-address-project-popup-badge">'
				+ '<span class="map-address-project-popup-badge-dot"></span>'
				+ 'Есть проектные запросы'
				+ '</div>';
		}

		if (loading)
		{
			html += '<div class="map-address-project-popup-loading">Загрузка данных…</div>';
		}

		return html;
	};

	/**
	 * Привязка обработчиков к всплывающей карточке точки
	 *
	 * @param {Element} popup элемент карточки
	 */
	MapEntry.prototype.bindProjectPopupEvents = function (popup)
	{
		popup.addEventListener('click', function (event)
		{
			event.stopPropagation();
		});
		popup.addEventListener('mousedown', function (event)
		{
			event.stopPropagation();
		});

		var userLink = popup.querySelector('.map-address-project-popup-user');
		if (userLink)
		{
			userLink.addEventListener('click', function (event)
			{
				var url = userLink.getAttribute('href');
				if (url && url !== '#' && window.BX && BX.SidePanel && typeof BX.SidePanel.Instance.open === 'function')
				{
					event.preventDefault();
					BX.SidePanel.Instance.open(url);
				}
			});
		}
	};

	/**
	 * Закрытие подсказки точки проекта
	 */
	MapEntry.prototype.closeProjectPopup = function ()
	{
		if (this.projectPopup && this.projectPopup.el && this.projectPopup.el.parentNode)
		{
			this.projectPopup.el.parentNode.removeChild(this.projectPopup.el);
		}

		this.projectPopup = null;
	};

	/**
	 * Подключение подсказок при вводе адреса
	 */
	MapEntry.prototype.initSuggest = function ()
	{
		var self = this;

		if (!this.userInput || !this.suggestDropdown)
		{
			return;
		}

		this.userInput.addEventListener('input', function ()
		{
			var query = self.userInput.value.trim();
			if (query.length < 3)
			{
				self.hideSuggest();

				return;
			}

			clearTimeout(self.suggestTimer);
			self.suggestTimer = setTimeout(function ()
			{
				self.requestSuggest(query);
			}, 300);
		});

		this.userInput.addEventListener('keydown', function (event)
		{
			if (event.key === 'Escape')
			{
				self.hideSuggest();
			}
		});

		this.userInput.addEventListener('blur', function ()
		{
			setTimeout(function ()
			{
				self.hideSuggest();
			}, 150);
		});
	};

	/**
	 * Запрос подсказок по введённому тексту
	 *
	 * @param {string} query текст адреса
	 */
	MapEntry.prototype.requestSuggest = function (query)
	{
		var self = this;
		var requestId = ++this.suggestRequestId;

		BX.ajax.runComponentAction('fg:fileman.field.address.dadata', 'suggest', {
			mode: 'class',
			data: { query: query, count: 10 }
		}).then(function (response)
		{
			if (requestId !== self.suggestRequestId)
			{
				return;
			}

			var data = response && response.data ? response.data : null;
			var items = (data && data.suggestions) ? data.suggestions : [];
			self.renderSuggest(items);
		}).catch(function ()
		{
			if (requestId === self.suggestRequestId)
			{
				self.hideSuggest();
			}
		});
	};

	/**
	 * Отрисовка списка подсказок
	 *
	 * @param {Array} items найденные адреса
	 */
	MapEntry.prototype.renderSuggest = function (items)
	{
		var self = this;

		if (!this.suggestDropdown)
		{
			return;
		}

		this.suggestDropdown.innerHTML = '';

		if (!items || items.length === 0)
		{
			var empty = document.createElement('div');
			empty.className = 'map-address-suggest-empty';
			empty.textContent = 'Ничего не найдено';
			this.suggestDropdown.appendChild(empty);
			this.suggestDropdown.classList.add('visible');

			return;
		}

		for (var i = 0; i < items.length; i++)
		{
			(function (suggestion)
			{
				var item = document.createElement('div');
				item.className = 'map-address-suggest-item';
				item.textContent = suggestion.value || '';
				item.title = suggestion.unrestricted || suggestion.value || '';

				item.addEventListener('mousedown', function (event)
				{
					event.preventDefault();
					self.selectSuggestion(suggestion);
				});

				self.suggestDropdown.appendChild(item);
			})(items[i]);
		}

		this.suggestDropdown.classList.add('visible');
	};

	/**
	 * Выбор подсказки и переход к адресу
	 *
	 * @param {Object} suggestion выбранный адрес
	 */
	MapEntry.prototype.selectSuggestion = function (suggestion)
	{
		if (!suggestion)
		{
			return;
		}

		this.hideSuggest();

		var value = suggestion.value || '';
		if (this.userInput)
		{
			this.userInput.value = value;
		}

		var data = suggestion.data || null;
		if (!data)
		{
			return;
		}

		var lat = parseFloat(suggestion.lat) || 0;
		var lon = parseFloat(suggestion.lon) || 0;

		var address = buildAddressFromDadata(data, lat, lon);
		this.widget.address = address;
		this.applyAddress(address);
	};

	/**
	 * Скрытие списка подсказок
	 */
	MapEntry.prototype.hideSuggest = function ()
	{
		if (this.suggestDropdown)
		{
			this.suggestDropdown.classList.remove('visible');
		}
	};

	/**
	 * Удаление поля и освобождение ресурсов
	 */
	MapEntry.prototype.destroy = function ()
	{
		if (this.fieldErrorObserver)
		{
			this.fieldErrorObserver.disconnect();
			this.fieldErrorObserver = null;
		}
		if (this.fieldErrorObserverTimer)
		{
			clearTimeout(this.fieldErrorObserverTimer);
			this.fieldErrorObserverTimer = null;
		}

		if (this.dadataTimer)
		{
			clearTimeout(this.dadataTimer);
		}

		if (this.suggestTimer)
		{
			clearTimeout(this.suggestTimer);
			this.suggestTimer = null;
		}

		if (this.projectMarkersTimer)
		{
			clearTimeout(this.projectMarkersTimer);
			this.projectMarkersTimer = null;
		}

		if (this.mapService && this.mapService.map)
		{
			var map = this.mapService.map;

			if (this.updateProjectMarkersPosition && typeof map.off === 'function')
			{
				map.off('move zoom viewreset resize', this.updateProjectMarkersPosition);
			}

			if (this.projectPopupCloseHandler && typeof map.off === 'function')
			{
				map.off('click', this.projectPopupCloseHandler);
			}

			if (this.projectMarkersZoomHandler && typeof map.off === 'function')
			{
				map.off('zoomanim', this.projectMarkersZoomHandler);
			}
		}

		this.closeProjectPopup();

		if (this.projectMarkersLayer && this.projectMarkersLayer.parentNode)
		{
			this.projectMarkersLayer.parentNode.removeChild(this.projectMarkersLayer);
			this.projectMarkersLayer = null;
		}

		if (this.widget)
		{
			this.widget.destroy();
		}
		if (this.mapService)
		{
			this.mapService.destroy();
		}
		if (this.layoutNode && this.layoutNode.parentNode)
		{
			this.layoutNode.parentNode.removeChild(this.layoutNode);
		}
	};

	/**
	 * Создание множественного поля адресов с картой
	 *
	 * @param {Object} params параметры поля
	 */
	function MapAddressField(params)
	{
		this.wrapper = document.getElementById(params.wrapperId);
		this.fieldName = params.fieldName;
		this.fieldFormName = params.fieldFormName;
		this.isMultiple = !!params.isMultiple;
		this.addresses = [];
		this.entries = [];

		var data = params.addressData || [];
		for (var i = 0; i < data.length; i++)
		{
			if (data[i] && typeof data[i] === 'object')
			{
				this.addresses.push(new Address(data[i]));
			}
		}
	}

	/**
	 * Отрисовка разметки множественного поля
	 */
	MapAddressField.prototype.layout = function ()
	{
		if (!this.wrapper)
		{
			return;
		}

		var inputsWrapper = document.createElement('div');
		inputsWrapper.className = 'map-address-inputs-wrapper';
		this.wrapper.appendChild(inputsWrapper);
		this.inputsWrapper = inputsWrapper;

		if (this.addresses.length > 0)
		{
			for (var i = 0; i < this.addresses.length; i++)
			{
				this.createEntry(this.addresses[i]);
			}
		}
		else
		{
			this.createEntry(null);
		}

		if (this.isMultiple)
		{
			var addButton = document.createElement('input');
			addButton.type = 'button';
			addButton.className = 'ui-btn ui-btn-link map-address-add-button';
			addButton.value = 'Добавить адрес';
			var self = this;
			addButton.addEventListener('click', function ()
			{
				self.createEntry(null);
			});
			this.wrapper.appendChild(addButton);
		}
	};

	/**
	 * Создание отдельного адреса в поле
	 *
	 * @param {Object} address объект адреса
	 * @returns {Object}
	 */
	MapAddressField.prototype.createEntry = function (address)
	{
		var entry = new MapEntry({
			fieldName: this.fieldName,
			fieldFormName: this.fieldFormName,
			address: address
		});

		this.inputsWrapper.appendChild(entry.layout());
		entry.initValidationObserver();
		this.entries.push(entry);

		return entry;
	};

	// Живые экземпляры полей по идентификатору контейнера
	MapAddressField.instances = {};

	MapAddressField.init = function (params)
	{
		var field = new MapAddressField(params);
		field.layout();
		MapAddressField.instances[params.wrapperId] = field;

		return field;
	};

	/**
	 * Отрисовка статичной карты с точкой в режиме просмотра
	 *
	 * @param {Object} params параметры поля
	 */
	MapAddressField.initView = function (params)
	{
		var wrapper = document.getElementById(params.wrapperId);
		if (!wrapper)
		{
			return;
		}

		// Замена превью живой картой и вывод заглушки без точки
		var thumbs = wrapper.querySelectorAll('.fg-map-thumb:not(.fg-map-thumb--empty)');
		for (var ti = 0; ti < thumbs.length; ti++)
		{
			if (thumbs[ti].parentNode)
			{
				thumbs[ti].parentNode.removeChild(thumbs[ti]);
			}
		}

		var mapDiv = wrapper.querySelector('.map-address-view-map');
		if (!mapDiv)
		{
			return;
		}

		var data = params.addressData || [];
		var address = null;
		for (var i = 0; i < data.length; i++)
		{
			if (data[i] && typeof data[i] === 'object')
			{
				address = new Address(data[i]);
				break;
			}
		}

		if (!address || !hasCoordinates(address))
		{
			mapDiv.style.display = 'none';
			return;
		}

		var mapService = createMapService();
		if (!mapService)
		{
			mapDiv.style.display = 'none';
			return;
		}

		mapService.render({
			mapContainer: mapDiv,
			location: new Location({ latitude: address.latitude, longitude: address.longitude }),
			mode: ControlMode.view
		});

		setTimeout(function ()
		{
			if (mapService.map && typeof mapService.map.invalidateSize === 'function')
			{
				mapService.map.invalidateSize();
			}
		}, 300);

		if (typeof ResizeObserver !== 'undefined')
		{
			var ro = new ResizeObserver(function ()
			{
				if (mapService.map && typeof mapService.map.invalidateSize === 'function')
				{
					mapService.map.invalidateSize();
				}
			});
			ro.observe(mapDiv);
		}
	};

	BX.Fg.AddressTypeMapAddressDaData = MapAddressField;
})();
