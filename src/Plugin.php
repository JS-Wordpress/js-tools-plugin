<?php

declare(strict_types=1);

namespace JSTools;

use JSTools\Team\Profiles;
use JSTools\Team\TeamBlock;

final class Plugin {
	public static function boot(): void {
		global $wpdb;
		add_action('init', static function (): void {
			load_plugin_textdomain('js-tools', false, dirname(plugin_basename(JS_TOOLS_FILE)) . '/languages');
		}, 0);
		(new \JSTools\Team\RolePolicy())->register();
		$schema = new Schema($wpdb);
		$profiles = new Profiles($wpdb, $schema);
		(new \JSTools\Team\Provisioning($profiles))->register();
		$workspace = new Workspace(new Assets());
		$api = new RestApi($profiles, $workspace);
		$block = new TeamBlock($profiles);
		$contactSchema = new \JSTools\Contact\Schema($wpdb);
		$contactSettings = new \JSTools\Contact\Settings($wpdb);
		$inbox = new \JSTools\Contact\Inbox($wpdb, $contactSchema);
		$contactApi = new \JSTools\Contact\Api($inbox, $contactSettings, $api);
		$notificationSchema = new \JSTools\Notifications\Schema($wpdb);
		$delivery = new \JSTools\Notifications\Delivery($wpdb, $notificationSchema);
		$forms = new \JSTools\Forms\Forms($wpdb, new \JSTools\Forms\Schema($wpdb), $contactSchema, $inbox, $delivery);
		$formsApi = new \JSTools\Forms\Api($forms, $contactSettings, $api);
		$pushApi = new \JSTools\Notifications\Api($wpdb, $notificationSchema, $api);
		$formBlock = new \JSTools\Forms\Block($forms);
		$planningSchema = new \JSTools\Planning\Schema($wpdb);
		$planning = new \JSTools\Planning\Planning($wpdb, $planningSchema);
		$planningApi = new \JSTools\Planning\Api($planning, $api);
		$calendarSubscriptions = new \JSTools\Planning\Subscriptions($wpdb, $planningSchema, $planning, $api);
		$agendaBlock = new \JSTools\Planning\Block($planning);
		$gallerySchema = new \JSTools\Gallery\Schema($wpdb);
		$galleryStorage = new \JSTools\Gallery\Storage();
		$galleryAccess = new \JSTools\Gallery\Access($wpdb, $gallerySchema);
		$galleries = new \JSTools\Gallery\Galleries($wpdb, $gallerySchema, $galleryStorage, new \JSTools\Gallery\Images(), $galleryAccess);
		$galleryApi = new \JSTools\Gallery\Api($galleries, $api);
		$galleryBlock = new \JSTools\Gallery\Block($galleries, $galleryAccess);
		(new \JSTools\Gallery\Delivery($wpdb, $gallerySchema, $galleryStorage, $galleryAccess))->register();
		$delivery->register();
		$workspace->register();
		add_action('rest_api_init', [$api, 'register']);
		add_action('rest_api_init', [$contactApi, 'register']);
		add_action('rest_api_init', [$formsApi, 'register']);
		add_action('rest_api_init', [$pushApi, 'register']);
		add_action('rest_api_init', [$planningApi, 'register']);
		add_action('rest_api_init', [$calendarSubscriptions, 'register']);
		add_action('rest_api_init', [$galleryApi, 'register']);
		add_action('init', [$block, 'register']);
		add_action('init', [$formBlock, 'register']);
		add_action('init', [$agendaBlock, 'register']);
		add_action('init', [$galleryBlock, 'register']);
		add_action('admin_init', static function () use ($schema): void {
			$schema->ensure();
		});
		add_action('admin_notices', static function () use ($schema): void {
			if (current_user_can('js_tools_manage_settings') && !$schema->ensure()) {
				echo '<div class="notice notice-error"><p>' . esc_html__('JS Tools team storage is unavailable. Database schema verification or its upgrade lock failed; team reads and writes are disabled. Check database permissions and retry.', 'js-tools') . '</p></div>';
			}
		});
	}

	public static function activate(bool $networkWide = false): void {
		global $wpdb;
		load_plugin_textdomain('js-tools', false, dirname(plugin_basename(JS_TOOLS_FILE)) . '/languages');
		if ($networkWide) {
			wp_die(esc_html__('Activate JS Tools separately for each site, not network-wide.', 'js-tools'));
		}
		(new \JSTools\Team\RolePolicy())->upgrade();
		if (!(new Schema($wpdb))->ensure()) {
			wp_die(esc_html__('JS Tools schema installation failed. No schema version was advanced. Check database permissions and reactivate the plugin.', 'js-tools'));
		}
		if (!(new \JSTools\Contact\Schema($wpdb))->ensure()) {
			wp_die(esc_html__('Contact storage could not be installed. Check database permissions and reactivate the plugin.', 'js-tools'));
		}
		if (!(new \JSTools\Planning\Schema($wpdb))->ensure()) {
			wp_die(esc_html__('Planning storage could not be installed. Check database permissions and reactivate the plugin.', 'js-tools'));
		}
		if (!(new \JSTools\Gallery\Schema($wpdb))->ensure()) {
			wp_die(esc_html__('Gallery storage could not be installed. Check database permissions and reactivate the plugin.', 'js-tools'));
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook(\JSTools\Gallery\Delivery::CRON);
	}
}
