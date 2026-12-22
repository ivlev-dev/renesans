<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use Renesans\Filesystem\FileMetadata;
use Renesans\Filesystem\PathNormalizer;

/**
 * Lists S3 objects and directories with pagination.
 *
 * @internal
 */
final class S3ObjectLister
{
    public function __construct(
        private readonly S3RequestSender $sender,
        private readonly S3PathResolver $paths,
        private readonly S3ErrorMapper $errors,
        private readonly S3XmlParser $xml,
    ) {
    }

    /**
     * @return iterable<FileMetadata>
     */
    public function listContents(string $directory = '', bool $recursive = false): iterable
    {
        $directoryNormalized = PathNormalizer::normalize($directory);
        $directoryKey = $directoryNormalized === '' ? '' : $this->paths->objectKey($directoryNormalized);
        $listPrefix = $directoryKey === '' ? '' : $directoryKey . '/';
        $delimiter = $recursive ? null : '/';
        $token = null;
        $seen = [];
        $page = 0;

        do {
            $result = $this->fetchListPage($listPrefix, $delimiter, $token);

            foreach ($result['entries'] as $entry) {
                $key = $entry['key'];
                if ($key === $listPrefix) {
                    continue;
                }

                $isDirectory = str_ends_with($key, '/');
                $relative = $this->paths->storagePathFromKey($key);
                if ($relative === null) {
                    continue;
                }

                if ($isDirectory) {
                    $relative = rtrim($relative, '/');
                }

                if ($relative === '') {
                    continue;
                }

                $marker = ($isDirectory ? 'd:' : 'f:') . $relative;
                if (isset($seen[$marker])) {
                    continue;
                }
                $seen[$marker] = true;

                yield new FileMetadata(
                    $relative,
                    $isDirectory ? 0 : $entry['size'],
                    $entry['lastModified'],
                    null,
                    $isDirectory,
                    null,
                );
            }

            foreach ($result['commonPrefixes'] as $commonPrefix) {
                $relative = $this->paths->storagePathFromKey($commonPrefix);
                if ($relative === null) {
                    continue;
                }

                $relative = rtrim($relative, '/');
                if ($relative === '') {
                    continue;
                }

                $marker = 'd:' . $relative;
                if (isset($seen[$marker])) {
                    continue;
                }
                $seen[$marker] = true;

                yield new FileMetadata($relative, 0, 0, null, true, null);
            }

            $token = $result['nextToken'];
            $page++;

            if (!$result['truncated'] || $token === null || $token === '' || $page > 10000) {
                break;
            }
        } while (true);
    }

    /**
     * @return list<string>
     */
    public function listObjectKeys(string $keyPrefix): array
    {
        $keys = [];
        $token = null;
        $page = 0;

        do {
            $result = $this->fetchListPage($keyPrefix, null, $token);
            foreach ($result['entries'] as $entry) {
                $keys[] = $entry['key'];
            }

            $token = $result['nextToken'];
            $page++;
            if (!$result['truncated'] || $token === null || $token === '' || $page > 10000) {
                break;
            }
        } while (true);

        return $keys;
    }

    /**
     * @return array{
     *     entries: list<array{key: string, size: int, lastModified: int}>,
     *     commonPrefixes: list<string>,
     *     nextToken: ?string,
     *     truncated: bool
     * }
     */
    private function fetchListPage(string $prefix, ?string $delimiter, ?string $continuationToken): array
    {
        $query = ['list-type' => '2'];
        if ($prefix !== '') {
            $query['prefix'] = $prefix;
        }
        if ($delimiter !== null) {
            $query['delimiter'] = $delimiter;
        }
        if ($continuationToken !== null && $continuationToken !== '') {
            $query['continuation-token'] = $continuationToken;
        }

        $response = $this->sender->send('GET', $this->paths->bucketRawPath(), $query, [], null);
        $this->errors->assertSuccessful($response);

        return $this->xml->parseListPage((string) $response->getBody());
    }
}
