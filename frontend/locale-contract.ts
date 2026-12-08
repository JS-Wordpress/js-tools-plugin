// Catalogs use flat dotted keys and nonempty string values, never nested objects.
export function canonicalLocale(locale: string): string {
	const canonical = Intl.getCanonicalLocales(locale.replaceAll('_', '-'))[0];
	if (!canonical) throw new Error(`Invalid language directory: ${locale}`);
	return canonical;
}

export function flatMessages(value: unknown): Record<string, string> {
	if (!value || typeof value !== 'object' || Array.isArray(value)) {
		throw new Error('Catalog must be a flat JSON object with dotted keys and nonempty string values');
	}
	for (const [key, message] of Object.entries(value)) {
		if (!key || typeof message !== 'string' || !message.trim()) {
			throw new Error(`${key || 'catalog'}: expected a nonempty string; use a flat JSON object with dotted keys, not nested objects`);
		}
	}
	return value as Record<string, string>;
}

export function discoverCatalogs(entries: Iterable<readonly [string, unknown]>): Record<string, Record<string, string>> {
	const catalogs: Record<string, Record<string, string>> = Object.create(null);
	for (const [folder, value] of entries) {
		let locale: string;
		try { locale = canonicalLocale(folder); }
		catch { throw new Error(`Invalid language directory: ${folder}; use an Intl locale such as de-CH (de_CH is also accepted)`); }
		if (Object.hasOwn(catalogs, locale)) throw new Error(`Duplicate canonical language directory: ${folder} (${locale})`);
		catalogs[locale] = flatMessages(value);
	}
	return catalogs;
}

export function selectLocale(locale: string, catalogs: Record<string, unknown>): { requested: string; language: string } {
	let requested: string;
	try { requested = canonicalLocale(locale); }
	catch { requested = 'en'; }
	const base = requested.split('-')[0];
	const language = Object.hasOwn(catalogs, requested) ? requested : Object.hasOwn(catalogs, base) ? base : 'en';
	return { requested, language };
}
