<?php

// Composer autoloader, needed by Timber and any other vendored library below.
require_once __DIR__ . '/vendor/autoload.php';

// Loads translation files for this theme's text domain.
require_once __DIR__ . '/languages/i18n.php';

// Boots Timber so Twig templates can be rendered.
require_once __DIR__ . '/inc/timber.php';

// Which dependencies the site already runs as ordinary plugins. Asked FIRST, before the theme loads
// its own copies of them below (see inc/dependencies/foreign.php).
require_once __DIR__ . '/inc/dependencies/foreign.php';

// Loads SCF (Secure Custom Fields) from vendor/ and fixes its asset URLs.
require_once __DIR__ . '/inc/dependencies/scf/hide-ui.php';
require_once __DIR__ . '/inc/dependencies/scf/scf.php';

// Loads Admin Site Enhancements from vendor/ and fixes its asset URLs.
require_once __DIR__ . '/inc/dependencies/ase/ase.php';

// Applies our standard Admin Site Enhancements module defaults.
require_once __DIR__ . '/inc/dependencies/ase/ase-settings.php';

// Creates the DB table ASE's Limit Login Attempts module needs, since its
// own activation hook never fires under our vendor/-loading setup.
require_once __DIR__ . '/inc/dependencies/ase/ase-limit-login-table.php';

// Loads The SEO Framework from vendor/ and fixes its asset URLs. It is the theme's only SEO
// implementation (see inc/dependencies/tsf/AGENT.md).
require_once __DIR__ . '/inc/dependencies/tsf/tsf.php';

// Loads FileBird (Media Library folders) from vendor/, only while Theme Settings > Miscellaneous > Media switches it on
// (see inc/dependencies/filebird/AGENT.md).
require_once __DIR__ . '/inc/dependencies/filebird/filebird.php';

// Loads the official WordPress MCP Adapter from vendor/, exposing SCF's
// registered CPT/field abilities (and any others) as MCP tools.
require_once __DIR__ . '/inc/dependencies/mcp-adapter/mcp-adapter.php';

// Registers this theme's own content abilities (list/get/create/update
// posts and options-page values, generic across every post type) so the
// MCP Adapter above has something beyond SCF's schema-only abilities to
// expose.
require_once __DIR__ . '/inc/abilities/categories.php';
require_once __DIR__ . '/inc/abilities/helpers.php';
require_once __DIR__ . '/inc/abilities/post-types.php';
require_once __DIR__ . '/inc/abilities/posts.php';
require_once __DIR__ . '/inc/abilities/options-pages.php';
require_once __DIR__ . '/inc/abilities/blocks.php';
require_once __DIR__ . '/inc/abilities/media.php';
require_once __DIR__ . '/inc/abilities/site-guide.php';
// Every change made through an ability: who, through which application password, what it was before.
require_once __DIR__ . '/inc/abilities/audit-log.php';

// Hides Posts and Comments from the wp-admin menu while this theme is active.
// Lighter images: WebP sizes and quality 75, through WordPress's own filters (no ASE code involved).
require_once __DIR__ . '/inc/media/image-optimization.php';

require_once __DIR__ . '/inc/hide-admin-menu-items.php';

// Visitors cannot read users through the REST API, and XML-RPC has no pingbacks.
require_once __DIR__ . '/inc/public-exposure.php';

// The vendored dependencies only change in a theme release (Dependabot and a
// release workflow notify, a release ships). This reports the bundled
// versions and clears the retired daily update checks from older sites.
require_once __DIR__ . '/inc/dependencies/bundled-versions.php';

// Plugins that ship in the theme as a zip and are installed into
// wp-content/plugins/ (WooCommerce), but only for a child theme that requires
// them. registry.php says what exists and what is required; sync.php installs,
// upgrades and removes; lock.php stops WordPress changing them. Nothing here
// does anything until a child opts in through devbase/required_plugins.
require_once __DIR__ . '/inc/bundled-plugins/registry.php';
require_once __DIR__ . '/inc/bundled-plugins/sync.php';
require_once __DIR__ . '/inc/bundled-plugins/lock.php';
require_once __DIR__ . '/inc/bundled-plugins/wpvivid.php';

