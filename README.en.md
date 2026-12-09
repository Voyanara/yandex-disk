<p align="center">
  <img src="art/banner.svg" alt="voyanara/yandex-disk — Yandex Disk for PHP 8.4+" width="100%">
</p>

<h3 align="center">Yandex Disk for PHP 8.4+: SDK, Laravel disk and Flysystem v3 adapter in one package</h3>

<p align="center">
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/packagist/v/voyanara/yandex-disk?style=for-the-badge&label=packagist&color=3b5bfd" alt="Packagist"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/badge/PHP-8.4%20%7C%208.5-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.4 | 8.5"></a>
  <a href="#laravel"><img src="https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 12 | 13"></a>
  <a href="#flysystem"><img src="https://img.shields.io/badge/Flysystem-v3-8b5cf6?style=for-the-badge" alt="Flysystem v3"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Voyanara/yandex-disk?style=for-the-badge&color=2ea44f" alt="License"></a>
</p>
<p align="center">
  <a href="https://github.com/Voyanara/yandex-disk/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/Voyanara/yandex-disk/ci.yml?branch=main&style=for-the-badge&label=tests&logo=github" alt="CI"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk/stats"><img src="https://img.shields.io/packagist/dt/voyanara/yandex-disk?style=for-the-badge&color=0f9b8e" alt="Downloads"></a>
  <a href="#"><img src="https://img.shields.io/badge/coverage-98.8%25-2ea44f?style=for-the-badge" alt="Coverage 98.8%"></a>
  <a href="phpstan.neon.dist"><img src="https://img.shields.io/badge/PHPStan-level%20max-4F5B93?style=for-the-badge" alt="PHPStan level max"></a>
  <a href="#"><img src="https://img.shields.io/badge/API-25%2F25%20methods-ffcc33?style=for-the-badge&labelColor=121a3a" alt="API 25/25"></a>
</p>

<p align="center">
  🌐 <a href="README.md">Русский</a> · <b>English</b>
  &nbsp;&nbsp;|&nbsp;&nbsp;
  <a href="#quick-start">Quick start</a> ·
  <a href="#laravel">Laravel</a> ·
  <a href="#flysystem">Flysystem</a> ·
  <a href="#errors">Errors</a> ·
  <a href="#testing">Testing</a>
</p>

```bash
composer require voyanara/yandex-disk
```

## What's inside

| | |
|---|---|
| 📦 **The whole API of a personal Disk** | All 25 methods: files, metadata and custom properties, upload by URL, the Trash, publishing and access settings, other people's public resources. All are checked on a real Disk except `changeSettings()`: the API takes it only in Yandex 360 organisations. |
| 🌊 **Streams** | A file is never read into memory whole, neither on upload nor on download. Even 50 GB. |
| 🔁 **Retries** | On 429 and temporary failures, honouring `Retry-After`. Changing requests are repeated only where it is safe. |
| ⏳ **Async operations** | Copying, moving and deleting folders, emptying the Trash: the SDK waits until they end. |
| 🧩 **Laravel and Flysystem** | `Storage::disk('yandex')` in Laravel 12-13 and a Flysystem v3 adapter in the same package, enabled automatically. |
| 🔐 **The token is protected** | It goes only to `cloud-api.yandex.net` and does not end up in dumps, logs or exceptions. |
| 🧪 **Tests without a network** | `InMemoryDisk` behaves like the real Disk and passes the same contract tests. |
| 🪶 **Lean** | The core runs on PSR interfaces (PSR-7, PSR-17, PSR-18): any HTTP client works. |

The package does not push a use case: exporting reports, storing user uploads, backups, sharing files by a public
link or reading other people's public folders. Only the REST API (`cloud-api.yandex.net`) is used, no WebDAV.

## Contents

