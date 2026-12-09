<p align="center">
  <a href="https://github.com/Voyanara/yandex-disk/actions/workflows/ci.yml"><img src="https://github.com/Voyanara/yandex-disk/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/packagist/v/voyanara/yandex-disk" alt="Версия"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/packagist/dependency-v/voyanara/yandex-disk/php" alt="Версия PHP"></a>
  <a href="https://packagist.org/packages/voyanara/yandex-disk"><img src="https://img.shields.io/packagist/dt/voyanara/yandex-disk" alt="Загрузки"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/Voyanara/yandex-disk" alt="Лицензия"></a>
</p>

<p align="center"><b>Русский</b> · <a href="README.en.md">English</a></p>

# voyanara/yandex-disk

Яндекс Диск для PHP 8.4+: SDK REST API, диск Laravel `Storage::disk('yandex')` и адаптер Flysystem v3.
Потоковая загрузка больших файлов, повторы при 429, ожидание асинхронных операций.

Пакет не навязывает сценарий использования. Это может быть выгрузка отчётов, хранилище загрузок пользователей,
бэкапы (например, через `spatie/laravel-backup`), раздача файлов по публичной ссылке или чтение чужих публичных папок.

- **SDK** без привязки к фреймворку: только PSR-интерфейсы (PSR-7, PSR-17, PSR-18), любой HTTP-клиент.
- **Потоки.** Файл не читается в память целиком ни при загрузке, ни при скачивании.
- **Повторы** при 429 и временных сбоях, с учётом `Retry-After`. Изменяющие запросы повторяются только там, где это безопасно.
- **Асинхронные операции** (копирование, перенос и удаление папок, очистка корзины) SDK ждёт сам.
- **Flysystem v3** и **Laravel** (12–13) в том же пакете, подключаются автоматически.
- **Токен защищён:** уходит только на `cloud-api.yandex.net`, не попадает в дампы и исключения.
- **Тесты без сети:** `InMemoryDisk` ведёт себя как настоящий Диск.

Используется только REST API (`cloud-api.yandex.net`). WebDAV не используется и не планируется.

## Содержание

