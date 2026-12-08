<?php

declare(strict_types=1);

namespace JSTools\Team;

final class TeamBlock {
	public function __construct(private readonly Profiles $profiles) {}

	public function register(): void {
		wp_register_script('js-tools-team-editor', JS_TOOLS_URL . 'assets/team-block.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-server-side-render'], JS_TOOLS_VERSION, true);
		wp_set_script_translations('js-tools-team-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_style('js-tools-team', JS_TOOLS_URL . 'assets/team-block.css', [], JS_TOOLS_VERSION);
		register_block_type(JS_TOOLS_PATH . 'assets/block.json', [
			'render_callback' => [$this, 'render'],
		]);
	}

	public function render(): string {
		// A cached card would outlive approval or account-access revocation.
		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		if (!headers_sent()) {
			nocache_headers();
			header('Cache-Control: private, no-store, max-age=0');
		}
		try {
			$members = $this->profiles->publicMembers();
		} catch (\RuntimeException) {
			return current_user_can('js_tools_manage_team') ? '<p role="alert">' . esc_html__('Team storage is unavailable. Check the JS Tools admin notice.', 'js-tools') . '</p>' : '';
		}
		if ($members === []) {
			return '';
		}
		$html = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-team', 'aria-label' => __('Our team', 'js-tools')]) . '><ul class="js-tools-team__list">';
		$labels = RolePolicy::labels();
		foreach ($members as $member) {
			$html .= '<li class="js-tools-team__card">';
			if ($member['pictureUrl']) {
				$html .= '<img class="js-tools-team__picture" src="' . esc_url($member['pictureUrl']) . '" alt="" width="96" height="96" loading="lazy" decoding="async">';
			}
			$html .= '<h3>' . esc_html($member['displayName']) . '</h3>';
			$html .= '<p class="js-tools-team__role">' . esc_html($labels['js_tools_' . $member['teamRole']]) . '</p>';
			if ($member['roleTitle'] !== '') {
				$html .= '<p class="js-tools-team__role">' . esc_html($member['roleTitle']) . '</p>';
			}
			if ($member['bio'] !== '') {
				$html .= '<p class="js-tools-team__bio">' . nl2br(esc_html($member['bio'])) . '</p>';
			}
			$html .= '</li>';
		}
		return $html . '</ul></section>';
	}
}
