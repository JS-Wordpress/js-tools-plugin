import { Component, StrictMode } from 'react';
import type { ErrorInfo, ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, createHashRouter, RouterProvider } from 'react-router';
import App from './App';
import { Api, readBootstrap } from './api';
import { createI18n, I18nProvider } from './i18n';
import type { Translate } from './i18n';
import './styles.css';
import './contact.css';
import './forms.css';

class AppBoundary extends Component<{ children: ReactNode; t: Translate }, { failed: boolean }> {
	state = { failed: false };
	static getDerivedStateFromError() { return { failed: true }; }
	componentDidCatch(error: Error, info: ErrorInfo) { console.error(error, info.componentStack); }
	render() {
		return this.state.failed ? <div className="jt-startup-error" role="alert"><h1>{this.props.t('app.renderError')}</h1><p>{this.props.t('app.renderHelp')}</p><button type="button" className="jt-button" onClick={() => window.location.reload()}>{this.props.t('app.reload')}</button></div> : this.props.children;
	}
}

const mount = document.getElementById('js-tools-root');
if (mount) {
	mount.classList.add('js-tools-app');
	mount.lang = 'en';
	const root = createRoot(mount);
	let i18n = createI18n('en');
	try {
		const source: unknown = JSON.parse(document.getElementById('js-tools-bootstrap')?.textContent ?? 'null');
		if (source && typeof source === 'object' && 'locale' in source && typeof source.locale === 'string') {
			i18n = createI18n(source.locale);
		}
		mount.lang = i18n.language;
		const bootstrap = readBootstrap(source);
		if (bootstrap.surface === 'workspace') document.documentElement.lang = i18n.language;
		const api = new Api(bootstrap);
		const app = <I18nProvider value={i18n}><AppBoundary t={i18n.t}><App api={api} bootstrap={bootstrap} /></AppBoundary></I18nProvider>;
		const routes = [{ path: '*', element: app }];
		const router = bootstrap.surface === 'admin'
			? createHashRouter(routes)
			: createBrowserRouter(routes, { basename: bootstrap.basePath.replace(/\/$/, '') || '/' });
		root.render(<StrictMode><RouterProvider router={router} /></StrictMode>);
	} catch {
		root.render(<div className="jt-startup-error" role="alert"><h1>{i18n.t('app.unavailable')}</h1><p>{i18n.t('app.configError')}</p></div>);
	}
}
