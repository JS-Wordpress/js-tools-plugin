import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {stripTypeScriptTypes} from 'node:module';

const source = readFileSync(new URL('../../frontend/planning-types.ts', import.meta.url), 'utf8');
const {changePlanningAllDay, editablePlanning, validPlanningDraft} = await import(`data:text/javascript;base64,${Buffer.from(stripTypeScriptTypes(source)).toString('base64')}`);

const settings = {
	calendars: [{id: 1, title: 'Calendar', color: '#123456', visibility: 'internal', revision: 1}],
	semesters: [{id: 2, title: 'Semester', startDate: '2026-01-01', endDate: '2026-06-30', revision: 1}],
	timezone: 'Europe/Zurich',
	canManage: true,
};
const draft = {
	calendarId: 1, semesterId: 2, title: 'Event', description: '', location: '',
	allDay: false, startsAt: '2026-06-30T20:00', endsAt: '2026-07-01T00:00',
	timezone: 'Europe/Zurich', status: 'draft',
};

test('timed midnight end stays the exclusive all-day end date', () => {
	const converted = changePlanningAllDay(draft, true);
	assert.deepEqual(converted, {...draft, allDay: true, startsAt: '2026-06-30', endsAt: '2026-07-01'});
	assert.deepEqual(draft, {...converted, allDay: false, startsAt: '2026-06-30T20:00', endsAt: '2026-07-01T00:00'});
	assert.deepEqual(editablePlanning(converted), converted);
});

test('non-midnight ends include their date and use the following exclusive date', () => {
	for (const [endsAt, exclusiveEnd] of [
		['2026-06-30T23:59', '2026-07-01'],
		['2026-07-01T00:01', '2026-07-02'],
	]) {
		assert.equal(changePlanningAllDay({...draft, endsAt}, true).endsAt, exclusiveEnd);
	}
});

test('midnight conversion preserves validity at the inclusive semester boundary', () => {
	assert.equal(validPlanningDraft(draft, settings), true);
	assert.equal(validPlanningDraft(changePlanningAllDay(draft, true), settings), true);
});

test('non-midnight conversion preserves semester boundary acceptance and rejection', () => {
	for (const [endsAt, valid] of [['2026-06-30T23:59', true], ['2026-07-01T00:01', false]]) {
		const timed = {...draft, endsAt};
		assert.equal(validPlanningDraft(timed, settings), valid);
		assert.equal(validPlanningDraft(changePlanningAllDay(timed, true), settings), valid);
	}
});

test('inverse conversion retains the existing default times and exclusive-end contract', () => {
	const allDay = {...draft, allDay: true, startsAt: '2026-06-29', endsAt: '2026-07-01'};
	assert.deepEqual(changePlanningAllDay(allDay, false), {...draft, startsAt: '2026-06-29T09:00', endsAt: '2026-06-30T10:00'});
});

test('conversion keeps empty date fields empty', () => {
	for (const allDay of [true, false]) {
		assert.deepEqual(changePlanningAllDay({...draft, startsAt: '', endsAt: ''}, allDay), {...draft, allDay, startsAt: '', endsAt: ''});
	}
});
