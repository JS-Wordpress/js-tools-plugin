import { useMemo, useRef, useState } from 'react';
import { Link, useParams } from 'react-router';
import { ArrowDown, ArrowLeft, ArrowUp, Bell, Check, ChevronLeft, ChevronRight, FileText, Info, ListChecks, Mail, Pencil, Plus, Save, Search, Smartphone, Trash2, Users, X } from 'lucide-react';
import { Api, ApiError, errorMessage } from '../api';
import { Loading, Notice, Retry } from '../components';
import { DraftNavigationGuard } from '../DraftNavigationGuard';
import { editableForm, fieldTypes, nextDefinitionId, validFormDraft } from '../form-types';
import type { FormDefinition, FormDraft, FormField, FormRecipientsPage, FormsPage, NotificationOutput } from '../form-types';
import { useI18n } from '../i18n';
import type { Session } from '../types';
import { useLifetime, useResource } from '../useResource';
import '../forms.css';

export default function Forms({ api, session }: { api: Api; session: Session }) {
	const { formId } = useParams();
	const { t } = useI18n();
	if (!session.capabilities.manageSettings) return <Notice error>{t('forms.denied')}</Notice>;
	if (formId === undefined) return <FormList api={api} />;
	if (formId === 'new') return <FormEditor key="new" api={api} initial={null} />;
	if (!/^[1-9]\d*$/.test(formId) || !Number.isSafeInteger(Number(formId))) return <Notice error>{t('forms.notFound')}</Notice>;
	return <ExistingForm key={formId} api={api} id={formId} />;
}

function FormList({ api }: { api: Api }) {
	const { t, number } = useI18n();
	const [page, setPage] = useState(1);
	const forms = useResource<FormsPage>(api, 'forms', page);
	const data = forms.data;
	const pages = data ? Math.max(1, Math.ceil(data.total / Math.max(1, data.perPage))) : 1;
	return <>
		<header className="jt-page-heading jt-forms-page-heading"><div><h1>{t('forms.title')}</h1></div><Link className="jt-button" to="/forms/new"><Plus size={18} aria-hidden="true" />{t('forms.create')}</Link></header>
		{forms.error && <Notice error><p>{forms.error}</p><Retry disabled={forms.loading} onClick={() => void forms.reload().catch(() => {})} /></Notice>}
		<section className="jt-panel jt-forms-list" aria-label={t('forms.title')} aria-busy={forms.loading}>
			{forms.loading ? <Loading /> : !forms.error && data && <>
				{data.forms.length === 0 ? <div className="jt-empty"><FileText size={28} aria-hidden="true" /><h2>{t('forms.empty')}</h2><p>{t('forms.emptyHelp')}</p></div> : <ul>{data.forms.map(form => <li className="jt-forms-row" key={form.id}>
					<span className="jt-forms-row-icon"><FileText size={20} aria-hidden="true" /></span>
					<div className="jt-forms-row-content"><Link className="jt-text-link" to={`/forms/${form.id}`}>{form.title}</Link><p className="jt-muted jt-small">{t('forms.revision', { revision: number(form.revision) })} <span aria-hidden="true">·</span> #{number(form.id)}</p></div>
					<span className={`jt-badge jt-badge--${form.enabled ? 'approved' : 'pending'}`}>{form.enabled && <Check size={13} aria-hidden="true" />}{t(form.enabled ? 'forms.enabled' : 'forms.disabled')}</span>
					<Link className="jt-icon-button" to={`/forms/${form.id}`} aria-label={t('forms.editLabel', { title: form.title })} title={t('forms.editLabel', { title: form.title })}><Pencil size={17} aria-hidden="true" /></Link>
				</li>)}</ul>}
				<nav className="jt-pagination" aria-label={t('forms.pagination')}><span>{t('team.page', { page: number(data.page), total: number(pages) })}</span><div><button type="button" className="jt-button jt-button--secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('contact.previous')}</button><button type="button" className="jt-button jt-button--secondary" disabled={page >= pages} onClick={() => setPage(page + 1)}>{t('contact.next')}</button></div></nav>
			</>}
		</section>
		<details className="jt-forms-help"><summary><Info size={16} aria-hidden="true" />{t('common.help')}</summary><p>{t('forms.description')}</p></details>
	</>;
}

