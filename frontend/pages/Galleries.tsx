import {useCallback, useEffect, useRef, useState} from 'react';
import type {DragEvent} from 'react';
import {Link, useBeforeUnload, useBlocker, useLocation, useNavigate} from 'react-router';
import {ArrowLeft, Check, CheckCheck, ChevronRight, CircleCheck, CircleX, Clock, CloudUpload, CopyCheck, ImageUp, Images, Info, KeyRound, ListX, LoaderCircle, LockKeyhole, Maximize2, Plus, RefreshCw, RotateCcw, Save, ShieldAlert, Star, Trash2, X} from 'lucide-react';
import {Api, ApiError, errorMessage, safeHref} from '../api';
import {Loading, Notice, Retry} from '../components';
import {Dialog} from '../Dialog';
import {useI18n} from '../i18n';
import type {MessageKey} from '../i18n';
import type {Session} from '../types';
import {useLifetime, useResource} from '../useResource';
import {GALLERY_TITLE_LIMIT, PASSWORD_MAX, PASSWORD_MIN, PHOTOS_PER_PAGE, editableGallery, mergePhotos, passwordProblem, storageAccepts, validGalleryDraft} from '../gallery-types';
import type {Gallery, GalleryDraft, GalleryPhoto, GalleryPhotosPage, GalleryStorage, GalleryUploadResult} from '../gallery-types';
import {createItems, fileProblem, isUploading, nextUploads, readTakenAt, resizeForUpload, sha256Hex, uploadOutcome, uploadReducer, uploadSummary} from '../gallery-upload';
import type {UploadAction, UploadItem, UploadState} from '../gallery-upload';
import '../galleries.css';

const DELETE_BATCH = 200;
const storageTitles: Partial<Record<string, MessageKey>> = {exposed: 'gallery.storage.exposed', unverified: 'gallery.storage.unverified', unwritable: 'gallery.storage.unwritable'};
const stateIcons: Record<UploadState, typeof Clock> = {waiting: Clock, preparing: LoaderCircle, uploading: LoaderCircle, done: CircleCheck, skipped: CopyCheck, failed: CircleX};

export default function Galleries({api, session}: {api: Api; session: Session}) {
	const location = useLocation();
	return <GalleriesRoute key={location.pathname} api={api} session={session} />;
}

function GalleriesRoute({api, session}: {api: Api; session: Session}) {
	const {t} = useI18n();
	const {pathname} = useLocation();
	if (!session.capabilities.manageGalleries) return <Notice error>{t('gallery.denied')}</Notice>;
	if (/^\/galleries\/?$/.test(pathname)) return <GalleryList api={api} />;
	if (/^\/galleries\/new\/?$/.test(pathname)) return <GalleryEditor api={api} initial={null} />;
	const match = /^\/galleries\/([1-9]\d*)\/?$/.exec(pathname);
	const id = match ? Number(match[1]) : NaN;
	if (!Number.isSafeInteger(id)) return <Notice error>{t('gallery.notFound')}</Notice>;
	return <ExistingGallery api={api} id={id} />;
}

