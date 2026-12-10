import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {stripTypeScriptTypes} from 'node:module';

// Production handler bodies, with synthetic browser/API/state boundaries only.
// This is not React rendering, native PushManager, persistence or provider proof.
function handler(file, name, context) {
	const source = readFileSync(new URL(`../../frontend/pages/${file}`, import.meta.url), 'utf8');
	const start = source.indexOf(`	async function ${name}(`);
	const boundary = name === 'enable' ? '	async function disable(' : name === 'disable' ? '	return <section' : '	return <>';
	const end = source.indexOf(boundary, start);
	assert.ok(start >= 0 && end > start, `production handler ${name} exists`);
	const code = stripTypeScriptTypes(source.slice(start, end));
	return runInNewContext(`${code}\n${name}`, context);
}

function fixture({owned = true, freshOwned = owned, deleteMode = 'success', enableFailure = 'conflict'} = {}) {
	const events = [];
	const owner = {id: 17, endpointHash: 'synthetic-hash'};
	let active = true;
	let saved = freshOwned;
	let competingOwner = null;
	const subscription = {
		endpoint: 'https://push.invalid/synthetic',
		toJSON: () => ({keys: {p256dh: 'synthetic', auth: 'synthetic'}}),
		unsubscribe: async () => { events.push('unsubscribe'); active = false; return true; },
	};
	const state = {error: '', feedback: '', uncertain: false};
	const context = {
		supported: true, busy: {current: false}, uncertain: false, loaded: true,
		local: subscription, owner: owned ? owner : null, lifetime: {current: {signal: {aborted: false}}},
		window: {confirm: () => true}, Notification: {permission: 'granted'}, t: key => key,
		pushError: failure => failure.message, basePath: '/workspace/', vapidBytes: () => new Uint8Array(),
		setWorking: () => {}, setPermission: () => {},
		setError: value => { state.error = value; }, setFeedback: value => { state.feedback = value; },
		setUncertain: value => { state.uncertain = value; },
		workspaceRegistration: async () => ({pushManager: {getSubscription: async () => null, subscribe: async () => subscription}}),
		readState: async () => {
			events.push('read');
			return {current: {subscriptions: saved ? [owner] : []}, subscription: active ? subscription : null, matched: saved && active ? owner : null};
		},
		api: {request: async (path, options = {}) => {
			if (path.endsWith('/key')) return {publicKey: 'synthetic'};
			if (options.method === 'POST') {
				events.push('post');
				// Another account has claimed the newly created endpoint; this owner-private read cannot see it.
				competingOwner = 'other-account';
				saved = false;
				throw new Error(enableFailure === 'conflict' ? 'push.ownershipConflict' : 'network outcome unknown');
			}
			if (options.method === 'DELETE') {
				events.push('delete');
				if (deleteMode === 'rejected') throw new Error('DELETE outcome unknown');
				if (deleteMode === 'unacknowledged') { saved = false; return {}; }
				if (deleteMode !== 'retained') saved = false;
				return {deleted: true};
			}
			events.push('confirm-delete');
			if (deleteMode === 'read-failed') throw new Error('confirmation unavailable');
			return {subscriptions: saved ? [owner] : []};
		}},
	};
	return {context, events, state, subscription, serverOwner: () => competingOwner};
}

for (const enableFailure of ['conflict', 'network']) test(`failed enable (${enableFailure}) preserves a newly created endpoint with unknown/other ownership`, async () => {
	const {context, events, state, serverOwner} = fixture({owned: false, enableFailure});
	await handler('PushSettings.tsx', 'enable', context)();
	assert.ok(events.includes('post'));
	assert.equal(serverOwner(), 'other-account');
	assert.ok(!events.includes('unsubscribe'), 'owner-private absence cannot authorize rollback');
	assert.equal(state.feedback, '');
	assert.equal(state.uncertain, true);
	assert.ok(state.error);
});

test('unmatched Disable cannot unsubscribe another account’s local endpoint', async () => {
	const {context, events, state} = fixture({owned: false});
	await handler('PushSettings.tsx', 'disable', context)();
	assert.ok(!events.includes('delete'));
	assert.ok(!events.includes('unsubscribe'));
	assert.equal(state.feedback, '');
});

