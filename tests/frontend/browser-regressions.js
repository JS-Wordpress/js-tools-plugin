// Run in a browser opened on browser-fixture.mjs, against the actual Vite app.
// No WordPress, database, substituted React hooks, or production API writes.
const sleep = (ms) => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(predicate, label) {
	for (let i = 0; i < 250; i++) { if (predicate()) return; await sleep(20); }
	throw new Error(`Timed out: ${label}`);
}
function assert(value, label) { if (!value) throw new Error(label); }
function button(text, root = document) { return [...root.querySelectorAll('button')].find(element => element.textContent.trim() === text); }
function click(text, root = document) { const element = button(text, root); assert(element && !element.disabled, `Enabled button: ${text}`); element.click(); }
function nav(path) {
	const element = [...document.querySelectorAll('.jt-navigation a')].find(link => location.hash ? link.hash === `#${path}` : link.pathname === `/subdir/workspace${path === '/' ? '' : path}` || link.pathname === `/subdir/workspace${path}`);
	assert(element, `Navigation link: ${path}`); element.click();
}
function route() { return location.hash ? location.hash.slice(1) : location.pathname.replace('/subdir/workspace', '') || '/'; }
function input(selector, value) {
	const element = document.querySelector(selector);
	assert(element, `Input exists: ${selector}`);
	const prototype = element instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : element instanceof HTMLSelectElement ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
	Object.getOwnPropertyDescriptor(prototype, 'value').set.call(element, value);
	element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? 'change' : 'input', {bubbles: true}));
}
async function control(query = '') { return (await fetch(`/fixture-control${query}`)).json(); }
async function edit() {
	if (route() !== '/team') nav('/team');
	await waitFor(() => document.querySelector('.jt-team-table'), 'team');
	const link = document.querySelector('a[aria-label="Edit profile for Reviewed member"]');
	assert(link, 'Other-member Edit link'); link.click();
	await waitFor(() => document.querySelector('#jt-display-name'), 'managed editor');
}
function unloadProtected() {
	const event = new Event('beforeunload', {cancelable: true});
	window.dispatchEvent(event);
	return event.defaultPrevented;
}

export async function reviewRegression() {
	await waitFor(() => button('Review'), 'review row');
	assert(!document.querySelector('a[aria-label="Edit profile for Current leader"]'), 'No self edit link');
	assert(!document.querySelector('button[aria-label="Review profile for Current leader"]'), 'No self approval link');
	const trigger = button('Review'); trigger.focus(); trigger.click();
	await waitFor(() => document.querySelector('dialog[open]'), 'review dialog');
	let dialog = document.querySelector('dialog');
	const state = await control();
	assert(dialog.textContent.includes(state.member.displayName), 'Complete display name reviewed');
	assert(dialog.textContent.includes('Leader') && dialog.textContent.includes('Circle profile') && dialog.textContent.includes('Theme default'), 'Canonical role, photo layout and accent reviewed');
	assert(!('roleTitle' in state.member), 'No redundant responsibility field in profile');
	assert([...dialog.querySelectorAll('dd')].some(field => field.textContent === state.member.bio), 'Complete biography reviewed without truncation');
	assert(document.activeElement.textContent === 'Cancel', 'Cancel receives initial keyboard focus');
	assert(!state.calls.some(call => call.method === 'POST'), 'Review never approves implicitly');
	click('Cancel', dialog);
	await waitFor(() => !document.querySelector('dialog'), 'cancel review');
	assert(document.activeElement === trigger, 'Review focus restored');
	assert(!(await control()).calls.some(call => call.method === 'POST'), 'Cancel never approves');
	click('Review'); await waitFor(() => document.querySelector('dialog[open]'), 'reopen review');
	await control('?failure=conflict'); click('Approve', document.querySelector('dialog'));
	await waitFor(() => !document.querySelector('dialog') && document.body.textContent.includes('Load and review the latest'), 'approval conflict');
	let calls = (await control()).calls.filter(call => call.method === 'POST');
	assert(calls.length === 1 && calls[0].body.revision === 7, 'Approval CAS uses inspected revision');
	assert(button('Review').disabled, 'Conflict blocks blind replay');
	await control('?failure='); click('Try loading again');
	await waitFor(() => button('Review') && !button('Review').disabled, 'canonical reload permits review');
	click('Review'); await waitFor(() => document.querySelector('dialog[open]'), 'fresh review');
	click('Approve', document.querySelector('dialog'));
	await waitFor(() => !document.querySelector('dialog') && !button('Review'), 'canonical approved state');
	calls = (await control()).calls.filter(call => call.method === 'POST');
	assert(calls.length === 2 && calls[1].body.revision === 7, 'Only explicit fresh review retries approval');
	return ['review: complete public fields', 'review: cancel and keyboard focus', 'review: revision CAS', 'review: conflict blocks until canonical reload'];
}

