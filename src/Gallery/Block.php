<?php

declare(strict_types=1);

namespace JSTools\Gallery;

/**
 * Public gallery block. Before unlock it reveals only titles, dates, counts and the manager-chosen
 * public cover thumbnail; other photo URLs are emitted only after Access::canView, and never in
 * editor/REST previews regardless of role.
 */
final class Block {
	/** Same bound as Galleries::publicPhotos. */
	private const MAX_PAGE = 100000;
	/** Lucide icons (ISC), inlined so the block needs no icon font; stroke follows the theme colour. */
	private const ICON_IMAGES = '<path d="M18 22H4a2 2 0 0 1-2-2V6"/><path d="m22 13-1.296-1.296a2.41 2.41 0 0 0-3.408 0L11 18"/><circle cx="12" cy="8" r="2"/><rect width="16" height="16" x="6" y="2" rx="2"/>';
	private const ICON_PREVIOUS = '<path d="m15 18-6-6 6-6"/>';
	private const ICON_NEXT = '<path d="m9 18 6-6-6-6"/>';
	private const PER_PAGE = 60;
	private const QUERY_KEYS = ['js-gallery', 'js-gallery-page', 'js-gallery-error'];

	public function __construct(private readonly Galleries $galleries, private readonly Access $access) {}

	public function register(): void {
		$path = JS_TOOLS_PATH . 'assets/galleries/';
		$url = JS_TOOLS_URL . 'assets/galleries/';
		wp_register_script('js-tools-galleries-editor', $url . 'editor.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render'], (string) filemtime($path . 'editor.js'), true);
		wp_set_script_translations('js-tools-galleries-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_script('js-tools-galleries-view', $url . 'view.js', [], (string) filemtime($path . 'view.js'), true);
		wp_register_style('js-tools-galleries', $url . 'style.css', [], (string) filemtime($path . 'style.css'));
		register_block_type($path . 'block.json', ['render_callback' => [$this, 'render']]);
		add_action('template_redirect', [$this, 'noCache']);
	}

	/** Classic themes send headers before blocks render; mark gallery views uncacheable before any output. */
	public function noCache(): void {
		if (!array_key_exists('js-gallery', $_GET)) { return; }
		if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
		nocache_headers();
	}

	/** @param array<string,mixed> $attributes */
	public function render(array $attributes = []): string {
		// Unlock state is per visitor; a shared page cache would hand one visitor's grid to another.
		if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
		if (!headers_sent()) { nocache_headers(); }
		$wrapper = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-galleries']) . '>';
		try {
			$preview = is_admin() || (defined('REST_REQUEST') && REST_REQUEST);
			$requested = $this->query('js-gallery', PHP_INT_MAX);
			if ($preview || !array_key_exists('js-gallery', $_GET)) { return $wrapper . $this->listing() . '</section>'; }
			$gallery = $requested === null ? null : $this->galleries->publicGallery($requested);
			// Drafts are reported exactly like missing galleries, even to managers on the public page.
			if ($gallery === null || $gallery['status'] !== 'published') {
				return $wrapper . '<p role="status">' . esc_html__('This gallery is not available.', 'js-tools') . '</p>' . $this->backLink() . '</section>';
			}
			$html = $this->access->canView($gallery) ? $this->grid($gallery) : $this->unlockForm($gallery);
			return $wrapper . $html . '</section>';
		} catch (\Throwable) {
			return $wrapper . '<p role="status">' . esc_html__('Galleries are currently unavailable.', 'js-tools') . '</p></section>';
		}
	}

	/** Cards: the whole card is one link; the cover thumbnail is decorative because the title names it. */
	private function listing(): string {
		$galleries = $this->galleries->publicList();
		if ($galleries === []) { return '<p>' . esc_html__('No galleries are available yet.', 'js-tools') . '</p>'; }
		$html = '<ul class="js-tools-galleries__list">';
		foreach ($galleries as $gallery) {
			$cover = is_string($gallery['coverUrl'] ?? null)
				? '<img src="' . esc_url($gallery['coverUrl']) . '" alt="" loading="lazy" decoding="async">'
				: '<span class="js-tools-galleries__placeholder">' . $this->icon(self::ICON_IMAGES, 32) . '</span>';
			$html .= '<li class="js-tools-galleries__item"><a class="js-tools-galleries__card" href="' . esc_url($this->url(['js-gallery' => (int) $gallery['id']])) . '">'
				. '<span class="js-tools-galleries__cover">' . $cover . '</span>'
				. '<span class="js-tools-galleries__body"><span class="js-tools-galleries__title">' . esc_html($gallery['title']) . '</span>'
				. '<span class="js-tools-galleries__meta">' . $this->date($gallery['date']) . ' · ' . esc_html($this->count((int) $gallery['photoCount'])) . '</span></span></a></li>';
		}
		return $html . '</ul>';
	}

