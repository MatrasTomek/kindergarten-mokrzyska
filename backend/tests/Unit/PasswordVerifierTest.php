<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Auth\PasswordVerifier;
use PHPUnit\Framework\TestCase;

final class PasswordVerifierTest extends TestCase
{
    /** Tyle samo pracy dla konta nieznanego, nieaktywnego i czynnego: czas odpowiedzi nie zdradza, które adresy mają konto. */
    public function testAlwaysComparesPasswordExactlyOnce(): void
    {
        $hash = password_hash('dobre-haslo', PASSWORD_BCRYPT, ['cost' => 4]);
        $cases = [
            [null, 'dobre-haslo', false],
            [['active' => false, 'passwordHash' => $hash], 'dobre-haslo', false],
            [['active' => true, 'passwordHash' => $hash], 'zle-haslo', false],
            [['active' => true, 'passwordHash' => $hash], 'dobre-haslo', true],
        ];
        foreach ($cases as [$user, $password, $expected]) {
            $calls = 0;
            $verifier = new PasswordVerifier(function (string $p, string $h) use (&$calls): bool {
                $calls++;
                return password_verify($p, $h);
            });
            self::assertSame($expected, $verifier->matches($user, $password));
            self::assertSame(1, $calls);
        }
    }

    public function testDummyHashCostsAsMuchAsRealOne(): void
    {
        $dummy = '';
        (new PasswordVerifier(function (string $p, string $h) use (&$dummy): bool {
            $dummy = $h;
            return true;
        }))->matches(null, 'x');
        self::assertFalse(password_needs_rehash($dummy, PASSWORD_DEFAULT));
    }

    public function testMatchOfDummyHashNeverLogsIn(): void
    {
        self::assertFalse((new PasswordVerifier(fn (): bool => true))->matches(null, 'x'));
    }
}
