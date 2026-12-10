<?php

declare(strict_types=1);

namespace JSTools;

use JSTools\Team\CardColors;
use JSTools\Team\Profile;
use JSTools\Team\Profiles;
use JSTools\Team\ProfilePictures;
use JSTools\Team\RolePolicy;

final class RestApi {
	public const NAMESPACE = 'js-tools/v1';

	public function __construct(private readonly Profiles $profiles, private readonly Workspace $workspace) {}

	public function register(): void {
		$access = fn(\WP_REST_Request $request): bool|\WP_Error => $this->permission($request, 'js_tools_access_workspace');
		$manage = fn(\WP_REST_Request $request): bool|\WP_Error => $this->permission($request, 'js_tools_approve_team');
		$edit = fn(\WP_REST_Request $request): bool|\WP_Error => $this->permission($request, 'js_tools_edit_team');
		register_rest_route(self::NAMESPACE, '/session', ['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'session']]);
		register_rest_route(self::NAMESPACE, '/me/profile', [
			['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'me']],
			['methods' => 'PUT', 'permission_callback' => $access, 'callback' => [$this, 'edit']],
		]);
		register_rest_route(self::NAMESPACE, '/team', ['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'team']]);
		register_rest_route(self::NAMESPACE, '/team/(?P<userId>[1-9][0-9]*)/profile', [
			['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'member']],
			['methods' => 'PUT', 'permission_callback' => $edit, 'callback' => [$this, 'edit']],
		]);
		register_rest_route(self::NAMESPACE, '/team/(?P<userId>[1-9][0-9]*)/approval', [
			'methods' => 'POST,DELETE', 'permission_callback' => $manage, 'callback' => [$this, 'approval'],
		]);
		register_rest_route(self::NAMESPACE, '/public/team', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => [$this, 'publicTeam']]);
		register_rest_route(self::NAMESPACE, '/team/(?P<userId>[1-9][0-9]*)/picture', [
			['methods' => 'PATCH', 'permission_callback' => $edit, 'callback' => [$this, 'picture']],
			[
				'methods' => 'POST,DELETE',
				'permission_callback' => fn(\WP_REST_Request $request): bool|\WP_Error => $this->permission($request, 'js_tools_upload_team_pictures'),
				'callback' => [$this, 'picture'],
			],
		]);
		add_filter('rest_post_dispatch', [$this, 'noStore'], 10, 3);
	}

	public function permission(\WP_REST_Request $request, string $capability): bool|\WP_Error {
		$nonce = $request->get_header('X-WP-Nonce');
		if (!is_user_logged_in() || !isset($_COOKIE[LOGGED_IN_COOKIE]) || wp_validate_auth_cookie(wp_unslash($_COOKIE[LOGGED_IN_COOKIE]), 'logged_in') !== get_current_user_id() || !$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
			return new \WP_Error('js_tools_authentication', __('Sign in again to use JS Tools.', 'js-tools'), ['status' => 401]);
		}
		$user = get_userdata(get_current_user_id());
		if (!$user instanceof \WP_User || !RolePolicy::allows($user, 'js_tools_access_workspace') || !RolePolicy::allows($user, $capability)) {
			return new \WP_Error('js_tools_forbidden', __('You do not have permission to access this resource.', 'js-tools'), ['status' => 403]);
		}
		return true;
	}

	public function noStore(\WP_HTTP_Response $response, \WP_REST_Server $server, \WP_REST_Request $request): \WP_HTTP_Response {
		if (str_starts_with($request->get_route(), '/' . self::NAMESPACE . '/')) {
			// Public projections also must not survive an approval/access revocation in caches.
			$response->header('Cache-Control', 'private, no-store, max-age=0');
			$response->header('Vary', 'Cookie');
		}
		return $response;
	}

	public function session(): \WP_REST_Response {
		$user = wp_get_current_user();
		$role = RolePolicy::teamRoleKey($user);
		$approve = RolePolicy::allows($user, 'js_tools_approve_team');
		$roles = [];
		foreach (RolePolicy::labels() as $key => $label) {
			$roles[] = ['key' => substr($key, strlen('js_tools_')), 'label' => $label];
		}
		return new \WP_REST_Response([
			'user' => ['id' => $user->ID, 'displayName' => $user->display_name, 'teamMember' => $role !== null, 'teamRole' => $role],
			'capabilities' => [
				'editTeam' => RolePolicy::allows($user, 'js_tools_edit_team'), 'approveTeam' => $approve,
				'manageWorkspace' => RolePolicy::allows($user, 'js_tools_manage_workspace'),
				'uploadPictures' => RolePolicy::allows($user, 'js_tools_upload_team_pictures'),
				'manageUsers' => RolePolicy::isAdministrator($user) && user_can($user, 'create_users'),
				'manageTeam' => $approve, 'manageSettings' => RolePolicy::isAdministrator($user),
				'managePlanning' => RolePolicy::allows($user, 'js_tools_manage_planning'),
				'manageGalleries' => RolePolicy::allows($user, 'js_tools_manage_galleries'),
			],
			'roles' => $roles,
			'site' => ['name' => get_bloginfo('name'), 'homeUrl' => home_url('/'), 'adminUrl' => admin_url(), 'colors' => CardColors::choices()],
			'workspace' => ['url' => $this->workspace->url()],
			'logoutUrl' => wp_logout_url($this->workspace->url()),
		]);
	}

	public function me(): \WP_REST_Response|\WP_Error {
		return $this->readMember(get_current_user_id());
	}

	public function member(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->readMember((int) $request->get_param('userId'));
	}

	private function readMember(int $userId): \WP_REST_Response|\WP_Error {
		if (!Profiles::hasAccess($userId)) {
			return new \WP_Error('js_tools_profile_not_found', __('No profile exists for this team member.', 'js-tools'), ['status' => 404]);
		}
		return $this->run(function () use ($userId): array {
			$profile = $this->profiles->get($userId, true);
			if ($profile === null) {
				throw new \InvalidArgumentException(__('This account is no longer a team member.', 'js-tools'));
			}
			return $this->profiles->privateData($profile);
		});
	}

	private function mutationPermission(\WP_REST_Request $request, string $capability): true|\WP_Error {
		$target = (int) $request->get_param('userId');
		$actor = get_userdata(get_current_user_id());
		if ($target < 1 || $target === get_current_user_id() || !$actor instanceof \WP_User || !RolePolicy::allows($actor, $capability)) {
			return new \WP_Error('js_tools_forbidden', __('You may only change other team members with the required team permission.', 'js-tools'), ['status' => 403]);
		}
		if (!Profiles::hasAccess($target)) {
			return new \WP_Error('js_tools_profile_not_found', __('No profile exists for this team member.', 'js-tools'), ['status' => 404]);
		}
		return true;
	}

	public function edit(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		$permission = $this->mutationPermission($request, 'js_tools_edit_team');
		if ($permission instanceof \WP_Error) {
			return $permission;
		}
		return $this->run(function () use ($request): array {
			$body = $this->body($request);
			foreach (['displayName', 'bio'] as $key) {
				if (!isset($body[$key]) || !is_string($body[$key])) {
					throw new \InvalidArgumentException(__('displayName and bio must be strings.', 'js-tools'));
				}
			}
			Profile::validateFields($body['displayName'], $body['bio']);
			$revision = $this->revision($body);
			$profile = $this->profiles->get((int) $request->get_param('userId'), true);
			if ($profile === null) {
				throw new \InvalidArgumentException(__('This account is no longer a team member.', 'js-tools'));
			}
			$changed = $profile->edit(sanitize_text_field($body['displayName']), sanitize_textarea_field($body['bio']), $revision);
			return $this->profiles->privateData($this->profiles->save($changed, $revision));
		});
	}

	public function picture(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		$permission = $this->mutationPermission($request, $request->get_method() === 'PATCH' ? 'js_tools_edit_team' : 'js_tools_upload_team_pictures');
		if ($permission instanceof \WP_Error) {
			return $permission;
		}
		return $this->run(function () use ($request): array {
			$method = $request->get_method();
			$body = $method === 'POST' ? null : $this->body($request);
			$pictureStyle = $method === 'POST' ? $request->get_param('pictureStyle') : ($body['pictureStyle'] ?? null);
			if ($method === 'PATCH' || ($method === 'POST' && $request->has_param('pictureStyle'))) {
				Profile::validatePictureStyle($pictureStyle);
			}
			$cardColor = $method === 'POST' ? $request->get_param('cardColor') : ($body['cardColor'] ?? null);
			if ($method === 'PATCH' || ($method === 'POST' && $request->has_param('cardColor'))) {
				CardColors::validate($cardColor);
			}
			$revision = $body !== null
				? $this->revision($body)
				: filter_var($request->get_param('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($revision === false) {
				throw new \InvalidArgumentException(__('A positive integer revision is required.', 'js-tools'));
			}
			$profile = $this->profiles->get((int) $request->get_param('userId'), true);
			if ($profile === null) {
				throw new \InvalidArgumentException(__('This account is no longer a team member.', 'js-tools'));
			}
			$changed = $profile->withPicture($method === 'PATCH' ? $profile->pictureId : 0, $revision, $method === 'DELETE' ? null : $pictureStyle, $method === 'DELETE' ? null : $cardColor);
			$pictures = new ProfilePictures();
			$attachmentId = 0;
			if ($request->get_method() === 'POST') {
				$file = $request->get_file_params()['picture'] ?? [];
				$attachmentId = $pictures->upload(is_array($file) ? $file : [], $profile->userId);
				$changed = $profile->withPicture($attachmentId, $revision, $pictureStyle, $cardColor);
			}
			try {
				$saved = $this->profiles->save($changed, $revision);
			} catch (\DomainException | \InvalidArgumentException | \RuntimeException $error) {
				if ($attachmentId > 0) {
					$pictures->discard($attachmentId);
				}
				throw $error;
			}
			// Keep older public media: it may have been reused elsewhere on the website.
			return $this->profiles->privateData($saved);
		});
	}

	public function approval(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		$permission = $this->mutationPermission($request, 'js_tools_approve_team');
		if ($permission instanceof \WP_Error) {
			return $permission;
		}
		return $this->run(function () use ($request): array {
			$revision = $this->revision($this->body($request));
			$profile = $this->profiles->get((int) $request->get_param('userId'), true);
			if ($profile === null) {
				throw new \InvalidArgumentException(__('This account is no longer a team member.', 'js-tools'));
			}
			return $this->profiles->privateData($this->profiles->save($profile->approve($revision, $request->get_method() === 'POST'), $revision));
		});
	}

	public function team(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$page = filter_var($request->get_param('page') ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			$perPage = filter_var($request->get_param('perPage') ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
			if ($page === false || $perPage === false) {
				throw new \InvalidArgumentException(__('page must be positive and perPage must be between 1 and 100.', 'js-tools'));
			}
			return $this->profiles->page($page, $perPage);
		});
	}

	public function publicTeam(): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => ['members' => $this->profiles->publicMembers()]);
	}

	/** @return array<string,mixed> */
	private function body(\WP_REST_Request $request): array {
		$body = $request->get_json_params();
		if (!is_array($body)) {
			throw new \InvalidArgumentException(__('A JSON object is required.', 'js-tools'));
		}
		return $body;
	}

	/** @param array<string,mixed> $body */
	private function revision(array $body): int {
		if (!isset($body['revision']) || !is_int($body['revision']) || $body['revision'] < 1) {
			throw new \InvalidArgumentException(__('A positive integer revision is required.', 'js-tools'));
		}
		return $body['revision'];
	}

	/** @param callable():array<mixed> $operation */
	private function run(callable $operation): \WP_REST_Response|\WP_Error {
		try {
			return new \WP_REST_Response($operation());
		} catch (\DomainException $error) {
			return new \WP_Error('js_tools_revision_conflict', $error->getMessage(), ['status' => 409]);
		} catch (\InvalidArgumentException $error) {
			return new \WP_Error('js_tools_invalid_profile', $error->getMessage(), ['status' => 400]);
		} catch (\RuntimeException $error) {
			return new \WP_Error('js_tools_storage_unavailable', $error->getMessage(), ['status' => 503]);
		}
	}
}
