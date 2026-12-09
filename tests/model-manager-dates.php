<?php
declare(strict_types=1);

namespace MongoDB\BSON {
    // Running with php -n exercises a driver without native PHP date support.
    if (!class_exists(UTCDateTime::class)) {
        final class UTCDateTime
        {
            private $milliseconds;

            public function __construct($milliseconds)
            {
                if (!is_int($milliseconds) && !is_string($milliseconds)) {
                    throw new \TypeError('The legacy constructor requires integer milliseconds.');
                }
                $this->milliseconds = $milliseconds;
            }

            public function __toString(): string
            {
                return (string)$this->milliseconds;
            }
        }
    }
}

namespace {
    use Fogito\Db\ModelManager;
    use MongoDB\BSON\UTCDateTime;

    require dirname(__DIR__) . '/src/Db/ModelManager.php';

    $stored = new UTCDateTime(123);
    if (ModelManager::getDate($stored) !== $stored || ModelManager::getDate($stored, false) !== $stored) {
        throw new RuntimeException('A BSON date must be returned unchanged.');
    }

    $cases = [
        'integer seconds' => [1700000000, true, '1700000000000'],
        'fractional seconds' => [1700000000.125, true, '1700000000125'],
        'numeric string seconds' => ['1700000000.125', true, '1700000000125'],
        'integer milliseconds' => [1700000000123, false, '1700000000123'],
        'numeric string milliseconds' => ['1700000000123', false, '1700000000123'],
        'fractional milliseconds' => [-123.75, false, '-123'],
        'largest BSON millisecond value' => ['9223372036854775807', false, '9223372036854775807'],
        'smallest BSON millisecond value' => ['-9223372036854775808', false, '-9223372036854775808'],
        'mutable PHP date' => [new DateTime('2023-11-14T22:13:20.123Z'), true, '1700000000123'],
        'immutable PHP date before the epoch' => [new DateTimeImmutable('1969-12-31T23:59:59.750Z'), false, '-250'],
        'PHP date at the epoch' => [new DateTimeImmutable('1970-01-01T00:00:00Z'), true, '0'],
    ];
    foreach ($cases as $name => [$time, $round, $expected]) {
        $actual = ModelManager::getDate($time, $round);
        if (!$actual instanceof UTCDateTime || (string)$actual !== $expected) {
            throw new RuntimeException("Incorrect BSON milliseconds for $name.");
        }
    }

    if (PHP_INT_SIZE >= 8) {
        try {
            ModelManager::getDate('9223372036854775808', false);
            throw new RuntimeException('A timestamp beyond the BSON range must be rejected.');
        } catch (InvalidArgumentException $exception) {
        }
    }

    $before = floor(microtime(true) * 1000);
    $default = (float)(string)ModelManager::getDate();
    $zero = (float)(string)ModelManager::getDate(0);
    $after = ceil(microtime(true) * 1000);
    if ($default < $before || $default > $after || $zero < $before || $zero > $after) {
        throw new RuntimeException('Omitted and zero timestamps must retain the current-time default.');
    }

    $driver = phpversion('mongodb') ?: 'legacy constructor fixture';
    echo "ModelManager date checks passed on PHP " . PHP_VERSION . " ($driver).\n";
}
