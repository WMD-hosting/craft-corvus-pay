<?php
declare(strict_types=1);

namespace wmd\craftcorvuspay\tests\Support;

use yii\mutex\Mutex;

/**
 * In-process mutex. Instances share the held locks, so a second instance
 * plays a second request competing for the same order.
 */
final class MemoryMutex extends Mutex
{
    /** @var array<string, true> */
    private static array $held = [];

    public $autoRelease = false;

    public static function reset(): void
    {
        self::$held = [];
    }

    protected function acquireLock($name, $timeout = 0): bool
    {
        if (isset(self::$held[$name])) {
            return false;
        }
        self::$held[$name] = true;

        return true;
    }

    protected function releaseLock($name): bool
    {
        unset(self::$held[$name]);

        return true;
    }
}
