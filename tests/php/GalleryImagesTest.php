<?php

declare(strict_types=1);

use JSTools\Gallery\Images;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/GalleryInfraTestSupport.php';

/**
 * Real generated image bytes through a GD-backed editor double. Proves the pipeline (limits, EXIF date,
 * rotation, sizes, re-encoding, cleanup); it does not exercise WordPress's own editors or the Imagick strip.
 */
#[RequiresPhpExtension('gd')]
final class GalleryImagesTest extends TestCase {
	private const COMMENT = 'SENTINEL-JPEG-COMMENT';
	private const DESCRIPTION = 'SENTINEL-EXIF-DESCRIPTION';
	private string $temp;
	private string $fixtures;

	protected function setUp(): void {
		GalleryInfraState::reset();
		$this->temp = GalleryInfraState::scratch('images-temp');
		$this->fixtures = GalleryInfraState::scratch('images-fixtures');
		GalleryInfraState::$tempDir = $this->temp;
	}

	protected function tearDown(): void {
		GalleryInfraState::remove($this->temp);
		GalleryInfraState::remove($this->fixtures);
	}

	/** JPEG with a COM comment and an EXIF APP1 (ImageDescription, Orientation, DateTimeOriginal). */
	private function jpeg(int $width, int $height, int $orientation = 1, string $taken = '2024:05:06 07:08:09'): string {
		$image = imagecreatetruecolor($width, $height);
		imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, imagecolorallocate($image, 200, 40, 40));
		ob_start();
		imagejpeg($image, null, 90);
		$jpeg = (string) ob_get_clean();
		$entry = static fn(int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
		$description = self::DESCRIPTION . "\0";
		$descriptionOffset = 8 + 2 + 3 * 12 + 4;
		$exifOffset = $descriptionOffset + strlen($description);
		$dateOffset = $exifOffset + 2 + 12 + 4;
		$tiff = "II" . pack('vV', 42, 8)
			. pack('v', 3)
			. $entry(0x010E, 2, strlen($description), pack('V', $descriptionOffset))
			. $entry(0x0112, 3, 1, pack('v', $orientation))
			. $entry(0x8769, 4, 1, pack('V', $exifOffset))
			. pack('V', 0)
			. $description
			. pack('v', 1) . $entry(0x9003, 2, 20, pack('V', $dateOffset)) . pack('V', 0)
			. $taken . "\0";
		$app1 = "Exif\0\0" . $tiff;
		$segments = "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . "\xFF\xFE" . pack('n', strlen(self::COMMENT) + 2) . self::COMMENT;
		$path = $this->fixtures . '/upload-' . bin2hex(random_bytes(4));
		file_put_contents($path, substr($jpeg, 0, 2) . $segments . substr($jpeg, 2));
		return $path;
	}

	private function png(int $width, int $height): string {
		$path = $this->fixtures . '/upload-' . bin2hex(random_bytes(4));
		imagepng(imagecreatetruecolor($width, $height), $path);
		return $path;
	}

