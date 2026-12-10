import { ArrowRight, Bell, CalendarDays, FileInput, UserRound, Users } from 'lucide-react';
import { Link } from 'react-router';
import { Api } from '../api';
import { Avatar, Loading, Notice, PageHeading, Retry, StatusBadge } from '../components';
import type { InboxPage } from '../contact-types';
import type { Profile, Session } from '../types';
import { useResource } from '../useResource';
import { useI18n } from '../i18n';

function OwnProfileSummary({ api }: { api: Api }) {
	const { t } = useI18n();
	const profile = useResource<Profile>(api, 'me/profile');
	return <section className="jt-panel jt-profile-overview" aria-labelledby="profile-summary-title">
			<div className="jt-card-heading"><span className="jt-feature-icon"><UserRound size={21} aria-hidden="true" /></span><h2 id="profile-summary-title">{t('app.profile')}</h2><Link to="/profile" className="jt-icon-button" aria-label={t('overview.edit')} title={t('overview.edit')}><ArrowRight size={19} aria-hidden="true" /></Link></div>
			{profile.loading && <Loading />}
			{profile.error && <Notice error><p>{profile.error}</p><Retry onClick={() => void profile.reload().catch(() => {})} disabled={profile.loading} /></Notice>}
			{profile.data && !profile.loading && <>
				<div className="jt-profile-summary"><Avatar name={profile.data.displayName} src={profile.data.pictureUrl} /><div><strong>{profile.data.displayName}</strong><span className="jt-muted jt-small">{t('overview.profileHint')}</span></div><StatusBadge status={profile.data.status} /></div>
			</>}
		</section>;
}

const recentQuery = { perPage: '4', status: 'all' };

function RecentNotifications({ api }: { api: Api }) {
	const { t, language } = useI18n();
	const inbox = useResource<InboxPage>(api, 'inbox', 1, recentQuery);
	return <section className="jt-panel jt-recent-notifications" aria-labelledby="recent-title">
		<div className="jt-card-heading"><span className="jt-feature-icon"><Bell size={21} aria-hidden="true" /></span><h2 id="recent-title">{t('overview.recent')}</h2><Link className="jt-text-link" to="/inbox">{t('overview.allNotifications')}<ArrowRight size={16} aria-hidden="true" /></Link></div>
		{inbox.loading ? <Loading /> : inbox.error ? <Notice error><p>{inbox.error}</p><Retry onClick={() => void inbox.reload().catch(() => {})} /></Notice> : inbox.data && <>
			{inbox.data.messages.length ? <ul className="jt-recent-list">{inbox.data.messages.map(message => <li key={message.id}><Link to={`/inbox/${message.id}`} className={`jt-recent-row${message.status === 'unread' ? ' is-unread' : ''}`}><span className="jt-message-indicator" aria-label={t(`inbox.${message.status}`)} /><div><strong>{message.name}</strong><span>{message.preview}</span></div><time dateTime={message.createdAt}>{new Date(message.createdAt).toLocaleDateString(language, { day: 'numeric', month: 'short' })}</time><ArrowRight size={17} aria-hidden="true" /></Link></li>)}</ul> : <div className="jt-quiet-empty"><Bell size={26} aria-hidden="true" /><p>{t('inbox.empty')}</p></div>}
		</>}
	</section>;
}

export default function Overview({ api, session }: { api: Api; session: Session }) {
	const { t } = useI18n();
	return <>
		<PageHeading title={t('overview.greeting', { name: session.user.displayName })} />
		<section aria-labelledby="shortcuts-title"><h2 id="shortcuts-title" className="jt-eyebrow">{t('overview.shortcuts')}</h2><div className="jt-shortcuts">
			<Link className="jt-shortcut" to="/planning"><span className="jt-feature-icon"><CalendarDays size={23} aria-hidden="true" /></span><div><strong>{t('planning.title')}</strong><span>{t('overview.planningHint')}</span></div><ArrowRight size={18} aria-hidden="true" /></Link>
			<Link className="jt-shortcut" to="/team"><span className="jt-feature-icon"><Users size={23} aria-hidden="true" /></span><div><strong>{t('app.team')}</strong><span>{t('overview.teamHint')}</span></div><ArrowRight size={18} aria-hidden="true" /></Link>
			{session.capabilities.manageSettings && <Link className="jt-shortcut" to="/forms"><span className="jt-feature-icon jt-feature-icon--violet"><FileInput size={23} aria-hidden="true" /></span><div><strong>{t('forms.title')}</strong><span>{t('overview.formsHint')}</span></div><ArrowRight size={18} aria-hidden="true" /></Link>}
		</div></section>
		<div className="jt-dashboard-grid">
			{session.user.teamMember && <><OwnProfileSummary api={api} /><RecentNotifications api={api} /></>}
		</div>
	</>;
}
