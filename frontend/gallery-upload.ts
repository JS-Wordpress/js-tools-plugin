export const UPLOAD_CONCURRENCY = 2;
/** Above the server's 2048px web size, so the server still does the final resize. */
const RESIZE_EDGE = 2560;
const RESIZE_QUALITY = 0.9;
const LARGE_NON_JPEG = 2 * 1024 * 1024;
const EXIF_SCAN_BYTES = 128 * 1024;
const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const ACCEPTED_EXTENSIONS = /\.(jpe?g|png|webp)$/i;

export type UploadState = 'waiting' | 'preparing' | 'uploading' | 'done' | 'skipped' | 'failed';
export interface UploadError { code: 'type' | 'size' | 'request'; message: string }
export interface UploadFile { name: string; type: string; size: number }
export interface UploadItem<F extends UploadFile = File> {
	id: string;
	file: F;
	name: string;
	size: number;
	state: UploadState;
	hash: string | null;
	error: UploadError | null;
	retryable: boolean;
}
export type UploadAction =
	| {type: 'start'; id: string}
	| {type: 'hashed'; id: string; hash: string | null; known: ReadonlySet<string>}
	| {type: 'uploaded'; id: string; duplicate: boolean}
	| {type: 'failed'; id: string; message: string; final: boolean}
	| {type: 'retry'; id?: string}
	| {type: 'clear'};

/** Mirrors the server limits so obviously invalid files never use a request slot. */
export function fileProblem(file: UploadFile, maxBytes: number): 'type' | 'size' | null {
	// Some pickers report an empty MIME type; the server still decodes and verifies the bytes.
	const typeOk = file.type ? ACCEPTED_TYPES.includes(file.type) : ACCEPTED_EXTENSIONS.test(file.name);
	if (!typeOk) return 'type';
	return file.size > 0 && file.size <= maxBytes ? null : 'size';
}

export function createItems<F extends UploadFile>(files: F[], maxBytes: number, firstId: number): UploadItem<F>[] {
	return files.map((file, index) => {
		const problem = fileProblem(file, maxBytes);
		return {id: `upload-${firstId + index}`, file, name: file.name, size: file.size, state: problem ? 'failed' : 'waiting', hash: null,
			error: problem ? {code: problem, message: ''} : null, retryable: false};
	});
}

export function nextUploads(queue: UploadItem<UploadFile>[], concurrency = UPLOAD_CONCURRENCY): string[] {
	const active = queue.filter(item => item.state === 'preparing' || item.state === 'uploading').length;
	return queue.filter(item => item.state === 'waiting').slice(0, Math.max(0, concurrency - active)).map(item => item.id);
}

export function isUploading(queue: UploadItem<UploadFile>[]): boolean {
	return queue.some(item => item.state === 'waiting' || item.state === 'preparing' || item.state === 'uploading');
}

/**
 * Upload outcomes: rejected input is final; anything else may or may not have been stored.
 * Retrying those is safe because the server deduplicates by content hash per gallery.
 */
export function uploadOutcome(status: number | null): 'final' | 'retry' {
	if (status === null || status < 400 || status >= 500) return 'retry';
	return [401, 403, 408, 409, 429].includes(status) ? 'retry' : 'final';
}

function transition<F extends UploadFile>(item: UploadItem<F>, action: UploadAction, queue: UploadItem<F>[]): UploadItem<F> {
	switch (action.type) {
		case 'start':
			return item.state === 'waiting' ? {...item, state: 'preparing'} : item;
		case 'hashed': {
			if (item.state !== 'preparing') return item;
			const known = action.hash !== null && (action.known.has(action.hash) || queue.some(other => other !== item && other.state === 'done' && other.hash === action.hash));
			return {...item, hash: action.hash, state: known ? 'skipped' : 'uploading'};
		}
		case 'uploaded':
			return item.state === 'uploading' ? {...item, state: action.duplicate ? 'skipped' : 'done'} : item;
		case 'failed':
			return item.state === 'preparing' || item.state === 'uploading'
				? {...item, state: 'failed', error: {code: 'request', message: action.message}, retryable: !action.final} : item;
		case 'retry':
			return item.state === 'failed' && item.retryable ? {...item, state: 'waiting', error: null, retryable: false} : item;
		default:
			return item;
	}
}

export function uploadReducer<F extends UploadFile>(queue: UploadItem<F>[], action: UploadAction): UploadItem<F>[] {
	if (action.type === 'clear') return queue.filter(item => isUploading([item]) || (item.state === 'failed' && item.retryable));
	const targetId = 'id' in action ? action.id : undefined;
	return queue.map(item => targetId === undefined || item.id === targetId ? transition(item, action, queue) : item);
}

export function uploadSummary(queue: UploadItem<UploadFile>[]) {
	const count = (state: UploadState) => queue.filter(item => item.state === state).length;
	const done = count('done');
	const skipped = count('skipped');
	const failed = count('failed');
	const settled = done + skipped + failed;
	return {total: queue.length, done, skipped, failed, retryable: queue.filter(item => item.state === 'failed' && item.retryable).length,
		active: count('preparing') + count('uploading'), waiting: count('waiting'), settled, percent: queue.length ? Math.round(settled / queue.length * 100) : 0};
}

