<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\PathNormalizer;
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\S3\SigV4Signer;
use Renesans\Filesystem\Upload\UploadManager;
use Renesans\Filesystem\Upload\UploadOptions;
use Renesans\Filesystem\UrlSigner;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class BenchFilesystemNonSeekableStream implements Psr\Http\Message\StreamInterface
{
    private Stream $inner;

    private int $position = 0;

    public function __construct(string $content)
    {
        $this->inner = new Stream($content);
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function detach()
    {
        return $this->inner->detach();
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Stream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $chunk = $this->inner->read($length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = $this->inner->getContents();
        $this->position += strlen($contents);

        return $contents;
    }

    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}

final class BenchFilesystemHttpClient implements ClientInterface
{
    /**
     * @var Closure(RequestInterface): ResponseInterface
     */
    private Closure $handler;

    public function __construct(Closure $handler)
    {
        $this->handler = $handler;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return ($this->handler)($request);
    }
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$tempRoot = sys_get_temp_dir() . '/renesans-bench-fs-' . bin2hex(random_bytes(6));
mkdir($tempRoot, 0777, true);
$cleanup = static function (string $directory) use (&$cleanup): void {
    if (is_link($directory) || is_file($directory)) {
        @unlink($directory);

        return;
    }
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $cleanup($directory . '/' . $entry);
    }
    @rmdir($directory);
};
register_shutdown_function(static function () use ($tempRoot, $cleanup): void {
    $cleanup($tempRoot);
});

$local = new LocalFilesystem($tempRoot);
$local->put('hello.txt', 'hello world');
for ($i = 0; $i < 10; $i++) {
    $local->put('list/file-' . $i . '.txt', 'payload-' . $i);
}

$runBench('filesystem_local_put', 'filesystem', 'LocalFilesystem::put small string with atomic temp file + rename', static function () use ($local): void {
    $local->put('bench-put.txt', 'hello world');
});

$runBench('filesystem_local_get', 'filesystem', 'LocalFilesystem::get 11-byte file', static function () use ($local): void {
    $local->get('hello.txt');
});

$runBench('filesystem_local_exists_size', 'filesystem', 'LocalFilesystem::exists + size for existing file', static function () use ($local): void {
    $local->exists('hello.txt');
    $local->size('hello.txt');
});

$runBench('filesystem_local_list_contents', 'filesystem', 'LocalFilesystem::listContents non-recursive on directory with 10 files', static function () use ($local): void {
    iterator_to_array($local->listContents('list'));
});

$s3Client = new BenchFilesystemHttpClient(static function (RequestInterface $request): ResponseInterface {
    $method = $request->getMethod();
    if ($method === 'GET') {
        $query = $request->getUri()->getQuery();
        if (str_contains($query, 'list-type=2')) {
            return new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
                . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
                . '<Contents><Key>a.txt</Key><LastModified>2023-11-14T22:13:20.000Z</LastModified><Size>5</Size></Contents>'
                . '<Contents><Key>docs/</Key><LastModified>2023-11-14T22:13:20.000Z</LastModified><Size>0</Size></Contents>'
                . '<IsTruncated>false</IsTruncated></ListBucketResult>');
        }

        return new Response(200, ['Content-Type' => 'text/plain'], 'hello');
    }
    if ($method === 'HEAD') {
        return new Response(200, ['Content-Length' => '5', 'Content-Type' => 'text/plain']);
    }
    if ($method === 'DELETE') {
        return new Response(204);
    }

    return new Response(200);
});

$s3 = new S3Filesystem(
    new S3Options(
        bucket: 'bench-bucket',
        accessKey: 'AKID',
        secretKey: 'SECRET',
        region: 'us-east-1',
        endpoint: 'https://localhost:9000',
    ),
    $s3Client,
    static fn (): int => 1_700_000_000,
);

$runBench('filesystem_s3_get', 'filesystem', 'S3Filesystem::get signed GET via fake PSR-18 client', static function () use ($s3): void {
    $s3->get('folder/a b.txt');
});

$runBench('filesystem_s3_put', 'filesystem', 'S3Filesystem::put small string signed PUT via fake client', static function () use ($s3): void {
    $s3->put('folder/a b.txt', 'hello', ['contentType' => 'text/plain']);
});

$runBench('filesystem_s3_head', 'filesystem', 'S3Filesystem::exists signed HEAD via fake client', static function () use ($s3): void {
    $s3->exists('folder/a b.txt');
});

$runBench('filesystem_s3_delete', 'filesystem', 'S3Filesystem::delete signed DELETE via fake client', static function () use ($s3): void {
    $s3->delete('folder/a b.txt');
});

$runBench('filesystem_s3_list', 'filesystem', 'S3Filesystem::listContents list-type=2 XML parse via fake client', static function () use ($s3): void {
    iterator_to_array($s3->listContents());
});

$runBench('filesystem_s3_presigned_url', 'filesystem', 'S3Filesystem::temporaryUrl SigV4 presign', static function () use ($s3): void {
    $s3->temporaryUrl('folder/a b.txt', 3600);
});

$sigV4 = new SigV4Signer('AKID', 'SECRET', 'us-east-1', 'TOKEN');
$sigHeaders = ['host' => 's3.example.com', 'content-type' => 'text/plain', 'x-amz-meta-author' => 'John'];
$sigPayloadHash = hash('sha256', 'payload');

$runBench('filesystem_sigv4_sign_request', 'filesystem', 'SigV4Signer::signRequest fixed headers + query', static function () use ($sigV4, $sigHeaders, $sigPayloadHash): void {
    $sigV4->signRequest('PUT', '/bucket/folder/a b.txt', ['x-id' => 'PutObject'], $sigHeaders, $sigPayloadHash, 1_700_000_000);
});

$runBench('filesystem_sigv4_presign', 'filesystem', 'SigV4Signer::presign fixed path and headers', static function () use ($sigV4): void {
    $sigV4->presign('GET', '/bucket/folder/a b.txt', ['versionId' => '1'], ['host' => 's3.example.com'], 1_700_000_000, 3600);
});

$urlSigner = new UrlSigner('benchmark-secret', 'previous-benchmark-secret');
$signedUrl = $urlSigner->buildUrl('https://cdn.example.com/storage', 'folder/a b.txt', 1_700_003_600, 'GET', ['download' => '1']);
$signature = $signedUrl->signature;

$runBench('filesystem_url_signer_sign', 'filesystem', 'UrlSigner::sign with method and sorted extra', static function () use ($urlSigner): void {
    $urlSigner->sign('folder/a b.txt', 1_700_003_600, 'GET', ['b' => '2', 'a' => '1']);
});

$runBench('filesystem_url_signer_verify', 'filesystem', 'UrlSigner::verify with canonical extra data', static function () use ($urlSigner, $signedUrl, $signature): void {
    $urlSigner->verify('folder/a b.txt', $signature, $signedUrl->expiresAt, 1_700_000_000, 'GET', ['download' => '1']);
});

$uploadManager = new UploadManager($local);
$uploadContent = str_repeat('uploaded content ', 64);
$uploadedFile = new UploadedFile(new Stream($uploadContent), strlen($uploadContent), UPLOAD_ERR_OK, 'bench.txt', 'text/plain');
$uploadOptions = new UploadOptions(allowedExtensions: ['txt'], allowedMimeTypes: ['text/plain'], randomName: false, preserveOriginalName: true);
$uploadCounter = 0;

$runBench('filesystem_upload_store', 'filesystem', 'UploadManager::store seekable UploadedFile to LocalFilesystem with MIME/extension checks (unique name per operation)', static function () use ($uploadManager, $uploadedFile, $uploadOptions, &$uploadCounter): void {
    $uploadManager->store($uploadedFile, 'uploads', 'bench-put-' . $uploadCounter++ . '.txt', $uploadOptions);
});

$runBench('filesystem_upload_store_non_seekable', 'filesystem', 'UploadManager::store non-seekable UploadedFile buffered to php://temp (unique name per operation)', static function () use ($uploadManager, $uploadContent, $uploadOptions, &$uploadCounter): void {
    $file = new UploadedFile(new BenchFilesystemNonSeekableStream($uploadContent), strlen($uploadContent), UPLOAD_ERR_OK, 'bench.txt', 'text/plain');
    $uploadManager->store($file, 'uploads', 'bench-nonseek-' . $uploadCounter++ . '.txt', $uploadOptions);
});

$runBench('filesystem_path_normalizer_fast', 'filesystem', 'PathNormalizer::normalize + normalizeFile + encodePath fast paths', static function (): void {
    PathNormalizer::normalize('folder/sub/file name.txt');
    PathNormalizer::normalizeFile('/folder/sub/file.txt');
    PathNormalizer::encodePath('folder/a b/файл.txt');
});
