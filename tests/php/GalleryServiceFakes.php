<?php

declare(strict_types=1);

/** Collaborator doubles under the production class names so Galleries keeps concrete constructor
 * types. Load ONLY inside isolated PHPUnit processes before any real class is autoloaded.
 * Public methods follow docs/GALLERY-CONTRACT.md.
 */

namespace JSTools\Gallery;

final class Storage {
	public bool $accepts = true;
	public array $status = ['status' => 'private', 'location' => 'outside'];
	/** @var list<array{int,string,string}> */
	public array $stored = [];
	/** @var list<array{int,string}> */
	public array $deletedPhotos = [];
	/** @var list<int> */
	public array $deletedGalleries = [];
	public array $statusCalls = [];
	public ?string $failStore = null;
	public bool $failDelete = false;

	public function status(bool $refresh = false): array { $this->statusCalls[] = $refresh; return $this->status; }
	public function accepts(): bool { return $this->accepts; }

	public function store(int $galleryId, string $uuid, string $size, string $sourcePath): void {
		if ($this->failStore === $size) { throw new \RuntimeException('synthetic store failure'); }
		if (!is_file($sourcePath)) { throw new \LogicException('Stored file is missing.'); }
		unlink($sourcePath);
		$this->stored[] = [$galleryId, $uuid, $size];
	}

	public function path(int $galleryId, string $uuid, string $size): string { return '/private/' . $galleryId . '/' . $uuid . '-' . $size . '.jpg'; }

	public function deletePhoto(int $galleryId, string $uuid): void {
		if ($this->failDelete) { throw new \RuntimeException('synthetic delete failure'); }
		$this->deletedPhotos[] = [$galleryId, $uuid];
	}

	public function deleteGallery(int $galleryId): void {
		if ($this->failDelete) { throw new \RuntimeException('synthetic delete failure'); }
		$this->deletedGalleries[] = $galleryId;
	}

	public function cleanup(array $existingGalleryIds): void {}
}

final class Images {
	public array $processed = [];
	/** @var list<string> */
	public array $outputs = [];
	public ?\Throwable $failure = null;
	public ?\Closure $during = null;
	/** EXIF DateTimeOriginal of the uploaded file; null when it carries none. */
	public ?string $takenAt = '2026-06-01 10:00:00';

	/** @return array{web:string,thumb:string,width:int,height:int,thumbWidth:int,thumbHeight:int,bytes:int,takenAt:?string} */
	public function process(string $path): array {
		$this->processed[] = $path;
		if ($this->during !== null) { $callback = $this->during; $this->during = null; $callback(); }
		if ($this->failure !== null) { throw $this->failure; }
		$web = (string) tempnam(sys_get_temp_dir(), 'gallery-web');
		$thumb = (string) tempnam(sys_get_temp_dir(), 'gallery-thumb');
		file_put_contents($web, 'web');
		file_put_contents($thumb, 'thumb');
		array_push($this->outputs, $web, $thumb);
		return ['web' => $web, 'thumb' => $thumb, 'width' => 2048, 'height' => 1365, 'thumbWidth' => 480, 'thumbHeight' => 320, 'bytes' => 123456, 'takenAt' => $this->takenAt];
	}
}

final class Access {
	public bool $manager = true;
	public int $checks = 0;
	/** Runs once at the given check number, e.g. to revoke authority mid-transaction. */
	public ?\Closure $onCheck = null;
	public int $onCheckAt = 0;

	public function manager(): bool {
		++$this->checks;
		if ($this->onCheck !== null && $this->checks === $this->onCheckAt) { ($this->onCheck)(); }
		return $this->manager;
	}
}

final class Delivery {
	public static function url(string $uuid, string $size, bool $download = false): string {
		return 'https://test-only.invalid/?js-tools-photo=' . $uuid . '&size=' . $size . ($download ? '&download=1' : '');
	}
}
