<?php

declare(strict_types=1);

namespace JSTools\Gallery;

/**
 * Re-encodes an upload into a web JPEG and a thumbnail from decoded pixels only. Of the supplied
 * metadata only EXIF DateTimeOriginal survives, as a database value; GPS, comments and profiles do not.
 */
final class Images {
	private const MAX_BYTES = 25 * 1024 * 1024;
	private const MAX_PIXELS = 40000000;
	private const WEB_EDGE = 2048;
	private const THUMB_EDGE = 480;
	private const QUALITY = 82;
	private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

	/**
	 * Returned files are temporary and owned by the caller, who must move or delete them.
	 *
	 * @return array{web:string,thumb:string,width:int,height:int,thumbWidth:int,thumbHeight:int,bytes:int,takenAt:?string} takenAt is null without an EXIF capture time
	 * @throws \InvalidArgumentException when the upload is not an acceptable image (user-facing message)
	 * @throws \RuntimeException when processing fails
	 */
	public function process(string $path): array {
		$bytes = is_file($path) ? filesize($path) : false;
		$limit = min(max(0, (int) wp_max_upload_size()) ?: self::MAX_BYTES, self::MAX_BYTES);
		if ($bytes === false || $bytes < 1 || $bytes > $limit) {
			/* translators: %d: maximum upload size in megabytes */
			throw new \InvalidArgumentException(sprintf(__('Use a JPEG, PNG or WebP photo of at most %d MB.', 'js-tools'), max(1, intdiv($limit, 1024 * 1024))));
		}
		$details = @getimagesize($path);
		if (!is_array($details) || !in_array($details['mime'], self::TYPES, true) || $details[0] < 1 || $details[1] < 1 || $details[0] * $details[1] > self::MAX_PIXELS) {
			throw new \InvalidArgumentException(__('Use a JPEG, PNG or WebP photo of at most 40 megapixels.', 'js-tools'));
		}
		// Read before re-encoding: the encoded files never contain EXIF.
		$takenAt = $details['mime'] === 'image/jpeg' ? $this->takenAt($path) : null;
		wp_raise_memory_limit('image');
		$files = [];
		try {
			$web = $this->encode($path, self::WEB_EDGE, true, $files);
			$thumb = $this->encode($web['path'], self::THUMB_EDGE, false, $files);
			$size = filesize($web['path']);
			if ($size === false) {
				throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
			}
		} catch (\Throwable $error) {
			$this->delete($files);
			throw $error;
		}
		$this->delete(array_diff($files, [$web['path'], $thumb['path']]));
		return ['web' => $web['path'], 'thumb' => $thumb['path'], 'width' => $web['width'], 'height' => $web['height'], 'thumbWidth' => $thumb['width'], 'thumbHeight' => $thumb['height'], 'bytes' => $size, 'takenAt' => $takenAt];
	}

	private function takenAt(string $path): ?string {
		if (!function_exists('exif_read_data')) {
			return null;
		}
		try {
			$exif = @exif_read_data($path, 'EXIF');
		} catch (\ValueError) {
			return null;
		}
		$value = is_array($exif) ? ($exif['DateTimeOriginal'] ?? null) : null;
		if (!is_string($value)) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat('!Y:m:d H:i:s', trim($value));
		if ($date === false || $date->format('Y:m:d H:i:s') !== trim($value) || (int) $date->format('Y') < 1900) {
			return null;
		}
		return $date->format('Y-m-d H:i:s');
	}

	/**
	 * @param list<string> $files temporary paths created so far, extended for cleanup
	 * @return array{path:string,width:int,height:int}
	 */
	private function encode(string $source, int $edge, bool $original, array &$files): array {
		$editor = wp_get_image_editor($source);
		if (is_wp_error($editor)) {
			if ($original) {
				throw new \InvalidArgumentException(__('This photo could not be read. Choose another file.', 'js-tools'));
			}
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		$editor->set_quality(self::QUALITY);
		if ($original && is_wp_error($editor->maybe_exif_rotate())) {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		$size = $editor->get_size();
		// WordPress editors report an error instead of a no-op when no downscale is needed: never upscale.
		if (max($size['width'], $size['height']) > $edge && is_wp_error($editor->resize($edge, $edge, false))) {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		$reserved = tempnam(get_temp_dir(), 'js-tools-gallery-');
		if ($reserved === false) {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		$files[] = $reserved;
		$files[] = $reserved . '.jpg';
		$saved = $editor->save($reserved . '.jpg', 'image/jpeg');
		if (is_wp_error($saved) || !is_string($saved['path'] ?? null)) {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		$files[] = $saved['path'];
		$this->strip($saved['path']);
		$details = @getimagesize($saved['path']);
		if (!is_array($details) || $details['mime'] !== 'image/jpeg') {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		}
		return ['path' => $saved['path'], 'width' => $details[0], 'height' => $details[1]];
	}

	/** WordPress's Imagick editor removes profiles but can retain comments; GD writes decoded pixels only. */
	private function strip(string $path): void {
		if (!class_exists(\Imagick::class)) {
			return;
		}
		$image = null;
		try {
			$image = new \Imagick($path);
			$image->stripImage();
			if (!$image->writeImage($path)) {
				throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
			}
		} catch (\ImagickException) {
			throw new \RuntimeException(__('The photo could not be processed.', 'js-tools'));
		} finally {
			$image?->clear();
		}
	}

	/** @param array<string> $files */
	private function delete(array $files): void {
		foreach (array_unique($files) as $file) {
			if (is_file($file)) {
				@unlink($file);
			}
		}
	}
}
