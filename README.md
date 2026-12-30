# Dev Base Parent Theme

The parent WordPress theme every client site is built on. It is
not a site in itself — it carries the functionality every project needs,
and each client runs a **child theme** on top of it holding only that
site's design and specifics.

Timber/Twig for templating, Secure Custom Fields for custom fields, Admin
Site Enhancements for admin cleanup and hardening, The SEO Framework for
SEO — all vendored, none installed as WordPress plugins. Every setting lives
in one **Theme Settings** screen in wp-admin.

![The Theme Settings screen, on Miscellaneous > System Status](docs/screenshots/system-status.jpg)

---

## Why it exists

Agency WordPress work repeats the same problems on every project: routing
mail through real SMTP, gating forms behind a CAPTCHA, logging submissions
somewhere an admin can read them, emitting valid schema.org markup,
wiring up analytics, keeping dependencies patched. Rebuilding that each
time is waste; copying it between projects means every fix lives in one
site and dies there.

This theme is that work, written once, delivered as a parent theme so a
fix reaches every client site through a single release.

## What's in it

| Area | What it does |
| --- | --- |
| **Theme Settings** | One wp-admin screen with a sidebar of sections (Settings, SEO, Forms, Content, Help) in place of a stack of sub-pages. Each section has its own capability: administrators see everything, Editors only the archive sections. See [Settings](#settings). |
| **Forms** | Two CPTs (`registered_form`, `form_data`), a JSON registry, automatic submission logging and dispatch to email/webhook destinations, retried when one fails. A form is its markup plus one handler call: the theme adds CSRF, the CAPTCHA, a honeypot, a per-visitor rate limit, the AJAX script, logging and notifications. A **Submissions** screen lists what came in and whether it was delivered. |
| **Email** | Mail through real SMTP, or through an email service's HTTPS API (Brevo) for hosts that block the SMTP ports. Each has a "Send Test Email" button that shows the real error, and every failed `wp_mail()` is logged on System Status. |
| **Security** | Cloudflare Turnstile or Google reCAPTCHA v3, mutually exclusive and enforced server-side. Forms call one function and never learn which is active. |
| **Tracking** | GTM/GA4 IDs plus raw header/footer script fields. |
| **Cache** | Off until switched on. Clears the host's cache (LiteSpeed, SiteGround, WP Engine, Kinsta, Cloudways and others it detects) and Cloudflare when the site changes, keeps chosen paths and private visitors out of every cache, can let Cloudflare cache pages through one managed cache rule, and keeps compiled Twig templates on disk. See [Cache](#cache). |
| **Guide** | A manual for the people who run the site, inside Theme Settings (Help > Guide), with annotated screenshots of the real screens. Its **Theme features** tab explains this theme's features to clients and is the same on every site; a child theme adds a **This site** tab with its own chapters. See [Guide](#guide). |
| **SEO** | The SEO Framework, vendored and off until switched on: titles, descriptions, Open Graph, the JSON-LD graph, the sitemap. The theme adds an **Organization Details** page (an organization or a person) merged into that graph. See [SEO](#seo). |
| **Media folders** | FileBird, vendored and off until switched on (Miscellaneous > Media): folders in the Media Library, drag and drop, uploads into a folder, a folder gallery block. Its own menu is hidden by default (Miscellaneous > Management). See `inc/dependencies/filebird/AGENT.md`. |
| **Archives** | Custom fields on a CPT archive (which ACF has no location rule for), an **SEO** tab on each archive that sets its search title and description (for The SEO Framework), and CPT archives in the internal link picker. |
| **MCP** | Content abilities over the WordPress MCP Adapter — list/get/create/update posts and options values, generic across every post type, behind an opt-in allow-list. Pages can be read and built as a list of the site's own blocks, and media uploaded (opt-in). |
| **Images** | New uploads are resized to 1600 px and, for a JPEG or PNG, WordPress writes them as WebP at quality 75 (the full size and every generated size; the upload is kept as the original), so pages stay light. Admin Site Enhancements does the resize, a small theme filter the WebP. Existing images change only when regenerated; `-nr` in a file name opts out. See [Images](#images). |
| **Shops** | WooCommerce ships inside the theme as a zip and is installed into `wp-content/plugins/` only for a child theme that requires it. It is activated, kept active, and cannot be updated, deactivated or deleted from WordPress: only a theme release changes it, and a release never downgrades it. Off unless a child asks. |
| **Updates** | Both themes update themselves from [Warden](https://github.com/momardia54/Warden), a self-hosted licensing and release service, over a staged rollout, with a health check and automatic rollback after each theme update. Bundled dependencies change only in a tested theme release; Dependabot and a release workflow say when one is due. |
| **Backups** | When Brand Relay asks, the site makes a backup with the bundled WPvivid Backup and sends it off the server. The Licence & Updates screen lists the backups held and downloads one back for a restore. See [Backups](#backups). |
| **Monitoring** | On request from Brand Relay, a site reports its health (versions, pending updates, disk, mail failures, scheduled tasks) and its PHP errors, scrubbed. See [Updates](#updates). |

## Installing

1. Install this theme into `wp-content/themes/`. **Do not rename the
   directory** — a child theme binds to it by exact name.
2. Install a child theme and activate **that**, not this one. The
   [Dev Base Child Theme](https://github.com/MD-Bus/wp_devbase_child_theme) is the
   starter to copy.
3. Fill in Theme Settings as the site needs.

WordPress refuses to activate a child whose parent is missing, so a wrong
install order produces a clear message rather than a broken site.

### Requirements

- WordPress 7.1+ (the Abilities API the MCP features build on)
- PHP 8.2+ (Timber 2.x's own requirement)

## Settings

Everything lives under **Theme Settings** in wp-admin: one screen, with a
sidebar of sections grouped by what they are for. Every field is registered in
code, so it is identical on every site running this theme.

| Group | Sections |
|---|---|
| **Settings** | Email, Security, Tracking, Cache, Form Destinations, Miscellaneous, Licence & Updates |
| **SEO** | Organization Details (while The SEO Framework is on) |
| **Forms** | Registered Forms, Submissions |
| **Content** | One section per post type archive, for its fields and its [archive SEO](#seo) |
| **Help** | Guide |

- **Who sees what.** Each section has its own capability. Administrators see
  every section; an Editor sees only the Content (archive) sections and the Guide.
  A save that posts to a store other than its own section's is refused (403), so an
  Editor cannot write the administrator-only settings by forging the form.
- **Nothing new is stored.** Each section draws the existing Secure Custom Fields
  groups with `acf_form()`. The older one-page-per-setting screens are hidden from
  the menu but still open at their own addresses, so links, MCP and WP-CLI keep working.
- **Pages a child theme adds show up by themselves.** An SCF options sub-page
  registered under Theme Settings with a field group on it becomes a section.
  `'devbase_app' => array( 'group', 'after', 'icon', 'title', 'description' )` on the
  `acf_add_options_sub_page()` call places it; `devbase/app/sections` and
  `devbase/app/groups` change the sidebar.
- **The settings public pages read are autoloaded**, so they cost no query of
  their own per page (`devbase/settings/autoload_fields` adds a child's own).

### Licence & updates

![Licence & Updates, Licence tab](docs/screenshots/licence-settings.jpg)

The section opens on **Status**: each theme's licence and whether updates are
available, plus **Check licence and updates now**. **Backups** lists the site's backups
(see [Backups](#backups)). **Licence** holds the **Licence key**, the **Update server**
and the **Verification key**; they are provisioned automatically and cannot be edited
here, and a notice says so. **Remote setup** holds the **Management server address** and
**Site access key** that make the rest provision themselves: saving them pulls everything
else straight away, see [Provisioning from Brand Relay](#provisioning-from-brand-relay).
**Lock remote setup** (Theme Settings > Miscellaneous > Management, on by default) hides
that tab. The Management tab is itself out of sight, see [Hidden tabs](#hidden-tabs).
Clients never see the product names Warden or Brand Relay.

One key covers the whole site. In Warden the licence has two apps attached under the tags
**`parent-theme`** (this base theme) and **`child-theme`** (the site's own theme); the site
checks each theme under its tag, and one key uses one site slot. The developer's view of the
Status tab shows each theme's tag. (Until 1.18.0 each theme had its own key; a site still
holding those keeps updating with them until the single key arrives, which then replaces them.)

![Licence & Updates, Status tab](docs/screenshots/licence-status.jpg)

The Status tab answers "is this site actually receiving updates" — a
question that otherwise has half a dozen indistinguishable failure modes.
**Check licence and updates now** forces the check immediately rather than waiting for
the cached answer to expire. When a release is offered it shows the release's labels
(Urgent, Security, Bug fix, New feature) and when this site will install it (see
[staged rollout](#updates)). (The screenshot is a local copy with no licence, which is why
updates are off.)

### Email

![Email, Email API tab](docs/screenshots/email-api.jpg)

Two tabs, two ways to send, and only one can be on: the other switch is locked on
the page, and a save that turns on both is refused.

- **SMTP**: a real mail server (host, port, encryption, login, sender).
- **Email API**: for hosts that block the SMTP ports (25, 465, 587). Mail goes out
  over HTTPS with `wp_remote_post`, no new library. **Brevo** is the first service; each
  service is one adapter behind `devbase/mail_api/providers`
  (`inc/theme-settings/smtp/api.php`, `api-brevo.php`). It takes over inside `wp_mail()`
  through `pre_wp_mail`, so form notifications, password resets and plugins all use it,
  and `wp_mail_succeeded` / `wp_mail_failed` fire as WordPress fires them. A failure
  carries the service's own reason ("Key not found", "Sender not valid"). A Brevo SMTP key
  (`xsmtpsib-`) pasted in place of an API key is refused with the reason.

Each tab has its own **Send Test Email** button. Passwords and API keys are secrets: the
field is drawn empty, a save that leaves it empty keeps the stored value, and MCP can
never read or write them. Connection fields stay hidden until their switch is on, and are
only required while it is — ACF skips validation for conditionally hidden fields, so
"required when enabled" needs no custom JavaScript.

**Every mail is watched, not only the test.** Each failure of `wp_mail()`, whatever sent it (a form notification, a
password reset, WooCommerce), is kept: Miscellaneous > System Status > Mail Delivery shows the last one with its
error, how many failed in the last 7 days, and when the last mail went out. The health report sends the same counts
as `mail`, with the error scrubbed and no recipient.

### Security

![Security, reCAPTCHA tab](docs/screenshots/security-settings.jpg)

Turnstile and reCAPTCHA on separate tabs, and a third for the login pages. Only one may be active; a
server-side `acf/validate_save_post` handler enforces that, with the
JavaScript toggle being a convenience that proves nothing.

**reCAPTCHA is v3 only**: invisible, score-based, with no checkbox. Use a
*score-based (v3)* key and add the site's domain to it in Google. A checkbox
(v2) or Enterprise key is the wrong type, and Google answers "ERROR for site
owner: Invalid key type". How it works:

- A form that prints `devbase_security_widget_html()` gets a hidden
  `g-recaptcha-response` field. `assets/js/recaptcha-v3.js` is the only script the
  page loads; it loads Google's (`api.js?render=<site key>`) **the first time a form
  is touched**, not with the page, and keeps a fresh one-use token in that field, so a
  normal post and an AJAX `FormData` both carry it. A submit before the token has
  arrived is held, the token fetched, and the submit sent again. Tokens last 2
  minutes, so they are refreshed every 90 seconds, when the tab comes back to the
  front, and after each submit.
- The server (`devbase_security_verify()`) accepts a token only when Google says
  it is genuine, it was made for the expected action (`submit`, filterable with
  `devbase/security/recaptcha_action`), and its score is at least the **Minimum
  Score** setting. Google scores a visitor from 0.0 (most likely a bot) to 1.0
  (most likely human); the default minimum is 0.5. An answer with no score is
  not a v3 answer and fails.
- Google's floating reCAPTCHA badge shows on pages with a form, as Google
  requires.

**Login pages** (third tab, off by default) asks for the same CAPTCHA on WordPress's log in, lost password and
registration forms and on WooCommerce's My Account ones, `wp_login_form()` included.

1. Turn on Turnstile or reCAPTCHA with its keys, and save.
2. On **Login pages**, press **Run the check**: a real token, confirmed with the saved keys.
3. Switch on **Protect login pages**, and save.

- **It cannot lock you out over a broken CAPTCHA.** Protection holds only for the keys and domain the check passed with
  (new keys, or a copy of the site on another domain, pause it), and a provider that is down or refuses the secret key
  lets the login through. In an emergency: `define( 'DEVBASE_LOGIN_CAPTCHA', false );` in `wp-config.php`.
- A refused CAPTCHA is not a failed login: it does not count towards the login limit, which keeps working beside it.
- **Prefer Turnstile here.** With reCAPTCHA v3 a real person with a low score has nothing to click. A login therefore
  needs only 0.3 (or the Minimum Score, if lower): filter `devbase/security/login_min_score`.
- Not covered, having no form: XML-RPC, application passwords, the REST API and Brand Relay's one-click login.
- A child theme that overrides WooCommerce's login templates must keep their `woocommerce_login_form`,
  `woocommerce_register_form` and `woocommerce_lostpassword_form` hooks, or those forms are refused.

**Login address** (off by default) moves the login page to `/your-address`. `wp-login.php` and `wp-admin` then lead to the site's
own 404 page for anyone who has not opened that address in this browser in the last 30 days. Logging out hides them again and
leads to the home page; a session that merely expires does not.

- No server rule is needed. The site and WordPress must be on the same domain, or it stays off.
- Only the log in, lost password and registration screens and posted passwords are stopped. Any other `wp-login.php` action
  goes through: 2FA steps, reset links, logout, protected posts, Brand Relay's one-click login.
- `wp_login_form()` on a page works. A form written by hand that posts to `wp-login.php` needs
  `apply_filters( 'login_form_middle', '', array() )` printed inside it.
- A plugin whose public button opens `wp-login.php` itself (some social logins) can be let through with
  `devbase/login_address/allow` (`$allowed, $action`).
- Forgotten the address? `define( 'DEVBASE_LOGIN_ADDRESS', false );` in `wp-config.php`.

**Login code** (off by default) emails a 6-digit code after the right password, to people who can edit the site
(filter `devbase/login_code/required`: `$required, $user`).

- Asked on a browser that was not remembered, on a new network, and every 30 days. Only at login: a session in progress is
  never interrupted. Changing the password forgets every browser.
- A code works once, for 10 minutes; 5 wrong codes in an hour (**Wrong codes allowed per hour**, 3 to 20), or 10 emails, stop that person's
  code logins until the hour is over. It counts per person, not per IP address.
- **Broken email cannot lock you out.** Switching it on takes a code that arrived. When a code cannot be sent the login goes on
  without it, and other email settings or another domain pause it. An email accepted for sending and then lost cannot be
  detected: use one-click login, or `define( 'DEVBASE_LOGIN_CODE', false );` in `wp-config.php`.
- XML-RPC with a password is refused for these people; application passwords work.
- Behind a proxy, return the visitor's address from `devbase/forms/client_ip`, or every network looks the same.
- It steps aside when a 2FA plugin is active (filter `devbase/login_code/other_plugin`).

Upgrading from a version that used v2: a v2 key stops working here. Create a v3
key and enter it on the reCAPTCHA tab, or switch to Turnstile.

### SEO

All SEO is **The SEO Framework** (TSF), vendored like Secure Custom Fields and loaded by the
theme. It prints the titles, descriptions, canonicals, Open Graph and Twitter tags, the JSON-LD
graph (WebSite, WebPage, breadcrumbs, the organization), the sitemap and `robots.txt`, and adds an
SEO box to the edit screen. The theme has no SEO output of its own, and no SEO setting is stored by
the theme. TSF is free: no licence, no key, nothing to activate. Its Extension Manager and
premium extensions are not part of this theme. The theme also turns off TSF's own promotion, using TSF's own switches: the
`<!-- ... by Sybre Waaijer -->` comments in the page source, the "Generated by" link on the styled sitemap, the "Extensions" button and
the install and update notices. A child turns that back on with `add_filter( 'devbase/tsf/hide_branding', '__return_false' )`.

**TSF is off by default.** Turn it on in **Theme Settings > Miscellaneous > SEO > Enable The SEO Framework** (a tab of its own, always visible). While it is off
TSF is not loaded at all, so a client who runs their own SEO plugin has the page to themselves, and the Organization Details page and the archive SEO tab, which only
TSF reads, are hidden. Nothing is deleted, and switching it on or off again restores everything. While another SEO plugin (Yoast, All in One SEO, SEOPress, Rank Math, ...) is active TSF stays off whatever the switch says, so a page never prints its tags twice. WordPress's own title, canonical, robots.txt and `/wp-sitemap.xml` are what is left for the other plugin to build on.

The theme adds two small things TSF has no screen for, both handed to TSF through its own filters:

- **Archive SEO.** A post type archive (News, Events, ...) has no post, so nowhere to put a title
  and description. Each archive's **Archive** options page has an **SEO** tab with **Search Title**
  and **Search Description**. If a group of fields already targets that page (a child theme's
  Banner, List and Search groups), the tab is added to it; otherwise the same two fields get a
  small "SEO" box of their own.
  - **Only when filled.** An empty field leaves TSF's own title or description.
  - **Title.** Limited to 70 characters; aim for 50 to 60. TSF adds " - Page N" on later pages and
    its own site-name branding, as for any title.
  - **Description.** First page of the list only. Limited to 170 characters; aim for 120 to 155.
  - **One place.** A value filled here wins over TSF's own "Post Type Archive Settings" for the
    same archive. Use this tab, not both.
  - **MCP.** The fields are `seo_title` and `seo_description` on the page `archive-{post_type}`, so
    `devbase/update-options` can set them.
  - `devbase/archive_seo/enabled` (`bool`, post type) switches it off for a type.
- **Organization details.** The **Organization Details** page under Theme Settings is the one place a site describes who it represents.
  A select picks **an organization** (the default) **or a person** and each shows its own fields; a person has a photo and a job title instead of a logo, slogan,
  founding date and locations. For an organization: name, URL, logo and social profile links, plus what TSF has no field for (description, slogan, founding
  date, areas of expertise and locations, where the main location becomes the schema `address`). It is merged into TSF's own
  Organization entity, so there is still one Organization on the page. A filled name, URL, logo or profile list **replaces** TSF's own
  Schema setting for it, and TSF's own "Presence" tab (the same fields) is hidden in the theme's copy so there is one place to edit them (an empty field leaves TSF's saved value; `devbase/tsf/hide_organization_fields` keeps the tab). The extras are
  only ever added. There is no switch on this page: TSF's own knowledge-graph setting is the master switch.

![Organization Details](docs/screenshots/organization-details.jpg)

What TSF's free version does not do, so neither does the theme: no Article, Product, FAQ, Review,
Event or LocalBusiness schema, no focus keywords, no Google News sitemap, and no SEO fields over
REST (so MCP cannot set a page's SEO title; it can set an archive's). A child theme that needs
more can hook TSF's `the_seo_framework_schema_graph_data` filter.

### Tracking

![Tracking, Analytics tab](docs/screenshots/tracking-settings.jpg)

A Google Tag Manager ID, a GA4 ID, and raw header and footer scripts (Custom Scripts tab).
**Only where it should run.** Nothing on this page reaches the pages on a site whose environment is not production
(`WP_ENVIRONMENT_TYPE` local, development or staging), nor for a logged-in user who can edit posts, so the site's own
staff never count as visitors. A consent plugin holds it back with the `devbase/tracking/enabled` filter (it receives
`analytics` or `scripts`, and why the theme said no), and a child theme can use the same filter to track staging on purpose.

### Cache

**Off until "Enable cache integration" is on.** Off, the theme sends no caching header, clears nothing and never
calls Cloudflare. Leave it off on a site where a cache plugin already does all of this.

**The host's cache.** The theme does not cache pages itself: the host does. It detects the host's own cache through
the code the host loads into WordPress (LiteSpeed, SiteGround, WP Engine, Kinsta, Cloudways/Breeze, Pantheon, Nginx
Helper, and the WP Rocket, W3 Total Cache, WP Super Cache and LiteSpeed Cache plugins) and clears it when something
changes every page at once: a settings page saved (a child's too), menus, widgets or the Customizer, an update
installed, a new brand credit. Each can be unticked. Post edits are left to the host, which clears those pages itself.
"Check the home page's cache headers" loads the home page twice and shows whether the second load came from a cache.
A child adds a host with `devbase/cache/hosts`.

**Never cache these paths.** A repeater of paths ("Starts with" or "Exactly"). Those pages are sent with
`nocache_headers()`, `DONOTCACHEPAGE` and LiteSpeed's no-cache header, which every host cache, cache plugin and
Cloudflare obey.

![Cache, Cloudflare tab](docs/screenshots/cache-cloudflare.jpg)

**Cloudflare.** A zone ID and an API token limited to the zone, with Zone Read, Cache Purge and (for page caching)
Cache Rules Edit. The token is a secret like the SMTP password; both values can instead be set in wp-config.php as
`DEVBASE_CLOUDFLARE_ZONE_ID` and `DEVBASE_CLOUDFLARE_API_TOKEN`, which locks the fields. "Test connection" checks the
token, that the zone is this site's domain, and that the token may clear the cache. Cloudflare is cleared:

- **on the changes above:** all of this site's pages, by their cache tag (below). Never the zone's images, CSS and
  JavaScript, and never another site on the same domain;
- **when a post or page changes** (published, edited, unpublished, trashed, a comment approved): only the pages that
  show it (the post, the home and blog pages, its archive, category, tag and author pages, the feed; filter
  `devbase/cache/post_urls`), or all of the site's pages, or nothing, as chosen. Only http(s) URLs on the site's own
host are sent: Cloudflare refuses a whole call over one bad URL.

All of a request's changes go in one clear at the end of the request (100 URLs per call; past 300, all the site's
pages). A failure never stops the save: it shows on the Status tab and the site's pages are cleared again five minutes
later.

**Letting Cloudflare cache pages.** Cloudflare does not cache HTML on its own. With "Let Cloudflare cache pages" on,
each public page is sent with `Cache-Control: public, max-age=0, s-maxage=N` (N from "Keep pages for", four hours by
default) and `Cache-Tag: devbase-pages-{host}` (what a full clear clears; Cloudflare removes it before the visitor), and "Create or update the cache rule" adds one rule to the zone's Cache Rules that makes this site's pages
eligible with edge TTL `bypass_by_default`: Cloudflare keeps a page only when it carries that header. So the theme
decides page by page, and switching page caching (or the integration) off stops it at once, even with the rule left
in place. Never cached: logged-in visitors, previews, password-protected pages, searches, 404s, anything but GET, and
visitors with a comment, password or WooCommerce cart cookie. The rule skips wp-admin, the login page, the REST API
and those cookies too. The theme finds its rule again by its `ref`, so pressing the button again updates it, and other
rules in the zone are never touched. "Remove the cache rule" takes it out.

**Template cache.** Compiled Twig templates are kept in `wp-content/cache/devbase-twig` (with an `.htaccess` that
denies web access) instead of being compiled on every page. Twig recompiles an edited template by itself, and an
update empties the folder. If the folder cannot be written, the theme keeps compiling as before.

**Status.** The last clear, its result per cache, the last error, and a warning when a cache plugin could clash
(another plugin talking to Cloudflare, or another page cache while Cloudflare caches pages). It also shows whether the site
has an object cache (Redis, Memcached), named from the host's or plugin's `object-cache.php`. The theme only reports
it: it never installs one, and only "Clear all caches now" empties it. The health report sent
to Brand Relay gains a `cache` field while the integration is on.

### Form destinations

![Form Destinations](docs/screenshots/form-destinations.jpg)

One repeater where each row is a self-contained destination (email or
webhook) plus the forms it applies to. An **Email** destination sends the way the
[Email](#email) section sends, SMTP or the Email API.

### Submissions

**Forms > Submissions** lists what visitors sent, newest first: filter by form, by
"needs attention" (failed, retrying or nobody notified), or search the submitted text.
One submission shows its fields, each destination's delivery log and how often it was
tried, and a **Resend** button (see [Building a form](#building-a-form)). Old submissions
are deleted by the **Retention Policy** (Miscellaneous): rules of "delete after" a period,
each applying to the forms it names, with a **Run Purge Now** button.

### MCP access

**Miscellaneous > MCP Access.**

![Miscellaneous, MCP Access tab](docs/screenshots/mcp-access.jpg)

**Opt-in, always.** Nothing is readable or writable through MCP until an
admin explicitly ticks it here. A newly registered post type starts fully
locked down. **Allow Media Uploads** is a separate switch, off by default.

**Never, whatever is ticked:** the Licence, SMTP, Security, Form Destinations
and Tracking pages. The first four hold secrets or decide where updates and
submissions go; Tracking holds scripts that are printed on every page, so
writing it is running code in every visitor's browser.

**Building pages from blocks.** An MCP client can see and use the blocks the
active child theme registers, without the parent knowing any of them:

| Ability | What it does |
| --- | --- |
| `devbase/get-site-guide` | The site owner's **Instructions for AI Assistants** (who the site is for, the tone, how pages are built), with the site's name, address and language. The other tools tell a client to read it first. |
| `devbase/list-blocks` | The blocks the editor allows (name, title, description, category), and whether each can be written. |
| `devbase/get-block-schema` | One block's fields: type, required, default, choices, sub-fields, and the shape of the value (an image takes an attachment ID). |
| `devbase/create-post`, `update-post` | Accept `blocks` instead of `content`: the page's whole content, in order. |
| `devbase/get-post` | Says whether a page is `built_from_blocks` and lists its `blocks` in the same shape. |
| `devbase/upload-media` | Adds a file (public URL or base64) to the media library and returns its ID. Off until switched on. |

```json
{ "post_type": "page", "title": "About", "blocks": [
  { "block": "acf/page-hero", "fields": { "title": "About us", "image": 77 } },
  { "block": "acf/item-list", "fields": { "layout": "steps", "items": [ { "title": "Research" } ] } }
] }
```

- **The AI knows only what the site tells it.** Block descriptions (`block.json`)
  and field instructions are what a client reads to choose a block and fill it,
  so a child theme should say in each description when to use the block and
  where it goes, and give every non-obvious field an instruction with a rough
  length. The **Instructions for AI Assistants** field (MCP Access tab) holds
  the rest: who the site is for, its tone, and its page-structure rules. An MCP
  client can read it but never change it.
- **Only what the editor allows.** The block list is the editor's own
  allow-list (`allowed_block_types_all`), so a child that limits the inserter
  limits MCP the same way.
- **ACF blocks only, for writing.** Their content is their field values, which
  the theme turns into the markup the editor would save, using Secure Custom
  Fields' own save logic (so repeaters and groups are stored exactly as the
  editor stores them). Other blocks are listed and read back as markup, never
  written.
- **Strict.** An unknown block, an unknown field or sub-field at any depth, a
  value that isn't one of a select's choices, a repeater that isn't a list, or
  an image that isn't in the media library is refused with the exact place
  (`blocks[1].fields.items[0].titel`), and nothing is saved. A field left out
  renders with its default.
- **Round trip.** What `get-post` returns can be edited and sent back to
  `update-post`. Content written this way comes back identical; a page saved
  in the editor renders the same after a round trip (checked on every OCWOF
  page), though SCF may store a default it filled in, or drop a reference the
  editor left without a value.
- **Everything changed is recorded.** Every change made through an ability (ours or a plugin's, whatever called it) is
  kept for 90 days, the last 200: which ability, which user, which application password, on what, and for an options
  page the values its fields had before. The last 20 are under MCP Access > MCP Activity. A refused call changed
  nothing and leaves no entry; reading leaves none either.

### Credit

**Theme Settings > Miscellaneous > Credit** takes one setting, the brand's
public address in [Brand Relay](https://github.com/momardia54/brand-relay), for example
`https://relay.example.com/v1/brand/yourbrand`. The theme downloads the brand's
public details, keeps a local copy, and builds the credit ("Designed by
*Brand*") from that copy.

- **When it downloads:** when the setting is saved, shortly after it is first
  set, and then once a day through WP-Cron. Brand Relay's own `ttl` is
  respected as a minimum gap between automatic downloads (never less than 15
  minutes, never more than a day). Clearing the address stops it.
- **Nothing is shown in the admin about it.** The tab has the one field and no
  status or preview.
- **Rendering never waits on the network.** Pages read the saved copy only. If
  Brand Relay is slow or down, nothing changes on the site.
- **Fails soft.** A failed or unexpected download keeps the last good copy and
  is written to the PHP error log. If there has never been a good copy, no
  credit is shown. A brand marked `show: false` shows none and replaces the old copy; an `unavailable` answer is treated as a failure and keeps the last good copy.
- **Only public data, and only named fields.** The address is fetched with no
  key. The saved copy is built from an allowlist (message, link text, link
  address, `rel`, brand name and address, logo address and alt text), each
  value validated and limited to `http(s)` addresses and sensible lengths. The
  response is never stored whole, so `params`, `rules`, `embed` and anything
  Brand Relay adds later are dropped, and a private value can never end up in
  the copy. Remote HTML and CSS are never printed: the markup is built here
  from the plain fields, so a compromised Brand Relay account can't inject
  markup into client sites.
- **A changed address drops the old copy** immediately; the credit of the brand
  you moved away from is never shown for the new one.

**Keeping it out of a client's admin.** Define the address in code instead of
typing it, in `wp-config.php` or the child theme:

```php
define( 'DEVBASE_CREDIT_BRAND_URL', 'https://relay.example.com/v1/brand/yourbrand' );
```

The constant wins over the field, and while it is defined the whole Credit tab
is removed from Theme Settings > Miscellaneous. The credit still downloads and
still shows on the site; only its settings are hidden. (`devbase/credit/hide_settings`
overrides the hiding.)

In a template:

```php
<?= devbase_credit_html() ?>   // 'Designed by <a href="…">Brand</a>', escaped; '' when none
```

```php
$credit = devbase_credit();    // array|null, from the saved copy only
// [ 'message' => 'Designed by',
//   'link'    => [ 'text', 'url', 'rel', 'follow' ],
//   'brand'   => [ 'name', 'url' ],
//   'logo'    => [ 'url', 'alt' ] | null,
//   'fetched_at' => 1767225600 ]
```

`devbase_credit_html()` prints the same markup as Brand Relay's own reference
snippets: the message, a space, then a plain direct link. A followed link has no
`rel`; an unfollowed one carries `rel="nofollow"`. There is no `target`, so
opening in a new tab is left to the theme. The `devbase/credit` filter can adjust the array.

It deliberately does **not** print Brand Relay's `embed` HTML/CSS, which the
reference snippets do; see the allowlist note above for why.
The site's language is sent as `?lang=` so a multilingual brand answers in it.

### Guide

![The Guide, Theme features tab](docs/screenshots/guide.jpg)

**Theme Settings > Help > Guide** is the site's manual, in the admin where editors already are. It ships and updates
with the themes, so it always describes the site as it is, nobody can delete it by accident, and none of it is public.
**Download PDF** (with two tabs, **PDF of this tab** and **PDF of the whole guide**, `?tab=all`) opens the browser's print dialog (choose *Save as PDF*) once every screenshot has loaded. The PDF has a cover with the contents, one chapter per page, page numbers, and only the reader's chapters. A Dashboard box links to the guide (`devbase/guide/dashboard` false removes it).

It has two tabs:

| Tab | Written by | What is in it |
|---|---|---|
| **This site** | the child theme | the site's own pages and content (its post types, its shop). Shown only when the child adds a chapter, and then opened first. |
| **Theme features** | this theme | Theme Settings, images, SEO, forms and submissions, email, spam protection, tracking, cache, retention and system status, AI access (MCP), updates and backups, troubleshooting. The same on every site. |

- **Each reader sees their chapters.** The guide opens for anyone who can edit posts (`devbase/guide/capability`). Chapters
  about administrator settings need `manage_options`, so an Editor gets Theme Settings, images, SEO and troubleshooting.
  A chapter about a feature that is off is left out (SEO while The SEO Framework is off; forms without the form types).
- **Screenshots are annotated**: numbered red markers and labels on the real screens, in `assets/guide/` (1440 px wide,
  JPEG, no admin bar, no personal data). A missing picture is simply left out.
- **No service names.** Like the rest of the client-facing admin, the guide never names the update or management
  service; a test checks it.
- **Translations** go chapter by chapter: `views/devbase-guide/theme/fr_FR/email.twig` replaces `email.twig` for a
  reader whose admin language is French, and any chapter without one stays in English.

Adding a child theme's chapters: see [Adding to the Guide](#adding-to-the-guide).

### Hidden tabs

On **Theme Settings > Miscellaneous**, the **Credit** and **Management** tabs are
out of sight, so a client doesn't see them. On that page:

| Press | What it does |
|---|---|
| **L** twice quickly, or **R** twice quickly | shows both tabs |
| **C** twice quickly | hides both tabs |

The two presses must be within 400 ms. The keys are ignored while the cursor is
in a text field, so typing never triggers them. The tabs are hidden again on
every page load, and if a hidden tab was the one open, the page moves to the
first tab.

This only keeps the tabs out of sight; it is not a lock. Their fields stay in the
form, so saving the page keeps their values, and an administrator who knows the
keys or reads the page source can reach them. The code is
`inc/theme-settings/miscellaneous/hidden-tabs.js`, and the CSS that hides the tabs
from the start is in `inc/theme-settings/miscellaneous/settings.php`.

### Management switches

The hidden **Management** tab keeps the admin tidy for a client:

| Switch | Default | When on |
|---|---|---|
| **Lock remote setup** | on | hides the Licence page's Remote setup tab |
| **Hide WPvivid Backup** | on | hides WPvivid from the admin menu, the admin bar, the Plugins list and its notices; backups keep working |
| **Hide Secure Custom Fields** | on | hides and closes the Custom Fields menu and its screens, so nobody changes the site's structure by accident |
| **Hide Registered Forms**, **Hide Form Data** | off | leaves those sections out of Theme Settings; forms keep working and submissions are still stored and sent |
| **Allow Make available now** | off | shows a button on the Licence status tab beside a release waiting for its staged rollout: it skips the wait on this site, and the update then appears on Dashboard > Updates like any other |

Hidden is not blocked: each screen still opens by its address.

## The front end

This theme ships exactly one template — a branded placeholder, so a fresh
install shows something intentional rather than a blank page.

![Front end placeholder](docs/screenshots/front-end.jpg)

Real templates are the child theme's job, since they are the part every
project replaces. Timber resolves templates child-first, so a child's
`views/index.twig` takes over automatically.

## Extending it from a child theme

A child theme adds what it needs and inherits the rest. It never copies or
forks parent code.

```php
// Keep the blog on this client's site.
add_filter( 'devbase/admin_menu/hidden_items', function ( $items ) {
    return array_diff( $items, array( 'edit.php', 'edit-comments.php' ) );
} );

// This client's forms.
add_filter( 'devbase/forms/registered_forms', function ( $forms ) {
    $forms[] = array( 'name' => 'contact_form', 'label' => 'Contact Form' );
    return $forms;
} );
```

### Adding to the Guide

A child theme's chapters go on the Guide's **This site** tab. Each is a Twig template in the child's `views/`
(or a `render` callable), and its screenshots go in the child's `assets/guide/`:

```php
add_filter( 'devbase/guide/chapters', function ( $chapters ) {
    $chapters['news'] = array(
        'title'    => 'News articles',
        'icon'     => 'dashicons-megaphone',
        'template' => 'guide/chapters/news.twig',    // in the child's views/
        // Optional: 'tab' (default 'site'), 'capability' (default edit_posts),
        // 'when' (a callable; false leaves it out), 'after' (another chapter's id).
    );
    return $chapters;
} );

// Links the chapters use as {{ go.news }}, merged into the parent's own.
add_filter( 'devbase/guide/context', function ( $context ) {
    $context['go']['news'] = admin_url( 'edit.php?post_type=news' );
    return $context;
} );
```

In a chapter, `{{ shot( 'news-edit', 'Caption' ) }}` prints `assets/guide/news-edit.jpg` (or .png, .webp) from the
child, else from this theme, or nothing when neither has it. The classes `guide-steps`, `guide-list`, `guide-table`,
`guide-tip` and `guide-warn` style numbered steps, lists, tables and callouts. `devbase_guide_url( 'news' )` links to a
chapter from anywhere in the admin; `devbase/guide/tabs` renames or adds tabs. Keep the child's own templates out of
`views/devbase-guide/`, which is this theme's.

### Turning on the shop

WooCommerce is built in but **off** until a child theme asks for it, so a site
that isn't a shop is unchanged. It is a filter, registered at the top level of the
child's `functions.php` (or a file it requires): child code loads before the
parent, so never call a `devbase_*` function there.

```php
// A shop: install, activate and keep WooCommerce (ships with the theme).
add_filter( 'devbase/required_plugins', function ( $plugins ) {
    $plugins[] = 'woocommerce';
    return $plugins;
} );
```

| Filter | Purpose |
| --- | --- |
| `devbase/required_plugins` | Slugs of bundled plugins this site needs (`woocommerce`). Required means installed, activated and locked against WordPress changes. Details: `inc/bundled-plugins/AGENT.md`. |

### Images

Every site keeps its images light without anyone thinking about it. Two layers do it, and
neither touches the other's code:

| Layer | Where | What it does |
| --- | --- | --- |
| **Resize** | Admin Site Enhancements' *Image Upload Control*, switched on in `inc/dependencies/ase/ase-settings.php` | A new upload larger than 1600 × 1600 px is resized down, and a BMP or a PNG without transparency becomes a JPG. The file as uploaded is not kept. |
| **WebP** | `inc/media/image-optimization.php` | WordPress writes the image as WebP at quality 75: the full size and every generated size, which are the files pages serve. Only WordPress's own filters are used, so an ASE update cannot break it. |

What an upload of `photo.jpg` leaves in `uploads/`:

| File | What it is |
| --- | --- |
| `photo.jpg` | the upload, after the resize. Kept as the attachment's `original_image`: `wp_get_original_image_url( $id )` returns it |
| `photo.webp` | the full size: what `wp_get_attachment_url()` and "Full Size" return |
| `photo-300x225.webp`, … | the generated sizes |

The attachment's `post_mime_type` stays `image/jpeg`; only the files are WebP. If the
server's image library cannot write WebP, the WebP step is skipped and nothing breaks.

**Opting one image out.** End the file name in `-nr` (`diagram-nr.png`): it stays as
uploaded, no resize and no WebP. The names WordPress derives from it count too
(`diagram-nr-1.png`, `-scaled`, `-rotated`), but ASE's own check does not know the `-1`
form and still resizes it.

**Existing images** do not change. To convert a site's library, take a backup, then run
`wp media regenerate --yes` in the site's folder (`--only-missing` skips everything,
since the old sizes exist).

**Emails** cannot rely on WebP (Outlook shows nothing). For an email picture use
`wp_get_original_image_url( $id )`, never the attachment URL or a size.

**From a child theme:**

```php
// Keep JPEG and PNG as they are.
add_filter( 'devbase/image_webp', '__return_false' );

// Another quality (1-100) for JPEG and WebP.
add_filter( 'devbase/image_quality', fn () => 82 );

// A different resize limit, even where a site already saved one (see ASE settings above).
add_filter( 'devbase/ase/enforced', function ( $enforced ) {
    $enforced['image_max_width']  = 2400;
    $enforced['image_max_height'] = 2400;
    return $enforced;
} );
```

The ASE numbers are defaults: they fill a gap only, so a site that already saved its own
value keeps it. Tests: `tests/Test_Image_Optimization.php` and `tests/Test_ASE_Overrides.php`.

### Building a form

A form is its fields, its rules and its words; the theme does the rest. In the
template, one call prints the hidden fields (the AJAX action, a per-form nonce,
a honeypot and the active CAPTCHA) and loads the shared script,
`assets/js/forms.js`, which sends any `<form data-devbase-form>` and shows the
answer:

```twig
<form data-devbase-form method="post" action="{{ function('admin_url', 'admin-ajax.php') }}" novalidate data-failure="Something went wrong.">
    {{ function('devbase_form_fields', 'contact_form', { action: 'my_contact' })|raw }}
    <input name="email" type="email" required data-error="Enter a valid email address.">
    <span data-error-for="email"></span>
    <p data-form-message hidden></p>
    <button type="submit">Send</button>
    <template data-form-success>Thank you, {name}.</template>
</form>
```

The browser checks each field's own rules (`required`, `type`, `minlength`...)
before sending, and shows its `data-error`. On success the form is replaced by
its `<template data-form-success>`, with `{name}`-style placeholders filled from
the reply. The handler is one call:

```php
add_action( 'wp_ajax_nopriv_my_contact', 'my_contact' );
add_action( 'wp_ajax_my_contact', 'my_contact' );

function my_contact() {
    devbase_form_send( 'contact_form', array(
        'fields'   => array( 'name' => 'Name', 'email' => array( 'label' => 'Email', 'sanitize' => 'sanitize_email' ) ),
        'validate' => function ( $values ) {
            return is_email( $values['email'] ) ? array() : array( 'email' => 'Enter a valid email address.' );
        },
        'success'  => function ( $values ) { return array( 'name' => strtok( $values['name'], ' ' ) ); },
    ) );
}
```

It refuses, in order: a filled honeypot (answered as a success, nothing
stored), more than 5 requests in 10 minutes from one visitor to one form (429),
a missing or wrong nonce (403), the rules in `validate` (422, every failing
field), and a CAPTCHA token the provider rejects (403). Only then is the
submission stored and sent to its destinations. Validation comes before the
CAPTCHA so a typo does not spend the visitor's one-time token.
`devbase_form_log_submission()` remains for a form with its own handler, and
applies the same rate limit, nonce and CAPTCHA.

**The honeypot** is a hidden field named `devbase_ref`, a name no browser or
password manager fills in by itself. What it discards is answered as a success,
so it is counted, per form, on Miscellaneous > System Status > Spam Trap: a form
whose visitors say their message never arrived is checked there. A form that
prints its own honeypot passes its name as `'honeypot'`.

**Sending.** Where the server runs PHP-FPM the visitor gets their answer first
and the destinations are called afterwards, so a slow mail server or webhook
never holds the form. A destination that fails is tried twice more (after 5 and
after 30 minutes), alone: one that already received the submission is not sent
it again. The submission's screen shows each destination's outcome and how often
it was tried.

**The email.** One template for every form (`inc/forms/dispatch/email.php`): the site's logo or name, the form's title with
who sent it and when, a table with a row per field in alternating colours, and buttons to reply and to open the submission.
The subject is `New submission: Contact Form (Jane Doe)`. On a shop, the logo and colour are the ones set for WooCommerce's
emails; anywhere, a child theme gives its own (any of the four keys):

```php
add_filter( 'devbase/forms/email_brand', function ( $brand ) {
    $brand['logo']  = get_stylesheet_directory_uri() . '/assets/images/logo.png'; // PNG, JPG or GIF
    $brand['color'] = '#7a3ba8';
    return $brand; // also 'name' and 'footer' (plain text)
} );
```

**Replying and resending.** An email notification's Reply-To is the person who filled in the form (the field named
`email`, else the first field whose name contains "email", when it holds a valid address), so pressing Reply answers
them. A submission's screen has a **Resend** button for administrators: it sends the submission again to every
destination that applies to its form, from the start, for a notification that went to spam or a destination fixed
after its tries ran out.

#### Files

A file field is one more entry in `fields`. Write its settings once and give them to both the template and the handler:

```php
const MY_PHOTOS = array(
    'label'     => 'Photos',
    'type'      => 'file',
    'accept'    => 'images',  // 'images', 'documents', an extension such as 'pdf', or a list of these
    'max_files' => 5,         // default 1
    'max_size'  => 10,        // MB per file (default 10), never above the server's own limit
    'required'  => false,
    'shrink'    => 2400,      // photos longer than this many pixels are made smaller in the browser; 0 = never
);

// in the handler: 'fields' => array( 'email' => ..., 'photos' => MY_PHOTOS )
// in the template: devbase_form_file_input( 'photos', MY_PHOTOS, array( 'id' => 'photos' ) )
```

The input is printed by `devbase_form_file_input()`; put a `<p data-error-for="photos"></p>` near it. The shared script lists
what was chosen after the input, in `<ul class="devbase-files">` (`__item`, `__image`, `__name`, `__remove`), with no style of
its own. To take files only in some cases, leave the field out of `fields` in the others: files for a field the form does not
list are ignored. In `validate`, the field's value is the list of file names.

**What a destination receives.** An email has a **View file** button per file. A webhook has, always as arrays:

```json
"photos": {
  "aria_label": "Photos",
  "value": [ "https://site.com/...signed-link" ],
  "files": [ { "name": "kim.jpg", "type": "image/jpeg", "size": 842113, "url": "https://site.com/...signed-link" } ]
}
```

The links open without logging in for 30 days (filter `devbase/forms/file_link_days`), so a receiver downloads the files when the
webhook arrives. They also stop working if the salts in `wp-config.php` change. **Resend** makes new ones.

**Where files are.** In `uploads/devbase-form-files/`, closed to the web and under names no link shows, never in the Media
Library. They are deleted with their submission. A backup of uploads contains them.

**What is accepted.** Images (JPG, PNG, WebP, GIF), documents (PDF, Word, Excel, PowerPoint, OpenDocument, RTF, TXT, CSV), and by
extension `mp3`, `m4a`, `wav`, `mp4`, `mov`, `zip`. Each file's content must match its type. Files are not scanned for viruses:
treat a document from a stranger as you would one in an email. The place and phone are removed from photos, not from PDF or
Office files. An iPhone converts its HEIC photos to JPEG by itself when it sends them.

**Personal data.** Form submissions are part of WordPress's own Tools > Export Personal Data and Erase Personal Data.
A submission belongs to an address when one of its values is that address (without regard to case); erasing deletes
the submission and its files.

| Filter | Purpose |
| --- | --- |
| `devbase/ase/defaults` | Adjust an admin-hardening default. Fills gaps only — a value the site has already saved wins. |
| `devbase/ase/enforced` | Adjust it authoritatively. Reasserted on every admin page load. |
| `devbase/forms/registered_forms` | Register this site's forms. |
| `devbase/forms/rate_limit` | Change a form's limit (`max` requests per `window` seconds; `max` 0 turns it off). Default 5 per 10 minutes. |
| `devbase/forms/client_ip` | Return the real visitor address when the site sits behind a proxy or CDN (otherwise every visitor shares the proxy's limit). |
| `devbase/forms/honeypot_name` | The honeypot field's name (default `devbase_ref`). |
| `devbase/forms/dispatch_max_attempts` | How many times in all a destination is tried (default 3). |
| `devbase/forms/dispatch_retry_delay` | Seconds before the next try (default 300, then 1800). |
| `devbase/forms/defer_dispatch` | Whether destinations are called after the visitor's answer (default: where PHP-FPM allows it). |
| `devbase/forms/retention_batch`, `devbase/forms/retention_budget` | Submissions deleted per query (200) and seconds one purge may run (20). |
| `devbase/forms/email_brand` | The `name`, `logo`, `color` (`#rrggbb`) and `footer` of a form's email notifications. |
| `devbase/forms/reply_to` | The Reply-To address of a form's email notifications (default: the submitter's; `''` for none). |
| `devbase/smtp/timeout` | Seconds to wait for the SMTP server (default 15; PHPMailer's own is 300). |
| `devbase/tracking/enabled` | Whether tracking is printed on this page (`$enabled, $kind, $reason`). For a consent plugin. |
| `devbase/abilities/audit_records` | Whether a call to an ability is recorded in the MCP activity log. |
| `devbase/backup/disk_needed` | Bytes free that a backup needs to start (default 1.5 × the last backup + 100 MiB). |
| `devbase/updates/rollout_window` | Seconds over which sites spread a new release (default 6 hours; 0 installs at once). |
| `devbase/updates/release_urgent` | Whether a release skips the staged rollout (default: it carries Warden's `urgent` label). |
| `devbase/updates/rollback_enabled` | `false` turns off the health check and rollback after a theme update. |
| `devbase/maintenance/spawn_cron` | `false` stops a Brand Relay ping from starting WordPress's scheduled tasks. |
| `devbase/maintenance/sync_plugins_on_ping` | `false` stops a ping from applying a pending bundled-plugin change. |
| `devbase/admin_menu/hidden_items` | Change which admin menu items are hidden. |
| `devbase/security/login_min_score` | The lowest reCAPTCHA score that may log in (default 0.3, or the Minimum Score if lower). |
| `devbase/public_exposure/users` | `true` lets visitors read users through the REST API again (off by default). |
| `devbase/public_exposure/feed_authors` | `true` puts the authors' names back in the RSS and Atom feeds (by default each item names the site). |
| `devbase/public_exposure/pingbacks` | `true` brings XML-RPC pingbacks back (off by default; XML-RPC itself is always left on). |
| `devbase/updates/tracks` | Override update track detection (rarely needed). |
| `devbase/consent/stylesheet_url` | Reserved for consent integrations. |

**One rule.** WordPress loads a child's `functions.php` *before* the
parent's, so no parent function exists yet while it runs. Register filters
at the top level — they only store a callable. Never *call* a `devbase_*`
function there, and never guard one with `function_exists()`: it will be
false, the code will silently do nothing, and the cause is not obvious.

### Provisioning from Brand Relay

Licences are delivered by [Brand Relay](https://github.com/momardia54/brand-relay), so a licence can be
issued, replaced or fixed from a distance without opening the site, and a
removed or altered key is restored on the next sync. Warden remains the
authority: it still validates every key and binds it to the domain. Brand
Relay only carries the values.

**One name per value.** Each is a *site* param in Brand Relay (never a brand
param, which is public) named exactly like the field it fills:

| Param | Fills | Behaviour |
|---|---|---|
| `warden_licence_key` | Licence Key | always brought back in line |
| `warden_base_url` | Warden URL | always brought back in line; `https` only |
| `warden_public_key` | Warden Public Key | always brought back in line; must be a base64 Ed25519 key |

All three can be changed from Brand Relay, so no one has to touch a site to move
it to another Warden or signing key. That includes where theme code is downloaded
from and which signature is trusted, so protect the Brand Relay account
accordingly. A value set in code (`DEVBASE_WARDEN_URL`,
`DEVBASE_WARDEN_PUBLIC_KEY`, `inc/updates/pinned-keys.php`) wins and cannot be
changed remotely. A value that was sent but not applied (invalid, or set in code)
is listed in `refused` in the ping's answer. An empty or missing param means "no
change", never "clear": revoke a licence in Warden.

The Brand Relay URL and site key are entered by hand on the Licence page's Remote
setup tab; a sync never changes them.

To change a Warden signing key, change `warden_public_key` when the new Warden
starts signing: the site trusts one key at a time.

**When it syncs:** only when asked. There is no schedule. A sync runs on a
ping (below), when an administrator saves the Licence page, and on **Check for
Updates Now**. A value changed or removed on the site is therefore restored by
the next ping, not before, so ping the site whenever a licence is changed in
Brand Relay. If Brand
Relay cannot be reached the current values stay, and the Status tab shows
the last error.

**Baking it in.** The Brand Relay URL and site key are what a sync needs, so a
sync cannot restore them. To keep a site's users from clearing them, set them
in code instead of the fields; a constant wins over its field, and the field
then shows locked:

```php
define( 'DEVBASE_RELAY_URL',      'https://relay.example.com' );
define( 'DEVBASE_RELAY_SITE_KEY', 'brs_...' );
```

in `wp-config.php` or the site's child theme. Anyone with file access can still
remove them; this stops the admin screen, not a determined developer.

#### The ping endpoint

```
POST /wp-json/devbase/v1/sync
X-Relay-Timestamp: 1767225600
X-Relay-Nonce:     7f3c9a1e5b2d4c8e
Origin:            https://relay.example.com
X-Relay-Signature: <hex>
```

A ping carries **no licence data**. It only tells the site to pull from the
configured Brand Relay, so a forged or replayed ping can cause one
rate-limited fetch and nothing else. The route exists only when both the
Brand Relay URL and the site key are set.

**Only the configured Brand Relay may ping.** The `Origin` header must equal
the Brand Relay URL's origin (`scheme://host[:port]`, compared without regard
to case or a trailing slash); a missing or different origin is refused with
`401`. The origin is part of the signed string, so a signature cannot be
reused under another origin. Note that a header is a claim a server-to-server
caller can write; the signature is what proves the caller holds the site key.
The origin rule stops a pinger set up for a different Brand Relay from being
accepted by mistake.

**Rate limits.** Two, because they protect different things. Every request to
the route counts against its IP, signed or not, at 10 a minute (adjustable with
the `devbase/relay/ping_limit` filter); this is checked first, so a flood of
forged requests is cut off before any signature work. Separately, a valid ping
can trigger at most one sync every 30 seconds, which protects the outbound call
to Brand Relay. Behind a proxy or CDN the IP is the proxy's, so the first limit
is shared by everything behind it.

- `X-Relay-Timestamp`: Unix seconds; refused if more than 5 minutes from the
  site's clock.
- `X-Relay-Nonce`: 16–64 characters of `A-Z a-z 0-9 _ -`, single use.
- `Origin`: the Brand Relay's origin, exactly as configured on the site.
- `X-Relay-Signature`: lowercase hex HMAC-SHA256 of
  `{timestamp}.{nonce}.{origin}.{body}` (the origin lowercased without a
  trailing slash; the raw request body, empty is fine) under the **ping secret**,
  which is `HMAC-SHA256("devbase-relay-ping", site key)` as hex. There is no
  second secret to provision: whoever holds the site key can derive it.

| Status | Meaning |
|---|---|
| `200` | Verified. Body `{ "ok": true, "error": "", "changed": ["warden_licence_key"] }` (names only, never values). `ok: false` with an `error` when Brand Relay could not be read. |
| `401` | Wrong or missing `Origin`, bad signature, stale timestamp, malformed headers or a reused nonce. |
| `404` | Not wired to Brand Relay (no URL or site key). |
| `429` | Too many requests from this IP (more than 10 a minute, valid or not), or a sync already ran in the last 30 seconds. |

**The body.** A ping may carry a JSON body, covered by the signature, naming what the site should do:
`{ "run": ["settings", "health", "events", "backup", "uptime"] }`. An empty body, or no `run`, means `settings` (the sync above).
Names the site does not know are ignored. The answer adds `ran`, one result per name: `ok`, `sent`, `not_in_plan`, `skipped`
or `error`. See `inc/maintenance/AGENT.md`.

Signing, in PHP:

```php
$secret = hash_hmac( 'sha256', 'devbase-relay-ping', $site_key );
$ts     = (string) time();
$nonce  = bin2hex( random_bytes( 12 ) );
$origin = 'https://relay.example.com';
$sig    = hash_hmac( 'sha256', "$ts.$nonce.$origin.", $secret ); // empty body

// POST https://client-site.org/wp-json/devbase/v1/sync with the four headers.
```

Or from a shell:

```bash
SECRET=$(printf 'devbase-relay-ping' | openssl dgst -sha256 -hmac "$SITE_KEY" -hex | awk '{print $NF}')
TS=$(date +%s); NONCE=$(openssl rand -hex 12); ORIGIN=https://relay.example.com
SIG=$(printf '%s.%s.%s.' "$TS" "$NONCE" "$ORIGIN" | openssl dgst -sha256 -hmac "$SECRET" -hex | awk '{print $NF}')
curl -X POST https://client-site.org/wp-json/devbase/v1/sync \
  -H "Origin: $ORIGIN" -H "X-Relay-Timestamp: $TS" -H "X-Relay-Nonce: $NONCE" -H "X-Relay-Signature: $SIG"
```

## Updates

Both themes keep themselves current — on a client site nobody needs to do
anything.

**Bundled dependencies** (Secure Custom Fields, Admin Site Enhancements, The SEO Framework, MCP
Adapter, Timber, Twig) change **only in a theme release**. A site never
updates them itself, so it always runs exactly the versions the release
shipped and the test suite passed with, and a theme update can never move a
plugin backwards. (Until 1.7.0 sites also updated SCF, ASE and the MCP
Adapter daily on their own; a release carrying an older copy then downgraded
them on install. That check is gone, and 1.7.0 clears it from older sites.)

You are told when an update is due:

- **Dependabot** (`.github/dependabot.yml`) opens a pull request, checked
  daily, when SCF, ASE, Timber, Twig or their Symfony dependencies have a new
  version (grouped into one). It edits only `composer.json` and
  `composer.lock`, while a release ships the committed `vendor/`. A workflow
  (`.github/workflows/dependabot-vendor.yml`) closes that gap on the pull
  request itself: it runs `composer install`, commits the updated `vendor/` to
  the PR branch as `github-actions[bot]`, and starts the **Tests** workflow on
  it again. So **a Dependabot pull request is ready to merge once its checks
  are green**, and its diff shows exactly what will ship. If the
  **Release-ready** check stays red, the sync did not run or failed: open its
  run under the Actions tab, or do it by hand:

  ```bash
  git checkout <the PR branch> && composer install && php tests/vendor/bin/phpunit
  git add vendor composer.lock && git commit && git push
  ```

  Until `vendor/` matches the lock, `bin/release.sh` refuses to release.

  Because the workflow pushes to the branch, Dependabot no longer updates that
  PR when a newer version appears (it never overwrites a branch someone else
  pushed to). Close it and a fresh one opens, or comment `@dependabot recreate`
  to rebuild it, which runs the sync again. It acts only on PRs authored by
  Dependabot from this repository, only when the root `composer.lock`
  changes, and runs Composer with scripts off.
- **The MCP Adapter** isn't on Packagist, so Dependabot can't see it. A daily
  workflow (`.github/workflows/mcp-adapter-release.yml`) opens an issue when
  a newer release exists; replace `vendor/mcp-adapter/` with it, test, release.
- For security fixes without waiting for the daily run, switch on
  **Dependabot security updates** in the repository's Settings > Code security.

**Skipping a version** you don't want to ship, until a newer one comes out:

- SCF, ASE, Timber, Twig: add it to `ignore` in `.github/dependabot.yml`
  (only that version; the next one is proposed as usual):

  ```yaml
      ignore:
        - dependency-name: "wp-plugin/secure-custom-fields"
          versions: ["6.9.8"]
  ```

- MCP Adapter: close its issue. No new issue opens for that version, only for
  a newer release.

Neither repeats daily: an open Dependabot pull request is updated in place,
not sent again, and an ignored version or closed issue never comes back.

**WooCommerce** is bundled differently: it is a real plugin, shipped as a zip in
`bundled-plugins/` and installed into `wp-content/plugins/` only on a site whose
child theme asks for it (`devbase/required_plugins` filter; off by default). The
child makes it a requirement: it is installed, activated and kept active, and
WordPress cannot update, deactivate or delete it. Only a theme release changes
it, and a release never downgrades it. Switching to a theme that doesn't need
it removes the files and leaves the shop's data. The version is pinned in
`bundled-plugins/composer.json`; `bin/bundle-plugins.sh` builds the zip, which is
committed (Warden ships what is committed).

The update lock holds only while the site's Warden licence is valid. When Warden says it
is not valid, or the site has no licence key, the theme stops managing WooCommerce: it
stays on the version it has, an administrator sees a notice, and the client can update it
from the Plugins screen if they choose (it still cannot be deactivated or deleted while the
child theme needs it). No licence means no maintenance from us.

**Site health** (needs Brand Relay 0.30.0+): when Brand Relay asks, a site tells it how it is doing: versions, updates waiting,
free disk, whether scheduled tasks run. It is a plan service, sent only while the site's plan includes it. Brand Relay is the
clock: its signed sync ping may carry a signed JSON body such as `{ "run": ["settings", "health"] }` naming what to run (an
empty body is the old ping, settings only); nothing runs on a website visit or on WP-Cron. The plan is pulled before anything is
sent, so nothing goes out in the blind. Details in `inc/maintenance/AGENT.md`.

**Every verified ping also does two things, whatever it names.** It applies a pending bundled-plugin change (a newer WooCommerce
or WPvivid that a theme release shipped), which otherwise waited for an administrator to open wp-admin. And it starts WordPress's
own scheduled tasks if any is due, by calling `wp-cron.php`, which works whether or not the host has `DISABLE_WP_CRON` set. Theme
auto-updates, the retention purge, a backup's retry and a failed form notification's retry all run there, so a site that Brand
Relay pings does not depend on visits for any of them. A site with no Brand Relay configured gets no ping and relies on WP-Cron
and admin visits, as before.

**Error tracking** (needs Brand Relay 0.30.0+): the same ping can name `events`. The site keeps its fatal errors and uncaught
exceptions, scrubbed (first line only, paths cut to `wp-content/...`, emails, tokens and query strings removed), and sends
them to Brand Relay in one batch when asked. It collects only while the site's plan includes error tracking. A fatal while a
plugin is still loading, before the theme, cannot be seen; that is a total outage, which Brand Relay's uptime check reports.

Theme Settings > Miscellaneous > System Status shows the bundled versions.

**The themes themselves** are delivered by [Warden](https://github.com/momardia54/Warden) — a self-hosted
licensing and release service, and a separate project. Each theme has its
own release track, so the parent and a client's child theme update
independently; one licence key covers both (see [Licence & updates](#licence--updates)).

The theme asks Warden what release is available for the version and domain
it reports, then hands the answer to WordPress's own `Theme_Upgrader`,
which does the downloading, swapping and rollback. That means the update
notice, the Dashboard → Updates screen, `wp theme update` and unattended
auto-updates all work exactly as they do for any other theme.

Three properties are worth knowing, since they decide how this behaves
when something goes wrong:

- **Every response is verified** with an Ed25519 signature over the raw
  body before any of it is trusted, and carries a nonce the response must
  echo. A response that fails either check is a transport error, never a
  verdict — it matters most because that response carries a download URL
  WordPress would install as the active theme.
- **Failure is soft.** On an outage the last verified answer stands, so a
  service problem cannot lock a site out or make a valid licence look
  invalid.
- **But bounded.** That cached answer stops authorising installs after
  seven days, so a response that can no longer be re-verified cannot keep
  approving updates indefinitely.

**Staged rollout.** A new release is not taken by every site at once. Each site waits its own share of a 6-hour
window, counted from when the release was published in Warden, so a bad release can be withdrawn there before most
sites have it. When its wait is over a site asks Warden again before installing, so a withdrawn release is not taken
from a cached answer, and it installs then rather than at WordPress's next twice-daily check. The Licence status tab
says when the site will install it. For a release that cannot wait, give it the **Urgent** label in Warden (0.7.0 and later); the Status tab shows a release's labels.

**Health check and rollback.** WordPress checks a plugin's update for a fatal error and puts the old version back;
it does nothing of the kind for a theme. For our two themes, the home page and the admin side
(`wp-admin/admin-ajax.php`) are loaded before the update and again after it. If the update broke either (a fatal
error that was not there before, or one in the theme's own files), the previous version is put back from the copy
WordPress itself keeps during an update, and that version is never offered to the site again; the next release is.
The update screen says so, administrators see a notice for a week, the Licence status tab says so, and the health
report carries it as `theme_rollbacks`. A check that cannot be made (a host that blocks the site calling itself)
never rolls back. The check runs in the code of the version being replaced, so it protects updates from 1.40.0
onwards, and the admin side from 1.41.0 onwards.

No licence key means no update checks for that theme — which is the right
state for a staging clone or a local copy.

### Backups

Needs Brand Relay 0.30.0+ (0.34.0 for its "Run now" buttons), and only while the site's plan includes backups. When
Brand Relay's signed ping names `backup`, the site starts a job: the bundled **WPvivid Backup** makes one archive of the
files (WordPress core included) and the database, kept on the site only and without touching WPvivid's own remote
storage, schedule or retention. The job sends it to Brand Relay in parts of 50 MiB streamed from the file (memory stays
flat, a 5 GB backup is fine), reports `last_backup_at` in the health report and deletes the local copy.

- **In steps.** It runs in time-limited steps over signed loopback requests, resumes after a failed part, and a job that
  stops moving for 90 seconds is moved on, not abandoned.
- **Disk first.** It starts only with 1.5 times the last backup plus 100 MiB free (`devbase/backup/disk_needed`), or
  fails saying so.
- **Restore is manual, on purpose.** Licence & Updates > **Backups** lists what Brand Relay holds for the site (also after
  a reinstall with the same site key) and **downloads** one back into WPvivid's folder, resumable and checksum-checked;
  the owner then presses Restore in WPvivid. Clients cannot start a backup from the site; Brand Relay's schedule does. A
  plan without backups shows a short message instead.
- **WPvivid is locked down** to what this flow uses while the plan includes backups. A WPvivid the client installed for
  themselves is left alone.

## Versioning

The `Version:` header in `style.css` is the single source of truth.
WordPress reads it, the updater reports it, and [Warden](https://github.com/momardia54/Warden) compares
against it to decide whether a release applies.

```bash
./bin/bump-version.sh patch    # 1.0.0 -> 1.0.1
./bin/bump-version.sh minor    # 1.0.0 -> 1.1.0
./bin/bump-version.sh 2.0.0    # explicit
```

A release built without bumping it reaches nobody — every site reports the
version being offered and correctly concludes there is nothing to do. The
script refuses to move the version backwards for the same reason.

## Releasing

A release is a pushed `vX.Y.Z` tag: Warden publishes GitHub's archive of
it to every site on the theme's track. Cut one only with:

```bash
./bin/bump-version.sh patch    # then add the CHANGELOG section, commit
./bin/release.sh --dry-run     # every check, nothing tagged
./bin/release.sh               # checks, asks, then tags and pushes
```

Pick the bump from the changelog: `minor` when anything is Added, `patch`
for fixes only, `major` for breaking changes.

It refuses unless the tree is clean and on `main`, `style.css` carries a
version newer than every existing tag, `CHANGELOG.md` has a dated, non-empty
section for it directly under an empty `[Unreleased]`, the branch is not
behind `origin`, `vendor/` matches `composer.lock` in both directions, and
the test suite passes.

Then, after the confirmation, **the branch is pushed alone and the script waits
for CI on that commit**. The suite above ran on your machine's PHP, which is
newer than the 8.2 the theme promises; CI runs it on 8.2 and 8.4. Only when
that run is green is the annotated tag created and pushed, and the tag is what
Warden publishes. A red run, or none, tags nothing: fix it in a new commit and
run the script again. It needs a token that can read the repository's Actions
runs (`GH_TOKEN`, `gh auth login`, or the credential git already uses for
github.com). If a PHP 8.2 is on the machine (Local by Flywheel installs one,
or set `RELEASE_MIN_PHP_BIN`), every shipped PHP file is parsed with it first,
which catches newer-only syntax in seconds. `RELEASE_SKIP_CI=1` releases
without waiting, for when GitHub Actions is down and a fix cannot wait.

**Static analysis.** PHPStan (level 5, `phpstan.neon.dist`, with WordPress's stubs) runs on the theme's own code
before anything is pushed, and in CI. It finds what the suite does not run: a misspelled function in an error path,
a wrong argument count, a value a WordPress function does not take. Run it by hand with
`php -d memory_limit=2G tests/vendor/bin/phpstan analyse`.

## Packaging a zip

```bash
./bin/build-zip.sh
```

Two gates run before a zip is produced:

1. **Version drift** — the vendored dependency versions on disk must match
   `composer.lock`. The zip's dependencies are rebuilt from the lock file,
   not copied from the working tree, so building while the two disagree
   would ship older code than sites already run.
2. **The test suite** — a zip is only produced from code that passes.

The result excludes `tests/`, `bin/`, development translation sources and
internal documentation. It does include `bundled-plugins/woocommerce.zip`.

That zip is built by `./bin/bundle-plugins.sh` from `bundled-plugins/composer.lock`
and **committed**: Warden publishes what a tag contains. After changing the
WooCommerce pin, run the script and commit the zip with the lock;
`bin/check-vendor-drift.sh` (so `bin/release.sh` and CI) refuses a release
where they disagree.

## Tests

```bash
cd tests && composer install && cd ..   # once
php tests/vendor/bin/phpunit
```

**On GitHub** (`.github/workflows/tests.yml`), on every push to `main`, every
pull request and every release tag:

- **Tests** installs what `composer.lock` says into a fresh, latest WordPress
  with a MySQL service and runs the suite on PHP 8.2 (the minimum) and 8.4.
  On a Dependabot pull request that means the *proposed* versions are tested:
  green means the update works.
- **Release-ready** runs the vendor drift check, the same thing
  `bin/release.sh` refuses without. On a Dependabot pull request it is red
  only until the **Dependabot vendor sync** workflow has committed `vendor/` to
  the branch (see Updates above) and started these checks again; if it stays
  red, the sync failed.

CI only reports. Warden publishes a tag the moment it is pushed, so a red tag
means withdrawing that release in Warden; `bin/release.sh` is the gate that
blocks before the push.

Runs against a real WordPress install and a **separate** database — the
core test suite drops and recreates tables, so it must never point at a
site's real database.

## Contributing

Issues and pull requests are welcome. Please read [SECURITY.md](SECURITY.md)
before reporting anything security-related, and note that `tests/` is
expected to pass before a change is considered complete.

## Licence

GPL v2 or later — see [License.md](License.md). Copyright © 2026 [Momar](https://momar-web.ca). This is not a stylistic choice:
the theme bundles GPLv2+ code, so a non-GPL licence would conflict with
what it ships.