function useFormatDate() {
	const {language} = useI18n();
	return (date: string) => /^\d{4}-\d{2}-\d{2}$/.test(date) ? new Date(`${date}T12:00:00Z`).toLocaleDateString(language, {day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC'}) : date;
}

function PhotoCount({count}: {count: number}) {
	const {t, number} = useI18n();
	return <>{t(count === 1 ? 'gallery.photosOne' : 'gallery.photosMany', {count: number(count)})}</>;
}

function GalleryBadges({gallery}: {gallery: Pick<Gallery, 'status' | 'hasPassword'>}) {
	const {t} = useI18n();
	return <span className="jt-gallery-badges">
		<span className={`jt-badge jt-gallery-status--${gallery.status}`}>{t(gallery.status === 'published' ? 'gallery.published' : 'gallery.draft')}</span>
		<span className={`jt-badge ${gallery.hasPassword ? 'jt-gallery-password--set' : 'jt-gallery-password--missing'}`}><LockKeyhole size={13} aria-hidden="true" />{t(gallery.hasPassword ? 'gallery.passwordSet' : 'gallery.passwordMissing')}</span>
	</span>;
}

function GalleryCover({url}: {url: string | null}) {
	const src = url ? safeHref(url) : undefined;
	return src ? <img className="jt-gallery-row-cover" src={src} alt="" loading="lazy" decoding="async" /> : <span className="jt-feature-icon" aria-hidden="true"><Images size={20} /></span>;
}

/** Storage self-check; uploads are only possible for private or protected storage. */
function useStorage(api: Api) {
	const {t} = useI18n();
	const resource = useResource<GalleryStorage>(api, 'galleries/storage');
	const lifetime = useLifetime();
	const [fresh, setFresh] = useState<GalleryStorage | null>(null);
	const [checking, setChecking] = useState(false);
	const [checkError, setCheckError] = useState('');
	async function recheck() {
		if (checking) return;
		setChecking(true); setCheckError('');
		try {
			const result = await api.request<GalleryStorage>('galleries/storage', {query: {refresh: '1'}, signal: lifetime.current?.signal});
			if (!lifetime.current?.signal.aborted) setFresh(result);
		} catch (failure) { if (!lifetime.current?.signal.aborted) setCheckError(errorMessage(failure, t)); }
		finally { if (!lifetime.current?.signal.aborted) setChecking(false); }
	}
	return {storage: fresh ?? resource.data, loading: resource.loading, error: checkError || resource.error, checking, recheck, reload: resource.reload};
}

function StorageBanner({state}: {state: ReturnType<typeof useStorage>}) {
	const {t} = useI18n();
	const {storage} = state;
	if (state.loading) return null;
	if (!storage) return <Notice error><p>{state.error}</p><Retry onClick={() => void state.reload().catch(() => {})} /></Notice>;
	if (storageAccepts(storage)) return state.error ? <Notice error>{state.error}</Notice> : null;
	return <section className="jt-panel jt-gallery-storage" role="alert">
		<ShieldAlert size={22} aria-hidden="true" />
		<div>
			<h2>{t(storageTitles[storage.status] ?? 'gallery.storage.unverified')}</h2>
			<p>{t('gallery.storageBlocked')}</p>
			{state.error && <p className="jt-gallery-error">{state.error}</p>}
			<details><summary><Info size={15} aria-hidden="true" />{t('common.help')}</summary><p>{t('gallery.storageHelp')}</p></details>
			<button type="button" className="jt-button jt-button--secondary" disabled={state.checking} onClick={() => void state.recheck()}><RefreshCw size={16} aria-hidden="true" />{t(state.checking ? 'gallery.checking' : 'gallery.checkStorage')}</button>
		</div>
	</section>;
}

function GalleryList({api}: {api: Api}) {
	const {t, number} = useI18n();
	const formatDate = useFormatDate();
	const list = useResource<Gallery[]>(api, 'galleries');
	const storage = useStorage(api);
	const galleries = list.data ?? [];
	return <div className="jt-gallery">
		<header className="jt-page-heading"><div><h1>{t('gallery.title')}</h1>{list.data && <p>{t(galleries.length === 1 ? 'gallery.galleriesOne' : 'gallery.galleriesMany', {count: number(galleries.length)})}</p>}</div><Link className="jt-button" to="/galleries/new"><Plus size={18} aria-hidden="true" />{t('gallery.create')}</Link></header>
		<StorageBanner state={storage} />
		{list.loading ? <Loading /> : list.error || !list.data ? <Notice error><p>{list.error}</p><Retry onClick={() => void list.reload().catch(() => {})} /></Notice>
			: !galleries.length ? <section className="jt-panel jt-quiet-empty"><Images size={30} aria-hidden="true" /><h2>{t('gallery.empty')}</h2><Link className="jt-button" to="/galleries/new"><Plus size={17} aria-hidden="true" />{t('gallery.create')}</Link></section>
			: <ul className="jt-panel jt-gallery-list">{galleries.map(gallery => <li key={gallery.id}><Link className="jt-gallery-row" to={`/galleries/${gallery.id}`}>
				<GalleryCover url={gallery.coverUrl} />
				<span className="jt-gallery-row-main"><strong>{gallery.title}</strong><span className="jt-muted"><time dateTime={gallery.date}>{formatDate(gallery.date)}</time> · <PhotoCount count={gallery.photoCount} /></span></span>
				<GalleryBadges gallery={gallery} />
				<ChevronRight className="jt-gallery-row-chevron" size={18} aria-hidden="true" />
			</Link></li>)}</ul>}
	</div>;
}

function ExistingGallery({api, id}: {api: Api; id: number}) {
	const {t} = useI18n();
	const resource = useResource<Gallery>(api, `galleries/${id}`);
	if (resource.loading) return <Loading />;
	if (resource.error || !resource.data) return <Notice error><p>{resource.error}</p><Retry onClick={() => void resource.reload().catch(() => {})} /><Link className="jt-text-link" to="/galleries">{t('gallery.back')}</Link></Notice>;
	return <GalleryEditor api={api} initial={resource.data} />;
}

function GalleryGuard({active, working, bypass, message}: {active: boolean; working: boolean; bypass: {current: boolean}; message: MessageKey}) {
	const {t} = useI18n();
	const blocker = useBlocker(({currentLocation, nextLocation}) => !bypass.current && active && currentLocation.pathname !== nextLocation.pathname);
	useBeforeUnload(useCallback(event => { if (active && !bypass.current) { event.preventDefault(); event.returnValue = ''; } }, [active, bypass]));
	if (blocker.state !== 'blocked') return null;
	return <Dialog title={t('gallery.leaveTitle')} onCancel={() => blocker.reset()}><p>{t(message)}</p><div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => blocker.reset()}>{t('gallery.stay')}</button><button type="button" className="jt-button" disabled={working} onClick={() => blocker.proceed()}>{t('gallery.leave')}</button></div></Dialog>;
}

function GalleryEditor({api, initial}: {api: Api; initial: Gallery | null}) {
	const {t, number} = useI18n();
	const navigate = useNavigate();
	const lifetime = useLifetime();
	const busy = useRef(false);
	const bypass = useRef(false);
	const [baseline, setBaseline] = useState(initial);
	const [draft, setDraft] = useState<GalleryDraft>(() => initial ? editableGallery(initial) : {title: '', date: new Date().toLocaleDateString('en-CA'), status: 'draft'});
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [canonical, setCanonical] = useState<Gallery | null>(null);
	const [review, setReview] = useState<Gallery[] | null>(null);
	const [gone, setGone] = useState(false);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [dialog, setDialog] = useState<'password' | 'delete' | null>(null);
	const [dialogError, setDialogError] = useState('');
	const [uploadsActive, setUploadsActive] = useState(false);
	const knownId = baseline?.id ?? null;
	const hasPassword = baseline?.hasPassword ?? false;
	const dirty = !baseline || JSON.stringify(draft) !== JSON.stringify(editableGallery(baseline));
	const locked = working || uncertain || gone;
	const valid = validGalleryDraft(draft, hasPassword);
	const signal = () => lifetime.current?.signal;
	const alive = () => !lifetime.current?.signal.aborted;

	function readGallery(id: number) { return api.request<Gallery>(`galleries/${id}`, {signal: signal()}); }
	function accept(gallery: Gallery) {
		setBaseline(gallery); setDraft(editableGallery(gallery)); setUncertain(false); setCanonical(null); setReview(null); setError('');
	}
	/** Password changes do not touch title/date/status, so a dirty draft is kept on the new revision. */
	function rebase(gallery: Gallery) {
		if (!dirty) setDraft(editableGallery(gallery));
		setBaseline(gallery);
	}
	function uncertainFailure(failure: unknown, acknowledged: boolean) {
		return acknowledged || !(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400;
	}
	function failureMessage(failure: unknown) { return failure instanceof ApiError && failure.status === 409 ? t('gallery.conflict') : errorMessage(failure, t); }
	function change(next: GalleryDraft) { if (!busy.current && !locked) { setDraft(next); setFeedback(''); } }
	function leaveTo(path: string) { bypass.current = true; navigate(path, {replace: true}); }

	async function save() {
		if (busy.current || locked || !dirty || !valid) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		let acknowledged = false;
		try {
			const body = {...editableGallery({...draft, title: draft.title.trim()}), ...(baseline ? {revision: baseline.revision} : {})};
			const response = await api.request<Gallery>(knownId ? `galleries/${knownId}` : 'galleries', {method: knownId ? 'PUT' : 'POST', body, signal: signal()});
			acknowledged = true;
			if (!alive()) return;
			if (!Number.isSafeInteger(response?.id) || response.id <= 0) throw new Error('badResponse');
			// A new gallery continues on its own route, which performs the canonical read.
			if (!knownId) { leaveTo(`/galleries/${response.id}`); return; }
			const current = await readGallery(response.id);
			if (alive()) { accept(current); setFeedback(t('gallery.saved')); }
		} catch (failure) {
			if (alive()) { setUncertain(uncertainFailure(failure, acknowledged)); setError(failureMessage(failure)); }
		} finally { busy.current = false; if (alive()) setWorking(false); }
	}
	async function recover() {
		if (busy.current) return;
		busy.current = true; setWorking(true); setError(''); setCanonical(null); setReview(null);
		try {
			if (knownId) {
				try {
					const current = await readGallery(knownId);
					if (alive()) setCanonical(current);
				} catch (failure) {
					if (failure instanceof ApiError && failure.status === 404) { if (alive()) { setGone(true); setUncertain(false); } } else throw failure;
				}
			} else {
				const list = await api.request<Gallery[]>('galleries', {signal: signal()});
				if (alive()) setReview(list);
			}
		} catch (failure) { if (alive()) setError(failureMessage(failure)); }
		finally { busy.current = false; if (alive()) setWorking(false); }
	}
	async function setPassword(password: string) {
		if (busy.current || locked || !baseline) return;
		busy.current = true; setWorking(true); setDialogError(''); setFeedback('');
		let acknowledged = false;
		try {
			await api.request<Gallery>(`galleries/${baseline.id}/password`, {method: 'PUT', body: {password, revision: baseline.revision}, signal: signal()});
			acknowledged = true;
			if (!alive()) return;
			const current = await readGallery(baseline.id);
			if (alive()) { rebase(current); setDialog(null); setFeedback(t('gallery.passwordSaved')); }
		} catch (failure) {
			if (!alive()) return;
			if (uncertainFailure(failure, acknowledged)) { setDialog(null); setUncertain(true); setError(`${t('gallery.passwordUncertain')} ${failureMessage(failure)}`); }
			else setDialogError(failureMessage(failure));
		} finally { busy.current = false; if (alive()) setWorking(false); }
	}
	/** Same uncertainty rules as the password: the cover is a revisioned write on the gallery row. */
	async function setCover(photoId: number | null) {
		if (busy.current || locked || !baseline) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		let acknowledged = false;
		try {
			await api.request<Gallery>(`galleries/${baseline.id}/cover`, {method: 'PUT', body: {photoId, revision: baseline.revision}, signal: signal()});
			acknowledged = true;
			if (!alive()) return;
			const current = await readGallery(baseline.id);
			if (alive()) { rebase(current); setFeedback(t(photoId === null ? 'gallery.coverRemoved' : 'gallery.coverSaved')); }
		} catch (failure) {
			if (!alive()) return;
			if (uncertainFailure(failure, acknowledged)) { setUncertain(true); setError(`${t('gallery.coverUncertain')} ${failureMessage(failure)}`); }
			else setError(failureMessage(failure));
		} finally { busy.current = false; if (alive()) setWorking(false); }
	}
	async function deleteGallery() {
		if (busy.current || locked || uploadsActive || !baseline) return;
		busy.current = true; setWorking(true); setDialogError('');
		try {
			await api.request<{deleted: true}>(`galleries/${baseline.id}`, {method: 'DELETE', query: {revision: String(baseline.revision)}, signal: signal()});
			if (alive()) leaveTo('/galleries');
		} catch (failure) {
			if (!alive()) return;
			if (failure instanceof ApiError && failure.status === 404) { leaveTo('/galleries'); return; }
			if (uncertainFailure(failure, false)) { setDialog(null); setUncertain(true); setError(`${t('gallery.deleteUncertain')} ${failureMessage(failure)}`); }
			else setDialogError(failureMessage(failure));
		} finally { busy.current = false; if (alive()) setWorking(false); }
	}
	const guardMessage: MessageKey = uploadsActive ? 'gallery.leaveUploading' : working ? 'gallery.working' : uncertain ? 'gallery.uncertain' : 'profile.confirmLeave';
	return <div className="jt-gallery jt-gallery-editor">
		<GalleryGuard active={(dirty && !gone) || working || uncertain || uploadsActive} working={working} bypass={bypass} message={guardMessage} />
		<header className="jt-page-heading"><div><Link className="jt-gallery-back" to="/galleries"><ArrowLeft size={16} aria-hidden="true" />{t('gallery.title')}</Link><h1>{baseline ? baseline.title : t('gallery.create')}</h1>{baseline && <GalleryBadges gallery={baseline} />}</div></header>
		{error && <Notice error>{error}</Notice>}{feedback && <Notice><Check size={17} aria-hidden="true" />{feedback}</Notice>}
		{gone && <Notice error><p>{t('gallery.gone')}</p><button type="button" className="jt-button jt-button--secondary" onClick={() => leaveTo('/galleries')}>{t('gallery.back')}</button></Notice>}
		{uncertain && <section className="jt-panel jt-gallery-recovery"><h2>{t('gallery.recovery')}</h2><p>{t(knownId ? 'gallery.uncertain' : 'gallery.creationUncertain')}</p><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => void recover()}><RefreshCw size={16} aria-hidden="true" />{t('gallery.readServer')}</button>
			{canonical && <><dl className="jt-gallery-review"><dt>{t('gallery.titleField')}</dt><dd>{canonical.title}</dd><dt>{t('gallery.date')}</dt><dd>{canonical.date}</dd><dt>{t('gallery.status')}</dt><dd><GalleryBadges gallery={canonical} /></dd></dl><div className="jt-form-actions"><button type="button" className="jt-button" disabled={working} onClick={() => { if (!dirty || window.confirm(t('gallery.confirmUseServer'))) accept(canonical); }}>{t('gallery.useServer')}</button><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => { setBaseline(canonical); setCanonical(null); setUncertain(false); setError(''); }}>{t('gallery.keepDraft')}</button></div></>}
			{review && <><h3>{t('gallery.reviewCreated')}</h3>{review.length ? <ul className="jt-gallery-review-list">{review.map(item => <li key={item.id}><button type="button" className="jt-text-link" onClick={() => leaveTo(`/galleries/${item.id}`)}>{item.title} · {item.date}</button></li>)}</ul> : <p className="jt-muted">{t('gallery.empty')}</p>}<button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('gallery.confirmAbandon'))) leaveTo('/galleries'); }}>{t('gallery.abandon')}</button></>}
		</section>}
		<form className="jt-panel jt-gallery-settings" aria-busy={working} onSubmit={event => { event.preventDefault(); void save(); }}>
			<fieldset className="jt-fieldset jt-gallery-fields" disabled={locked}>
				<div className="jt-field jt-gallery-title-field"><label htmlFor="gallery-title">{t('gallery.titleField')}</label><input id="gallery-title" required maxLength={GALLERY_TITLE_LIMIT} autoFocus={!baseline} value={draft.title} onChange={event => change({...draft, title: event.target.value})} /></div>
				<div className="jt-field"><label htmlFor="gallery-date">{t('gallery.date')}</label><input id="gallery-date" type="date" required min="1900-01-01" max="2100-12-31" value={draft.date} onChange={event => change({...draft, date: event.target.value})} /></div>
				<div className="jt-field"><label htmlFor="gallery-status">{t('gallery.status')}</label><select id="gallery-status" value={draft.status} aria-describedby={!hasPassword ? 'gallery-status-help' : undefined} onChange={event => { const status = event.target.value; if (status === 'draft' || status === 'published') change({...draft, status}); }}><option value="draft">{t('gallery.draft')}</option><option value="published" disabled={!hasPassword}>{t('gallery.published')}</option></select>{!hasPassword && <p id="gallery-status-help" className="jt-help">{t('gallery.publishNeedsPassword')}</p>}</div>
			</fieldset>
			{baseline && <div className="jt-gallery-password"><button type="button" className="jt-button jt-button--secondary" disabled={locked} onClick={() => { setDialogError(''); setDialog('password'); }}><LockKeyhole size={16} aria-hidden="true" />{t(hasPassword ? 'gallery.replacePassword' : 'gallery.setPassword')}</button></div>}
			<div className="jt-form-actions"><button type="submit" className="jt-button" disabled={locked || !dirty || !valid}><Save size={17} aria-hidden="true" />{t(working ? 'gallery.working' : knownId ? 'gallery.save' : 'gallery.createSubmit')}</button><span className="jt-small jt-muted" role="status">{baseline ? t(dirty ? 'gallery.dirty' : 'gallery.clean') : ''}</span>{baseline && <span className="jt-small jt-muted">{t('gallery.revision', {revision: number(baseline.revision)})}</span>}</div>
			{!baseline && <details className="jt-gallery-help"><summary><Info size={15} aria-hidden="true" />{t('common.help')}</summary><p>{t('gallery.createHelp')}</p></details>}
		</form>
		{baseline && !gone && <PhotoManager key={baseline.id} api={api} galleryId={baseline.id} coverPhotoId={baseline.coverPhotoId} coverLocked={locked} onCover={photoId => void setCover(photoId)} onUploadsChange={setUploadsActive} />}
		{baseline && !gone && <section className="jt-panel jt-gallery-danger" aria-labelledby="gallery-danger-title"><div><h2 id="gallery-danger-title">{t('gallery.deleteGallery')}</h2><p className="jt-small jt-muted">{t('gallery.deleteGalleryHint')}</p></div><button type="button" className="jt-button jt-gallery-danger-button" disabled={locked || uploadsActive} onClick={() => { setDialogError(''); setDialog('delete'); }}><Trash2 size={16} aria-hidden="true" />{t('gallery.deleteGallery')}</button></section>}
		{dialog === 'password' && <PasswordDialog replacing={hasPassword} working={working} error={dialogError} onSubmit={password => void setPassword(password)} onCancel={() => { if (!busy.current) setDialog(null); }} />}
		{dialog === 'delete' && baseline && <Dialog title={t('gallery.deleteGalleryTitle', {title: baseline.title})} onCancel={() => { if (!busy.current) setDialog(null); }}>
			<p>{t('gallery.deleteGalleryConfirm')}</p>{dialogError && <Notice error>{dialogError}</Notice>}
			<div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus disabled={working} onClick={() => setDialog(null)}>{t('common.cancel')}</button><button type="button" className="jt-button jt-gallery-danger-button" disabled={working} onClick={() => void deleteGallery()}><Trash2 size={16} aria-hidden="true" />{t(working ? 'gallery.deleting' : 'gallery.deleteGallery')}</button></div>
		</Dialog>}
	</div>;
}

