# renesans/filesystem

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Файловые абстракции Renesans: единый интерфейс хранилища, локальный драйвер, S3-совместимый драйвер (AWS S3/MinIO) через PSR-18, подписанные URL, загрузка файлов и безопасная работа с путями.

## Установка

Пакет уже подключён в корневом `composer.json` как path-репозиторий. Для отдельного подключения:

```json
{
    "require": {
        "renesans/filesystem": "^0.1.0"
    }
}
```

Требования: PHP 8.6, `ext-openssl`, `ext-fileinfo`, `ext-dom`, PSR-7/PSR-18.

## FilesystemInterface

```php
use Renesans\Filesystem\FilesystemInterface;

$fs->put('docs/hello.txt', 'hello', ['visibility' => 'public']);
$fs->writeStream('docs/stream.txt', $stream);
$fs->putFile('docs/copy.txt', '/path/to/source.txt');

$contents = $fs->get('docs/hello.txt');
$stream = $fs->read('docs/hello.txt');

$fs->exists('docs/hello.txt');
$fs->missing('docs/hello.txt');
$fs->size('docs/hello.txt');
$fs->lastModified('docs/hello.txt');
$fs->mimeType('docs/hello.txt');

$fs->makeDirectory('docs/nested');
$fs->copy('docs/hello.txt', 'docs/nested/hello.txt');
$fs->move('docs/nested/hello.txt', 'docs/moved.txt');

foreach ($fs->listContents('docs', true) as $metadata) {
    // FileMetadata: path, size, lastModified, mimeType, isDirectory, visibility
}

$fs->delete(['docs/hello.txt', 'docs/moved.txt']);
$fs->deleteDirectory('docs');
```

`listContents()` возвращает пути относительно корня диска (с учётом `directory`), а не относительно переданной директории. `url()` и `temporaryUrl()` возвращают строку URL.

## Локальный драйвер

```php
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\UrlSigner;

$signer = new UrlSigner($_ENV['FILESYSTEM_SIGNING_KEY']);
$disk = new LocalFilesystem(
    root: '/var/www/storage/app',
    baseUrl: 'https://example.com/storage',
    signer: $signer,
    filePermissions: 0644,
    directoryPermissions: 0755,
);
```

Особенности:

- корень создаётся автоматически (`createRoot: true`), путь канонизируется через `realpath`;
- запись атомарная: временный файл в целевой директории, `chmod`, затем `rename`; при ошибке временный файл удаляется;
- опции `permissions` (int) и `visibility` (`public` → `0644`, `private` → `0600`) задают права файла;
- symlink-проверка не позволяет выйти за пределы root при чтении, записи, копировании, листинге и удалении; ссылки, ведущие наружу, отклоняются или пропускаются при листинге;
- `deleteDirectory()` рекурсивно удаляет содержимое, не следует по symlink-директориям и запрещает удаление корня;
- `url($path)` возвращает `baseUrl + / + urlencoded-path` (если `baseUrl` не задан — путь от `/`);
- `temporaryUrl($path, $expires)` требует `UrlSigner` и возвращает ссылку с query-параметрами `expires` и `signature`. Проверку ссылки выполняет приложение:

```php
$query = [];
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);

$valid = $signer->verify(
    path: $storagePath,
    signature: (string) ($query['signature'] ?? ''),
    expiresAt: (int) ($query['expires'] ?? 0),
    now: time(),
    method: $_SERVER['REQUEST_METHOD'],
);
```

## S3 / MinIO

Драйвер использует PSR-18 `ClientInterface`, по умолчанию — `Renesans\Http\Client\HttpClient`. Поддерживаются path-style (MinIO) и virtual-host addressing, prefix, сессионный токен, ACL, `Content-Type`, метаданные `x-amz-meta-*`.