- [Installation](#installation)
- [Getting a token](#getting-a-token)
- [Quick start](#quick-start)
- [SDK features](#sdk-features)
- [Errors](#errors)
- [Retries](#retries)
- [HTTP client and large files](#http-client-and-large-files)
- [Flysystem](#flysystem)
- [Laravel](#laravel)
- [Testing](#testing)
- [Differences from the Flysystem contract](#differences-from-the-flysystem-contract)
- [Backward compatibility (BC)](#backward-compatibility-bc)
- [Roadmap](#roadmap)
- [License](#license)

## Installation

```bash
composer require voyanara/yandex-disk
```

Needs PHP 8.4+ and `mbstring`. Any PSR-18 HTTP client is required; if your project has none:

```bash
composer require guzzlehttp/guzzle
```

For Flysystem (Laravel already ships it):

```bash
composer require league/flysystem:^3.25.1
```

| | Versions |
|---|---|
| PHP | 8.4, 8.5 |
| Laravel | 12, 13 |
| Flysystem | 3.25.1 and newer 3.x (1.x, 2.x and 4.x are not supported) |

## Getting a token

You need a Yandex ID OAuth token with Disk rights. In short:

1. Create an application at [oauth.yandex.com](https://oauth.yandex.com/).
2. Pick the rights. To work only in the application folder, `cloud_api:disk.app_folder` is enough
   (the folder `Applications/<app name>`, path `app:/`) for working with files. For the whole Disk you need
   `cloud_api:disk.read` and `cloud_api:disk.write`. If you use `info()` or `php artisan yandex-disk:status`, add
   `cloud_api:disk.info`: both call `GET /v1/disk`, and without that right the answer is 403
   (the `status` command prints a hint).
3. Get the token and keep it in an environment variable, for example `YANDEX_DISK_TOKEN`.

Details and ways to get a token: [the quick start of the Yandex documentation](https://yandex.ru/dev/disk-api/doc/ru/concepts/quickstart) (in Russian).

## Quick start

```php
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create(getenv('YANDEX_DISK_TOKEN'));

$disk->info()->freeSpace();                                   // free bytes

$disk->resources()->createFolder('app:/reports', recursive: true);

$disk->transfers()->upload('app:/reports/2026-12.csv', fopen('2026-12.csv', 'rb'));

foreach ($disk->resources()->list('app:/reports') as $item) {
    echo $item->name, ' ', $item->size ?? 0, "\n";
}

$disk->transfers()->downloadTo('app:/reports/2026-12.csv', 'copy.csv');
```

Paths: `disk:/a/b` (the whole Disk), `app:/a/b` (the application folder). `/a/b` and `a/b` mean `disk:/a/b`.
A trailing `/` is dropped; the segments `.` and `..` and empty names are rejected. Instead of a string you can pass
a `Voyanara\YandexDisk\Disk\Domain\Path` (`Path::fromString()`, `child()`, `parent()`, `name()`).

The method groups are cheap: take them where you need them. `YandexDisk` is immutable;
`$disk->withToken($other)` gives the same client for another account.

## SDK features

### Disk information

```php
$info = $disk->info();   // DiskInfo
$info->totalSpace;       // bytes
$info->usedSpace;        // bytes, the Trash included
$info->freeSpace();
$info->trashSize;        // ?int
$info->maxFileSize;      // ?int: the largest file you can upload
```

`$info->extra` holds the other fields of the answer, including `user` (login, uid): keep it out of logs.

### Files and folders: `resources()`

```php
$resources = $disk->resources();

$resources->get('app:/a.txt');                  // DiskResource: path, type, name, size, md5, sha256, mimeType, ...
$resources->exists('app:/a.txt');               // bool
$resources->list('app:/reports');               // iterable<DiskResource>, pages are read lazily
$resources->list('app:/reports', ResourceSort::ModifiedDescending, pageSize: 500);
$resources->createFolder('app:/x/y/z', recursive: true);
$resources->copy('app:/a.txt', 'app:/b.txt', overwrite: true);
$resources->move('app:/b.txt', 'app:/c.txt');
$resources->delete('app:/c.txt');               // to the Trash by default, like the API
$resources->delete('app:/c.txt', permanently: true);

$resources->setCustomProperties('app:/a.txt', ['project' => 'alpha', 'old' => null]);   // null removes a key
$resources->files([MediaType::Image]);          // iterable<DiskResource>: every file of the Disk, flat
$resources->lastUploaded(20);                   // list<DiskResource>: most recent uploads, newest first
```

- `list()` returns folders first and files after, whatever the sort. Pages are read as you iterate; if the folder
  changes meanwhile, items may repeat or be skipped: the API pages by offset.
- Paths in answers come back as `disk:/Приложения/<name>/...` even if you asked for `app:/...`.
- `delete()` refuses a root (`disk:/`, `app:/`).
- `setCustomProperties()` adds to the existing properties. Values are strings, numbers or booleans; the whole
  request object takes up to 1024 characters. Properties come back in `DiskResource::$customProperties` of any
  listing.
- `files()` gives every file of the Disk (only the application folder with an `app_folder` token), read lazily.
  `lastUploaded()` has no paging in the API: only the first `$limit` files.
- Copying, moving and deleting folders run on the server asynchronously. The SDK methods block until the operation
  ends ([asynchronous operations](#asynchronous-operations)).

### Uploads and downloads: `transfers()`

```php
$transfers = $disk->transfers();

$status = $transfers->upload('app:/big.iso', fopen('big.iso', 'rb'), overwrite: true);
$status;   // UploadStatus::Stored (201, the file is on the Disk) or UploadStatus::Accepted (202, it will appear shortly)

$transfers->upload('app:/from-stream.bin', $psr7Stream);   // StreamInterface or a resource

$stream = $transfers->download('app:/big.iso');            // StreamInterface
$bytes  = $transfers->downloadTo('app:/big.iso', '/tmp/big.iso');   // int, bytes written

$transfers->uploadFromUrl('app:/cat.png', 'https://example.com/cat.png');   // the Disk downloads it, the SDK waits
```

Large files:

- A body is never turned into a string. Uploads and downloads stream; `downloadTo()` writes in 64 KiB chunks.
- A local file is written under a temporary name next to it and replaces the target only when complete.
  A failure leaves an existing file as it was.
- A body that can be rewound (a file, `php://temp`) is sent again with a fresh link after 429 or an uploader failure.
  A stream that cannot be rewound (a pipe, a socket) is sent once with `Transfer-Encoding: chunked`, without
  retries and without a buffer on disk. A rewindable stream of unknown length also goes with
  `Transfer-Encoding: chunked`, but it is retried.
- Without `overwrite` an existing file gives `Conflict`. The parent folder must exist.
- The account's file size limit is in `info()->maxFileSize`; going over it gives `UploadLimitExceeded`.
- A folder is downloaded as a zip archive.
- `uploadFromUrl()`: the Disk fetches the file itself, it does not pass through your server. There is no overwrite
  (`Conflict`), and when the Disk cannot download it you get `OperationFailed`: it does not try again.
  `followRedirects: false` stops the Disk at a redirect.
- The token is never sent to file transfer hosts.

See [HTTP client and large files](#http-client-and-large-files): whether a download really streams depends on the client.

### The Trash: `trash()`

```php
$trash = $disk->trash();

foreach ($trash->list() as $item) {            // TrashedResource: path (trash:/...), originPath, deleted, ...
    echo $item->name, ' ', $item->originPath, "\n";
}
$trash->restore('trash:/a.txt_1a2b3c', name: 'a-restored.txt', overwrite: false);
$trash->delete('trash:/a.txt_1a2b3c');         // for good
$trash->clear();                               // empty the whole Trash
```

Take Trash paths from the listing. Moving to the Trash does not free space; deleting from it does.

### Publications: `publications()`

```php
$published = $disk->publications()->publish('app:/reports/2026-12.csv');
$published->publicUrl;     // a PublicKey holding https://yadi.sk/..., value() gives the string
$published->publicKey;

$disk->publications()->unpublish('app:/reports/2026-12.csv');   // the links stop working

foreach ($disk->publications()->list(ResourceType::File) as $item) { /* PublishedResource */ }
```

`publish()` makes two requests. If the second one (reading the link) fails, the resource is already public: call
`publish()` again. The key and the link give access to the resource, so dumps and exceptions show only their start.

Access settings:

```php
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;

$publications = $disk->publications();

$settings = $publications->settings('app:/report.pdf');           // PublicSettings: availableUntil, accesses, hasPassword
$publications->availableSettings('app:/report.pdf')->allows(PublicRight::ReadWithPassword);

$publications->changeSettings('app:/report.pdf', password: 'S3cret', accesses: [
    PublicAccess::everyone(PublicRight::ReadWithPassword),        // by link, with a password
    PublicAccess::user('1130000066112030', PublicRight::Write),    // an employee of a Yandex 360 organisation
]);
```

- The API returns the password in plain text; the SDK keeps only `hasPassword`.
- `changeSettings()` is documented for Yandex 360 organisations. On a personal Disk the API refuses it: 400 for
  `accesses`, 404 for a lifetime (checked 09.12.2026). We have not checked it in an organisation.
- The documentation does not say whether `accesses` replace the list or add to it, nor whether `available_until` is
  a lifetime in seconds (its table) or a Unix time (its example). The SDK sends the values as given.

### Other people's public resources: `publicResources()` and `anonymous()`

```php
use Voyanara\YandexDisk\YandexDisk;

$public = YandexDisk::anonymous();     // no token at all

$public->get('https://yadi.sk/d/AaaBbb1122Ccc');                        // PublicResource
$public->list('https://yadi.sk/d/AaaBbb1122Ccc', path: '/photos');      // folder contents
$public->downloadTo('https://yadi.sk/d/AaaBbb1122Ccc', '/photos/1.jpg', 'photo.jpg');
$public->download('https://yadi.sk/d/AaaBbb1122Ccc');                   // StreamInterface
```

Pass the resource as a public key or as a link. `$disk->publicResources()` does the same with your token (it goes
only to `cloud-api.yandex.net`); `anonymous()` uses no token.

Save someone's public file to your Disk (needs a token):

```php
$disk->publicResources()->saveToDisk('https://yadi.sk/d/AaaBbb1122Ccc', name: 'report.pdf', folder: 'disk:/Inbox');
```

By default the file goes to the Downloads folder under its own name. The SDK waits when the Disk saves it
asynchronously.
These API methods (like the access settings) do not understand `app:/…` paths: for them the SDK first reads the
real path `disk:/Приложения/<name>/…` (one more request).

### Asynchronous operations

Copying, moving and deleting folders, restoring from the Trash and emptying it run on the server as operations. When
the API answers 202, the SDK polls the status itself: pauses grow from 0.5 to 5 seconds, the total wait is 10 minutes
by default (`operationTimeout` in `YandexDisk::create()`).

- The operation failed: `OperationFailed`. The SDK does not repeat it.
- Time ran out: `OperationTimedOut`. This is not an operation error: it may still finish. The exception has `operationHref`:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;

try {
    $disk->resources()->copy('app:/huge-folder', 'app:/copy');
} catch (OperationTimedOut $e) {
    $disk->operations()->wait($e->operationHref);   // wait again; status() shows the current state
}
```

`upload()` does not poll operations: it returns `Stored` or `Accepted`.

## Errors

Every failure while talking to Yandex Disk extends `Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed`.
Input errors (a bad path, token or link) are `Voyanara\YandexDisk\Shared\Domain\InvalidValue`; they are thrown before any request.

```
YandexDiskFailed
├── ApiRequestFailed (abstract; status, error, description, apiMessage, payload, retryAfter)
│   ├── Unauthorized          401: the token expired or was revoked
│   ├── NotFound              404
│   ├── Conflict              409: already exists, or the parent folder is missing
│   ├── RateLimitExceeded     429
│   ├── InsufficientStorage   507: no free space (files in the Trash take space too)
│   ├── UploadLimitExceeded   413, or 423 on the monthly upload traffic limit
│   └── ApiError              everything else: 400, 403, 412, 423, 5xx...
├── TransportFailed           no answer: connection, DNS, TLS, a timeout of the client
├── UnexpectedResponse        a success answer that cannot be used
├── OperationFailed           an asynchronous operation ended as failed
└── OperationTimedOut         the SDK stopped waiting; the operation may still finish
```

`ApiRequestFailed` and `TransportFailed` implement `OutcomeMayBeUnknown`. After a failed changing request
(copy, move, delete, upload...) it may still have been applied:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OutcomeMayBeUnknown;
use Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed;

try {
    $disk->resources()->move('app:/a', 'app:/b');
} catch (YandexDiskFailed $e) {
    if ($e instanceof OutcomeMayBeUnknown && $e->isOutcomeUnknown()) {
        // 5xx or a broken connection after sending: check the state of the Disk before repeating
        $moved = $disk->resources()->exists('app:/b');
    }
    throw $e;
}
```

The properties of API exceptions (`error`, `description`, `apiMessage`, `payload`) keep the server's strings as they
are: they may contain control characters and user paths, so do not print them unescaped. The exception message is
cleaned and short; it holds no token, headers or file transfer links.

`Unauthorized` can come out of the blue: Yandex revokes tokens when the password is changed or the user signs out
everywhere.

## Retries

The default policy is `ExponentialBackoff`: 3 attempts, base 0.5 s, ceiling 30 s, full jitter.

| Request | What is repeated |
|---|---|
| GET, HEAD | 429, 500, 502, 503, 504, network errors |
| PUT, POST, PATCH, DELETE | 429 only |
| Upload | 429, 500, 502, 503, 504 from the uploader; a network error only with `overwrite: true` and a body that can be rewound. Every repetition gets a new link |
| Download | before the body is handed out: again with a new link; after that: no |

Never repeated: 401, 403, 413, 423, 507 and other 4xx. `Retry-After` is honoured as a minimum pause; if it is above
the ceiling, the SDK does not sleep for an hour but throws at once an exception with `retryAfter`: for 429 it is
`RateLimitExceeded`, for 503 it is `ApiError` (its `retryAfter` is set too).

```php
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;

YandexDisk::create($token, retry: new ExponentialBackoff(maxAttempts: 5, baseDelay: 1.0, maxDelay: 60.0));
YandexDisk::create($token, retry: new NoRetry());   // for example in a queue where jobs retry themselves
```

You can write your own policy (`RetryPolicy`); pauses can be replaced through `Sleeper`.

## HTTP client and large files

Any PSR-18 client works: `YandexDisk::create($token, client: $client)`. Without one the SDK discovers a client.

- **Guzzle.** When no client is given, the SDK builds Guzzle with `connect_timeout` 10 s and a stall detector (less
  than 1 byte/s for 60 s), but with no total timeout that would cut large files. Streaming uploads need
  **ext-curl**: without it Guzzle reads the request body into a string. A download through Guzzle is first saved
  whole into `php://temp` (up to 2 MB in memory, then a temporary file), and `download()` returns when the file has
  arrived. That does not eat memory, but it needs disk and time.
- **symfony/http-client** (through a PSR-18 bridge such as `Psr18Client`): `download()` returns at once and gives a
  stream. Set the option `max_redirects => 0`: the SDK checks every redirect host itself and does not send the
  token to them.
- A client you pass is not changed by the SDK: set its timeouts yourself.

For files of gigabytes use ext-curl or `symfony/http-client`.

## Flysystem

```php
use League\Flysystem\Filesystem;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create(getenv('YANDEX_DISK_TOKEN'));

$filesystem = new Filesystem(new YandexDiskAdapter($disk->resources(), $disk->transfers()));

$filesystem->write('reports/2026-12.csv', $csv);
$stream = $filesystem->readStream('reports/2026-12.csv');
```

Constructor: `new YandexDiskAdapter(Resources $resources, Transfers $transfers, string|Path $root = 'app:/', bool $trash = false, ?Sleeper $sleeper = null)`.

- `$root` is the root of the adapter: all Flysystem paths are relative to it. By default it is the application folder `app:/`.
  The root of the whole Disk is `'disk:/'`.
- `$trash`: `true` makes `delete()` and `deleteDirectory()` move to the Trash instead of deleting for good.
- Parent folders are created on write, copy and move; overwriting a file is allowed.
- Reading, copying, moving and `delete()` check the type first (one more request): they do not treat a folder as a
  file, see [the differences](#differences-from-the-flysystem-contract).
- Listings are lazy, pages of 100 items are read by offset. If you change a folder of more than one page while
  iterating it, collect the listing first: `iterator_to_array($adapter->listContents(...))` or
  `$filesystem->listContents(...)->toArray()`.
- Checksum: `checksum()` gives md5 by default, `['checksum_algo' => 'sha256']` gives sha256.

Differences from the Flysystem contract are in [their own section](#differences-from-the-flysystem-contract).

## Laravel

Laravel 12-13 is supported. The package is enabled by auto-discovery; you need not register the `ServiceProvider`.

In `.env`:

```dotenv
YANDEX_DISK_TOKEN=...
YANDEX_DISK_ROOT=app:/
```

After that the `yandex` disk exists, unless you declared one with that name yourself:

```php
use Illuminate\Support\Facades\Storage;

Storage::disk('yandex')->put('reports/2026-12.csv', $csv);
Storage::disk('yandex')->download('reports/2026-12.csv');
```

The token is read lazily: the application boots without it, and the error (`MissingToken`) appears at the first use
of the client or the disk.

### Configuration

The file `config/yandex-disk.php` is merged without publishing. To change it, publish it:

```bash
php artisan vendor:publish --tag=yandex-disk-config
```

| Key | Default | Meaning |
|---|---|---|
| `token` | `env('YANDEX_DISK_TOKEN')` | OAuth token |
| `root` | `app:/` (`YANDEX_DISK_ROOT`) | root of the `yandex` disk: must start with `app:/`, `disk:/` or `/`; a bare `backups` is refused (it would silently mean the whole Disk) |
| `trash` | `false` (`YANDEX_DISK_TRASH`) | delete to the Trash instead of for good |
| `retry` | `attempts` 3, `base_delay` 0.5, `max_delay` 30 | retry policy, seconds; `attempts` = 1 switches retries off. Variables `YANDEX_DISK_RETRY_ATTEMPTS`, `YANDEX_DISK_RETRY_BASE_DELAY`, `YANDEX_DISK_RETRY_MAX_DELAY` |
| `operation_timeout` | `600` (`YANDEX_DISK_OPERATION_TIMEOUT`) | seconds to wait for an asynchronous operation |

### Your own disks

```php
// config/filesystems.php
'disks' => [
    'reports' => [
        'driver' => 'yandex-disk',
        'token'  => env('REPORTS_YANDEX_TOKEN'),   // when missing, config('yandex-disk.token') is used
        'root'   => 'app:/reports',
        'trash'  => true,
        'throw'  => true,
    ],
],
```

Options of a disk: `token`, `root`, `trash` (each falls back to `config/yandex-disk.php`), and Laravel's `prefix`
and `read-only`.

- A disk with its own token gets its own client with the same retries and timeouts; the `client()` of that disk works
  with its token. A disk with the package token needs no client of its own: it takes the shared one.
- `prefix` becomes part of the root: `root` `app:/reports` and `prefix` `2026` give `app:/reports/2026`. `scoped`
  disks work the same way:

```php
'tenant' => ['driver' => 'scoped', 'disk' => 'yandex', 'prefix' => 'tenants/1'],
```

  The automatically added `yandex` disk sets `'directory_separator' => '/'`. If the parent of a `scoped` disk is a
  disk of your own with the `yandex-disk` driver, set `directory_separator` there too.

- `'read-only' => true` makes the disk read-only. It needs `league/flysystem-read-only`
  (`composer require league/flysystem-read-only`), as for any Laravel disk; without it you get a `LogicException`.
- The token and `prefix` are not kept in the config of the adapter itself (`dd(Storage::disk('yandex'))`).

### The SDK from Laravel

```php
Storage::disk('yandex')->client();   // Voyanara\YandexDisk\YandexDisk: publications, the Trash, info()
```

The facade and dependency injection:

```php
use Voyanara\YandexDisk\Laravel\Facades\YandexDisk;

YandexDisk::info()->freeSpace();
YandexDisk::publications()->publish('app:/reports/2026-12.csv');
```

The container binds `YandexDisk` and the interfaces `Resources`, `Transfers`, `Trash`, `Operations`, `Publications`
and `PublicResources`: ask for them in a constructor.

`YandexDisk` is built at first use and is then one per application. A custom PSR-18 client: bind it in the
container as `yandex-disk.http_client` (the constant `YandexDiskServiceProvider::HTTP_CLIENT`) before the client is
first used. Binding anything but a PSR-18 client gives a `LogicException`.

```php
$this->app->bind('yandex-disk.http_client', fn () => new \GuzzleHttp\Client(['proxy' => 'http://proxy:3128']));
```

### The command

```bash
php artisan yandex-disk:status
```

Checks the token and root of `config/yandex-disk.php`, that is the package client (container and facade). The root
is parsed as a path: an invalid root gives an error. The command calls `GET /v1/disk`, so the token needs
`cloud_api:disk.info` (or `disk.read`); on 403 it prints a hint. It shows the mode (application folder or whole
Disk, from the parsed path), total, used and free space, `max_file_size` and the Trash size.
Disks with a token or root of their own are not checked. The token itself is never printed.

### Links

`Storage::disk('yandex')->url()` throws: Yandex Disk does not hand out public file links "just so". If you need a
public link, use `publications()->publish()`.

Temporary links (`temporaryUrl()`) work only when you define how to build them. The recipe: a signed route of your
application that serves the file.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

Route::get('/yandex-download', fn (Request $request) => Storage::disk('yandex')->download((string) $request->query('path')))
    ->middleware('signed')
    ->name('yandex.download');

Storage::disk('yandex')->buildTemporaryUrlsUsing(
    fn (string $path, \DateTimeInterface $expiration, array $options) => URL::temporarySignedRoute(
        'yandex.download', $expiration, ['path' => $path],
    ),
);

$url = Storage::disk('yandex')->temporaryUrl('reports/2026-12.csv', now()->addMinutes(15));
```

The signature protects the `path` parameter from tampering.

## Testing

`Voyanara\YandexDisk\Testing\InMemoryDisk` implements `Resources` and `Transfers` in memory. Exceptions and error
codes are those of the real Disk; the same contract tests run against it and against a real Disk.

```php
use Voyanara\YandexDisk\Testing\InMemoryDisk;

$disk = new InMemoryDisk();
$service = new ReportExporter($disk, $disk);      // takes Resources and Transfers

$service->export();

self::assertTrue($disk->exists('app:/reports/2026-12.csv'));
self::assertSame($csv, (string) $disk->download('app:/reports/2026-12.csv'));
```

Differences from the real Disk: `disk:/` and `app:/` are two separate trees; there is no Trash (`delete()` deletes
at once); a folder cannot be downloaded (the real Disk sends a zip); MIME and media types come from a short list
of extensions; `uploadFromUrl()` is not supported (it throws `LogicException`).

For Flysystem: `new Filesystem(new YandexDiskAdapter($disk, $disk))` works on `InMemoryDisk` completely.

## Differences from the Flysystem contract

The adapter passes `FilesystemAdapterTestCase`, but Yandex Disk cannot do some things, and in some places it is safer
to depart from the default behaviour. All of these are deliberate:

- **Visibility is not supported.** `visibility()` throws `UnableToRetrieveMetadata`, `setVisibility()` throws
  `UnableToSetVisibility`. The `visibility` write option is ignored: the adapter never publishes anything. A public
  link is made only explicitly, through `publications()`.
- **Delete is permanent by default.** `delete()` and `deleteDirectory()` delete for good; with `trash: true`
  (`'trash' => true` in Laravel) they move to the Trash. The SDK method `Resources::delete()`, by contrast, moves
  to the Trash by default, like the API. The Trash does not free space.
- **The root is not deleted.** `deleteDirectory()` of the root (`''`, `'/'`) is refused.
- **The type is checked first** (one more request per operation):
  - `read()` and `readStream()` of a folder give `UnableToReadFile`, not a zip archive as `Transfers::download()` does;
  - `copy()` and `move()` of a folder, or onto an existing folder, are refused (`UnableToCopyFile`,
    `UnableToMoveFile`): otherwise the Disk would replace the folder and everything in it with the file;
  - `delete()` of a folder gives `UnableToDeleteFile`: folders have `deleteDirectory()`. A file is deleted with an
    md5 check (when the Disk reports a checksum), so only the file that was checked goes, not one put in its place meanwhile.
- **Listings are lazy**, pages are read by offset. Deleting or adding items while iterating a folder of more than one
  page (100 items) skips or repeats items: collect the listing first (`iterator_to_array()`, `->toArray()`).
- **Checksum:** md5 by default, sha256 on request; other algorithms give `ChecksumAlgoIsNotSupported`.
- **MIME type** of a file without an extension is `application/octet-stream`.
- **No `publicUrl()` and `temporaryUrl()`** (in Laravel `url()` throws, and `temporaryUrl()` is set up with the recipe above).
- **A write answered with 202.** When the uploader took the file (202) but the Disk shows it a little later, the
  adapter waits up to 10 seconds until the file is visible. The SDK itself does not wait for read-after-write anywhere else.
- Copying and moving an existing file onto the same path do nothing; deleting a missing file or folder is not an error.

## Backward compatibility (BC)

The package follows [Semantic Versioning](https://semver.org/): the public API does not break within `1.x`; breaking
changes may come only in `2.0.0`. Changes are listed in the [CHANGELOG](CHANGELOG.md).

The interfaces (`Resources`, `Transfers`, `Trash`, `Operations`, `Publications`, `PublicResources`) exist so that
you can **consume** the SDK and replace it in tests. Your own implementations of these interfaces are not covered
by backward compatibility: methods may be added to the interfaces in new versions. Classes in `*\Infrastructure\*`
are internal.

## Roadmap

1.0 covers all 25 methods of a personal Disk. Next, in minor versions: the OAuth command `yandex-disk:token` to get
a token and access settings right in `publish()` (now a separate `changeSettings()`).
Later, on request: shared disks (`vd:` paths). Not planned: admin methods and managing shared disks.

## License

MIT. See [LICENSE](LICENSE). Report vulnerabilities as described in [SECURITY.md](SECURITY.md).
