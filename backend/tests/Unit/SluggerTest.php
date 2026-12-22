<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Slugger;
use PHPUnit\Framework\TestCase;

final class SluggerTest extends TestCase
{
    public function testPolishCharacters(): void
    {
        self::assertSame('bal-przebierancow', Slugger::slugify('Bal przebierańców'));
        self::assertSame('zolta-zaba-swieto-lata', Slugger::slugify('  ŻÓŁTA żaba: Święto Lata!  '));
    }

    public function testEmptyFallsBackToWpis(): void
    {
        self::assertSame('wpis', Slugger::slugify('!!!'));
    }

    public function testMaxLength80(): void
    {
        self::assertLessThanOrEqual(80, strlen(Slugger::slugify(str_repeat('abc ', 50))));
        self::assertStringEndsNotWith('-', Slugger::slugify(str_repeat('abc ', 50)));
    }

    public function testUniqueAppendsCounter(): void
    {
        $taken = ['bal', 'bal-2'];
        self::assertSame('bal-3', Slugger::unique('bal', fn (string $s) => in_array($s, $taken, true)));
        self::assertSame('nowy', Slugger::unique('nowy', fn (string $s) => false));
    }

    public function testInsertUniqueTakesNextSlugWhenAnotherRequestWasFaster(): void
    {
        $taken = [];
        $result = Slugger::insertUnique('bal', function (string $s) use (&$taken): bool {
            return in_array($s, $taken, true);
        }, function (string $s) use (&$taken): string {
            if ($taken === []) {
                $taken[] = $s; // ktoś zapisał ten sam slug między sprawdzeniem a zapisem
                throw new \MongoDB\Driver\Exception\BulkWriteException('E11000 duplicate key', 11000);
            }
            return $s;
        });
        self::assertSame('bal-2', $result);
    }

    public function testInsertUniquePassesOtherErrors(): void
    {
        $this->expectException(\RuntimeException::class);
        Slugger::insertUnique('bal', fn () => false, fn () => throw new \RuntimeException('awaria'));
    }

    public function testIsValid(): void
    {
        self::assertTrue(Slugger::isValid('bal-2'));
        foreach (['', "\xFF", 'Bal', "bal\n", 'bal/x', str_repeat('a', 200)] as $bad) {
            self::assertFalse(Slugger::isValid($bad));
        }
    }
}
