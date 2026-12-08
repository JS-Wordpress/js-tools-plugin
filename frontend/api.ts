import type { Translate } from './i18n';
import type { Bootstrap } from './types';

export class ApiError extends Error {
	constructor(public status: number, message: string) {
		super(message);
		this.name = 'ApiError';
	}
}

export function errorMessage(error: unknown, t: Translate): string {
	if (error instanceof ApiError) {
		if (error.status === 401 || error.status === 403) {
			return t('error.auth');
		}
		if (error.status === 409) {
			return t('error.conflict');
		}
		return error.message || t('error.request');
	}
	return t('error.connection');
}

/** Preserve WordPress plain-permalink rest_route URLs and existing query parameters. */
export function apiUrl(apiRoot: string, path: string, query: Record<string, string> = {}): URL {
	const url = new URL(apiRoot, window.location.origin);
	url.searchParams.set('_locale', 'user');
	const suffix = path.replace(/^\/+/, '');
	if (url.searchParams.has('rest_route')) {
		url.searchParams.set('rest_route', `${url.searchParams.get('rest_route')!.replace(/\/?$/, '/')}${suffix}`);
	} else {
		url.pathname = `${url.pathname.replace(/\/?$/, '/')}${suffix}`;
	}
	for (const [key, value] of Object.entries(query)) {
		url.searchParams.set(key, value);
	}
	return url;
}

export class Api {
	constructor(private bootstrap: Bootstrap) {}

	async request<T>(path: string, options: {
		method?: 'GET' | 'PUT' | 'POST' | 'PATCH' | 'DELETE';
		body?: unknown;
		signal?: AbortSignal;
		query?: Record<string, string>;
	} = {}): Promise<T> {
		const response = await fetch(apiUrl(this.bootstrap.apiRoot, path, options.query), {
			method: options.method ?? 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			signal: options.signal,
			headers: {
				Accept: 'application/json',
				'X-WP-Nonce': this.bootstrap.nonce,
				...(options.body === undefined || options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
			},
			body: options.body === undefined ? undefined : options.body instanceof FormData ? options.body : JSON.stringify(options.body),
		});
		if (response.status === 204 && options.method && options.method !== 'GET') return undefined as T;
		const payload: unknown = await response.json().catch(() => null);
		if (!response.ok) {
			const message = payload && typeof payload === 'object' && 'message' in payload && typeof payload.message === 'string'
				? payload.message : '';
			throw new ApiError(response.status, message);
		}
		if (payload === null) {
			throw new ApiError(response.status, '');
		}
		return payload as T;
	}
}

export function readBootstrap(value: unknown = JSON.parse(document.getElementById('js-tools-bootstrap')?.textContent ?? 'null')): Bootstrap {
	if (!value || typeof value !== 'object') {
		throw new Error('Invalid bootstrap');
	}
	const config = value as Partial<Bootstrap>;
	if (typeof config.apiRoot !== 'string' || typeof config.nonce !== 'string' || !config.nonce
		|| typeof config.basePath !== 'string' || !/^\/(?!\/)[^?#]*\/$/.test(config.basePath) && config.basePath !== '/'
		|| !['workspace', 'admin'].includes(config.surface ?? '')) {
		throw new Error('Invalid bootstrap');
	}
	if (new URL(config.apiRoot, window.location.origin).origin !== window.location.origin) {
		throw new Error('Cross-origin API root');
	}
	return { ...config, locale: typeof config.locale === 'string' ? config.locale : 'en' } as Bootstrap;
}

export function safeHref(value: string): string | undefined {
	try {
		const url = new URL(value, window.location.origin);
		return ['http:', 'https:'].includes(url.protocol) ? url.href : undefined;
	} catch {
		return undefined;
	}
}

export function usersAdminUrl(adminUrl: string): string | undefined {
	const href = safeHref(adminUrl);
	if (!href) return undefined;
	const url = new URL(href);
	if (!/\.php$/.test(url.pathname)) url.pathname = url.pathname.replace(/\/?$/, '/');
	url.search = '';
	url.hash = '';
	return new URL('users.php', url).href;
}
