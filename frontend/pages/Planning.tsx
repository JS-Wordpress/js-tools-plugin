import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useBeforeUnload, useBlocker, useLocation, useNavigate } from 'react-router';
import { ArrowLeft, CalendarDays, Check, ChevronLeft, ChevronRight, Copy, Globe, Info, Link2, LockKeyhole, MapPin, Pencil, Plus, RefreshCw, Save, Table2, Trash2, X } from 'lucide-react';
import { Api, ApiError, apiUrl, errorMessage, readBootstrap } from '../api';
import { Loading, Notice, Retry } from '../components';
import { Dialog } from '../Dialog';
import { useI18n } from '../i18n';
import type { MessageKey } from '../i18n';
import type { Session } from '../types';
import { useLifetime, useResource } from '../useResource';
import { changePlanningAllDay, editablePlanning, shiftPlanningDate, validPlanningDraft, validPlanningRange } from '../planning-types';
import type { PlanningCalendar, PlanningDraft, PlanningEvent, PlanningEventsPage, PlanningKind, PlanningRecord, PlanningSettings } from '../planning-types';
import SemesterPlanner from './SemesterPlanner';
import '../planning.css';

const editorTitles: Record<PlanningKind, { create: MessageKey; edit: MessageKey }> = {
	calendars: { create: 'planning.createCalendar', edit: 'planning.editCalendar' },
	semesters: { create: 'planning.createSemester', edit: 'planning.editSemester' },
	events: { create: 'planning.createEvent', edit: 'planning.editEvent' },
};

export default function Planning({ api, session }: { api: Api; session: Session }) {
	const location = useLocation();
	return <PlanningRoute key={location.pathname} api={api} session={session} />;
}

function PlanningRoute({ api, session }: { api: Api; session: Session }) {
	const settings = useResource<PlanningSettings>(api, 'planning');
	const location = useLocation();
	const { t } = useI18n();
	if (settings.loading) return <Loading />;
	if (settings.error || !settings.data) return <Notice error><p>{settings.error}</p><Retry onClick={() => void settings.reload().catch(() => {})} /></Notice>;
	const data = settings.data;
	const canManage = session.capabilities.managePlanning ?? data.canManage;
	const planner = /^\/planning\/semesters\/([1-9]\d*)\/planner\/?$/.exec(location.pathname);
	if (planner) {
		if (!canManage) return <Notice error>{t('planning.denied')}</Notice>;
		const semesterId = Number(planner[1]);
		if (!Number.isSafeInteger(semesterId) || !data.semesters.some(item => item.id === semesterId)) return <Notice error>{t('planning.notFound')}</Notice>;
		return <SemesterPlanner api={api} settings={data} semesterId={semesterId} />;
	}
	const match = /^\/planning\/(events|calendars|semesters)\/(new|[1-9]\d*)\/?$/.exec(location.pathname);
	if (match) {
		const kind = match[1];
		if (kind !== 'events' && kind !== 'calendars' && kind !== 'semesters') return null;
		if (!canManage) return <Notice error>{t('planning.denied')}</Notice>;
		if (match[2] === 'new') return <PlanningEditor key={`${kind}/new`} api={api} kind={kind} initial={null} settings={data} />;
		const id = Number(match[2]);
		if (!Number.isSafeInteger(id)) return <Notice error>{t('planning.notFound')}</Notice>;
		if (kind === 'events') return <ExistingEvent key={id} api={api} id={id} settings={data} />;
		const initial = (kind === 'calendars' ? data.calendars : data.semesters).find(item => item.id === id);
		return initial ? <PlanningEditor key={`${kind}/${id}`} api={api} kind={kind} initial={initial} settings={data} /> : <Notice error>{t('planning.notFound')}</Notice>;
	}
	if (!/^\/planning\/?$/.test(location.pathname)) return <Notice error>{t('planning.notFound')}</Notice>;
	return <Agenda api={api} settings={data} canManage={canManage} />;
}

