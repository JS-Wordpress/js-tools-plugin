import { useEffect, useMemo, useRef, useState } from 'react';
import { ArrowLeft, Bell, CheckCheck, ChevronLeft, ChevronRight, Mail, MailOpen, Settings2 } from 'lucide-react';
import { Link, useParams } from 'react-router';
import { Api, ApiError, errorMessage } from '../api';
import { Loading, Notice, PageHeading, Retry } from '../components';
import type { InboxDetail, InboxPage, InboxStatus } from '../contact-types';
import type { Session } from '../types';
import { useLifetime, useResource } from '../useResource';
import { useI18n } from '../i18n';


const statuses: InboxStatus[] = ['unread', 'read', 'resolved'];
const statusIcons = { unread: Mail, read: MailOpen, resolved: CheckCheck };

export default function Inbox({ api, session, onStatusVerified }: { api: Api; session: Session; onStatusVerified?: () => void }) {
	const { messageId } = useParams();
	const { t } = useI18n();
	if (!session.user.teamMember) return <Notice error>{t('contact.inboxDenied')}</Notice>;
	if (messageId !== undefined) {
		if (!/^[1-9]\d*$/.test(messageId) || !Number.isSafeInteger(Number(messageId))) return <Notice error>{t('inbox.notFound')}</Notice>;
		return <MessageDetail key={messageId} api={api} messageId={messageId} onStatusVerified={onStatusVerified} />;
	}
	return <MessageList api={api} />;
}

function MessageList({ api }: { api: Api }) {
	const { t, number, language } = useI18n();
	const [status, setStatus] = useState<'all' | InboxStatus>('all');
	const [page, setPage] = useState(1);
	const query = useMemo(() => ({ status, perPage: '20' }), [status]);
	const inbox = useResource<InboxPage>(api, 'inbox', page, query);
	const data = inbox.data;
	const pageCount = data ? Math.max(1, Math.ceil(data.total / Math.max(1, data.perPage))) : 1;
	useEffect(() => {
		if (data && !inbox.loading && !inbox.error && data.page > pageCount) setPage(pageCount);
	}, [data, inbox.loading, inbox.error, pageCount]);
	return <>
		<PageHeading title={t('app.notifications')} action={<Link className="jt-icon-button" to="/settings/notifications" aria-label={t('app.notificationSettings')} title={t('app.notificationSettings')}><Settings2 size={20} aria-hidden="true" /></Link>} />
		{inbox.error && <Notice error><p>{inbox.error}</p><Retry disabled={inbox.loading} onClick={() => void inbox.reload().catch(() => {})} /></Notice>}
		<section className="jt-panel jt-inbox-list" aria-labelledby="inbox-list-title" aria-busy={inbox.loading}>
			<div className="jt-inbox-toolbar">
				<h2 id="inbox-list-title" className="jt-sr-only">{t('inbox.messages')}</h2>
				<div className="jt-filter-tabs" role="group" aria-label={t('inbox.filter')}>{(['all', ...statuses] as const).map(value => <button type="button" key={value} className={status === value ? 'is-active' : ''} aria-pressed={status === value} onClick={() => { setStatus(value); setPage(1); }}>{t(`inbox.${value}`)}</button>)}</div>
			</div>
			{inbox.loading ? <div className="jt-inbox-padding"><Loading /></div> : !inbox.error && data && <>
				{data.messages.length === 0 ? <div className="jt-quiet-empty"><Bell size={28} aria-hidden="true" /><h3>{t('inbox.empty')}</h3></div> : <ul className="jt-inbox-rows">
					{data.messages.map(message => <li key={message.id}>
						<Link className={`jt-inbox-row${message.status === 'unread' ? ' jt-inbox-row--unread' : ''}`} to={`/inbox/${message.id}`}>
							<span className="jt-message-indicator" aria-hidden="true" />
							<div className="jt-inbox-summary"><strong>{message.name}</strong><span className="jt-inbox-preview">{message.preview}</span></div>
							<span className="jt-inbox-meta"><span>{t(`inbox.${message.status}`)}</span><time dateTime={message.createdAt}>{new Date(message.createdAt).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })}</time></span>
						</Link>
					</li>)}
				</ul>}
				<nav className="jt-pagination" aria-label={t('inbox.pagination')}>
					<span>{t('contact.page', { page: number(data.page), total: number(pageCount) })}</span>
					<div><button type="button" className="jt-icon-button" aria-label={t('contact.previous')} disabled={data.page <= 1} onClick={() => setPage(Math.max(1, data.page - 1))}><ChevronLeft size={20} aria-hidden="true" /></button><button type="button" className="jt-icon-button" aria-label={t('contact.next')} disabled={data.page >= pageCount} onClick={() => setPage(Math.min(pageCount, data.page + 1))}><ChevronRight size={20} aria-hidden="true" /></button></div>
				</nav>
			</>}
		</section>
	</>;
}

