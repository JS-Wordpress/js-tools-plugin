export const fieldTypes = ['text', 'textarea', 'email', 'number', 'date', 'checkbox', 'select'] as const;
export type FieldType = typeof fieldTypes[number];
export interface FormField {
	id: string;
	type: FieldType;
	label: string;
	required: boolean;
	options?: string[];
}
export interface NotificationOutput {
	id: string;
	type: 'notification';
	channels: ('email' | 'pwa')[];
	recipientIds: number[];
}
export interface FormDraft {
	title: string;
	enabled: boolean;
	fields: FormField[];
	outputs: NotificationOutput[];
}
export interface FormDefinition extends FormDraft {
	id: number;
	revision: number;
	versionId: number;
}
export interface FormsPage {
	forms: FormDefinition[];
	total: number;
	page: number;
	perPage: number;
}
export interface FormRecipientsPage {
	members: { userId: number; displayName: string; teamRole: string | null }[];
	total: number;
	page: number;
	perPage: number;
}
export interface PushSubscriptionMetadata {
	id: number;
	createdAt: string;
	endpointHash: string;
}
export interface PushMetadata {
	publicKey: string | null;
	subscriptions: PushSubscriptionMetadata[];
	enabled: boolean;
}

export function editableForm(form: FormDraft): FormDraft {
	return { title: form.title, enabled: form.enabled,
		fields: form.fields.map(field => ({ ...field, ...(field.options ? { options: [...field.options] } : {}) })),
		outputs: form.outputs.map(output => ({ ...output, channels: [...output.channels], recipientIds: [...output.recipientIds] })),
	};
}

/** IDs describe stable identities, not the current field position or label. */
export function nextDefinitionId(prefix: 'field' | 'notification', entries: { id: string }[]): string {
	let index = 1;
	while (entries.some(entry => entry.id === `${prefix}_${index}`)) index++;
	return `${prefix}_${index}`;
}

export function validFormDraft(draft: FormDraft): boolean {
	const text = (value: string, max: number) => value.trim().length > 0 && Array.from(value).length <= max && !/[\u0000-\u001f\u007f<>]/.test(value);
	const ids = (entries: { id: string }[]) => new Set(entries.map(entry => entry.id)).size === entries.length
		&& entries.every(entry => /^[a-z][a-z0-9_]{0,39}$/.test(entry.id));
	return text(draft.title, 100) && draft.fields.length <= 20 && ids(draft.fields)
		&& draft.fields.every(field => text(field.label, 100) && fieldTypes.includes(field.type)
			&& (field.type === 'select'
				? !!field.options?.length && field.options.length <= 30 && new Set(field.options.map(option => option.trim())).size === field.options.length && field.options.every(option => text(option, 100))
				: field.options === undefined))
		&& draft.outputs.length <= 5 && ids(draft.outputs)
		&& draft.outputs.every(output => output.type === 'notification' && output.channels.length > 0
			&& new Set(output.channels).size === output.channels.length && output.channels.every(channel => channel === 'email' || channel === 'pwa')
			&& output.recipientIds.length > 0 && output.recipientIds.length <= 20 && new Set(output.recipientIds).size === output.recipientIds.length
			&& output.recipientIds.every(id => Number.isSafeInteger(id) && id > 0));
}
