import {Fragment, useCallback, useEffect, useMemo, useRef, useState} from 'react';
import type {ClipboardEvent, KeyboardEvent} from 'react';
import {Link, useBeforeUnload, useBlocker, useNavigate} from 'react-router';
import {ArrowDownToLine, ArrowLeft, ClipboardPaste, Copy, CopyPlus, Download, Plus, Save, Trash2, Upload} from 'lucide-react';
import {Api, ApiError, errorMessage} from '../api';
import {Loading, Notice} from '../components';
import {Dialog} from '../Dialog';
import {useI18n} from '../i18n';
import type {MessageKey} from '../i18n';
import {changePlanningAllDay, shiftPlanningDate} from '../planning-types';
import type {EventDraft, PlanningEvent, PlanningSemester, PlanningSettings} from '../planning-types';
import {IMPORT_LIMIT, PLANNER_LIMIT, batchPayload, cellValue, changedRows, columns, formatTsv, parseTsv, pasteCells, plannerRow, rowErrors, selectionBounds, setCell, toggleDeletion} from '../semester-planner';
import type {Cell, PlannerColumn, PlannerRow, Selection} from '../semester-planner';
import '../semester-planner.css';

interface CanonicalSheet {semester: PlanningSemester; events: PlanningEvent[]; limit: number}
interface ImportPreview {events: EventDraft[]; warnings: string[]; skipped: number; total: number}
const headingKeys: Record<PlannerColumn, MessageKey> = {startDate: 'planner.startDate', title: 'planning.titleField', startTime: 'planner.startTime', endDate: 'planner.endDate', endTime: 'planner.endTime', location: 'planning.location'};

function validEvent(value: unknown): value is EventDraft {
	if (!value || typeof value !== 'object') return false;
	const row = value as Record<string, unknown>;
	return ['title', 'description', 'location', 'startsAt', 'endsAt', 'timezone'].every(key => typeof row[key] === 'string')
		&& typeof row.allDay === 'boolean' && Number.isSafeInteger(row.calendarId)
		&& (row.semesterId === null || Number.isSafeInteger(row.semesterId))
		&& ['draft', 'published', 'cancelled'].includes(String(row.status));
}
function validCanonical(sheet: CanonicalSheet, semesterId: number): boolean {
	return sheet?.semester?.id === semesterId && typeof sheet.semester.title === 'string'
		&& typeof sheet.semester.startDate === 'string' && typeof sheet.semester.endDate === 'string'
		&& sheet.limit === PLANNER_LIMIT && Array.isArray(sheet.events) && sheet.events.length <= PLANNER_LIMIT
		&& new Set(sheet.events.map(event => event.id)).size === sheet.events.length
		&& sheet.events.every(event => validEvent(event) && event.semesterId === semesterId && Number.isSafeInteger(event.id) && event.id > 0 && Number.isSafeInteger(event.revision) && event.revision > 0);
}

export default function SemesterPlanner(props: {api: Api; settings: PlanningSettings; semesterId: number}) {
	return <Planner key={props.semesterId} {...props} />;
}

