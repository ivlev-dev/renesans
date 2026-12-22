<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

/**
 * Deletes S3 objects in batches (up to 1000 keys per request).
 *
 * @internal
 */
final class S3BatchDeleter
{
    public function __construct(
        private readonly S3RequestSender $sender,
        private readonly S3PathResolver $paths,
        private readonly S3ErrorMapper $errors,
    ) {
    }

    /**
     * @param list<string> $keys
     */
    public function deleteObjects(array $keys): void
    {
        foreach (array_chunk($keys, 1000) as $chunk) {
            $body = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Delete xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Quiet>true</Quiet>';

            foreach ($chunk as $key) {
                $body .= '<Object><Key>' . htmlspecialchars($key, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</Key></Object>';
            }

            $body .= '</Delete>';

            $response = $this->sender->send(
                'POST',
                $this->paths->bucketRawPath(),
                ['delete' => ''],
                [
                    'content-type' => 'application/xml',
                    'content-md5' => base64_encode(md5($body, true)),
                ],
                $body,
            );
            $this->errors->assertSuccessful($response);
            $this->errors->assertBodyHasNoErrors($response, 'S3 delete failed');
        }
    }
}
