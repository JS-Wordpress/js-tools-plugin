import { useEffect, useRef, useState } from 'react';
import { Check, ChevronLeft, ChevronRight, ClipboardCheck, ExternalLink, Info, Pencil, UsersRound } from 'lucide-react';
import { Link } from 'react-router';
import { Api, ApiError, errorMessage, usersAdminUrl } from '../api';
import { Avatar, Loading, Notice, PageHeading, Retry, StatusBadge, TeamRoleBadge } from '../components';
import type { Profile, Session, TeamPage } from '../types';
import { useLifetime, useResource } from '../useResource';
import { useI18n } from '../i18n';
import { Dialog } from '../Dialog';

export default function Team({ api, session }: { api: Api; session: Session }) {
	const { t, number } = useI18n();
	const [page, setPage] = useState(1);
	const team = useResource<TeamPage>(api, 'team', page);
	const [approving, setApproving] = useState<number | null>(null);
	const [review, setReview] = useState<Profile | null>(null);
	const [portraitReady, setPortraitReady] = useState('');
	const [portraitError, setPortraitError] = useState('');
	const [portraitAttempt, setPortraitAttempt] = useState(0);
	const portraitKey = review ? `${review.userId}:${review.revision}:${review.pictureUrl}:${portraitAttempt}` : '';
	const currentPortraitKey = useRef(portraitKey);
	currentPortraitKey.current = portraitKey;
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [needsVerification, setNeedsVerification] = useState(false);
	const busy = useRef(false);
	const lifetime = useLifetime();
	const users = usersAdminUrl(session.site.adminUrl);

	function startReview(member: Profile) {
		setPortraitReady('');
		setPortraitError('');
		setPortraitAttempt(0);
		setReview({ ...member });
	}

	async function approve(member: Profile) {
		if (busy.current || needsVerification || !session.capabilities.approveTeam || member.userId === session.user.id) return;
		if (member.pictureUrl && (portraitReady !== portraitKey || portraitError === portraitKey)) return;
		busy.current = true;
		setApproving(member.userId);
		setError('');
		setFeedback('');
		try {
			await api.request(`team/${member.userId}/approval`, { method: 'POST', body: { revision: member.revision } });
			if (lifetime.current?.signal.aborted) return;
			await team.reload();
			if (!lifetime.current?.signal.aborted) setFeedback(t('team.updated'));
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) {
				setError(failure instanceof ApiError && failure.status === 409
					? t('team.conflict')
					: errorMessage(failure, t));
				setNeedsVerification(true);
			}
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) {
				setApproving(null);
				setReview(null);
			}
		}
	}

	async function refresh() {
		try {
			await team.reload();
			if (!lifetime.current?.signal.aborted) {
				setNeedsVerification(false);
				setError('');
			}
		} catch { /* The resource exposes read failures without retrying mutations. */ }
	}

	const data = team.data;
	const pageCount = data ? Math.max(1, Math.ceil(data.total / Math.max(1, data.perPage))) : 1;
	useEffect(() => {
		// Members may disappear between page reads; return to a valid server page.
		if (data && !team.loading && data.page > pageCount) setPage(pageCount);
	}, [data, pageCount, team.loading]);
	return <>
		<PageHeading title={t('app.team')} action={session.capabilities.manageUsers && users ? <a className="jt-button jt-button--secondary" href={users}>{t('common.manageUsers')} <ExternalLink size={16} aria-hidden="true" /></a> : undefined} />
		{feedback && <Notice>{feedback}</Notice>}
		{(error || team.error) && <Notice error><p>{error || team.error}</p>
			{needsVerification && <p>{t('team.verify')}</p>}
			<Retry onClick={() => void refresh()} disabled={team.loading || approving !== null} />
		</Notice>}
		<section className="jt-panel jt-team-panel" aria-labelledby="team-list-title" aria-busy={team.loading}>
			<div className="jt-team-header"><h2 id="team-list-title" className="jt-person"><UsersRound size={20} aria-hidden="true" />{t('team.title')}</h2>{data && !team.loading && <span className="jt-badge jt-badge--role">{t(data.total === 1 ? 'team.profileOne' : 'team.profileMany', { count: number(data.total) })}</span>}</div>
			{team.loading ? <Loading /> : data && data.members.length === 0 ? <div className="jt-empty"><h3>{t('team.emptyTitle')}</h3><p>{t('team.emptyDescription')}</p></div> : data && <table className="jt-team-table" role="table">
				<thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">{t('team.person')}</th>{(session.capabilities.editTeam || session.capabilities.approveTeam) && <th scope="col" role="columnheader"><span className="jt-sr-only">{t('team.action')}</span></th>}</tr></thead>
				<tbody role="rowgroup">{data.members.map((member) => <tr key={member.userId} role="row">
					<td role="cell"><div className="jt-person"><Avatar name={member.displayName} src={member.pictureUrl} /><div><strong>{member.displayName}</strong><TeamRoleBadge role={member.teamRole} /> <StatusBadge status={member.status} /></div></div></td>
					{(session.capabilities.editTeam || session.capabilities.approveTeam) && <td role="cell" className="jt-row-action"><div className="jt-action-row">{session.capabilities.editTeam && member.userId !== session.user.id && <Link className="jt-icon-button" to={`/team/${member.userId}`} aria-label={t('team.editLabel', { name: member.displayName })} title={t('team.editLabel', { name: member.displayName })}><Pencil size={18} aria-hidden="true" /></Link>}{session.capabilities.approveTeam && member.userId !== session.user.id && member.status === 'pending' && <button type="button" className="jt-icon-button" disabled={approving !== null || needsVerification} onClick={() => startReview(member)} aria-label={t('team.reviewLabel', { name: member.displayName })} title={t('team.reviewLabel', { name: member.displayName })}>
						<ClipboardCheck size={18} aria-hidden="true" /><span className="jt-sr-only">{t('team.review')}</span>
					</button>}</div></td>}
				</tr>)}</tbody>
			</table>}
			{data && <nav className="jt-pagination" aria-label={t('team.pagination')}>
				<span className="jt-muted">{t('team.page', { page: number(data.page), total: number(pageCount) })}</span>
				<div><button className="jt-icon-button" type="button" aria-label={t('team.previous')} disabled={team.loading || approving !== null || data.page <= 1} onClick={() => { setPage(Math.max(1, data.page - 1)); setFeedback(''); }}><ChevronLeft size={20} aria-hidden="true" /></button>
				<button className="jt-icon-button" type="button" aria-label={t('team.next')} disabled={team.loading || approving !== null || data.page >= pageCount} onClick={() => { setPage(data.page + 1); setFeedback(''); }}><ChevronRight size={20} aria-hidden="true" /></button></div>
			</nav>}
		</section>
		{review && <Dialog title={t('team.reviewTitle')} onCancel={() => { if (!busy.current) setReview(null); }}>
			<p>{t('team.reviewHelp')}</p>
			{review.pictureUrl && <figure className="jt-review-portrait">
				<figcaption>{t('picture.title')}</figcaption>
				<img key={portraitKey} src={review.pictureUrl} alt="" width="512" height="512" hidden={portraitError === portraitKey} onLoad={() => { if (currentPortraitKey.current === portraitKey) setPortraitReady(portraitKey); }} onError={() => { if (currentPortraitKey.current === portraitKey) setPortraitError(portraitKey); }} />
				{portraitError === portraitKey ? <><p role="alert">{t('picture.reviewError')}</p><Retry onClick={() => setPortraitAttempt(value => value + 1)} /></> : portraitReady !== portraitKey && <Loading />}
			</figure>}
			<dl className="jt-review-fields">
				<dt>{t('team.person')}</dt><dd>{review.displayName}</dd>
				<dt>{t('team.role')}</dt><dd><TeamRoleBadge role={review.teamRole} /></dd>
				<dt>{t('card.style')}</dt><dd>{t(review.pictureStyle === 'portrait' ? 'card.portrait' : 'card.circle')}</dd>
				<dt>{t('card.color')}</dt><dd>{session.site.colors?.find(color => color.slug === review.cardColor)?.name || t('card.defaultColor')}</dd>
				<dt>{t('profile.bio')}</dt><dd>{review.bio || t('team.noBio')}</dd>
			</dl>
			<div className="jt-form-actions">
				<button type="button" className="jt-button jt-button--secondary" autoFocus disabled={approving !== null} onClick={() => setReview(null)}>{t('common.cancel')}</button>
				<button type="button" className="jt-button" disabled={approving !== null || needsVerification || Boolean(review.pictureUrl && (portraitReady !== portraitKey || portraitError === portraitKey))} onClick={() => void approve(review)}><Check size={17} aria-hidden="true" />{approving !== null ? t('team.approving') : t('team.approve')}</button>
			</div>
		</Dialog>}
		{(session.capabilities.editTeam || session.capabilities.approveTeam) && <details className="jt-disclosure"><summary><Info size={15} aria-hidden="true" /> {t('team.reviewTitle')}</summary><p>{t('team.note')}</p></details>}
	</>;
}