function Planner({api, settings, semesterId}: {api: Api; settings: PlanningSettings; semesterId: number}) {
	const {t, number} = useI18n();
	const [semester, setSemester] = useState<PlanningSemester | null>(null);
	const [rows, setRows] = useState<PlannerRow[]>([]);
	const [baseline, setBaseline] = useState<PlannerRow[]>([]);
	const [loading, setLoading] = useState(true);
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [review, setReview] = useState<CanonicalSheet | null>(null);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const [selection, setSelection] = useState<Selection | null>(null);
	const [details, setDetails] = useState<string | null>(null);
	const [showImport, setShowImport] = useState(false);
	const [file, setFile] = useState<File | null>(null);
	const [preview, setPreview] = useState<ImportPreview | null>(null);
	const [calendarId, setCalendarId] = useState(settings.calendars[0]?.id ?? 0);
	const [includeDrafts, setIncludeDrafts] = useState(false);
	const [confirmDiscard, setConfirmDiscard] = useState(false);
	const [menu, setMenu] = useState<{x: number; y: number} | null>(null);
	const [confirmDelete, setConfirmDelete] = useState(false);
	const [removing, setRemoving] = useState(false);
	const [leaving, setLeaving] = useState(false);
	const navigate = useNavigate();
	const lifetime = useRef<AbortController | null>(null);
	const busy = useRef(false);
	const dragStart = useRef<Cell | null>(null);
	const extending = useRef(false);
	const table = useRef<HTMLDivElement>(null);
	const fileInput = useRef<HTMLInputElement>(null);
	const nextId = useRef(0);
	const path = `planning/semesters/${semesterId}`;
	const changes = changedRows(rows, baseline);
	const dirty = changes.length > 0;
	const locked = loading || working || uncertain;
	const validationSettings = useMemo(() => ({...settings, semesters: semester ? [...settings.semesters.filter(item => item.id !== semesterId), semester] : settings.semesters}), [settings, semester, semesterId]);
	const errors = useMemo(() => rows.map(row => rowErrors(row, validationSettings, semesterId)), [rows, validationSettings, semesterId]);
	const invalid = errors.some(item => Object.keys(item).length > 0);
	const bounds = selection && selectionBounds(selection);
	const selectedRows = bounds ? rows.slice(bounds.top, bounds.bottom + 1) : [];
	const guard = !leaving && (dirty || working || uncertain || preview !== null);
	const blocker = useBlocker(({currentLocation, nextLocation}) => guard && (currentLocation.pathname !== nextLocation.pathname || currentLocation.search !== nextLocation.search || currentLocation.hash !== nextLocation.hash));
	useBeforeUnload(useCallback(event => { if (guard) { event.preventDefault(); event.returnValue = ''; } }, [guard]));
	// Runs after the blocker has picked up the inactive guard.
	useEffect(() => { if (leaving) navigate('/planning'); }, [leaving, navigate]);

	function accept(sheet: CanonicalSheet) {
		const canonicalRows = sheet.events.map(event => plannerRow(event, `event-${event.id}`));
		setSemester(sheet.semester); setRows(canonicalRows); setBaseline(canonicalRows);
		setSelection(null); setDetails(null); setUncertain(false); setRemoving(false); setReview(null); setPreview(null); setFile(null);
		if (fileInput.current) fileInput.current.value = '';
		setError('');
	}
	async function readSheet(signal: AbortSignal): Promise<CanonicalSheet> {
		const sheet = await api.request<CanonicalSheet>(`${path}/events`, {signal});
		if (!validCanonical(sheet, semesterId)) throw new Error('badResponse');
		return sheet;
	}
	useEffect(() => {
		const controller = new AbortController();
		lifetime.current = controller;
		busy.current = true;
		void readSheet(controller.signal).then(sheet => { if (!controller.signal.aborted) accept(sheet); }).catch(failure => {
			if (!controller.signal.aborted) setError(errorMessage(failure, t));
		}).finally(() => { if (!controller.signal.aborted) { busy.current = false; setLoading(false); } });
		return () => controller.abort();
		// This sheet owns its request lifetime, independent of locale renders.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [api, semesterId]);
	useEffect(() => {
		const release = () => { dragStart.current = null; };
		// Resolve the cell under the pointer: text fields may capture the drag, so pointerenter is unreliable.
		const move = (event: PointerEvent) => {
			const start = dragStart.current;
			if (!start) return;
			const input = document.elementFromPoint(event.clientX, event.clientY)?.closest('td')?.querySelector<HTMLInputElement>('[data-cell]');
			if (!input || !table.current?.contains(input)) return;
			const [row, col] = input.dataset.cell!.split('-').map(Number);
			setSelection(previous => previous && previous.focus.row === row && previous.focus.col === col ? previous : {anchor: start, focus: {row, col}});
			if (row !== start.row || col !== start.col) {
				window.getSelection()?.removeAllRanges();
				if (document.activeElement !== table.current) table.current?.focus({preventScroll: true});
			}
		};
		window.addEventListener('pointermove', move); window.addEventListener('pointerup', release); window.addEventListener('blur', release);
		return () => { window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', release); window.removeEventListener('blur', release); };
	}, []);
	useEffect(() => {
		if (!menu) return;
		const close = (event: Event) => { if (!(event.target instanceof Node && document.querySelector('.jt-planner-menu')?.contains(event.target))) setMenu(null); };
		const escape = (event: globalThis.KeyboardEvent) => { if (event.key === 'Escape') setMenu(null); };
		window.addEventListener('pointerdown', close); window.addEventListener('scroll', close, true); window.addEventListener('keydown', escape);
		return () => { window.removeEventListener('pointerdown', close); window.removeEventListener('scroll', close, true); window.removeEventListener('keydown', escape); };
	}, [menu]);

	function clientId() { nextId.current++; return `new-${nextId.current}`; }
	function newRow(): PlannerRow {
		const start = semester?.startDate ?? '';
		return {clientId: clientId(), calendarId, semesterId, title: '', description: '', location: '', allDay: false, startsAt: `${start}T09:00`, endsAt: `${start}T10:00`, timezone: settings.timezone, status: 'draft'};
	}
	function edit(next: PlannerRow[]) {
		if (busy.current || uncertain) return;
		setRows(next); setError(''); setFeedback('');
	}
	function changeRow(index: number, next: PlannerRow) { edit(rows.map((row, i) => i === index ? next : row)); }
	function focusCell(cell: Cell, extend = false) {
		if (!rows[cell.row] || !columns[cell.col]) return;
		extending.current = true;
		setSelection(previous => ({anchor: extend && previous ? previous.anchor : cell, focus: cell}));
		table.current?.querySelector<HTMLInputElement>(`[data-cell="${cell.row}-${cell.col}"]`)?.focus();
		extending.current = false;
	}
	function addRow() {
		if (locked || busy.current || !semester || rows.length >= PLANNER_LIMIT) return;
		edit([...rows, newRow()]); setSelection({anchor: {row: rows.length, col: 1}, focus: {row: rows.length, col: 1}});
		requestAnimationFrame(() => table.current?.querySelector<HTMLInputElement>(`[data-cell="${rows.length}-1"]`)?.focus());
	}
	function duplicate() {
		if (locked || !selectedRows.length) return;
		if (rows.length + selectedRows.length > PLANNER_LIMIT) { setError(t('planner.limit')); return; }
		const copies = selectedRows.map(row => plannerRow({...row, id: undefined, revision: undefined, status: 'draft'}, clientId()));
		edit([...rows, ...copies]);
		setSelection({anchor: {row: rows.length, col: 0}, focus: {row: rows.length + copies.length - 1, col: columns.length - 1}});
	}
	function fillDown() {
		if (locked || !bounds || bounds.top === bounds.bottom) return;
		const values = Array.from({length: bounds.bottom - bounds.top + 1}, () => columns.slice(bounds.left, bounds.right + 1).map(column => cellValue(rows[bounds.top], column)));
		try { edit(pasteCells(rows, {row: bounds.top, col: bounds.left}, values, null)); } catch (failure) { pasteError(failure); }
	}
	function pasteError(failure: unknown) {
		const key = failure instanceof Error && ['pasteInvalid', 'pasteBounds', 'pasteSize', 'allDayTime'].includes(failure.message) ? failure.message : 'pasteInvalid';
		setError(t(`planner.${key}` as MessageKey));
	}
	function selectedTsv() {
		return bounds ? formatTsv(rows.slice(bounds.top, bounds.bottom + 1).map(row => columns.slice(bounds.left, bounds.right + 1).map(column => cellValue(row, column)))) : '';
	}
	function copy(event: ClipboardEvent) {
		if (!bounds || (event.target instanceof HTMLElement && event.target !== table.current && !event.target.hasAttribute('data-cell'))) return;
		const target = event.target as HTMLInputElement;
		if (target.selectionStart !== null && target.selectionStart !== target.selectionEnd && bounds.top === bounds.bottom && bounds.left === bounds.right) return;
		event.preventDefault();
		event.clipboardData.setData('text/plain', selectedTsv());
	}
	function pasteText(text: string) {
		if (locked || busy.current || !selection) return;
		try {
			const origin = bounds ? {row: bounds.top, col: bounds.left} : selection.focus;
			edit(pasteCells(rows, origin, parseTsv(text), selection, newRow));
		} catch (failure) { pasteError(failure); }
	}
	function paste(event: ClipboardEvent) {
		if (event.target instanceof HTMLElement && event.target !== table.current && !event.target.hasAttribute('data-cell')) return;
		event.preventDefault();
		pasteText(event.clipboardData.getData('text/plain'));
	}
	function removeRows() {
		if (locked || busy.current || !bounds) return;
		edit(toggleDeletion(rows, bounds.top, bounds.bottom)); setSelection(null); setDetails(null);
	}
	async function menuAction(action: 'copy' | 'paste' | 'fill' | 'duplicate' | 'remove') {
		setMenu(null);
		try {
			if (action === 'copy') await navigator.clipboard.writeText(selectedTsv());
			else if (action === 'paste') pasteText(await navigator.clipboard.readText());
			else if (action === 'fill') fillDown();
			else if (action === 'duplicate') duplicate();
			else removeRows();
		} catch { setError(t('planner.clipboardDenied')); }
	}
	function keyCell(event: KeyboardEvent<HTMLInputElement>, cell: Cell) {
		if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'd') { event.preventDefault(); fillDown(); return; }
		if (event.key === 'Tab') {
			const index = cell.row * columns.length + cell.col + (event.shiftKey ? -1 : 1);
			if (index >= 0 && index < rows.length * columns.length) { event.preventDefault(); focusCell({row: Math.floor(index / columns.length), col: index % columns.length}); }
			return;
		}
		const direction = {ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1]}[event.key];
		if (direction && (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey)) {
			const origin = event.shiftKey && selection ? selection.focus : cell;
			event.preventDefault(); focusCell({row: Math.max(0, Math.min(rows.length - 1, origin.row + direction[0])), col: Math.max(0, Math.min(columns.length - 1, origin.col + direction[1]))}, event.shiftKey);
		}
	}
	async function save() {
		if (busy.current || uncertain || !dirty || invalid) return;
		const signal = lifetime.current!.signal;
		busy.current = true; setWorking(true); setRemoving(false); setError(''); setFeedback('');
		let acknowledged = false;
		try {
			const payload = batchPayload(rows, baseline, semesterId);
			const result = await api.request<{events: {clientId: string; event: PlanningEvent}[]; deleted: number[]}>(`${path}/events/batch`, {method: 'POST', body: payload, signal});
			acknowledged = true;
			if (signal.aborted) return;
			if (!Array.isArray(result?.events) || result.events.length !== payload.events.length || new Set(result.events.map(item => item.clientId)).size !== result.events.length
				|| payload.events.some(row => !result.events.some(item => item.clientId === row.clientId && validEvent(item.event) && item.event.semesterId === semesterId && Number.isSafeInteger(item.event.id) && item.event.id > 0 && Number.isSafeInteger(item.event.revision) && item.event.revision > 0 && (row.id === undefined || row.id === item.event.id)))
				|| !Array.isArray(result.deleted) || result.deleted.length !== payload.deletions.length || payload.deletions.some(row => !result.deleted.includes(row.id))) throw new Error('badResponse');
			const canonical = await readSheet(signal);
			if (signal.aborted) return;
			if (result.events.some(item => !canonical.events.some(event => event.id === item.event.id && event.revision >= item.event.revision))
				|| canonical.events.some(event => result.deleted.includes(event.id))) throw new Error('badResponse');
			accept(canonical); setFeedback(t('planner.saved'));
		} catch (failure) {
			if (!signal.aborted) {
				setUncertain(acknowledged || !(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400);
				setError(failure instanceof Error && failure.message === 'badResponse' ? t('planner.badResponse') : errorMessage(failure, t));
			}
		} finally { if (!signal.aborted) { busy.current = false; setWorking(false); } }
	}
	async function reload() {
		if (busy.current) return;
		const signal = lifetime.current!.signal;
		busy.current = true; setWorking(true); setError(''); setReview(null);
		try {
			const canonical = await readSheet(signal);
			if (!signal.aborted) { if (uncertain) setReview(canonical); else accept(canonical); }
		} catch (failure) {
			if (signal.aborted) return;
			// An unconfirmed semester deletion is complete once the semester is gone.
			if (removing && failure instanceof ApiError && failure.status === 404) setLeaving(true);
			else setError(errorMessage(failure, t));
		} finally { if (!signal.aborted) { busy.current = false; setWorking(false); } }
	}
	async function deleteSemester() {
		if (busy.current || uncertain || !semester) return;
		const signal = lifetime.current!.signal;
		busy.current = true; setWorking(true); setConfirmDelete(false); setRemoving(true); setError(''); setFeedback('');
		try {
			await api.request<{deleted: true; events: number}>(path, {method: 'DELETE', query: {revision: String(semester.revision)}, signal});
			if (!signal.aborted) setLeaving(true);
		} catch (failure) {
			if (signal.aborted) return;
			if (failure instanceof ApiError && failure.status === 404) setLeaving(true);
			else {
				setUncertain(!(failure instanceof ApiError) || failure.status === 409 || failure.status >= 500 || failure.status < 400);
				setError(errorMessage(failure, t));
			}
		} finally { if (!signal.aborted) { busy.current = false; setWorking(false); } }
	}
	async function previewFile() {
		if (busy.current || locked || !file) return;
		const signal = lifetime.current!.signal;
		busy.current = true; setWorking(true); setError(''); setPreview(null);
		try {
			if (!/\.ics$/i.test(file.name) || file.size > IMPORT_LIMIT) throw new Error('importSize');
			const bytes = await file.arrayBuffer();
			if (signal.aborted) return;
			if (bytes.byteLength > IMPORT_LIMIT) throw new Error('importSize');
			let content: string;
			try { content = new TextDecoder('utf-8', {fatal: true}).decode(bytes); } catch { throw new Error('importSize'); }
			const result = await api.request<ImportPreview>('planning/import/preview', {method: 'POST', body: {calendarId, semesterId, content}, signal});
			if (signal.aborted) return;
			if (!Array.isArray(result?.events) || result.events.length > PLANNER_LIMIT || !result.events.every(event => validEvent(event) && event.calendarId === calendarId && event.semesterId === semesterId)
				|| !Array.isArray(result.warnings) || !result.warnings.every(warning => typeof warning === 'string') || !Number.isSafeInteger(result.total) || !Number.isSafeInteger(result.skipped) || result.skipped < 0 || result.total > PLANNER_LIMIT || result.total !== result.skipped + result.events.length) throw new Error('badResponse');
			setPreview(result);
		} catch (failure) { if (!signal.aborted) setError(failure instanceof Error && failure.message === 'importSize' ? t('planner.importSize') : errorMessage(failure, t)); }
		finally { if (!signal.aborted) { busy.current = false; setWorking(false); } }
	}
	function addImport() {
		if (locked || busy.current || !preview) return;
		if (rows.length + preview.events.length > PLANNER_LIMIT) { setError(t('planner.limit')); return; }
		edit([...rows, ...preview.events.map(event => plannerRow({...event, id: undefined, revision: undefined, status: 'draft'}, clientId()))]);
		setPreview(null); setFile(null); if (fileInput.current) fileInput.current.value = ''; setShowImport(false);
	}
	async function exportSaved() {
		if (busy.current || locked || dirty) return;
		const signal = lifetime.current!.signal;
		busy.current = true; setWorking(true); setError('');
		let objectUrl: string | null = null;
		try {
			const result = await api.request<{filename: string; content: string}>(`${path}/export`, {query: includeDrafts ? {includeDrafts: '1'} : {}, signal});
			if (signal.aborted) return;
			if (typeof result?.content !== 'string' || result.filename !== `semester-${semesterId}.ics`) throw new Error('badResponse');
			objectUrl = URL.createObjectURL(new Blob([result.content], {type: 'text/calendar;charset=utf-8'}));
			const link = document.createElement('a'); link.href = objectUrl; link.download = result.filename;
			document.body.append(link); link.click(); link.remove();
		} catch (failure) { if (!signal.aborted) setError(errorMessage(failure, t)); }
		finally { if (objectUrl) { const url = objectUrl; setTimeout(() => URL.revokeObjectURL(url), 1000); } if (!signal.aborted) { busy.current = false; setWorking(false); } }
	}
	function detailsError(index: number, field: keyof ReturnType<typeof rowErrors>) {
		return errors[index]?.[field] ? <small className="jt-planner-cell-error" id={`planner-${index}-${field}-error`}>{t(errors[index][field] as MessageKey)}</small> : null;
	}

	if (loading) return <Loading />;
	return <section className="jt-semester-planner" aria-labelledby="planner-title" aria-busy={working}>
		<header className="jt-page-heading"><div><Link className="jt-planner-back" to="/planning"><ArrowLeft size={16} aria-hidden="true" />{t('planning.title')}</Link><h1 id="planner-title">{t('planner.title')}</h1>{semester && <p className="jt-muted">{semester.title} · {semester.startDate} – {semester.endDate}</p>}</div><button type="button" className="jt-button" disabled={locked || !semester || !dirty || invalid} onClick={() => void save()}><Save size={17} aria-hidden="true" />{t('planner.save')}</button></header>
		{error && <Notice error><p>{error}</p>{!semester && <button className="jt-button jt-button--secondary" disabled={working} onClick={() => void reload()}>{t('planner.reload')}</button>}</Notice>}
		{feedback && <p className="jt-help" role="status">{feedback}</p>}
		{uncertain && <section className="jt-panel jt-planner-recovery"><p role="alert">{t(removing ? 'planner.deleteUncertain' : 'planner.uncertain')}</p><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => void reload()}>{t('planner.reload')}</button>{review && <><h2>{t('planner.review')}</h2><ReviewTable events={review.events} /><details><summary>{t('planner.localVersion')}</summary><ReviewTable events={rows} /></details><button type="button" className="jt-button" disabled={working} onClick={() => { if (!busy.current) accept(review); }}>{t('planner.useServer')}</button></>}</section>}
		{semester && <>
		<div className="jt-panel jt-planner-workspace">
			<div className="jt-planner-toolbar" role="toolbar" aria-label={t('planner.sheet')}>
				<div className="jt-planner-tools"><button type="button" className="jt-button jt-button--secondary" disabled={locked || rows.length >= PLANNER_LIMIT || !settings.calendars.length} onClick={addRow}><Plus size={17} aria-hidden="true" />{t('planner.add')}</button><button type="button" className="jt-icon-button" title={t('planner.duplicate')} aria-label={t('planner.duplicate')} disabled={locked || !selectedRows.length || rows.length + selectedRows.length > PLANNER_LIMIT} onClick={duplicate}><CopyPlus size={18} aria-hidden="true" /></button><button type="button" className="jt-icon-button" title={t('planner.fillDown')} aria-label={t('planner.fillDown')} disabled={locked || !bounds || bounds.top === bounds.bottom} onClick={fillDown}><ArrowDownToLine size={18} aria-hidden="true" /></button><button type="button" className="jt-icon-button" title={t('planner.removeRows')} aria-label={t('planner.removeRows')} disabled={locked || !selectedRows.length} onClick={removeRows}><Trash2 size={18} aria-hidden="true" /></button></div>
				<div className="jt-planner-tools"><span className="jt-small jt-muted" role="status">{t('planner.unsaved', {count: number(changes.length)})}</span><button type="button" className="jt-button jt-button--secondary" disabled={locked || !dirty} onClick={() => setConfirmDiscard(true)}>{t('planner.discard')}</button><button type="button" className="jt-button jt-button--secondary" disabled={locked} onClick={() => setShowImport(value => !value)}><Upload size={16} aria-hidden="true" />{t('planner.import')}</button></div>
			</div>
			<div className="jt-planner-scroll" ref={table} role="region" aria-label={t('planner.sheet')} tabIndex={0} onCopy={copy} onPaste={paste} onContextMenu={event => {
				// Spreadsheet cells own right-click: keep the selection and offer sheet actions instead of the OS menu.
				if (!(event.target instanceof HTMLElement) || !event.target.closest('td')?.querySelector('[data-cell]')) return;
				event.preventDefault();
				if (!locked) setMenu({x: Math.min(event.clientX, window.innerWidth - 230), y: Math.min(event.clientY, window.innerHeight - 260)});
			}}>
				<table className="jt-planner-table"><thead><tr><th scope="col">#</th>{columns.map(column => <th scope="col" key={column}>{t(headingKeys[column])}</th>)}<th scope="col">{t('planning.eventDetails')}</th></tr></thead><tbody>
				{!rows.length && <tr><td colSpan={8} className="jt-planner-empty">{t('planner.empty')}</td></tr>}
				{rows.map((row, index) => <Fragment key={row.clientId}><tr className={row.deleted ? 'jt-planner-row--deleted' : changes.includes(row) ? 'jt-planner-row--dirty' : undefined}><th scope="row"><span aria-label={t('planner.row', {number: index + 1})}>{index + 1}</span>{row.id === undefined && <span className="jt-planner-new" title={t('planner.newRow')} aria-label={t('planner.newRow')}>•</span>}{row.deleted && <span className="jt-planner-new" title={t('planner.deletedRow')} aria-label={t('planner.deletedRow')}><Trash2 size={12} aria-hidden="true" /></span>}</th>{columns.map((column, col) => {
					const selected = bounds && index >= bounds.top && index <= bounds.bottom && col >= bounds.left && col <= bounds.right;
					const cellError = errors[index][column];
					const time = column === 'startTime' || column === 'endTime';
					return <td key={column} className={`${selected ? 'jt-planner-cell--selected' : ''} ${cellError ? 'jt-planner-cell--invalid' : ''}`} onPointerDown={event => {
						if (locked) return;
						if (event.button === 2) { if (!selected) setSelection({anchor: {row: index, col}, focus: {row: index, col}}); return; }
						dragStart.current = event.pointerType === 'mouse' && event.button === 0 && !event.shiftKey ? {row: index, col} : null;
						if (event.shiftKey) { event.preventDefault(); setSelection(previous => ({anchor: previous?.anchor ?? {row: index, col}, focus: {row: index, col}})); }
						else setSelection({anchor: {row: index, col}, focus: {row: index, col}});
					}}>
						<div className="jt-field"><input data-cell={`${index}-${col}`} type="text" inputMode={time ? 'numeric' : 'text'} placeholder={row.allDay && time ? '—' : column === 'startDate' || column === 'endDate' ? 'YYYY-MM-DD' : time ? 'HH:MM' : undefined} aria-label={`${t(headingKeys[column])} · ${t('planner.row', {number: index + 1})}`} aria-invalid={Boolean(cellError)} aria-describedby={cellError ? `planner-${index}-${column}-error` : undefined} value={cellValue(row, column)} disabled={locked} readOnly={row.deleted || (row.allDay && time)} onFocus={() => { if (!extending.current) setSelection(previous => previous && previous.focus.row === index && previous.focus.col === col ? previous : {anchor: {row: index, col}, focus: {row: index, col}}); }} onKeyDown={event => keyCell(event, {row: index, col})} onChange={event => { try { changeRow(index, setCell(row, column, event.target.value)); } catch (failure) { pasteError(failure); } }} />{detailsError(index, column)}</div>
					</td>;
				})}<td><button type="button" className="jt-button jt-button--secondary" aria-label={t('planner.detailsFor', {number: index + 1})} aria-expanded={details === row.clientId} disabled={locked || row.deleted} onClick={() => setDetails(details === row.clientId ? null : row.clientId)}>{t(`planning.${row.status}`)}{Object.keys(errors[index]).some(field => !columns.includes(field as PlannerColumn)) && ' !'}</button></td></tr>
				{details === row.clientId && <tr><td colSpan={8}><fieldset className="jt-planner-details" disabled={locked}><legend>{t('planner.detailsFor', {number: index + 1})}</legend>
					<div className="jt-field"><label htmlFor={`planner-calendar-${index}`}>{t('planning.calendar')}</label><select id={`planner-calendar-${index}`} value={row.calendarId} aria-invalid={Boolean(errors[index].calendarId)} aria-describedby={errors[index].calendarId ? `planner-${index}-calendarId-error` : undefined} onChange={event => changeRow(index, {...row, calendarId: Number(event.target.value)})}>{settings.calendars.map(calendar => <option key={calendar.id} value={calendar.id}>{calendar.title}</option>)}</select>{detailsError(index, 'calendarId')}</div>
					<div className="jt-field"><label htmlFor={`planner-zone-${index}`}>{t('planning.timezone')}</label><input id={`planner-zone-${index}`} value={row.timezone} aria-invalid={Boolean(errors[index].timezone)} aria-describedby={errors[index].timezone ? `planner-${index}-timezone-error` : undefined} onChange={event => changeRow(index, {...row, timezone: event.target.value})} />{detailsError(index, 'timezone')}</div>
					<div className="jt-field"><label htmlFor={`planner-status-${index}`}>{t('planning.status')}</label><select id={`planner-status-${index}`} value={row.status} onChange={event => changeRow(index, {...row, status: event.target.value as EventDraft['status']})}>{(['draft', 'published', 'cancelled'] as const).map(status => <option key={status} value={status}>{t(`planning.${status}`)}</option>)}</select>{detailsError(index, 'status')}</div>
					<label className="jt-planner-choice"><input type="checkbox" checked={row.allDay} onChange={event => changeRow(index, {...row, ...changePlanningAllDay(row, event.target.checked), endDateInput: undefined})} />{t('planning.allDay')}</label>
					<div className="jt-field jt-planner-description"><label htmlFor={`planner-description-${index}`}>{t('planning.description')}</label><textarea id={`planner-description-${index}`} rows={3} value={row.description} aria-invalid={Boolean(errors[index].description)} aria-describedby={errors[index].description ? `planner-${index}-description-error` : undefined} onChange={event => changeRow(index, {...row, description: event.target.value})} />{detailsError(index, 'description')}{detailsError(index, 'semesterId')}</div>
				</fieldset></td></tr>}</Fragment>)}
				</tbody></table>
			</div>
		</div>
		{invalid && dirty && <p className="jt-help" role="status">{t('planner.validation')}</p>}
		{menu && <div className="jt-planner-menu" role="menu" aria-label={t('planner.sheet')} style={{left: menu.x, top: menu.y}}>
			<button type="button" role="menuitem" autoFocus disabled={!bounds} onClick={() => void menuAction('copy')}><Copy size={16} aria-hidden="true" />{t('planner.copy')}</button>
			<button type="button" role="menuitem" disabled={!selection} onClick={() => void menuAction('paste')}><ClipboardPaste size={16} aria-hidden="true" />{t('planner.paste')}</button>
			<button type="button" role="menuitem" disabled={!bounds || bounds.top === bounds.bottom} onClick={() => void menuAction('fill')}><ArrowDownToLine size={16} aria-hidden="true" />{t('planner.fillDown')}</button>
			<button type="button" role="menuitem" disabled={!selectedRows.length || rows.length + selectedRows.length > PLANNER_LIMIT} onClick={() => void menuAction('duplicate')}><CopyPlus size={16} aria-hidden="true" />{t('planner.duplicate')}</button>
			<button type="button" role="menuitem" disabled={!selectedRows.length} onClick={() => void menuAction('remove')}><Trash2 size={16} aria-hidden="true" />{t('planner.removeRows')}</button>
		</div>}
		{showImport && <section className="jt-panel jt-planner-import" aria-labelledby="planner-import-title"><h2 id="planner-import-title">{t('planner.import')}</h2><p className="jt-help">{t('planner.importHint')}</p><fieldset className="jt-planner-import-fields" disabled={locked}><div className="jt-field"><label htmlFor="planner-import-calendar">{t('planning.calendar')}</label><select id="planner-import-calendar" value={calendarId} onChange={event => { setCalendarId(Number(event.target.value)); setPreview(null); }}>{settings.calendars.map(calendar => <option value={calendar.id} key={calendar.id}>{calendar.title}</option>)}</select></div><div className="jt-field"><label htmlFor="planner-import-file">{t('planner.file')}</label><input ref={fileInput} id="planner-import-file" type="file" accept=".ics,text/calendar" onChange={event => { setFile(event.target.files?.[0] ?? null); setPreview(null); }} /></div><button className="jt-button jt-button--secondary" type="button" disabled={!file || !calendarId} onClick={() => void previewFile()}>{t('planner.preview')}</button></fieldset>
			{preview && <div className="jt-planner-preview"><h3>{t('planner.previewTitle')}</h3><p>{t('planner.importTotals', {total: number(preview.total), count: number(preview.events.length), skipped: number(preview.skipped)})}</p>{preview.warnings.length > 0 && <ul className="jt-planner-warnings">{preview.warnings.map((warning, index) => <li key={index}>{warning}</li>)}</ul>}<ReviewTable events={preview.events} /><button className="jt-button" type="button" disabled={locked || !preview.events.length || preview.events.length + rows.length > PLANNER_LIMIT} onClick={addImport}>{t('planner.addToSheet')}</button>{preview.events.length + rows.length > PLANNER_LIMIT && <p role="alert">{t('planner.limit')}</p>}</div>}
		</section>}
		<footer className="jt-planner-footer"><details><summary>{t('planner.help')}</summary><p>{t('planner.keyHelp')}</p></details><div className="jt-planner-export"><label className="jt-planner-choice"><input type="checkbox" checked={includeDrafts} disabled={locked} onChange={event => setIncludeDrafts(event.target.checked)} />{t('planner.includeDrafts')}</label><button className="jt-button jt-button--secondary" type="button" disabled={locked || dirty} onClick={() => void exportSaved()}><Download size={17} aria-hidden="true" />{t('planner.export')}</button>{dirty && <span className="jt-help">{t('planner.exportHint')}</span>}</div><button className="jt-button jt-planning-danger" type="button" disabled={locked} onClick={() => setConfirmDelete(true)}><Trash2 size={17} aria-hidden="true" />{t('planner.deleteSemester')}</button></footer>
		</>}
		{confirmDiscard && <Dialog title={t('planner.discard')} onCancel={() => setConfirmDiscard(false)}><p>{t('planner.confirmDiscard')}</p><div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => setConfirmDiscard(false)}>{t('profile.keepEditing')}</button><button type="button" className="jt-button" disabled={locked} onClick={() => { if (!busy.current && !uncertain) { setRows(baseline); setSelection(null); setDetails(null); setError(''); setFeedback(''); setConfirmDiscard(false); } }}>{t('planner.discard')}</button></div></Dialog>}
		{confirmDelete && semester && <Dialog title={t('planner.deleteSemester')} onCancel={() => setConfirmDelete(false)}><p>{t('planning.deleteSemesterConfirm', {title: semester.title, count: number(baseline.length)})}</p><div className="jt-form-actions"><button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => setConfirmDelete(false)}>{t('profile.keepEditing')}</button><button type="button" className="jt-button jt-planning-danger" disabled={locked} onClick={() => void deleteSemester()}><Trash2 size={17} aria-hidden="true" />{t('planner.deleteSemester')}</button></div></Dialog>}
		{blocker.state === 'blocked' && <Dialog title={t('profile.leaveTitle')} onCancel={() => blocker.reset()}><p>{t(working ? 'planning.working' : uncertain ? 'planner.uncertain' : 'profile.confirmLeave')}</p><div className="jt-form-actions"><button className="jt-button jt-button--secondary" autoFocus onClick={() => blocker.reset()}>{t('profile.keepEditing')}</button><button className="jt-button" disabled={working} onClick={() => blocker.proceed()}>{t('profile.discardLeave')}</button></div></Dialog>}
	</section>;
}

function ReviewTable({events}: {events: EventDraft[]}) {
	const {t} = useI18n();
	return <div className="jt-planner-review-list">{events.map((event, index) => <details key={index}><summary><strong>{event.title || '—'}</strong><span>{event.startsAt.replace('T', ' ')} – {event.allDay ? shiftPlanningDate(event.endsAt, -1) : event.endsAt.replace('T', ' ')} · {t(`planning.${event.status}`)}</span></summary><dl><dt>{t('planning.calendar')}</dt><dd>{event.calendarId}</dd><dt>{t('planning.timezone')}</dt><dd>{event.timezone}</dd><dt>{t('planning.allDay')}</dt><dd>{event.allDay ? '✓' : '—'}</dd><dt>{t('planning.location')}</dt><dd>{event.location || '—'}</dd><dt>{t('planning.description')}</dt><dd>{event.description || '—'}</dd></dl></details>)}</div>;
}