function CalendarBadge({ calendar }: { calendar: PlanningCalendar }) {
	const { t } = useI18n();
	return <span className="jt-badge jt-planning-calendar"><span className="jt-planning-color" style={{ backgroundColor: /^#[0-9a-f]{6}$/i.test(calendar.color) ? calendar.color : undefined }} aria-hidden="true" /><span className="jt-planning-calendar-title">{calendar.title}</span><span className="jt-planning-visibility">{calendar.visibility === 'public' ? <Globe size={13} aria-hidden="true" /> : <LockKeyhole size={13} aria-hidden="true" />}{t(`planning.${calendar.visibility}`)}</span></span>;
}

function Agenda({ api, settings, canManage }: { api: Api; settings: PlanningSettings; canManage: boolean }) {
	const { t } = useI18n();
	const [from, setFrom] = useState(() => new Date().toLocaleDateString('en-CA', { timeZone: settings.timezone }));
	const [to, setTo] = useState(() => shiftPlanningDate(new Date().toLocaleDateString('en-CA', { timeZone: settings.timezone }), 180));
	const [calendar, setCalendar] = useState('');
	const [semester, setSemester] = useState('');
	const [page, setPage] = useState(1);
	const [query, setQuery] = useState<Record<string, string>>(() => ({ from, to, perPage: '50' }));
	const [subscription, setSubscription] = useState<PlanningCalendar | null>(null);
	const validRange = validPlanningRange(from, to);
	return <div className="jt-planning">
		<header className="jt-page-heading"><h1>{t('planning.title')}</h1>{canManage ? <Link className="jt-button" to="/planning/events/new" aria-disabled={!settings.calendars.length} onClick={event => { if (!settings.calendars.length) event.preventDefault(); }}><Plus size={18} aria-hidden="true" />{t('planning.createEvent')}</Link> : <span className="jt-badge">{t('planning.readOnly')}</span>}</header>
		<div className="jt-planning-layout"><section className="jt-planning-main" aria-label={t('planning.agenda')}>
			<form className="jt-panel jt-planning-filters" onSubmit={event => { event.preventDefault(); if (validRange) { setPage(1); setQuery({ from, to, perPage: '50', ...(calendar ? { calendarId: calendar } : {}), ...(semester ? { semesterId: semester } : {}) }); } }}>
				<div className="jt-field"><label htmlFor="planning-filter-calendar">{t('planning.calendar')}</label><select id="planning-filter-calendar" value={calendar} onChange={event => setCalendar(event.target.value)}><option value="">{t('planning.allCalendars')}</option>{settings.calendars.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}</select></div>
				<div className="jt-field"><label htmlFor="planning-filter-semester">{t('planning.semester')}</label><select id="planning-filter-semester" value={semester} onChange={event => setSemester(event.target.value)}><option value="">{t('planning.allSemesters')}</option>{settings.semesters.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}</select></div>
				<div className="jt-field"><label htmlFor="planning-filter-from">{t('planning.from')}</label><input id="planning-filter-from" type="date" min="2000-01-01" max="2100-12-31" required value={from} onChange={event => setFrom(event.target.value)} /></div>
				<div className="jt-field"><label htmlFor="planning-filter-to">{t('planning.to')}</label><input id="planning-filter-to" type="date" min="2000-01-01" max="2100-12-31" required value={to} onChange={event => setTo(event.target.value)} /></div>
				<button className="jt-button jt-button--secondary" type="submit" disabled={!validRange}>{t('planning.apply')}</button>{!validRange && <p className="jt-help" role="alert">{t('planning.rangeInvalid')}</p>}
			</form>
			{!settings.calendars.length ? <section className="jt-panel jt-quiet-empty"><CalendarDays size={30} aria-hidden="true" /><h2>{t('planning.noCalendars')}</h2><p>{t(canManage ? 'planning.createFirst' : 'planning.noCalendarsReader')}</p>{canManage && <Link className="jt-button" to="/planning/calendars/new"><Plus size={17} aria-hidden="true" />{t('planning.createCalendar')}</Link>}</section> : <AgendaEvents api={api} settings={settings} canManage={canManage} query={query} page={page} onPage={setPage} />}
		</section><aside className="jt-planning-aside">
			<section className="jt-panel"><div className="jt-planning-heading"><h2>{t('planning.calendars')}</h2>{canManage && <Link className="jt-icon-button" to="/planning/calendars/new" aria-label={t('planning.createCalendar')}><Plus size={18} aria-hidden="true" /></Link>}</div><ul className="jt-planning-settings-list">{settings.calendars.map(item => <li key={item.id}><CalendarBadge calendar={item} /><div className="jt-planning-actions">{canManage && <Link className="jt-icon-button" to={`/planning/calendars/${item.id}`} aria-label={`${t('planning.editCalendar')}: ${item.title}`}><Pencil size={16} aria-hidden="true" /></Link>}<button className="jt-icon-button" type="button" aria-label={`${t('planning.subscription')}: ${item.title}`} onClick={() => setSubscription(item)}><Link2 size={16} aria-hidden="true" /></button></div></li>)}</ul></section>
			<section className="jt-panel"><div className="jt-planning-heading"><h2>{t('planning.semesters')}</h2>{canManage && <Link className="jt-icon-button" to="/planning/semesters/new" aria-label={t('planning.createSemester')}><Plus size={18} aria-hidden="true" /></Link>}</div><ul className="jt-planning-settings-list">{settings.semesters.map(item => <li key={item.id}><div><strong>{item.title}</strong><p className="jt-small jt-muted">{item.startDate} – {item.endDate}</p></div>{canManage && <div className="jt-planning-actions"><Link className="jt-icon-button" to={`/planning/semesters/${item.id}/planner`} aria-label={`${t('planner.open')}: ${item.title}`} title={t('planner.open')}><Table2 size={16} aria-hidden="true" /></Link><Link className="jt-icon-button" to={`/planning/semesters/${item.id}`} aria-label={`${t('planning.editSemester')}: ${item.title}`}><Pencil size={16} aria-hidden="true" /></Link></div>}</li>)}</ul></section>
		</aside></div>{subscription && <Subscription key={subscription.id} api={api} calendar={subscription} onClose={() => setSubscription(null)} />}
	</div>;
}

function AgendaEvents({ api, settings, canManage, query, page, onPage }: { api: Api; settings: PlanningSettings; canManage: boolean; query: Record<string, string>; page: number; onPage: (page: number) => void }) {
	const resource = useResource<PlanningEventsPage>(api, 'planning/events', page, query);
	const { t, language, number } = useI18n();
	const groups = useMemo(() => {
		const result = new Map<string, PlanningEvent[]>();
		for (const event of [...(resource.data?.events ?? [])].sort((a, b) => a.startsAt.localeCompare(b.startsAt) || a.id - b.id)) {
			const day = event.startsAt.slice(0, 10);
			result.set(day, [...(result.get(day) ?? []), event]);
		}
		return [...result];
	}, [resource.data]);
	if (resource.loading) return <Loading />;
	if (resource.error || !resource.data) return <Notice error><p>{resource.error}</p><Retry onClick={() => void resource.reload().catch(() => {})} /></Notice>;
	const pages = Math.max(1, Math.ceil(resource.data.total / resource.data.perPage));
	return <section className="jt-panel jt-planning-agenda">
		{!groups.length ? <div className="jt-quiet-empty"><CalendarDays size={28} aria-hidden="true" /><h2>{t('planning.empty')}</h2></div> : groups.map(([day, events]) => <section className="jt-planning-day" key={day}><h2><time dateTime={day}>{new Date(`${day}T12:00:00Z`).toLocaleDateString(language, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })}</time></h2><ul>{events.map(event => {
			const calendar = settings.calendars.find(item => item.id === event.calendarId);
			return <li className={`jt-planning-event jt-planning-event--${event.status}`} key={event.id}><div className="jt-planning-time"><time dateTime={event.startsAt}>{event.allDay ? t('planning.allDay') : event.startsAt.slice(11)}</time>{!event.allDay && <span>{event.timezone}</span>}</div><div className="jt-planning-event-body"><div className="jt-planning-heading"><h3>{canManage ? <Link to={`/planning/events/${event.id}`}>{event.title}</Link> : event.title}</h3><span className={`jt-badge jt-planning-status--${event.status}`}>{t(`planning.${event.status}`)}</span></div><div className="jt-planning-meta">{calendar && <CalendarBadge calendar={calendar} />}{event.location && <span><MapPin size={14} aria-hidden="true" />{event.location}</span>}<span>{t('planning.until', { end: event.allDay ? shiftPlanningDate(event.endsAt, -1) : event.endsAt.replace('T', ' ') })}</span></div>{event.description && <details><summary>{t('planning.eventDetails')}</summary><p className="jt-planning-description">{event.description}</p></details>}</div></li>;
		})}</ul></section>)}
		<nav className="jt-pagination" aria-label={t('planning.agenda')}><span>{t('planning.page', { page: number(resource.data.page), total: number(pages) })}</span><div><button type="button" className="jt-icon-button" disabled={page <= 1} aria-label={t('planning.previous')} onClick={() => onPage(page - 1)}><ChevronLeft size={18} aria-hidden="true" /></button><button type="button" className="jt-icon-button" disabled={page >= pages} aria-label={t('planning.next')} onClick={() => onPage(page + 1)}><ChevronRight size={18} aria-hidden="true" /></button></div></nav>
	</section>;
}

function ExistingEvent({ api, id, settings }: { api: Api; id: number; settings: PlanningSettings }) {
	const resource = useResource<PlanningEvent>(api, `planning/events/${id}`);
	return resource.loading ? <Loading /> : resource.error || !resource.data ? <Notice error><p>{resource.error}</p><Retry onClick={() => void resource.reload().catch(() => {})} /></Notice> : <PlanningEditor api={api} kind="events" initial={resource.data} settings={settings} />;
}

function PlanningGuard({ active, pending, uncertain }: { active: boolean; pending: boolean; uncertain: boolean }) {
	const { t } = useI18n();
	const blocker = useBlocker(({ currentLocation, nextLocation }) => active && currentLocation.pathname !== nextLocation.pathname);
	useBeforeUnload(useCallback(event => { if (active) { event.preventDefault(); event.returnValue = ''; } }, [active]));
	if (blocker.state !== 'blocked') return null;
	return <Dialog title={t('profile.leaveTitle')} onCancel={() => blocker.reset()}><p>{t(pending ? 'planning.working' : uncertain ? 'planning.uncertain' : 'profile.confirmLeave')}</p><div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => blocker.reset()}>{t('profile.keepEditing')}</button><button type="button" className="jt-button" disabled={pending} onClick={() => blocker.proceed()}>{t('profile.discardLeave')}</button></div></Dialog>;
}

