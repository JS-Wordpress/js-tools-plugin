import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Link, useParams } from 'react-router';
import { Save } from 'lucide-react';
import { Api, ApiError, errorMessage } from '../api';
import { Avatar, Loading, Notice, PageHeading, Retry, StatusBadge, TeamRoleBadge } from '../components';
import type { Profile as ProfileData, Session } from '../types';
import { useLifetime, useResource } from '../useResource';
import { useI18n } from '../i18n';
import { codePointLength, profileLimits, profileWithinLimits } from '../profile-fields';
import { DraftNavigationGuard } from '../DraftNavigationGuard';

type Draft = Pick<ProfileData, 'displayName' | 'roleTitle' | 'bio'>;
function editable(profile: ProfileData): Draft {
	return { displayName: profile.displayName, roleTitle: profile.roleTitle, bio: profile.bio };
}

function ProfileEditor({ api, initial, endpoint, canUploadPictures }: { api: Api; initial: ProfileData; endpoint: string; canUploadPictures: boolean }) {
	const { t, number } = useI18n();
	const [profile, setProfile] = useState(initial);
	const [draft, setDraft] = useState<Draft>(() => editable(initial));
	const [saving, setSaving] = useState(false);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [needsVerification, setNeedsVerification] = useState(false);
	const [pictureFile, setPictureFile] = useState<File | null>(null);
	const pictureInput = useRef<HTMLInputElement>(null);
	const busy = useRef(false);
	const lifetime = useLifetime();
	const dirty = draft.displayName !== profile.displayName || draft.roleTitle !== profile.roleTitle || draft.bio !== profile.bio;

	async function readCanonical() {
		const canonical = await api.request<ProfileData>(endpoint, { signal: lifetime.current?.signal });
		if (!lifetime.current?.signal.aborted) {
			setProfile(canonical);
			setDraft(editable(canonical));
			setNeedsVerification(false);
			setPictureFile(null);
			if (pictureInput.current) pictureInput.current.value = '';
		}
	}

	async function save(event?: FormEvent<HTMLFormElement>, pictureAction?: 'upload' | 'remove') {
		event?.preventDefault();
		if (busy.current || needsVerification) return;
		if (pictureAction && (!canUploadPictures || dirty || (pictureAction === 'upload' && !pictureFile))) return;
		if (!profileWithinLimits(draft)) {
			setError(t('profile.tooLong'));
			return;
		}
		if (!draft.displayName.trim()) {
			setError(t('profile.nameRequired'));
			return;
		}
		busy.current = true;
		setSaving(true);
		setError('');
		setFeedback('');
		let writeAcknowledged = false;
		try {
			if (pictureAction) {
				const body = new FormData();
				body.set('revision', String(profile.revision));
				if (pictureFile) body.set('picture', pictureFile);
				await api.request(`team/${profile.userId}/picture`, pictureAction === 'upload'
					? { method: 'POST', body }
					: { method: 'DELETE', body: { revision: profile.revision } });
			} else {
				await api.request(endpoint, {
					method: 'PUT',
					body: { ...draft, displayName: draft.displayName.trim(), revision: profile.revision },
				});
			}
			writeAcknowledged = true;
			if (lifetime.current?.signal.aborted) return;
			await readCanonical();
			if (!lifetime.current?.signal.aborted) setFeedback(t('profile.saved'));
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) {
				const uncertain = writeAcknowledged || !(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400;
				setNeedsVerification(uncertain);
				setError(writeAcknowledged
					? t('profile.unverified')
					: errorMessage(failure, t));
			}
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setSaving(false);
		}
	}

	async function refresh() {
		if (busy.current) return;
		if ((dirty || needsVerification || pictureFile) && !window.confirm(t('profile.confirmDiscard'))) return;
		busy.current = true;
		setSaving(true);
		setError('');
		setFeedback('');
		try {
			await readCanonical();
			if (!lifetime.current?.signal.aborted) setFeedback(t('profile.loaded'));
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) setError(errorMessage(failure, t));
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setSaving(false);
		}
	}

	return <div className="jt-profile-layout">
		<DraftNavigationGuard active={dirty || needsVerification || saving || pictureFile !== null} />
		<aside className="jt-panel jt-profile-card" aria-label={t('profile.statusLabel')}>
			<Avatar name={profile.displayName} src={profile.pictureUrl} />
			<h2>{profile.displayName}</h2>
			<TeamRoleBadge role={profile.teamRole} />
			<p>{profile.roleTitle || t('profile.noRole')}</p>
			<StatusBadge status={profile.status} />
			<p className="jt-small">{t('profile.approvalHelp')}</p>
			{canUploadPictures && <div className="jt-picture-controls">
				<p id="jt-picture-help" className="jt-help">{t('picture.help')}</p>
				{dirty && <p className="jt-help">{t('picture.saveFirst')}</p>}
				<fieldset className="jt-fieldset" disabled={saving || needsVerification || dirty}>
					<legend className="jt-sr-only">{t('picture.title')}</legend>
					<label htmlFor="jt-picture">{t('picture.title')}</label>
					<input ref={pictureInput} id="jt-picture" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="jt-picture-help" onChange={(event) => {
						const file = event.target.files?.[0] ?? null;
						setError('');
						if (file && (file.size > 5 * 1024 * 1024 || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
							setError(t('picture.invalid'));
							event.target.value = '';
							setPictureFile(null);
						} else setPictureFile(file);
					}} />
					<div className="jt-picture-actions">
						<button className="jt-button jt-button--secondary" type="button" disabled={!pictureFile} onClick={() => void save(undefined, 'upload')}>{t('picture.upload')}</button>
						{pictureFile && <button className="jt-button jt-button--quiet" type="button" onClick={() => { setPictureFile(null); if (pictureInput.current) pictureInput.current.value = ''; }}>{t('common.cancel')}</button>}
						{profile.pictureUrl && !pictureFile && <button className="jt-button jt-button--secondary" type="button" onClick={() => void save(undefined, 'remove')}>{t('picture.remove')}</button>}
					</div>
				</fieldset>
			</div>}
		</aside>
		<section className="jt-panel jt-profile-form-panel" aria-labelledby="profile-form-title">
			<h2 id="profile-form-title">{t('profile.details')}</h2>
			<p className="jt-form-intro">{t('profile.intro')}</p>
			{error && <Notice error><p>{error}</p></Notice>}
			{feedback && <Notice>{feedback}</Notice>}
			<form onSubmit={(event) => void save(event)}>
				<fieldset disabled={saving || pictureFile !== null} className="jt-fieldset">
					<legend className="jt-sr-only">{t('profile.editLegend')}</legend>
					<div className="jt-field"><label htmlFor="jt-display-name">{t('profile.name')}</label><input id="jt-display-name" name="displayName" autoComplete="name" required value={draft.displayName} onChange={(event) => setDraft({ ...draft, displayName: event.target.value })} aria-describedby="jt-name-help" /><p id="jt-name-help" className="jt-help">{t('profile.nameHelp')}</p></div>
					<div className="jt-field"><label htmlFor="jt-role-title">{t('profile.role')}</label><input id="jt-role-title" name="roleTitle" autoComplete="organization-title" value={draft.roleTitle} onChange={(event) => setDraft({ ...draft, roleTitle: event.target.value })} aria-describedby="jt-role-help" /><p id="jt-role-help" className="jt-help">{t('profile.roleHelp')}</p></div>
					<div className="jt-field"><label htmlFor="jt-bio">{t('profile.bio')}</label><textarea id="jt-bio" name="bio" rows={5} value={draft.bio} onChange={(event) => setDraft({ ...draft, bio: event.target.value })} aria-describedby="jt-bio-help" /><p id="jt-bio-help" className="jt-help">{t('profile.bioHelp', { count: number(codePointLength(draft.bio)), max: number(profileLimits.bio) })}</p></div>
				</fieldset>
				<div className="jt-form-actions"><button className="jt-button" type="submit" disabled={saving || needsVerification || !dirty || pictureFile !== null}><Save size={17} aria-hidden="true" />{saving ? t('profile.saving') : t('profile.save')}</button><span className="jt-small jt-muted">{dirty || pictureFile ? t('profile.dirty') : t('profile.clean')}</span></div>
			</form>
			{needsVerification && <div className="jt-reconcile"><p className="jt-small">{t('profile.verifyHelp')}</p><button className="jt-button jt-button--secondary" type="button" onClick={() => void refresh()} disabled={saving}>{t('profile.loadServer')}</button></div>}
		</section>
	</div>;
}

