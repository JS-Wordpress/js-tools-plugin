<?php

declare(strict_types=1);

use JSTools\Gallery\Access;
use JSTools\Gallery\Api;
use JSTools\Gallery\Galleries;
use JSTools\Gallery\GalleryDatabase;
use JSTools\Gallery\Images;
use JSTools\Gallery\Schema;
use JSTools\Gallery\Storage;
use JSTools\RestApi;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** REST boundary with the real Galleries service over synthetic SQL/collaborator doubles. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GalleryApiTest extends TestCase {
	private const ITEM = 'js-tools/v1/galleries/(?P<id>[1-9][0-9]*)';
	private GalleryDatabase $db;
	private Storage $storage;
	private Access $access;
	private array $routes;

	protected function setUp(): void {
		require_once __DIR__ . '/GalleryServiceFakes.php';
		require_once __DIR__ . '/ContactTestSupport.php';
		require_once __DIR__ . '/GalleryTestSupport.php';
		TestState::$options = [];
		TestState::$restRoutes = [];
		TestState::$users = [12 => new WP_User(12, ['js_tools_gruppenleiter'])];
		$this->db = new GalleryDatabase();
		$this->storage = new Storage();
		$this->access = new Access();
		$galleries = new Galleries($this->db, new Schema($this->db), $this->storage, new Images(), $this->access);
		$base = new wpdb();
		$rest = new RestApi(new JSTools\Team\Profiles($base, new JSTools\Schema($base)), new JSTools\Workspace(new JSTools\Assets()));
		(new Api($galleries, $rest))->register();
		$this->routes = TestState::$restRoutes;
	}

	private function request(array $body = [], array $url = [], array $query = [], array $files = [], ?string $raw = null): WP_REST_Request {
		$request = new class extends WP_REST_Request {
			public ?string $raw = null;
			public array $query = [];
			public array $files = [];
			public function get_body(): string { return $this->raw ?? json_encode($this->body, JSON_THROW_ON_ERROR); }
			public function get_query_params(): array { return $this->query; }
			public function get_file_params(): array { return $this->files; }
			public function get_body_params(): array { return $this->body; }
		};
		$request->body = $body;
		$request->urlParams = $url;
		$request->params = $query + $body;
		$request->query = $query;
		$request->files = $files;
		$request->raw = $raw;
		return $request;
	}

	private function call(string $path, string $method, WP_REST_Request $request): WP_REST_Response|WP_Error {
		foreach ($this->routes[$path] as $endpoint) {
			if ($endpoint['methods'] === $method) { return $endpoint['callback']($request); }
		}
		self::fail("No {$method} {$path}");
	}

	private function httpStatus(WP_REST_Response|WP_Error $result): int {
		return $result instanceof WP_Error ? $result->data['status'] : $result->status;
	}

	private function create(): array {
		return $this->call('js-tools/v1/galleries', 'POST', $this->request(['title' => 'Camp', 'date' => '2026-07-14', 'status' => 'draft']))->data;
	}

	public function testRegistersExactManagerRoutesBehindCookieNonceAndGalleryCapability(): void {
		$expected = [
			'js-tools/v1/galleries' => ['GET', 'POST'], 'js-tools/v1/galleries/storage' => ['GET'], self::ITEM => ['GET', 'PUT', 'DELETE'],
			self::ITEM . '/password' => ['PUT'], self::ITEM . '/cover' => ['PUT'], self::ITEM . '/photos' => ['GET', 'POST'], self::ITEM . '/photos/delete' => ['POST'],
		];
		self::assertSame($expected, array_map(static fn(array $endpoints): array => array_column($endpoints, 'methods'), $this->routes));
		$cookie = $_COOKIE;
		try {
			$_COOKIE[LOGGED_IN_COOKIE] = 'test-only-cookie';
			TestState::$cookieUser = 12;
			foreach ($this->routes as $path => $endpoints) {
				foreach ($endpoints as $endpoint) {
					$request = $this->request();
					$request->headers['X-WP-Nonce'] = 'test-only-nonce';
					TestState::$users[12] = new WP_User(12, ['js_tools_hauptleiter']);
					self::assertTrue($endpoint['permission_callback']($request), $path);
					TestState::$users[12] = new WP_User(12, ['js_tools_leiter']);
					self::assertSame(403, $endpoint['permission_callback']($request)->data['status'], $path);
					TestState::$users[12] = new WP_User(12, ['administrator']);
					$request->headers = [];
					self::assertSame(401, $endpoint['permission_callback']($request)->data['status'], $path);
				}
			}
		} finally { $_COOKIE = $cookie; }
	}

	public function testCrudUsesRouteIdentityStrictJsonAndNoStore(): void {
		$created = $this->call('js-tools/v1/galleries', 'POST', $this->request(['title' => 'Camp', 'date' => '2026-07-14', 'status' => 'draft']));
		self::assertInstanceOf(WP_REST_Response::class, $created);
		self::assertSame('no-store', $created->headers['Cache-Control']);
		$this->create();
		$list = $this->call('js-tools/v1/galleries', 'GET', $this->request());
		self::assertSame([2, 1], array_column($list->data, 'id'), 'Same date: newest id first.');
		$update = $this->call(self::ITEM, 'PUT', $this->request(['title' => 'Renamed', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 1], ['id' => '1'], ['id' => '2']));
		self::assertSame([1, 'Renamed'], [$update->data['id'], $update->data['title']]);
		self::assertSame('Camp', $this->db->data['galleries'][2]['title']);
		self::assertSame('Renamed', $this->call(self::ITEM, 'GET', $this->request([], ['id' => '1'], ['id' => '2']))->data['title']);
		self::assertSame(400, $this->httpStatus($this->call(self::ITEM, 'PUT', $this->request(['id' => 2, 'title' => 'X', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 2], ['id' => '1']))));
		self::assertSame(409, $this->httpStatus($this->call(self::ITEM, 'PUT', $this->request(['title' => 'X', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 1], ['id' => '1']))));
		self::assertSame(404, $this->httpStatus($this->call(self::ITEM, 'GET', $this->request([], ['id' => '99']))));
		self::assertSame(400, $this->httpStatus($this->call(self::ITEM, 'GET', $this->request([], ['id' => '9007199254740992']))));
		self::assertSame(400, $this->httpStatus($this->call('js-tools/v1/galleries', 'POST', $this->request(raw: '[]'))));
		self::assertSame(413, $this->httpStatus($this->call('js-tools/v1/galleries', 'POST', $this->request(['title' => str_repeat('x', 32769), 'date' => '2026-07-14', 'status' => 'draft']))));
		$password = $this->call(self::ITEM . '/password', 'PUT', $this->request(['password' => 'synthetic secret', 'revision' => 2], ['id' => '1']));
		self::assertSame([true, 3], [$password->data['hasPassword'], $password->data['revision']]);
		self::assertArrayNotHasKey('password_hash', $password->data);
		self::assertSame(404, $this->httpStatus($this->call(self::ITEM . '/cover', 'PUT', $this->request(['photoId' => 5, 'revision' => 3], ['id' => '1']))));
		$cover = $this->call(self::ITEM . '/cover', 'PUT', $this->request(['photoId' => null, 'revision' => 3], ['id' => '1']));
		self::assertSame([null, null, 4], [$cover->data['coverPhotoId'], $cover->data['coverUrl'], $cover->data['revision']]);
	}

	public function testDeleteReadsRevisionFromQueryOnly(): void {
		$this->create();
		foreach ([[], ['revision' => '01'], ['revision' => 'one'], ['revision' => '0']] as $query) {
			self::assertSame(400, $this->httpStatus($this->call(self::ITEM, 'DELETE', $this->request(['revision' => 1], ['id' => '1'], $query))));
		}
		self::assertSame(409, $this->httpStatus($this->call(self::ITEM, 'DELETE', $this->request([], ['id' => '1'], ['revision' => '2']))));
		self::assertSame(['deleted' => true], $this->call(self::ITEM, 'DELETE', $this->request([], ['id' => '1'], ['revision' => '1']))->data);
		self::assertSame([1], $this->storage->deletedGalleries);
	}

	public function testMultipartUploadPagingDeletionAndStorageRefresh(): void {
		$this->create();
		$path = (string) tempnam(sys_get_temp_dir(), 'gallery-api');
		file_put_contents($path, 'api upload');
		GalleryServiceState::$uploaded[] = $path;
		$file = ['name' => 'a.jpg', 'type' => 'image/jpeg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 10];
		$upload = $this->call(self::ITEM . '/photos', 'POST', $this->request([], ['id' => '1'], ['id' => '2'], ['file' => $file]));
		self::assertSame([false, 1], [$upload->data['duplicate'], $upload->data['photo']['id']]);
		self::assertTrue($this->call(self::ITEM . '/photos', 'POST', $this->request([], ['id' => '1'], [], ['file' => $file]))->data['duplicate']);
		$original = hash('sha256', 'camera original');
		$resized = $this->call(self::ITEM . '/photos', 'POST', $this->request(['sourceHash' => $original, 'takenAt' => '2024-01-02T03:04:05'], ['id' => '1'], [], ['file' => $file]));
		self::assertSame([false, $original], [$resized->data['duplicate'], $resized->data['photo']['sourceHash']], 'Multipart fields carry the original hash.');
		foreach ([['sourceHash' => ['x']], ['takenAt' => 'yesterday'], ['sourceHash' => 'ABC']] as $fields) {
			self::assertSame(400, $this->httpStatus($this->call(self::ITEM . '/photos', 'POST', $this->request($fields, ['id' => '1'], [], ['file' => $file]))));
		}
		self::assertSame(400, $this->httpStatus($this->call(self::ITEM . '/photos', 'POST', $this->request([], ['id' => '1'], [], ['files' => $file]))));
		self::assertSame(404, $this->httpStatus($this->call(self::ITEM . '/photos', 'POST', $this->request([], ['id' => '7'], [], ['file' => $file]))));
		$this->storage->accepts = false;
		self::assertSame(503, $this->httpStatus($this->call(self::ITEM . '/photos', 'POST', $this->request([], ['id' => '1'], [], ['file' => $file]))));
		$page = $this->call(self::ITEM . '/photos', 'GET', $this->request([], ['id' => '1'], ['page' => '1', 'perPage' => '200']));
		self::assertSame([2, 1, 200], [$page->data['total'], $page->data['page'], $page->data['perPage']]);
		self::assertSame(100, $this->call(self::ITEM . '/photos', 'GET', $this->request([], ['id' => '1']))->data['perPage']);
		foreach ([['perPage' => '201'], ['page' => '0'], ['page' => 'x']] as $query) {
			self::assertSame(400, $this->httpStatus($this->call(self::ITEM . '/photos', 'GET', $this->request([], ['id' => '1'], $query))));
		}
		self::assertSame(400, $this->httpStatus($this->call(self::ITEM . '/photos/delete', 'POST', $this->request(['ids' => []], ['id' => '1']))));
		self::assertSame(['deleted' => 1], $this->call(self::ITEM . '/photos/delete', 'POST', $this->request(['ids' => [1]], ['id' => '1']))->data);
		$storage = $this->call('js-tools/v1/galleries/storage', 'GET', $this->request([], [], ['refresh' => '1']));
		self::assertSame(['status' => 'private', 'location' => 'outside', 'maxUploadBytes' => 26214400], $storage->data);
		$this->call('js-tools/v1/galleries/storage', 'GET', $this->request());
		self::assertSame(400, $this->httpStatus($this->call('js-tools/v1/galleries/storage', 'GET', $this->request([], [], ['refresh' => 'true']))));
		self::assertSame([true, false], $this->storage->statusCalls);
	}

	public function testServiceAuthorityFailureMapsToForbiddenError(): void {
		$this->access->manager = false;
		$result = $this->call('js-tools/v1/galleries', 'GET', $this->request());
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(['js_tools_gallery_403', 403], [$result->code, $result->data['status']]);
	}
}
