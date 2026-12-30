# Файлы, S3/MinIO и загрузки

Пакет: [`renesans/filesystem`](https://github.com/ivlev-dev/renesans/blob/main/packages/filesystem/README.md). Единый `FilesystemInterface`,
локальный драйвер, S3-совместимый драйвер (AWS S3/MinIO) через PSR-18, подписанные URL и
безопасная загрузка файлов.

## Локальное хранилище

```php
<?php

declare(strict_types=1);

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

$disk->put('docs/hello.txt', 'hello', ['visibility' => 'public']);
$contents = $disk->get('docs/hello.txt');
$stream = $disk->read('docs/hello.txt');

$disk->exists('docs/hello.txt');
$disk->missing('docs/hello.txt');
$disk->size('docs/hello.txt');
$disk->lastModified('docs/hello.txt');
$disk->mimeType('docs/hello.txt');

$disk->makeDirectory('docs/nested');
$disk->copy('docs/hello.txt', 'docs/nested/hello.txt');
$disk->move('docs/nested/hello.txt', 'docs/moved.txt');

foreach ($disk->listContents('docs', true) as $metadata) {
    // $metadata->path, size, lastModified, mimeType, isDirectory, visibility
}

$disk->delete(['docs/hello.txt', 'docs/moved.txt']);
$disk->deleteDirectory('docs');
```

`LocalFilesystem` создаёт корень при необходимости, пишет атомарно (временный файл в целевой
директории, `chmod`, `rename`) и не выпускает наружу symlink-пути. `listContents()` возвращает пути
относительно корня диска. `url($path)` — `baseUrl + / + rawurlencode`-путь, а `temporaryUrl()`
требует `UrlSigner` и добавляет `expires`/`signature`.

## Подписанные URL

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
```

Подпись — HMAC-SHA256 base64url от `METHOD\npath\nexpiresAt\ncanonical-extra`. Проверка использует
`hash_equals`, учитывает метод, путь, срок и дополнительные параметры. `previousSecret` позволяет
ротировать ключ без разлогина уже выданных ссылок.

## S3 / MinIO

```php
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\Visibility;

$s3 = new S3Filesystem(
    new S3Options(
        bucket: 'uploads',
        accessKey: $_ENV['S3_ACCESS_KEY'],
        secretKey: $_ENV['S3_SECRET_KEY'],
        region: 'us-east-1',
        endpoint: 'http://minio:9000', // для AWS можно не указывать
        pathStyle: true,
        prefix: 'app',
        publicBaseUrl: 'https://cdn.example.com',
    ),
    $httpClient, // любой PSR-18 клиент, по умолчанию Renesans\Http\Client\HttpClient
);

$s3->put('docs/hello.txt', 'hello', [
    'contentType' => 'text/plain',
    'visibility' => Visibility::Private,
    'metadata' => ['author' => 'john'],
]);

$url = $s3->url('docs/hello.txt');
$signed = $s3->temporaryUrl('docs/hello.txt', 3600); // GET presigned URL, TTL 1..604800 сек
```

Драйвер поддерживает path-style и virtual-host addressing, `prefix`, сессионный токен, SigV4,
presigned GET, `ListObjectsV2` с пагинацией (виртуальные директории через `delimiter=/`),
`CopyObject`/`DeleteObject`, пакетное удаление до 1000 ключей. Ошибки XML S3 приходят как
`S3Exception` с `statusCode()`, `errorCode()`, `requestId()`; отсутствие объекта — `FileNotFoundException`.
Для тестов достаточно передать fake PSR-18 клиент и `clock`.

## Загрузка файлов

```php
use Renesans\Filesystem\Upload\UploadManager;
use Renesans\Filesystem\Upload\UploadOptions;
use Renesans\Filesystem\Visibility;

$uploads = new UploadManager($disk);

$stored = $uploads->store($uploadedFile, 'uploads', null, new UploadOptions(
    maxSize: 5 * 1024 * 1024,
    allowedExtensions: ['jpg', 'png', 'pdf'],
    deniedExtensions: ['php', 'phtml'],
    allowedMimeTypes: ['image/jpeg', 'image/png', 'application/pdf'],
    deniedMimeTypes: [],
    randomName: true,
    preserveOriginalName: false,
    visibility: Visibility::Private,
    putOptions: ['permissions' => 0600],
));

$stored->path;
$stored->originalName;
$stored->size;
$stored->mimeType;
$stored->url;
```

`UploadManager` проверяет статус загрузки, лимит размера (включая потоковые не-seekable потоки через
`php://temp`), MIME по содержимому через `finfo`, расширения, санитизирует имя и разрешает коллизии
суффиксами `-1`, `-2`, ... Запись идёт потоково через `writeStream()`.

## Безопасность путей

`PathNormalizer::normalize()` заменяет `\` на `/`, убирает ведущие `/`, пустые сегменты и `.`,
запрещает `..`, NUL-байты и Windows-пути дисков. `normalizeFile()` дополнительно запрещает пустой
путь, `encodePath()` кодирует сегменты через `rawurlencode`.

Исключения наследуются от `FilesystemException`: `FileNotFoundException`, `UnableToReadFileException`,
`UnableToWriteFileException`, `UnableToDeleteFileException`, `InvalidPathException`,
`InvalidConfigurationException`, `S3Exception`, `UploadException` (`InvalidUploadException`,
`UploadTooLargeException`).

## Ограничения

- `temporaryUrl()` S3 ограничен TTL 1..604800 секунд и подписывает только GET.
- S3-директории виртуальные: `makeDirectory()` создаёт zero-byte объект с `/` на конце.
- Проверка symlink выполняется локальным драйвером; S3 не имеет symlink-семантики.
- `UploadManager` не антивирус и не декодирует изображения — это проверка типа/размера/имени.
- Для приватных бакетов выдавайте `temporaryUrl()`, а не постоянный `url()`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/filesystem/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/filesystem
```
