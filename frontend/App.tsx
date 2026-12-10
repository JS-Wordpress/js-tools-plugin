import { useEffect, useRef, useState } from 'react';
import { Bell, CalendarDays, ChevronDown, ExternalLink, FileInput, House, Images, LogOut, Settings2, UserRound, Users } from 'lucide-react';
import { Link, NavLink, Navigate, Route, Routes, useLocation } from 'react-router';
import { Api, safeHref } from './api';
import { Avatar, Loading, Notice, Retry } from './components';
import Overview from './pages/Overview';
import Team from './pages/Team';
import Profile, { ManagedProfile } from './pages/Profile';
import Inbox from './pages/Inbox';
import Forms from './pages/Forms';
import Planning from './pages/Planning';
import Galleries from './pages/Galleries';
import { PushSettings } from './pages/PushSettings';
import type { Bootstrap, Session } from './types';
import type { InboxPage } from './contact-types';
import { useResource } from './useResource';
import { useI18n } from './i18n';

const navigation = [
	{ to: '/', label: 'app.overview', icon: House },
	{ to: '/planning', label: 'planning.title', icon: CalendarDays },
	{ to: '/team', label: 'app.team', icon: Users },
	{ to: '/galleries', label: 'gallery.navigation', icon: Images },
	{ to: '/forms', label: 'forms.title', icon: FileInput },
] as const;

const unreadQuery = { status: 'unread', perPage: '1' };

function NotificationsLink({ api }: { api: Api }) {
	const { t, number } = useI18n();
	const inbox = useResource<InboxPage>(api, 'inbox', 1, unreadQuery);
	const count = !inbox.loading && !inbox.error ? inbox.data?.total : undefined;
	return <NavLink to="/inbox" className={({ isActive }) => `jt-icon-button jt-notification-button${isActive ? ' is-active' : ''}`} aria-label={count === undefined ? t('app.notifications') : t('app.notificationsUnread', { count: number(count) })} title={t('app.notifications')}>
		<Bell size={20} aria-hidden="true" />
		{count !== undefined && count > 0 && <span className="jt-notification-count">{count > 99 ? '99+' : count}</span>}
	</NavLink>;
}

function AccountMenu({ user, website, logout }: { user: Session; website?: string; logout?: string }) {
	const { t } = useI18n();
	const location = useLocation();
	const menu = useRef<HTMLDetailsElement>(null);
	useEffect(() => { if (menu.current) menu.current.open = false; }, [location.pathname]);
	useEffect(() => {
		const closeOutside = (event: PointerEvent) => {
			if (menu.current?.open && event.target instanceof Node && !menu.current.contains(event.target)) menu.current.open = false;
		};
		document.addEventListener('pointerdown', closeOutside);
		return () => document.removeEventListener('pointerdown', closeOutside);
	}, []);
	return <details className="jt-account-menu" ref={menu} onKeyDown={event => {
		if (event.key === 'Escape' && menu.current?.open) { menu.current.open = false; menu.current.querySelector('summary')?.focus(); }
	}}>
		<summary aria-label={t('app.account')} title={t('app.account')}><Avatar name={user.user.displayName} /><ChevronDown size={14} aria-hidden="true" /></summary>
		<div className="jt-account-popover">
			<div className="jt-account-identity"><strong>{user.user.displayName}</strong><span>{user.site.name}</span></div>
			{user.user.teamMember && <><Link className="jt-nav-link" to="/profile"><UserRound size={18} aria-hidden="true" />{t('app.profile')}</Link><Link className="jt-nav-link" to="/settings/notifications"><Settings2 size={18} aria-hidden="true" />{t('app.notificationSettings')}</Link></>}
			{website && <a className="jt-nav-link" href={website}><ExternalLink size={18} aria-hidden="true" />{t('app.website')}</a>}
			{logout && <a className="jt-nav-link" href={logout}><LogOut size={18} aria-hidden="true" />{t('app.logout')}</a>}
		</div>
	</details>;
}

function useWorkspaceApp(bootstrap: Bootstrap) {
	const { t } = useI18n();
	const [warning, setWarning] = useState('');
	useEffect(() => {
		if (bootstrap.surface !== 'workspace') return;
		let active = true;
		if (!('serviceWorker' in navigator)) {
			setWarning(t('app.pwaUnsupported'));
			return;
		}
		void navigator.serviceWorker.register(`${bootstrap.basePath}sw.js`, { scope: bootstrap.basePath })
			.catch(() => {
				if (active) setWarning(t('app.pwaError'));
			});
		return () => { active = false; };
	}, [bootstrap, t]);
	return warning;
}

