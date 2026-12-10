import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {stripTypeScriptTypes} from 'node:module';

const moduleUrl = source => `data:text/javascript;base64,${Buffer.from(stripTypeScriptTypes(source)).toString('base64')}`;
const types = moduleUrl(readFileSync(new URL('../../frontend/planning-types.ts', import.meta.url), 'utf8'));
const source = readFileSync(new URL('../../frontend/semester-planner.ts', import.meta.url), 'utf8').replace("'./planning-types'", JSON.stringify(types));
const {parseTsv, formatTsv, selectionBounds, pasteCells, setCell, cellValue, changedRows, batchPayload, plannerRow, rowErrors, toggleDeletion} = await import(moduleUrl(source));
const settings = {calendars: [{id: 1}], semesters: [{id: 2, startDate: '2026-01-01', endDate: '2026-06-30'}], timezone: 'Europe/Zurich'};
const event = {id: 9, revision: 3, uid: 'private', createdAt: 'private', updatedAt: 'private', calendarId: 1, semesterId: 2, title: 'Camp', description: 'Keep\nthis', location: 'Forest', allDay: false, startsAt: '2026-06-29T09:00', endsAt: '2026-06-30T17:00', timezone: 'Europe/Zurich', status: 'published'};

test('TSV quotes tabs, newlines and quotes and preserves empty cells', () => {
	const cells = [['a\tb', 'say "hello"', 'line\nbreak', ''], ['', '=not a formula', '', 'last']];
	assert.deepEqual(parseTsv(formatTsv(cells)), cells);
	assert.deepEqual(parseTsv('a\tb\r\nc\td\r\n'), [['a', 'b'], ['c', 'd']]);
	assert.throws(() => parseTsv('"unclosed'));
	assert.throws(() => parseTsv('a\tb\nc'));
	assert.throws(() => parseTsv('"a"garbage'));
});

test('selection is normalized and bounded', () => {
	assert.deepEqual(selectionBounds({anchor: {row: 3, col: 5}, focus: {row: 1, col: 2}}), {top: 1, bottom: 3, left: 2, right: 5});
});

test('paste edits rectangle without destroying multiday or hidden semantics', () => {
	const row = plannerRow(event, 'existing-9');
	const result = pasteCells([row], {row: 0, col: 1}, [['Changed', '10:30']], null);
	assert.equal(result[0].startsAt, '2026-06-29T10:30');
	assert.equal(result[0].endsAt, event.endsAt);
	assert.equal(result[0].description, event.description);
	assert.equal(result[0].status, 'published');
	assert.equal(row.title, 'Camp');
	assert.throws(() => pasteCells([row], {row: 0, col: 5}, [['a', 'overflow']], null));
	assert.throws(() => pasteCells([row], {row: 1, col: 0}, [['overflow']], null));
});

test('Excel paste appends missing draft rows without mutating the existing sheet', () => {
	const rows = [plannerRow(event, 'a')];
	let nextId = 0;
	const fresh = () => plannerRow({...event, id: undefined, revision: undefined, status: 'draft'}, `new-${++nextId}`);
	const result = pasteCells(rows, {row: 0, col: 1}, [['First'], ['Second']], null, fresh);
	assert.equal(result.length, 2);
	assert.equal(result[1].title, 'Second');
	assert.equal(result[1].status, 'draft');
	assert.equal(result[1].id, undefined);
	assert.equal(result[1].revision, undefined);
	assert.equal(rows.length, 1);
	assert.equal(rows[0].title, 'Camp');
	assert.throws(() => pasteCells(rows, {row: 199, col: 1}, [['First'], ['Second']], null, fresh));
	assert.throws(() => pasteCells(rows, {row: 0, col: 0}, [['2026-06-01'], ['invalid']], null, fresh));
	assert.equal(rows[0].startsAt, event.startsAt);
});

test('single pasted value fills the selected rectangle', () => {
	const rows = [plannerRow(event, 'a'), plannerRow({...event, id: 10}, 'b')];
	const selection = {anchor: {row: 0, col: 1}, focus: {row: 1, col: 1}};
	assert.deepEqual(pasteCells(rows, {row: 0, col: 1}, [['Same']], selection).map(row => row.title), ['Same', 'Same']);
});

test('all-day visible end is inclusive and paste restores exclusive storage', () => {
	const row = plannerRow({...event, allDay: true, startsAt: '2026-06-29', endsAt: '2026-07-01'}, 'a');
	assert.equal(cellValue(row, 'endDate'), '2026-06-30');
	assert.equal(pasteCells([row], {row: 0, col: 3}, [['2026-06-29']], null)[0].endsAt, '2026-06-30');
	assert.throws(() => pasteCells([row], {row: 0, col: 2}, [['12:00']], null));
	assert.deepEqual(rowErrors(row, settings, 2), {});
});

