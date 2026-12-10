(function (blocks, element, i18n, components, blockEditor, serverSideRender, apiFetch) {
	'use strict';
	blocks.registerBlockType('js-tools/contact-form', {
		apiVersion: 3,
		title: i18n.__('JS Tools form', 'js-tools'),
		category: 'widgets',
		icon: 'email-alt',
		description: i18n.__('Display a versioned form with configured notification outputs.', 'js-tools'),
		attributes: {formId: {type: 'integer', default: 0}},
		supports: {html: false, align: ['wide', 'full'], spacing: {margin: true, padding: true}},
		edit: function (props) {
			const state = element.useState([]);
			element.useEffect(function () {
				let active = true;
				apiFetch({path: '/js-tools/v1/forms?perPage=100'}).then(function (data) {
					if (active) state[1](data.forms);
				}).catch(function () {});
				return function () { active = false; };
			}, []);
			return element.createElement('div', blockEditor.useBlockProps(),
				element.createElement(blockEditor.InspectorControls, null,
					element.createElement(components.PanelBody, {title: i18n.__('Form', 'js-tools')},
						element.createElement(components.SelectControl, {label: i18n.__('Select a form', 'js-tools'), value: props.attributes.formId, options: [{value: 0, label: i18n.__('Select a form', 'js-tools')}].concat(state[0].map(function (form) { return {value: form.id, label: form.title}; })), onChange: function (value) { props.setAttributes({formId: Number(value)}); }}),
						element.createElement(components.TextControl, {type: 'number', min: 1, label: i18n.__('Form ID', 'js-tools'), help: i18n.__('Use the ID shown in JS Tools to select a form outside this list.', 'js-tools'), value: props.attributes.formId || '', onChange: function (value) { const id = Number(value); props.setAttributes({formId: Number.isSafeInteger(id) && id > 0 ? id : 0}); }}))),
				element.createElement(components.Notice, {status: 'info', isDismissible: false}, i18n.__('Edit fields and notification outputs in JS Tools → Forms. This is a preview; submissions can only be sent on the public website.', 'js-tools')),
				element.createElement(serverSideRender.default || serverSideRender, {block: 'js-tools/contact-form', attributes: props.attributes}));
		},
		save: function () { return null; }
	});
})(window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender, window.wp.apiFetch);
