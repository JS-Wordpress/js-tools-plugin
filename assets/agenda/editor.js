(function (wp) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var ServerSideRender = wp.serverSideRender.default || wp.serverSideRender;
	wp.blocks.registerBlockType('js-tools/agenda', {
		apiVersion: 3,
		title: __('Agenda', 'js-tools'),
		category: 'widgets',
		icon: 'calendar-alt',
		attributes: {calendarId: {type: 'integer', default: 0}, semesterId: {type: 'integer', default: 0}, limit: {type: 'integer', default: 20}, cardColor: {type: 'string', default: ''}, cardTextColor: {type: 'string', default: ''}, cardMutedColor: {type: 'string', default: ''}, badgeColor: {type: 'string', default: ''}},
		supports: {html: false, align: ['wide', 'full'], color: {text: true, background: true, link: true}, spacing: {margin: true, padding: true, blockGap: true}, typography: {fontSize: true, lineHeight: true}},
		edit: function (props) {
			var state = wp.element.useState({calendars: [], loading: true, error: false});
			var data = state[0];
			var setData = state[1];
			wp.element.useEffect(function () {
				var active = true;
				wp.apiFetch({path: '/js-tools/v1/public/planning/calendars'}).then(function (result) {
					if (active) { setData({calendars: result.calendars.filter(function (calendar) { return calendar.visibility === 'public' && Number.isSafeInteger(calendar.id) && calendar.id > 0; }), loading: false, error: false}); }
				}).catch(function () {
					if (active) { setData({calendars: [], loading: false, error: true}); }
				});
				return function () { active = false; };
			}, []);
			var options = [{label: __('All public calendars', 'js-tools'), value: 0}].concat(data.calendars.map(function (calendar) { return {label: calendar.title, value: calendar.id}; }));
			if (props.attributes.calendarId > 0 && !data.calendars.some(function (calendar) { return calendar.id === props.attributes.calendarId; })) {
				options.push({label: __('Selected calendar is unavailable', 'js-tools'), value: props.attributes.calendarId});
			}
			return el('div', wp.blockEditor.useBlockProps(),
				el(wp.blockEditor.InspectorControls, null,
					el(wp.components.PanelBody, {title: __('Agenda settings', 'js-tools')},
						data.error ? el(wp.components.Notice, {status: 'error', isDismissible: false}, __('Public calendars could not be loaded.', 'js-tools')) : null,
						el(wp.components.SelectControl, {label: __('Calendar', 'js-tools'), value: props.attributes.calendarId, options: options, disabled: data.loading || data.error, onChange: function (value) {
							var id = Number(value);
							if (Number.isSafeInteger(id) && id >= 0 && (id === 0 || data.calendars.some(function (calendar) { return calendar.id === id; }))) { props.setAttributes({calendarId: id}); }
						}}),
						el(wp.components.TextControl, {label: __('Semester ID (0 for all)', 'js-tools'), type: 'number', min: 0, step: 1, value: props.attributes.semesterId, onChange: function (value) {
							if (!/^\d+$/.test(value)) { return; }
							var id = Number(value);
							if (Number.isSafeInteger(id) && id >= 0) { props.setAttributes({semesterId: id}); }
						}}),
						el(wp.components.RangeControl, {label: __('Maximum events', 'js-tools'), min: 1, max: 100, value: props.attributes.limit, onChange: function (value) {
							if (Number.isInteger(value) && value >= 1 && value <= 100) { props.setAttributes({limit: value}); }
						}}),
						el('p', null, __('Only public calendars and published or cancelled events appear here.', 'js-tools'))
					),
					el(wp.blockEditor.PanelColorSettings, {title: __('Card colors', 'js-tools'), initialOpen: false, disableCustomGradients: true, colorSettings: [
						['cardColor', __('Card background', 'js-tools')],
						['cardTextColor', __('Text', 'js-tools')],
						['cardMutedColor', __('Secondary text', 'js-tools')],
						['badgeColor', __('Date badge background', 'js-tools')]
					].map(function (setting) {
						return {label: setting[1], value: props.attributes[setting[0]] || undefined, onChange: function (value) {
							var update = {};
							// Only plain hex colours are stored; clearing restores the theme-derived colour.
							update[setting[0]] = typeof value === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(value) ? value : '';
							props.setAttributes(update);
						}};
					})})
				),
				el(ServerSideRender, {block: 'js-tools/agenda', attributes: props.attributes})
			);
		},
		save: function () { return null; }
	});
})(window.wp);
