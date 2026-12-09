# Migrating from arhitector/yandex and s00d/yandex

[Русский](migration.md)

A guide for those who use `arhitector/yandex` (classes `Arhitector\Yandex\Disk`, `Disk\Resource\Closed` and so on),
its fork `s00d/yandex`, or the old adapter `arhitector/yandex-disk-flysystem` (Flysystem v1).

## Do you need to migrate

Honestly: if all you need is for your code to run on PHP 8.4, `s00d/yandex` is enough. It installs on 8.4, the API
is the same, and you rewrite nothing.

Move to `voyanara/yandex-disk` if you need:

- `Storage::disk('yandex')` in Laravel 12-13 and a Flysystem v3 adapter (the old adapter works only with Flysystem v1);
- streaming uploads and downloads of large files, with no reading into memory;
- retries on 429 and waiting for asynchronous operations out of the box;
- typed objects instead of arrays and clear exceptions (`NotFound`, `Conflict`, `RateLimitExceeded`...);
- token protection: it goes only to `cloud-api.yandex.net`;
- any PSR-18 client instead of a hard-wired one.

There is no compatibility layer and there will not be one: you rewrite the calls. The amount is usually small: there
are few methods, and they match the REST API methods.

## What changes overall

- **Requirements:** PHP 8.4+ (the old package: PHP 5.6+/7). REST API only, no WebDAV.
- **Groups instead of one "Resource".** Instead of a `Closed` resource with methods for every case there are three
  groups: `resources()` (metadata, folders, copying), `transfers()` (contents) and `trash()`; plus `publications()`
  and `publicResources()`.
- **Paths.** The same `disk:/...` and `app:/...`; `/a` and `a` mean `disk:/a`.
- **Blocking.** Copying, moving and deleting folders wait for completion themselves; no manual polling of operations.
- **Errors.** Exceptions extend `YandexDiskFailed`. "Does it exist" is `exists()`, not a caught exception.
- **Deleting.** `delete()` moves to the Trash by default (like the API); for good is `permanently: true`.

## Mapping table

The right column is exact: it comes from this package's code. The left column is written from memory of the public
API of `arhitector/yandex` 1.x and may differ in your version or in the fork: check against your own code.

| Before (`arhitector/yandex`) | After (`voyanara/yandex-disk`) |
|---|---|
| `$disk = new Disk($token)` | `$disk = YandexDisk::create($token)` |
| `$disk->getTotalSpace()` | `$disk->info()->totalSpace` |
| `$disk->getUsedSpace()` | `$disk->info()->usedSpace` |
| `$disk->getFreeSpace()` (difference) | `$disk->info()->freeSpace()` |
| `$disk->getTrashSize()` | `$disk->info()->trashSize` |
| `$disk->getResource('disk:/a.txt')` (metadata) | `$disk->resources()->get('disk:/a.txt')` |
| `$resource->has()` | `$disk->resources()->exists('disk:/a.txt')` |
| `$disk->getResources($limit, $offset)` / `$folder->items` | `$disk->resources()->list('disk:/folder')` (lazy iteration, pages handled for you) |
| `$resource->create()` for a folder | `$disk->resources()->createFolder('disk:/dir', recursive: true)` |
| `$resource->upload($localPath, $overwrite)` | `$disk->transfers()->upload('disk:/a.txt', fopen($localPath, 'rb'), overwrite: true)` |
| `$resource->download($localPath, $overwrite)` | `$disk->transfers()->downloadTo('disk:/a.txt', $localPath)` (a stream: `download()`) |
| `$resource->copy($path, $overwrite)` | `$disk->resources()->copy($from, $to, overwrite: true)` |
| `$resource->move($path, $overwrite)` | `$disk->resources()->move($from, $to, overwrite: true)` |
| `$resource->delete($permanently)` | `$disk->resources()->delete($path, permanently: true)` |
| `$resource->publish()` | `$disk->publications()->publish($path)` (`->publicUrl`) |
| `$resource->unpublish()` | `$disk->publications()->unpublish($path)` |
| list of published resources | `$disk->publications()->list()` |
| `$disk->getTrashResources()` | `$disk->trash()->list()` |
| `$trashResource->restore($name, $overwrite)` | `$disk->trash()->restore($trashPath, name: $name, overwrite: $overwrite)` |
| `$trashResource->delete()` | `$disk->trash()->delete($trashPath)` |
| `$disk->cleanTrash()` | `$disk->trash()->clear()` |
| a public resource by key (`Opened`) | `YandexDisk::anonymous()->get($key)`, `->list()`, `->downloadTo()` |
| waiting for an operation by hand | not needed; after a timeout `$disk->operations()->wait($e->operationHref)` |
| `catch (NotFoundException)` and the like | `catch (NotFound)`; all errors: `catch (YandexDiskFailed)` |