/** Web Crypto exists only in secure contexts; without it the server's own deduplication applies. */
export async function sha256Hex(blob: Blob, subtle: SubtleCrypto | null = globalThis.crypto?.subtle ?? null): Promise<string | null> {
	if (!subtle) return null;
	const digest = await subtle.digest('SHA-256', await blob.arrayBuffer());
	return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
}

export function needsResize(file: Pick<UploadFile, 'type' | 'size'>, width: number, height: number): boolean {
	return Math.max(width, height) > RESIZE_EDGE || (file.type !== 'image/jpeg' && file.size > LARGE_NON_JPEG);
}

export function scaledSize(width: number, height: number, edge = RESIZE_EDGE): {width: number; height: number} {
	const scale = Math.min(1, edge / Math.max(width, height));
	return {width: Math.round(width * scale), height: Math.round(height * scale)};
}

/**
 * Downscales in the browser to save upload time and host limits. The server re-encodes and strips
 * metadata anyway, so any decode/encode problem simply uploads the original.
 */
export async function resizeForUpload(file: File): Promise<Blob> {
	if (typeof createImageBitmap !== 'function') return file;
	let bitmap: ImageBitmap | null = null;
	try {
		bitmap = await createImageBitmap(file, {imageOrientation: 'from-image'});
		if (!needsResize(file, bitmap.width, bitmap.height)) return file;
		const {width, height} = scaledSize(bitmap.width, bitmap.height);
		let blob: Blob | null;
		if (typeof OffscreenCanvas === 'function') {
			const canvas = new OffscreenCanvas(width, height);
			canvas.getContext('2d')?.drawImage(bitmap, 0, 0, width, height);
			blob = await canvas.convertToBlob({type: 'image/jpeg', quality: RESIZE_QUALITY});
		} else {
			const canvas = document.createElement('canvas');
			canvas.width = width; canvas.height = height;
			canvas.getContext('2d')?.drawImage(bitmap, 0, 0, width, height);
			blob = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, 'image/jpeg', RESIZE_QUALITY));
		}
		return blob && blob.size > 0 && blob.size < file.size ? blob : file;
	} catch {
		return file;
	} finally {
		bitmap?.close();
	}
}

export async function readTakenAt(file: File): Promise<string | null> {
	if (file.type !== 'image/jpeg' && !/\.jpe?g$/i.test(file.name)) return null;
	try { return exifTakenAt(new Uint8Array(await file.slice(0, EXIF_SCAN_BYTES).arrayBuffer())); } catch { return null; }
}

/** EXIF DateTimeOriginal as YYYY-MM-DDTHH:MM:SS (camera wall clock), or null for anything unexpected. */
export function exifTakenAt(bytes: Uint8Array): string | null {
	const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
	if (bytes.length < 4 || view.getUint16(0) !== 0xffd8) return null;
	let offset = 2;
	while (offset + 4 <= bytes.length && bytes[offset] === 0xff) {
		const marker = bytes[offset + 1];
		const length = view.getUint16(offset + 2);
		const end = offset + 2 + length;
		if (marker === 0xda || marker === 0xd9 || length < 2 || end > bytes.length) return null;
		if (marker === 0xe1 && length >= 16 && String.fromCharCode(...bytes.subarray(offset + 4, offset + 10)) === 'Exif\0\0') {
			return tiffTakenAt(new DataView(bytes.buffer, bytes.byteOffset + offset + 10, end - offset - 10));
		}
		offset = end;
	}
	return null;
}

function tiffTakenAt(tiff: DataView): string | null {
	if (tiff.byteLength < 8) return null;
	const order = tiff.getUint16(0);
	if (order !== 0x4949 && order !== 0x4d4d) return null;
	const little = order === 0x4949;
	if (tiff.getUint16(2, little) !== 42) return null;
	const entry = (ifd: number, tag: number): number | null => {
		if (ifd + 2 > tiff.byteLength) return null;
		const count = tiff.getUint16(ifd, little);
		for (let index = 0; index < count; index++) {
			const at = ifd + 2 + index * 12;
			if (at + 12 > tiff.byteLength) return null;
			if (tiff.getUint16(at, little) === tag) return at;
		}
		return null;
	};
	const pointer = entry(tiff.getUint32(4, little), 0x8769);
	if (pointer === null) return null;
	const date = entry(tiff.getUint32(pointer + 8, little), 0x9003);
	if (date === null || tiff.getUint16(date + 2, little) !== 2 || tiff.getUint32(date + 4, little) < 19) return null;
	const start = tiff.getUint32(date + 8, little);
	if (start + 19 > tiff.byteLength) return null;
	const text = String.fromCharCode(...new Uint8Array(tiff.buffer, tiff.byteOffset + start, 19));
	const match = /^(\d{4}):(\d{2}):(\d{2}) (\d{2}):(\d{2}):(\d{2})$/.exec(text);
	if (!match) return null;
	const [year, month, day, hour, minute, second] = match.slice(1).map(Number);
	const check = new Date(Date.UTC(year, month - 1, day, hour, minute, second));
	const valid = year >= 2000 && year <= 2100 && hour < 24 && minute < 60 && second < 60
		&& check.getUTCFullYear() === year && check.getUTCMonth() === month - 1 && check.getUTCDate() === day;
	return valid ? `${match[1]}-${match[2]}-${match[3]}T${match[4]}:${match[5]}:${match[6]}` : null;
}
