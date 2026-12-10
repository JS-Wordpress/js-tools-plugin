<?php

declare(strict_types=1);

namespace JSTools\Gallery;

use JSTools\Contact\Failure;

/** Manager gallery service plus the narrow public projection rendered by the block.
 * Writes share one advisory lock, CAS on revision and committed readback; once COMMIT was
 * attempted every failure is reported as an uncertain 503, never as a retryable 4xx.
 */
final class Galleries {
	public const MAX_ID = 9007199254740991;
	public const MAX_UPLOAD_BYTES = 26214400;

	public function __construct(
		private readonly \wpdb $db,
		private readonly Schema $schema,
		private readonly Storage $storage,
		private readonly Images $images,
		private readonly Access $access,
	) {}

	/** @return list<array<string,mixed>> */
	public function list(): array {
		$this->manager();
		return $this->quiet(function (): array {
			$rows = $this->rows($this->select() . ' ORDER BY g.gallery_date DESC, g.id DESC LIMIT 1001');
			if (count($rows) > 1000) { throw Failure::storage(); }
			return array_map(fn(array $row): array => $this->dto($row), $rows);
		});
	}

	/** @return array<string,mixed> */
	public function get(int $id): array {
		$this->manager();
		$id = self::id($id);
		return $this->quiet(fn(): array => $this->dto($this->row($id)));
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function create(array $body): array {
		$this->manager();
		$value = self::definition($body, ['title', 'date', 'status']);
		if ($value['status'] === 'published') { throw self::needsPassword(); }
		return $this->transaction(function (int $connection, string $lock) use ($value): array {
			$now = gmdate('Y-m-d H:i:s');
			$columns = $value + ['password_hash' => '', 'password_revision' => random_int(1 << 20, 1 << 52), 'revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'cover_photo_id' => 0];
			$id = $this->insert('galleries', $columns, $connection, $lock);
			return $this->dto(['id' => $id, 'photo_count' => 0] + $columns);
		}, fn(array $expected): array => $this->committed($expected));
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function update(int $id, array $body): array {
		$this->manager();
		$id = self::id($id);
		$value = self::definition($body, ['title', 'date', 'status', 'revision']);
		$revision = self::revision($body['revision']);
		return $this->transaction(function (int $connection, string $lock) use ($id, $value, $revision): array {
			$current = $this->row($id);
			if ((int) $current['revision'] !== $revision) { throw self::conflict(); }
			if ($value['status'] === 'published' && $current['password_hash'] === '') { throw self::needsPassword(); }
			$columns = $value + ['revision' => $revision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')];
			$this->change($id, $revision, $columns, $connection, $lock);
			return $this->dto(array_replace($current, $columns));
		}, fn(array $expected): array => $this->committed($expected));
	}

	/** Replaces the one-way hash; the incremented password_revision revokes every guest grant.
	 * @param array<string,mixed> $body @return array<string,mixed>
	 */
	public function setPassword(int $id, array $body): array {
		$this->manager();
		$id = self::id($id);
		if (array_keys($body) !== ['password', 'revision'] && array_keys($body) !== ['revision', 'password']) { throw new \InvalidArgumentException(__('Provide exactly the new password and revision.', 'js-tools')); }
		$password = $body['password'];
		if (!is_string($password) || preg_match('//u', $password) !== 1 || preg_match_all('/./us', $password) < 8 || preg_match_all('/./us', $password) > 200) {
			throw new \InvalidArgumentException(__('Use a gallery password with 8 to 200 characters.', 'js-tools'));
		}
		$revision = self::revision($body['revision']);
		// Hash before taking the shared lock: it is deliberately slow.
		$hash = Password::hash($password);
		return $this->transaction(function (int $connection, string $lock) use ($id, $revision, $hash): array {
			$current = $this->row($id);
			if ((int) $current['revision'] !== $revision) { throw self::conflict(); }
			$columns = ['password_hash' => $hash, 'password_revision' => (int) $current['password_revision'] + 1, 'revision' => $revision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')];
			$this->change($id, $revision, $columns, $connection, $lock);
			return $this->dto(array_replace($current, $columns));
		}, fn(array $expected): array => $this->committed($expected));
	}

	/** The cover thumbnail becomes public for a published gallery (Delivery), so only a photo of
	 * this gallery can be chosen; null removes the cover.
	 * @param array<string,mixed> $body {photoId:int|null,revision:int} @return array<string,mixed>
	 */
	public function setCover(int $id, array $body): array {
		$this->manager();
		$id = self::id($id);
		$keys = array_keys($body);
		sort($keys);
		if ($keys !== ['photoId', 'revision']) { throw new \InvalidArgumentException(__('Provide exactly the cover photo and revision.', 'js-tools')); }
		$photoId = $body['photoId'] === null ? null : self::id($body['photoId']);
		$revision = self::revision($body['revision']);
		return $this->transaction(function (int $connection, string $lock) use ($id, $photoId, $revision): array {
			$current = $this->row($id);
			if ((int) $current['revision'] !== $revision) { throw self::conflict(); }
			$uuid = null;
			if ($photoId !== null) {
				$photo = $this->db->get_row($this->db->prepare('SELECT * FROM ' . $this->schema->table('photos') . ' WHERE id = %d AND gallery_id = %d', $photoId, $id), ARRAY_A);
				if ($this->db->last_error !== '') { throw Failure::storage(); }
				if (!is_array($photo)) { throw new Failure(404, __('The photo was not found in this gallery.', 'js-tools')); }
				$uuid = (string) $photo['uuid'];
			}
			$columns = ['cover_photo_id' => $photoId ?? 0, 'revision' => $revision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')];
			$this->change($id, $revision, $columns, $connection, $lock);
			return $this->dto(array_replace($current, $columns, ['cover_uuid' => $uuid]));
		}, fn(array $expected): array => $this->committed($expected));
	}

	/** Rows are removed atomically first; files follow because a filesystem cannot roll back.
	 * @return array{deleted:true}
	 */
	public function delete(int $id, int $revision): array {
		$this->manager();
		$id = self::id($id);
		$revision = self::revision($revision);
		$this->transaction(function (int $connection, string $lock) use ($id, $revision): array {
			$current = $this->row($id);
			if ((int) $current['revision'] !== $revision) { throw self::conflict(); }
			$this->execute($this->db->prepare('DELETE FROM ' . $this->schema->table('photos') . ' WHERE gallery_id = %d', $id) . ' AND ' . $this->locked($connection, $lock));
			$affected = $this->execute($this->db->prepare('DELETE FROM ' . $this->schema->table('galleries') . ' WHERE id = %d AND revision = %d', $id, $revision) . ' AND ' . $this->locked($connection, $lock));
			if ($affected !== 1) { throw Failure::storage(); }
			return ['deleted' => true];
		}, function (array $expected) use ($id): array {
			$row = $this->db->get_row($this->db->prepare($this->select() . ' WHERE g.id = %d', $id), ARRAY_A);
			$photos = (int) $this->scalar($this->db->prepare('SELECT COUNT(*) FROM ' . $this->schema->table('photos') . ' WHERE gallery_id = %d', $id));
			if ($row !== null || $this->db->last_error !== '' || $photos !== 0) { throw Failure::storage(); }
			return $expected;
		});
		try { $this->storage->deleteGallery($id); }
		catch (\RuntimeException) { throw new Failure(503, __('The gallery was deleted, but its files could not be removed yet. The daily cleanup will remove them.', 'js-tools')); }
		return ['deleted' => true];
	}

	/** @return array{photos:list<array<string,mixed>>,total:int,page:int,perPage:int} */
	public function photos(int $id, int $page, int $perPage): array {
		$this->manager();
		$id = self::id($id);
		self::paging($page, $perPage);
		return $this->quiet(function () use ($id, $page, $perPage): array {
			$this->row($id);
			return $this->page($id, $page, $perPage) + ['page' => $page, 'perPage' => $perPage];
		});
	}

	/** Idempotent per gallery by SHA-256 of the original file (client hash when the browser resized it, else the uploaded bytes).
	 * @param array<string,mixed> $file PHP upload entry @return array{photo:array<string,mixed>,duplicate:bool}
	 */
	public function upload(int $id, array $file, ?string $sourceHash = null, ?string $takenAt = null): array {
		$this->manager();
		$id = self::id($id);
		if ($sourceHash !== null && preg_match('/\A[0-9a-f]{64}\z/', $sourceHash) !== 1) { throw new \InvalidArgumentException(__('The photo checksum is invalid.', 'js-tools')); }
		if ($takenAt !== null && !self::validTakenAt($takenAt)) { throw new \InvalidArgumentException(__('The capture time is invalid.', 'js-tools')); }
		if (!$this->storage->accepts()) { throw new Failure(503, __('Private photo storage is not available. Ask an administrator to check the gallery storage.', 'js-tools')); }
		if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
			throw new \InvalidArgumentException(__('Choose a JPEG, PNG or WebP photo within the upload size limit.', 'js-tools'));
		}
		$path = $file['tmp_name'];
		$hash = $sourceHash ?? hash_file('sha256', $path);
		if (!is_string($hash)) { throw Failure::storage(); }
		$existing = $this->quiet(function () use ($id, $hash): ?array {
			$this->row($id);
			return $this->existing($id, $hash);
		});
		if ($existing !== null) { return ['photo' => $this->photo($existing), 'duplicate' => true]; }
		// Decoding/resizing is slow; never hold the DB lock or a transaction for it.
		try { $image = $this->images->process($path); }
		catch (Failure $error) { throw $error; }
		catch (\RuntimeException) { throw new Failure(422, __('This photo could not be processed. Try again or choose a smaller image.', 'js-tools')); }
		$uuid = wp_generate_uuid4();
		$attempted = false;
		try {
			try {
				$this->storage->store($id, $uuid, 'web', $image['web']);
				$this->storage->store($id, $uuid, 'thumb', $image['thumb']);
			} catch (Failure $error) { throw $error; }
			catch (\RuntimeException) { throw Failure::storage(); }
			$columns = ['gallery_id' => $id, 'uuid' => $uuid, 'source_hash' => $hash, 'taken_at' => self::takenAt($image['takenAt'] ?? ($takenAt !== null ? str_replace('T', ' ', $takenAt) : current_time('mysql'))), 'width' => (int) $image['width'], 'height' => (int) $image['height'], 'thumb_width' => (int) $image['thumbWidth'], 'thumb_height' => (int) $image['thumbHeight'], 'bytes' => (int) $image['bytes'], 'created_at' => gmdate('Y-m-d H:i:s')];
			$result = $this->transaction(function (int $connection, string $lock) use ($id, $hash, $columns): array {
				$this->row($id);
				// A concurrent upload of the same bytes won the race: resolve to its committed row.
				$raced = $this->existing($id, $hash);
				if ($raced !== null) { return ['photo' => $this->photo($raced), 'duplicate' => true]; }
				$photoId = $this->insert('photos', $columns, $connection, $lock);
				return ['photo' => $this->photo(['id' => $photoId] + $columns), 'duplicate' => false];
			}, function (array $expected): array {
				$row = $this->db->get_row($this->db->prepare('SELECT * FROM ' . $this->schema->table('photos') . ' WHERE id = %d', $expected['photo']['id']), ARRAY_A);
				if (!is_array($row) || $this->db->last_error !== '' || $this->photo($row) !== $expected['photo']) { throw Failure::storage(); }
				return $expected;
			}, $attempted);
		} catch (\Throwable $error) {
			// Before COMMIT no row can reference these files. Afterwards the row may exist, so keep them.
			if (!$attempted) {
				try { $this->storage->deletePhoto($id, $uuid); }
				catch (\RuntimeException) { /* Report the original failure; leftovers are removed with the gallery. */ }
			}
			throw $error;
		} finally {
			foreach ([$image['web'], $image['thumb']] as $temporary) {
				if (is_file($temporary)) { wp_delete_file($temporary); }
			}
		}
		if ($result['duplicate']) {
			try { $this->storage->deletePhoto($id, $uuid); }
			catch (\RuntimeException) { throw Failure::storage(); }
		}
		return $result;
	}

	/** @param array<string,mixed> $body @return array{deleted:int} */
	public function deletePhotos(int $id, array $body): array {
		$this->manager();
		$id = self::id($id);
		if (array_keys($body) !== ['ids'] || !is_array($body['ids']) || !array_is_list($body['ids']) || $body['ids'] === [] || count($body['ids']) > 200) {
			throw new \InvalidArgumentException(__('Select between 1 and 200 photos.', 'js-tools'));
		}
		$ids = array_map(static fn(mixed $photoId): int => self::id($photoId), $body['ids']);
		if (count(array_unique($ids)) !== count($ids)) { throw new \InvalidArgumentException(__('Each photo may only be selected once.', 'js-tools')); }
		$photos = $this->schema->table('photos');
		$where = $this->db->prepare("FROM {$photos} WHERE gallery_id = %d", $id) . ' AND id IN (' . implode(',', $ids) . ')';
		$result = $this->transaction(function (int $connection, string $lock) use ($id, $ids, $where): array {
			$current = $this->row($id);
			$rows = $this->rows("SELECT * {$where}");
			if (count($rows) !== count($ids)) { throw new Failure(404, __('One or more photos were not found in this gallery.', 'js-tools')); }
			if ($this->execute("DELETE {$where} AND " . $this->locked($connection, $lock)) !== count($ids)) { throw Failure::storage(); }
			// A deleted cover is cleared atomically; it is a dependent reference, not an edit, so the revision stays.
			$cover = (int) $current['cover_photo_id'];
			if (in_array($cover, $ids, true)) {
				$sql = 'UPDATE ' . $this->schema->table('galleries') . $this->db->prepare(' SET cover_photo_id = 0 WHERE id = %d AND revision = %d AND cover_photo_id = %d', $id, (int) $current['revision'], $cover);
				if ($this->execute($sql . ' AND ' . $this->locked($connection, $lock)) !== 1) { throw Failure::storage(); }
			}
			return ['deleted' => count($ids), 'uuids' => array_column($rows, 'uuid')];
		}, function (array $expected) use ($id, $ids, $where): array {
			if ((int) $this->scalar("SELECT COUNT(*) {$where}") !== 0) { throw Failure::storage(); }
			try { $gallery = $this->row($id); }
			catch (Failure) { throw Failure::storage(); }
			if (in_array((int) $gallery['cover_photo_id'], $ids, true)) { throw Failure::storage(); }
			return $expected;
		});
		$failed = false;
		foreach ($result['uuids'] as $uuid) {
			try { $this->storage->deletePhoto($id, $uuid); }
			catch (\RuntimeException) { $failed = true; }
		}
		if ($failed) { throw new Failure(503, __('The photos were deleted, but some files could not be removed.', 'js-tools')); }
		return ['deleted' => $result['deleted']];
	}

	/** @return array{status:string,location:string,maxUploadBytes:int} */
	public function storage(bool $refresh): array {
		$this->manager();
		$status = $this->storage->status($refresh);
		return ['status' => $status['status'], 'location' => $status['location'], 'maxUploadBytes' => min(wp_max_upload_size(), self::MAX_UPLOAD_BYTES)];
	}

	/** Public, unauthenticated: published galleries only; the only image reference is the chosen
	 * cover thumbnail, which Delivery serves to anyone while the gallery is published.
	 * @return list<array{id:int,title:string,date:string,photoCount:int,coverUrl:?string}>
	 */
	public function publicList(): array {
		return $this->quiet(function (): array {
			$rows = $this->rows($this->select() . " WHERE g.status = 'published' ORDER BY g.gallery_date DESC, g.id DESC LIMIT 100");
			return array_map(fn(array $row): array => ['id' => (int) $row['id'], 'title' => $row['title'], 'date' => $row['gallery_date'], 'photoCount' => (int) $row['photo_count'], 'coverUrl' => $this->coverUrl($row)], $rows);
		});
	}

	/** Shape expected by Access::canView; callers must authorize before rendering photos.
	 * @return array{id:int,title:string,date:string,status:string,password_revision:int}|null
	 */
	public function publicGallery(int $id): ?array {
		if ($id < 1 || $id > self::MAX_ID) { return null; }
		return $this->quiet(function () use ($id): ?array {
			$row = $this->db->get_row($this->db->prepare($this->select() . ' WHERE g.id = %d', $id), ARRAY_A);
			if ($this->db->last_error !== '') { throw Failure::storage(); }
			if (!is_array($row)) { return null; }
			return ['id' => (int) $row['id'], 'title' => $row['title'], 'date' => $row['gallery_date'], 'status' => $row['status'], 'password_revision' => (int) $row['password_revision']];
		});
	}

	/** Callers must have checked Access::canView for this gallery.
	 * @return array{photos:list<array<string,mixed>>,total:int}
	 */
	public function publicPhotos(int $id, int $page, int $perPage): array {
		$id = self::id($id);
		self::paging($page, $perPage);
		return $this->quiet(fn(): array => $this->page($id, $page, $perPage));
	}

	private function manager(): void {
		if (!$this->access->manager()) { throw new Failure(403, __('Gallery management is not allowed.', 'js-tools')); }
	}

	/**
	 * @template T
	 * @param callable():T $operation
	 * @return T
	 */
	private function quiet(callable $operation): mixed {
		$previous = $this->db->suppress_errors(true);
		try {
			if (!$this->schema->ensure()) { throw Failure::storage(); }
			return $operation();
		} finally { $this->db->suppress_errors($previous); }
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') { throw Failure::storage(); }
		return $rows;
	}

	private function scalar(string $sql): mixed {
		$value = $this->db->get_var($sql);
		if ($value === null || $this->db->last_error !== '') { throw Failure::storage(); }
		return $value;
	}

	private function execute(string $sql): int {
		$result = $this->db->query($sql);
		if ($result === false || $this->db->last_error !== '') { throw Failure::storage(); }
		return (int) $result;
	}

	private function select(): string {
		$photos = $this->schema->table('photos');
		return "SELECT g.*, (SELECT COUNT(*) FROM {$photos} p WHERE p.gallery_id = g.id) AS photo_count, (SELECT c.uuid FROM {$photos} c WHERE c.id = g.cover_photo_id AND c.gallery_id = g.id) AS cover_uuid FROM " . $this->schema->table('galleries') . ' g';
	}

	/** @return array<string,mixed> */
	private function row(int $id): array {
		$row = $this->db->get_row($this->db->prepare($this->select() . ' WHERE g.id = %d', $id), ARRAY_A);
		if ($this->db->last_error !== '') { throw Failure::storage(); }
		if (!is_array($row)) { throw new Failure(404, __('Gallery not found.', 'js-tools')); }
		return $row;
	}

	/** @return array<string,mixed>|null */
	private function existing(int $id, string $hash): ?array {
		$row = $this->db->get_row($this->db->prepare('SELECT * FROM ' . $this->schema->table('photos') . ' WHERE gallery_id = %d AND source_hash = %s', $id, $hash), ARRAY_A);
		if ($this->db->last_error !== '') { throw Failure::storage(); }
		return is_array($row) ? $row : null;
	}

	/** @return array{photos:list<array<string,mixed>>,total:int} */
	private function page(int $id, int $page, int $perPage): array {
		$photos = $this->schema->table('photos');
		$total = (int) $this->scalar($this->db->prepare("SELECT COUNT(*) FROM {$photos} WHERE gallery_id = %d", $id));
		$rows = $this->rows($this->db->prepare("SELECT * FROM {$photos} WHERE gallery_id = %d ORDER BY taken_at ASC, id ASC LIMIT %d OFFSET %d", $id, $perPage, ($page - 1) * $perPage));
		return ['photos' => array_map(fn(array $row): array => $this->photo($row), $rows), 'total' => $total];
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function dto(array $row): array {
		return [
			'id' => (int) $row['id'], 'title' => (string) $row['title'], 'date' => (string) $row['gallery_date'], 'status' => (string) $row['status'],
			'hasPassword' => $row['password_hash'] !== '', 'photoCount' => (int) $row['photo_count'], 'revision' => (int) $row['revision'],
			'createdAt' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z', 'updatedAt' => str_replace(' ', 'T', (string) $row['updated_at']) . 'Z',
			'coverPhotoId' => (int) $row['cover_photo_id'] > 0 ? (int) $row['cover_photo_id'] : null, 'coverUrl' => $this->coverUrl($row),
		];
	}

	/** @param array<string,mixed> $row */
	private function coverUrl(array $row): ?string {
		$uuid = (string) ($row['cover_uuid'] ?? '');
		return $uuid === '' ? null : Delivery::url($uuid, 'thumb');
	}

	/** takenAt is camera wall-clock time without a zone (EXIF carries none). @param array<string,mixed> $row @return array<string,mixed> */
	private function photo(array $row): array {
		$uuid = (string) $row['uuid'];
		return [
			'id' => (int) $row['id'], 'uuid' => $uuid, 'width' => (int) $row['width'], 'height' => (int) $row['height'],
			'thumbWidth' => (int) $row['thumb_width'], 'thumbHeight' => (int) $row['thumb_height'], 'takenAt' => str_replace(' ', 'T', (string) $row['taken_at']),
			'sourceHash' => (string) $row['source_hash'], 'thumbUrl' => Delivery::url($uuid, 'thumb'), 'webUrl' => Delivery::url($uuid, 'web'), 'downloadUrl' => Delivery::url($uuid, 'web', true),
		];
	}

	/** @param array<string,mixed> $expected @return array<string,mixed> */
	private function committed(array $expected): array {
		try { $saved = $this->dto($this->row($expected['id'])); }
		catch (Failure) { throw Failure::storage(); }
		if ($saved !== $expected) { throw Failure::storage(); }
		return $saved;
	}

	/** @param callable(int,string):array<mixed> $operation @param callable(array<mixed>):array<mixed> $readback @return array<mixed> */
	private function transaction(callable $operation, callable $readback, bool &$attempted = false): array {
		return $this->quiet(function () use ($operation, $readback, &$attempted): array {
			$lock = 'js_gallery_edit_' . substr(hash('sha256', $this->schema->table('galleries')), 0, 40);
			$connection = (int) $this->scalar('SELECT CONNECTION_ID()');
			if ($connection < 1 || (string) $this->scalar($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { throw Failure::storage(); }
			try {
				$this->guard($connection, $lock);
				$this->execute('START TRANSACTION');
				try {
					$this->manager();
					$expected = $operation($connection, $lock);
					$this->manager();
					$this->guard($connection, $lock);
					$attempted = true;
					$this->execute('COMMIT');
					$this->guard($connection, $lock);
					$saved = $readback($expected);
					$this->guard($connection, $lock);
					$this->manager();
					return $saved;
				} catch (\Throwable $error) {
					$this->db->query('ROLLBACK');
					// Once COMMIT was attempted the write may persist; never report a safely retryable denial.
					throw $attempted ? Failure::storage() : $error;
				}
			} finally { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
		});
	}

	private function guard(int $connection, string $lock): void {
		if ((int) $this->scalar('SELECT CONNECTION_ID()') !== $connection || (int) $this->scalar($this->db->prepare('SELECT IS_USED_LOCK(%s)', $lock)) !== $connection) { throw Failure::storage(); }
	}

	/** Fresh authority and lock ownership immediately before a mutation; returns its SQL guard. */
	private function locked(int $connection, string $lock): string {
		$this->manager();
		$this->guard($connection, $lock);
		return $this->db->prepare('CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = %d', $connection, $lock, $connection);
	}

	/** @param array<string,int|string> $columns */
	private function insert(string $table, array $columns, int $connection, string $lock): int {
		$values = implode(',', array_map(fn(int|string $value): string => $this->db->prepare(is_int($value) ? '%d' : '%s', $value), array_values($columns)));
		$affected = $this->execute('INSERT INTO ' . $this->schema->table($table) . ' (' . implode(',', array_keys($columns)) . ") SELECT {$values} WHERE " . $this->locked($connection, $lock));
		$id = (int) $this->db->insert_id;
		if ($affected !== 1 || $id < 1) { throw Failure::storage(); }
		return $id;
	}

	/** @param array<string,int|string> $columns */
	private function change(int $id, int $revision, array $columns, int $connection, string $lock): void {
		$sets = [];
		foreach ($columns as $column => $value) { $sets[] = $column . ' = ' . $this->db->prepare(is_int($value) ? '%d' : '%s', $value); }
		$sql = 'UPDATE ' . $this->schema->table('galleries') . ' SET ' . implode(',', $sets) . $this->db->prepare(' WHERE id = %d AND revision = %d', $id, $revision);
		if ($this->execute($sql . ' AND ' . $this->locked($connection, $lock)) !== 1) { throw Failure::storage(); }
	}

	private static function id(mixed $value): int {
		if (!is_int($value) || $value < 1 || $value > self::MAX_ID) { throw new \InvalidArgumentException(__('A safe positive integer is required.', 'js-tools')); }
		return $value;
	}

	private static function revision(mixed $value): int {
		$revision = self::id($value);
		if ($revision >= self::MAX_ID) { throw new \InvalidArgumentException(__('The revision is exhausted.', 'js-tools')); }
		return $revision;
	}

	private static function paging(int $page, int $perPage): void {
		if ($page < 1 || $page > 100000 || $perPage < 1 || $perPage > 200) { throw new \InvalidArgumentException(__('Invalid photo page.', 'js-tools')); }
	}

	/** @param array<string,mixed> $body @param list<string> $fields @return array{title:string,gallery_date:string,status:string} */
	private static function definition(array $body, array $fields): array {
		$keys = array_keys($body);
		sort($keys);
		$expected = $fields;
		sort($expected);
		if ($keys !== $expected) { throw new \InvalidArgumentException(__('Provide exactly the editable gallery fields.', 'js-tools')); }
		$title = $body['title'];
		if (!is_string($title) || preg_match('//u', $title) !== 1 || preg_match('/[<>\x00-\x1f\x7f]/u', $title) === 1) { throw new \InvalidArgumentException(__('Use a plain-text title of 1 to 120 characters.', 'js-tools')); }
		$title = (string) preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $title);
		if ($title === '' || preg_match_all('/./us', $title) > 120) { throw new \InvalidArgumentException(__('Use a plain-text title of 1 to 120 characters.', 'js-tools')); }
		$date = $body['date'];
		if (!is_string($date) || preg_match('/\A(20[0-9]{2}|2100)-([0-9]{2})-([0-9]{2})\z/', $date, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) { throw new \InvalidArgumentException(__('Use a valid date from 2000 through 2100.', 'js-tools')); }
		if (!in_array($body['status'], ['draft', 'published'], true)) { throw new \InvalidArgumentException(__('Choose draft or published.', 'js-tools')); }
		return ['title' => $title, 'gallery_date' => $date, 'status' => $body['status']];
	}

	private static function validTakenAt(string $value): bool {
		if (preg_match('/\A(20[0-9]{2}|2100)-([0-9]{2})-([0-9]{2})T([01][0-9]|2[0-3]):([0-5][0-9]):([0-5][0-9])\z/', $value, $m) !== 1) { return false; }
		return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}

	private static function takenAt(mixed $value): string {
		if (!is_string($value) || preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([0-9]{2}:[0-9]{2}:[0-9]{2})\z/', $value, $m) !== 1) { throw new Failure(422, __('This photo could not be processed. Try again or choose a smaller image.', 'js-tools')); }
		return $m[1] . ' ' . $m[2];
	}

	private static function conflict(): Failure {
		return new Failure(409, __('This gallery changed. Reload before saving.', 'js-tools'));
	}

	private static function needsPassword(): \InvalidArgumentException {
		return new \InvalidArgumentException(__('Set a gallery password before publishing.', 'js-tools'));
	}
}
