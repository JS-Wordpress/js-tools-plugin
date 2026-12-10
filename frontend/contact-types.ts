export type InboxStatus = 'unread' | 'read' | 'resolved';
export interface InboxMessage {
	id: number;
	name: string;
	preview: string;
	createdAt: string;
	status: InboxStatus;
	revision: number;
}
export interface InboxDetail extends Omit<InboxMessage, 'preview'> {
	email: string;
	message: string;
}
export interface InboxPage {
	messages: InboxMessage[];
	total: number;
	page: number;
	perPage: number;
}
export interface ContactRecipient {
	userId: number;
	displayName: string;
	teamRole: string | null;
	active: boolean;
}
export interface ContactSettingsData {
	enabled: boolean;
	revision: number;
	recipientIds: number[];
	recipients: ContactRecipient[];
}
export interface ContactRecipientsPage {
	members: { userId: number; displayName: string; teamRole: string }[];
	total: number;
	page: number;
	perPage: number;
}