- [Установка](#установка)
- [Получение токена](#получение-токена)
- [Быстрый старт](#быстрый-старт)
- [Возможности SDK](#возможности-sdk)
- [Ошибки](#ошибки)
- [Повторы](#повторы)
- [HTTP-клиент и большие файлы](#http-клиент-и-большие-файлы)
- [Flysystem](#flysystem)
- [Laravel](#laravel)
- [Тестирование](#тестирование)
- [Отличия от контракта Flysystem](#отличия-от-контракта-flysystem)
- [Совместимость версий (BC)](#совместимость-версий-bc)
- [Планы](#планы)
- [Переход с другого пакета](#переход-с-другого-пакета)
- [Лицензия](#лицензия)

## Установка

```bash
composer require voyanara/yandex-disk
```

Нужен PHP 8.4+ и расширение `mbstring`. Для работы нужен любой PSR-18 HTTP-клиент; если его нет в проекте:

```bash
composer require guzzlehttp/guzzle
```

Для Flysystem (в Laravel он уже есть):

```bash
composer require league/flysystem:^3.25.1
```

| | Версии |
|---|---|
| PHP | 8.4, 8.5 |
| Laravel | 12, 13 |
| Flysystem | 3.25.1 и новее 3.x (1.x, 2.x и 4.x не поддерживаются) |

## Получение токена

Нужен OAuth-токен Яндекс ID с правами на Диск. Коротко:

1. Создайте приложение на [oauth.yandex.ru](https://oauth.yandex.ru/).
2. Выберите права. Для работы только в своей папке приложения достаточно `cloud_api:disk.app_folder`
   (папка `Приложения/<имя приложения>`, путь `app:/`). Для всего Диска нужны `cloud_api:disk.read`
   и `cloud_api:disk.write`; для `info()` — ещё `cloud_api:disk.info`.
3. Получите токен и положите его в переменную окружения, например `YANDEX_DISK_TOKEN`.

Подробности и способы получения токена: [быстрый старт в документации Яндекса](https://yandex.ru/dev/disk-api/doc/ru/concepts/quickstart).

## Быстрый старт

```php
use Voyanara\YandexDisk\YandexDisk;

$disk = YandexDisk::create(getenv('YANDEX_DISK_TOKEN'));

$disk->info()->freeSpace();                                   // свободно, байт

$disk->resources()->createFolder('app:/reports', recursive: true);

$disk->transfers()->upload('app:/reports/2026-12.csv', fopen('2026-12.csv', 'rb'));

foreach ($disk->resources()->list('app:/reports') as $item) {
    echo $item->name, ' ', $item->size ?? 0, "\n";
}

$disk->transfers()->downloadTo('app:/reports/2026-12.csv', 'copy.csv');
```

Пути: `disk:/a/b` (весь Диск), `app:/a/b` (папка приложения). `/a/b` и `a/b` означают `disk:/a/b`.
Лишний `/` в конце убирается, сегменты `.` и `..` и пустые имена отклоняются. Вместо строки можно передать
объект `Voyanara\YandexDisk\Disk\Domain\Path` (`Path::fromString()`, `child()`, `parent()`, `name()`).

Группы методов дёшевы: берите их там, где нужно. Обёртка `YandexDisk` неизменяема;
`$disk->withToken($other)` даёт тот же клиент для другого аккаунта.

## Возможности SDK

### Информация о Диске

```php
$info = $disk->info();   // DiskInfo
$info->totalSpace;       // байт
$info->usedSpace;        // байт, корзина включена
$info->freeSpace();
$info->trashSize;        // ?int
$info->maxFileSize;      // ?int: самый большой файл, который можно загрузить
```

В `$info->extra` лежат остальные поля ответа, в том числе `user` (логин, uid): не пишите его в логи.

### Файлы и папки: `resources()`

```php
$resources = $disk->resources();

$resources->get('app:/a.txt');                  // DiskResource: path, type, name, size, md5, sha256, mimeType, ...
$resources->exists('app:/a.txt');               // bool
$resources->list('app:/reports');               // iterable<DiskResource>, страницы читаются лениво
$resources->list('app:/reports', ResourceSort::ModifiedDescending, pageSize: 500);
$resources->createFolder('app:/x/y/z', recursive: true);
$resources->copy('app:/a.txt', 'app:/b.txt', overwrite: true);
$resources->move('app:/b.txt', 'app:/c.txt');
$resources->delete('app:/c.txt');               // по умолчанию в корзину, как в API
$resources->delete('app:/c.txt', permanently: true);
```

- `list()` сначала отдаёт папки, потом файлы, при любой сортировке. Страницы читаются по мере обхода;
  если папка меняется во время обхода, элементы могут повториться или пропасть: API листает по смещению.
- Пути в ответах возвращаются в виде `disk:/Приложения/<имя>/...` даже если вы просили `app:/...`.
- `delete()` отказывается удалять корень (`disk:/`, `app:/`).
- `copy()`, `move()` и `delete()` папок выполняются на сервере асинхронно. Методы SDK блокируются, пока операция не
  закончится ([асинхронные операции](#асинхронные-операции)).

### Загрузка и скачивание: `transfers()`

```php
$transfers = $disk->transfers();

$status = $transfers->upload('app:/big.iso', fopen('big.iso', 'rb'), overwrite: true);
$status;   // UploadStatus::Stored (201, файл на Диске) или UploadStatus::Accepted (202, появится чуть позже)

$transfers->upload('app:/from-stream.bin', $psr7Stream);   // StreamInterface или resource

$stream = $transfers->download('app:/big.iso');            // StreamInterface
$bytes  = $transfers->downloadTo('app:/big.iso', '/tmp/big.iso');   // int, записано байт
```

Большие файлы:

- Тело нигде не превращается в строку. Загрузка и скачивание идут потоком; `downloadTo()` пишет кусками по 64 КиБ.
- Файл на локальный путь пишется во временный файл рядом и подменяет целевой, только когда скачан целиком.
  Сбой не портит существующий файл.
- Тело, которое можно перемотать (файл, `php://temp`), при 429 и сбое загрузчика отправляется заново по новой ссылке.
  Поток, который перемотать нельзя (pipe, сокет), или поток неизвестной длины уходит один раз с
  `Transfer-Encoding: chunked`, без повторов и без буфера на диске.
- Без `overwrite` существующий файл даёт `Conflict`. Родительская папка должна существовать.
- Лимит размера файла аккаунта лежит в `info()->maxFileSize`; превышение даёт `UploadLimitExceeded`.
- Папка скачивается как zip-архив.
- Токен на хосты передачи файлов не отправляется никогда.

См. [HTTP-клиент и большие файлы](#http-клиент-и-большие-файлы): от клиента зависит, действительно ли скачивание идёт потоком.

### Корзина: `trash()`

```php
$trash = $disk->trash();

foreach ($trash->list() as $item) {            // TrashedResource: path (trash:/...), originPath, deleted, ...
    echo $item->name, ' ', $item->originPath, "\n";
}
$trash->restore('trash:/a.txt_1a2b3c', name: 'a-restored.txt', overwrite: false);
$trash->delete('trash:/a.txt_1a2b3c');         // навсегда
$trash->clear();                               // очистить корзину целиком
```

Пути корзины берите из листинга. Перенос в корзину не освобождает место, удаление из корзины освобождает.

### Публикация: `publications()`

```php
$published = $disk->publications()->publish('app:/reports/2026-12.csv');
$published->publicUrl;     // PublicKey со ссылкой https://yadi.sk/..., value() даёт строку
$published->publicKey;

$disk->publications()->unpublish('app:/reports/2026-12.csv');   // ссылки перестают работать

foreach ($disk->publications()->list(ResourceType::File) as $item) { /* PublishedResource */ }
```

`publish()` делает два запроса. Если второй (чтение ссылки) упал, ресурс уже публичен: вызовите `publish()` ещё раз.
Ключ и ссылка дают доступ к ресурсу, поэтому в дампах и исключениях показано только их начало.

### Чужие публичные ресурсы: `publicResources()` и `anonymous()`

```php
use Voyanara\YandexDisk\YandexDisk;

$public = YandexDisk::anonymous();     // без токена вообще

$public->get('https://yadi.sk/d/AaaBbb1122Ccc');                        // PublicResource
$public->list('https://yadi.sk/d/AaaBbb1122Ccc', path: '/photos');      // содержимое папки
$public->downloadTo('https://yadi.sk/d/AaaBbb1122Ccc', '/photos/1.jpg', 'photo.jpg');
$public->download('https://yadi.sk/d/AaaBbb1122Ccc');                   // StreamInterface
```

Ключ можно передать как публичный ключ или как ссылку. `$disk->publicResources()` делает то же самое с вашим токеном
(он уходит только на `cloud-api.yandex.net`); `anonymous()` токен не использует.

### Асинхронные операции

Копирование, перенос и удаление папок, восстановление из корзины и её очистка на сервере идут как операции. Если API
отвечает 202, SDK опрашивает статус сам: паузы растут от 0,5 до 5 секунд, общее ожидание по умолчанию 10 минут
(`operationTimeout` в `YandexDisk::create()`).

- Операция упала: `OperationFailed`. SDK её не повторяет.
- Время вышло: `OperationTimedOut`. Это не ошибка операции: она может ещё завершиться. В исключении есть `operationHref`:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;

try {
    $disk->resources()->copy('app:/huge-folder', 'app:/copy');
} catch (OperationTimedOut $e) {
    $disk->operations()->wait($e->operationHref);   // подождать ещё; status() покажет текущее состояние
}
```

`upload()` операций не опрашивает: он возвращает `Stored` или `Accepted`.

## Ошибки

Все сбои при работе с Яндекс Диском наследуют `Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed`.
Ошибки ввода (кривой путь, токен, ссылка) — `Voyanara\YandexDisk\Shared\Domain\InvalidValue`; они бросаются до запроса.

```
YandexDiskFailed
├── ApiRequestFailed (abstract; status, error, description, apiMessage, payload, retryAfter)
│   ├── Unauthorized          401: токен просрочен или отозван
│   ├── NotFound              404
│   ├── Conflict              409: уже существует или нет родительской папки
│   ├── RateLimitExceeded     429
│   ├── InsufficientStorage   507: нет места (файлы в корзине тоже занимают место)
│   ├── UploadLimitExceeded   413, или 423 при месячном лимите трафика загрузки
│   └── ApiError              всё прочее: 400, 403, 412, 423, 5xx...
├── TransportFailed           ответа нет: соединение, DNS, TLS, таймаут клиента
├── UnexpectedResponse        успешный ответ, который нельзя разобрать
├── OperationFailed           асинхронная операция закончилась как failed
└── OperationTimedOut         SDK перестал ждать; операция может ещё завершиться
```

Исключения `ApiRequestFailed` и `TransportFailed` реализуют `OutcomeMayBeUnknown`. После сбоя изменяющего запроса
(copy, move, delete, upload...) он мог всё же выполниться:

```php
use Voyanara\YandexDisk\Shared\Application\Exception\OutcomeMayBeUnknown;
use Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed;

try {
    $disk->resources()->move('app:/a', 'app:/b');
} catch (YandexDiskFailed $e) {
    if ($e instanceof OutcomeMayBeUnknown && $e->isOutcomeUnknown()) {
        // 5xx или обрыв соединения после отправки: сначала проверьте состояние Диска, потом повторяйте
        $moved = $disk->resources()->exists('app:/b');
    }
    throw $e;
}
```

Свойства исключений API (`error`, `description`, `apiMessage`, `payload`) хранят строки сервера как есть: в них
могут быть управляющие символы и пути пользователя, не выводите их без экранирования. Сообщение исключения
очищено и короткое; токена, заголовков и ссылок передачи файлов в нём нет.

`Unauthorized` может прийти внезапно: Яндекс отзывает токены при смене пароля или выходе «со всех устройств».

## Повторы

Политика по умолчанию: `ExponentialBackoff`, 3 попытки, база 0,5 с, потолок 30 с, полный джиттер.

| Запрос | Что повторяется |
|---|---|
| GET, HEAD | 429, 500, 502, 503, 504, сетевые ошибки |
| PUT, POST, PATCH, DELETE | только 429 |
| Загрузка файла | 429, 500, 502, 503, 504 от загрузчика; сетевая ошибка — только с `overwrite: true`. Каждый повтор получает новую ссылку |
| Скачивание | до выдачи тела: заново с новой ссылкой; после — нет |

Никогда не повторяются: 401, 403, 413, 423, 507 и прочие 4xx. `Retry-After` соблюдается как минимум паузы;
если он больше потолка, SDK сразу бросает `RateLimitExceeded` с `retryAfter`, а не засыпает на час.

```php
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;

YandexDisk::create($token, retry: new ExponentialBackoff(maxAttempts: 5, baseDelay: 1.0, maxDelay: 60.0));
YandexDisk::create($token, retry: new NoRetry());   // например, в очереди, где задачи повторяются сами
```

Свою политику можно написать (`RetryPolicy`), паузы можно подменить через `Sleeper`.

## HTTP-клиент и большие файлы

Подойдёт любой PSR-18 клиент: `YandexDisk::create($token, client: $client)`. Без него SDK найдёт клиент сам.

- **Guzzle.** Если клиент не передан, SDK создаёт Guzzle с `connect_timeout` 10 с и детектором зависания (меньше
  1 байта/с в течение 60 с), но без общего таймаута, который обрывал бы большие файлы. Для потоковой загрузки нужно
  расширение **ext-curl**: без него Guzzle читает тело запроса в строку. Скачивание через Guzzle сначала целиком
  сохраняется в `php://temp` (до 2 МБ в памяти, дальше во временный файл), и `download()` возвращается, когда файл
  получен. Память это не съедает, но диск и время нужны.
- **symfony/http-client** (через PSR-18 мост, например `Psr18Client`): `download()` возвращается сразу и отдаёт
  поток. Поставьте опцию `max_redirects => 0`: SDK сам проверяет каждый хост перенаправления, а токен на них
  не отправляет.
- Переданный клиент SDK не меняет: таймауты настройте сами.

Для файлов в гигабайты берите ext-curl или `symfony/http-client`.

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

Конструктор: `new YandexDiskAdapter(Resources $resources, Transfers $transfers, string|Path $root = 'app:/', bool $trash = false, ?Sleeper $sleeper = null)`.

- `$root` — корень адаптера: все пути Flysystem считаются от него. По умолчанию папка приложения `app:/`.
  Корень всего Диска — `'disk:/'`.
- `$trash` — `true`: `delete()` и `deleteDirectory()` отправляют в корзину вместо удаления навсегда.
- Родительские папки при записи создаются автоматически; перезапись файла разрешена.
- Контрольная сумма: `checksum()` отдаёт md5 по умолчанию, `['checksum_algo' => 'sha256']` даёт sha256.

Отличия от контракта Flysystem — в [отдельном разделе](#отличия-от-контракта-flysystem).

## Laravel

Поддерживаются Laravel 12–13. Пакет подключается автоматически (auto-discovery), `ServiceProvider` вручную
не нужен.

В `.env`:

```dotenv
YANDEX_DISK_TOKEN=...
YANDEX_DISK_ROOT=app:/
```

После этого диск `yandex` уже есть, если вы не объявили свой с таким именем:

```php
use Illuminate\Support\Facades\Storage;

Storage::disk('yandex')->put('reports/2026-12.csv', $csv);
Storage::disk('yandex')->download('reports/2026-12.csv');
```

Токен читается лениво: без него приложение загружается, а ошибка появится при первом обращении к Диску.

### Конфигурация

Файл `config/yandex-disk.php` подключается без публикации. Чтобы изменить его, опубликуйте:

```bash
php artisan vendor:publish --tag=yandex-disk-config
```

| Ключ | По умолчанию | Смысл |
|---|---|---|
| `token` | `env('YANDEX_DISK_TOKEN')` | OAuth-токен |
| `root` | `app:/` (`YANDEX_DISK_ROOT`) | корень диска `yandex` |
| `trash` | `false` | удалять в корзину, а не навсегда |
| `retry` | `attempts` 3, `base_delay` 0.5, `max_delay` 30 | политика повторов, секунды |
| `operation_timeout` | `600` | сколько секунд ждать асинхронную операцию |

### Свои диски

```php
// config/filesystems.php
'disks' => [
    'reports' => [
        'driver' => 'yandex-disk',
        'token'  => env('REPORTS_YANDEX_TOKEN'),   // если не задан, берётся config('yandex-disk.token')
        'root'   => 'app:/reports',
        'trash'  => true,
        'throw'  => true,
    ],
],
```

### SDK из Laravel

```php
Storage::disk('yandex')->client();   // Voyanara\YandexDisk\YandexDisk: доступ к публикациям, корзине, info()
```

Фасад и внедрение зависимостей:

```php
use Voyanara\YandexDisk\Laravel\Facades\YandexDisk;

YandexDisk::info()->freeSpace();
YandexDisk::publications()->publish('app:/reports/2026-12.csv');
```

В контейнере привязаны `YandexDisk` и интерфейсы `Resources`, `Transfers`, `Trash`, `Operations`, `Publications`,
`PublicResources`: просите их в конструкторе.

Свой PSR-18 клиент: привяжите его в контейнере под именем `yandex-disk.http_client`.

```php
$this->app->bind('yandex-disk.http_client', fn () => new \GuzzleHttp\Client(['proxy' => 'http://proxy:3128']));
```

### Команда

```bash
php artisan yandex-disk:status
```

Показывает, задан ли токен, режим (папка приложения или весь Диск), свободное место, `max_file_size` и размер корзины.

### Ссылки

`Storage::disk('yandex')->url()` бросает исключение: публичные ссылки на файлы Яндекс Диск не отдаёт «просто так».
Если нужна публичная ссылка, используйте `publications()->publish()`.

Временные ссылки (`temporaryUrl()`) работают только если вы задали, как их строить. Рецепт: подписанный маршрут
вашего приложения, который отдаёт файл.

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

Подпись защищает параметр `path` от подмены.

## Тестирование

`Voyanara\YandexDisk\Testing\InMemoryDisk` реализует `Resources` и `Transfers` в памяти. Исключения и коды ошибок те
же, что у настоящего Диска; одни и те же контрактные тесты прогоняются и против него, и против реального Диска.

```php
use Voyanara\YandexDisk\Testing\InMemoryDisk;

$disk = new InMemoryDisk();
$service = new ReportExporter($disk, $disk);      // принимает Resources и Transfers

$service->export();

self::assertTrue($disk->exists('app:/reports/2026-12.csv'));
self::assertSame($csv, (string) $disk->download('app:/reports/2026-12.csv'));
```

Отличия от настоящего Диска: `disk:/` и `app:/` — два отдельных дерева; корзины нет (`delete()` удаляет сразу);
папку нельзя скачать (настоящий Диск отдаёт zip); MIME-тип определяется по короткому списку расширений.

Для Flysystem: `new Filesystem(new YandexDiskAdapter($disk, $disk))` работает на `InMemoryDisk` целиком.

## Отличия от контракта Flysystem

Адаптер проходит `FilesystemAdapterTestCase`, но Яндекс Диск не умеет некоторых вещей, а в некоторых местах безопаснее
отойти от поведения по умолчанию. Всё это — осознанные отличия:

- **Видимость не поддерживается.** `visibility()` бросает `UnableToRetrieveMetadata`, `setVisibility()` — `UnableToSetVisibility`.
  Параметр `visibility` в конфиге записи игнорируется: адаптер ничего не публикует. Публичная ссылка делается
  только явно, через `publications()`.
- **Удаление навсегда по умолчанию.** `delete()` и `deleteDirectory()` удаляют безвозвратно; с `trash: true`
  (`'trash' => true` в Laravel) отправляют в корзину. Метод `Resources::delete()` в SDK, наоборот, по умолчанию
  отправляет в корзину, как API. Корзина не освобождает место.
- **Корень не удаляется.** `deleteDirectory()` корня (`''`, `'/'`) отклоняется.
- **Контрольная сумма:** md5 по умолчанию, sha256 по запросу; другие алгоритмы дают `ChecksumAlgoIsNotSupported`.
- **MIME-тип** файла без расширения — `application/octet-stream`.
- **`publicUrl()` и `temporaryUrl()` в 0.1 нет** (в Laravel `temporaryUrl()` настраивается рецептом выше).
- **Запись с ответом 202.** Если загрузчик принял файл (202), но Диск покажет его чуть позже, адаптер ждёт до 10 секунд,
  пока файл появится. Больше нигде SDK такого ожидания не делает.
- Копирование и перенос на тот же путь ничего не делают; удаление несуществующего файла — не ошибка.

## Совместимость версий (BC)

До `1.0.0` публичный API может измениться между минорными версиями; изменения описаны в [CHANGELOG](CHANGELOG.md).
`1.0.0` выйдет после нескольких недель использования без смены API.

Интерфейсы (`Resources`, `Transfers`, `Trash`, `Operations`, `Publications`, `PublicResources`) нужны, чтобы
**пользоваться** SDK и подменять его в тестах. Свои реализации этих интерфейсов обратной совместимостью
не покрыты: в новые версии в интерфейсы могут добавляться методы. Классы `*\Infrastructure\*` — внутренние.

## Планы

0.2 (по порядку важности может поменяться):

- OAuth-команда `yandex-disk:token` для получения токена;
- загрузка по ссылке (upload-ext) и сохранение публичного ресурса на свой Диск (save-to-disk);
- список файлов по типу (files) и последние загруженные (last-uploaded);
- `custom_properties` и управление доступом (`accesses`).

Если по таблице миграции окажется, что что-то из этого нужно сразу, оно поднимется в 0.1.
Позже, по запросам: общие диски (пути `vd:`). Не планируется: админские методы и управление общими дисками.

## Переход с другого пакета

Гайд «Переход с `arhitector/yandex` и `s00d/yandex`», в том числе со старого адаптера Flysystem v1:
[docs/migration.md](docs/migration.md).

## Лицензия

MIT. См. [LICENSE](LICENSE). О найденных уязвимостях сообщайте по [SECURITY.md](SECURITY.md).