	private function cleanUp(array $result): void {
		foreach ([$result['web'], $result['thumb']] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}

	/** @return list<string> */
	private function tempFiles(): array {
		return array_values(array_diff(scandir($this->temp), ['.', '..']));
	}

	#[RequiresPhpExtension('exif')]
	public function testLargeJpegIsReencodedWithoutMetadataAndKeepsOnlyTheCaptureDate(): void {
		$source = $this->jpeg(2560, 1280);
		$input = (string) file_get_contents($source);
		$this->assertStringContainsString(self::COMMENT, $input, 'Fixture sanity.');
		$this->assertSame('2024:05:06 07:08:09', exif_read_data($source)['DateTimeOriginal'] ?? null, 'Fixture sanity.');
		$result = (new Images())->process($source);
		$this->assertSame(['web', 'thumb', 'width', 'height', 'thumbWidth', 'thumbHeight', 'bytes', 'takenAt'], array_keys($result));
		$this->assertSame([2048, 1024, 480, 240], [$result['width'], $result['height'], $result['thumbWidth'], $result['thumbHeight']]);
		$this->assertSame('2024-05-06 07:08:09', $result['takenAt']);
		$this->assertSame(filesize($result['web']), $result['bytes']);
		foreach (['web' => [2048, 1024], 'thumb' => [480, 240]] as $key => [$width, $height]) {
			$details = getimagesize($result[$key]);
			$this->assertSame([$width, $height, 'image/jpeg'], [$details[0], $details[1], $details['mime']]);
			$bytes = (string) file_get_contents($result[$key]);
			$this->assertStringNotContainsString(self::COMMENT, $bytes);
			$this->assertStringNotContainsString(self::DESCRIPTION, $bytes);
			$this->assertStringNotContainsString("Exif\0\0", $bytes);
			$this->assertStringStartsWith($this->temp . '/', $result[$key]);
		}
		$this->assertFileExists($source, 'The caller owns the upload.');
		$this->assertEqualsCanonicalizing([basename($result['web']), basename($result['thumb'])], $this->tempFiles(), 'Only the two returned files remain.');
		$this->cleanUp($result);
	}

	#[RequiresPhpExtension('exif')]
	public function testExifOrientationIsAppliedBeforeResizing(): void {
		$result = (new Images())->process($this->jpeg(2560, 1280, 6));
		$this->assertSame([1024, 2048, 240, 480], [$result['width'], $result['height'], $result['thumbWidth'], $result['thumbHeight']]);
		$this->cleanUp($result);
	}

	public function testSmallPngIsNeverUpscaledAndFallsBackToUploadTime(): void {
		GalleryInfraState::$now = '2026-12-10 12:34:56';
		$result = (new Images())->process($this->png(300, 200));
		$this->assertSame([300, 200, 300, 200], [$result['width'], $result['height'], $result['thumbWidth'], $result['thumbHeight']]);
		$this->assertNull($result['takenAt'], 'No EXIF date: the service decides the fallback.');
		$this->assertSame('image/jpeg', getimagesize($result['web'])['mime']);
		$this->cleanUp($result);
	}

	#[RequiresPhpExtension('exif')]
	public function testInvalidCaptureDateFallsBackToUploadTime(): void {
		GalleryInfraState::$now = '2026-12-10 12:34:56';
		$result = (new Images())->process($this->jpeg(64, 64, 1, '0000:00:00 00:00:00'));
		$this->assertNull($result['takenAt'], 'No EXIF date: the service decides the fallback.');
		$this->cleanUp($result);
	}

	public function testWebpIsAccepted(): void {
		if (!function_exists('imagewebp')) {
			$this->markTestSkipped('GD without WebP support.');
		}
		$path = $this->fixtures . '/upload.webp';
		imagewebp(imagecreatetruecolor(800, 600), $path);
		$result = (new Images())->process($path);
		$this->assertSame([800, 600, 480, 360], [$result['width'], $result['height'], $result['thumbWidth'], $result['thumbHeight']]);
		$this->cleanUp($result);
	}

	public function testRejectsNonImagesOversizedFilesAndTooManyPixelsBeforeDecoding(): void {
		$text = $this->fixtures . '/upload.jpg';
		file_put_contents($text, 'not an image');
		$gif = $this->fixtures . '/upload.gif';
		imagegif(imagecreatetruecolor(10, 10), $gif);
		$ihdr = 'IHDR' . pack('NNCCCCC', 8000, 6000, 8, 2, 0, 0, 0);
		$huge = $this->fixtures . '/huge.png';
		file_put_contents($huge, "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)));
		$cases = ['text' => $text, 'gif' => $gif, '48 megapixels' => $huge, 'missing' => $this->fixtures . '/missing.jpg'];
		foreach ($cases as $name => $path) {
			try {
				(new Images())->process($path);
				$this->fail($name . ' must be rejected.');
			} catch (InvalidArgumentException) {
				$this->assertSame([], $this->tempFiles(), $name);
			}
		}
		GalleryInfraState::$maxUpload = 100;
		$this->expectException(InvalidArgumentException::class);
		(new Images())->process($this->png(300, 200));
	}

	public function testUploadLimitIsCappedAt25MiB(): void {
		GalleryInfraState::$maxUpload = 512 * 1024 * 1024;
		$path = $this->png(10, 10);
		$handle = fopen($path, 'ab');
		ftruncate($handle, 25 * 1024 * 1024 + 1);
		fclose($handle);
		$this->expectException(InvalidArgumentException::class);
		(new Images())->process($path);
	}

	public function testFailureAfterTheWebImageRemovesEveryTemporaryFile(): void {
		GalleryInfraState::$failSaveFor = '480';
		try {
			(new Images())->process($this->png(1200, 800));
			$this->fail('A failed thumbnail save must fail processing.');
		} catch (RuntimeException $error) {
			$this->assertNotInstanceOf(InvalidArgumentException::class, $error);
		}
		$this->assertSame([], $this->tempFiles());
	}
}