```php
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\Visibility;

$options = new S3Options(
    bucket: 'uploads',
    accessKey: $_ENV['S3_ACCESS_KEY'],
    secretKey: $_ENV['S3_SECRET_KEY'],
    region: 'us-east-1',
    endpoint: 'http://minio:9000', // для AWS можно не указывать; HTTP требует allowInsecureHttp: true или useSsl: false
    allowInsecureHttp: true,       // явный opt-in для localhost/dev plaintext MinIO
    pathStyle: true,
    prefix: 'app',
    publicBaseUrl: 'https://cdn.example.com',
);

$s3 = new S3Filesystem($options, $httpClient, clock: null);

$s3->put('docs/hello.txt', 'hello', [
    'contentType' => 'text/plain',
    'visibility' => Visibility::Private,
    'metadata' => ['author' => 'john'],
]);

$url = $s3->url('docs/hello.txt');          // publicBaseUrl или endpoint URL
$signed = $s3->temporaryUrl('docs/hello.txt', 3600); // GET presigned URL, TTL 1..604800 сек
```

Подпись запросов — AWS Signature Version 4:

- канонизация URI/query/headers, `x-amz-date`, `x-amz-content-sha256`, `Authorization`;
- presigned GET через query-параметры `X-Amz-Algorithm`, `X-Amz-Credential`, `X-Amz-Date`, `X-Amz-Expires`, `X-Amz-SignedHeaders`, `X-Amz-Signature`;
- TTL ограничен 604800 секундами (7 дней); `DateTimeInterface` или int (Unix timestamp либо относительный TTL в секундах) для `temporaryUrl()`;
- `listContents()` использует `ListObjectsV2`: `delimiter=/` для нерекурсивного листинга, `prefix` и `continuation-token` для пагинации; директории в S3 виртуальные, `makeDirectory()` создаёт zero-byte объект с ключом, оканчивающимся на `/`;
- `copy()` использует `CopyObject` (`x-amz-copy-source`), `move()` — `CopyObject` + `DeleteObject`; `deleteDirectory()` — пакетный `DeleteObjects` (до 1000 ключей на запрос, с `Content-MD5`);
- ошибки XML (`Code`, `Message`, `RequestId`) преобразуются в `S3Exception` с `statusCode()`, `errorCode()`, `requestId()`; 404 на чтение/HEAD — `FileNotFoundException`.

Для тестов без реального S3 передайте fake PSR-18 клиент и, при необходимости, clock:

```php
$s3 = new S3Filesystem($options, $fakeClient, static fn(): int => 1_700_000_000);
```

## Подписанные URL

`UrlSigner` формирует HMAC-SHA256 подпись в base64url без padding от payload `METHOD\npath\nexpiresAt\ncanonical-extra`:

```php
use Renesans\Filesystem\UrlSigner;

$signer = new UrlSigner(secret: 'new-secret', previousSecret: 'old-secret');

$signature = $signer->sign('files/a.pdf', time() + 600, 'GET', ['download' => '1']);
$valid = $signer->verify(
    path: 'files/a.pdf',
    signature: $signature,
    expiresAt: time() + 600,
    now: time(),
    method: 'GET',
    extra: ['download' => '1'],
);

$signed = $signer->buildUrl(
    baseUrl: 'https://example.com/private',
    path: 'files/a.pdf',
    expiresAt: time() + 600,
    method: 'GET',
    extra: ['download' => '1'],
);
$signed->url;        // URL с expires, signature и extra
$signed->expiresAt;
$signed->signature;
```

Проверка использует `hash_equals`, учитывает метод, путь, срок действия и дополнительные параметры, отклоняет path traversal. `previousSecret` позволяет плавно ротировать ключ: подписи старым ключом продолжают проверяться.

## Загрузка файлов

`UploadManager` работает с любым PSR-7 `UploadedFileInterface`:

