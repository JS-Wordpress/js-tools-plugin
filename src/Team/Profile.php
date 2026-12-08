<?php

declare(strict_types=1);

namespace JSTools\Team;

final readonly class Profile {
	public function __construct(
		public int $userId,
		public string $displayName,
		public string $bio,
		public string $status,
		public int $revision,
		public int $pictureId = 0,
		public ?string $teamRole = null,
		public string $pictureStyle = 'circle',
		public string $cardColor = '',
	) {}

	public function edit(string $name, string $bio, int $revision): self {
		$this->checkRevision($revision);
		self::validateFields($name, $bio);
		return new self($this->userId, trim($name), trim($bio), 'pending', $this->revision + 1, $this->pictureId, $this->teamRole, $this->pictureStyle, $this->cardColor);
	}

	public function withPicture(int $pictureId, int $revision, ?string $pictureStyle = null, ?string $cardColor = null): self {
		$this->checkRevision($revision);
		$pictureStyle ??= $this->pictureStyle;
		$cardColor ??= $this->cardColor;
		self::validatePictureStyle($pictureStyle);
		self::validateCardColor($cardColor);
		return new self($this->userId, $this->displayName, $this->bio, 'pending', $this->revision + 1, $pictureId, $this->teamRole, $pictureStyle, $cardColor);
	}

	public static function validatePictureStyle(mixed $pictureStyle): void {
		if (!in_array($pictureStyle, ['circle', 'portrait'], true)) {
			throw new \InvalidArgumentException(__('pictureStyle must be circle or portrait.', 'js-tools'));
		}
	}

	public static function validateCardColor(mixed $cardColor): void {
		if (!is_string($cardColor) || ($cardColor !== '' && preg_match('/^[a-zA-Z0-9-]{1,64}$/D', $cardColor) !== 1)) {
			throw new \InvalidArgumentException(__('cardColor must be empty or a color slug of at most 64 letters, numbers or hyphens.', 'js-tools'));
		}
	}

	public static function validateFields(string $name, string $bio): void {
		foreach ([[$name, 100], [$bio, 500]] as [$value, $limit]) {
			$count = preg_match_all('/./us', trim($value));
			if ($count === false || $count > $limit) {
				throw new \InvalidArgumentException(__('Use valid Unicode text: display name allows at most 100 characters, and biography at most 500 characters.', 'js-tools'));
			}
		}
		if (preg_match('/[^\s\p{Z}]/u', $name) !== 1) {
			throw new \InvalidArgumentException(__('A display name is required.', 'js-tools'));
		}
	}

	public function approve(int $revision, bool $approved = true): self {
		$this->checkRevision($revision);
		if ($approved) {
			self::validateFields($this->displayName, $this->bio);
		}
		return new self($this->userId, $this->displayName, $this->bio, $approved ? 'approved' : 'pending', $this->revision + 1, $this->pictureId, $this->teamRole, $this->pictureStyle, $this->cardColor);
	}

	private function checkRevision(int $revision): void {
		if ($revision !== $this->revision) {
			throw new \DomainException(__('This profile changed. Reload the current profile before saving or approving it.', 'js-tools'));
		}
	}

	/** @return array{userId:int,displayName:string,bio:string,status:string,revision:int,pictureId:int,teamRole:?string,pictureStyle:string,cardColor:string} */
	public function toArray(): array {
		return get_object_vars($this);
	}

	/** @return array{displayName:string,bio:string,pictureStyle:string,cardColor:string}|null */
	public function publicProjection(bool $hasAccess): ?array {
		return $hasAccess && $this->status === 'approved'
			? ['displayName' => $this->displayName, 'bio' => $this->bio, 'pictureStyle' => $this->pictureStyle, 'cardColor' => $this->cardColor]
			: null;
	}
}
