<?php

declare(strict_types=1);

namespace Renesans\Http;

use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Server\Connection;

final class UpgradeContext
{
    private bool $accepted = false;

    /**
     * @internal
     */
    public function __construct(
        private readonly ServerRequestInterface $request,
        private readonly Connection $connection,
        private readonly string $bufferedData,
        private readonly bool $includeDateHeader = true,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getBufferedData(): string
    {
        return $this->bufferedData;
    }

    public function accept(ResponseInterface $response): void
    {
        if ($this->accepted) {
            throw new LogicException('Upgrade response has already been sent');
        }

        $this->accepted = true;
        $options = new HttpServerOptions(includeDateHeader: $this->includeDateHeader);
        $tokens = [];

        foreach ($this->request->getHeader('Connection') as $value) {
            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        ResponseSerializer::send(
            $response,
            $options,
            $this->connection,
            $this->request->getMethod(),
            $this->request->getProtocolVersion(),
            $tokens,
        );
    }

    public function isAccepted(): bool
    {
        return $this->accepted;
    }
}
