# GemOffload public API, version 1

For plugins that want their files stored in the cloud. Use only what is on this page; everything else may change. Check the version with `defined( 'GemOffload\Manager::API_VERSION' )`.

A working example is in `tests/sample-integration/`.

## Register a context

On `gemoffload/loaded` (runs on `init`, priority 1):

```php
\GemOffload\Manager::register_context( 'myplugin.files', [
	'label'        => 'My plugin files',
	'product'      => 'My plugin',      // Card on Settings → Plugins.
	'visibility'   => 'private',        // or 'public'
	'locked'       => [ 'visibility' ],
	'path'         => 'private/myplugin/{id}/{uuid}/{filename}',
	'remove_local' => true,             // Private only: delete the server copy once verified.
	'opt_in'       => true,             // Off until an administrator switches it on.
	'can_access'   => function ( $item, $user_id ) {
		return my_plugin_user_can_open( $user_id, $item->source_id );
	},
] );
```

`keep_address` (with `remove_local`): remove the server copy only if the web server passes the missing file's old uploads URL to WordPress. GemOffload then answers that URL with the same access check, so URLs you already stored keep working.

`link_is_key` (with `keep_address`): the old URL opens the file for anyone who has it. Use it only where an unguessable file name is the protection. The numbered `?gemoffload_file=` link still runs `can_access`.

Other keys: `description`, `source`, `max_size` (bytes), `kinds` (sub-switches, `key => [ label, description ]`; check them with `\GemOffload\Contexts::kind_enabled()`).

Path variables: `{prefix}` `{file}` `{context}` `{Y}` `{m}` `{uuid}` `{filename}` `{id}`.

## Show up as a third-party integration

Any plugin that registers through this API appears on Settings → Plugins under "Third-party integrations", tagged *Third-party integration*, with a switch an administrator controls. Products that GemOffload supports itself carry the *Built in* tag instead. There are two ways in; use one or both.

### Files in your plugin's own folder

Register a context with `\GemOffload\Manager::register_context()` (above), then hand each file over with `\GemOffload\Manager::upload()` after you save it. Check `class_exists( '\GemOffload\Manager' )` first, so your plugin works without GemOffload.

```php
add_action( 'gemoffload/loaded', function () {
	\GemOffload\Manager::register_context( 'acme-forms.uploads', [
		'label'        => 'Form uploads',
		'product'      => 'Acme Forms',   // The name shown on Settings → Plugins.
		'description'  => 'Files visitors send through Acme Forms.',
		'visibility'   => 'private',
		'locked'       => [ 'visibility' ],
		'remove_local' => true,
		'opt_in'       => true,
		'can_access'   => function ( $item, $user_id ) {
			return acme_forms_user_can_open( $user_id, (int) $item->source_id );
		},
	] );
} );
```

### Media library files that must stay private

Describe your plugin with an array. GemOffload then moves the files you say are private to the private bucket, serves them only to people you allow, and checks again every day. No GemOffload classes to extend.

```php
add_filter( 'gemoffload/third_party_integrations', function ( $integrations ) {
	$integrations[] = [
		'key'         => 'acme-forms.uploads',  // Required. Unique, lower case.
		'plugin'      => 'Acme Forms',          // Required. The name shown on Settings → Plugins.
		'label'       => 'Form uploads',
		'description' => 'Files visitors send through Acme Forms.',
		'detected'    => defined( 'ACME_FORMS_VERSION' ), // bool or callable. Default true.

		// Required. Why the attachment is private: one line each, [] when you don't use it.
		'uses'   => function ( $attachment_id ) {
			return acme_forms_titles_using( $attachment_id );
		},
		// Required. May the current user open it? Return true or false.
		'grants' => function ( $attachment_id ) {
			return acme_forms_user_can_open( get_current_user_id(), $attachment_id );
		},
		// Required. Every attachment you use, for the daily check.
		'attachment_ids' => 'acme_forms_all_attachment_ids',

		// Optional. Call $protect( [ $id ] ) as soon as you save a file.
		'hooks' => function ( $protect ) {
			add_action( 'acme_forms_file_saved', function ( $attachment_id ) use ( $protect ) {
				$protect( [ $attachment_id ] );
			} );
		},
	];
	return $integrations;
} );
```