// Clears the data the removed MCP sign-in left on sites that ran 1.11.0 or 1.13.0.
require_once __DIR__ . '/inc/legacy-mcp-oauth-cleanup.php';

// Delivers updates for this theme AND the active child theme from Warden,
// through WordPress's own theme-update pipeline. warden.php is the signed
// API client; theme-updates.php is the wiring into core. Both depend on the
// accessors in inc/theme-settings/licence/settings.php below, but only at
// hook time (never at require time), so this order is fine — see
// inc/updates/AGENT.md.
require_once __DIR__ . '/inc/updates/warden.php';
require_once __DIR__ . '/inc/updates/theme-updates.php';
// Each site waits its share of a window before installing a release; a broken update is rolled back.
require_once __DIR__ . '/inc/updates/rollout.php';
require_once __DIR__ . '/inc/updates/rollback.php';

// Provisions the Warden address, signing key and licence keys from Brand Relay,
// only when pinged (signed) or when an administrator saves the Licence page.
// Inert until a Brand Relay URL and site key are entered on Theme Settings >
// Licence > Brand Relay.
require_once __DIR__ . '/inc/updates/relay-sync.php';

// The maintenance plan Brand Relay sells, and the services a site runs while its plan includes them: one global
// check keeps the plan fresh and drives site health (error events and backups will join it).
// plan.php keeps what the plan includes, maintenance.php is the global check, heartbeat.php is
// the site health report. Nothing runs without a Brand Relay address and key.
require_once __DIR__ . '/inc/maintenance/plan.php';
require_once __DIR__ . '/inc/maintenance/maintenance.php';
require_once __DIR__ . '/inc/maintenance/heartbeat.php';
require_once __DIR__ . '/inc/maintenance/events.php';
require_once __DIR__ . '/inc/maintenance/updates.php';
require_once __DIR__ . '/inc/maintenance/remote-login.php';
require_once __DIR__ . '/inc/backups/relay.php';
require_once __DIR__ . '/inc/backups/backups.php';


// Registers the (currently empty) Theme Settings options page.
require_once __DIR__ . '/inc/theme-settings/theme-settings.php';

// Who may open and save Theme Settings (administrators), and what a save from
// that screen may change (never the provisioned licence values; secrets are
// not drawn back into the page).
require_once __DIR__ . '/inc/theme-settings/access.php';

// Registers the Licence sub-page (Warden endpoint, signing key, one
// licence key per theme track) and the accessors inc/updates/ reads.
// status.php only renders the read-only Status tab, and must load before
// settings.php, which calls devbase_licence_status_html() while building
// its field group.
require_once __DIR__ . '/inc/theme-settings/licence/status.php';
require_once __DIR__ . '/inc/theme-settings/licence/settings.php';

// AJAX handler for that page's "Check for Updates Now" button — runs every
// update check immediately instead of waiting for its daily schedule.
require_once __DIR__ . '/inc/theme-settings/licence/check-ajax.php';

// Keeps the settings every public page reads (Organization Details, Tracking) autoloaded: one query, not one each.
require_once __DIR__ . '/inc/theme-settings/autoload.php';

// Sending through an email service's API (Email > Email API tab), and the services: Brevo.
require_once __DIR__ . '/inc/theme-settings/smtp/api.php';
require_once __DIR__ . '/inc/theme-settings/smtp/api-brevo.php';

// Registers the Email Settings sub-page (SMTP and Email API tabs).
require_once __DIR__ . '/inc/theme-settings/smtp/settings.php';

// Routes outgoing mail through the configured SMTP server, once enabled.
require_once __DIR__ . '/inc/theme-settings/smtp/mailer.php';

