// Isolated, in-memory HTTP fixture. Never connects to WordPress or a database.
// Start: node tests/frontend/browser-fixture.mjs
import {createServer as createHttpServer} from 'node:http';
import {fileURLToPath} from 'node:url';
import {createServer as createViteServer} from 'vite';

const root = fileURLToPath(new URL('../../', import.meta.url));
const vite = await createViteServer({root, server: {middlewareMode: true}, appType: 'custom'});
let mode = 'head';
let failure = '';
let calls = [];
const original = {userId: 2, displayName: 'Reviewed member', teamRole: 'leiter', pictureStyle: 'circle', cardColor: '', bio: 'Complete biography\n' + '😀'.repeat(450) + '\nBIOGRAPHY END', status: 'pending', revision: 7};
let member = {...original};
function session(origin) {
	const technical = mode === 'wpadmin';
	const head = mode === 'head';
	return {
		user: {id: 1, displayName: technical ? 'Technical administrator' : 'Current leader', teamMember: !technical, teamRole: technical ? null : head ? 'hauptleiter' : mode === 'group' ? 'gruppenleiter' : 'leiter'},
		capabilities: {editTeam: head || technical || mode === 'group', approveTeam: head || technical, manageWorkspace: head || technical, manageUsers: technical, manageSettings: technical, uploadPictures: head || technical},
		site: {name: 'Isolated frontend fixture', homeUrl: origin + '/', adminUrl: origin + '/wordpress/wp-admin/', colors: [{slug: 'blue', name: 'Website blue', color: '#1e68c8'}]},
		workspace: {url: origin + '/subdir/workspace/'}
	};
}
const server = createHttpServer(async (request, response) => {
	const origin = `http://${request.headers.host}`;
	const url = new URL(request.url, origin);
	const json = (payload, status = 200) => {response.writeHead(status, {'Content-Type': 'application/json', 'Cache-Control': 'no-store'}); response.end(JSON.stringify(payload));};
	if (url.pathname === '/fixture-control') {
		if (url.searchParams.has('mode')) {mode = url.searchParams.get('mode'); member = {...original}; calls = []; failure = '';}
		if (url.searchParams.has('failure')) failure = url.searchParams.get('failure');
		return json({mode, failure, calls, member});
	}
	if (url.pathname.startsWith('/fixture-api/')) {
		const path = url.pathname.slice('/fixture-api/'.length);
		let body;
		if (request.method !== 'GET') {
			const chunks = []; for await (const chunk of request) chunks.push(chunk);
			const payload = Buffer.concat(chunks);
			if (request.headers['content-type']?.startsWith('multipart/form-data')) {
				const form = await new Request(origin, {method: 'POST', headers: {'Content-Type': request.headers['content-type']}, body: payload}).formData();
				body = Object.fromEntries([...form].map(([key, value]) => [key, typeof value === 'string' ? value : {name: value.name, type: value.type, size: value.size}]));
			} else body = JSON.parse(payload.toString());
		}
		calls.push({path, method: request.method, body});
		const own = {...original, userId: 1, displayName: 'Current leader', teamRole: session(origin).user.teamRole};
		if (path === 'session') return json(session(origin));
		if (path === 'me/profile') return mode === 'wpadmin' ? json({message: 'Technical user is not a member'}, 403) : json(own);
		if (path === 'team') return failure === 'read' ? json({message: 'Synthetic canonical read failure'}, 503) : json({members: mode === 'wpadmin' ? [member] : [own, member], total: mode === 'wpadmin' ? 1 : 2, page: 1, perPage: 20});
		if (path === 'team/2/profile') {
			if (request.method === 'GET') return failure === 'readback' ? json({message: 'Synthetic canonical read failure'}, 503) : json(member);
			if (failure === 'conflict') return json({message: 'Synthetic conflict'}, 409);
			if (failure === 'uncertain') return json({message: 'Synthetic uncertain write'}, 503);
			if (body.revision !== member.revision) return json({message: 'Stale fixture revision'}, 409);
			member = {...member, ...body, revision: member.revision + 1, status: 'pending'};
			return json(member);
		}
		if (path === 'team/2/picture') {
			if (failure === 'conflict') return json({message: 'Synthetic appearance conflict'}, 409);
			if (Number(body.revision) !== member.revision) return json({message: 'Stale fixture revision'}, 409);
			member = {...member, pictureStyle: body.pictureStyle, cardColor: body.cardColor, revision: member.revision + 1, status: 'pending'};
			// A committed write may lose its response; a successful response may fail canonical readback.
			return failure === 'uncertain' ? json({message: 'Synthetic lost write response'}, 503) : json(member);
		}
		if (path === 'team/2/approval') {
			if (failure === 'conflict') return json({message: 'Synthetic approval conflict'}, 409);
			if (body.revision !== member.revision) return json({message: 'Stale fixture revision'}, 409);
			member = {...member, status: 'approved', revision: member.revision + 1};
			return json(member);
		}
		return json({message: 'Unsupported fixture endpoint'}, 404);
	}
	vite.middlewares(request, response, async () => {
		try {
			const admin = url.pathname.includes('wp-admin');
			const bootstrap = {locale: url.searchParams.get('locale') ?? 'en', nonce: 'synthetic-fixture-only', apiRoot: origin + '/fixture-api/', basePath: '/subdir/workspace/', surface: admin ? 'admin' : 'workspace'};
			const html = await vite.transformIndexHtml(url.pathname, `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div id="js-tools-root"></div><script id="js-tools-bootstrap" type="application/json">${JSON.stringify(bootstrap)}</script><script type="module" src="/frontend/main.tsx"></script></body></html>`);
			response.writeHead(200, {'Content-Type': 'text/html', 'Cache-Control': 'no-store'}); response.end(html);
		} catch (error) {response.writeHead(500); response.end(String(error));}
	});
});
server.listen(0, '127.0.0.1', () => console.log(`Frontend fixture: http://127.0.0.1:${server.address().port}/wordpress/wp-admin/admin.php?page=js-tools#/team`));
process.on('SIGTERM', async () => {await vite.close(); server.close();});
