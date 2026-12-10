import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {stripTypeScriptTypes} from 'node:module';

const moduleUrl = source => `data:text/javascript;base64,${Buffer.from(stripTypeScriptTypes(source)).toString('base64')}`;
const read = name => readFileSync(new URL(`../../frontend/${name}`, import.meta.url), 'utf8');
const {createItems, exifTakenAt, fileProblem, isUploading, needsResize, nextUploads, scaledSize, sha256Hex, uploadOutcome, uploadReducer, uploadSummary} = await import(moduleUrl(read('gallery-upload.ts')));
const {mergePhotos, passwordProblem, storageAccepts, validGalleryDraft} = await import(moduleUrl(read('gallery-types.ts')));

const MiB = 1024 * 1024;
const file = (name, type = 'image/jpeg', size = MiB) => ({name, type, size});
const ids = queue => queue.map(item => `${item.name}:${item.state}`);
function run(queue, ...actions) { return actions.reduce(uploadReducer, queue); }

test('client validation accepts only JPEG, PNG and WebP within the server limit', () => {
	assert.equal(fileProblem(file('a.jpg'), 25 * MiB), null);
	assert.equal(fileProblem(file('a.png', 'image/png'), 25 * MiB), null);
	assert.equal(fileProblem(file('a.webp', 'image/webp'), 25 * MiB), null);
	assert.equal(fileProblem(file('a.JPEG', ''), 25 * MiB), null, 'missing MIME type falls back to the extension');
	assert.equal(fileProblem(file('a.heic', 'image/heic'), 25 * MiB), 'type');
	assert.equal(fileProblem(file('a.gif', 'image/gif'), 25 * MiB), 'type');
	assert.equal(fileProblem(file('a.jpg', 'image/jpeg', 0), 25 * MiB), 'size');
	assert.equal(fileProblem(file('a.jpg', 'image/jpeg', 25 * MiB + 1), 25 * MiB), 'size');
	assert.equal(fileProblem(file('a.jpg', 'image/jpeg', 25 * MiB), 25 * MiB), null);
});

test('invalid files become final failures and never start', () => {
	const queue = createItems([file('ok.jpg'), file('big.jpg', 'image/jpeg', 30 * MiB), file('x.gif', 'image/gif')], 25 * MiB, 1);
	assert.deepEqual(ids(queue), ['ok.jpg:waiting', 'big.jpg:failed', 'x.gif:failed']);
	assert.equal(queue[1].error.code, 'size');
	assert.equal(queue[1].retryable, false);
	assert.deepEqual(nextUploads(queue), [queue[0].id]);
	assert.equal(new Set(createItems([file('a.jpg'), file('a.jpg')], MiB, 7).map(item => item.id)).size, 2);
});

test('the queue runs at most two files at once in selection order', () => {
	let queue = createItems([file('1.jpg'), file('2.jpg'), file('3.jpg')], 25 * MiB, 1);
	assert.deepEqual(nextUploads(queue).length, 2);
	queue = run(queue, {type: 'start', id: queue[0].id}, {type: 'start', id: queue[1].id});
	assert.deepEqual(nextUploads(queue), []);
	queue = run(queue, {type: 'hashed', id: queue[0].id, hash: 'a', known: new Set()});
	assert.equal(queue[0].state, 'uploading');
	assert.deepEqual(nextUploads(queue), [], 'uploading still occupies a slot');
	queue = run(queue, {type: 'uploaded', id: queue[0].id, duplicate: false});
	assert.deepEqual(nextUploads(queue), [queue[2].id]);
	assert.equal(isUploading(queue), true);
});

test('known hashes and already uploaded twins are skipped without a request', () => {
	let queue = createItems([file('1.jpg'), file('2.jpg'), file('3.jpg')], 25 * MiB, 1);
	const known = new Set(['existing']);
	queue = run(queue,
		{type: 'start', id: queue[0].id}, {type: 'hashed', id: queue[0].id, hash: 'existing', known},
		{type: 'start', id: queue[1].id}, {type: 'hashed', id: queue[1].id, hash: 'new', known},
		{type: 'uploaded', id: queue[1].id, duplicate: false},
		{type: 'start', id: queue[2].id}, {type: 'hashed', id: queue[2].id, hash: 'new', known});
	assert.deepEqual(ids(queue), ['1.jpg:skipped', '2.jpg:done', '3.jpg:skipped']);
	assert.equal(isUploading(queue), false);
});

test('without a hash the upload proceeds and a server duplicate counts as skipped', () => {
	let queue = createItems([file('1.jpg')], 25 * MiB, 1);
	queue = run(queue, {type: 'start', id: queue[0].id}, {type: 'hashed', id: queue[0].id, hash: null, known: new Set()});
	assert.equal(queue[0].state, 'uploading');
	queue = run(queue, {type: 'uploaded', id: queue[0].id, duplicate: true});
	assert.equal(queue[0].state, 'skipped');
});

