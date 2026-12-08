<?php

declare(strict_types=1);

use JSTools\Assets;
use JSTools\RestApi;
use JSTools\Schema;
use JSTools\Team\Profiles;
use JSTools\Workspace;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Capability/cookie policy tests only; synthetic auth functions do not verify WordPress authentication. */
final class RestPermissionTest extends TestCase {
	public function testPictureWritesRejectGroupLeadersAndSelfEditsBeforeProcessingFiles(): void {
		TestState::$users = [12 => new WP_User(12, ['js_tools_gruppenleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		$this->request->params['userId'] = 13;
		self::assertSame(403, $this->api->picture($this->request)->data['status']);
		TestState::$users[12]->roles = ['js_tools_hauptleiter'];
		$this->request->params['userId'] = 12;
		self::assertSame(403, $this->api->picture($this->request)->data['status']);
	}

	private RestApi $api;
	private WP_REST_Request $request;

	protected function setUp(): void {
		TestState::$currentUser = 12;
		TestState::$users = [];
		TestState::$access = [12 => true, 13 => false];
		TestState::$cookieUser = 12;
		TestState::$capabilities = ['js_tools_access_workspace' => true];
		$_COOKIE[LOGGED_IN_COOKIE] = 'test-only-cookie';
		$db = new wpdb();
		$this->api = new RestApi(new Profiles($db, new Schema($db)), new Workspace(new Assets()));
		$this->request = new WP_REST_Request();
		$this->request->headers['X-WP-Nonce'] = 'test-only-nonce';
	}

	protected function tearDown(): void {
		unset($_COOKIE[LOGGED_IN_COOKIE]);
		TestState::$users = [];
	}

	public function testPictureRouteUsesSeparateAuthenticatedPresentationAndUploadPermissions(): void {
		TestState::$users = [12 => new WP_User(12, ['js_tools_gruppenleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		TestState::$restRoutes = [];
		$this->api->register();
		$route = TestState::$restRoutes[RestApi::NAMESPACE . '/team/(?P<userId>[1-9][0-9]*)/picture'];
		self::assertSame('PATCH', $route[0]['methods']);
		self::assertSame('POST,DELETE', $route[1]['methods']);
		self::assertTrue($route[0]['permission_callback']($this->request));
		self::assertSame(403, $route[1]['permission_callback']($this->request)->data['status']);
		foreach (['js_tools_hauptleiter', 'administrator'] as $role) {
			TestState::$users[12]->roles = [$role];
			self::assertTrue($route[0]['permission_callback']($this->request));
			self::assertTrue($route[1]['permission_callback']($this->request));
		}
		$this->request->headers = [];
		self::assertSame(401, $route[0]['permission_callback']($this->request)->data['status']);
		TestState::$restRoutes = [];
	}

	public function testOtherMemberEditingAndApprovalFollowCanonicalRoles(): void {
		TestState::$users = [12 => new WP_User(12, ['js_tools_gruppenleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		$this->request->params['userId'] = 13;
		$this->request->body = ['displayName' => 'Other Member', 'bio' => '', 'revision' => 1];
		$result = $this->api->edit($this->request);
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertSame('pending', $result->data['status']);
		self::assertSame(2, $result->data['revision']);
		self::assertSame('leiter', $result->data['teamRole']);
		$this->request->body = ['revision' => 2];
		$this->request->method = 'POST';
		self::assertSame(403, $this->api->approval($this->request)->data['status']);
		TestState::$users[12]->roles = ['js_tools_hauptleiter'];
		$result = $this->api->approval($this->request);
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertSame('approved', $result->data['status']);
		self::assertSame(3, $result->data['revision']);
		TestState::$users[12]->roles = ['js_tools_leiter'];
		self::assertSame(403, $this->api->edit($this->request)->data['status']);
	}

	public function testAdministratorIsNotATeamMemberButCanMaintainOtherMembers(): void {
		TestState::$users = [12 => new WP_User(12, ['administrator', 'js_tools_hauptleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		self::assertSame(404, $this->api->me()->data['status']);
		$this->request->params['userId'] = 13;
		$this->request->body = ['displayName' => 'Maintained Member', 'bio' => '', 'revision' => 1];
		self::assertInstanceOf(WP_REST_Response::class, $this->api->edit($this->request));
		$session = $this->api->session()->data;
		self::assertFalse($session['user']['teamMember']);
		self::assertNull($session['user']['teamRole']);
		self::assertTrue($session['capabilities']['manageUsers']);
		self::assertTrue($session['capabilities']['approveTeam']);
		self::assertCount(5, $session['roles']);
	}

	public function testSelfProfileWritesAndSelfApprovalAreForbiddenEvenForHeadLeader(): void {
		TestState::$users = [12 => new WP_User(12, ['js_tools_hauptleiter'])];
		try {
			$this->request->params['userId'] = 12;
			$this->request->method = 'PUT';
			self::assertSame(403, $this->api->edit($this->request)->data['status']);
			self::assertSame(403, $this->api->approval($this->request)->data['status']);
		} finally {
			TestState::$users = [];
		}
	}

	public function testInvalidUtf8IsRejectedBeforeSanitizationCanEraseIt(): void {
		TestState::$users = [12 => new WP_User(12, ['js_tools_gruppenleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		$this->request->params['userId'] = 13;
		$this->request->body = ['displayName' => 'Member', 'bio' => "\xFF", 'revision' => 1];
		$result = $this->api->edit($this->request);
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(400, $result->data['status']);
	}

	public function testWorkspaceMemberCanUseSelfServiceButCannotApprove(): void {
		self::assertTrue($this->api->permission($this->request, 'js_tools_access_workspace'));
		$result = $this->api->permission($this->request, 'js_tools_manage_team');
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(403, $result->data['status']);
	}

	public function testTeamAuthorityDoesNotBypassRevokedWorkspaceAccess(): void {
		TestState::$capabilities = ['js_tools_manage_team' => true];
		TestState::$access[12] = false;
		$result = $this->api->permission($this->request, 'js_tools_manage_team');
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(403, $result->data['status']);
	}

	public function testNonceWithoutValidatedMatchingCookieIsRejected(): void {
		TestState::$cookieUser = 13;
		$result = $this->api->permission($this->request, 'js_tools_access_workspace');
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(401, $result->data['status']);
	}

	public function testCookieWithoutRestNonceIsRejected(): void {
		$this->request->headers = [];
		$result = $this->api->permission($this->request, 'js_tools_access_workspace');
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(401, $result->data['status']);
	}
}
