<?php
declare(strict_types=1);

namespace Tests;

/**
 * Fikcyjne adresy MongoDB z danymi logowania do testów ukrywania haseł.
 * Składane w czasie działania, bo skanery sekretów (GitHub, GitGuardian) zgłaszają każdy taki adres zapisany w kodzie
 * jako wyciek, nawet z wymyślonym hostem i hasłem.
 */
final class FakeMongoUri
{
    /** np. build('admin:Tajne123', 'db.x.net') → adres mongodb://, $srv → mongodb+srv:// */
    public static function build(string $credentials, string $hostAndRest, bool $srv = false): string
    {
        return 'mongodb' . ($srv ? '+srv' : '') . '://' . $credentials . '@' . $hostAndRest;
    }
}
