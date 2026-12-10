<?php

declare(strict_types=1);

namespace JSTools\Contact;

use JSTools\RestApi;

/** Public semantic form; the private React workspace is never loaded here. */
final class Block {
	public function __construct(private readonly Settings $settings, private readonly Schema $schema) {}

	public function register(): void {
		$path = JS_TOOLS_PATH . 'assets/contact-form/';
		$url = JS_TOOLS_URL . 'assets/contact-form/';
		wp_register_script('js-tools-contact-editor', $url . 'editor.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render'], (string) filemtime($path . 'editor.js'), true);
		wp_set_script_translations('js-tools-contact-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_script('js-tools-contact-view', $url . 'view.js', [], (string) filemtime($path . 'view.js'), true);
		wp_register_style('js-tools-contact', $url . 'style.css', [], (string) filemtime($path . 'style.css'));
		register_block_type($path . 'block.json', ['render_callback' => [$this, 'render']]);
	}

	public function render(): string {
		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		if (!headers_sent()) {
			nocache_headers();
		}
		try {
			$available = $this->schema->ensure() && $this->settings->activeRecipientIds() !== [];
		} catch (\RuntimeException | \DomainException) {
			$available = false;
		}
		if (!$available) {
			$html = '<p role="status">' . esc_html__('The contact form is currently unavailable.', 'js-tools') . '</p>';
			if (current_user_can('js_tools_manage_settings')) {
				$html .= '<p><a href="' . esc_url(admin_url('admin.php?page=js-tools#/contact-settings')) . '">' . esc_html__('Configure the contact form in JS Tools.', 'js-tools') . '</a></p>';
			}
			return '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-contact']) . '>' . $html . '</section>';
		}
		$id = wp_unique_id('js-tools-contact-');
		$messages = [
			'send' => __('Send message', 'js-tools'),
			'sending' => __('Sending message…', 'js-tools'),
			'check' => __('Check submission', 'js-tools'),
			'received' => __('Your message has been received by the team.', 'js-tools'),
			'uncertain' => __('We could not confirm receipt. Your message is kept on this page. Choose Check submission to retry the same submission safely.', 'js-tools'),
			'conflict' => __('This submission could not be verified. Copy your message and reload the page before trying again.', 'js-tools'),
			'invalid' => __('Check your contact details and try again.', 'js-tools'),
			'limits' => __('Use at most 100 characters for your name and 5000 for your message.', 'js-tools'),
			'secure' => __('Open this website over HTTPS to send a message securely.', 'js-tools'),
		];
		$html = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-contact']) . '><form data-js-tools-contact data-endpoint="' . esc_url(rest_url(RestApi::NAMESPACE . '/public/contact')) . '" data-messages="' . esc_attr((string) wp_json_encode($messages)) . '" aria-label="' . esc_attr__('Contact form', 'js-tools') . '">';
		$html .= '<fieldset class="js-tools-contact__fields"><legend class="js-tools-contact__legend">' . esc_html__('Contact the team', 'js-tools') . '</legend>';
		$html .= '<div><label for="' . esc_attr($id . '-name') . '">' . esc_html__('Name', 'js-tools') . ' <span aria-hidden="true">*</span></label><input data-slot="input" id="' . esc_attr($id . '-name') . '" name="name" autocomplete="name" required></div>';
		$html .= '<div><label for="' . esc_attr($id . '-email') . '">' . esc_html__('Email', 'js-tools') . ' <span aria-hidden="true">*</span></label><input data-slot="input" type="email" id="' . esc_attr($id . '-email') . '" name="email" autocomplete="email" maxlength="254" required></div>';
		$html .= '<div><label for="' . esc_attr($id . '-message') . '">' . esc_html__('Message', 'js-tools') . ' <span aria-hidden="true">*</span></label><textarea data-slot="textarea" id="' . esc_attr($id . '-message') . '" name="message" rows="6" aria-describedby="' . esc_attr($id . '-help') . '" required></textarea></div>';
		$html .= '<div class="js-tools-contact__trap" aria-hidden="true"><label for="' . esc_attr($id . '-website') . '">' . esc_html__('Leave this field empty', 'js-tools') . '</label><input id="' . esc_attr($id . '-website') . '" name="website" tabindex="-1" autocomplete="off"></div></fieldset>';
		$html .= '<p class="js-tools-contact__help" id="' . esc_attr($id . '-help') . '">' . esc_html__('Your message is stored for the selected team members. Please do not include sensitive information.', 'js-tools');
		$privacy = get_privacy_policy_url();
		if ($privacy !== '') {
			$html .= ' <a href="' . esc_url($privacy) . '">' . esc_html__('Privacy policy', 'js-tools') . '</a>';
		}
		$html .= '</p><p class="js-tools-contact__feedback" data-feedback role="status" tabindex="-1" hidden></p><button data-slot="button" class="wp-element-button" type="submit" disabled>' . esc_html($messages['send']) . '</button>';
		return $html . '<noscript><p>' . esc_html__('JavaScript is required to send this form. Please enable it and reload the page.', 'js-tools') . '</p></noscript></form></section>';
	}
}
