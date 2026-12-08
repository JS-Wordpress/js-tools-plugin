import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';

export function Dialog({ title, children, onCancel }: { title: string; children: ReactNode; onCancel: () => void }) {
	const dialog = useRef<HTMLDialogElement>(null);
	useEffect(() => {
		const previous = document.activeElement;
		const element = dialog.current!;
		element.showModal();
		return () => {
			element.close();
			if (previous instanceof HTMLElement && previous.isConnected && !previous.matches(':disabled')) previous.focus();
			else document.querySelector<HTMLElement>('#jt-main')?.focus();
		};
	}, []);
	return <dialog ref={dialog} className="jt-dialog" aria-labelledby="jt-dialog-title" onCancel={(event) => { event.preventDefault(); onCancel(); }}>
		<h2 id="jt-dialog-title">{title}</h2>
		{children}
	</dialog>;
}
