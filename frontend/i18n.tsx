import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';
import english from '../locales/en/translation.json';
import { canonicalLocale, discoverCatalogs, selectLocale } from './locale-contract';

export type MessageKey = keyof typeof english;
export type Translate = (key: MessageKey, values?: Record<string, string | number>) => string;

export function normalizeLocale(locale: string): string {
	try {
		return canonicalLocale(locale);
	} catch {
		return 'en';
	}
}

// New locale folders are discovered at build time; no per-language code branches.
const files = import.meta.glob<Record<string, unknown>>('../locales/*/translation.json', { eager: true, import: 'default' });
const catalogs = discoverCatalogs(Object.entries(files).map(([path, catalog]) => [path.split('/').at(-2)!, catalog]));

export function createI18n(locale: string) {
	const { requested, language } = selectLocale(locale, catalogs);
	const base = requested.split('-')[0];
	const messages = catalogs[language] ?? english;
	const formatter = new Intl.NumberFormat(language === 'en' && base !== 'en' ? 'en' : requested);
	const t: Translate = (key, values = {}) => {
		const message = typeof messages[key] === 'string' ? messages[key] : english[key];
		return (message as string).replace(/\{(\w+)\}/g, (_, name: string) => String(values[name] ?? `{${name}}`));
	};
	return { language, t, number: (value: number) => formatter.format(value) };
}

export type I18n = ReturnType<typeof createI18n>;
const Context = createContext<I18n | null>(null);
export function I18nProvider({ value, children }: { value: I18n; children: ReactNode }) {
	return <Context.Provider value={value}>{children}</Context.Provider>;
}
export function useI18n() {
	const value = useContext(Context);
	if (!value) throw new Error('Missing I18nProvider');
	return value;
}