```php
use Renesans\Filesystem\Upload\UploadManager;
use Renesans\Filesystem\Upload\UploadOptions;
use Renesans\Filesystem\Visibility;

$uploads = new UploadManager($disk);

$options = new UploadOptions(
    maxSize: 5 * 1024 * 1024,
    allowedExtensions: ['jpg', 'png', 'pdf'],
    deniedExtensions: ['php', 'phtml'],
    allowedMimeTypes: ['image/jpeg', 'image/png', 'application/pdf'],
    deniedMimeTypes: [],
    randomName: true,
    preserveOriginalName: false,
    visibility: Visibility::Private,
    putOptions: ['permissions' => 0600],
);

$stored = $uploads->store($uploadedFile, 'uploads', null, $options);
// либо массивом опций:
// $uploads->store($uploadedFile, 'uploads', null, ['maxSize' => 1048576, 'allowedExtensions' => ['txt']]);

$stored->path;
$stored->originalName;
$stored->size;
$stored->mimeType;
$stored->url;
```

Поведение:

- статус загрузки проверяется до чтения потока: `UPLOAD_ERR_INI_SIZE`/`UPLOAD_ERR_FORM_SIZE` → `UploadTooLargeException`, остальные ошибки → `InvalidUploadException`;
- размер проверяется по `getSize()` и по фактическому размеру потока; для не-`seekable` потоков данные буферизуются в `php://temp` с контролем лимита (без загрузки больших файлов в память);
- MIME определяется по содержимому через `finfo`, а не по заявленному клиентом типу; поддерживаются точные значения и шаблоны вида `image/*`;
- имя по умолчанию генерируется случайно (`random_bytes` hex + расширение); при `preserveOriginalName` или явном `name` выполняется санитизация: удаляются каталоги, управляющие символы, множественные расширения сводятся к одному (`evil.php.jpg` → `evil_php.jpg`), расширение нормализуется в нижний регистр;
- при коллизии имени добавляется суффикс `-1`, `-2`, ...;
- запись выполняется потоково через `FilesystemInterface::writeStream()`, поэтому локальный диск не загружает файл целиком в память.

## Безопасность путей

`PathNormalizer::normalize()`:

- заменяет `\` на `/`, убирает ведущие `/`, пустые сегменты и `.`;
- запрещает `..` в любом сегменте, NUL-байты и Windows-пути вида `C:/...`;
- `normalizeFile()` дополнительно запрещает пустой путь;
- `encodePath()` кодирует каждый сегмент через `rawurlencode`.

Локальный драйвер дополнительно проверяет `realpath` существующих предков и цели на нахождение внутри root, защищаясь от symlink-выхода. S3-драйвер нормализует ключи и применяет `prefix` только после проверки.

## Исключения

Все исключения наследуются от `Renesans\Filesystem\Exception\FilesystemException` (`RuntimeException`):

- `FileNotFoundException`
- `UnableToReadFileException`
- `UnableToWriteFileException`
- `UnableToDeleteFileException`
- `InvalidPathException`
- `InvalidConfigurationException`
- `S3Exception` (`statusCode()`, `errorCode()`, `requestId()`)
- `UploadException` → `InvalidUploadException`, `UploadTooLargeException`

## Сервис-провайдер (Application)

[`FilesystemServiceProvider`](../application-bindings/src/Filesystem/FilesystemServiceProvider.php) регистрирует диски и
`UploadManager` из секции `filesystem`:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Filesystem\FilesystemInterface;
use Renesans\Bindings\Filesystem\FilesystemServiceProvider;
use Renesans\Filesystem\Upload\UploadManager;

$app = new Application(__DIR__, new Config([
    'filesystem' => [
        'default' => 'public',
        // 'signer' => UrlSigner instance or service id,
        // 'signing_key' => 'secret',
        // 'previous_signing_key' => null,
        'aliases' => [
            'cdn' => 's3',
        ],
        'disks' => [
            'public' => [
                'driver' => 'local',
                'root' => dirname(__DIR__) . '/storage/app/public',
                'base_url' => 'https://example.com/storage',
                'file_permissions' => 0644,
                'directory_permissions' => 0755,
                'create_root' => true,
                // 'signing_key' => 'per-disk-secret',
                // 'previous_signing_key' => null,
                // 'signer' => UrlSigner instance or service id,
            ],
            's3' => [
                'driver' => 's3',
                'bucket' => 'uploads',
                'access_key' => 'AKID',
                'secret_key' => 'SECRET',
                'region' => 'us-east-1',
                'endpoint' => 'http://minio:9000', // для AWS можно не указывать
                'allow_insecure_http' => true, // явный opt-in для dev plaintext MinIO
                'session_token' => null,
                'path_style' => true,
                'prefix' => 'app',
                'public_base_url' => 'https://cdn.example.com',
                'use_ssl' => true,
                'default_acl' => '',
                // 'client' => PSR-18 client instance or service id,
            ],
        ],
    ],
]), new Env());

$app->register(new FilesystemServiceProvider());
$app->boot();

$disk = $app->get(FilesystemInterface::class); // default-диск
$uploads = $app->get(UploadManager::class);
```