export default function App({ api, bootstrap }: { api: Api; bootstrap: Bootstrap }) {
	const { t } = useI18n();
	const session = useResource<Session>(api, 'session');
	const [notificationRevision, setNotificationRevision] = useState(0);
	const onStatusVerified = () => setNotificationRevision(revision => revision + 1);
	const warning = useWorkspaceApp(bootstrap);
	const location = useLocation();
	const previousPath = useRef(location.pathname);
	const main = useRef<HTMLElement | null>(null);
	useEffect(() => {
		const label = /^\/team\/[1-9]\d*$/.test(location.pathname) ? 'team.editProfile' : location.pathname.startsWith('/inbox') ? 'app.notifications' : location.pathname === '/profile' ? 'app.profile' : location.pathname.startsWith('/settings/') ? 'app.notificationSettings' : location.pathname.startsWith('/planning') ? 'planning.title' : location.pathname.startsWith('/galleries') ? 'gallery.navigation' : location.pathname.startsWith('/forms/') ? 'forms.title' : navigation.find((item) => item.to === location.pathname)?.label ?? 'app.overview';
		document.title = `${t(label)} · ${t('app.name')}`;
		if (previousPath.current !== location.pathname) {
			main.current?.focus();
			previousPath.current = location.pathname;
		}
	}, [location.pathname, t]);
	const user = session.data;
	const website = user ? safeHref(user.site.homeUrl) : undefined;
	const logout = user?.logoutUrl ? safeHref(user.logoutUrl) : undefined;
	const items = navigation.filter(item => (item.to !== '/forms' || user?.capabilities.manageSettings) && (item.to !== '/galleries' || user?.capabilities.manageGalleries));
	const activeLabel = location.pathname.startsWith('/inbox') ? 'app.notifications' : location.pathname === '/profile' ? 'app.profile' : location.pathname.startsWith('/settings/') ? 'app.notificationSettings' : navigation.find(item => item.to !== '/' && location.pathname.startsWith(item.to))?.label ?? 'app.overview';
	return <div className={`jt-shell jt-shell--${bootstrap.surface}`}>
		<a className="jt-skip-link" href="#jt-main" onClick={(event) => { event.preventDefault(); main.current?.focus(); main.current?.scrollIntoView({ block: 'start' }); }}>{t('app.skip')}</a>
		<aside className="jt-sidebar" aria-label={t('app.workspace')}>
			<Link to="/" className="jt-brand"><span className="jt-brand-mark" aria-hidden="true">JS</span><div><strong>{t('app.name')}</strong><span>{user?.site.name ?? t('app.section')}</span></div></Link>
			<nav className="jt-navigation" aria-label={t('app.navigation')}>{items.map(({ to, label, icon: Icon }) => <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `jt-nav-link${isActive ? ' is-active' : ''}`}><Icon size={20} aria-hidden="true" /><span>{t(label)}</span></NavLink>)}</nav>
			<div className="jt-sidebar-footer">
				{user?.user.teamMember && <NavLink to="/settings/notifications" className={({ isActive }) => `jt-nav-link${isActive ? ' is-active' : ''}`}><Settings2 size={18} aria-hidden="true" /><span>{t('app.notificationSettings')}</span></NavLink>}
				{website && <a href={website} className="jt-nav-link"><ExternalLink size={18} aria-hidden="true" /><span>{t('app.website')}</span></a>}
			</div>
		</aside>
		<div className="jt-workspace">
			<header className="jt-topbar"><div className="jt-topbar-location"><span>{user?.site.name ?? t('app.name')}</span><span aria-hidden="true">/</span><strong>{t(activeLabel)}</strong></div><div className="jt-topbar-actions">{user?.user.teamMember && <NotificationsLink key={`${location.pathname}:${notificationRevision}`} api={api} />}{user && <AccountMenu user={user} website={website} logout={logout} />}</div></header>
			<main className="jt-main" id="jt-main" ref={main} tabIndex={-1}>
				{warning && <Notice>{warning}</Notice>}
				{session.loading && <Loading>{t('app.loadingSession')}</Loading>}
				{session.error && <Notice error><p>{session.error}</p><Retry onClick={() => void session.reload().catch(() => {})} disabled={session.loading} /><button type="button" className="jt-button jt-button--secondary" onClick={() => window.location.reload()}>{t('app.reload')}</button></Notice>}
				{user && !session.loading && <Routes>
					<Route path="/" element={<Overview api={api} session={user} />} />
					<Route path="/team" element={<Team api={api} session={user} />} />
					<Route path="/planning/*" element={<Planning api={api} session={user} />} />
					<Route path="/galleries/*" element={<Galleries api={api} session={user} />} />
					<Route path="/profile" element={user.user.teamMember ? <Profile api={api} /> : <Navigate to="/" replace />} />
					<Route path="/team/:userId" element={<ManagedProfile api={api} session={user} />} />
					<Route path="/inbox" element={<Inbox api={api} session={user} onStatusVerified={onStatusVerified} />} />
					<Route path="/inbox/:messageId" element={<Inbox api={api} session={user} onStatusVerified={onStatusVerified} />} />
					<Route path="/settings/notifications" element={user.user.teamMember ? <PushSettings api={api} basePath={bootstrap.basePath} /> : <Navigate to="/" replace />} />
					<Route path="/forms" element={<Forms api={api} session={user} />} />
					<Route path="/forms/:formId" element={<Forms api={api} session={user} />} />
					<Route path="/contact-settings" element={<Navigate to="/forms" replace />} />
					<Route path="*" element={<Navigate to="/" replace />} />
				</Routes>}
			</main>
		</div>
	</div>;
}