function PasswordDialog({replacing, working, error, onSubmit, onCancel}: {replacing: boolean; working: boolean; error: string; onSubmit: (password: string) => void; onCancel: () => void}) {
	const {t, number} = useI18n();
	const [password, setPassword] = useState('');
	const [confirmation, setConfirmation] = useState('');
	const problem = passwordProblem(password, confirmation);
	const showProblem = problem !== null && (problem !== 'mismatch' || confirmation.length > 0) && password.length > 0;
	const problemKey: Record<NonNullable<typeof problem>, MessageKey> = {short: 'gallery.passwordShort', long: 'gallery.passwordLong', mismatch: 'gallery.passwordMismatch'};
	return <Dialog title={t(replacing ? 'gallery.replacePassword' : 'gallery.setPassword')} onCancel={onCancel}>
		<form className="jt-gallery-password-form" onSubmit={event => { event.preventDefault(); if (!problem && !working) onSubmit(password); }}>
			{replacing && <p className="jt-small jt-muted">{t('gallery.replaceHint')}</p>}
			<fieldset className="jt-fieldset" disabled={working}>
				<div className="jt-field"><label htmlFor="gallery-password">{t('gallery.newPassword')}</label><input id="gallery-password" type="password" autoComplete="new-password" required minLength={PASSWORD_MIN} maxLength={PASSWORD_MAX} autoFocus value={password} aria-describedby="gallery-password-help" onChange={event => setPassword(event.target.value)} /><p id="gallery-password-help" className="jt-help">{t('gallery.passwordRule', {min: number(PASSWORD_MIN)})}</p></div>
				<div className="jt-field"><label htmlFor="gallery-password-confirm">{t('gallery.confirmPassword')}</label><input id="gallery-password-confirm" type="password" autoComplete="new-password" required value={confirmation} aria-invalid={showProblem && problem === 'mismatch'} aria-describedby={showProblem ? 'gallery-password-problem' : undefined} onChange={event => setConfirmation(event.target.value)} />{showProblem && problem && <p id="gallery-password-problem" className="jt-help jt-gallery-error" role="alert">{t(problemKey[problem], {min: number(PASSWORD_MIN), max: number(PASSWORD_MAX)})}</p>}</div>
			</fieldset>
			{error && <Notice error>{error}</Notice>}
			<div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={onCancel}><X size={16} aria-hidden="true" />{t('common.cancel')}</button><button type="submit" className="jt-button" disabled={working || problem !== null}><KeyRound size={16} aria-hidden="true" />{t(working ? 'gallery.working' : 'gallery.savePassword')}</button></div>
		</form>
	</Dialog>;
}

