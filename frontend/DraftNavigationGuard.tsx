import { useCallback } from 'react';
import { useBeforeUnload, useBlocker } from 'react-router';
import { Dialog } from './Dialog';
import { useI18n } from './i18n';

export function DraftNavigationGuard({ active }: { active: boolean }) {
	const { t } = useI18n();
	const blocker = useBlocker(({ currentLocation, nextLocation }) => active && currentLocation.pathname !== nextLocation.pathname);
	useBeforeUnload(useCallback((event) => {
		if (!active) return;
		event.preventDefault();
		event.returnValue = '';
	}, [active]));
	if (blocker.state !== 'blocked') return null;
	return <Dialog title={t('profile.leaveTitle')} onCancel={() => blocker.reset()}>
		<p>{t('profile.confirmLeave')}</p>
		<div className="jt-form-actions">
			<button type="button" className="jt-button jt-button--secondary" autoFocus onClick={() => blocker.reset()}>{t('profile.keepEditing')}</button>
			<button type="button" className="jt-button" onClick={() => blocker.proceed()}>{t('profile.discardLeave')}</button>
		</div>
	</Dialog>;
}
