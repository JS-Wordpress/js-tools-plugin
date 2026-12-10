import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Link, useParams } from 'react-router';
import { ArrowLeft, Check, Info, Palette, RefreshCw, Save, Trash2, Upload, UserRound, X } from 'lucide-react';
import { Api, ApiError, errorMessage } from '../api';
import { Avatar, Loading, Notice, PageHeading, Retry, StatusBadge, TeamRoleBadge } from '../components';
import type { PaletteColor, PictureStyle, Profile as ProfileData, Session } from '../types';
import { useLifetime, useResource } from '../useResource';
import { useI18n } from '../i18n';
import { codePointLength, profileLimits, profileWithinLimits } from '../profile-fields';
import { DraftNavigationGuard } from '../DraftNavigationGuard';

type Draft = Pick<ProfileData, 'displayName' | 'bio'>;
function editable(profile: ProfileData): Draft {
	return { displayName: profile.displayName, bio: profile.bio };
}

function ProfileEditor({ api, initial, endpoint, canUploadPictures, colors }: { api: Api; initial: ProfileData; endpoint: string; canUploadPictures: boolean; colors: PaletteColor[] }) {
	const { t, number } = useI18n();
	const [profile, setProfile] = useState(initial);
	const [draft, setDraft] = useState<Draft>(() => editable(initial));
	const [saving, setSaving] = useState(false);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [needsVerification, setNeedsVerification] = useState(false);
	const [pictureFile, setPictureFile] = useState<File | null>(null);
	const [pictureStyle, setPictureStyle] = useState<PictureStyle>(initial.pictureStyle ?? 'circle');
	const [cardColor, setCardColor] = useState(initial.cardColor ?? '');
	const [filePreview, setFilePreview] = useState<string | null>(null);
	const pictureInput = useRef<HTMLInputElement>(null);
	const busy = useRef(false);
	const lifetime = useLifetime();
	const dirty = draft.displayName !== profile.displayName || draft.bio !== profile.bio;
	const appearanceDirty = pictureStyle !== (profile.pictureStyle ?? 'circle') || cardColor !== (profile.cardColor ?? '');
	const selectedColor = colors.find(color => color.slug === cardColor);
	const preview = filePreview ?? profile.pictureUrl;
	useEffect(() => {
		if (!pictureFile) { setFilePreview(null); return; }
		const url = URL.createObjectURL(pictureFile);
		setFilePreview(url);
		return () => URL.revokeObjectURL(url);
	}, [pictureFile]);

	function discardAppearance() {
		setPictureStyle(profile.pictureStyle ?? 'circle');
		setCardColor(profile.cardColor ?? '');
		setPictureFile(null);
		if (pictureInput.current) pictureInput.current.value = '';
	}

	async function readCanonical() {
		const canonical = await api.request<ProfileData>(endpoint, { signal: lifetime.current?.signal });
		if (!lifetime.current?.signal.aborted) {
			setProfile(canonical);
			setDraft(editable(canonical));
			setNeedsVerification(false);
			setPictureFile(null);
			setPictureStyle(canonical.pictureStyle ?? 'circle');
			setCardColor(canonical.cardColor ?? '');
			if (pictureInput.current) pictureInput.current.value = '';
		}
	}

	async function save(event?: FormEvent<HTMLFormElement>, pictureAction?: 'upload' | 'remove' | 'appearance') {
		event?.preventDefault();
		if (busy.current || needsVerification) return;
		if (pictureAction && (dirty || (pictureAction !== 'appearance' && !canUploadPictures) || (pictureAction === 'upload' && !pictureFile))) return;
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
				const path = `team/${profile.userId}/picture`;
				if (pictureAction === 'upload') {
					const body = new FormData();
					body.set('revision', String(profile.revision));
					body.set('pictureStyle', pictureStyle);
					body.set('cardColor', cardColor);
					if (pictureFile) body.set('picture', pictureFile);
					await api.request(path, { method: 'POST', body });
				} else {
					await api.request(path, pictureAction === 'appearance'
						? { method: 'PATCH', body: { revision: profile.revision, pictureStyle, cardColor } }
						: { method: 'DELETE', body: { revision: profile.revision } });
				}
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
		if ((dirty || appearanceDirty || needsVerification || pictureFile) && !window.confirm(t('profile.confirmDiscard'))) return;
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

	return <>
		<DraftNavigationGuard active={dirty || appearanceDirty || needsVerification || saving || pictureFile !== null} />
		{error && <Notice error><p>{error}</p></Notice>}
		{feedback && <Notice>{feedback}</Notice>}
		<div className="jt-profile-layout">
		<aside className="jt-panel jt-profile-card" aria-label={t('profile.statusLabel')} style={{ borderTopColor: selectedColor?.color }}>
			{pictureStyle === 'portrait' && preview ? <img className="jt-profile-portrait" src={preview} alt="" /> : <Avatar name={profile.displayName} src={preview} />}
			<h2>{profile.displayName}</h2>
			<div><TeamRoleBadge role={profile.teamRole} /> <StatusBadge status={profile.status} /></div>
			<details className="jt-disclosure"><summary><Info size={15} aria-hidden="true" /> {t('profile.statusLabel')}</summary><p>{t('profile.approvalHelp')}</p><p>{t('profile.intro')}</p></details>
		</aside>
		<section className="jt-panel jt-profile-form-panel" aria-labelledby="profile-form-title">
			<h2 id="profile-form-title" className="jt-section-heading jt-person"><UserRound size={20} aria-hidden="true" />{t('profile.details')}</h2>

			<form onSubmit={(event) => void save(event)}>
				<fieldset disabled={saving || pictureFile !== null || appearanceDirty} className="jt-fieldset">
					<legend className="jt-sr-only">{t('profile.editLegend')}</legend>
					<div className="jt-field"><label htmlFor="jt-display-name">{t('profile.name')}</label><input id="jt-display-name" name="displayName" autoComplete="name" required value={draft.displayName} onChange={(event) => setDraft({ ...draft, displayName: event.target.value })} aria-describedby="jt-name-help" /><p id="jt-name-help" className="jt-help">{t('profile.nameHelp')}</p></div>

					<div className="jt-field"><label htmlFor="jt-bio">{t('profile.bio')}</label><textarea id="jt-bio" name="bio" rows={5} value={draft.bio} onChange={(event) => setDraft({ ...draft, bio: event.target.value })} aria-describedby="jt-bio-help" /><p id="jt-bio-help" className="jt-help">{t('profile.bioHelp', { count: number(codePointLength(draft.bio)), max: number(profileLimits.bio) })}</p></div>
				</fieldset>
			<div className="jt-picture-controls">
				<h3 className="jt-person"><Palette size={18} aria-hidden="true" />{t('card.appearance')}</h3>
				{dirty && <p className="jt-help">{t('picture.saveFirst')}</p>}
				<fieldset className="jt-fieldset" disabled={saving || needsVerification || dirty}>
					<legend className="jt-sr-only">{t('card.appearance')}</legend>
					<fieldset className="jt-style-options"><legend>{t('card.style')}</legend>{(['circle', 'portrait'] as const).map(style => <label key={style}>
						<input type="radio" name="pictureStyle" value={style} checked={pictureStyle === style} onChange={() => setPictureStyle(style)} />
						<span className={`jt-style-icon jt-style-icon--${style}`} aria-hidden="true"><span /></span>
						<span>{t(style === 'portrait' ? 'card.portrait' : 'card.circle')}</span>
					</label>)}</fieldset>
					<div className="jt-field"><label htmlFor="jt-card-color">{t('card.color')}</label><div className="jt-color-picker">
						<span className="jt-color-swatch" aria-hidden="true" style={{ backgroundColor: selectedColor?.color }} />
						<select id="jt-card-color" value={cardColor} onChange={event => setCardColor(event.target.value)} aria-describedby="jt-color-help">
							<option value="">{t('card.defaultColor')}</option>
							{cardColor && !selectedColor && <option value={cardColor}>{t('card.unavailableColor')}</option>}
							{colors.map(color => <option key={color.slug} value={color.slug}>{color.name}</option>)}
						</select>
					</div><details className="jt-disclosure"><summary>{t('card.color')}</summary><p id="jt-color-help">{t('card.colorHelp')}</p></details></div>
					{canUploadPictures && <>
					<p id="jt-picture-help" className="jt-help">{t('picture.help')}</p>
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
					</>}
					<div className="jt-picture-actions">
						<button className="jt-button jt-button--secondary" type="button" disabled={!pictureFile && !appearanceDirty} onClick={() => void save(undefined, pictureFile ? 'upload' : 'appearance')}>{pictureFile ? <Upload size={16} aria-hidden="true" /> : <Save size={16} aria-hidden="true" />}{pictureFile ? t('picture.upload') : t('card.save')}</button>
						{(pictureFile || appearanceDirty) && <button className="jt-button jt-button--secondary" type="button" onClick={discardAppearance}><X size={16} aria-hidden="true" />{t('common.cancel')}</button>}
						{canUploadPictures && profile.pictureUrl && !pictureFile && !appearanceDirty && <button className="jt-button jt-button--secondary" type="button" onClick={() => void save(undefined, 'remove')}><Trash2 size={16} aria-hidden="true" />{t('picture.remove')}</button>}
					</div>
				</fieldset>
			</div>
				<div className="jt-form-actions"><button className="jt-button" type="submit" disabled={saving || needsVerification || !dirty || pictureFile !== null || appearanceDirty}><Save size={17} aria-hidden="true" />{saving ? t('profile.saving') : t('profile.save')}</button><span className="jt-badge jt-badge--role">{dirty || pictureFile || appearanceDirty ? <><span className="jt-status-dot" aria-hidden="true" />{t('profile.dirty')}</> : <><Check size={14} aria-hidden="true" />{t('profile.clean')}</>}</span></div>
			</form>
			{needsVerification && <div className="jt-reconcile"><p className="jt-small">{t('profile.verifyHelp')}</p><button className="jt-button jt-button--secondary" type="button" onClick={() => void refresh()} disabled={saving}><RefreshCw size={16} aria-hidden="true" />{t('profile.loadServer')}</button></div>}
		</section>
	</div></>;
}

function ProfileResource({ api, endpoint, editable = false, canUploadPictures = false, colors = [] }: { api: Api; endpoint: string; editable?: boolean; canUploadPictures?: boolean; colors?: PaletteColor[] }) {
	const { t } = useI18n();
	const profile = useResource<ProfileData>(api, endpoint);
	return <>
		<PageHeading title={editable ? t('team.editProfile') : t('app.profile')} action={editable ? <Link className="jt-button jt-button--secondary" to="/team"><ArrowLeft size={16} aria-hidden="true" />{t('profile.backToTeam')}</Link> : undefined} />
		{profile.loading && <Loading />}
		{profile.error && <Notice error><p>{profile.error}</p><Retry onClick={() => void profile.reload().catch(() => {})} disabled={profile.loading} /></Notice>}
		{profile.data && (editable
			? <ProfileEditor key={endpoint} api={api} initial={profile.data} endpoint={endpoint} canUploadPictures={canUploadPictures} colors={colors} />
			: <div className="jt-profile-layout">
				<section className="jt-panel jt-profile-card" aria-label={t('profile.details')}>
					{profile.data.pictureStyle === 'portrait' && profile.data.pictureUrl ? <img className="jt-profile-portrait" src={profile.data.pictureUrl} alt="" /> : <Avatar name={profile.data.displayName} src={profile.data.pictureUrl} />}
					<h2>{profile.data.displayName}</h2>
					<div><TeamRoleBadge role={profile.data.teamRole} /> <StatusBadge status={profile.data.status} /></div>
					<details className="jt-disclosure"><summary><Info size={15} aria-hidden="true" /> {t('profile.editLegend')}</summary><p>{t('profile.readOnlyHelp')}</p><p>{t('profile.approvalHelp')}</p></details>
				</section>
				<section className="jt-panel" aria-labelledby="profile-bio-title"><h2 id="profile-bio-title" className="jt-person"><UserRound size={20} aria-hidden="true" />{t('profile.bio')}</h2><dl className="jt-review-fields"><dt className="jt-sr-only">{t('profile.bio')}</dt><dd>{profile.data.bio || t('team.noBio')}</dd></dl></section>
			</div>)}
	</>;
}

export function ManagedProfile({ api, session }: { api: Api; session: Session }) {
	const { t } = useI18n();
	const { userId = '' } = useParams();
	// Fail closed in the UI as well as on the server: nobody may edit themselves.
	if (!session.capabilities.editTeam || !/^[1-9]\d*$/.test(userId) || Number(userId) === session.user.id) {
		return <Notice error>{t('profile.editDenied')} <Link to="/team">{t('profile.backToTeam')}</Link></Notice>;
	}
	return <ProfileResource key={userId} api={api} endpoint={`team/${userId}/profile`} editable canUploadPictures={session.capabilities.uploadPictures} colors={session.site.colors ?? []} />;
}

export default function Profile({ api }: { api: Api }) {
	return <ProfileResource api={api} endpoint="me/profile" />;
}
