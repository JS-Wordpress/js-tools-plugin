import {shiftPlanningDate, validPlanningDate} from './planning-types';
import type {EventDraft, PlanningEvent, PlanningSettings} from './planning-types';

export const PLANNER_LIMIT = 200;
export const IMPORT_LIMIT = 512 * 1024;
export const columns = ['startDate', 'title', 'startTime', 'endDate', 'endTime', 'location'] as const;
export type PlannerColumn = typeof columns[number];
export interface PlannerRow extends EventDraft { clientId: string; id?: number; revision?: number; endDateInput?: string; deleted?: boolean }
export interface Cell { row: number; col: number }
export interface Selection { anchor: Cell; focus: Cell }
export type RowErrors = Partial<Record<PlannerColumn | 'description' | 'timezone' | 'calendarId' | 'status' | 'semesterId', string>>;

function draftFields(row: EventDraft): EventDraft {
	const {calendarId, semesterId, title, description, location, allDay, startsAt, endsAt, timezone, status} = row;
	return {calendarId, semesterId, title, description, location, allDay, startsAt, endsAt, timezone, status};
}
export function plannerRow(event: EventDraft & Partial<PlanningEvent>, clientId: string): PlannerRow {
	return {...draftFields(event), clientId, ...(event.id === undefined ? {} : {id: event.id, revision: event.revision})};
}
export function selectionBounds(selection: Selection) {
	return {top: Math.min(selection.anchor.row, selection.focus.row), bottom: Math.max(selection.anchor.row, selection.focus.row), left: Math.min(selection.anchor.col, selection.focus.col), right: Math.max(selection.anchor.col, selection.focus.col)};
}

