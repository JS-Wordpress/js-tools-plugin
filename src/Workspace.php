<?php

declare(strict_types=1);

namespace JSTools;

final class Workspace {
	public function __construct(private readonly Assets $assets) {}

	public function slug(): string {
		$slug = trim((string) apply_filters('js_tools_workspace_path', 'intern'), '/');
		return preg_match('~^[a-z0-9-]+(?:/[a-z0-9-]+)*$~D', $slug) ? $slug : 'intern';
	}

	public function url(): string {
		return home_url('/' . $this->slug() . '/');
	}

	public function basePath(): string {
		return trailingslashit((string) wp_parse_url($this->url(), PHP_URL_PATH));
	}

	public function hasPageConflict(): bool {
		return get_page_by_path($this->slug(), OBJECT, 'page') !== null;
	}

	public function register(): void {
		add_action('template_redirect', [$this, 'route'], 0);
		add_action('admin_menu', [$this, 'menu']);
		add_action('admin_enqueue_scripts', [$this, 'adminAssets']);
		add_action('admin_notices', [$this, 'notices']);
	}

	public function menu(): void {
		add_menu_page(__('JS Tools', 'js-tools'), __('JS Tools', 'js-tools'), 'js_tools_access_workspace', 'js-tools', [$this, 'adminPage'], 'dashicons-groups');
	}

	public function notices(): void {
		if (current_user_can('js_tools_manage_settings') && $this->hasPageConflict()) {
			echo '<div class="notice notice-error"><p>' . esc_html__('JS Tools workspace is disabled because a WordPress page already uses its path. Change the js_tools_workspace_path filter or rename that page.', 'js-tools') . '</p></div>';
		}
	}

	public function adminAssets(string $hook): void {
		if ($hook !== 'toplevel_page_js-tools' || !current_user_can('js_tools_access_workspace')) {
			return;
		}
		try {
			$assets = $this->assets->app();
			wp_enqueue_script_module('js-tools-app', $assets['script'], [], JS_TOOLS_VERSION);
			foreach ($assets['styles'] as $index => $style) {
				wp_enqueue_style('js-tools-app-' . $index, $style, [], JS_TOOLS_VERSION);
			}
		} catch (\RuntimeException $error) {
			add_action('admin_notices', static function () use ($error): void {
				echo '<div class="notice notice-error"><p>' . esc_html($error->getMessage()) . '</p></div>';
			});
		}
	}

	public function adminPage(): void {
		if (!current_user_can('js_tools_access_workspace')) {
			wp_die(esc_html__('Workspace access denied.', 'js-tools'), '', ['response' => 403]);
		}
		nocache_headers();
		try {
			$this->assets->app();
			$this->mount('admin');
		} catch (\RuntimeException $error) {
			echo '<div class="wrap"><h1>' . esc_html__('JS Tools', 'js-tools') . '</h1><p role="alert">' . esc_html($error->getMessage()) . '</p></div>';
		}
	}

	public function route(): void {
		$uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
		$path = (string) wp_parse_url($uri, PHP_URL_PATH);
		$base = $this->basePath();
		if ($path !== rtrim($base, '/') && !str_starts_with($path, $base)) {
			return;
		}
		if ($this->hasPageConflict()) {
			return;
		}
		$suffix = ltrim(substr($path, strlen(rtrim($base, '/'))), '/');
		if ($suffix === 'manifest.webmanifest') {
			$this->manifest();
		}
		if ($suffix === 'sw.js') {
			$this->worker();
		}
		nocache_headers();
		header('Cache-Control: private, no-store, max-age=0');
		header('X-Robots-Tag: noindex, nofollow');
		if (!is_user_logged_in()) {
			$return = wp_validate_redirect(home_url('/') . ltrim(substr($uri, strlen((string) wp_parse_url(home_url('/'), PHP_URL_PATH))), '/'), $this->url());
			wp_safe_redirect(wp_login_url($return));
			exit;
		}
		switch_to_user_locale(get_current_user_id());
		if (!current_user_can('js_tools_access_workspace')) {
			wp_die(esc_html__('Workspace access denied.', 'js-tools'), '', ['response' => 403]);
		}
		if ($path === rtrim($base, '/')) {
			wp_safe_redirect($this->url());
			exit;
		}
		try {
			$assets = $this->assets->app();
		} catch (\RuntimeException $error) {
			wp_die(esc_html($error->getMessage()), __('JS Tools', 'js-tools'), ['response' => 503]);
		}
		status_header(200);
		header('Content-Type: text/html; charset=' . get_option('blog_charset', 'UTF-8'));
		header('X-Content-Type-Options: nosniff');
		echo '<!doctype html><html ';
		echo 'lang="' . esc_attr(str_replace('_', '-', get_user_locale())) . '"';
		echo '><head><meta charset="' . esc_attr((string) get_option('blog_charset', 'UTF-8')) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#1e68c8"><title>' . esc_html__('JS Tools', 'js-tools') . '</title>';
		echo '<link rel="manifest" href="' . esc_url($this->url() . 'manifest.webmanifest') . '">';
		foreach ($assets['styles'] as $style) {
			echo '<link rel="stylesheet" href="' . esc_url($style) . '">';
		}
		echo '</head><body style="margin:0">';
		$this->mount('workspace');
		echo '<script type="module" src="' . esc_url($assets['script']) . '"></script>';

		echo '</body></html>';
		exit;
	}

	private function mount(string $surface): void {
		echo '<div id="js-tools-root" class="js-tools-app"></div>';
		echo '<script type="application/json" id="js-tools-bootstrap">' . wp_json_encode([
			'apiRoot' => rest_url(RestApi::NAMESPACE . '/'),
			'nonce' => wp_create_nonce('wp_rest'),
			'basePath' => $this->basePath(),
			'surface' => $surface,
			'locale' => get_user_locale(),
		], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
	}

	private function manifest(): never {
		nocache_headers();
		status_header(200);
		header('Content-Type: application/manifest+json; charset=UTF-8');
		echo wp_json_encode([
			'id' => $this->basePath(), 'name' => __('JS Tools', 'js-tools'), 'short_name' => __('JS Tools', 'js-tools'),
			'start_url' => $this->basePath(), 'scope' => $this->basePath(),
			'icons' => AppIcons::manifest(),
			'display' => 'standalone', 'background_color' => '#f5f7fc', 'theme_color' => '#1e68c8',
		]);
		exit;
	}

	private function worker(): never {
		if (is_user_logged_in()) {
			switch_to_user_locale(get_current_user_id());
		}
		nocache_headers();
		status_header(200);
		header('Content-Type: text/javascript; charset=UTF-8');
		header('X-Content-Type-Options: nosniff');
		echo 'self.jsToolsNotification=' . wp_json_encode([
			'title' => __('JS Tools', 'js-tools'),
			'body' => __('There is a new notification in your private inbox.', 'js-tools'),
			'url' => $this->basePath() . 'inbox',
		], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ";\n";
		readfile(JS_TOOLS_PATH . 'assets/workspace-worker.js');
		exit;
	}
}
