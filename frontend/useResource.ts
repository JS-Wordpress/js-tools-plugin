import { useCallback, useEffect, useRef, useState } from 'react';
import { Api, errorMessage } from './api';
import { useI18n } from './i18n';

/** One cancellable server read; reloading never retries a write. */
export function useResource<T>(api: Api, path: string, page?: number, query?: Record<string, string>) {
	const { t } = useI18n();
	const controller = useRef<AbortController | null>(null);
	const [data, setData] = useState<T | null>(null);
	const [error, setError] = useState('');
	const [loading, setLoading] = useState(true);
	const reload = useCallback(async (): Promise<T> => {
		controller.current?.abort();
		const request = new AbortController();
		controller.current = request;
		setLoading(true);
		setError('');
		try {
			const result = await api.request<T>(path, {
				signal: request.signal,
				query: { ...query, ...(page === undefined ? {} : { page: String(page) }) },
			});
			if (!request.signal.aborted) setData(result);
			return result;
		} catch (failure) {
			if (!request.signal.aborted) setError(errorMessage(failure, t));
			throw failure;
		} finally {
			if (!request.signal.aborted) setLoading(false);
		}
	}, [api, path, page, query, t]);
	useEffect(() => {
		void reload().catch(() => {});
		return () => controller.current?.abort();
	}, [reload]);
	return { data, loading, error, reload };
}

/** Guards local mutation feedback and cancels its verification GET on unmount. */
export function useLifetime() {
	const lifetime = useRef<AbortController | null>(null);
	useEffect(() => {
		lifetime.current = new AbortController();
		return () => lifetime.current?.abort();
	}, []);
	return lifetime;
}
