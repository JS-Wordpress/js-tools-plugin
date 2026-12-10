(function (wp) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var ServerSideRender = wp.serverSideRender.default || wp.serverSideRender;
	wp.blocks.registerBlockType('js-tools/galleries', {
		apiVersion: 3,
		title: __('Photo galleries', 'js-tools'),
		category: 'widgets',
		icon: 'format-gallery',
		attributes: {},
		supports: {html: false, align: ['wide', 'full'], color: {text: true, background: true, link: true}, spacing: {margin: true, padding: true, blockGap: true}, typography: {fontSize: true, lineHeight: true}},
		edit: function (props) {
			return el('div', wp.blockEditor.useBlockProps(),
				el(wp.blockEditor.InspectorControls, null,
					el(wp.components.PanelBody, {title: __('Gallery settings', 'js-tools')},
						el('p', null, __('Lists published galleries. Visitors unlock a gallery with its password on the published page; the editor preview never shows photos.', 'js-tools'))
					)
				),
				el(ServerSideRender, {block: 'js-tools/galleries', attributes: props.attributes})
			);
		},
		save: function () { return null; }
	});
})(window.wp);
