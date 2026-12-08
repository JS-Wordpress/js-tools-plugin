(function (blocks, element, i18n, serverSideRender) {
	'use strict';
	blocks.registerBlockType('js-tools/team', {
		apiVersion: 3,
		title: i18n.__('Team', 'js-tools'),
		category: 'widgets',
		icon: 'groups',
		description: i18n.__('Approved public team profiles. Manage profiles and approvals in JS Tools.', 'js-tools'),
		supports: {html: false},
		edit: function () {
			return element.createElement(serverSideRender.default || serverSideRender, {block: 'js-tools/team'});
		},
		save: function () { return null; }
	});
})(window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.serverSideRender);