/** Strict bounded TSV, including Excel's quoted multiline cells. No evaluation. */
export function parseTsv(text: string): string[][] {
	if (new TextEncoder().encode(text).length > IMPORT_LIMIT) throw new Error('pasteSize');
	const rows: string[][] = [];
	let row: string[] = [], value = '', quoted = false, closed = false;
	for (let i = 0; i < text.length; i++) {
		const char = text[i];
		if (quoted) {
			if (char === '"') {
				if (text[i + 1] === '"') { value += '"'; i++; }
				else { quoted = false; closed = true; }
			} else value += char;
			continue;
		}
		if (char === '"' && !value && !closed) { quoted = true; continue; }
		if (char === '\t' || char === '\n' || char === '\r') {
			row.push(value); value = ''; closed = false;
			if (char !== '\t') {
				if (char === '\r' && text[i + 1] === '\n') i++;
				rows.push(row); row = [];
				if (rows.length > PLANNER_LIMIT) throw new Error('pasteSize');
			}
		} else {
			if (closed || char === '"') throw new Error('pasteInvalid');
			value += char;
		}
	}
	if (quoted) throw new Error('pasteInvalid');
	if (value || row.length || !rows.length || closed) { row.push(value); rows.push(row); }
	if (rows.length > PLANNER_LIMIT || rows[0].length > columns.length || rows.some(item => item.length !== rows[0].length)) throw new Error('pasteInvalid');
	return rows;
}
export function formatTsv(rows: string[][]): string {
	return rows.map(row => row.map(value => /[\t\r\n"]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value).join('\t')).join('\r\n');
}
export function cellValue(row: PlannerRow, column: PlannerColumn): string {
	switch (column) {
		case 'startDate': return row.startsAt.split('T')[0];
		case 'startTime': return row.allDay ? '' : row.startsAt.split('T')[1] ?? '';
		case 'endDate': return row.allDay ? row.endDateInput ?? shiftPlanningDate(row.endsAt, -1) : row.endsAt.split('T')[0];
		case 'endTime': return row.allDay ? '' : row.endsAt.split('T')[1] ?? '';
		default: return row[column];
	}
}
function clipboardValue(column: PlannerColumn, value: string): string {
	if (column === 'title' || column === 'location' || !value) return value;
	const text = value.trim();
	if (column === 'startDate' || column === 'endDate') {
		const swiss = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(text);
		const date = swiss ? `${swiss[3]}-${swiss[2].padStart(2, '0')}-${swiss[1].padStart(2, '0')}` : text;
		if (!validPlanningDate(date)) throw new Error('pasteInvalid');
		return date;
	}
	const time = /^(\d{1,2}):([0-5]\d)$/.exec(text);
	if (!time || Number(time[1]) > 23) throw new Error('pasteInvalid');
	return `${time[1].padStart(2, '0')}:${time[2]}`;
}
export function setCell(row: PlannerRow, column: PlannerColumn, value: string): PlannerRow {
	if (column === 'title' || column === 'location') return {...row, [column]: value};
	if ((column === 'startTime' || column === 'endTime') && row.allDay) {
		if (value) throw new Error('allDayTime');
		return row;
	}
	if (column === 'startDate') return {...row, startsAt: row.allDay ? value : `${value}T${cellValue(row, 'startTime')}`};
	if (column === 'endDate') {
		if (!row.allDay) return {...row, endsAt: `${value}T${cellValue(row, 'endTime')}`};
		const endsAt = shiftPlanningDate(value, 1);
		return {...row, endsAt, endDateInput: endsAt ? undefined : value};
	}
	if (column === 'startTime') return {...row, startsAt: `${cellValue(row, 'startDate')}T${value}`};
	return {...row, endsAt: `${cellValue(row, 'endDate')}T${value}`};
}
/** Pastes a rectangle; with createRow, rows missing below the sheet are appended as new drafts. */
export function pasteCells(rows: PlannerRow[], origin: Cell, cells: string[][], selection: Selection | null, createRow?: () => PlannerRow): PlannerRow[] {
	let values = cells;
	let start = origin;
	if (cells.length === 1 && cells[0].length === 1 && selection) {
		const bounds = selectionBounds(selection);
		start = {row: bounds.top, col: bounds.left};
		values = Array.from({length: bounds.bottom - bounds.top + 1}, () => Array(bounds.right - bounds.left + 1).fill(cells[0][0]));
	}
	const end = start.row + values.length;
	if (!values.length || !values[0].length || start.row < 0 || start.col < 0 || start.row >= Math.max(rows.length, 1) || end > PLANNER_LIMIT || (!createRow && end > rows.length) || start.col + values[0].length > columns.length || values.some(row => row.length !== values[0].length)) throw new Error('pasteBounds');
	const next = [...rows];
	while (next.length < end) next.push(createRow!());
	values.forEach((valuesRow, rowOffset) => valuesRow.forEach((value, colOffset) => {
		const index = start.row + rowOffset;
		next[index] = setCell(next[index], columns[start.col + colOffset], clipboardValue(columns[start.col + colOffset], value));
	}));
	return next;
}
export function changedRows(rows: PlannerRow[], baseline: PlannerRow[]): PlannerRow[] {
	const originals = new Map(baseline.filter(row => row.id !== undefined).map(row => [row.id, JSON.stringify(draftFields(row))]));
	return rows.filter(row => row.id === undefined || row.deleted || originals.get(row.id) !== JSON.stringify(draftFields(row)));
}
/** Unsaved rows in the range vanish; saved rows are marked for deletion, or restored when all are already marked. */
export function toggleDeletion(rows: PlannerRow[], top: number, bottom: number): PlannerRow[] {
	const deleted = !rows.slice(top, bottom + 1).every(row => row.id === undefined || row.deleted);
	return rows.flatMap((row, index) => index < top || index > bottom ? [row] : row.id === undefined ? [] : [{...row, deleted}]);
}
export function batchPayload(rows: PlannerRow[], baseline: PlannerRow[], semesterId: number) {
	const existingIds = rows.filter(row => row.id !== undefined).map(row => row.id);
	if (rows.length > PLANNER_LIMIT || new Set(rows.map(row => row.clientId)).size !== rows.length || new Set(existingIds).size !== existingIds.length) throw new Error('invalidRows');
	for (const row of rows) {
		if (!/^[A-Za-z0-9_-]{1,64}$/.test(row.clientId) || row.semesterId !== semesterId || !Number.isSafeInteger(semesterId) || semesterId < 1) throw new Error('invalidRows');
		if (row.id !== undefined && (!Number.isSafeInteger(row.id) || row.id < 1 || !Number.isSafeInteger(row.revision) || row.revision! < 1 || !baseline.some(original => original.id === row.id && original.revision === row.revision))) throw new Error('invalidRows');
		if (row.id === undefined && row.revision !== undefined) throw new Error('invalidRows');
	}
	const changes = changedRows(rows, baseline);
	return {
		events: changes.filter(row => !row.deleted).map(row => ({clientId: row.clientId, ...draftFields(row), ...(row.id === undefined ? {} : {id: row.id, revision: row.revision})})),
		deletions: changes.filter(row => row.deleted).map(row => ({id: row.id!, revision: row.revision!})),
	};
}
export function rowErrors(row: PlannerRow, settings: PlanningSettings, semesterId: number): RowErrors {
	const errors: RowErrors = {};
	if (row.deleted) return errors;
	const invalid = 'planner.invalidCell';
	if (!row.title.trim() || Array.from(row.title).length > 160) errors.title = invalid;
	if (Array.from(row.location).length > 300) errors.location = invalid;
	if (Array.from(row.description).length > 5000) errors.description = invalid;
	if (!settings.calendars.some(calendar => calendar.id === row.calendarId)) errors.calendarId = invalid;
	if (!['draft', 'published', 'cancelled'].includes(row.status)) errors.status = invalid;
	try { new Intl.DateTimeFormat('en', {timeZone: row.timezone}); } catch { errors.timezone = invalid; }
	if (!row.timezone) errors.timezone = invalid;
	if (!validPlanningDate(row.startsAt.slice(0, 10))) errors.startDate = invalid;
	if (!validPlanningDate(row.endsAt.slice(0, 10))) errors.endDate = invalid;
	if (row.allDay) {
		if (!/^\d{4}-\d{2}-\d{2}$/.test(row.startsAt)) errors.startDate = invalid;
		if (!/^\d{4}-\d{2}-\d{2}$/.test(row.endsAt)) errors.endDate = invalid;
	} else {
		if (!/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$/.test(row.startsAt)) errors.startTime = invalid;
		if (!/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$/.test(row.endsAt)) errors.endTime = invalid;
	}
	if (row.endsAt <= row.startsAt) { errors.endDate = invalid; if (!row.allDay) errors.endTime = invalid; }
	const semester = settings.semesters.find(item => item.id === semesterId);
	const finalDay = row.allDay || row.endsAt.endsWith('T00:00') ? shiftPlanningDate(row.endsAt.slice(0, 10), -1) : row.endsAt.slice(0, 10);
	if (row.semesterId !== semesterId || !semester) errors.semesterId = invalid;
	if (semester && row.startsAt.slice(0, 10) < semester.startDate) errors.startDate = 'planner.semesterBounds';
	if (semester && finalDay > semester.endDate) errors.endDate = 'planner.semesterBounds';
	return errors;
}