function MessageDetail({ api, messageId, onStatusVerified }: { api: Api; messageId: string; onStatusVerified?: () => void }) {
	const { t, language } = useI18n();
	const detail = useResource<InboxDetail>(api, `inbox/${messageId}`);
	const lifetime = useLifetime();
	const busy = useRef(false);
	const [saving, setSaving] = useState(false);
	const [needsVerification, setNeedsVerification] = useState(false);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');

	async function changeStatus(status: InboxStatus) {
		if (busy.current || needsVerification || detail.loading || detail.error || !detail.data) return;
		busy.current = true;
		setSaving(true);
		setError('');
		setFeedback('');
		try {
			await api.request(`inbox/${messageId}/state`, { method: 'POST', body: { revision: detail.data.revision, status }, signal: lifetime.current?.signal });
			if (lifetime.current?.signal.aborted) return;
			await detail.reload();
			if (!lifetime.current?.signal.aborted) {
				setFeedback(t('inbox.updated'));
				onStatusVerified?.();
			}
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) {
				setNeedsVerification(true);
				setError(failure instanceof ApiError && failure.status === 409 ? t('inbox.conflict') : errorMessage(failure, t));
			}
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setSaving(false);
		}
	}

	async function refresh() {
		if (busy.current) return;
		busy.current = true;
		try {
			await detail.reload();
			if (!lifetime.current?.signal.aborted) {
				setNeedsVerification(false); setError(''); setFeedback('');
				onStatusVerified?.();
			}
		} catch { /* Read failures remain visible; writes are never replayed. */ }
		finally { busy.current = false; }
	}

	const message = detail.data;
	return <>
		<PageHeading title={t('inbox.message')} action={<Link className="jt-button jt-button--secondary" to="/inbox"><ArrowLeft size={18} aria-hidden="true" />{t('inbox.back')}</Link>} />
		{feedback && <Notice>{feedback}</Notice>}
		{(error || detail.error) && <Notice error><p>{error || detail.error}</p>{needsVerification && <p>{t('contact.verify')}</p>}<Retry disabled={saving || detail.loading} onClick={() => void refresh()} /></Notice>}
		{detail.loading ? <Loading /> : !detail.error && message && <article className="jt-panel jt-inbox-detail" aria-labelledby="inbox-sender">
			<header className="jt-inbox-detail-header"><div><h2 id="inbox-sender">{message.name}</h2>{message.email && <p className="jt-muted">{message.email}</p>}<time className="jt-muted jt-small" dateTime={message.createdAt}>{new Date(message.createdAt).toLocaleString(language, { dateStyle: 'long', timeStyle: 'short' })}</time></div><span className="jt-badge">{t(`inbox.${message.status}`)}</span></header>
			<div className="jt-inbox-body">{message.message}</div>
			<div className="jt-form-actions" aria-label={t('inbox.actions')}>
				{statuses.map(status => { const Icon = statusIcons[status]; return <button type="button" className="jt-button jt-button--secondary" key={status} disabled={saving || needsVerification || status === message.status} onClick={() => void changeStatus(status)}><Icon size={17} aria-hidden="true" />{t(`inbox.mark.${status}`)}</button>; })}
				{saving && <span role="status">{t('contact.processing')}</span>}
			</div>
		</article>}
	</>;
}
