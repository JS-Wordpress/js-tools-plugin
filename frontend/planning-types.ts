export interface PlanningCalendar {
	id: number;
	title: string;
	color: string;
	visibility: 'public' | 'internal';
	revision: number;
}
export interface PlanningSemester {
	id: number;
	title: string;
	startDate: string;
	endDate: string;
	revision: number;
	/** Present in the settings list only, for delete confirmations. */
	eventCount?: number;
}
export interface PlanningEvent {
	id: number;
	calendarId: number;
	semesterId: number | null;
	title: string;
	description: string;
	location: string;
	allDay: boolean;
	startsAt: string;
	endsAt: string;
	timezone: string;
	status: 'draft' | 'published' | 'cancelled';
	revision: number;
	uid: string;
	createdAt: string;
	updatedAt: string;
}
export interface PlanningSettings {
	calendars: PlanningCalendar[];
	semesters: PlanningSemester[];
	timezone: string;
	canManage: boolean;
}
export interface PlanningEventsPage { events: PlanningEvent[]; total: number; page: number; perPage: number }
export type CalendarDraft = Pick<PlanningCalendar, 'title' | 'color' | 'visibility'>;
export type SemesterDraft = Pick<PlanningSemester, 'title' | 'startDate' | 'endDate'>;
export type EventDraft = Pick<PlanningEvent, 'calendarId' | 'semesterId' | 'title' | 'description' | 'location' | 'allDay' | 'startsAt' | 'endsAt' | 'timezone' | 'status'>;
export type PlanningRecord = PlanningCalendar | PlanningSemester | PlanningEvent;
export type PlanningDraft = CalendarDraft | SemesterDraft | EventDraft;
export type PlanningKind = 'calendars' | 'semesters' | 'events';

export function editablePlanning(record: PlanningDraft): PlanningDraft {
	if ('calendarId' in record) {
		const { calendarId, semesterId, title, description, location, allDay, startsAt, endsAt, timezone, status } = record;
		return { calendarId, semesterId, title, description, location, allDay, startsAt, endsAt, timezone, status };
	}
	if ('color' in record) return { title: record.title, color: record.color, visibility: record.visibility };
	return { title: record.title, startDate: record.startDate, endDate: record.endDate };
}

export function validPlanningDate(value: string): boolean {
	return /^(20\d{2}|2100)-\d{2}-\d{2}$/.test(value) && Number.isFinite(Date.parse(`${value}T00:00:00Z`)) && new Date(`${value}T00:00:00Z`).toISOString().slice(0, 10) === value;
}
export function shiftPlanningDate(value: string, days: number): string {
	if (!validPlanningDate(value)) return '';
	const date = new Date(`${value}T00:00:00Z`);
	date.setUTCDate(date.getUTCDate() + days);
	return date.toISOString().slice(0, 10);
}
export function changePlanningAllDay(draft: EventDraft, allDay: boolean): EventDraft {
	return {
		...draft,
		allDay,
		startsAt: draft.startsAt ? allDay ? draft.startsAt.slice(0, 10) : `${draft.startsAt}T09:00` : '',
		endsAt: draft.endsAt ? allDay ? shiftPlanningDate(draft.endsAt.slice(0, 10), draft.endsAt.endsWith('T00:00') ? 0 : 1) : `${shiftPlanningDate(draft.endsAt, -1)}T10:00` : '',
	};
}
export function validPlanningRange(from: string, to: string): boolean {
	return validPlanningDate(from) && validPlanningDate(to) && from <= to && Date.parse(to) - Date.parse(from) <= 365 * 86400000;
}
export function validPlanningDraft(draft: PlanningDraft, settings: PlanningSettings): boolean {
	const length = (text: string) => Array.from(text).length;
	if (!draft.title.trim() || length(draft.title) > ('calendarId' in draft ? 160 : 100)) return false;
	if ('color' in draft) return /^#[0-9a-f]{6}$/i.test(draft.color) && ['public', 'internal'].includes(draft.visibility);
	if ('startDate' in draft) return validPlanningDate(draft.startDate) && validPlanningDate(draft.endDate) && draft.endDate >= draft.startDate;
	if (!settings.calendars.some(calendar => calendar.id === draft.calendarId) || length(draft.description) > 5000 || length(draft.location) > 300) return false;
	if (!['draft', 'published', 'cancelled'].includes(draft.status) || draft.endsAt <= draft.startsAt) return false;
	if (!validPlanningDate(draft.startsAt.slice(0, 10)) || !validPlanningDate(draft.endsAt.slice(0, 10))) return false;
	if (draft.allDay ? !/^\d{4}-\d{2}-\d{2}$/.test(draft.startsAt) || !/^\d{4}-\d{2}-\d{2}$/.test(draft.endsAt) : !/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$/.test(draft.startsAt) || !/^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$/.test(draft.endsAt)) return false;
	try { new Intl.DateTimeFormat('en', { timeZone: draft.timezone }); } catch { return false; }
	const semester = settings.semesters.find(item => item.id === draft.semesterId);
	const finalDay = draft.allDay || draft.endsAt.endsWith('T00:00') ? shiftPlanningDate(draft.endsAt.slice(0, 10), -1) : draft.endsAt.slice(0, 10);
	return draft.semesterId === null || Boolean(semester && draft.startsAt.slice(0, 10) >= semester.startDate && finalDay <= semester.endDate);
}