export async function navigationRegression(failure = '') {
	await control(`?failure=${failure}`);
	await edit();
	const originalName = document.querySelector('#jt-display-name').value;
	const draft = '😀'.repeat(100);
	input('#jt-display-name', draft);
	assert(!document.querySelector('#jt-role-title'), 'Redundant responsibility input removed');
	input('#jt-bio', '😀'.repeat(500));
	await waitFor(() => !button('Save changes').disabled, 'Unicode draft');
	assert(document.querySelector('#jt-display-name').value === draft, '100 astral name code points are not clipped');
	assert(document.querySelector('#jt-bio-help').textContent.includes('500 of 500'), 'Counter uses code points');
	assert(document.querySelector('#jt-display-name').maxLength === -1, 'No native UTF-16 name limit');
	if (failure) {
		click('Save changes');
		await waitFor(() => button('Load server version'), 'conflict or uncertain verification');
		assert(button('Save changes').disabled, 'Verification required before another write');
	}
	const before = await control();
	for (const target of ['/', '/team']) {
		nav(target); await waitFor(() => document.querySelector('dialog[open]'), `guard ${target}`);
		assert(document.activeElement.textContent === 'Keep editing', 'Safe cancel focused');
		click('Keep editing', document.querySelector('dialog'));
		await waitFor(() => !document.querySelector('dialog'), 'cancel navigation');
		assert(route() === '/team/2' && document.querySelector('#jt-display-name').value === draft, 'Cancel preserves route and draft');
		assert(!failure || button('Save changes').disabled, 'Cancel preserves verification flag');
	}
	assert(unloadProtected(), 'Dirty/uncertain draft guards browser unload');
	const after = await control();
	assert(after.calls.filter(call => call.path === 'team/2/profile' && call.method === 'GET').length === before.calls.filter(call => call.path === 'team/2/profile' && call.method === 'GET').length, 'Cancelled navigation never reloads or rebases draft');
	if (failure) {
		const write = after.calls.findLast(call => call.method === 'PUT');
		assert(write.path === 'team/2/profile' && write.body.revision === before.member.revision, 'Managed write keeps original base revision');
		input('#jt-display-name', originalName);
		assert(unloadProtected(), 'Uncertain state remains guarded when fields change again');
	}
	// Back is a real POP navigation, not a synthetic link click.
	history.back(); await waitFor(() => document.querySelector('dialog[open]'), 'back guard');
	click('Keep editing', document.querySelector('dialog'));
	await waitFor(() => !document.querySelector('dialog'), 'cancel back');
	assert(route() === '/team/2', 'Cancelled back preserves managed route');
	const target = failure === 'conflict' ? '/team' : '/';
	nav(target); await waitFor(() => document.querySelector('dialog[open]'), 'confirm navigation');
	click('Discard draft and leave', document.querySelector('dialog'));
	await waitFor(() => route() === target && !document.querySelector('#jt-display-name'), 'confirmed discard route');
	await waitFor(() => !unloadProtected(), 'discard removes unload guard');
	await control('?failure=');
	return [`${failure || 'dirty'}: Overview/Team cancellation preserves draft and revision state`, `${failure || 'dirty'}: back cancellation`, `${failure || 'dirty'}: explicit discard to ${target}`, `${failure || 'dirty'}: browser unload listener`];
}

