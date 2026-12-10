import { useEffect, useRef, useState } from 'react';
import { BellOff, BellRing, RefreshCw, Smartphone } from 'lucide-react';
import { Api, ApiError, errorMessage } from '../api';
import { Loading, Notice, PageHeading } from '../components';
import type { PushMetadata, PushSubscriptionMetadata } from '../form-types';
import { useI18n } from '../i18n';
import type { Translate } from '../i18n';
import { useLifetime } from '../useResource';
import '../forms.css';

function pushError(failure: unknown, t: Translate): string {
	if (!(failure instanceof ApiError)) return t('push.browserError');
	return failure.status === 409 ? t('push.ownershipConflict') : errorMessage(failure, t);
}

async function endpointHash(subscription: PushSubscription): Promise<string> {
	const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(subscription.endpoint));
	return Array.from(new Uint8Array(hash), byte => byte.toString(16).padStart(2, '0')).join('');
}

function vapidBytes(key: string): Uint8Array<ArrayBuffer> {
	const raw = atob(key.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - key.length % 4) % 4));
	return Uint8Array.from(raw, character => character.charCodeAt(0));
}

/** Use only the workspace registration, never a broader site's push subscription. */
async function workspaceRegistration(basePath: string, create: boolean): Promise<ServiceWorkerRegistration | null> {
	const scope = new URL(basePath, window.location.origin);
	if (scope.origin !== window.location.origin || !scope.pathname.endsWith('/') || scope.search || scope.hash) throw new Error('Invalid workspace scope');
	let registration = await navigator.serviceWorker.getRegistration(scope.href);
	if (registration?.scope !== scope.href) registration = undefined;
	if (!registration && create) registration = await navigator.serviceWorker.register(new URL('sw.js', scope).href, { scope: scope.pathname });
	if (!registration) return null;
	if (create) {
		for (let attempt = 0; !registration.active && attempt < 100; attempt++) await new Promise(resolve => setTimeout(resolve, 100));
		if (!registration.active) throw new Error('Service worker activation timed out');
	}
	return registration;
}

