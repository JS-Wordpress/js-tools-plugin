export interface Bootstrap {
	locale: string;
	apiRoot: string;
	nonce: string;
	basePath: string;
	surface: 'workspace' | 'admin';
}

export interface Session {
	user: { id: number; displayName: string; teamMember: boolean; teamRole: TeamRole | null };
	capabilities: { editTeam: boolean; approveTeam: boolean; uploadPictures: boolean; manageWorkspace: boolean; manageUsers: boolean; manageSettings: boolean; manageTeam?: boolean };
	site: { name: string; homeUrl: string; adminUrl: string };
	workspace: { url: string };
	logoutUrl?: string;
}

export type TeamRole = 'hauptleiter' | 'gruppenleiter' | 'leiter' | 'minileiter' | 'schnupperleiter';

export interface Profile {
	userId: number;
	displayName: string;
	roleTitle: string;
	teamRole: TeamRole;
	pictureUrl?: string | null;
	bio: string;
	status: 'pending' | 'approved';
	revision: number;
}

export interface TeamPage {
	members: Profile[];
	total: number;
	page: number;
	perPage: number;
}
