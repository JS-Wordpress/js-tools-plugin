<?php

declare(strict_types=1);

namespace JSTools\Forms;

use JSTools\Contact\Failure;
use JSTools\RestApi;

/** Native public form renderer; routing and recipient configuration never enter its HTML. */
final class Block {
	public function __construct(private readonly Forms $forms) {}

	public function register(): void {
		$path = JS_TOOLS_PATH . 'assets/contact-form/';
		$url = JS_TOOLS_URL . 'assets/contact-form/';
		wp_register_script('js-tools-contact-editor', $url . 'editor.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch'], (string) filemtime($path . 'editor.js'), true);
		wp_set_script_translations('js-tools-contact-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_script('js-tools-contact-view', $url . 'view.js', [], (string) filemtime($path . 'view.js'), true);
		wp_register_style('js-tools-contact', $url . 'style.css', [], (string) filemtime($path . 'style.css'));
		register_block_type($path . 'block.json', ['render_callback' => [$this, 'render']]);
	}

	/** @param array<string,mixed> $attributes */
	public function render(array $attributes = []): string {
		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		if (!headers_sent()) {
			nocache_headers();
		}
		$id = $attributes['formId'] ?? 0;
		try {
			$form = is_int($id) && $id > 0 ? $this->forms->get($id) : null;
		} catch (Failure) {
			$form = null;
		}
		if ($form === null || !$form['enabled']) {
			$html = '<p role="status">' . esc_html__('This form is currently unavailable.', 'js-tools') . '</p>';
			if (current_user_can('js_tools_manage_settings')) {
				$html .= '<p><a href="' . esc_url(admin_url('admin.php?page=js-tools#/forms')) . '">' . esc_html__('Create a form in JS Tools, then select it in this block.', 'js-tools') . '</a></p>';
			}
			return '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-contact']) . '>' . $html . '</section>';
		}
		$prefix = wp_unique_id('js-tools-form-');
		$messages = [
			'send' => __('Submit form', 'js-tools'),
			'sending' => __('Submitting…', 'js-tools'),
			'check' => __('Check submission', 'js-tools'),
			'received' => __('Your submission has been received.', 'js-tools'),
			'uncertain' => __('We could not confirm receipt. Your answers are kept on this page. Choose Check submission to retry the same submission safely.', 'js-tools'),
			'conflict' => __('The form changed or this submission could not be verified. Copy your answers and reload the page before trying again.', 'js-tools'),
			'invalid' => __('Check your answers and try again.', 'js-tools'),
			'limits' => __('This answer is too long. Please shorten it.', 'js-tools'),
			'secure' => __('Open this website over HTTPS to submit securely.', 'js-tools'),
		];
		$html = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-contact']) . '><form data-js-tools-contact data-version="' . (int) $form['versionId'] . '" data-endpoint="' . esc_url(rest_url(RestApi::NAMESPACE . '/public/forms/' . $id)) . '" data-messages="' . esc_attr((string) wp_json_encode($messages)) . '" aria-label="' . esc_attr($form['title']) . '">';
		$html .= '<fieldset class="js-tools-contact__fields"><legend>' . esc_html($form['title']) . '</legend>';
		foreach ($form['fields'] as $field) {
			$fieldId = $prefix . $field['id'];
			$required = $field['required'] ? ' required' : '';
			$label = esc_html($field['label']) . ($field['required'] ? ' <span aria-hidden="true">*</span>' : '');
			$input = ' data-answer id="' . esc_attr($fieldId) . '" name="' . esc_attr($field['id']) . '"' . $required;
			if ($field['type'] === 'checkbox') {
				$html .= '<div><label class="js-tools-contact__checkbox" for="' . esc_attr($fieldId) . '"><input type="checkbox"' . $input . '><span>' . $label . '</span></label></div>';
				continue;
			}
			$html .= '<div><label for="' . esc_attr($fieldId) . '">' . $label . '</label>';
			if ($field['type'] === 'textarea') {
				$html .= '<textarea rows="6" data-limit="5000"' . $input . '></textarea>';
			} elseif ($field['type'] === 'select') {
				$html .= '<select' . $input . '><option value="">' . esc_html__('Choose an option', 'js-tools') . '</option>';
				foreach ($field['options'] as $option) {
					$html .= '<option value="' . esc_attr($option) . '">' . esc_html($option) . '</option>';
				}
				$html .= '</select>';
			} else {
				$html .= '<input type="' . esc_attr($field['type']) . '"' . $input
					. ($field['type'] === 'number' ? ' step="any"' : '')
					. ($field['type'] === 'email' ? ' maxlength="254" autocomplete="email"' : '')
					. ($field['type'] === 'text' ? ' data-limit="1000"' : '') . '>';
			}
			$html .= '</div>';
		}
		$html .= '<div class="js-tools-contact__trap" aria-hidden="true"><label for="' . esc_attr($prefix . 'website') . '">' . esc_html__('Leave this field empty', 'js-tools') . '</label><input data-honeypot id="' . esc_attr($prefix . 'website') . '" name="website" tabindex="-1" autocomplete="off"></div></fieldset>';
		$html .= '<p class="js-tools-contact__help">' . esc_html__('Your answers are stored and shared through the notifications configured for this form. Please do not include sensitive information.', 'js-tools');
		$privacy = get_privacy_policy_url();
		if ($privacy !== '') {
			$html .= ' <a href="' . esc_url($privacy) . '">' . esc_html__('Privacy policy', 'js-tools') . '</a>';
		}
		$html .= '</p><p class="js-tools-contact__feedback" data-feedback role="status" tabindex="-1" hidden></p><button class="wp-element-button" type="submit" disabled>' . esc_html($messages['send']) . '</button>';
		return $html . '<noscript><p>' . esc_html__('JavaScript is required to send this form. Please enable it and reload the page.', 'js-tools') . '</p></noscript></form></section>';
	}
}
