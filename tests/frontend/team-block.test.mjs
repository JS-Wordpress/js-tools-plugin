import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';

// Adapter-only test; actual Gutenberg rendering is covered by isolated WordPress QA.
test('Team block forwards native alignment and spacing to server-side preview', async () => {
	const source = await readFile(new URL('../../assets/team-block.js', import.meta.url), 'utf8');
	const attributes = {align: 'wide', style: {spacing: {padding: {top: '12px'}}}};
	for (const serverSideRender of [() => null, {default: () => null}]) {
		let settings;
		const wp = {
			blocks: {registerBlockType: (name, options) => { assert.equal(name, 'js-tools/team'); settings = options; }},
			element: {createElement: (component, props) => ({component, props})},
			i18n: {__: message => message},
			serverSideRender,
		};
		runInNewContext(source, {window: {wp}});
		const preview = settings.edit({attributes});
		assert.equal(preview.props.attributes, attributes);
		assert.equal(preview.component, serverSideRender.default ?? serverSideRender);
		assert.equal(settings.supports.spacing.padding, true);
		assert.equal(settings.save(), null);
	}
});
