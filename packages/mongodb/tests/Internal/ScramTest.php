<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Exception\MongoException;
use Renesans\MongoDb\Internal\Scram;

final class ScramTest extends TestCase
{
    private const CLIENT_NONCE = 'rOprNGfwEbeRWgbNEkqO';

    private const SERVER_NONCE = 'rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0';

    private const SALT_BASE64 = 'W22ZaJ0SNY7soEsUEjb6gQ==';

    private const SERVER_FIRST = 'r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096';

    private const CLIENT_FINAL_WITHOUT_PROOF = 'c=biws,r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0';

    #[Test]
    public function constructsClientFirstMessageRfc7677(): void
    {
        $this->assertSame(
            'n=user,r=rOprNGfwEbeRWgbNEkqO',
            Scram::clientFirstMessageBare('user', self::CLIENT_NONCE),
        );
        $this->assertSame(
            'n,,n=user,r=rOprNGfwEbeRWgbNEkqO',
            Scram::clientFirstMessage('user', self::CLIENT_NONCE),
        );
    }

    #[Test]
    public function escapesUsername(): void
    {
        $this->assertSame('a=3Db=2Cc', Scram::escapeUsername('a=b,c'));
    }

    #[Test]
    public function parsesServerFirstMessage(): void
    {
        $parsed = Scram::parseServerFirstMessage(self::SERVER_FIRST);

        $this->assertSame(self::SERVER_NONCE, $parsed['nonce']);
        $this->assertSame(\base64_decode(self::SALT_BASE64, true), $parsed['salt']);
        $this->assertSame(4096, $parsed['iterations']);
    }

    #[Test]
    public function computesRfc7677ClientProofAndServerSignature(): void
    {
        $clientFirstBare = Scram::clientFirstMessageBare('user', self::CLIENT_NONCE);
        $clientFinalWithoutProof = Scram::clientFinalMessageWithoutProof(self::SERVER_NONCE);
        $authMessage = $clientFirstBare . ',' . self::SERVER_FIRST . ',' . $clientFinalWithoutProof;
        $salt = \base64_decode(self::SALT_BASE64, true);

        $this->assertSame(self::CLIENT_FINAL_WITHOUT_PROOF, $clientFinalWithoutProof);
        $this->assertSame(
            'dHzbZapWIk4jUhN+Ute9ytag9zjfMHgsqmmiz7AndVQ=',
            \base64_encode(Scram::clientProof('pencil', $salt, 4096, $authMessage)),
        );
        $this->assertSame(
            '6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=',
            \base64_encode(Scram::expectedServerSignature('pencil', $salt, 4096, $authMessage)),
        );
    }

    #[Test]
    public function verifiesServerFinalMessage(): void
    {
        $expected = \base64_decode('6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=', true);

        Scram::verifyServerFinalMessage(
            'v=6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=',
            $expected,
        );

        $this->expectException(MongoException::class);

        Scram::verifyServerFinalMessage(
            'v=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            $expected,
        );
    }

    #[Test]
    public function rejectsServerErrorFinalMessage(): void
    {
        $this->expectException(MongoException::class);

        Scram::verifyServerFinalMessage('e=invalid-proof', 'expected');
    }

    #[Test]
    public function rejectsMalformedServerFirstMessages(): void
    {
        $invalid = [
            '',
            'r=nonce,s=salt',
            'r=nonce,s=***,i=4096',
            'r=nonce,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=0',
            'r=nonce,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=abc',
            'r=nonce,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096,m=ext',
            'e=error',
            'r=,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096',
        ];

        foreach ($invalid as $message) {
            try {
                Scram::parseServerFirstMessage($message);
                $this->fail('Expected MongoException for ' . $message);
            } catch (MongoException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function generatesNonceWithoutCommas(): void
    {
        $nonce = Scram::generateNonce();

        $this->assertNotSame('', $nonce);
        $this->assertStringNotContainsString(',', $nonce);
        $this->assertNotSame($nonce, Scram::generateNonce());
    }

    #[Test]
    public function validatesNonceAndIterations(): void
    {
        $this->expectException(MongoException::class);

        Scram::clientFirstMessageBare('user', 'bad,nonce');
    }
}
