<?php

declare(strict_types=1);

namespace JSTools\Team;

/** Public website portraits, deliberately separate from future private gallery storage. */
final class ProfilePictures {
	public function upload(array $file, int $userId): int {
		if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
			throw new \InvalidArgumentException(__('Choose a JPEG, PNG or WebP profile picture.', 'js-tools'));
		}
		$path = $file['tmp_name'];
		$size = filesize($path);
		$details = @getimagesize($path);
		if ($size === false || $size > 5 * 1024 * 1024 || !is_array($details) || !in_array($details['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) || $details[0] * $details[1] > 20000000) {
			throw new \InvalidArgumentException(__('Use a JPEG, PNG or WebP image under 5 MB and 20 megapixels.', 'js-tools'));
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$editor = wp_get_image_editor($path);
		if (is_wp_error($editor)) {
			throw new \InvalidArgumentException(__('This image could not be read. Choose another picture.', 'js-tools'));
		}
		$editor->set_quality(85);
		$rotation = $editor->maybe_exif_rotate();
		if (is_wp_error($rotation)) {
			throw new \RuntimeException(__('The profile picture could not be resized.', 'js-tools'));
		}
		$dimensions = $editor->get_size();
		$result = max($dimensions['width'], $dimensions['height']) > 1280 ? $editor->resize(1280, 1280, false) : true;
		if (is_wp_error($result)) {
			throw new \RuntimeException(__('The profile picture could not be resized.', 'js-tools'));
		}
		$temporary = wp_tempnam('js-tools-profile.jpg');
		if (!$temporary) {
			throw new \RuntimeException(__('The profile picture could not be stored.', 'js-tools'));
		}
		$encoded = null;
		try {
			// Re-encode rather than publishing the supplied bytes, metadata or original filename.
			$saved = $editor->save($temporary, 'image/jpeg');
			if (is_wp_error($saved)) {
				throw new \RuntimeException(__('The profile picture could not be stored.', 'js-tools'));
			}
			$encoded = $saved['path'];
			// WordPress's Imagick editor removes profiles, but can retain image comments.
			// GD encodes only decoded pixels and does not carry those metadata fields.
			if (class_exists(\Imagick::class)) {
				$clean = null;
				try {
					$clean = new \Imagick($encoded);
					$clean->stripImage();
					if (!$clean->writeImage($encoded)) {
						throw new \RuntimeException(__('The profile picture could not be stored.', 'js-tools'));
					}
				} catch (\ImagickException) {
					throw new \RuntimeException(__('The profile picture could not be stored.', 'js-tools'));
				} finally {
					$clean?->clear();
				}
			}
			$attachmentId = media_handle_sideload([
				'name' => 'js-tools-profile-' . wp_generate_uuid4() . '.jpg',
				'tmp_name' => $encoded,
			], 0, null, ['post_title' => __('Team profile picture', 'js-tools')]);
			if (is_wp_error($attachmentId)) {
				throw new \RuntimeException(__('The profile picture could not be stored.', 'js-tools'));
			}
			update_post_meta($attachmentId, '_js_tools_profile_picture', $userId);
			return $attachmentId;
		} finally {
			foreach (array_unique(array_filter([$temporary, $encoded])) as $filePath) {
				if (is_file($filePath)) {
					wp_delete_file($filePath);
				}
			}
		}
	}

	/** Discard only a newly created plugin-owned attachment when its profile write failed. */
	public function discard(int $attachmentId): void {
		if ((int) get_post_meta($attachmentId, '_js_tools_profile_picture', true) > 0) {
			wp_delete_attachment($attachmentId, true);
		}
	}

	public static function url(int $attachmentId, string $size = 'medium'): ?string {
		return $attachmentId > 0 ? (wp_get_attachment_image_url($attachmentId, $size) ?: null) : null;
	}
}
