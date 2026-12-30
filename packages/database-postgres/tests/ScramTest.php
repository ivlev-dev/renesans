<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\Internal\Scram;

final class ScramTest extends TestCase
{
    private const SERVER_FIRST = 'r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,'
        . 's=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096';

    private const CLIENT_FINAL = 'c=biws,'
        . 'r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,'
        . 'p=dHzbZapWIk4jUhN+Ute9ytag9zjfMHgsqmmiz7AndVQ=';

    #[Test]
    public function matchesRfc7677ScramSha256Vector(): void
    {
        $scram = new Scram('user', 'pencil', 'rOprNGfwEbeRWgbNEkqO');
        self::assertSame('n,,n=user,r=rOprNGfwEbeRWgbNEkqO', $scram->clientFirstMessage());
        self::assertSame(self::CLIENT_FINAL, $scram->handleServerFirst(self::SERVER_FIRST));
        $scram->verifyServerFinal('v=6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=');
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function escapesUsername(): void
    {
        self::assertSame('a=3Db=2Cc', Scram::escapeUsername('a=b,c'));

        $scram = new Scram('a=b,c', 'secret', 'nonce');
        self::assertSame('n,,n=a=3Db=2Cc,r=nonce', $scram->clientFirstMessage());
    }

    #[Test]
    public function generatesUniqueNoncesByDefault(): void
    {
        $first = new Scram('user', 'password');
        $second = new Scram('user', 'password');
        self::assertNotSame($first->clientFirstMessage(), $second->clientFirstMessage());
    }

    #[Test]
    public function rejectsServerNonceThatDoesNotExtendClientNonce(): void
    {
        $scram = new Scram('user', 'pencil', 'rOprNGfwEbeRWgbNEkqO');

        $this->expectException(ConnectionException::class);
        $scram->handleServerFirst('r=othernonce,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096');
    }

    #[Test]
    public function rejectsMalformedServerFirstMessage(): void
    {
        $scram = new Scram('user', 'pencil', 'nonce');

        $this->expectException(ConnectionException::class);
        $scram->handleServerFirst('r=nonceserver,s=notbase64!,i=4096');
    }

    #[Test]
    public function rejectsWrongServerSignature(): void
    {
        $scram = new Scram('user', 'pencil', 'rOprNGfwEbeRWgbNEkqO');
        $scram->handleServerFirst(self::SERVER_FIRST);

        $this->expectException(ConnectionException::class);
        $scram->verifyServerFinal('v=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
    }

    #[Test]
    public function rejectsServerErrorDuringFinal(): void
    {
        $scram = new Scram('user', 'pencil', 'rOprNGfwEbeRWgbNEkqO');
        $scram->handleServerFirst(self::SERVER_FIRST);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('invalid-proof');
        $scram->verifyServerFinal('e=invalid-proof');
    }

    #[Test]
    public function rejectsFinalBeforeServerFirst(): void
    {
        $scram = new Scram('user', 'pencil', 'nonce');

        $this->expectException(ConnectionException::class);
        $scram->verifyServerFinal('v=abc');
    }

    #[Test]
    public function rejectsHugeIterationCount(): void
    {
        $scram = new Scram('user', 'pencil', 'nonce');

        $this->expectException(ConnectionException::class);
        $scram->handleServerFirst('r=nonce-server,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=2000000000');
    }

}
