<?php

declare(strict_types=1);

namespace JSTools\Team;

final class TeamBlock {
	public function __construct(private readonly Profiles $profiles) {}

	public function register(): void {
		wp_register_script('js-tools-team-editor', JS_TOOLS_URL . 'assets/team-block.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-server-side-render'], (string) filemtime(JS_TOOLS_PATH . 'assets/team-block.js'), true);
		wp_set_script_translations('js-tools-team-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_style('js-tools-team', JS_TOOLS_URL . 'assets/team-block.css', [], (string) filemtime(JS_TOOLS_PATH . 'assets/team-block.css'));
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
		} catch (\RuntimeException | \DomainException) {
			return current_user_can('js_tools_manage_team') ? '<p role="alert">' . esc_html__('Team storage is unavailable. Check the JS Tools admin notice.', 'js-tools') . '</p>' : '';
		}
		if ($members === []) {
			return '';
		}
		$html = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-team', 'aria-label' => __('Our team', 'js-tools')]) . '><ul class="js-tools-team__list">';
		$labels = RolePolicy::labels();
		foreach ($members as $member) {
			$portrait = ($member['pictureStyle'] ?? 'circle') === 'portrait' && $member['pictureUrl'];
			$color = $member['cardColor'] ?? '';
			$accent = preg_match('/^[a-zA-Z0-9-]{1,64}$/D', $color) === 1
				? ' style="--js-team-accent:var(--wp--preset--color--' . esc_attr(_wp_to_kebab_case($color)) . ',var(--js-team-default-accent))"' : '';
			$html .= '<li class="js-tools-team__card js-tools-team__card--' . ($portrait ? 'portrait' : 'circle') . '"' . $accent . '>';
			$html .= '<div class="js-tools-team__media">';
			if ($member['pictureUrl']) {
				$html .= '<img class="js-tools-team__picture" src="' . esc_url($member['pictureUrl']) . '" alt="" loading="lazy" decoding="async">';
			} else {
				$initials = '';
				foreach (array_slice(preg_split('/\s+/u', trim($member['displayName']), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $part) {
					if (preg_match('/^./us', $part, $match) === 1) {
						$initials .= $match[0];
					}
				}
				$html .= '<span class="js-tools-team__initials" aria-hidden="true">' . esc_html($initials) . '</span>';
			}
			$html .= '</div><div class="js-tools-team__body"><h3 class="js-tools-team__name">' . esc_html($member['displayName']) . '</h3>';
			$html .= '<p class="js-tools-team__role">' . esc_html($labels['js_tools_' . $member['teamRole']]) . '</p>';
			if ($member['bio'] !== '') {
				$html .= '<p class="js-tools-team__bio">' . nl2br(esc_html($member['bio'])) . '</p>';
			}
			$html .= '</div></li>';
		}
		return $html . '</ul></section>';
	}
}