test('outcome classification: validation is final, conflicts, server and network errors are retryable', () => {
	for (const status of [400, 404, 413, 415, 422]) assert.equal(uploadOutcome(status), 'final', String(status));
	for (const status of [null, 0, 401, 403, 408, 409, 429, 500, 502, 503]) assert.equal(uploadOutcome(status), 'retry', String(status));
});

test('retry only re-queues retryable failures and keeps the file', () => {
	let queue = createItems([file('1.jpg'), file('2.jpg'), file('x.gif', 'image/gif')], 25 * MiB, 1);
	queue = run(queue,
		{type: 'start', id: queue[0].id}, {type: 'hashed', id: queue[0].id, hash: 'h1', known: new Set()},
		{type: 'failed', id: queue[0].id, message: 'Server busy', final: false},
		{type: 'start', id: queue[1].id}, {type: 'failed', id: queue[1].id, message: 'Not an image', final: true});
	assert.deepEqual(ids(queue), ['1.jpg:failed', '2.jpg:failed', 'x.gif:failed']);
	assert.equal(queue[0].error.message, 'Server busy');
	const retried = run(queue, {type: 'retry'});
	assert.deepEqual(ids(retried), ['1.jpg:waiting', '2.jpg:failed', 'x.gif:failed']);
	assert.equal(retried[0].error, null);
	assert.equal(retried[0].file, queue[0].file);
	assert.deepEqual(ids(run(queue, {type: 'retry', id: queue[1].id})), ids(queue), 'final failures cannot be retried');
});

test('stale or out-of-order events do not corrupt finished items', () => {
	let queue = createItems([file('1.jpg')], 25 * MiB, 1);
	const id = queue[0].id;
	assert.equal(run(queue, {type: 'uploaded', id, duplicate: false})[0].state, 'waiting');
	queue = run(queue, {type: 'start', id}, {type: 'hashed', id, hash: 'h', known: new Set()}, {type: 'uploaded', id, duplicate: false});
	assert.equal(run(queue, {type: 'failed', id, message: 'late', final: false})[0].state, 'done');
	assert.equal(run(queue, {type: 'start', id})[0].state, 'done');
});

test('clear keeps active and retryable work, summary reports overall progress', () => {
	let queue = createItems([file('1.jpg'), file('2.jpg'), file('3.jpg'), file('4.jpg'), file('x.gif', 'image/gif')], 25 * MiB, 1);
	queue = run(queue,
		{type: 'start', id: queue[0].id}, {type: 'hashed', id: queue[0].id, hash: 'a', known: new Set()}, {type: 'uploaded', id: queue[0].id, duplicate: false},
		{type: 'start', id: queue[1].id}, {type: 'hashed', id: queue[1].id, hash: 'b', known: new Set(['b'])},
		{type: 'start', id: queue[2].id}, {type: 'failed', id: queue[2].id, message: 'offline', final: false});
	assert.deepEqual(uploadSummary(queue), {total: 5, done: 1, skipped: 1, failed: 2, retryable: 1, active: 0, waiting: 1, settled: 4, percent: 80});
	assert.deepEqual(ids(run(queue, {type: 'clear'})), ['3.jpg:failed', '4.jpg:waiting']);
	assert.deepEqual(uploadSummary([]), {total: 0, done: 0, skipped: 0, failed: 0, retryable: 0, active: 0, waiting: 0, settled: 0, percent: 0});
});

