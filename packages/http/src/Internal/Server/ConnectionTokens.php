<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\ServerRequest;

/**
 * Extracts normalized Connection header tokens from a server request.
 *
 * @internal
 */
final class ConnectionTokens
{
    /**
     * @return list<string>
     */
    public static function from(ServerRequestInterface $request): array
    {
        if ($request instanceof ServerRequest) {
            $headerMap = $request->getHeaderMap();
            $values = $headerMap['connection']['values'] ?? [];
        } elseif (\method_exists($request, 'getHeaderMap')) {
            /** @var array<string, array{name: string, values: list<string>}> $headerMap */
            $headerMap = $request->getHeaderMap();
            $values = $headerMap['connection']['values'] ?? [];
        } else {
            $values = $request->getHeader('Connection');
        }

        $tokens = [];

        foreach ($values as $value) {
            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
