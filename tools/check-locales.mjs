import {readdir, readFile} from 'node:fs/promises';
import {pathToFileURL} from 'node:url';
import {discoverCatalogs} from '../frontend/locale-contract.ts';

function placeholders(message) {
	return [...new Set([...message.matchAll(/\{(\w+)\}/g)].map(match => match[1]))].sort().join(',');
}

export async function checkLocales(root = new URL('../locales/', import.meta.url)) {
	const directories = (await readdir(root, {withFileTypes: true})).filter(entry => entry.isDirectory());
	const entries = await Promise.all(directories.map(async directory => [directory.name,
		JSON.parse(await readFile(new URL(`${directory.name}/translation.json`, root), 'utf8'))
	]));
	const catalogs = discoverCatalogs(entries);
	const english = catalogs.en;
	if (!english || !Object.keys(english).length || !catalogs.de) throw new Error('English and German catalogs are required');
	for (const [locale, catalog] of Object.entries(catalogs)) {
		for (const [key, original] of Object.entries(english)) {
			const translation = catalog[key];
			if (translation === undefined) throw new Error(`${locale}: missing message ${key}`);
			if (placeholders(original) !== placeholders(translation)) throw new Error(`${locale}: mismatched placeholders in ${key}`);
		}
		for (const key of Object.keys(catalog)) {
			if (!Object.hasOwn(english, key)) throw new Error(`${locale}: unknown message ${key}`);
		}
	}
	return catalogs;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
	try {
		const catalogs = await checkLocales();
		for (const [locale, catalog] of Object.entries(catalogs)) console.log(`${locale}: ${Object.keys(catalog).length} translations validated`);
	} catch (error) {
		console.error(`Locale validation failed: ${error instanceof Error ? error.message : String(error)}`);
		process.exitCode = 1;
	}
}