test('dirty and payload include only changed rows with safe exact metadata', () => {
	const baseline = [plannerRow(event, 'a')];
	assert.equal(changedRows(baseline, baseline).length, 0);
	const modified = {...baseline[0], location: 'New'};
	const fresh = plannerRow({...event, id: undefined, revision: undefined, status: 'draft'}, 'new-1');
	const payload = batchPayload([modified, fresh], baseline, 2);
	assert.equal(payload.events.length, 2);
	assert.equal(payload.events[0].revision, 3);
	assert.equal(payload.events[0].id, 9);
	assert.equal(payload.events[1].status, 'draft');
	assert.ok(!('id' in payload.events[1]));
	assert.ok(!('revision' in payload.events[1]));
	for (const row of payload.events) for (const forbidden of ['uid', 'createdAt', 'updatedAt']) assert.ok(!(forbidden in row));
	assert.throws(() => batchPayload([{...modified, semesterId: 3}], baseline, 2));
	assert.throws(() => batchPayload([{...modified, revision: undefined}], baseline, 2));
	assert.throws(() => batchPayload([modified, {...fresh, clientId: modified.clientId}], baseline, 2));
});

test('clipboard normalizes validated Swiss dates and short-hour times without guessing', () => {
	const rows = [plannerRow(event, 'a')];
	const pasted = pasteCells(rows, {row: 0, col: 0}, [['1.6.2026', 'Event', '9:05', '02.06.2026', '17:00']], null)[0];
	assert.equal(pasted.startsAt, '2026-06-01T09:05');
	assert.equal(pasted.endsAt, '2026-06-02T17:00');
	assert.equal(pasteCells(rows, {row: 0, col: 0}, [['2026-02-28']], null)[0].startsAt, '2026-02-28T09:00');
	for (const date of ['06/01/2026', '46234', '31.2.2026', '2026-02-30', '1.13.2026']) assert.throws(() => pasteCells(rows, {row: 0, col: 0}, [[date]], null));
	for (const time of ['25:00', '9:5', '12pm', '0.5']) assert.throws(() => pasteCells(rows, {row: 0, col: 2}, [[time]], null));
});

test('editing partial dates preserves times and the raw all-day end date until valid', () => {
	const row = plannerRow(event, 'a');
	const partial = setCell(row, 'startDate', '202');
	assert.equal(cellValue(partial, 'startDate'), '202');
	assert.equal(cellValue(partial, 'startTime'), '09:00');
	assert.equal(setCell(partial, 'startDate', '2026-06-01').startsAt, '2026-06-01T09:00');
	const allDay = plannerRow({...event, allDay: true, startsAt: '2026-06-29', endsAt: '2026-07-01'}, 'b');
	const endPartial = setCell(allDay, 'endDate', '202');
	assert.equal(cellValue(endPartial, 'endDate'), '202');
	assert.ok(rowErrors(endPartial, settings, 2).endDate);
	const repaired = setCell(endPartial, 'endDate', '2026-06-30');
	assert.equal(repaired.endsAt, '2026-07-01');
	assert.equal(cellValue(repaired, 'endDate'), '2026-06-30');
	assert.equal(changedRows([repaired], [allDay]).length, 0);
});

test('clipboard and payload reject oversized, duplicate and unsafe metadata', () => {
	const row = plannerRow(event, 'a');
	assert.throws(() => parseTsv('a'.repeat(512 * 1024 + 1)));
	assert.throws(() => parseTsv(Array(201).fill('a').join('\n')));
	assert.throws(() => batchPayload([{...row, clientId: '<script>'}], [row], 2));
	assert.throws(() => batchPayload([{...row, id: undefined, revision: 1}], [row], 2));
	assert.throws(() => batchPayload(Array.from({length: 201}, (_, index) => ({...row, id: undefined, revision: undefined, clientId: `new-${index}`})), [row], 2));
	assert.throws(() => batchPayload([row, {...row, clientId: 'b'}], [row], 2));
});

test('validation identifies cells and semester limits rather than normalizing invalid input', () => {
	const row = plannerRow(event, 'a');
	assert.deepEqual(rowErrors(row, settings, 2), {});
	const errors = rowErrors({...row, title: '', startsAt: '2026-02-30T25:00', timezone: 'Invalid/Zone'}, settings, 2);
	assert.ok(errors.title);
	assert.ok(errors.startDate);
	assert.ok(errors.startTime);
	assert.ok(errors.timezone);
	assert.ok(rowErrors({...row, endsAt: '2026-07-01T00:01'}, settings, 2).endDate);
});

test('removing rows drops unsaved drafts, toggles saved rows and sends deletions instead of upserts', () => {
	const saved = plannerRow(event, 'a');
	const other = plannerRow({...event, id: 10, revision: 1}, 'b');
	const fresh = plannerRow({...event, id: undefined, revision: undefined, title: ''}, 'new-1');
	const marked = toggleDeletion([saved, fresh, other], 0, 1);
	assert.deepEqual(marked.map(row => [row.clientId, Boolean(row.deleted)]), [['a', true], ['b', false]]);
	assert.deepEqual(rowErrors({...marked[0], title: ''}, settings, 2), {});
	assert.deepEqual(changedRows(marked, [saved, other]).map(row => row.clientId), ['a']);
	assert.deepEqual(batchPayload(marked, [saved, other], 2), {events: [], deletions: [{id: 9, revision: 3}]});
	assert.deepEqual(toggleDeletion(marked, 0, 1).map(row => Boolean(row.deleted)), [true, true]);
	const restored = toggleDeletion(marked, 0, 0);
	assert.equal(changedRows(restored, [saved, other]).length, 0);
	assert.throws(() => batchPayload([{...marked[0], revision: 2}], [saved], 2));
});