test('SHA-256 hex matches the server hash and is skipped without Web Crypto', async () => {
	const blob = new Blob(['abc']);
	assert.equal(await sha256Hex(blob, globalThis.crypto.subtle), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
	assert.equal(await sha256Hex(blob, null), null);
});

test('gallery drafts mirror the server title, date and publish rules', () => {
	const draft = {title: ' Sommerlager ', date: '2026-07-04', status: 'draft'};
	assert.equal(validGalleryDraft(draft, false), true);
	assert.equal(validGalleryDraft({...draft, status: 'published'}, false), false);
	assert.equal(validGalleryDraft({...draft, status: 'published'}, true), true);
	assert.equal(validGalleryDraft({...draft, title: '  '}, true), false);
	assert.equal(validGalleryDraft({...draft, title: 'x'.repeat(121)}, true), false);
	assert.equal(validGalleryDraft({...draft, date: '2026-02-30'}, true), false);
	assert.equal(passwordProblem('short', 'short'), 'short');
	assert.equal(passwordProblem('long enough', 'long enougH'), 'mismatch');
	assert.equal(passwordProblem('long enough', 'long enough'), null);
	assert.equal(passwordProblem('x'.repeat(201), 'x'.repeat(201)), 'long');
	assert.deepEqual(['private', 'protected', 'exposed', 'unverified', 'unwritable'].map(status => storageAccepts({status})), [true, true, false, false, false]);
});

test('photo merge keeps server order and replaces duplicates by id', () => {
	const photo = (id, takenAt) => ({id, takenAt});
	const merged = mergePhotos([photo(3, '2026-01-02 10:00:00'), photo(1, '2026-01-01 10:00:00')], [photo(2, '2026-01-02 10:00:00'), {...photo(1, '2026-01-01 10:00:00'), sourceHash: 'new'}]);
	assert.deepEqual(merged.map(item => item.id), [1, 2, 3]);
	assert.equal(merged[0].sourceHash, 'new');
});

test('photos are downscaled in the browser only when it saves real bandwidth', () => {
	assert.equal(needsResize({type: 'image/jpeg', size: 6 * MiB}, 4032, 3024), true, 'phone photo');
	assert.equal(needsResize({type: 'image/jpeg', size: 6 * MiB}, 2560, 1440), false, 'already small enough');
	assert.equal(needsResize({type: 'image/png', size: 3 * MiB}, 1600, 1200), true, 'large PNG becomes JPEG');
	assert.equal(needsResize({type: 'image/webp', size: MiB}, 1600, 1200), false);
	assert.deepEqual(scaledSize(4032, 3024), {width: 2560, height: 1920});
	assert.deepEqual(scaledSize(3024, 4032), {width: 1920, height: 2560});
	assert.deepEqual(scaledSize(1200, 800), {width: 1200, height: 800}, 'never upscales');
});

/** Minimal JPEG: SOI, optional APP0, APP1 Exif with IFD0 -> Exif IFD -> DateTimeOriginal. */
function jpegWithExif(date, little = true, {app0 = true, tag = 0x9003} = {}) {
	const u16 = value => little ? [value & 255, value >> 8] : [value >> 8, value & 255];
	const u32 = value => little ? [value & 255, (value >> 8) & 255, (value >> 16) & 255, value >>> 24] : [value >>> 24, (value >> 16) & 255, (value >> 8) & 255, value & 255];
	const ascii = [...Buffer.from(`${date}\0`, 'latin1')];
	// TIFF: header(8) IFD0 at 8: count(2) + 1 entry(12) + next(4) = 18 -> Exif IFD at 26: 2 + 12 + 4 = 18 -> data at 44.
	const tiff = [...(little ? [0x49, 0x49] : [0x4d, 0x4d]), ...u16(42), ...u32(8),
		...u16(1), ...u16(0x8769), ...u16(4), ...u32(1), ...u32(26), ...u32(0),
		...u16(1), ...u16(tag), ...u16(2), ...u32(ascii.length), ...u32(44), ...u32(0),
		...ascii];
	const app1 = [...Buffer.from('Exif\0\0', 'latin1'), ...tiff];
	const segments = [0xff, 0xd8, ...(app0 ? [0xff, 0xe0, 0, 16, ...Buffer.from('JFIF\0', 'latin1'), 1, 1, 0, 0, 1, 0, 1, 0, 0] : []), 0xff, 0xe1, ...u16be(app1.length + 2), ...app1, 0xff, 0xda, 0, 2];
	return new Uint8Array(segments);
}
function u16be(value) { return [value >> 8, value & 255]; }

test('capture time is read from the original JPEG before resizing drops EXIF', () => {
	assert.equal(exifTakenAt(jpegWithExif('2024:05:06 07:08:09')), '2024-05-06T07:08:09');
	assert.equal(exifTakenAt(jpegWithExif('2024:05:06 07:08:09', false)), '2024-05-06T07:08:09', 'big endian');
	assert.equal(exifTakenAt(jpegWithExif('2024:05:06 07:08:09', true, {app0: false})), '2024-05-06T07:08:09');
	assert.equal(exifTakenAt(jpegWithExif('2024:05:06 07:08:09', true, {tag: 0x9004})), null, 'only DateTimeOriginal');
	for (const invalid of ['2024:02:30 10:00:00', '1999:12:31 23:59:59', '2101:01:01 00:00:00', '2024:01:02 24:00:00', '0000:00:00 00:00:00', '    :  :     :  :  ']) {
		assert.equal(exifTakenAt(jpegWithExif(invalid)), null, invalid);
	}
	assert.equal(exifTakenAt(new Uint8Array([0x89, 0x50, 0x4e, 0x47])), null, 'not a JPEG');
	const truncated = jpegWithExif('2024:05:06 07:08:09');
	for (let length = 0; length < truncated.length - 4; length += 3) {
		assert.equal(exifTakenAt(truncated.slice(0, length)), null, `truncated at ${length}`);
	}
	const corrupt = jpegWithExif('2024:05:06 07:08:09');
	corrupt[corrupt.length - 40] = 0xff;
	assert.doesNotThrow(() => exifTakenAt(corrupt));
});