export async function appearanceRegression({failure, upload = false}) {
	await edit();
	const initial = await control();
	document.querySelector('input[value="portrait"]').click();
	input('#jt-card-color', 'blue');
	if (upload) {
		const canvas = document.createElement('canvas'); canvas.width = 2; canvas.height = 3;
		const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
		const files = new DataTransfer(); files.items.add(new File([blob], 'synthetic-portrait.png', {type: 'image/png'}));
		const field = document.querySelector('#jt-picture'); field.files = files.files;
		field.dispatchEvent(new Event('change', {bubbles: true}));
	}
	const label = upload ? 'Upload picture' : 'Save appearance';
	await waitFor(() => button(label) && !button(label).disabled, 'appearance draft');
	await control(`?failure=${failure}`); click(label);
	await waitFor(() => button('Load server version'), 'appearance verification required');
	assert(document.querySelector('#jt-card-color').matches(':disabled') && button(label).matches(':disabled'), 'Uncertain appearance blocks another write');
	assert(document.querySelector('#jt-card-color').value === 'blue' && document.querySelector('input[value="portrait"]').checked, 'Local appearance draft survives failed write/readback');
	const state = await control();
	const writes = state.calls.filter(call => call.path === 'team/2/picture');
	assert(writes.length === 1 && Number(writes[0].body.revision) === initial.member.revision, 'Appearance uses original revision without blind replay');
	assert(writes[0].method === (upload ? 'POST' : 'PATCH') && writes[0].body.pictureStyle === 'portrait' && writes[0].body.cardColor === 'blue', 'Correct appearance payload and method');
	if (upload) assert(writes[0].body.picture.type === 'image/png', 'Upload includes selected multipart picture');
	nav('/team'); await waitFor(() => document.querySelector('dialog[open]'), 'appearance navigation guard');
	click('Keep editing', document.querySelector('dialog'));
	await waitFor(() => !document.querySelector('dialog'), 'keep appearance draft');
	assert(route() === '/team/2' && unloadProtected(), 'Uncertain appearance remains guarded');
	await control('?failure='); click('Load server version');
	await waitFor(() => !document.querySelector('.jt-reconcile') && !document.querySelector('#jt-card-color').matches(':disabled'), 'canonical appearance reload');
	assert(document.querySelector('#jt-card-color').value === (failure === 'conflict' ? '' : 'blue'), 'Canonical appearance replaces local draft');
	await waitFor(() => !unloadProtected(), 'canonical read removes unload guard');
	assert(document.querySelector('#jt-picture').files.length === 0, 'Canonical read clears pending upload');
	assert((await control()).calls.filter(call => call.path === 'team/2/picture').length === 1, 'Canonical reload never resends a write');
	const scenario = `${upload ? 'upload' : 'appearance'} ${failure}`;
	return [`${scenario}: revisioned payload`, `${scenario}: draft retained and replay blocked`, `${scenario}: navigation protected`, `${scenario}: canonical recovery without replay`];
}

export async function policyRegression(mode) {
	await waitFor(() => document.querySelector('.jt-navigation'), 'session navigation');
	await waitFor(() => !document.body.textContent.includes('Loading session'), 'session loaded');
	if (mode === 'wpadmin') {
		assert(![...document.querySelectorAll('.jt-navigation a')].some(link => link.hash === '#/profile'), 'Technical administrator has no own-profile navigation');
		assert(!(await control()).calls.some(call => call.path === 'me/profile'), 'Technical overview never requests own profile');
		assert(document.querySelector('a[href$="/users.php"]'), 'Only WordPress create_users capability exposes user management');
	} else {
		assert(!document.querySelector('a[href$="/users.php"]'), 'Team authority does not expose WordPress users management');
		nav('/profile'); await waitFor(() => document.querySelector('.jt-review-fields'), 'read-only own profile');
		assert(!document.querySelector('input, textarea, form'), 'Own profile is read-only for every member');
	}
	nav('/team'); await waitFor(() => document.querySelector('.jt-team-table'), 'team permissions');
	if (mode === 'group') {
		assert(document.querySelector('a[aria-label="Edit profile for Reviewed member"]'), 'Group leader edits others');
		assert(!button('Review'), 'Group leader cannot approve');
	} else if (mode === 'leader') {
		assert(!document.querySelector('a[aria-label^="Edit profile"]') && !button('Review'), 'Ordinary member cannot edit or approve');
	}
	return [`${mode}: member/self permissions and WordPress user-management separation`];
}
