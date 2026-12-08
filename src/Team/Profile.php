<?php

declare(strict_types=1);

namespace JSTools\Team;

final readonly class Profile {
	public function __construct(
		public int $userId,
		public string $displayName,
		public string $roleTitle,
		public string $bio,
		public string $status,
		public int $revision,
		public int $pictureId = 0,
		public ?string $teamRole = null,
	) {}

	public function edit(string $name, string $title, string $bio, int $revision): self {
		$this->checkRevision($revision);
		self::validateFields($name, $title, $bio);
		$name = trim($name);
		$title = trim($title);
		$bio = trim($bio);
		return new self($this->userId, $name, $title, $bio, 'pending', $this->revision + 1, $this->pictureId, $this->teamRole);
	}

	public function withPicture(int $pictureId, int $revision): self {
		$this->checkRevision($revision);
		return new self($this->userId, $this->displayName, $this->roleTitle, $this->bio, 'pending', $this->revision + 1, $pictureId, $this->teamRole);
	}

	public static function validateFields(string $name, string $title, string $bio): void {
		foreach ([[$name, 100], [$title, 100], [$bio, 500]] as [$value, $limit]) {
			$count = preg_match_all('/./us', trim($value));
			if ($count === false || $count > $limit) {
				throw new \InvalidArgumentException(__('Use valid Unicode text: display name and role title allow at most 100 characters, and biography at most 500 characters.', 'js-tools'));
			}
		}
		if (preg_match('/[^\s\p{Z}]/u', $name) !== 1) {
			throw new \InvalidArgumentException(__('A display name is required.', 'js-tools'));
		}
	}

	public function approve(int $revision, bool $approved = true): self {
		$this->checkRevision($revision);
		if ($approved) {
			self::validateFields($this->displayName, $this->roleTitle, $this->bio);
		}
		return new self($this->userId, $this->displayName, $this->roleTitle, $this->bio, $approved ? 'approved' : 'pending', $this->revision + 1, $this->pictureId, $this->teamRole);
	}

	private function checkRevision(int $revision): void {
		if ($revision !== $this->revision) {
			throw new \DomainException(__('This profile changed. Reload the current profile before saving or approving it.', 'js-tools'));
		}
	}

	/** @return array{userId:int,displayName:string,roleTitle:string,bio:string,status:string,revision:int,pictureId:int,teamRole:?string} */
	public function toArray(): array {
		return get_object_vars($this);
	}

	/** @return array{displayName:string,roleTitle:string,bio:string}|null */
	public function publicProjection(bool $hasAccess): ?array {
		return $hasAccess && $this->status === 'approved'
			? ['displayName' => $this->displayName, 'roleTitle' => $this->roleTitle, 'bio' => $this->bio]
			: null;
	}
}
