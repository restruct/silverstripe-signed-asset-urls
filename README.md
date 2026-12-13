# Signed asset URLs for Silverstripe

Hand out links to protected Silverstripe files that work for a limited time, for anyone who holds
them: in an email, a download button for anonymous visitors, another app. Each URL carries an
HMAC signature and an expiry, like an Amazon S3 pre-signed URL, and can optionally be tied to the
visitor's session. Files are still resolved through Silverstripe's asset store, and can be handed
to nginx or Apache to send. For Silverstripe 5 and 6.

*Maintained by [Restruct](https://github.com/restruct). If this module saves you time, you can
[support ongoing maintenance](https://github.com/sponsors/restruct).*

## A protected file only opens for a session that was granted it

Silverstripe serves a protected file (restricted to some users, or not yet published) only to a
request whose session holds a grant for it, which the page that rendered the file's URL gave that
session, or to a member whose `File::canView()` allows it. The URL itself carries nothing. Copied
into an email, opened in another browser, or fetched by a visitor who never saw that page, it
answers 404. There is no way to say "this link works for the next hour", short of making the file
public.

## Time-limited links, signed with a secret

- **Time-limited URLs**: Assets are only accessible for a configurable duration
- **Session binding**: Optionally restrict URLs to the session that created them
- **HMAC-SHA256 signing**: Cryptographically secure URL signatures
- **Admin bypass**: Logged-in CMS users can access the assets they may view (`canView()`) without signing
- **Configurable TTL**: Default and per-URL time-to-live settings
- **SilverStripe integration**: Uses SilverStripe's AssetStore for file resolution (works with hash-based paths)
- **Public files untouched**: `SignedURL` and `AutoURL` return the normal URL for a file that is
  not protected, so templates can use them for every file
- **Page caching kept in step**: a page's `Cache-Control` is capped so it is not cached longer than
  the signed URLs it holds (see [Browser and page caching](#browser-and-page-caching))
- **Web server handoff** (optional): the file is sent by nginx (X-Accel-Redirect) or Apache
  (X-Sendfile) instead of streamed through PHP

## How a signed URL is checked

1. **URL Generation**: PHP generates a signed URL with HMAC hash and expiry timestamp
2. **Request**: User requests the signed URL
3. **Validation**: Controller validates hash and checks expiry
4. **Session Check**: If URL is session-bound, validates against current session
5. **Admin Check**: If user has CMS access and may view the file (`canView()`), signature validation is bypassed
6. **Serving**: File is streamed via SilverStripe's AssetStore (handles hash-based paths automatically)

## Signing a file's URL in PHP and templates

### In PHP

```php
use SilverStripe\Assets\File;

// Get a file and generate signed URL
$file = File::get()->byID(123);
$signedUrl = $file->SignedURL();  // Uses default TTL

// Custom TTL (2 hours)
$signedUrl = $file->SignedURL(7200);

// Session-bound URL (only works for current user's session)
$signedUrl = $file->SignedURL(3600, true);

// Using named policies (see Policies section below)
$signedUrl = $file->AutoURL('ss');  // 30s, session-bound
$signedUrl = $file->AutoURL('m');   // 1 hour, not session-bound

// Check if a file requires signed URLs (useful for conditional logic)
if ($file->requiresSignedURL()) {
    // File is protected - needs signing
}

// Or via the service directly
$service = Injector::inst()->get(AssetUrlSigningService::class);
$signedUrl = $service->generateSignedURL('path/to/file.pdf', 3600);
$signedUrl = $service->generateSignedURL('path/to/file.pdf', 3600, true);  // Session-bound
```

### In Templates

```html
<!-- Default TTL -->
<a href="$MyFile.SignedURL">Download File</a>

<!-- Custom TTL via AutoURL -->
<a href="$MyFile.AutoURL(7200)">Download File (2hr)</a>

<!-- Using named policies (recommended) -->
<a href="$MyFile.AutoURL('ss')">Download (30s, session-bound)</a>
<a href="$MyFile.AutoURL('m')">Download (1hr)</a>
<a href="$MyFile.AutoURL('ls')">Download (24hr, session-bound)</a>

<!-- Auto-detect (signed if protected, normal if public) -->
<img src="$MyImage.AutoURL" alt="$MyImage.Title">

<!-- Conditional logic based on protection status -->
<% if $MyFile.RequiresSignedURL %>
    <a href="$MyFile.SignedURL">Protected Download</a>
<% else %>
    <a href="$MyFile.URL">Public Download</a>
<% end_if %>
```

### Available Methods

| Method                                   | Description                                                     |
|------------------------------------------|-----------------------------------------------------------------|
| `$File.SignedURL`                        | Signed URL with default TTL (returns normal URL for public files)|
| `$File.SignedURL(ttl)`                   | Signed URL with custom TTL in seconds                           |
| `$File.SignedURL(ttl, bindToSession)`    | Signed URL with TTL and session binding                         |
| `$File.AutoURL`                          | Same as SignedURL (auto-detects if signing needed)              |
| `$File.AutoURL('policy')`                | Signed URL using named policy (e.g., 'ss', 'm')            |
| `$File.AutoURL(ttl)`                     | Signed URL with custom TTL in seconds                           |
| `$File.RequiresSignedURL`                | Boolean: true if file is protected                              |

## WebP, AVIF and other converted variants

A variant converted by core (`$Image.ScaleWidth(400).Convert('webp')`, or `'avif'`) is signed and
served like any other variant, with its own content type (`image/webp`, `image/avif`), also through
`MaskedURL`. Extensions the controller does not know itself take their content type from core's
`SilverStripe\Control\HTTP.MimeTypes`, which a project can extend in YAML.

### Using with restruct/silverstripe-webp-images

[restruct/silverstripe-webp-images](https://github.com/restruct/silverstripe-webp-images) 3.1+
serves a resized jpeg/png as its WebP variant by rewriting the image's URL. A signed URL is built
from the stored file instead (`getSourceURL()`), so it would skip that rewrite. When both modules
are installed, webp-images implements the hook below and `AutoURL`, `SignedURL` and `MaskedURL`
sign the WebP variant: `$Image.ScaleWidth(400).AutoURL` gives a signed `.webp` URL, under the same
rules as the plain URL (resized images only by default, `DisableWebP` honoured). Nothing to
configure. Its `$Image.Picture` helper is not signed yet
([webp-images #2](https://github.com/restruct/silverstripe-webp-images/issues/2)).

### Swapping the signed file: `updateSignedURLFile`

Before a signed or masked URL is built, the DBFile calls `updateSignedURLFile(&$file)` on its
extensions, with `$file` set to itself. An extension may replace `$file` with another variant of
the **same** stored file (same Filename and Hash); the protection check, the signed path and the
served file then follow the replacement. Anything else (another file, or not a DBFile) is ignored,
so a URL is never signed for a file other than the one asked for.

```php
use SilverStripe\Assets\Storage\DBFile;
use SilverStripe\Core\Extension;

/** @extends Extension<DBFile> */
class SignMyVariantExtension extends Extension
{
    public function updateSignedURLFile(&$file): void
    {
        $converted = $file->Convert('webp');
        if ($converted) {
            $file = $converted;
        }
    }
}
```

## Named policies

Named policies provide convenient presets for TTL and session binding. Use them in templates for cleaner, more maintainable code.

### Built-in Policies

| Policy  | TTL       | Session-bound | Use case                                    |
|---------|-----------|---------------|---------------------------------------------|
| `ss`    | 30 sec    | Yes           | Highly sensitive, immediate use only        |
| `s`     | 30 sec    | No            | Shareable but very short-lived              |
| `ms`    | 1 hour    | Yes           | Sensitive documents, single-user access     |
| `m`     | 1 hour    | No            | General protected content, shareable        |
| `ls`    | 24 hours  | Yes           | Long-lived user-specific access             |
| `l`     | 24 hours  | No            | Long-lived shareable links                  |

### Custom Policies

Define your own policies in YAML config:

```yaml
Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService:
  policies:
    # Override or add policies
    instant: { ttl: 10, session: true }           # 10 seconds, session-bound
    download: { ttl: 300, session: false }        # 5 minutes for downloads
    preview: { ttl: 1800, session: true }         # 30 min preview, session-bound
```

Usage:
```html
<a href="$Document.AutoURL('download')">Download</a>
<img src="$PreviewImage.AutoURL('preview')">
```

A policy name that is not configured falls back to the default TTL **without** session binding,
and logs a warning naming the unknown policy (from 1.2.0; earlier versions fell back silently).
The warning goes to the `Psr\Log\LoggerInterface` service, which Silverstripe ships without a
handler: attach one in your project to see it.

## What a signed URL looks like

Generated URLs use S3-style query parameters for clean, readable paths:

```
# Standard signed URL
/signed-asset/{path}?s={hash}&e={expires}

# Session-bound signed URL
/signed-asset/{path}?s={hash}&e={expires}&ss=1
```

- `path`: Path to asset (FileFilename in SilverStripe)
- `s`: 16-character HMAC-SHA256 signature
- `e`: Unix timestamp when link expires
- `ss`: Session-bound flag (URL only valid for same session)

Examples:
```
/signed-asset/uploads/documents/report.pdf?s=a1b2c3d4e5f6g7h8&e=1704672000
/signed-asset/uploads/documents/report.pdf?s=a1b2c3d4e5f6g7h8&e=1704672000&ss=1
```

This format keeps the asset path readable (like S3 pre-signed URLs) while signature parameters are in the query string.

## Session-bound URLs

When `bind_to_session` is enabled (globally or per-URL), the signed URL includes a hash of the user's session. This means:

- **URLs are non-transferable**: Sharing the URL won't work for other users
- **Extra security layer**: Even if a URL leaks, it's useless to attackers
- **Use case**: Sensitive documents that should never be shared

The session token is derived from PHP's session ID using HMAC, so the actual session ID is never exposed in the URL.

**A session-bound URL needs a session.** Silverstripe only starts a session once the visitor has a
session cookie or something is stored in it, so a first-time anonymous visitor has none. When a
session-bound URL is generated for such a visitor, the module starts their session (the page then
sends a session cookie) and binds the URL to it. Consequences:

- A page that renders a session-bound URL is per-visitor: the middleware marks it
  `Cache-Control: private` (dropping `public` and `s-maxage`; a stricter `no-store` is kept), so
  no CDN or proxy stores it. Silverstripe itself also treats a request with session data as
  private. Every anonymous visitor of such a page gets a server-side session, bots included. Use
  a policy without session binding (`s`, `m`, `l`) on pages you want cached publicly or that get
  heavy anonymous traffic.
- Where no session can be started (CLI, queued jobs, mail sent from a task, output already
  sent), the URL is still generated but **works for nobody** (it is signed with a random token,
  so removing `ss=1` does not help either), and a warning is logged once per
  request (via the `Psr\Log\LoggerInterface` service). Do not use session-bound URLs in emails
  or anything else that leaves the visitor's browser session.
- A session-bound URL is refused to any request without a session, and Silverstripe gives a
  visitor a new session ID when they log in, so URLs issued before logging in stop working after.

**Silverstripe 6: set the session cookie to `SameSite=Lax`.** Silverstripe 6 defaults
`Session.cookie_samesite` to `Strict` (Silverstripe 5 defaults to `Lax` and is not affected). A
visitor who arrives from another site (a link in an email, a search result, a chat) then does not
send their session cookie, so the page sees no session, the module starts a new one, and its
`Set-Cookie` replaces the visitor's existing session: they are logged out and lose session state.
On Silverstripe 6 sites that use session-bound URLs:

```yaml
SilverStripe\Control\Session:
  cookie_samesite: Lax
```

## Browser and page caching

### Automatic Cache Header Management

By default, this module automatically adjusts the page's `Cache-Control` headers to prevent browsers from caching the page longer than the shortest-lived signed URL it contains.

**How it works:**
1. Middleware tracks the earliest expiry time of all signed URLs generated during a request
2. Before sending the response, it adjusts `Cache-Control: max-age` to not exceed that expiry
   (a shorter max-age the page already has is kept)
3. Also sets an `Expires` header for older HTTP caches
4. A page sent as `no-store` (eg `disableCache()`, a form with a security token, the CMS, and every
   page in the `dev` environment, where Silverstripe disables caching) is left alone: it is never
   stored, so there is nothing to cap. In a project that removed `HTTPCacheControlMiddleware`
   from Director's middleware stack, such a page gets Silverstripe's own no-store header from
   this middleware (since 1.4.1); any other page gets `private, max-age=N` and an `Expires`

**Configuration:**

```yaml
Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService:
  # Enable/disable automatic cache header adjustment (default: true)
  auto_cache_headers: true
```

**Example:** If you generate a signed URL with 1-hour TTL, a page in the `live` environment with
Silverstripe's default cache state (`enabled`) is sent with:
```
Cache-Control: no-cache, must-revalidate, max-age=3600
Expires: Tue, 14 Jan 2026 15:30:00 GMT
```
For a visitor with a session (Silverstripe then makes the page private) it is
`Cache-Control: private, must-revalidate, max-age=3600`. The middleware only adds or lowers
`max-age` and the `Expires` header; whether the page is public, private or not stored at all
stays with Silverstripe's `HTTPCacheControlMiddleware` and the page itself.

**Pages marked public** (`publicCache()`, eg for a CDN or Varnish) stay public, with `max-age`
capped to the signed URL's lifetime (with the default middleware order; if a project moves
`HTTPCacheControlMiddleware` outside this one, only a forced `publicCache(true)` stays public). A shared cache then serves the same page, with the same
signed URL, to every visitor until it expires. That is intended: the URL gives no more access than
the page itself, which anyone could already request. Only mark a page public if it is the same for
every visitor; a page that shows per-user links belongs in `privateCache()` (session-bound URLs
make the page private automatically, see above).

This ensures browsers won't serve a cached page with expired signed URLs.

### Disabling Auto Cache Headers

If you manage cache headers yourself or use a CDN with custom rules:

```yaml
Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService:
  auto_cache_headers: false
```

## Partial caching in templates

When using SilverStripe's partial caching (`<% cached %>`), signed URLs require special consideration because they contain expiration timestamps. Note that auto cache headers (above) handle **browser caching**, while this section covers **server-side template caching**.

### The Problem

```html
<%-- BAD: URL will become stale when cache outlives TTL --%>
<% cached 'my-cache-key' %>
    <a href="$Document.SignedURL">Download</a>
<% end_cached %>
```

If your cache lives longer than the signed URL's TTL, users will get expired links.

### Solutions

**1. Include TTL window in cache key:**

```html
<%-- Cache key changes every hour (matches default 3600s TTL) --%>
<% cached 'document', $Document.ID, $Now.Format('Y-m-d-H') %>
    <a href="$Document.SignedURL">Download</a>
<% end_cached %>
```

**2. Set cache lifetime shorter than TTL:**

```html
<%-- Cache expires before signed URL does --%>
<% cached 'document', $Document.ID, 1800 %>
    <a href="$Document.AutoURL('m')">Download</a>
<% end_cached %>
```

**3. Exclude signed URLs from cached blocks:**

```html
<% cached 'page-content', $ID, $LastEdited %>
    <h1>$Title</h1>
    $Content
<% end_cached %>

<%-- Outside cache block --%>
<a href="$Document.SignedURL">Download Document</a>
```

**4. Use session-bound URLs with uncached blocks:**

```html
<% cached 'page-content' %>
    <h1>$Title</h1>
<% end_cached %>

<% uncached %>
    <%-- Session-bound URLs should never be cached anyway --%>
    <a href="$Document.AutoURL('ms')">Download</a>
<% end_uncached %>
```

### Cache Key Helpers

You can create a helper method for time-windowed cache keys:

```php
// In your PageController or via extension
public function SignedURLCacheWindow(int $windowSeconds = 3600): string
{
    return floor(time() / $windowSeconds);
}
```

```html
<% cached 'downloads', $ID, $SignedURLCacheWindow(3600) %>
    <a href="$Document.SignedURL">Download</a>
<% end_cached %>
```

### Session-Bound URLs and Caching

**Never cache session-bound URLs** - they are unique per user session:

```html
<%-- BAD: Will serve one user's session-bound URL to everyone --%>
<% cached 'document' %>
    <a href="$Document.AutoURL('ms')">Download</a>
<% end_cached %>

<%-- GOOD: Always uncached --%>
<% uncached %>
    <a href="$Document.AutoURL('ms')">Download</a>
<% end_uncached %>
```

## Protected assets and versioned staging

SilverStripe's asset system stores files in either a **public** or **protected** folder based on:
- **CanViewType permissions**: Restricted files (LoggedInUsers, OnlyTheseUsers, or inherited from parent)
- **Versioned staging**: Unpublished files when using full Versioned extension

This module respects both protection mechanisms.

### How Protection Works

Protection is checked at **two levels**:

#### 1. URL Generation (Extension)

When you call `$file->SignedURL()`, the extension checks if the file needs a signed URL:

```php
// SignedUrlDBFileExtension::requiresSignedURL()
// Returns true if file requires signed URL

// Check 1: CanViewType restrictions (includes parent folder inheritance)
if ($file->hasRestrictedAccess()) {
    return true;  // Needs signed URL
}

// Check 2: Versioned staging - unpublished files are protected
if ($file->hasExtension(Versioned::class) && !$file->isPublished()) {
    return true;  // Needs signed URL
}

return false;  // Public file, returns normal URL instead
```

This uses SilverStripe's built-in `hasRestrictedAccess()` method which handles CanViewType checking including parent folder inheritance.

#### 2. URL Serving (Controller)

When a signed URL is accessed, the controller validates:
1. **Signature validity**: HMAC hash matches and hasn't expired
2. **Session binding**: If URL is session-bound, validates current session
3. **Published status** (optional): If `check_published_status` is enabled, denies access to unpublished files

The response it serves then goes through the asset store's `updateResponse` extension hook, with
the same arguments as core's own asset responses (`$response, $asset, $context`), so headers that
other modules add to every file response (eg the SVG sandbox headers of
restruct/silverstripe-svg-images) are also on a signed one. `$context['signedUrl']` is `true` for a
signed response.

### CMS users and `bypass_permissions`

A user holding one of the `bypass_permissions` is served a file without a signature only when
`$file->canView($member)` is true, both for published files and (in the CMS draft preview) for
draft-only ones. This follows core: `ProtectedFileController` serves a protected file only on a
session grant or on `File::canView()` (`FlysystemAssetStore::isGranted()`), never on a CMS
permission as such.

A bypass user whom `canView()` does not cover (eg a file set to `OnlyTheseUsers` for groups they
are not in) is handled like any other visitor:

- without a valid signature the request answers **404**, as core's protected-asset check does, so
  the status code does not reveal that the file exists;
- with a valid signature the file is served, after the same published-status check as for
  everyone else, exactly as it would be for an anonymous holder of the same link.

Members with `ADMIN` pass `File::canView()` for every file, so nothing changes for them.

Draft-only files are looked up for bypass users only. If `bypass_permissions` is narrower than
`Versioned.non_live_permissions` (eg `['ADMIN']`), a member who may view draft content but holds
no bypass permission is an ordinary signature holder: a draft-only file answers **404** to them.

Before 1.3.0 any bypass user was served any published file, whatever its `canView()`.

### Projects with staging disabled (on File assets)

If your project uses versioning only (no draft/live staging):

```php
// app/_config.php
File::remove_extension(Versioned::class);

// app/_config/app.yml
SilverStripe\Assets\File:
  extensions:
    versioned: SilverStripe\Versioned\Versioned.versioned
```

Or, in YAML alone: replace the `Versioned` entry that `silverstripe/versioned` adds (same key)
with the versioning-only form:

```yaml
---
Name: app-file-versioning-only
After: '#versionedfiles'
---
SilverStripe\Assets\File:
  extensions:
    Versioned: SilverStripe\Versioned\Versioned.versioned
```

In this case:
- `isPublished()` always returns true (no staging = always "published")
- Files are only protected based on CanViewType permissions
- You can disable `check_published_status` for a minor performance gain

```yaml
Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService:
  # Check published status when serving (default: true)
  # Disable if you don't use Versioned staging on files
  check_published_status: false
```

## Security considerations

- **Keep your secret safe**: The `ASSET_SIGNING_SECRET` should be long, random, and never committed to version control
- **Use HTTPS**: Signed URLs should be served over HTTPS to prevent interception
- **Set appropriate TTL**: Balance between usability and security
- **Use session binding**: For sensitive documents, enable `bind_to_session`
- **Rotate secrets**: Consider rotating the signing secret periodically
- **Unpublished files**: By default, unpublished files are not accessible via signed URLs (see Protected Assets section)

## Technical

### Version compatibility

| Branch | Module version | Silverstripe | PHP |
|--------|----------------|--------------|-----|
| `main` | `1.2` - `1.4` | 5, 6 | 8.1+ (8.3+ on Silverstripe 6) |
| - (tags only) | `1.0` - `1.1.x` | 5 | 8.1+ |

`composer.json` is the source of truth for exact constraints. See [CHANGELOG.md](CHANGELOG.md) and,
when upgrading from 1.1, [UPGRADING.md](UPGRADING.md).

### Requirements and installation

- Silverstripe 5 or 6 (`silverstripe/framework` and `silverstripe/assets`), PHP 8.1+
- Optional: `silverstripe/versioned` (installed with `silverstripe/recipe-cms`). Without it files
  have no draft state, so only their view permissions decide whether a URL is signed.
- Local filesystem asset storage. Remote storage (S3 and similar) should use that provider's own
  pre-signed URLs instead.

```bash
composer require restruct/silverstripe-signed-asset-urls
```

Then set `ASSET_SIGNING_SECRET` (below) and flush (`sake dev/build flush=1` on Silverstripe 5,
`sake db:build --flush` on 6). The module adds no database tables.

### Configuration

#### Environment Variables

Add to your `.env` file:

```bash
# Required: Secret key for signing URLs (use a long random string)
ASSET_SIGNING_SECRET="your-secret-key-min-32-characters-recommended"
```

Any long random string will do. To generate one:

```bash
openssl rand -hex 32
```

Silverstripe's own token generator works too, and prints a 40-character token:
`vendor/bin/sake generatesecuretoken` on Silverstripe 6, `vendor/bin/sake dev/generatesecuretoken`
on 5. On 5 it wraps the token in a `Security: token:` YAML snippet; copy only the token into
`ASSET_SIGNING_SECRET`. Use a secret of its own for this module rather than reusing another one:
changing it invalidates every signed URL already handed out, and nothing else.

#### SilverStripe Config

Create `app/_config/signed-asset-urls.yml` to override defaults:

```yaml
Restruct\SilverStripe\SignedAssetUrls\Services\AssetUrlSigningService:
  # Default TTL in seconds (default: 3600 = 1 hour)
  default_ttl: 3600

  # Bind URLs to user session by default (default: false)
  bind_to_session: false

  # Automatically adjust page Cache-Control headers based on signed URL TTLs (default: true)
  auto_cache_headers: true

  # Check if files are published before serving - respects Versioned staging (default: true)
  # Set to false if you don't use Versioned staging on files
  check_published_status: true

  # Permissions that bypass signing (default: uses Versioned::$non_live_permissions)
  # This typically includes CMS_ACCESS_*, VIEW_DRAFT_CONTENT, etc.
  # The bypass covers only files the user may view (File::canView()); see
  # "CMS users and bypass_permissions" below.
  # Set to custom array to override:
  # bypass_permissions:
  #   - 'ADMIN'
  #   - 'CMS_ACCESS_AssetAdmin'
```

All configuration options have sensible defaults - you typically only need to set `ASSET_SIGNING_SECRET` in `.env` to get started.

### Web server file handoff (optional)

By default, files are served via PHP streaming. For better performance on high-traffic sites, you can enable web server file handoff using X-Sendfile (Apache) or X-Accel-Redirect (Nginx).

#### Environment Variable

Add to your `.env` file:

```bash
# File serving method: 'php' (default), 'apache', or 'nginx'
ASSET_FILE_SERVER=php
```

#### Nginx (X-Accel-Redirect)

**How it works:** PHP validates the signed URL, then sends an `X-Accel-Redirect` header pointing to an internal nginx location. Nginx intercepts this and serves the file directly from disk, bypassing PHP for the actual file transfer.

##### Setup

1. Set `ASSET_FILE_SERVER=nginx` in `.env`

2. Add an `internal` location block to your nginx server config (see examples below)

3. Run the verification task to confirm your setup:
   ```bash
   vendor/bin/sake tasks:SignedAssetUrlVerifyTask        # Silverstripe 6
   vendor/bin/sake dev/tasks/SignedAssetUrlVerifyTask    # Silverstripe 5
   ```

##### How the location path is determined

The module derives the location from `basename(SS_PROTECTED_ASSETS_PATH)`:

| `SS_PROTECTED_ASSETS_PATH` | X-Accel-Redirect header | Required nginx location |
|---|---|---|
| _(not set, default `.protected`)_ | `/.protected/Uploads/abc123/file.pdf` | `/.protected/` |
| `../restricted_assets` | `/restricted_assets/Uploads/abc123/file.pdf` | `/restricted_assets/` |
| `/var/www/project/protected_assets` | `/protected_assets/Uploads/abc123/file.pdf` | `/protected_assets/` |

**The location path must match the basename exactly.** A common mistake is using the wrong folder name (e.g., `/protected_assets/` when the env var resolves to a folder named `restricted_assets`).

##### `root` vs `alias`

Both work, but `root` is recommended, because it is more portable:

- **`root`**: nginx **appends** the full URI to the root path. Point `root` at the **parent** of the protected folder:
  ```
  location /restricted_assets/ + root .../current
  → .../current/restricted_assets/Uploads/abc123/file.pdf  ✓
  ```
- **`alias`**: nginx **replaces** the location prefix with the alias path. Point `alias` at the **exact** folder (trailing slash required):
  ```
  location /restricted_assets/ + alias .../current/restricted_assets/
  → .../current/restricted_assets/Uploads/abc123/file.pdf  ✓
  ```

With `root`, if you rename the folder, you only change the location, not the root. With `alias`, you repeat the full path. Either way, the path must be absolute: nginx does not resolve `..`.

**Common mistake: `root` pointing to the folder itself:**
```
# WRONG: root points to the folder → path doubled!
location /restricted_assets/ + root .../current/restricted_assets
→ .../current/restricted_assets/restricted_assets/file.pdf  ✗
```

##### Can I reuse the server root?

No. The `server { root ... }` points to the public webroot (e.g., `.../current/public`), but protected assets live **outside** `public/` as a sibling (e.g., `.../current/restricted_assets`). Nginx does not resolve `..` in `root`/`alias` directives, so you need a separate absolute path.

##### Configuration examples

**Default setup** (`.protected` inside `public/assets/`):
```nginx
location /.protected/ {
    internal;
    root /path/to/project/public/assets;
}
```

**Custom `SS_PROTECTED_ASSETS_PATH`** (folder outside webroot):
```nginx
# If SS_PROTECTED_ASSETS_PATH resolves to .../current/restricted_assets
location /restricted_assets/ {
    internal;
    root /path/to/project;
}
```

**Laravel Forge with zero-downtime deployments:**
```nginx
# server root: /home/forge/sitename.com/current/public
# SS_PROTECTED_ASSETS_PATH: /home/forge/sitename.com/current/restricted_assets

location /restricted_assets/ {
    internal;
    root /home/forge/sitename.com/current;
}
```

##### Where to place it

Add the location block **after the PHP location block**, at the bottom of the `server { }` block. Since it's `internal`, ordering with other locations doesn't matter, but keeping it at the bottom makes it easy to spot as a non-standard addition.

```nginx
server {
    root /home/forge/sitename.com/current/public;
    # ... standard config ...

    location ~ \.php$ {
        # ... PHP-FPM ...
    }

    # Signed asset URLs - X-Accel-Redirect
    location /restricted_assets/ {
        internal;
        root /home/forge/sitename.com/current;
    }
}
```

##### The `internal` directive

This makes the location only respond to `X-Accel-Redirect` headers from PHP. Direct browser requests to `/restricted_assets/...` return 404. Without `internal`, anyone could bypass the signed URL check by requesting the path directly.

#### Apache (X-Sendfile)

1. Install and enable mod_xsendfile:
   ```bash
   sudo a2enmod xsendfile
   sudo systemctl restart apache2
   ```

2. Set `ASSET_FILE_SERVER=apache` in `.env`

3. Add to your Apache config or `.htaccess`:

   **Default setup**:
   ```apache
   <IfModule mod_xsendfile.c>
       XSendFile On
       XSendFilePath /path/to/project/public/assets/.protected
   </IfModule>
   ```

   **Custom setup** (using `SS_PROTECTED_ASSETS_PATH`):
   ```apache
   <IfModule mod_xsendfile.c>
       XSendFile On
       XSendFilePath /path/to/project/protected_assets
   </IfModule>
   ```

4. Run the verification task to get your exact configuration:
   ```bash
   vendor/bin/sake tasks:SignedAssetUrlVerifyTask        # Silverstripe 6
   vendor/bin/sake dev/tasks/SignedAssetUrlVerifyTask    # Silverstripe 5
   ```

**How it works**: PHP validates the signed URL, then sends an `X-Sendfile` header with the absolute file path. Apache serves the file directly, bypassing PHP for the actual file transfer.

#### Performance Considerations

| Method | Pros | Cons |
|--------|------|------|
| **PHP** (default) | No server config needed, works everywhere | Higher memory usage, slower for large files |
| **Nginx** | Very fast, low memory | Requires nginx config access |
| **Apache** | Fast, works with .htaccess | Requires mod_xsendfile installation |

For most sites, PHP streaming is sufficient. Consider web server handoff if you:
- Serve many large files (videos, archives)
- Have high concurrent download traffic
- Need to minimize PHP memory usage

### Development and testing

#### Verification Task

A BuildTask is included to verify your configuration and test URL generation/validation:

```bash
vendor/bin/sake tasks:SignedAssetUrlVerifyTask        # Silverstripe 6
vendor/bin/sake dev/tasks/SignedAssetUrlVerifyTask    # Silverstripe 5
```

It can also be run in a browser, as an admin, at `/dev/tasks/SignedAssetUrlVerifyTask`.

This task will:
1. Check that `ASSET_SIGNING_SECRET` is configured
2. Show the protected folder path and whether it exists
3. Display current configuration values (TTL, session binding, cache headers)
4. Generate a test signed URL and validate its components
5. Test signature validation (valid, invalid, and expired cases)
6. Test session-bound URL generation

On Silverstripe 6 the command exits non-zero when a check fails (eg a missing secret), so a deploy
hook can run `vendor/bin/sake tasks:SignedAssetUrlVerifyTask || <alert>`. Silverstripe 5's task
runner has no exit code for a task; there, check the output for `FAIL`.

Example output:
```
=== Signed Asset URLs Configuration Verification ===

1. Environment variable ASSET_SIGNING_SECRET... OK
2. Protected folder path: /path/to/protected_assets... EXISTS

=== Configuration ===
default_ttl: 3600 seconds
bind_to_session: false
auto_cache_headers: true
check_published_status: true

=== Validation Tests ===
Valid signature: PASS
Wrong hash (expect invalid): PASS
Expired URL (expect expired): PASS
```

#### Manual Testing Checklist

After making changes to the controller or signing service, verify the following:

##### 1. Build and config verification

```bash
# Silverstripe 6
vendor/bin/sake db:build --flush
vendor/bin/sake tasks:SignedAssetUrlVerifyTask

# Silverstripe 5
vendor/bin/sake dev/build flush=1
vendor/bin/sake dev/tasks/SignedAssetUrlVerifyTask
```

Both should complete without errors. The verify task checks signing secret, protected folder path, URL generation, and signature validation (valid, invalid, expired).

##### 2. Signature validation (curl)

Test that invalid signatures are rejected:

```bash
# Should return HTTP 403 (invalid signature)
curl -k -s -o /dev/null -w "%{http_code}" \
  "https://your-site.loc/signed-asset/path/to/file.pdf?s=invalidsignature&e=9999999999"
```

##### 3. File serving (browser)

Load a page that renders signed asset URLs (e.g. a page with protected images or download links). Verify:

- Images load correctly (check browser dev tools Network tab for 200 responses)
- Download links work and serve the correct file
- URLs contain the expected `?s=...&e=...` query parameters

##### 4. File path resolution

The controller uses framework-based file resolution (`resolveFilePath()`) which handles both hash-based paths (`Uploads/abc1234567/file.pdf`) and natural paths (`Uploads/file.pdf`). To verify resolution works for a specific file:

```bash
# Find a file with a known hash (orm-query is a task from restruct/silverstripe-admintweaks)
vendor/bin/sake dev/tasks/orm-query class=File "filter[FileHash:not]=" limit=3 fields=ID,FileFilename,FileHash

# Check which storage layout is used on disk
ls {protected_folder}/{dirname}/{hash10}/{basename}   # hash path
ls {protected_folder}/{dirname}/{basename}             # natural path
```

The signed URL for that file should work regardless of which layout exists on disk.

##### 5. Web server handoff (if configured)

If `ASSET_FILE_SERVER` is set to `apache` or `nginx`:

- Verify files are served without PHP streaming (check response headers for `X-Sendfile` or `X-Accel-Redirect`; note these headers are consumed by the web server and won't appear in browser dev tools)
- Check PHP memory usage stays low when serving large files
- If handoff fails, the controller falls through to PHP streaming automatically

#### Running the tests

The suite needs a booted Silverstripe app, so it runs from a host project that requires this
module through a path repository with `"options": { "symlink": true }` (`/tests` is excluded from
dist installs). Copy `phpunit.xml.dist` to the host root, then:

```bash
# Silverstripe 6: flush the test manifest through the environment
SS_PHPUNIT_FLUSH=1 vendor/bin/phpunit --fail-on-empty-test-suite --testsuite signed-asset-urls

# Silverstripe 5: flush=1 only works AFTER an explicit test path
vendor/bin/phpunit --fail-on-empty-test-suite vendor/restruct/silverstripe-signed-asset-urls/tests flush=1
```

Most of the suite assumes files are versioned **without** draft/live staging (see "Projects with
staging disabled" above), so the host needs that configuration; on a stock staged install nine
tests fail because the files they create are never published. `.github/workflows/ci.yml` builds
such a host for every supported Silverstripe major. Staged File is still covered:
`SignedAssetUrlStagedFileTest` switches File to draft/live staging for its own tests and checks
that an unpublished file is refused and a published one served.

##### What is NOT covered by automated tests

- The nginx X-Accel-Redirect handoff is checked only as far as the response header: whether nginx
  then serves the file depends on the server config above. The Apache X-Sendfile branch has no
  test.
- Session-bound URLs are unit-tested with an injected session token; the real one is empty under
  the test runner. Starting a real session for an anonymous visitor (cookie, binding, refusal to
  another browser) is covered by the browser tests in `tests/browser/`.

### Further reading

- [UPGRADING.md](UPGRADING.md) - upgrading from 1.1
- [CHANGELOG.md](CHANGELOG.md) - release history

### License

MIT, see [LICENSE](LICENSE).