function ExistingForm({ api, id }: { api: Api; id: string }) {
	const resource = useResource<FormDefinition>(api, `forms/${id}`);
	if (resource.data) return <FormEditor api={api} initial={resource.data} />;
	return resource.loading ? <Loading /> : <Notice error><p>{resource.error}</p><Retry onClick={() => void resource.reload().catch(() => {})} /></Notice>;
}

function FormEditor({ api, initial }: { api: Api; initial: FormDefinition | null }) {
	const { t, number } = useI18n();
	const [baseline, setBaseline] = useState(initial);
	const [draft, setDraft] = useState<FormDraft>(() => initial ? editableForm(initial) : {
		title: t('forms.defaultTitle'), enabled: false,
		fields: [{ id: 'name', type: 'text', label: t('forms.defaultName'), required: true },
			{ id: 'email', type: 'email', label: t('forms.defaultEmail'), required: false },
			{ id: 'message', type: 'textarea', label: t('forms.defaultMessage'), required: true }],
		outputs: [{ id: 'notification_1', type: 'notification', channels: ['pwa'], recipientIds: [] }],
	});
	const [knownId, setKnownId] = useState<number | null>(initial?.id ?? null);
	const [working, setWorking] = useState(false);
	const [uncertain, setUncertain] = useState(false);
	const [canonical, setCanonical] = useState<FormDefinition | null>(null);
	const [creationReview, setCreationReview] = useState<FormsPage | null>(null);
	const [error, setError] = useState('');
	const [feedback, setFeedback] = useState('');
	const busy = useRef(false);
	const lifetime = useLifetime();
	const fieldIdentities = useRef(draft.fields.map(field => ({ id: field.id })));
	const outputIdentities = useRef(draft.outputs.map(output => ({ id: output.id })));
	const dirty = !baseline || JSON.stringify(draft) !== JSON.stringify(editableForm(baseline));
	const locked = working || uncertain;
	const valid = validFormDraft(draft);

	function change(next: FormDraft) {
		if (busy.current || uncertain) return;
		setDraft(next);
		setFeedback('');
	}
	function updateField(index: number, field: FormField) {
		change({ ...draft, fields: draft.fields.map((item, position) => position === index ? field : item) });
	}
	function updateOutput(index: number, output: NotificationOutput) {
		change({ ...draft, outputs: draft.outputs.map((item, position) => position === index ? output : item) });
	}
	function addField() {
		const id = nextDefinitionId('field', fieldIdentities.current);
		fieldIdentities.current.push({ id });
		change({ ...draft, fields: [...draft.fields, { id, type: 'text', label: t('forms.newField'), required: false }] });
	}
	function reorder(index: number, offset: number) {
		const fields = [...draft.fields];
		[fields[index], fields[index + offset]] = [fields[index + offset], fields[index]];
		change({ ...draft, fields });
	}
	function acceptServer(form: FormDefinition) {
		setBaseline(form); setDraft(editableForm(form)); setKnownId(form.id);
		setCanonical(null); setUncertain(false); setCreationReview(null); setError('');
		fieldIdentities.current.push(...form.fields.map(field => ({ id: field.id })));
		outputIdentities.current.push(...form.outputs.map(output => ({ id: output.id })));
	}
	async function save() {
		if (busy.current || uncertain || !dirty || !valid) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		try {
			const response = await api.request<FormDefinition>(knownId ? `forms/${knownId}` : 'forms', {
				method: knownId ? 'PUT' : 'POST', body: { ...editableForm(draft), ...(baseline ? { revision: baseline.revision } : {}) }, signal: lifetime.current?.signal,
			});
			if (lifetime.current?.signal.aborted) return;
			setKnownId(response.id);
			const current = await api.request<FormDefinition>(`forms/${response.id}`, { signal: lifetime.current?.signal });
			if (!lifetime.current?.signal.aborted) { acceptServer(current); setFeedback(t('forms.saved')); }
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) {
				setUncertain(true);
				setError(failure instanceof ApiError && failure.status === 409 ? t('forms.conflict') : errorMessage(failure, t));
			}
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setWorking(false);
		}
	}
	async function recover(page = 1) {
		if (busy.current) return;
		busy.current = true; setWorking(true); setError(''); setFeedback('');
		setCanonical(null); setCreationReview(null);
		try {
			if (knownId) {
				const current = await api.request<FormDefinition>(`forms/${knownId}`, { signal: lifetime.current?.signal });
				if (!lifetime.current?.signal.aborted) setCanonical(current);
			} else {
				const current = await api.request<FormsPage>('forms', { query: { page: String(page), perPage: '20' }, signal: lifetime.current?.signal });
				if (!lifetime.current?.signal.aborted) setCreationReview(current);
			}
		} catch (failure) {
			if (!lifetime.current?.signal.aborted) setError(errorMessage(failure, t));
		} finally {
			busy.current = false;
			if (!lifetime.current?.signal.aborted) setWorking(false);
		}
	}
	return <>
		<DraftNavigationGuard active={dirty || working || uncertain} />
		<header className="jt-page-heading jt-forms-page-heading"><div><h1>{t(baseline ? 'forms.edit' : 'forms.create')}</h1></div><Link className="jt-button jt-button--secondary" to="/forms"><ArrowLeft size={17} aria-hidden="true" />{t('forms.back')}</Link></header>
		{feedback && <Notice>{feedback}</Notice>}
		{error && <Notice error>{error}</Notice>}
		{uncertain && <section className="jt-panel jt-forms-recovery" aria-label={t('forms.recovery')}><h2>{t('forms.recovery')}</h2><p>{t(knownId ? 'forms.verifyDraft' : 'forms.verifyCreation')}</p><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => void recover()}>{t('forms.readServer')}</button>
			{canonical && <><p>{t('forms.version', { id: number(canonical.id), revision: number(canonical.revision), version: number(canonical.versionId) })}</p><details><summary>{t('forms.reviewServer')}</summary><pre className="jt-forms-snapshot">{JSON.stringify(editableForm(canonical), null, 2)}</pre></details><div className="jt-forms-inline"><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('forms.confirmDiscard'))) acceptServer(canonical); }}>{t('forms.useServer')}</button><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('forms.confirmRebase'))) { setBaseline(canonical); setCanonical(null); setUncertain(false); setError(''); setFeedback(t('forms.rebased')); } }}>{t('forms.keepDraft')}</button></div></>}
			{creationReview && <><h3>{t('forms.reviewCreated')}</h3><ul>{creationReview.forms.map(form => <li key={form.id}><Link className="jt-text-link" to={`/forms/${form.id}`}>{form.title} · #{number(form.id)} · {t('forms.revision', { revision: number(form.revision) })}</Link></li>)}</ul><p>{t('team.page', { page: number(creationReview.page), total: number(Math.max(1, Math.ceil(creationReview.total / Math.max(1, creationReview.perPage)))) })}</p><div className="jt-forms-inline"><button type="button" className="jt-button jt-button--secondary" disabled={working || creationReview.page <= 1} onClick={() => void recover(creationReview.page - 1)}>{t('contact.previous')}</button><button type="button" className="jt-button jt-button--secondary" disabled={working || creationReview.page * creationReview.perPage >= creationReview.total} onClick={() => void recover(creationReview.page + 1)}>{t('contact.next')}</button><button type="button" className="jt-button jt-button--secondary" disabled={working} onClick={() => { if (window.confirm(t('forms.confirmCreateAgain'))) { setUncertain(false); setCreationReview(null); setError(''); } }}>{t('forms.allowCreate')}</button></div></>}
		</section>}
		<form className="jt-forms-editor" aria-busy={working} onSubmit={event => { event.preventDefault(); void save(); }}>
			<fieldset className="jt-fieldset" disabled={locked}>
				<section className="jt-panel jt-forms-section jt-forms-settings"><div className="jt-forms-heading"><h2><FileText size={19} aria-hidden="true" />{t('forms.details')}</h2><span className={`jt-badge jt-badge--${draft.enabled ? 'approved' : 'pending'}`}>{t(draft.enabled ? 'forms.enabled' : 'forms.disabled')}</span></div>
					{baseline && <p className="jt-muted jt-small">{t('forms.version', { id: number(baseline.id), revision: number(baseline.revision), version: number(baseline.versionId) })}</p>}
					<div className="jt-field"><label htmlFor="form-title">{t('forms.formTitle')}</label><input id="form-title" required value={draft.title} onChange={event => change({ ...draft, title: event.target.value })} /></div>
					<label className="jt-forms-choice"><input type="checkbox" checked={draft.enabled} onChange={event => change({ ...draft, enabled: event.target.checked })} /><span>{t('forms.acceptSubmissions')}</span></label>
					<details className="jt-forms-help"><summary><Info size={16} aria-hidden="true" />{t('common.help')}</summary><p>{t('forms.editorHelp')}</p><p>{t('forms.versionHelp')}</p><p>{t('forms.fieldsHelp')}</p><p>{t('forms.outputsHelp')}</p><p>{t('forms.notificationHelp')}</p></details>
				</section>
				<div className="jt-forms-columns"><section className="jt-panel jt-forms-section" aria-labelledby="form-fields-heading"><div className="jt-forms-heading"><h2 id="form-fields-heading"><ListChecks size={19} aria-hidden="true" />{t('forms.fields')}</h2><span className="jt-forms-count">{number(draft.fields.length)} / {number(20)}</span></div>
					<ol className="jt-forms-stack">{draft.fields.map((field, index) => <li className="jt-forms-item" key={field.id}>
						<div className="jt-forms-heading jt-forms-item-heading"><div><h3>{t('forms.fieldNumber', { number: number(index + 1) })}</h3><code className="jt-small jt-muted">{field.id}</code></div><div className="jt-forms-item-actions"><button className="jt-icon-button" type="button" disabled={index === 0} aria-label={t('forms.moveUpLabel', { label: field.label })} title={t('forms.moveUpLabel', { label: field.label })} onClick={() => reorder(index, -1)}><ArrowUp size={16} aria-hidden="true" /></button><button className="jt-icon-button" type="button" disabled={index === draft.fields.length - 1} aria-label={t('forms.moveDownLabel', { label: field.label })} title={t('forms.moveDownLabel', { label: field.label })} onClick={() => reorder(index, 1)}><ArrowDown size={16} aria-hidden="true" /></button><button className="jt-icon-button jt-forms-remove" type="button" aria-label={t('forms.removeFieldLabel', { label: field.label })} title={t('forms.removeFieldLabel', { label: field.label })} onClick={() => change({ ...draft, fields: draft.fields.filter(item => item.id !== field.id) })}><Trash2 size={16} aria-hidden="true" /></button></div></div>
						<div className="jt-forms-field-grid">
						<div className="jt-field"><label htmlFor={`label-${field.id}`}>{t('forms.label')}</label><input id={`label-${field.id}`} required value={field.label} onChange={event => updateField(index, { ...field, label: event.target.value })} /></div>
						<div className="jt-field"><label htmlFor={`type-${field.id}`}>{t('forms.fieldType')}</label><select id={`type-${field.id}`} value={field.type} onChange={event => { const type = event.target.value as FormField['type']; updateField(index, { id: field.id, label: field.label, required: field.required, type, ...(type === 'select' ? { options: [''] } : {}) }); }}>{fieldTypes.map(type => <option key={type} value={type}>{t(`forms.type.${type}`)}</option>)}</select></div>
						</div>
						{field.type === 'select' && <div className="jt-field"><label htmlFor={`options-${field.id}`}>{t('forms.options')}</label><textarea id={`options-${field.id}`} rows={3} value={field.options?.join('\n') ?? ''} onChange={event => updateField(index, { ...field, options: event.target.value.split('\n') })} aria-describedby={`options-help-${field.id}`} /><p className="jt-help" id={`options-help-${field.id}`}>{t('forms.optionsHelp')}</p></div>}
						<label className="jt-forms-choice"><input type="checkbox" checked={field.required} onChange={event => updateField(index, { ...field, required: event.target.checked })} /><span>{t('forms.required')}</span></label>
					</li>)}</ol><button className="jt-button jt-button--secondary jt-forms-add" type="button" disabled={draft.fields.length >= 20} onClick={addField}><Plus size={17} aria-hidden="true" />{t('forms.addField')}</button>
				</section><section className="jt-panel jt-forms-section" aria-labelledby="form-outputs-heading"><div className="jt-forms-heading"><h2 id="form-outputs-heading"><Bell size={19} aria-hidden="true" />{t('forms.outputs')}</h2><span className="jt-forms-count">{number(draft.outputs.length)} / {number(5)}</span></div>
					<div className="jt-forms-stack">{draft.outputs.map((output, index) => <OutputEditor key={output.id} api={api} output={output} index={index} locked={locked} onChange={next => updateOutput(index, next)} onRemove={() => change({ ...draft, outputs: draft.outputs.filter(item => item.id !== output.id) })} />)}</div>
					<button className="jt-button jt-button--secondary jt-forms-add" type="button" disabled={draft.outputs.length >= 5} onClick={() => { const id = nextDefinitionId('notification', outputIdentities.current); outputIdentities.current.push({ id }); change({ ...draft, outputs: [...draft.outputs, { id, type: 'notification', channels: ['pwa'], recipientIds: [] }] }); }}><Plus size={17} aria-hidden="true" />{t('forms.addOutput')}</button>
				</section></div>
			</fieldset>
			<div className="jt-form-actions jt-forms-savebar"><button className="jt-button" type="submit" disabled={locked || !dirty || !valid}><Save size={17} aria-hidden="true" />{working ? t('contact.processing') : t(baseline ? 'forms.save' : 'forms.create')}</button><span className="jt-muted jt-small" role="status">{t(dirty ? 'contact.dirty' : 'contact.clean')}</span>{!valid && <p className="jt-small">{t('forms.validation')}</p>}</div>
		</form><p className="jt-footnote">{t('forms.privacy')}</p>
	</>;
}

function OutputEditor({ api, output, index, locked, onChange, onRemove }: {
	api: Api; output: NotificationOutput; index: number; locked: boolean; onChange: (output: NotificationOutput) => void; onRemove: () => void;
}) {
	const { t, number } = useI18n();
	const [input, setInput] = useState('');
	const [search, setSearch] = useState('');
	const [page, setPage] = useState(1);
	const query = useMemo(() => ({ search, perPage: '20' }), [search]);
	const directory = useResource<FormRecipientsPage>(api, 'forms/recipients', page, query);
	const names = useRef(new Map<number, string>());
	if (directory.data && !directory.loading && !directory.error) for (const member of directory.data.members) names.current.set(member.userId, member.displayName);
	const pages = directory.data ? Math.max(1, Math.ceil(directory.data.total / Math.max(1, directory.data.perPage))) : 1;
	function toggle(id: number) {
		if (locked) return;
		const selected = output.recipientIds.includes(id);
		if (!selected && output.recipientIds.length >= 20) return;
		onChange({ ...output, recipientIds: selected ? output.recipientIds.filter(value => value !== id) : [...output.recipientIds, id] });
	}
	return <section className="jt-forms-item jt-forms-output" aria-labelledby={`output-${output.id}`}>
		<div className="jt-forms-heading"><h3 id={`output-${output.id}`}>{t('forms.notificationNumber', { number: number(index + 1) })}</h3><button className="jt-icon-button jt-forms-remove" type="button" onClick={onRemove} aria-label={t('forms.removeOutputLabel', { number: number(index + 1) })} title={t('forms.removeOutputLabel', { number: number(index + 1) })}><Trash2 size={16} aria-hidden="true" /></button></div>
		<fieldset className="jt-fieldset jt-forms-channels"><legend>{t('forms.channels')}</legend>{(['email', 'pwa'] as const).map(channel => <label className="jt-forms-choice" key={channel}><input type="checkbox" checked={output.channels.includes(channel)} onChange={() => onChange({ ...output, channels: output.channels.includes(channel) ? output.channels.filter(value => value !== channel) : [...output.channels, channel] })} />{channel === 'email' ? <Mail size={16} aria-hidden="true" /> : <Smartphone size={16} aria-hidden="true" />}<span>{t(`forms.channel.${channel}`)}</span></label>)}</fieldset>
		<h4 className="jt-forms-recipient-heading"><Users size={16} aria-hidden="true" />{t('contact.selected')}<span className="jt-forms-count">{number(output.recipientIds.length)} / {number(20)}</span></h4>
		{output.recipientIds.length === 0 ? <p className="jt-small jt-muted">{t('contact.noSelection')}</p> : <ul className="jt-forms-recipients">{output.recipientIds.map(id => <li key={id}><span>{names.current.get(id) ?? t('forms.recipientId', { id: number(id) })}</span><button className="jt-icon-button" type="button" onClick={() => toggle(id)} aria-label={t('contact.removeLabel', { name: names.current.get(id) ?? t('forms.recipientId', { id: number(id) }) })} title={t('contact.removeLabel', { name: names.current.get(id) ?? t('forms.recipientId', { id: number(id) }) })}><X size={15} aria-hidden="true" /></button></li>)}</ul>}
		<div className="jt-forms-search"><div className="jt-field"><label htmlFor={`search-${output.id}`}>{t('contact.search')}</label><input id={`search-${output.id}`} type="search" value={input} maxLength={100} onChange={event => setInput(event.target.value)} onKeyDown={event => { if (event.key === 'Enter') { event.preventDefault(); setPage(1); setSearch(input.trim()); } }} /></div><button className="jt-icon-button" type="button" aria-label={t('contact.find')} title={t('contact.find')} onClick={() => { setPage(1); setSearch(input.trim()); }}><Search size={18} aria-hidden="true" /></button></div>
		{directory.error && <Notice error><p>{directory.error}</p><Retry disabled={directory.loading} onClick={() => void directory.reload().catch(() => {})} /></Notice>}
		{directory.loading ? <Loading /> : !directory.error && directory.data && <>{directory.data.members.length === 0 ? <p className="jt-small">{t('contact.noResults')}</p> : <ul className="jt-forms-directory">{directory.data.members.map(member => <li key={member.userId}><label className="jt-forms-choice"><input type="checkbox" checked={output.recipientIds.includes(member.userId)} disabled={locked || !output.recipientIds.includes(member.userId) && output.recipientIds.length >= 20} onChange={() => toggle(member.userId)} /><span>{member.displayName}</span></label></li>)}</ul>}
			<nav className="jt-forms-inline jt-forms-recipient-pagination" aria-label={t('forms.recipientPagination', { number: number(index + 1) })}><span className="jt-small jt-muted">{t('team.page', { page: number(directory.data.page), total: number(pages) })}</span><button className="jt-icon-button" type="button" aria-label={t('contact.previous')} title={t('contact.previous')} disabled={page <= 1} onClick={() => setPage(page - 1)}><ChevronLeft size={18} aria-hidden="true" /></button><button className="jt-icon-button" type="button" aria-label={t('contact.next')} title={t('contact.next')} disabled={page >= pages} onClick={() => setPage(page + 1)}><ChevronRight size={18} aria-hidden="true" /></button></nav>
		</>}
	</section>;
}
