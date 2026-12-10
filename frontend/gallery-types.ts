export type GalleryStatus = 'draft' | 'published';
export interface Gallery {
	id: number;
	title: string;
	date: string;
	status: GalleryStatus;
	hasPassword: boolean;
	photoCount: number;
	revision: number;
	createdAt: string;
	updatedAt: string;
	/** Chosen cover photo; its thumbnail is public while the gallery is published. */
	coverPhotoId: number | null;
	coverUrl: string | null;
}
export interface GalleryPhoto {
	id: number;
	uuid: string;
	width: number;
	height: number;
	thumbWidth: number;
	thumbHeight: number;
	takenAt: string;
	sourceHash: string;
	thumbUrl: string;
	webUrl: string;
	downloadUrl: string;
}
export interface GalleryPhotosPage { photos: GalleryPhoto[]; total: number; page: number; perPage: number }
export interface GalleryUploadResult { photo: GalleryPhoto; duplicate: boolean }
export type StorageStatus = 'private' | 'protected' | 'exposed' | 'unverified' | 'unwritable';
export interface GalleryStorage { status: StorageStatus; location: 'outside' | 'uploads' | 'custom'; maxUploadBytes: number }
export type GalleryDraft = Pick<Gallery, 'title' | 'date' | 'status'>;

export const GALLERY_TITLE_LIMIT = 120;
export const PASSWORD_MIN = 8;
export const PASSWORD_MAX = 200;
export const PHOTOS_PER_PAGE = 200;

export function editableGallery(gallery: GalleryDraft): GalleryDraft {
	return {title: gallery.title, date: gallery.date, status: gallery.status};
}

export function storageAccepts(storage: Pick<GalleryStorage, 'status'>): boolean {
	return storage.status === 'private' || storage.status === 'protected';
}

function validDate(value: string): boolean {
	if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
	const date = new Date(`${value}T00:00:00Z`);
	return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

/** Mirrors the server rules: publishing requires a password that was already set. */
export function validGalleryDraft(draft: GalleryDraft, hasPassword: boolean): boolean {
	const title = draft.title.trim();
	return title.length > 0 && [...title].length <= GALLERY_TITLE_LIMIT && validDate(draft.date)
		&& (draft.status === 'draft' || (draft.status === 'published' && hasPassword));
}

export function passwordProblem(password: string, confirmation: string): 'short' | 'long' | 'mismatch' | null {
	const length = [...password].length;
	if (length < PASSWORD_MIN) return 'short';
	if (length > PASSWORD_MAX) return 'long';
	return password === confirmation ? null : 'mismatch';
}

/** Server order is takenAt ASC, id ASC; merging keeps it stable and drops duplicates by id. */
export function mergePhotos(current: GalleryPhoto[], incoming: GalleryPhoto[]): GalleryPhoto[] {
	const byId = new Map(current.map(photo => [photo.id, photo]));
	for (const photo of incoming) byId.set(photo.id, photo);
	return [...byId.values()].sort((a, b) => a.takenAt.localeCompare(b.takenAt) || a.id - b.id);
}
