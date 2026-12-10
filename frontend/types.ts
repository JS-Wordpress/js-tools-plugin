export interface Bootstrap {
	locale: string;
	apiRoot: string;
	nonce: string;
	basePath: string;
	surface: 'workspace' | 'admin';
}

export interface Session {
	user: { id: number; displayName: string; teamMember: boolean; teamRole: TeamRole | null };
	capabilities: { editTeam: boolean; approveTeam: boolean; uploadPictures: boolean; manageWorkspace: boolean; manageUsers: boolean; manageSettings: boolean; manageTeam?: boolean; managePlanning?: boolean; manageGalleries?: boolean };
	site: { name: string; homeUrl: string; adminUrl: string; colors: PaletteColor[] };
	workspace: { url: string };
	logoutUrl?: string;
}

export type TeamRole = 'hauptleiter' | 'gruppenleiter' | 'leiter' | 'minileiter' | 'schnupperleiter';
export type PictureStyle = 'circle' | 'portrait';
export interface PaletteColor { slug: string; name: string; color: string }

export interface Profile {
	userId: number;
	displayName: string;
	teamRole: TeamRole;
	pictureStyle: PictureStyle;
	cardColor: string;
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