function PhotoManager({api, galleryId, coverPhotoId, coverLocked, onCover, onUploadsChange}: {api: Api; galleryId: number; coverPhotoId: number | null; coverLocked: boolean; onCover: (photoId: number | null) => void; onUploadsChange: (active: boolean) => void}) {
	const {t, number} = useI18n();
	const lifetime = useLifetime();
	const storage = useStorage(api);
	const [photos, setPhotos] = useState<GalleryPhoto[]>([]);
	const [photosLoading, setPhotosLoading] = useState(true);
	const [photosError, setPhotosError] = useState('');
	const [selected, setSelected] = useState<ReadonlySet<number>>(new Set());
	const [confirmDelete, setConfirmDelete] = useState(false);
	const [deleting, setDeleting] = useState(false);
	const [deleteError, setDeleteError] = useState('');
	const [queue, setQueue] = useState<UploadItem[]>([]);
	const [dragging, setDragging] = useState(false);
	const queueRef = useRef<UploadItem[]>([]);
	const knownHashes = useRef(new Set<string>());
	const nextId = useRef(1);
	const reading = useRef(0);
	const fileInput = useRef<HTMLInputElement>(null);
	const accepting = Boolean(storage.storage && storageAccepts(storage.storage));
	// Duplicate skipping needs the stored hashes, and a reload must not replace photos uploaded meanwhile.
	const canAdd = accepting && !photosLoading && !photosError && !deleting;
	const maxBytes = storage.storage?.maxUploadBytes ?? 0;
	const summary = uploadSummary(queue);
	const uploading = isUploading(queue);
	const path = `galleries/${galleryId}/photos`;

	useEffect(() => { onUploadsChange(uploading || deleting); }, [uploading, deleting, onUploadsChange]);
	useEffect(() => () => onUploadsChange(false), [onUploadsChange]);

	function showPhotos(list: GalleryPhoto[]) {
		setPhotos(list);
		knownHashes.current = new Set(list.map(photo => photo.sourceHash));
	}
	/** Reads every page: the full hash set lets resumed uploads skip photos already stored. */
	async function loadPhotos() {
		const ticket = ++reading.current;
		const signal = lifetime.current?.signal;
		setPhotosLoading(true); setPhotosError('');
		try {
			let list: GalleryPhoto[] = [];
			for (let page = 1; page <= 100; page++) {
				const result = await api.request<GalleryPhotosPage>(path, {query: {page: String(page), perPage: String(PHOTOS_PER_PAGE)}, signal});
				if (!Array.isArray(result?.photos)) throw new Error('badResponse');
				list = mergePhotos(list, result.photos);
				if (!result.photos.length || list.length >= result.total) break;
			}
			if (!signal?.aborted && ticket === reading.current) { showPhotos(list); setSelected(new Set()); }
		} catch (failure) { if (!signal?.aborted && ticket === reading.current) setPhotosError(errorMessage(failure, t)); }
		finally { if (!signal?.aborted && ticket === reading.current) setPhotosLoading(false); }
	}
	useEffect(() => {
		void loadPhotos();
		// The photo list belongs to this gallery mount; locale renders must not refetch it.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [galleryId]);

	function apply(action: UploadAction) {
		queueRef.current = uploadReducer(queueRef.current, action);
		setQueue(queueRef.current);
	}
	function pump() {
		for (const id of nextUploads(queueRef.current)) {
			apply({type: 'start', id});
			void work(id);
		}
	}
	async function work(id: string) {
		const signal = lifetime.current?.signal;
		const item = queueRef.current.find(entry => entry.id === id);
		if (!item || !signal) return;
		try {
			let hash: string | null = null;
			try { hash = await sha256Hex(item.file); } catch { hash = null; }
			if (signal.aborted) return;
			apply({type: 'hashed', id, hash, known: knownHashes.current});
			if (queueRef.current.find(entry => entry.id === id)?.state !== 'uploading') return;
			const [upload, takenAt] = await Promise.all([resizeForUpload(item.file), readTakenAt(item.file)]);
			if (signal.aborted) return;
			if (fileProblem({name: item.name, type: upload.type || item.file.type, size: upload.size}, maxBytes)) {
				apply({type: 'failed', id, message: t('gallery.fileSize', {max: number(Math.floor(maxBytes / 1048576))}), final: true});
				return;
			}
			const body = new FormData();
			body.append('file', upload, upload === item.file ? item.name : item.name.replace(/\.[^.]*$/, '') + '.jpg');
			if (hash) body.append('sourceHash', hash);
			if (takenAt) body.append('takenAt', takenAt);
			const result = await api.request<GalleryUploadResult>(path, {method: 'POST', body, signal});
			if (signal.aborted) return;
			if (!result?.photo || !Number.isSafeInteger(result.photo.id)) throw new Error('badResponse');
			knownHashes.current.add(result.photo.sourceHash);
			setPhotos(current => mergePhotos(current, [result.photo]));
			apply({type: 'uploaded', id, duplicate: result.duplicate === true});
		} catch (failure) {
			if (signal.aborted) return;
			const status = failure instanceof ApiError ? failure.status : null;
			apply({type: 'failed', id, message: errorMessage(failure, t), final: uploadOutcome(status) === 'final'});
		} finally { if (!signal.aborted) pump(); }
	}
	function addFiles(files: File[]) {
		if (!canAdd || !files.length) return;
		// Size is checked after resizing, so large camera originals stay uploadable.
		const items = createItems(files, Number.POSITIVE_INFINITY, nextId.current);
		nextId.current += items.length;
		queueRef.current = [...queueRef.current, ...items];
		setQueue(queueRef.current);
		pump();
	}
	function retry(id?: string) { apply({type: 'retry', id}); pump(); }
	function drop(event: DragEvent) {
		event.preventDefault(); setDragging(false);
		addFiles(Array.from(event.dataTransfer.files));
	}
	async function deleteSelected() {
		if (deleting || uploading || !selected.size) return;
		const signal = lifetime.current?.signal;
		const ids = [...selected];
		setDeleting(true); setDeleteError('');
		try {
			for (let start = 0; start < ids.length; start += DELETE_BATCH) {
				await api.request<{deleted: number}>(`${path}/delete`, {method: 'POST', body: {ids: ids.slice(start, start + DELETE_BATCH)}, signal});
				if (signal?.aborted) return;
			}
			setConfirmDelete(false);
		} catch (failure) {
			// Earlier batches may already be deleted; show the canonical list instead of repeating.
			if (!signal?.aborted) { setConfirmDelete(false); setDeleteError(`${t('gallery.deletePhotosUncertain')} ${errorMessage(failure, t)}`); }
		} finally {
			if (!signal?.aborted) { setDeleting(false); void loadPhotos(); }
		}
	}
	function toggle(id: number) {
		setSelected(current => { const next = new Set(current); if (!next.delete(id)) next.add(id); return next; });
	}
	function fileError(item: UploadItem) {
		if (!item.error) return '';
		if (item.error.code === 'type') return t('gallery.fileType');
		if (item.error.code === 'size') return t('gallery.fileSize', {max: number(Math.floor(maxBytes / 1048576))});
		return item.error.message;
	}
	const stateKey: Record<UploadState, MessageKey> = {waiting: 'gallery.state.waiting', preparing: 'gallery.state.preparing', uploading: 'gallery.state.uploading', done: 'gallery.state.done', skipped: 'gallery.state.skipped', failed: 'gallery.state.failed'};
	const selectionLocked = deleting || uploading;

	return <>
		<StorageBanner state={storage} />
		<section className="jt-panel jt-gallery-upload" aria-labelledby="gallery-upload-title">
			<div className="jt-gallery-heading"><h2 id="gallery-upload-title">{t('gallery.upload')}</h2>{summary.total > 0 && <span className="jt-small jt-muted">{t('gallery.progress', {settled: number(summary.settled), total: number(summary.total)})}</span>}</div>
			<label className={`jt-gallery-drop${dragging ? ' is-dragging' : ''}${canAdd ? '' : ' is-disabled'}`} onDragOver={event => { event.preventDefault(); if (canAdd) setDragging(true); }} onDragLeave={() => setDragging(false)} onDrop={drop}>
				<input ref={fileInput} className="jt-sr-only" type="file" multiple accept="image/*" disabled={!canAdd} onChange={event => { addFiles(Array.from(event.target.files ?? [])); event.target.value = ''; }} />
				<CloudUpload size={28} aria-hidden="true" />
				<strong>{t('gallery.choose')}</strong>
				<span className="jt-small jt-muted">{storage.storage ? t('gallery.accepted', {max: number(Math.floor(maxBytes / 1048576))}) : storage.loading ? t('common.loading') : ''}</span>
			</label>
			{summary.total > 0 && <div className="jt-gallery-progress">
				<progress value={summary.settled} max={summary.total} aria-label={t('gallery.overall')} />
				<div className="jt-gallery-counts">
					<span className="jt-badge jt-gallery-state--done"><CircleCheck size={13} aria-hidden="true" />{t('gallery.countDone', {count: number(summary.done)})}</span>
					{summary.skipped > 0 && <span className="jt-badge jt-gallery-state--skipped"><CopyCheck size={13} aria-hidden="true" />{t('gallery.countSkipped', {count: number(summary.skipped)})}</span>}
					{summary.failed > 0 && <span className="jt-badge jt-gallery-state--failed"><CircleX size={13} aria-hidden="true" />{t('gallery.countFailed', {count: number(summary.failed)})}</span>}
					<span className="jt-gallery-actions">
						{summary.retryable > 0 && <button type="button" className="jt-button jt-button--secondary" onClick={() => retry()}><RotateCcw size={16} aria-hidden="true" />{t('gallery.retryFailed', {count: number(summary.retryable)})}</button>}
						{summary.settled > 0 && <button type="button" className="jt-icon-button" title={t('gallery.clearFinished')} aria-label={t('gallery.clearFinished')} onClick={() => apply({type: 'clear'})}><ListX size={18} aria-hidden="true" /></button>}
					</span>
				</div>
				<p className="jt-sr-only" role="status">{uploading ? '' : t('gallery.finished', {done: number(summary.done), skipped: number(summary.skipped), failed: number(summary.failed)})}</p>
				<ul className="jt-gallery-files" aria-label={t('gallery.files')}>{queue.map(item => {
					const Icon = stateIcons[item.state];
					const message = fileError(item);
					return <li key={item.id} className={`jt-gallery-file jt-gallery-file--${item.state}`}>
						<Icon className={item.state === 'preparing' || item.state === 'uploading' ? 'jt-gallery-spin' : undefined} size={18} aria-hidden="true" />
						<span className="jt-gallery-file-main"><span className="jt-gallery-file-name" title={item.name}>{item.name}</span><span className="jt-small jt-muted">{item.size < 1048576 ? t('gallery.kilobytes', {size: number(Math.max(1, Math.round(item.size / 1024)))}) : t('gallery.megabytes', {size: number(Math.round(item.size / 104857.6) / 10)})} · {t(stateKey[item.state])}</span>{message && <span className="jt-small jt-gallery-error">{message}</span>}</span>
						{item.state === 'failed' && item.retryable && <button type="button" className="jt-icon-button" aria-label={t('gallery.retryFile', {name: item.name})} title={t('gallery.retry')} onClick={() => retry(item.id)}><RotateCcw size={16} aria-hidden="true" /></button>}
					</li>;
				})}</ul>
			</div>}
		</section>
		<section className="jt-panel jt-gallery-photos" aria-labelledby="gallery-photos-title">
			<div className="jt-gallery-heading">
				<div><h2 id="gallery-photos-title"><PhotoCount count={photos.length} /></h2>{photos.length > 0 && coverPhotoId === null && <p className="jt-small jt-muted jt-gallery-cover-hint"><Star size={14} aria-hidden="true" />{t('gallery.coverHint')}</p>}</div>
				{photos.length > 0 && <div className="jt-gallery-actions">
					{selected.size > 0 && <span className="jt-small jt-muted" role="status">{t('gallery.selected', {count: number(selected.size)})}</span>}
					<button type="button" className="jt-icon-button" title={t('gallery.selectAll')} aria-label={t('gallery.selectAll')} disabled={selectionLocked || selected.size === photos.length} onClick={() => setSelected(new Set(photos.map(photo => photo.id)))}><CheckCheck size={18} aria-hidden="true" /></button>
					<button type="button" className="jt-icon-button" title={t('gallery.clearSelection')} aria-label={t('gallery.clearSelection')} disabled={selectionLocked || !selected.size} onClick={() => setSelected(new Set())}><X size={18} aria-hidden="true" /></button>
					<button type="button" className="jt-button jt-gallery-danger-button" disabled={selectionLocked || !selected.size} onClick={() => setConfirmDelete(true)}><Trash2 size={16} aria-hidden="true" />{t('gallery.deletePhotos')}</button>
				</div>}
			</div>
			{deleteError && <Notice error>{deleteError}</Notice>}
			{photosError && <Notice error><p>{photosError}</p><Retry disabled={photosLoading} onClick={() => void loadPhotos()} /></Notice>}
			{photosLoading && !photos.length ? <Loading /> : !photos.length ? !photosError && <div className="jt-quiet-empty"><ImageUp size={28} aria-hidden="true" /><h3>{t('gallery.noPhotos')}</h3></div>
				: <ul className="jt-gallery-grid" aria-busy={photosLoading || deleting}>{photos.map((photo, index) => {
					const href = safeHref(photo.webUrl);
					const isCover = photo.id === coverPhotoId;
					return <li key={photo.id} className={selected.has(photo.id) ? 'is-selected' : undefined}>
						<label className="jt-gallery-tile">
							<input type="checkbox" className="jt-gallery-check" checked={selected.has(photo.id)} disabled={selectionLocked} aria-label={t('gallery.selectPhoto', {number: number(index + 1), total: number(photos.length)})} onChange={() => toggle(photo.id)} />
							<img src={safeHref(photo.thumbUrl)} alt="" width={photo.thumbWidth || undefined} height={photo.thumbHeight || undefined} loading="lazy" decoding="async" />
						</label>
						<button type="button" className={`jt-gallery-cover-toggle${isCover ? ' is-cover' : ''}`} aria-pressed={isCover} disabled={coverLocked || deleting} aria-label={t('gallery.coverPhoto', {number: number(index + 1)})} title={t(isCover ? 'gallery.coverCurrent' : 'gallery.cover')} onClick={() => onCover(isCover ? null : photo.id)}><Star size={16} fill={isCover ? 'currentColor' : 'none'} aria-hidden="true" /></button>
						{isCover && <span className="jt-gallery-cover-badge" aria-hidden="true">{t('gallery.coverBadge')}</span>}
						{href && <a className="jt-gallery-open" href={href} target="_blank" rel="noopener" aria-label={t('gallery.openPhoto', {number: number(index + 1)})} title={t('gallery.openPhoto', {number: number(index + 1)})}><Maximize2 size={16} aria-hidden="true" /></a>}
					</li>;
				})}</ul>}
		</section>
		{confirmDelete && <Dialog title={t('gallery.deletePhotosTitle', {count: number(selected.size)})} onCancel={() => { if (!deleting) setConfirmDelete(false); }}>
			<p>{t('gallery.deletePhotosConfirm')}</p>
			<div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus disabled={deleting} onClick={() => setConfirmDelete(false)}>{t('common.cancel')}</button><button type="button" className="jt-button jt-gallery-danger-button" disabled={deleting} onClick={() => void deleteSelected()}><Trash2 size={16} aria-hidden="true" />{t(deleting ? 'gallery.deleting' : 'gallery.deletePhotos')}</button></div>
		</Dialog>}
	</>;
}
