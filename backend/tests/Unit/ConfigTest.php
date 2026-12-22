<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /** Literówka w APP_ENV nie może włączyć szczegółów błędów ani odblokować `seed.php --fresh`. */
    #[DataProvider('environments')]
    public function testOnlyDevAndTestAreNotProduction(string $env, bool $prod): void
    {
        $config = Config::fromEnv(['APP_ENV' => $env, 'MONGO_URI' => 'm', 'MONGO_DB' => 'd', 'JWT_SECRET' => str_repeat('x', 32), 'UPLOAD_DIR' => '/tmp']);
        self::assertSame($prod, $config->isProd());
    }

    /** @return list<array{string,bool}> */
    public static function environments(): array
    {
        return [['prod', true], ['production', true], ['PROD', true], ['', true], ['dev', false], ['test', false]];
    }
}