function PlanningEditor({ api, kind, initial, settings }: { api: Api; kind: PlanningKind; initial: PlanningRecord | null; settings: PlanningSettings }) {
	const { t, number } = useI18n();
	const navigate = useNavigate();
	const lifetime = useLifetime();
	const busy = useRef(false);
	const [baseline, setBaseline] = useState(initial);
	const [knownId, setKnownId] = useState(initial?.id ?? null);
	const [draft, setDraft] = useState<PlanningDraft>(() => initial ? editablePlanning(initial) : kind === 'calendars' ? { title: '', color: '#1e68c8', visibility: 'internal' } : kind === 'semesters' ? { title: '', startDate: '', endDate: '' } : { title: '', calendarId: settings.calendars[0]?.id ?? 0, semesterId: null, description: '', location: '', allDay: false, startsAt: '', endsAt: '', timezone: settings.timezone, status: 'draft' });
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [canonical, setCanonical] = useState<PlanningRecord | null>(null);
	const [review, setReview] = useState<PlanningRecord[] | null>(null);
	const [reviewPage, setReviewPage] = useState(1);
	const [reviewPages, setReviewPages] = useState(1);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [confirmDelete, setConfirmDelete] = useState(false);
	const [removing, setRemoving] = useState(false);
	const [deleted, setDeleted] = useState(false);
	// Leave only after the guard has re-rendered inactive; navigating in the same tick would still be blocked.
	useEffect(() => { if (deleted) navigate('/planning'); }, [deleted, navigate]);
	const dirty = !baseline || JSON.stringify(draft) !== JSON.stringify(editablePlanning(baseline));
	const locked = working || uncertain;
	const valid = validPlanningDraft(draft, settings);
	function change(next: PlanningDraft) { if (!busy.current && !uncertain) { setDraft(next); setFeedback(''); } }
	async function readRecord(id: number): Promise<PlanningRecord> {
		if (kind === 'events') return api.request<PlanningEvent>(`planning/events/${id}`, { signal: lifetime.current?.signal });
		const current = await api.request<PlanningSettings>('planning', { signal: lifetime.current?.signal });
		const record = (kind === 'calendars' ? current.calendars : current.semesters).find(item => item.id === id);
		if (!record) throw new ApiError(404, t('planning.notFound'));
		return record;
	}
	function accept(record: PlanningRecord) {
		setBaseline(record); setKnownId(record.id); setDraft(editablePlanning(record)); setUncertain(false); setRemoving(false); setCanonical(null); setReview(null); setError('');
	}
	async function save() {
		if (busy.current || uncertain || !dirty || !valid) return;
		busy.current = true; setWorking(true); setRemoving(false); setError(''); setFeedback('');
		let acknowledged = false;
		try {
			const response = await api.request<PlanningRecord>(knownId ? `planning/${kind}/${knownId}` : `planning/${kind}`, { method: knownId ? 'PUT' : 'POST', body: { ...editablePlanning(draft), ...(baseline ? { revision: baseline.revision } : {}) }, signal: lifetime.current?.signal });
			acknowledged = true;
			if (lifetime.current?.signal.aborted) return;
			setKnownId(response.id);
			const current = await readRecord(response.id);
			if (!lifetime.current?.signal.aborted) { accept(current); setFeedback(t('planning.saved')); }
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) {
				setUncertain(acknowledged || !(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400);
				setError(errorMessage(failure, t));
			}
		} finally { busy.current = false; if (!lifetime.current?.signal.aborted) setWorking(false); }
	}
	async function remove() {
		if (busy.current || uncertain || !baseline || !knownId) return;
		busy.current = true; setWorking(true); setConfirmDelete(false); setRemoving(true); setError(''); setFeedback('');
		try {
			await api.request<{ deleted: true }>(`planning/${kind}/${knownId}`, { method: 'DELETE', query: { revision: String(baseline.revision) }, signal: lifetime.current?.signal });
			if (!lifetime.current?.signal.aborted) setDeleted(true);
		} catch (failure) {
			if (lifetime.current?.signal.aborted) return;
			if (failure instanceof ApiError && failure.status === 404) setDeleted(true);
			else {
				setUncertain(!(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400);
				setError(errorMessage(failure, t));
			}
		} finally { busy.current = false; if (!lifetime.current?.signal.aborted) setWorking(false); }
	}
	async function recover(page = 1) {
		if (busy.current) return;
		busy.current = true; setWorking(true); setError(''); setCanonical(null); setReview(null);
		try {
			if (knownId) {
				const current = await readRecord(knownId);
				if (!lifetime.current?.signal.aborted) setCanonical(current);
			} else if (kind === 'events' && 'calendarId' in draft) {
				const start = draft.startsAt.slice(0, 10);
				const current = await api.request<PlanningEventsPage>('planning/events', { query: { from: start, to: start, page: String(page), perPage: '50', calendarId: String(draft.calendarId) }, signal: lifetime.current?.signal });
				if (!lifetime.current?.signal.aborted) { setReview(current.events); setReviewPage(current.page); setReviewPages(Math.max(1, Math.ceil(current.total / current.perPage))); }
			} else {
				const current = await api.request<PlanningSettings>('planning', { signal: lifetime.current?.signal });
				if (!lifetime.current?.signal.aborted) { setReview(kind === 'calendars' ? current.calendars : current.semesters); setReviewPage(1); setReviewPages(1); }
			}
		} catch (failure) {
			if (lifetime.current?.signal.aborted) return;
			// A deletion whose outcome was unknown is complete once the record is gone.
			if (removing && failure instanceof ApiError && failure.status === 404) setDeleted(true);
			else setError(errorMessage(failure, t));
		} finally { busy.current = false; if (!lifetime.current?.signal.aborted) setWorking(false); }
	}
	return <div className="jt-planning jt-planning-editor"><PlanningGuard active={!deleted && (dirty || working || uncertain)} pending={working} uncertain={uncertain} /><header className="jt-page-heading"><h1>{t(knownId ? editorTitles[kind].edit : editorTitles[kind].create)}</h1><div className="jt-form-actions">{kind === 'semesters' && knownId && <Link className="jt-button" to={`/planning/semesters/${knownId}/planner`}><Table2 size={17} aria-hidden="true" />{t('planner.open')}</Link>}<Link className="jt-button jt-button--secondary" to="/planning"><ArrowLeft size={17} aria-hidden="true" />{t('planning.back')}</Link></div></header>
		{error && <Notice error>{error}</Notice>}{feedback && <Notice><Check size={17} aria-hidden="true" />{feedback}</Notice>}
		{uncertain && <section className="jt-panel jt-planning-recovery"><h2>{t('planning.recovery')}</h2><p>{t(removing ? 'planning.deleteUncertain' : knownId ? 'planning.uncertain' : 'planning.creationUncertain')}</p><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => void recover()}><RefreshCw size={16} aria-hidden="true" />{t('planning.readServer')}</button>
			{canonical && <><details><summary>{t('planning.reviewServer')}</summary><pre>{JSON.stringify(editablePlanning(canonical), null, 2)}</pre></details><div className="jt-form-actions"><button className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('planning.confirmDiscard'))) accept(canonical); }}>{t('planning.useServer')}</button><button className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('planning.confirmRebase'))) { setBaseline(canonical); setCanonical(null); setUncertain(false); setRemoving(false); setError(''); } }}>{t('planning.keepDraft')}</button></div></>}
			{review && <><h3>{t('planning.reviewCreated')}</h3><ul>{review.map(item => <li key={item.id}><Link className="jt-text-link" to={`/planning/${kind}/${item.id}`}>{item.title} · #{number(item.id)} · {t('planning.revision', { revision: number(item.revision) })}</Link></li>)}</ul>{reviewPages > 1 && <div className="jt-form-actions"><button className="jt-button jt-button--secondary" disabled={working || reviewPage <= 1} onClick={() => void recover(reviewPage - 1)}>{t('planning.previous')}</button><span>{t('planning.page', { page: number(reviewPage), total: number(reviewPages) })}</span><button className="jt-button jt-button--secondary" disabled={working || reviewPage >= reviewPages} onClick={() => void recover(reviewPage + 1)}>{t('planning.next')}</button></div>}<button className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('planning.confirmAbandon'))) navigate('/planning'); }}>{t('planning.abandon')}</button></>}
		</section>}
		<form onSubmit={event => { event.preventDefault(); void save(); }} aria-busy={working}><fieldset className="jt-fieldset jt-panel jt-planning-fields" disabled={locked}>
			{baseline && <p className="jt-small jt-muted">{t('planning.revision', { revision: number(baseline.revision) })}</p>}
			<div className="jt-field"><label htmlFor="planning-title">{t('planning.titleField')}</label><input autoFocus id="planning-title" required value={draft.title} onChange={event => change({ ...draft, title: event.target.value })} /></div>
			{'color' in draft && <><div className="jt-field"><label htmlFor="planning-color">{t('planning.color')}</label><input id="planning-color" type="color" value={draft.color} onChange={event => change({ ...draft, color: event.target.value })} /></div><div className="jt-field"><label htmlFor="planning-visibility">{t('planning.visibility')}</label><select id="planning-visibility" value={draft.visibility} onChange={event => { if (event.target.value === 'public' || event.target.value === 'internal') change({ ...draft, visibility: event.target.value }); }}><option value="internal">{t('planning.internal')}</option><option value="public">{t('planning.public')}</option></select></div><details><summary><Info size={15} aria-hidden="true" />{t('planning.help')}</summary><p>{t('planning.publicHelp')}</p></details></>}
			{'startDate' in draft && <div className="jt-planning-two"><div className="jt-field"><label htmlFor="planning-start-date">{t('planning.startDate')}</label><input id="planning-start-date" required type="date" min="2000-01-01" max="2100-12-31" value={draft.startDate} onChange={event => change({ ...draft, startDate: event.target.value })} /></div><div className="jt-field"><label htmlFor="planning-end-date">{t('planning.endDate')}</label><input id="planning-end-date" required type="date" min="2000-01-01" max="2100-12-31" value={draft.endDate} onChange={event => change({ ...draft, endDate: event.target.value })} /></div></div>}
			{'calendarId' in draft && <><div className="jt-planning-two"><div className="jt-field"><label htmlFor="planning-calendar">{t('planning.calendar')}</label><select id="planning-calendar" required value={draft.calendarId || ''} onChange={event => change({ ...draft, calendarId: Number(event.target.value) })}><option value="" disabled>{t('planning.calendar')}</option>{settings.calendars.map(item => <option key={item.id} value={item.id}>{item.title} · {t(`planning.${item.visibility}`)}</option>)}</select></div><div className="jt-field"><label htmlFor="planning-semester">{t('planning.semester')}</label><select id="planning-semester" value={draft.semesterId ?? ''} onChange={event => change({ ...draft, semesterId: event.target.value ? Number(event.target.value) : null })}><option value="">{t('planning.noSemester')}</option>{settings.semesters.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}</select></div></div>
				<label className="jt-planning-choice"><input type="checkbox" checked={draft.allDay} onChange={event => change(changePlanningAllDay(draft, event.target.checked))} />{t('planning.allDay')}</label>
				<div className="jt-planning-two"><div className="jt-field"><label htmlFor="planning-start">{t('planning.startsAt')}</label><input id="planning-start" required type={draft.allDay ? 'date' : 'datetime-local'} min={draft.allDay ? '2000-01-01' : '2000-01-01T00:00'} max={draft.allDay ? '2100-12-31' : '2100-12-31T23:59'} value={draft.startsAt} onChange={event => change({ ...draft, startsAt: event.target.value })} /></div><div className="jt-field"><label htmlFor="planning-end">{t(draft.allDay ? 'planning.endDate' : 'planning.endsAt')}</label><input id="planning-end" required type={draft.allDay ? 'date' : 'datetime-local'} min={draft.allDay ? '2000-01-01' : '2000-01-01T00:00'} max={draft.allDay ? '2100-12-30' : '2100-12-31T23:59'} value={draft.allDay ? shiftPlanningDate(draft.endsAt, -1) : draft.endsAt} onChange={event => change({ ...draft, endsAt: draft.allDay ? shiftPlanningDate(event.target.value, 1) : event.target.value })} /></div></div>
				<div className="jt-planning-two"><div className="jt-field"><label htmlFor="planning-timezone">{t('planning.timezone')}</label><input id="planning-timezone" required value={draft.timezone} onChange={event => change({ ...draft, timezone: event.target.value })} /></div><div className="jt-field"><label htmlFor="planning-status">{t('planning.status')}</label><select id="planning-status" value={draft.status} onChange={event => { const status = event.target.value; if (status === 'draft' || status === 'published' || status === 'cancelled') change({ ...draft, status }); }}>{(['draft', 'published', 'cancelled'] as const).map(status => <option key={status} value={status}>{t(`planning.${status}`)}</option>)}</select></div></div>
				<div className="jt-field"><label htmlFor="planning-location">{t('planning.location')}</label><input id="planning-location" value={draft.location} onChange={event => change({ ...draft, location: event.target.value })} /></div><div className="jt-field"><label htmlFor="planning-description">{t('planning.description')}</label><textarea id="planning-description" rows={5} value={draft.description} onChange={event => change({ ...draft, description: event.target.value })} /></div><details><summary><Info size={15} aria-hidden="true" />{t('planning.help')}</summary><p>{t('planning.dateHelp')}</p></details>
			</>}
		</fieldset><div className="jt-form-actions jt-planning-save"><button type="submit" className="jt-button" disabled={locked || !dirty || !valid}><Save size={17} aria-hidden="true" />{t(working ? 'planning.working' : 'planning.save')}</button><span className="jt-small jt-muted" role="status">{t(dirty ? 'planning.dirty' : 'planning.clean')}</span>{!valid && <p className="jt-small">{t('planning.validation')}</p>}{kind !== 'calendars' && knownId && baseline && <button type="button" className="jt-button jt-planning-danger" disabled={locked} onClick={() => setConfirmDelete(true)}><Trash2 size={17} aria-hidden="true" />{t(working && removing ? 'planning.deleting' : 'planning.delete')}</button>}</div></form>
		{confirmDelete && baseline && <Dialog title={t('planning.delete')} onCancel={() => setConfirmDelete(false)}><p>{'startDate' in baseline ? t('planning.deleteSemesterConfirm', { title: baseline.title, count: number(baseline.eventCount ?? 0) }) : t('planning.deleteEventConfirm', { title: baseline.title })}</p><div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => setConfirmDelete(false)}>{t('profile.keepEditing')}</button><button type="button" className="jt-button jt-planning-danger" disabled={locked} onClick={() => void remove()}><Trash2 size={17} aria-hidden="true" />{t('planning.delete')}</button></div></Dialog>}
	</div>;
}