Optional keys: `kinds` (`kind => [ label, description ]`, each with its own switch; `uses` then returns `kind => [ reasons ]`) and `request_marker` (a word in your save requests' address or `action`, so GemOffload looks for new files right after them).

GemOffload ships integrations for a few plugins by other makers, built this way or on the context API: Tutor LMS, WooCommerce downloads and Fluent Community. They appear as third-party integrations and stay off until an administrator switches them on.

Rules:

- The integration is off until an administrator switches it on, and does nothing without a private bucket.
- Return a file as used only while you really need it private. Your `grants` answer is the permission; GemOffload never keeps a copy of it.
- A callback that throws is treated as "not used", "not allowed" or "nothing to move", and the site keeps working. With `WP_DEBUG` on, the error is logged.
- A `key` already taken by a built-in product is ignored.

## Methods on `GemOffload\Manager`

A file is named by `\GemOffload\Ref::of( $context, $id )` plus an optional variant.

| Method | Returns |
|---|---|
| `available()` | Whether storage is connected and switched on |
| `upload( $path, $ref, $opts )` | Item or `WP_Error`. Queued; `sync => true` uploads now |
| `status( $ref, $variant )` | `pending`, `uploading`, `synced`, `failed`, `deleting` or `none` |
| `url( $ref, $variant )` | Public URL, or null (private, or not synced) |
| `access_url( $ref, $variant )` | Link for a private file that checks access on each click, or null |
| `temporary_url( $ref, $opts )` | Signed URL or `WP_Error`. Create it after your own check and redirect; never print it |
| `local_copy( $ref, $variant )` | Readable path or `WP_Error`. Works on the front end. Use within the request |
| `find_by_path( $path )` | Item or null |
| `url_for_path( $path )` | Cloud or access-checked URL, or null |
| `items( $args )` | `[ 'items' => Item[], 'total' => int ]`; args `context`, `id`, `status`, `page`, `per_page` |
| `delete( $ref )` | Deletes every variant from the bucket (queued) |

## Rules

- A private upload without a usable private bucket returns `gemoffload_no_private_bucket`. Keep your local behaviour.
- A changed file is stored under a new key; the old object is deleted. Call `upload()` again after you rewrite a file.
- Never save a cloud URL in your data. Resolve it when you print it.
- With `remove_local`, read files through `local_copy()`.

## Actions

| Hook | Arguments |
|---|---|
| `gemoffload/loaded` | `$version` |
| `gemoffload/uploaded` | `$item` |
| `gemoffload/upload_failed` | `$item`, `$error` |
| `gemoffload/settings_saved` | `$new`, `$old` |

## Filters

| Filter | Value, then arguments |
|---|---|
| `gemoffload/can_access` | `bool $allowed`, `$item`. Runs after `can_access`, for every private link |
| `gemoffload/url` | public URL, `$item` |
| `gemoffload/object_key` | key, `$vars` |
| `gemoffload/object_headers` | headers, `$item` |
| `gemoffload/path_prefix` | prefix |
| `gemoffload/third_party_integrations` | array of integration arrays (see above). Add yours to the array you are given; it already holds the ones GemOffload ships for Tutor LMS |
| `gemoffload/should_offload` | bool: offload this public media file, `$attachment_id`, `$path`. Asked only before anything of it is stored; private files are not asked about |
| `gemoffload/temporary_url_ttl` | seconds, `$item` |
| `gemoffload/private_delivery_mode` | `redirect` or `stream`, `$item` |
| `gemoffload/multipart_threshold` | bytes, `$item` |
| `gemoffload/old_address_works` | bool: missing files of this type reach WordPress, `$extension` |
| `gemoffload/download_on_demand` | bool: restore removed media originals when WordPress asks for the path |
