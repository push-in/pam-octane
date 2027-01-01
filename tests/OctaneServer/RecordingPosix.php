<?php

declare(strict_types=1);

namespace Pam\Octane\Tests\OctaneServer;

use Laravel\Octane\PosixExtension;

/** Records the signals sent and answers whether the process is running. */
final class RecordingPosix extends PosixExtension
{
    /** @var list<array{int, int}> */
    public array $signals = [];

    public function __construct(private readonly bool $running)
    {
    }

    public function kill(int $processId, int $signal): bool
    {
        $this->signals[] = [$processId, $signal];

        return $this->running;
    }
}