// AJAX handler for the "Send Test Email" button on the SMTP Settings page.
require_once __DIR__ . '/inc/theme-settings/smtp/test.php';

// Every mail failure (wp_mail_failed), for System Status and the health report.
require_once __DIR__ . '/inc/theme-settings/smtp/failures.php';

// Registers the Security Settings sub-page (Turnstile / reCAPTCHA tabs).
require_once __DIR__ . '/inc/theme-settings/security/settings.php';

// Reusable functions forms call to render/verify whichever provider is active.
require_once __DIR__ . '/inc/theme-settings/security/verify.php';

// The same CAPTCHA on the WordPress and WooCommerce login pages, and its tab with the check that must pass first.
require_once __DIR__ . '/inc/theme-settings/security/login.php';
require_once __DIR__ . '/inc/theme-settings/security/login-check.php';

// The site's own login address: wp-login.php leads to the site's 404 page for whoever has not opened it.
require_once __DIR__ . '/inc/theme-settings/security/login-address.php';

// A code by email after the password, on a new browser or network. After login.php: it runs once the CAPTCHA has passed.
require_once __DIR__ . '/inc/theme-settings/security/login-code.php';

// Registers the Tracking sub-page (Analytics / Custom Scripts tabs).
require_once __DIR__ . '/inc/theme-settings/tracking/settings.php';

// Injects the configured GTM/GA4/custom scripts into the front end.
require_once __DIR__ . '/inc/theme-settings/tracking/inject.php';

// The Organization Details sub-page: the few organization fields The SEO Framework has none for
// (description, slogan, founding date, expertise, locations). The page itself ...
require_once __DIR__ . '/inc/theme-settings/schema/settings.php';

// ... and the filter that merges them into TSF's own Organization entity in its JSON-LD graph.
require_once __DIR__ . '/inc/theme-settings/schema/organization.php';

// The Cache page: clears the host's cache and Cloudflare when the site changes, keeps private pages out of caches,
// lets Cloudflare cache pages and keeps compiled Twig templates on disk. All off until switched on (see its AGENT.md).
require_once __DIR__ . '/inc/theme-settings/cache/hosts.php';
require_once __DIR__ . '/inc/theme-settings/cache/cloudflare.php';
require_once __DIR__ . '/inc/theme-settings/cache/purge.php';
require_once __DIR__ . '/inc/theme-settings/cache/headers.php';
require_once __DIR__ . '/inc/theme-settings/cache/settings.php';
require_once __DIR__ . '/inc/theme-settings/cache/ajax.php';

// The Site Settings app: one screen with a sidebar that renders the field groups above section by section
// (see inc/settings-app/AGENT.md). Groups register on acf/init, so load order against the sub-pages does not matter.
require_once __DIR__ . '/inc/settings-app/app.php';

// The Guide: Theme Settings > Help > Guide, the manual for the people who run the site, in tabs (this theme's features,
// and the child theme's own chapters through devbase/guide/chapters).
require_once __DIR__ . '/inc/guide/guide.php';

// Registers the theme's first two CPTs: registered_form (one per form
// name) and form_data (one per submission). Foundational — everything
// else in inc/forms/ depends on these existing.
require_once __DIR__ . '/inc/forms/post-types.php';

// Syncs inc/forms/registry/registered-forms.json into registered_form posts.
require_once __DIR__ . '/inc/forms/registry/sync.php';

// Shared "which registered forms exist" lookup — used by both Form
// Destinations' and Miscellaneous's "Applies To" dynamic choices below.
require_once __DIR__ . '/inc/forms/registry/choices.php';

// Registers the Form Destinations sub-page: one repeater where each row
// is a self-contained destination (SMTP or webhook) plus which
// registered form(s) it applies to.
require_once __DIR__ . '/inc/theme-settings/destinations/settings.php';

// Schedules and runs the daily retention purge (off unless enabled on
// the Miscellaneous > Retention Policy tab below).
require_once __DIR__ . '/inc/forms/retention.php';