	private function icon(string $paths, int $size): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}

	/** Round icon link, or a non-interactive disabled lookalike at either end. */
	private function pageLink(string $rel, string $label, string $icon, ?string $href): string {
		if ($href === null) { return '<a class="js-tools-galleries__page" role="link" aria-disabled="true" aria-label="' . esc_attr($label) . '">' . $this->icon($icon, 20) . '</a>'; }
		return '<a class="js-tools-galleries__page" rel="' . $rel . '" href="' . esc_url($href) . '" aria-label="' . esc_attr($label) . '">' . $this->icon($icon, 20) . '</a>';
	}

	/** @param array<string,mixed> $gallery */
	private function grid(array $gallery): string {
		$id = (int) $gallery['id'];
		$page = $this->query('js-gallery-page', self::MAX_PAGE) ?? 1;
		$result = $this->galleries->publicPhotos($id, $page, self::PER_PAGE);
		$total = (int) $result['total'];
		$pages = max(1, (int) ceil($total / self::PER_PAGE));
		if ($page > $pages) {
			$page = $pages;
			$result = $this->galleries->publicPhotos($id, $page, self::PER_PAGE);
		}
		$messages = [
			'dialog' => __('Photo viewer', 'js-tools'),
			'close' => __('Close', 'js-tools'),
			'previous' => __('Previous photo', 'js-tools'),
			'next' => __('Next photo', 'js-tools'),
			'download' => __('Download', 'js-tools'),
			/* translators: 1: photo position, 2: total number of photos. */
			'counter' => __('%1$s of %2$s', 'js-tools'),
			'error' => __('This photo could not be loaded.', 'js-tools'),
		];
		$html = $this->backLink() . '<div class="js-tools-galleries__header"><div class="js-tools-galleries__intro"><h2 class="js-tools-galleries__heading">' . esc_html($gallery['title']) . '</h2>'
			. '<p class="js-tools-galleries__meta">' . $this->date($gallery['date']) . ' · ' . esc_html($this->count($total)) . '</p></div>';
		if ($pages > 1) {
			$html .= '<nav class="js-tools-galleries__pagination" aria-label="' . esc_attr__('Gallery pages', 'js-tools') . '">'
				/* translators: 1: current page, 2: number of pages. */
				. '<span class="js-tools-galleries__pages" aria-current="page">' . esc_html(sprintf(__('Page %1$s of %2$s', 'js-tools'), number_format_i18n($page), number_format_i18n($pages))) . '</span>'
				. $this->pageLink('prev', __('Previous page', 'js-tools'), self::ICON_PREVIOUS, $page > 1 ? $this->url(['js-gallery' => $id, 'js-gallery-page' => $page > 2 ? $page - 1 : false]) : null)
				. $this->pageLink('next', __('Next page', 'js-tools'), self::ICON_NEXT, $page < $pages ? $this->url(['js-gallery' => $id, 'js-gallery-page' => $page + 1]) : null)
				. '</nav>';
		}
		$html .= '</div>';
		if ($result['photos'] === []) { return $html . '<p>' . esc_html__('This gallery has no photos yet.', 'js-tools') . '</p>'; }
		$html .= '<ul class="js-tools-galleries__grid" data-js-tools-gallery data-total="' . $total . '" data-messages="' . esc_attr((string) wp_json_encode($messages)) . '">';
		foreach (array_values($result['photos']) as $index => $photo) {
			$position = ($page - 1) * self::PER_PAGE + $index + 1;
			/* translators: 1: photo position, 2: total number of photos. */
			$alt = sprintf(__('Photo %1$s of %2$s', 'js-tools'), number_format_i18n($position), number_format_i18n($total));
			$html .= '<li><a class="js-tools-galleries__photo" href="' . esc_url($photo['webUrl']) . '" data-position="' . $position . '" data-download="' . esc_url($photo['downloadUrl']) . '" data-width="' . (int) $photo['width'] . '" data-height="' . (int) $photo['height'] . '">'
				. '<img src="' . esc_url($photo['thumbUrl']) . '" width="' . (int) $photo['thumbWidth'] . '" height="' . (int) $photo['thumbHeight'] . '" loading="lazy" decoding="async" alt="' . esc_attr($alt) . '"></a></li>';
		}
		return $html . '</ul>';
	}

	/** @param array<string,mixed> $gallery */
	private function unlockForm(array $gallery): string {
		$errors = [
			'password' => __('The password is incorrect. Please try again.', 'js-tools'),
			'throttled' => __('Too many attempts. Please wait a few minutes and try again.', 'js-tools'),
			'unavailable' => __('The gallery could not be unlocked right now. Please try again later.', 'js-tools'),
		];
		$error = $_GET['js-gallery-error'] ?? '';
		$message = is_string($error) ? ($errors[$error] ?? '') : '';
		$inputId = wp_unique_id('js-tools-gallery-password-');
		$errorId = $inputId . '-error';
		$return = $this->url(['js-gallery' => (int) $gallery['id'], 'js-gallery-page' => $this->query('js-gallery-page', self::MAX_PAGE) ?? false]);
		$html = $this->backLink() . '<h2 class="js-tools-galleries__heading">' . esc_html($gallery['title']) . '</h2>'
			. '<form class="js-tools-galleries__unlock" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
			. '<input type="hidden" name="action" value="js_tools_gallery_unlock">'
			. '<input type="hidden" name="gallery" value="' . (int) $gallery['id'] . '">'
			. '<input type="hidden" name="return" value="' . esc_url($return) . '">'
			. '<p class="js-tools-galleries__help">' . esc_html__('This gallery is protected. Enter the password to view the photos.', 'js-tools') . '</p>';
		if ($message !== '') { $html .= '<p class="js-tools-galleries__error" id="' . esc_attr($errorId) . '" role="alert">' . esc_html($message) . '</p>'; }
		$html .= '<label for="' . esc_attr($inputId) . '">' . esc_html__('Password', 'js-tools') . '</label>'
			. '<input type="password" id="' . esc_attr($inputId) . '" name="password" autocomplete="current-password" required autofocus'
			. ($message !== '' ? ' aria-invalid="true" aria-describedby="' . esc_attr($errorId) . '"' : '') . '>'
			. '<button class="wp-element-button" type="submit">' . esc_html__('View photos', 'js-tools') . '</button></form>';
		return $html;
	}

	private function backLink(): string {
		return '<p class="js-tools-galleries__back"><a href="' . esc_url($this->url([])) . '">' . esc_html__('All galleries', 'js-tools') . '</a></p>';
	}

	/**
	 * Current page URL with foreign query args kept and the block's own args replaced by $set.
	 * @param array<string,int|false> $set
	 */
	private function url(array $set): string {
		$objectId = get_queried_object_id();
		$permalink = $objectId > 0 ? get_permalink($objectId) : false;
		$kept = [];
		foreach (wp_unslash($_GET) as $key => $value) {
			if (!in_array((string) $key, self::QUERY_KEYS, true)) { $kept[rawurlencode((string) $key)] = $value; }
		}
		// add_query_arg does not encode new values; foreign args come decoded from $_GET.
		return add_query_arg(array_merge(urlencode_deep($kept), $set), is_string($permalink) && $permalink !== '' ? $permalink : home_url('/'));
	}

	/** Positive canonical integer from the query string, or null when absent/invalid. */
	private function query(string $key, int $max): ?int {
		$value = $_GET[$key] ?? null;
		if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/D', $value) !== 1) { return null; }
		$number = (int) $value;
		return $number <= $max ? $number : null;
	}

	private function count(int $count): string {
		/* translators: %s: number of photos. */
		return sprintf(_n('%s photo', '%s photos', $count, 'js-tools'), number_format_i18n($count));
	}

	private function date(string $date): string {
		$timestamp = (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
		return '<time datetime="' . esc_attr($date) . '">' . esc_html(wp_date(get_option('date_format'), $timestamp, new \DateTimeZone('UTC'))) . '</time>';
	}
}
