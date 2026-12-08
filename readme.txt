=== JS Tools ===
Contributors: js-wordpress
Requires at least: 6.8
Requires PHP: 8.2
Stable tag: 0.1.0-dev
License: GPL-2.0-or-later

Account-linked team profiles, administrator approval, a public Team block and a protected workspace.

== Installation ==
Install Composer dependencies and build the frontend before deployment. Activate separately on each WordPress site (network activation is not supported). The next request idempotently installs the five team roles: js_tools_hauptleiter (Head leader), js_tools_gruppenleiter (Group leader), js_tools_leiter (Leader), js_tools_minileiter (Junior leader), and js_tools_schnupperleiter (Trial leader), in that priority order. WordPress administrators assign roles and create accounts using native WordPress administration, not the internal app. Administrators have maintenance workspace access but are never team members, even with an additional team role. Obsolete standalone JS Tools capabilities confer no authority. Custom team roles never receive native create_users, edit_users, promote_users or manage_options authority. Native users_can_register is filtered to false while the plugin is active; this does not control arbitrary account creation by third-party code. No plugin registration or account-creation endpoint exists.

New canonical team members receive pending profiles through native user, role and user-meta lifecycle hooks. Existing accounts and legacy js_tools_leader assignments are reconciled in batches of 100 by a single retryable WP-Cron event, scheduled every minute on normal WordPress traffic. Legacy assignments become js_tools_leiter unless the account already has a canonical team role; profile fields, approval, revision and account data are preserved. Administrators are excluded from this migration. The current signed-in legacy member also migrates on the next request. Reconciliation is eventually complete, depends on WP-Cron running, and never auto-approves profiles. A private team page also provisions any missing pending profiles on that page without waiting for self-service.

Workspace: /intern/ (relative to the site's home URL). Filter js_tools_workspace_path with a relative path such as team-space. An existing WordPress page at that path disables the standalone workspace instead of being replaced. The JS Tools admin menu remains available.

Frontend entry: frontend/main.tsx. Deployment must include build/.vite/manifest.json and every referenced build asset. The PHP shell does not load public theme CSS; admin assets load only on the JS Tools screen, and frontend CSS must be scoped to .js-tools-app.

== Team approval ==
Head leaders and Group leaders may edit OTHER team members' plugin profiles; Head leaders and WordPress administrators may approve OTHER members. WordPress administrators may also edit other team members. Nobody may edit or approve their own team profile. This restriction does not change native WordPress password or account-recovery functions. Head leaders manage the internal workspace, not WordPress site configuration or account creation. Edits reset approval to pending; edits and approvals use revision compare-and-swap. displayName is required and allows 100 Unicode code points; optional roleTitle allows 100 and bio allows 500. Invalid UTF-8 is rejected before sanitization. roleTitle is a responsibility label, never permission authority. Public projections contain displayName, roleTitle, bio and the canonical teamRole, only for approved current canonical team members. Removing canonical team roles or adding administrator excludes retained profiles immediately; unrelated accounts receive no profiles.

REST namespace: js-tools/v1. Private requests require a valid WordPress login cookie, X-WP-Nonce for wp_rest and canonical workspace authority. GET /me/profile is team-member read-only (nonmember administrators receive 404); PUT /me/profile returns 403. GET /team/{userId}/profile reads a current member, PUT edits another member with editTeam authority. POST/DELETE /team/{userId}/approval require approveTeam and forbid self-approval. All private profile DTOs add teamRole. GET /session adds user.teamMember, user.teamRole, capabilities.editTeam/approveTeam/manageWorkspace/manageUsers, and roles: [{key,label}] in canonical priority order. manageTeam remains a compatibility alias for approveTeam; manageSettings is WordPress-administrator-only and manageUsers additionally checks native create_users. No team settings API exists yet.

GET /team accepts page (positive, default 1) and perPage (1-100, default 20) and returns {members,total,page,perPage}. Pagination uses native WP_User_Query role__in/role__not_in, with a genuine user-query limit and total; only the selected page's profiles are read/provisioned. Membership queries and policy share the canonical role list, exclude administrators and do not scan retained revoked/deleted profile rows. Ordering is WordPress account display_name then ID. GET /public/team retains {members:[...]} and the Team block renders all approved members, enumerating canonical accounts in bounded batches of 100 and checking current membership before publication. Public projections add teamRole but do not expose IDs, approval or revisions. No public paging parameters or links were added; enumeration does not truncate larger teams. Public and private responses remain no-store.

== Role changes and upgrades ==
Schema v3 stores the effective canonical teamRole inside the reviewed profile snapshot. An effective role change, including membership revocation or administrator exclusion, atomically resets approval and advances revision; unrelated metadata changes and unchanged role priority do not. An old revision cannot approve a different role. Pre-v3 records retain their text and portrait, but their previous reviewed role is unknown: the first bounded/read-time backfill makes them pending once and requires fresh approval. Access still depends on current WordPress roles, never the stored display snapshot. Public output rejects stored/current-role mismatches.

== Profile pictures ==
Profile portraits are public WordPress media, not protected gallery files. Only WordPress administrators and Head leaders can upload, replace or unlink another member's portrait via POST/DELETE /team/{userId}/picture. Upload uses multipart fields picture and revision; deletion uses a JSON revision. JPEG, PNG and WebP inputs up to 5 MB and 20 megapixels are decoded, orientation-corrected and cropped to a square JPEG up to 512 pixels, with metadata removed and a generated filename. Server/PHP upload limits may be stricter. Portrait changes reset profile approval and advance its revision. The public Team projection exposes pictureUrl only for approved current members, but the underlying media URL is public as soon as an authorized manager uploads it. The upload UI explicitly explains this. Replacing/unlinking a portrait does not delete older public media that may be reused elsewhere; WordPress administrators manage deletion in the Media Library. Private gallery assets must use separate protected storage and API delivery when that module is implemented. The plugin team views use uploaded portraits or initials; never Gravatar. Private profiles add pictureId/pictureUrl and /session.capabilities adds uploadPictures. Public DTOs use unprefixed canonical teamRole keys, not WordPress role slugs.

== Languages ==
English is the source language. PHP messages and the native Gutenberg editor use the js-tools text domain. Translation catalogs live in languages/ and are loaded at init; the editor script declares its script-translation path. The protected workspace switches to the authenticated user's WordPress locale and includes that locale in its app bootstrap. Public block strings use the site's locale. REST clients should send _locale=user to use the signed-in user's locale. German de_DE and de_CH catalogs and editor translation JSON must be included in the deployment.

== Caching and data ==
Exclude the workspace, JS Tools REST routes and pages containing the dynamic Team block from reverse-proxy/CDN/full-page caches. External cached HTML cannot recheck current account authorisation. The service worker is network-only and does not store HTML, API responses or private data. An internet connection is required. Deactivation/uninstallation has no data-deletion routine.

The manifest and service worker provide an online-only installation foundation. Push notifications, protected galleries, events and forms are not implemented. Push remains an MVP requirement, not an available feature.

== Development verification ==
vendor/bin/phpunit
vendor/bin/phpcs
vendor/bin/phpstan analyse --debug --memory-limit=2G

Unit tests use clearly marked synthetic in-memory WordPress/database doubles, not a live WordPress installation. Database DDL, cookie authentication, WordPress HTTP routing, editor preview and frontend rendering need isolated integration verification.