function ProfileResource({ api, endpoint, editable = false, canUploadPictures = false }: { api: Api; endpoint: string; editable?: boolean; canUploadPictures?: boolean }) {
	const { t } = useI18n();
	const profile = useResource<ProfileData>(api, endpoint);
	return <>
		<PageHeading title={editable ? t('team.editProfile') : t('app.profile')} description={editable ? t('profile.description') : t('profile.readOnlyHelp')} />
		{editable && <Link className="jt-text-link" to="/team">{t('profile.backToTeam')}</Link>}
		{profile.loading && <Loading />}
		{profile.error && <Notice error><p>{profile.error}</p><Retry onClick={() => void profile.reload().catch(() => {})} disabled={profile.loading} /></Notice>}
		{profile.data && (editable
			? <ProfileEditor key={endpoint} api={api} initial={profile.data} endpoint={endpoint} canUploadPictures={canUploadPictures} />
			: <section className="jt-panel" aria-label={t('profile.details')}>
				<Avatar name={profile.data.displayName} src={profile.data.pictureUrl} />
				<h2>{profile.data.displayName}</h2>
				<TeamRoleBadge role={profile.data.teamRole} /> <StatusBadge status={profile.data.status} />
				<dl className="jt-review-fields"><dt>{t('profile.role')}</dt><dd>{profile.data.roleTitle || t('team.noRole')}</dd><dt>{t('profile.bio')}</dt><dd>{profile.data.bio || t('team.noBio')}</dd></dl>
			</section>)}
	</>;
}

export function ManagedProfile({ api, session }: { api: Api; session: Session }) {
	const { t } = useI18n();
	const { userId = '' } = useParams();
	// Fail closed in the UI as well as on the server: nobody may edit themselves.
	if (!session.capabilities.editTeam || !/^[1-9]\d*$/.test(userId) || Number(userId) === session.user.id) {
		return <Notice error>{t('profile.editDenied')} <Link to="/team">{t('profile.backToTeam')}</Link></Notice>;
	}
	return <ProfileResource key={userId} api={api} endpoint={`team/${userId}/profile`} editable canUploadPictures={session.capabilities.uploadPictures} />;
}

export default function Profile({ api }: { api: Api }) {
	return <ProfileResource api={api} endpoint="me/profile" />;
}
