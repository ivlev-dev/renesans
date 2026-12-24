<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Server\Internal\AcceptFailureClassifier;
use Renesans\Server\Internal\AcceptFailureKind;
use Renesans\Server\Internal\AcceptFailurePolicy;

final class AcceptFailureTest extends TestCase
{
    #[Test]
    public function eagerlyBlockedAcceptIsClassifiedAsNormalPause(): void
    {
        foreach ([
            'stream_socket_accept(): Accept failed: Resource temporarily unavailable',
            'stream_socket_accept(): Accept failed: Connection timed out',
            'stream_socket_accept(): Accept failed: Operation would block',
            'stream_socket_accept(): Accept failed: Try again',
            'stream_socket_accept(): Accept failed: Interrupted system call',
        ] as $message) {
            $this->assertSame(AcceptFailureKind::WouldBlock, AcceptFailureClassifier::classify($message), $message);
        }
    }

    #[Test]
    public function fileDescriptorExhaustionIsClassifiedSeparately(): void
    {
        $this->assertSame(
            AcceptFailureKind::ResourceExhausted,
            AcceptFailureClassifier::classify('stream_socket_accept(): Accept failed: Too many open files'),
        );
        $this->assertSame(
            AcceptFailureKind::ResourceExhausted,
            AcceptFailureClassifier::classify('stream_socket_accept(): Accept failed: Too many open files in system'),
        );
    }

    #[Test]
    public function unknownAndMissingErrorsAreNotTreatedAsWouldBlock(): void
    {
        $this->assertSame(AcceptFailureKind::Other, AcceptFailureClassifier::classify('stream_socket_accept(): Accept failed: Bad file descriptor'));
        $this->assertSame(AcceptFailureKind::Other, AcceptFailureClassifier::classify(null));
    }

    #[Test]
    public function policyAppliesExponentialBackoffWithCapAndTracksMetrics(): void
    {
        $policy = new AcceptFailurePolicy();
        $first = $policy->recordFailure();
        $second = $policy->recordFailure();
        $third = $policy->recordFailure();

        $this->assertSame(0.01, $first);
        $this->assertSame(0.02, $second);
        $this->assertSame(0.04, $third);
        $this->assertSame(3, $policy->totalFailures());
        $this->assertSame(3, $policy->consecutiveFailures());
        $this->assertSame(3, $policy->backoffCount());

        for ($i = 0; $i < 20; $i++) {
            $delay = $policy->recordFailure();
        }

        $this->assertSame(1.0, $delay);
        $policy->recordSuccess();
        $this->assertSame(0, $policy->consecutiveFailures());
        $this->assertSame(23, $policy->totalFailures());
        $this->assertSame(23, $policy->backoffCount());
    }
}
