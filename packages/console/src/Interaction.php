<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;
use Renesans\Console\Exception\ConsoleException;
use Throwable;

final class Interaction
{
    private const MAX_ATTEMPTS = 100;

    /** @var resource */
    private mixed $input;

    private Output $output;

    public function __construct(mixed $input = null, ?Output $output = null)
    {
        $input ??= \STDIN;

        if (!is_resource($input) || get_resource_type($input) !== 'stream') {
            throw new InvalidArgumentException('The input stream must be a valid resource');
        }

        $this->input = $input;
        $this->output = $output ?? new Output();
    }

    public function ask(string $question, ?string $default = null, ?callable $validator = null): mixed
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $this->output->write('<question>' . $question . '</question> ');

            if ($default !== null) {
                $this->output->write('[' . $default . '] ');
            }

            $line = fgets($this->input);

            if ($line === false) {
                if ($default !== null) {
                    return $this->applyValidator($default, $validator);
                }

                throw new ConsoleException('Input stream closed while waiting for an answer');
            }

            $answer = trim($line);

            if ($answer === '' && $default !== null) {
                $answer = $default;
            }

            try {
                return $this->applyValidator($answer, $validator);
            } catch (InvalidArgumentException|ConsoleException $error) {
                $message = $error->getMessage();

                if ($message !== '') {
                    $this->output->writelnError($message);
                }
            }
        }

        throw new ConsoleException('Too many invalid answers');
    }

    public function confirm(string $question, bool $default = true): bool
    {
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $this->output->write('<question>' . $question . '</question> (yes/no) ');

            $line = fgets($this->input);

            if ($line === false) {
                return $default;
            }

            $answer = self::lower(trim($line));

            if ($answer === '') {
                return $default;
            }

            if (in_array($answer, ['y', 'yes', 'д', 'да'], true)) {
                return true;
            }

            if (in_array($answer, ['n', 'no', 'н', 'нет'], true)) {
                return false;
            }

            $this->output->writelnError('Please answer yes or no.');
        }

        throw new ConsoleException('Too many invalid answers');
    }

    /**
     * @param array<int|string, mixed> $choices
     */
    public function choice(string $question, array $choices, mixed $default = null): mixed
    {
        if ($choices === []) {
            throw new InvalidArgumentException('Choices cannot be empty');
        }

        $isList = array_is_list($choices);
        $entries = [];

        foreach ($choices as $key => $label) {
            $entries[$key] = (string) $label;
        }

        $resolvedDefault = null;

        if ($default !== null) {
            $resolvedDefault = $this->findChoice($entries, $isList, (string) $default);

            if ($resolvedDefault === null) {
                throw new InvalidArgumentException(
                    sprintf('Default choice "%s" is not available', (string) $default),
                );
            }
        }

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $this->output->writeln('<question>' . $question . '</question>');

            $number = 1;

            foreach ($entries as $key => $label) {
                $this->output->writeln('  [' . $number . '] ' . $label);
                $number++;
            }

            $this->output->write('> ');

            $line = fgets($this->input);

            if ($line === false) {
                if ($resolvedDefault !== null) {
                    return $resolvedDefault;
                }

                throw new ConsoleException('Input stream closed while waiting for a choice');
            }

            $answer = trim($line);

            if ($answer === '') {
                if ($resolvedDefault !== null) {
                    return $resolvedDefault;
                }

                $this->output->writelnError('Please select a valid choice.');
                continue;
            }

            $found = $this->findChoice($entries, $isList, $answer);

            if ($found !== null) {
                return $found;
            }

            $this->output->writelnError(sprintf('Choice "%s" is not valid.', $answer));
        }

        throw new ConsoleException('Too many invalid answers');
    }

    /**
     * @param array<int|string, string> $entries
     */
    private function findChoice(array $entries, bool $isList, string $answer): mixed
    {
        if (ctype_digit($answer)) {
            $index = (int) $answer;

            if ($index >= 1 && $index <= count($entries)) {
                $keys = array_keys($entries);
                $key = $keys[$index - 1];

                return $isList ? $entries[$key] : $key;
            }
        }

        if ($isList) {
            foreach ($entries as $value) {
                if ($value === $answer) {
                    return $value;
                }
            }

            return null;
        }

        foreach ($entries as $key => $label) {
            if ((string) $key === $answer) {
                return $key;
            }
        }

        return null;
    }

    private function applyValidator(string $answer, ?callable $validator): mixed
    {
        if ($validator === null) {
            return $answer;
        }

        try {
            return $validator($answer);
        } catch (InvalidArgumentException|ConsoleException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new ConsoleException($error->getMessage(), 0, $error);
        }
    }

    private static function lower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        return strtolower($value);
    }
}