test('failed POST cannot confirm an existing owner row with older keys as a successful update', async () => {
	const {context, events, state, subscription} = fixture();
	context.workspaceRegistration = async () => ({pushManager: {getSubscription: async () => subscription}});
	context.api.request = async (path, options = {}) => {
		if (path.endsWith('/key')) return {publicKey: 'synthetic'};
		assert.equal(options.method, 'POST');
		events.push('post-old-keys-retained');
		throw new Error('POST failed before key update');
	};
	await handler('PushSettings.tsx', 'enable', context)();
	assert.ok(events.includes('post-old-keys-retained'));
	assert.equal(state.feedback, '', 'endpoint hash presence is not key persistence proof');
	assert.equal(state.uncertain, true);
	assert.ok(!events.includes('unsubscribe'));
});

test('acknowledged POST can recover confirmation after an initial readback failure', async () => {
	const {context, events, state, subscription} = fixture();
	context.workspaceRegistration = async () => ({pushManager: {getSubscription: async () => subscription}});
	context.api.request = async path => path.endsWith('/key') ? {publicKey: 'synthetic'} : {id: 17};
	const read = context.readState;
	let reads = 0;
	context.readState = async () => {
		if (++reads === 1) throw new Error('initial readback failed');
		return read();
	};
	await handler('PushSettings.tsx', 'enable', context)();
	assert.equal(state.feedback, 'push.enabledFeedback');
	assert.equal(state.uncertain, false);
	assert.ok(!events.includes('unsubscribe'));
});

test('initially matched Disable stops when fresh ownership read no longer matches', async () => {
	const {context, events, state} = fixture({freshOwned: false});
	await handler('PushSettings.tsx', 'disable', context)();
	assert.deepEqual(events, ['read']);
	assert.equal(state.feedback, '');
	assert.equal(state.error, 'push.unregistered');
});

test('matched Disable requires acknowledged owner DELETE and absence before unsubscribe', async () => {
	const {context, events, state} = fixture();
	await handler('PushSettings.tsx', 'disable', context)();
	assert.deepEqual(events, ['read', 'delete', 'confirm-delete', 'unsubscribe', 'read']);
	assert.equal(state.feedback, 'push.disabledFeedback');
	assert.equal(state.uncertain, false);
});

for (const deleteMode of ['rejected', 'unacknowledged', 'retained', 'read-failed']) test(`uncertain DELETE (${deleteMode}) preserves browser subscription`, async () => {
	const {context, events, state} = fixture({deleteMode});
	await handler('PushSettings.tsx', 'disable', context)();
	assert.ok(events.includes('delete'));
	assert.ok(!events.includes('unsubscribe'));
	assert.equal(state.feedback, '');
	assert.equal(state.uncertain, true);
});

for (const knownId of [17, null]) test(`failed subsequent recovery read clears snapshots without changing draft (${knownId ? 'existing' : 'creation'})`, async () => {
	const draft = {title: 'unsaved draft'};
	const state = {canonical: null, creationReview: null, draft};
	let fail = false;
	const context = {
		busy: {current: false}, knownId, lifetime: {current: {signal: {aborted: false}}}, t: key => key,
		setWorking: () => {}, setError: () => {}, setFeedback: () => {}, errorMessage: failure => failure.message,
		setCanonical: value => { state.canonical = value; }, setCreationReview: value => { state.creationReview = value; },
		setDraft: value => { state.draft = value; },
		api: {request: async () => {
			if (fail) {
				assert.equal(state.canonical, null, 'snapshot invalidated before new read');
				assert.equal(state.creationReview, null, 'creation review invalidated before new read');
				throw new Error('synthetic failed refresh');
			}
			return {id: 17, forms: [], page: 1};
		}},
	};
	const recover = handler('Forms.tsx', 'recover', context);
	await recover();
	assert.ok(knownId ? state.canonical : state.creationReview);
	fail = true;
	await recover();
	assert.equal(state.canonical, null);
	assert.equal(state.creationReview, null);
	assert.equal(state.draft, draft);
});