What the old package has and 0.1 does not yet (planned for 0.2): upload by URL (upload-ext), saving a public
resource to your Disk (save-to-disk), a file list by type and recently uploaded files, `custom_properties`, access
management, OAuth helpers. If you need any of these at once, open an issue: it moves the item into 0.1.

### Example

Before (schematic):

```php
$disk = new Arhitector\Yandex\Disk($token);
$resource = $disk->getResource('disk:/reports/a.csv');
if (!$resource->has()) {
    $resource->upload(__DIR__ . '/a.csv');
}
$resource->download(__DIR__ . '/copy.csv', true);
```

After:

```php
$disk = Voyanara\YandexDisk\YandexDisk::create($token);
if (!$disk->resources()->exists('disk:/reports/a.csv')) {
    $disk->transfers()->upload('disk:/reports/a.csv', fopen(__DIR__ . '/a.csv', 'rb'));
}
$disk->transfers()->downloadTo('disk:/reports/a.csv', __DIR__ . '/copy.csv');
```

The parent folder must exist for an upload: call `resources()->createFolder($folder, recursive: true)` when needed.

## The old Flysystem v1 adapter to ours

`arhitector/yandex-disk-flysystem` works with Flysystem v1. Our adapter is for Flysystem v3 (3.25.1+). If you also
move from Flysystem v1 to v3, that is two steps: upgrade Flysystem (see its upgrade guide) and replace the adapter.

```php
use League\Flysystem\Filesystem;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create($token);
$filesystem = new Filesystem(new YandexDiskAdapter($disk->resources(), $disk->transfers(), root: 'disk:/'));
```

Notice:

- **The root.** By default the adapter root is `app:/` (the application folder). If the old adapter worked with the
  whole Disk, pass `root: 'disk:/'` (or the subfolder you need) and a token with `disk.read`/`disk.write` rights.
- **Visibility is not supported:** `setVisibility()`/`visibility()` throw, the `visibility` option is ignored, and the
  adapter publishes nothing. If you published files through visibility, use `$disk->publications()->publish()`.
- **Delete is permanent** by default; `trash: true` moves to the Trash.
- Other differences: [README, "Differences from the Flysystem contract"](../README.en.md#differences-from-the-flysystem-contract).

You can keep both packages installed side by side during the migration: the core of `voyanara/yandex-disk` does not
conflict with the old Flysystem v1 adapter; our own adapter needs Flysystem 3.

### Laravel

Instead of registering a driver by hand with `Storage::extend(...)`, set `YANDEX_DISK_TOKEN` and use
`Storage::disk('yandex')`. Your own disks: `'driver' => 'yandex-disk'` in `config/filesystems.php`:
[README, Laravel](../README.en.md#laravel).

## Checklist

1. `composer require voyanara/yandex-disk` (needs PHP 8.4+).
2. The token: the same OAuth token works if the rights are the same.
3. Replace the calls using the table; keep the paths as they are.
4. Replace exception handling: `NotFound`, `Conflict`, `YandexDiskFailed`.
5. Replace the Flysystem adapter; check the root, visibility and deletion.
6. Run your tests on `InMemoryDisk`: [README, "Testing"](../README.en.md#testing).
7. Remove `arhitector/yandex` / `s00d/yandex`.
