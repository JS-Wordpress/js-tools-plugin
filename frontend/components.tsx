import type { ReactNode } from 'react';
import { Check, CircleAlert } from 'lucide-react';
import type { Profile, TeamRole } from './types';
import { useI18n } from './i18n';

export function StatusBadge({ status }: { status: Profile['status'] }) {
	const { t } = useI18n();
	return <span className={`jt-badge jt-badge--${status}`}>
		{status === 'approved' ? <Check size={14} aria-hidden="true" /> : <span className="jt-status-dot" />}
		{status === 'approved' ? t('common.approved') : t('common.pending')}
	</span>;
}

export function TeamRoleBadge({ role }: { role: TeamRole }) {
	const { t } = useI18n();
	return <span className="jt-badge jt-badge--role">{t(`roles.${role}`)}</span>;
}

export function Avatar({ name, src }: { name: string; src?: string | null }) {
	const initials = name.trim().split(/\s+/).filter(Boolean).slice(0, 2).map((part) => Array.from(part)[0]).join('');
	return <span className="jt-avatar" aria-hidden="true">{initials || '–'}{src && <img key={src} src={src} alt="" loading="lazy" decoding="async" onError={(event) => { event.currentTarget.hidden = true; }} />}</span>;
}

export function Notice({ children, error = false }: { children: ReactNode; error?: boolean }) {
	return <div className={`jt-notice${error ? ' jt-notice--error' : ''}`} role={error ? 'alert' : 'status'}>
		{error && <CircleAlert size={19} aria-hidden="true" />}
		<div>{children}</div>
	</div>;
}

export function Loading({ children }: { children?: ReactNode }) {
	const { t } = useI18n();
	return <p className="jt-loading" role="status">{children ?? t('common.loading')}</p>;
}

export function PageHeading({ title, description, action }: { title: string; description?: string; action?: ReactNode }) {
	return <header className="jt-page-heading">
		<div><h1>{title}</h1>{description && <p>{description}</p>}</div>
		{action}
	</header>;
}

export function Retry({ onClick, disabled = false }: { onClick: () => void; disabled?: boolean }) {
	const { t } = useI18n();
	return <button className="jt-button jt-button--secondary" type="button" disabled={disabled} onClick={onClick}>{t('common.retry')}</button>;
}
