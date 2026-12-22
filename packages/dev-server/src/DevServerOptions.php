<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use InvalidArgumentException;

final readonly class DevServerOptions
{
    /**
     * @param list<string> $watchPaths
     * @param list<string> $ignorePatterns
     * @param list<string> $extensions
     * @param array<string, string> $env
     */
    public function __construct(
        public array $watchPaths = [],
        public array $ignorePatterns = ['vendor', 'node_modules', '.git', '.phpunit.cache'],
        public array $extensions = ['php'],
        public int $debounceMs = 150,
        public int $restartDelayMs = 0,
        public float $stopTimeoutSeconds = 5.0,
        public int $signal = SIGTERM,
        public ?string $workingDirectory = null,
        public array $env = [],
        public bool $inheritEnv = true,
        public bool $restartOnStart = true,
        public bool $clearScreen = false,
        public bool $verbose = false,
        public ?int $maxRestarts = null,
        public bool $restartOnCrash = false,
    ) {
        if ($debounceMs < 0) {
            throw new InvalidArgumentException('debounceMs must be greater than or equal to 0');
        }

        if ($restartDelayMs < 0) {
            throw new InvalidArgumentException('restartDelayMs must be greater than or equal to 0');
        }

        if ($stopTimeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('stopTimeoutSeconds must be greater than 0');
        }

        if ($signal <= 0) {
            throw new InvalidArgumentException('signal must be a positive signal number');
        }

        if ($maxRestarts !== null && $maxRestarts < 0) {
            throw new InvalidArgumentException('maxRestarts must be null or greater than or equal to 0');
        }

        if ($workingDirectory !== null && trim($workingDirectory) === '') {
            throw new InvalidArgumentException('workingDirectory must be null or a non-empty path');
        }

        foreach ($watchPaths as $path) {
            if (trim($path) === '') {
                throw new InvalidArgumentException('watchPaths must contain only non-empty strings');
            }
        }

        static $regexValidation = [];

        foreach ($ignorePatterns as $pattern) {
            if (trim($pattern) === '') {
                throw new InvalidArgumentException('ignorePatterns must contain only non-empty strings');
            }

            $lastSlash = strrpos($pattern, '/');

            if ($pattern[0] === '/' && $lastSlash !== false && $lastSlash > 0) {
                $valid = $regexValidation[$pattern] ?? null;

                if ($valid === null) {
                    // Invalid caller-supplied pattern is expected; failure is reported via false.
                    $valid = @preg_match($pattern, '') !== false;

                    if (count($regexValidation) >= 256) {
                        $regexValidation = [];
                    }

                    $regexValidation[$pattern] = $valid;
                }

                if (!$valid) {
                    throw new InvalidArgumentException(sprintf('Invalid ignore regex pattern "%s"', $pattern));
                }
            }
        }

        foreach ($extensions as $extension) {
            if (trim(ltrim($extension, '.')) === '') {
                throw new InvalidArgumentException('extensions must contain only non-empty strings');
            }
        }

        foreach ($env as $name => $value) {
            if ($name === '' || trim($name) === '') {
                throw new InvalidArgumentException('env variable names must be non-empty strings');
            }
        }
    }
}
