import { ArrowRight, ExternalLink, ShieldCheck, Users } from 'lucide-react';
import { Link } from 'react-router';
import { Api, safeHref, usersAdminUrl } from '../api';
import { Loading, Notice, PageHeading, Retry, StatusBadge } from '../components';
import type { Profile, Session } from '../types';
import { useResource } from '../useResource';
import { useI18n } from '../i18n';

function OwnProfileSummary({ api }: { api: Api }) {
	const { t } = useI18n();
	const profile = useResource<Profile>(api, 'me/profile');
	return <section className="jt-panel jt-profile-overview" aria-labelledby="profile-summary-title">
			<div className="jt-section-heading"><span className="jt-eyebrow">{t('overview.profile')}</span><h2 id="profile-summary-title">{t('overview.profileTitle')}</h2></div>
			{profile.loading && <Loading />}
			{profile.error && <Notice error><p>{profile.error}</p><Retry onClick={() => void profile.reload().catch(() => {})} disabled={profile.loading} /></Notice>}
			{profile.data && !profile.loading && <>
				<StatusBadge status={profile.data.status} />
				<p className="jt-reading-width">{profile.data.status === 'approved'
					? t('overview.approved')
					: t('overview.pending')}</p>
			</>}
			<Link to="/profile" className="jt-button">{t('overview.edit')} <ArrowRight size={17} aria-hidden="true" /></Link>
		</section>;
}

export default function Overview({ api, session }: { api: Api; session: Session }) {
	const { t } = useI18n();
	const website = safeHref(session.site.homeUrl);
	const users = usersAdminUrl(session.site.adminUrl);
	return <>
		<PageHeading title={t('overview.greeting', { name: session.user.displayName })} description={t('overview.description')} />
		{session.user.teamMember && <OwnProfileSummary api={api} />}
		<div className="jt-overview-grid">
			<section className="jt-panel" aria-labelledby="team-summary-title">
				<Users className="jt-panel-icon" size={23} aria-hidden="true" />
				<h2 id="team-summary-title">{t('overview.teamTitle')}</h2>
				<p>{t('overview.teamDescription')}</p>
				<Link to="/team" className="jt-text-link">{t('overview.viewTeam')} <ArrowRight size={16} aria-hidden="true" /></Link>
			</section>
			<section className="jt-panel" aria-labelledby="access-summary-title">
				<ShieldCheck className="jt-panel-icon" size={23} aria-hidden="true" />
				<h2 id="access-summary-title">{t('overview.permissions')}</h2>
				<ul className="jt-permissions">
					<li>{session.capabilities.editTeam ? t('overview.editPermission') : t('overview.readOnlyPermission')}</li>
					<li>{session.capabilities.approveTeam ? t('overview.approvePermission') : t('overview.viewPermission')}</li>
					<li>{session.capabilities.manageUsers ? t('overview.usersPermission') : t('overview.noUsersPermission')}</li>
				</ul>
				{session.capabilities.manageUsers && users && <a href={users} className="jt-text-link">{t('common.manageUsers')} <ExternalLink size={15} aria-hidden="true" /></a>}
			</section>
		</div>
		{website && <a className="jt-text-link jt-website-link" href={website}>{t('overview.publicWebsite')} <ExternalLink size={16} aria-hidden="true" /></a>}
	</>;
}