- Без секции `filesystem` создаётся локальный диск `local` с корнем `basePath('storage/app')`.
  Если диск один, он становится диском по умолчанию; при нескольких дисках без `default`
  используется `local`, если он есть, иначе требуется явный `default`.
- Для каждого диска регистрируются сервисы `filesystem.disk.<name>` и `<name>`
  (если id `<name>` не занят). `FilesystemInterface` и класс диска по умолчанию
  (`LocalFilesystem`/`S3Filesystem`) — алиасы default-диска. Алиасы из `filesystem.aliases`
  доступны как `filesystem.disk.<alias>` и `<alias>`.
- `local`: `root` (обязателен), `base_url`, `file_permissions`, `directory_permissions`,
  `create_root`, а также `signer` (инстанс/сервис) или `signing_key`/`previous_signing_key`.
  Корневой `filesystem.signing_key` регистрирует общий `UrlSigner`, который используется локальными
  дисками без собственной подписи.
- `s3`/`minio`: `bucket`, `access_key`, `secret_key` (обязательны), `region`, `endpoint`,
  `session_token`, `path_style`, `prefix`, `public_base_url`, `use_ssl`, `default_acl`, `allow_insecure_http`, `client`
  (инстанс `ClientInterface` или id сервиса). `endpoint`/`public_base_url` валидируются: только `http`/`https`, без credentials/query/fragment; `http://` требует явного `allow_insecure_http: true` или `use_ssl: false` (dev opt-in). Без `client` используется зарегистрированный в
  контейнере `ClientInterface`, иначе `Renesans\Http\Client\HttpClient`, если пакет установлен.
- `UploadManager` создаётся для default-диска. Любой готовый сервис (`FilesystemInterface`,
  `filesystem.disk.<name>`/`<name>`, `UploadManager`, `UrlSigner`) можно зарегистрировать в DI
  заранее — провайдер не перезаписывает существующую регистрацию.

Некорректная конфигурация даёт `Renesans\Filesystem\Exception\InvalidConfigurationException`.
Для самостоятельного подключения пакету нужна зависимость `renesans/application`
(`renesans/http-client` опционален и нужен только как fallback-клиент для S3).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Filesystem
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/filesystem
```

Покрыты: `PathNormalizer`, `LocalFilesystem` (CRUD, потоки, атомарная запись, права, директории, листинг, copy/move, URL, traversal/symlink-защита, ошибки), `SigV4Signer` (официальный вектор AWS, канонизация, presign), `S3Filesystem` с fake PSR-18 (подписанные запросы, path-style/virtual-host, prefix, GET/PUT/HEAD/DELETE, list XML и пагинация, copy/move, batch delete, ошибки XML, presigned URL, TTL), `UrlSigner` (подпись/проверка, tamper, expiry, method, ротация), `UploadManager` (успешные загрузки, allow/deny расширений и MIME, размер, имена и коллизии, traversal, ошибки статусов, не-seekable потоки).
