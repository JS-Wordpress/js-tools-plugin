import { useEffect, useRef, useState } from 'react';
import { ExternalLink, Inbox as InboxIcon, LayoutDashboard, LogOut, Settings, UserRound, Users } from 'lucide-react';
import { NavLink, Navigate, Route, Routes, useLocation } from 'react-router';
import { Api, safeHref } from './api';
import { Avatar, Loading, Notice, Retry } from './components';
import Overview from './pages/Overview';
import Team from './pages/Team';
import Profile, { ManagedProfile } from './pages/Profile';
import Inbox from './pages/Inbox';
import Forms from './pages/Forms';
import { PushSettings } from './pages/PushSettings';
import type { Bootstrap, Session } from './types';
import { useResource } from './useResource';
import { useI18n } from './i18n';

const navigation = [
	{ to: '/', label: 'app.overview', icon: LayoutDashboard },
	{ to: '/team', label: 'app.team', icon: Users },
	{ to: '/inbox', label: 'app.inbox', icon: InboxIcon },
	{ to: '/profile', label: 'app.profile', icon: UserRound },
	{ to: '/forms', label: 'forms.title', icon: Settings },
] as const;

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
	const warning = useWorkspaceApp(bootstrap);
	const location = useLocation();
	const previousPath = useRef(location.pathname);
	const main = useRef<HTMLElement | null>(null);
	useEffect(() => {
		const label = /^\/team\/[1-9]\d*$/.test(location.pathname) ? 'team.editProfile' : location.pathname.startsWith('/inbox/') ? 'inbox.message' : location.pathname.startsWith('/forms/') ? 'forms.title' : navigation.find((item) => item.to === location.pathname)?.label ?? 'app.overview';
		document.title = `${t(label)} · ${t('app.name')}`;
		if (previousPath.current !== location.pathname) {
			main.current?.focus();
			previousPath.current = location.pathname;
		}
	}, [location.pathname, t]);
	const user = session.data;
	const website = user ? safeHref(user.site.homeUrl) : undefined;
	const logout = user?.logoutUrl ? safeHref(user.logoutUrl) : undefined;
	return <div className={`jt-shell jt-shell--${bootstrap.surface}`}>
		<a className="jt-skip-link" href="#jt-main" onClick={(event) => { event.preventDefault(); main.current?.focus(); main.current?.scrollIntoView({ block: 'start' }); }}>{t('app.skip')}</a>
		<aside className="jt-sidebar" aria-label={t('app.workspace')}>
			<div className="jt-brand"><span className="jt-brand-mark" aria-hidden="true">JS</span><div><strong>{t('app.name')}</strong><span>{t('app.section')}</span></div></div>
			<nav className="jt-navigation" aria-label={t('app.navigation')}>{navigation.filter((item) => {
				if (item.to === '/profile' || item.to === '/inbox') return user?.user.teamMember;
				if (item.to === '/forms') return user?.capabilities.manageSettings;
				return true;
			}).map(({ to, label, icon: Icon }) => <NavLink key={to} to={to} end={to === '/'} className={({ isActive }) => `jt-nav-link${isActive ? ' is-active' : ''}`}><Icon size={19} aria-hidden="true" /><span>{t(label)}</span></NavLink>)}</nav>
			<div className="jt-sidebar-footer">
				{website && <a href={website} className="jt-nav-link"><ExternalLink size={18} aria-hidden="true" /><span>{t('app.website')}</span></a>}
				{user && <div className="jt-account"><Avatar name={user.user.displayName} /><div><strong>{user.user.displayName}</strong><span>{user.site.name}</span></div></div>}
				{logout && <a className="jt-nav-link" href={logout}><LogOut size={17} aria-hidden="true" /><span>{t('app.logout')}</span></a>}
			</div>
		</aside>
		<div className="jt-workspace">
			<div className="jt-topbar"><span>{user?.site.name ?? t('app.name')}</span><span className="jt-context-label">{bootstrap.surface === 'admin' ? t('app.admin') : t('app.workspace')}</span>{logout && <a className="jt-mobile-logout" href={logout}><LogOut size={16} aria-hidden="true" />{t('app.logout')}</a>}</div>
			<main className="jt-main" id="jt-main" ref={main} tabIndex={-1}>
				{warning && <Notice>{warning}</Notice>}
				{session.loading && <Loading>{t('app.loadingSession')}</Loading>}
				{session.error && <Notice error><p>{session.error}</p><Retry onClick={() => void session.reload().catch(() => {})} disabled={session.loading} /><button type="button" className="jt-button jt-button--secondary" onClick={() => window.location.reload()}>{t('app.reload')}</button></Notice>}
				{user && !session.loading && <Routes>
					<Route path="/" element={<Overview api={api} session={user} />} />
					<Route path="/team" element={<Team api={api} session={user} />} />
					<Route path="/profile" element={user.user.teamMember ? <Profile api={api} /> : <Navigate to="/" replace />} />
					<Route path="/team/:userId" element={<ManagedProfile api={api} session={user} />} />
					<Route path="/inbox" element={<>{user.user.teamMember && <PushSettings api={api} basePath={bootstrap.basePath} />}<Inbox api={api} session={user} /></>} />
					<Route path="/inbox/:messageId" element={<Inbox api={api} session={user} />} />
					<Route path="/forms" element={<Forms api={api} session={user} />} />
					<Route path="/forms/:formId" element={<Forms api={api} session={user} />} />
					<Route path="/contact-settings" element={<Navigate to="/forms" replace />} />
					<Route path="*" element={<Navigate to="/" replace />} />
				</Routes>}
			</main>
			<footer className="jt-workspace-footer">{t('app.name')} <span>{t('app.workspace')}</span></footer>
		</div>
	</div>;
}
