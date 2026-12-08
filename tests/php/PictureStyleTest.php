<?php

declare(strict_types=1);

use JSTools\Assets;
use JSTools\RestApi;
use JSTools\Schema;
use JSTools\Team\Profile;
use JSTools\Team\Profiles;
use JSTools\Workspace;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Synthetic style/CAS tests; no WordPress runtime, media upload or database. */
final class PictureStyleTest extends TestCase {
	private wpdb $db;
	private Profiles $profiles;
	private RestApi $api;
	private WP_REST_Request $request;

	protected function setUp(): void {
		TestState::$options = ['js_tools_schema_version' => Schema::VERSION];
		TestState::$users = [12 => new WP_User(12, ['js_tools_hauptleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		TestState::$currentUser = 12;
		$this->db = new wpdb();
		$this->db->rows[13] = ['user_id' => 13, 'display_name' => 'Member', 'role_title' => '', 'bio' => '', 'status' => 'approved', 'revision' => 7, 'picture_id' => 82, 'team_role' => 'leiter', 'picture_style' => 'portrait', 'card_color' => 'accent'];
		TestState::$globalColors = ['defaultPalette' => true, 'palette' => ['default' => [['slug' => 'base', 'name' => 'Base', 'color' => '#ffffff']], 'theme' => [['slug' => 'accent', 'name' => 'Accent', 'color' => '#ff0000']]]];
		$this->profiles = new Profiles($this->db, new Schema($this->db));
		$this->api = new RestApi($this->profiles, new Workspace(new Assets()));
		$this->request = new WP_REST_Request();
		$this->request->method = 'PATCH';
		$this->request->params = ['userId' => 13];
		$this->request->body = ['revision' => 7, 'pictureStyle' => 'circle', 'cardColor' => 'base'];
	}

	protected function tearDown(): void {
		TestState::$users = [];
		TestState::$installationDb = null;
		TestState::$globalColors = [];
		TestState::$imageUrlSizes = [];
	}

	public function testDefaultAndPictureTextApprovalRetention(): void {
		self::assertSame('circle', (new Profile(13, 'Member', '', 'pending', 1))->toArray()['pictureStyle']);
		$profile = $this->profiles->get(13);
		self::assertSame('portrait', $profile->withPicture(0, 7)->pictureStyle);
		self::assertSame('accent', $profile->withPicture(0, 7)->cardColor);
		self::assertSame('', (new Profile(13, 'Member', '', 'pending', 1))->cardColor);
		self::assertSame('accent', $profile->edit('Member', '', 7)->approve(8)->cardColor);
		self::assertSame('portrait', $profile->edit('Member', '', 7)->approve(8)->pictureStyle);
		self::assertSame('circle', $profile->withPicture(82, 7, 'circle')->pictureStyle);
		$this->expectException(InvalidArgumentException::class);
		$profile->withPicture(82, 7, 'Portrait');
	}

	public function testPatchChangesOnlyStyleAndRequiresReviewAndFreshRevision(): void {
		$result = $this->api->picture($this->request);
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertSame('circle', $result->data['pictureStyle']);
		self::assertSame('base', $result->data['cardColor']);
		self::assertSame(82, $result->data['pictureId']);
		self::assertSame('pending', $result->data['status']);
		self::assertSame(8, $result->data['revision']);
		self::assertSame('circle', $this->db->rows[13]['picture_style']);
		self::assertSame(409, $this->api->picture($this->request)->data['status']);
		self::assertSame([], $this->profiles->publicMembers());
	}

	public function testPatchPermissionsAndAdministratorAccess(): void {
		TestState::$users[12]->roles = ['js_tools_gruppenleiter'];
		self::assertInstanceOf(WP_REST_Response::class, $this->api->picture($this->request));
		$this->request->body['revision'] = 8;
		foreach (['POST', 'DELETE'] as $method) {
			$this->request->method = $method;
			self::assertSame(403, $this->api->picture($this->request)->data['status']);
		}
		$this->request->method = 'PATCH';
		TestState::$users[12]->roles = ['js_tools_hauptleiter'];
		$this->request->params['userId'] = 12;
		self::assertSame(403, $this->api->picture($this->request)->data['status']);
		$this->request->params['userId'] = 13;
		TestState::$users[12]->roles = ['administrator'];
		self::assertInstanceOf(WP_REST_Response::class, $this->api->picture($this->request));
	}

	public function testInvalidStylesRejectBeforeFileProcessing(): void {
		foreach (['portrait ', 'square', '', null, false, 1, ['portrait']] as $style) {
			$this->request->body['pictureStyle'] = $style;
			self::assertSame(400, $this->api->picture($this->request)->data['status']);
			$this->request->method = 'POST';
			$this->request->params += ['revision' => '7'];
			$this->request->params['pictureStyle'] = $style;
			$result = $this->api->picture($this->request);
			self::assertSame(400, $result->data['status']);
			self::assertSame('pictureStyle must be circle or portrait.', $result->message);
			$this->request->method = 'PATCH';
		}
		unset($this->request->body['pictureStyle']);
		self::assertSame(400, $this->api->picture($this->request)->data['status']);
		self::assertSame(0, $this->db->writes);
	}

	public function testDeleteAndGroupLeaderTextEditCannotSetStyle(): void {
		$this->request->method = 'DELETE';
		$result = $this->api->picture($this->request);
		self::assertSame('portrait', $result->data['pictureStyle']);
		self::assertSame(0, $result->data['pictureId']);
		self::assertSame('accent', $result->data['cardColor']);
		TestState::$users[12]->roles = ['js_tools_gruppenleiter'];
		$this->request->method = 'PUT';
		$this->request->body = ['revision' => 8, 'displayName' => 'Edited', 'bio' => '', 'pictureStyle' => 'circle', 'cardColor' => 'base', 'pictureId' => 999, 'roleTitle' => 'Ignored legacy title'];
		$result = $this->api->edit($this->request);
		self::assertSame('portrait', $result->data['pictureStyle']);
		self::assertSame('accent', $result->data['cardColor']);
		self::assertSame(0, $result->data['pictureId']);
		self::assertArrayNotHasKey('roleTitle', $result->data);
	}

	public function testRoleChangesAndApprovalRetainStyleAndPublicUrlSize(): void {
		self::assertSame('portrait', $this->profiles->publicMembers()[0]['pictureStyle']);
		self::assertSame('accent', $this->profiles->publicMembers()[0]['cardColor']);
		self::assertSame('large', TestState::$imageUrlSizes[82]);
		TestState::$users[13]->roles = ['js_tools_minileiter'];
		$profile = $this->profiles->get(13);
		self::assertSame('portrait', $profile->pictureStyle);
		self::assertSame('pending', $profile->status);
		self::assertSame([], $this->profiles->publicMembers());
		$this->profiles->save($profile->approve(8), 8);
		self::assertSame('portrait', $this->profiles->publicMembers()[0]['pictureStyle']);
		self::assertSame('accent', $this->profiles->publicMembers()[0]['cardColor']);
		$this->profiles->privateData($profile->withPicture(82, 8, 'circle'));
		self::assertSame('medium', TestState::$imageUrlSizes[82]);
	}

	public function testConcurrentStyleSaveDoesNotOverwrite(): void {
		$this->db->race = true;
		self::assertSame(409, $this->api->picture($this->request)->data['status']);
		self::assertSame('portrait', $this->db->rows[13]['picture_style']);
	}

	public function testInvalidColorsAndMissingPatchColorRejectBeforeMedia(): void {
		foreach (['missing', 'bad slug', '#ff0000', str_repeat('a', 65), null, 12, false, ['base']] as $color) {
			$this->request->body['cardColor'] = $color;
			self::assertSame(400, $this->api->picture($this->request)->data['status']);
			$this->request->method = 'POST';
			$this->request->params = ['userId' => 13, 'revision' => '7', 'cardColor' => $color];
			$result = $this->api->picture($this->request);
			self::assertSame(400, $result->data['status']);
			self::assertStringContainsString(is_string($color) && $color === 'missing' ? 'current website palette' : 'cardColor', $result->message);
			$this->request->method = 'PATCH';
		}
		unset($this->request->body['cardColor']);
		self::assertSame(400, $this->api->picture($this->request)->data['status']);
		self::assertSame(0, $this->db->writes);
	}

	public function testEmptyColorAndStalePostWithoutPresentationFields(): void {
		$this->request->body['cardColor'] = '';
		$result = $this->api->picture($this->request);
		self::assertSame('', $result->data['cardColor']);
		self::assertSame(82, $result->data['pictureId']);
		$this->request->method = 'POST';
		$this->request->params = ['userId' => 13, 'revision' => '7'];
		self::assertSame(409, $this->api->picture($this->request)->data['status']);
	}

	public function testSessionExposesCurrentPaletteAndMissingColumnsFailClosed(): void {
		self::assertSame(['base', 'accent'], array_column($this->api->session()->data['site']['colors'], 'slug'));
		$this->db->cardColorColumn = false;
		self::assertFalse((new Schema($this->db))->ensure());
		$this->db->cardColorColumn = true;
		$this->db->pictureStyleColumn = false;
		self::assertFalse((new Schema($this->db))->ensure());
	}

	public function testV3MigrationAddsCircleWithoutRevisingExistingData(): void {
		TestState::$options['js_tools_schema_version'] = 3;
		TestState::$installationDb = $this->db;
		$this->db->pictureStyleColumn = false;
		$this->db->cardColorColumn = false;
		unset($this->db->rows[13]['picture_style'], $this->db->rows[13]['card_color']);
		$before = $this->db->rows[13];
		self::assertTrue((new Schema($this->db))->ensure());
		self::assertSame(4, TestState::$options['js_tools_schema_version']);
		self::assertSame($before + ['picture_style' => 'circle', 'card_color' => ''], $this->db->rows[13]);
	}
}