// Form submissions in Tools > Export / Erase Personal Data.
require_once __DIR__ . '/inc/forms/privacy.php';

// Aggregates recent dispatch successes/failures across submissions, for
// the Miscellaneous > System Status tab below.
require_once __DIR__ . '/inc/forms/dispatch/status.php';

// Registers the Miscellaneous sub-page: Retention Policy, and System
// Status (SMTP/dispatch/retention health in one place).
require_once __DIR__ . '/inc/theme-settings/miscellaneous/settings.php';

// The Backups tab of the Licence page (its content and buttons).
require_once __DIR__ . '/inc/backups/page.php';
require_once __DIR__ . '/inc/theme-settings/miscellaneous/purge-ajax.php';

// The brand credit: downloads a brand's public details from Brand Relay, keeps a
// local copy and builds the credit from it (Miscellaneous > Credit). Must load
// before settings.php runs on acf/init, which calls its status function.
require_once __DIR__ . '/inc/theme-settings/miscellaneous/credit.php';

// devbase_form_submit() — the whole server side of an AJAX form.
// devbase_form_fields() — the hidden fields (nonce, honeypot, CAPTCHA) + forms.js.
// devbase_form_log_submission() — the lower-level call for a form of its own.
// devbase_form_build_content() — turns $_POST into the array it expects.
// devbase_form_nonce_field() — the CSRF field log_submission() requires.
// devbase_form_rate_limited() — the per-form, per-visitor limit both apply.
// All live in inc/helpers/, not inc/forms/, since they're the public
// surface of the feature, not internal machinery — see inc/helpers/AGENT.md.
require_once __DIR__ . '/inc/helpers/forms/rate-limit.php';
require_once __DIR__ . '/inc/helpers/forms/log-submission.php';
require_once __DIR__ . '/inc/helpers/forms/build-content.php';
require_once __DIR__ . '/inc/helpers/forms/files.php'; // file fields: what a form accepts, its input, the check
require_once __DIR__ . '/inc/helpers/forms/nonce-field.php';
require_once __DIR__ . '/inc/helpers/forms/submit.php';
require_once __DIR__ . '/inc/helpers/forms/fields.php';

// Per-channel submission senders, required before dispatch/orchestrator.php
// which calls both.
require_once __DIR__ . '/inc/forms/files.php'; // files sent with a form: private folder, signed links, deletion
require_once __DIR__ . '/inc/forms/dispatch/email.php';
require_once __DIR__ . '/inc/forms/dispatch/smtp.php';
require_once __DIR__ . '/inc/forms/dispatch/webhook.php';

// Fires automatically on every new form_data post: finds every
// destination whose "Applies To" includes this form and sends to each.
require_once __DIR__ . '/inc/forms/dispatch/orchestrator.php';

// Read-only meta boxes for the two CPTs above, since both only support a
// title and store everything else in postmeta/an options page: submitted
// fields + dispatch log on form_data, and (since destinations no longer
// live on this CPT) a reverse lookup of which destinations currently
// apply to it on registered_form.
require_once __DIR__ . '/inc/forms/form-data-admin-display.php';
require_once __DIR__ . '/inc/forms/registered-form-admin-display.php';

// Proof-of-concept test form exercising the whole flow above end to end.
require_once __DIR__ . '/inc/forms/test-form.php';

// Registers the Archive options page + a sub-page per CPT archive, so
// fields can be attached to a post type archive despite SCF/ACF having
// no location rule for one.
require_once __DIR__ . '/inc/archive/settings.php';

// SEO title and description for each archive (an "SEO" tab on its Archive options page), handed to
// The SEO Framework through its custom title and description filters for the archive's own URL.
require_once __DIR__ . '/inc/archive/seo.php';

// Makes CPT archive links show up in the WP internal link picker (used by
// ACF/SCF link fields and the editor's link dialog), which otherwise only
// searches actual posts and has no notion of an archive URL.
require_once __DIR__ . '/inc/archive/link-query.php';