export function PushSettings({ api, basePath }: { api: Api; basePath: string }) {
	const { t } = useI18n();
	const supported = window.isSecureContext && 'Notification' in window && 'PushManager' in window && 'serviceWorker' in navigator && !!window.crypto?.subtle;
	const [loading, setLoading] = useState(supported);
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [loaded, setLoaded] = useState(false);
	const [metadata, setMetadata] = useState<PushMetadata | null>(null);
	const [local, setLocal] = useState<PushSubscription | null>(null);
	const [owner, setOwner] = useState<PushSubscriptionMetadata | null>(null);
	const [permission, setPermission] = useState<NotificationPermission>(supported ? Notification.permission : 'default');
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const busy = useRef(false);
	const lifetime = useLifetime();

	async function readState(signal = lifetime.current?.signal) {
		const current = await api.request<PushMetadata>('notifications/push', { signal });
		const registration = await workspaceRegistration(basePath, false);
		const subscription = registration ? await registration.pushManager.getSubscription() : null;
		const hash = subscription ? await endpointHash(subscription) : null;
		const matched = current.subscriptions.find(item => item.endpointHash === hash) ?? null;
		if (!signal?.aborted) {
			setMetadata(current); setLocal(subscription); setOwner(matched); setPermission(Notification.permission); setLoaded(true);
		}
		return { current, subscription, matched };
	}
	async function refresh() {
		if (!supported || busy.current) return;
		busy.current = true; setLoading(true); setError(''); setFeedback('');
		try {
			await readState();
			if (!lifetime.current?.signal.aborted) setUncertain(false);
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) { setError(pushError(failure, t)); setUncertain(true); }
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setLoading(false);
		}
	}
	useEffect(() => {
		if (!supported) return;
		const controller = new AbortController();
		setLoading(true);
		void readState(controller.signal).then(() => {
			if (!controller.signal.aborted) { setUncertain(false); setError(''); }
		}).catch(failure => {
			if (!controller.signal.aborted) { setError(pushError(failure, t)); setUncertain(true); }
		}).finally(() => { if (!controller.signal.aborted) setLoading(false); });
		return () => controller.abort();
		// Reads never prompt or generate keys; each setup owns its cancellation.
	}, [api, basePath, supported, t]);

	async function enable() {
		if (!supported || busy.current || uncertain || !loaded) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		let registrationSent = false;
		let registrationAcknowledged = false;
		try {
			// Keep permission inside the explicit click's activation, before other awaits.
			const granted = Notification.permission === 'default' ? await Notification.requestPermission() : Notification.permission;
			if (!lifetime.current?.signal.aborted) setPermission(granted);
			if (granted !== 'granted') { setError(t('push.permissionDenied')); return; }
			if (lifetime.current?.signal.aborted) return;
			const { publicKey } = await api.request<{ publicKey: string }>('notifications/push/key', { method: 'POST', body: {}, signal: lifetime.current?.signal });
			const registration = await workspaceRegistration(basePath, true);
			if (lifetime.current?.signal.aborted) return;
			let subscription = await registration!.pushManager.getSubscription();
			if (!subscription) {
				subscription = await registration!.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: vapidBytes(publicKey) });
			}
			const serialized = subscription.toJSON();
			if (!serialized.keys?.p256dh || !serialized.keys?.auth) throw new Error('Invalid browser subscription');
			if (lifetime.current?.signal.aborted) return;
			registrationSent = true;
			await api.request<PushSubscriptionMetadata>('notifications/push', { method: 'POST', body: { endpoint: subscription.endpoint, keys: { p256dh: serialized.keys.p256dh, auth: serialized.keys.auth } }, signal: lifetime.current?.signal });
			registrationAcknowledged = true;
			const state = await readState();
			if (!state.matched) throw new Error('Subscription could not be confirmed');
			if (!lifetime.current?.signal.aborted) { setUncertain(false); setFeedback(t('push.enabledFeedback')); }
		} catch (failure) {
			if (lifetime.current?.signal.aborted) return;
			setError(pushError(failure, t));
			try {
				const state = await readState();
				// An owner-private absence cannot distinguish an orphan from another account's endpoint.
				// Preserve even newly created subscriptions; failed registration never authorizes teardown.
				if (state.matched && registrationAcknowledged) { setError(''); setFeedback(t('push.enabledFeedback')); setUncertain(false); }
				else {
					// Metadata proves ownership/presence, not that attempted subscription keys were saved.
					setUncertain(registrationSent);
					if (registrationSent) setError(`${pushError(failure, t)} ${t('push.registrationUncertain')}`);
				}
			} catch { setUncertain(true); setError(t('push.uncertain')); }
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setWorking(false);
		}
	}
	async function disable() {
		if (!supported || busy.current || uncertain || !local || !owner || !window.confirm(t('push.confirmDisable'))) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		try {
			// Reconcile immediately before deleting; metadata never exposes endpoints.
			const state = await readState();
			if (lifetime.current?.signal.aborted) return;
			if (!state.matched || !state.subscription) {
				setError(t(state.subscription ? 'push.unregistered' : 'push.inactive'));
				return;
			}
			const removed = await api.request<{ deleted: boolean }>(`notifications/push/${state.matched.id}`, { method: 'DELETE', signal: lifetime.current?.signal });
			if (removed.deleted !== true) throw new Error('Removal was not acknowledged');
			const current = await api.request<PushMetadata>('notifications/push', { signal: lifetime.current?.signal });
			if (current.subscriptions.some(item => item.id === state.matched!.id || item.endpointHash === state.matched!.endpointHash)) throw new Error('Removal could not be confirmed');
			if (lifetime.current?.signal.aborted) return;
			// Server ownership is removed first. A failed DELETE is never followed by unsubscribe.
			if (!await state.subscription.unsubscribe()) throw new Error('Browser unsubscribe failed');
			const after = await readState();
			if (after.subscription || after.matched) throw new Error('Device disable could not be confirmed');
			if (!lifetime.current?.signal.aborted) { setUncertain(false); setFeedback(t('push.disabledFeedback')); }
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) { setError(pushError(failure, t)); setUncertain(true); }
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setWorking(false);
		}
	}
	return <><PageHeading title={t('app.notificationSettings')} /><section className="jt-panel jt-push-settings" aria-labelledby="push-heading" aria-busy={loading || working}>
		<div className="jt-card-heading"><span className="jt-feature-icon"><Smartphone size={22} aria-hidden="true" /></span><h2 id="push-heading">{t('push.title')}</h2></div>
		{!supported ? <p className="jt-muted">{t('push.unsupported')}</p> : <>
			{loading && <Loading />}
			{error && <Notice error><p>{error}</p>{uncertain && <p>{t('push.uncertain')}</p>}</Notice>}
			{feedback && <Notice>{feedback}</Notice>}
			{loaded && !loading && !error && <p className="jt-small" role="status">{t(owner && permission === 'granted' ? 'push.active' : owner ? 'push.blocked' : local ? 'push.unregistered' : 'push.inactive')}</p>}
			{permission === 'denied' && <p className="jt-small jt-muted">{t('push.permissionDenied')}</p>}
			<div className="jt-action-row"><button className="jt-button" type="button" disabled={working || loading || uncertain || !loaded || !!owner || permission === 'denied'} onClick={() => void enable()}><BellRing size={18} aria-hidden="true" />{t('push.enable')}</button><button className="jt-button jt-button--secondary" type="button" disabled={working || loading || uncertain || !local || !owner} onClick={() => void disable()}><BellOff size={18} aria-hidden="true" />{t('push.disable')}</button><button type="button" className="jt-icon-button" disabled={working || loading} onClick={() => void refresh()} aria-label={t('common.retry')} title={t('common.retry')}><RefreshCw size={18} aria-hidden="true" /></button></div>
		</>}
		<details className="jt-disclosure"><summary>{t('common.help')}</summary><p>{t('push.help')}</p>{metadata && <p>{t('push.deliveryHelp')}</p>}</details>
	</section></>;
}
