import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtemp, mkdir, writeFile, rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {pathToFileURL} from 'node:url';
import {canonicalLocale, flatMessages, discoverCatalogs, selectLocale} from '../../frontend/locale-contract.ts';
import {codePointLength, profileWithinLimits} from '../../frontend/profile-fields.ts';
import {checkLocales} from '../../tools/check-locales.mjs';

const english = {'app.name': 'English', 'profile.count': '{count} characters'};
const german = {'app.name': 'Deutsch', 'profile.count': '{count} Zeichen'};

test('runtime and checker use flat dotted strings, rejecting nested catalogs', async () => {
	assert.deepEqual(flatMessages(german), german);
	assert.throws(() => flatMessages({app: {name: 'Deutsch'}}), /flat JSON object with dotted keys/);
	const root = await mkdtemp(`${tmpdir()}/js-tools-locales-`);
	try {
		for (const [locale, catalog] of [['en', english], ['de', {app: {name: 'Deutsch'}}]]) {
			await mkdir(`${root}/${locale}`);
			await writeFile(`${root}/${locale}/translation.json`, JSON.stringify(catalog));
		}
		await assert.rejects(checkLocales(pathToFileURL(`${root}/`)), /flat JSON object with dotted keys/);
		await writeFile(`${root}/de/translation.json`, JSON.stringify(german));
		assert.equal((await checkLocales(pathToFileURL(`${root}/`))).de['app.name'], 'Deutsch');
	} finally { await rm(root, {recursive: true, force: true}); }
});

test('discovery canonicalizes Intl language names and rejects invalid or aliased duplicates', () => {
	assert.equal(canonicalLocale('de_CH'), 'de-CH');
	assert.throws(() => canonicalLocale('en-12'), RangeError);
	assert.throws(() => discoverCatalogs([['en', english], ['en-12', german]]), /Invalid language directory/);
	assert.throws(() => discoverCatalogs([['iw', english], ['he', german]]), /Duplicate canonical/);
	assert.throws(() => discoverCatalogs([['de_CH', german], ['de-ch', german]]), /Duplicate canonical/);
	const catalogs = discoverCatalogs([['en', english], ['de_CH', german]]);
	assert.equal(catalogs.en['app.name'], 'English');
	assert.equal(catalogs['de-CH']['app.name'], 'Deutsch');
});

test('only user preference selection falls back, using exact, base, then English', () => {
	const catalogs = discoverCatalogs([['en', english], ['de', german], ['de_CH', {'app.name': 'Schweiz'}]]);
	assert.equal(selectLocale('de_CH', catalogs).language, 'de-CH');
	assert.equal(selectLocale('de_AT', catalogs).language, 'de');
	assert.equal(selectLocale('fr-CH', catalogs).language, 'en');
	assert.deepEqual(selectLocale('en-12', catalogs), {requested: 'en', language: 'en'});
});

test('profile limits count Unicode code points, allowing astral characters without HTML UTF-16 clipping', () => {
	assert.equal(codePointLength('😀é中'), 3);
	const draft = {displayName: '😀'.repeat(100), roleTitle: '中'.repeat(100), bio: '𐐀'.repeat(500)};
	assert.equal(profileWithinLimits(draft), true);
	for (const field of ['displayName', 'roleTitle', 'bio']) {
		assert.equal(profileWithinLimits({...draft, [field]: draft[field] + '😀'}), false, field);
	}
	// A combining mark is its own code point, matching the server rather than grapheme clusters.
	assert.equal(codePointLength('e\u0301'), 2);
});