function Subscription({ api, calendar, onClose }: { api: Api; calendar: PlanningCalendar; onClose: () => void }) {
	const { t } = useI18n();
	const lifetime = useLifetime();
	const busy = useRef(false);
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [secret, setSecret] = useState('');
	const [active, setActive] = useState<boolean | null>(null);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const field = useRef<HTMLInputElement>(null);
	const path = `planning/calendars/${calendar.id}/subscription`;
	const status = useResource<{ active: boolean }>(api, path);
	const currentActive = active ?? status.data?.active;
	const publicUrl = calendar.visibility === 'public' ? apiUrl(readBootstrap().apiRoot, `calendars/${calendar.id}/feed.ics`).href : '';
	const url = publicUrl || secret;
	const blocker = useBlocker(({ currentLocation, nextLocation }) => (working || uncertain || Boolean(secret)) && currentLocation.pathname !== nextLocation.pathname);
	useBeforeUnload(useCallback(event => { if (working || uncertain || secret) { event.preventDefault(); event.returnValue = ''; } }, [working, uncertain, secret]));
	function close() {
		if (busy.current) return;
		if ((secret || uncertain) && !window.confirm(t(uncertain ? 'planning.subscriptionUncertain' : 'planning.clearSecretConfirm'))) return;
		setSecret(''); onClose();
	}
	async function mutate(method: 'POST' | 'DELETE') {
		if (busy.current || uncertain || currentActive === undefined) return;
		if ((method === 'DELETE' || currentActive) && !window.confirm(t(method === 'DELETE' ? 'planning.confirmRevoke' : 'planning.confirmRotate'))) return;
		busy.current = true; setWorking(true); setError(''); setFeedback(''); setSecret('');
		try {
			if (method === 'POST') {
				const result = await api.request<{ url: string }>(path, { method, signal: lifetime.current?.signal });
				if (!lifetime.current?.signal.aborted) setSecret(result.url);
			} else await api.request<{ deleted: true }>(path, { method, signal: lifetime.current?.signal });
			const result = await api.request<{ active: boolean }>(path, { signal: lifetime.current?.signal });
			if (!lifetime.current?.signal.aborted) setActive(result.active);
		} catch (failure) { if (!lifetime.current?.signal.aborted) { setUncertain(true); setError(errorMessage(failure, t)); } }
		finally { busy.current = false; if (!lifetime.current?.signal.aborted) setWorking(false); }
	}
	async function recover() {
		if (busy.current) return;
		busy.current = true; setWorking(true);
		try {
			const result = await api.request<{ active: boolean }>(path, { signal: lifetime.current?.signal });
			if (!lifetime.current?.signal.aborted) { setActive(result.active); setUncertain(false); setError(''); }
		} catch (failure) { if (!lifetime.current?.signal.aborted) setError(errorMessage(failure, t)); }
		finally { busy.current = false; if (!lifetime.current?.signal.aborted) setWorking(false); }
	}
	async function copy() {
		try { await navigator.clipboard.writeText(url); if (!lifetime.current?.signal.aborted) setFeedback(t('planning.copied')); }
		catch { field.current?.focus(); field.current?.select(); setFeedback(t('planning.copyFallback')); }
	}
	return <Dialog title={`${t('planning.subscription')}: ${calendar.title}`} onCancel={close}><div className="jt-planning jt-planning-subscription"><CalendarBadge calendar={calendar} />
		{blocker.state === 'blocked' && <Notice><p>{t(working ? 'planning.working' : 'profile.confirmLeave')}</p><button className="jt-button jt-button--secondary" onClick={() => blocker.reset()}>{t('profile.keepEditing')}</button><button className="jt-button" disabled={working} onClick={() => { setSecret(''); blocker.proceed(); }}>{t('profile.discardLeave')}</button></Notice>}
		{(error || (!publicUrl && active === null && status.error)) && <Notice error>{error || status.error}</Notice>}{feedback && <p role="status">{feedback}</p>}
		{!publicUrl && <><p className="jt-small">{t('planning.secretHelp')}</p>{status.loading ? <Loading /> : <p className="jt-small">{currentActive !== undefined && t(currentActive ? 'planning.active' : 'planning.inactive')}</p>}{uncertain && <Notice><p>{t('planning.subscriptionUncertain')}</p></Notice>}{(uncertain || (active === null && status.error)) && <button className="jt-button jt-button--secondary" disabled={working} onClick={() => void recover()}>{t('planning.checkStatus')}</button>}</>}
		{url && <><div className="jt-field"><label htmlFor="planning-subscription-link">{t(publicUrl ? 'planning.publicLink' : 'planning.secretLink')}</label><input ref={field} id="planning-subscription-link" type="text" readOnly value={url} onFocus={event => event.target.select()} autoComplete="off" spellCheck={false} /></div><div className="jt-form-actions"><button className="jt-button jt-button--secondary" disabled={working} onClick={() => void copy()}><Copy size={16} aria-hidden="true" />{t('planning.copy')}</button>{secret && <button className="jt-button jt-button--secondary" disabled={working} onClick={() => { setSecret(''); setFeedback(''); }}>{t('planning.clear')}</button>}</div></>}
		{!publicUrl && <div className="jt-form-actions"><button className="jt-button" disabled={working || uncertain || status.loading || currentActive === undefined} onClick={() => void mutate('POST')}><Link2 size={16} aria-hidden="true" />{t(currentActive ? 'planning.rotate' : 'planning.generate')}</button><button className="jt-button jt-button--secondary" disabled={working || uncertain || !currentActive} onClick={() => void mutate('DELETE')}>{t('planning.revoke')}</button></div>}
		<div className="jt-form-actions"><button className="jt-button jt-button--secondary" disabled={working} onClick={close}><X size={16} aria-hidden="true" />{t('planning.close')}</button></div>
	</div></Dialog>;
}
