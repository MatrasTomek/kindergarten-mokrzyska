<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\AppFactory;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Auth\UserService;
use App\Config;
use App\Database;
use App\Http\ApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\ApiTestCase;
use Tests\HookClock;

/** Dziwne albo złośliwe żądania i awarie dają opisany błąd, a nie 500. */
final class RobustnessTest extends ApiTestCase
{
    private const PASSWORDS = ['małpa' => 'Tajne@Haslo99', 'apostrof' => "Tajne@'Haslo99", 'spacja' => 'Tajne@ Haslo99'];

    #[DataProvider('hugePages')]
    public function testHugePageNumberIsEmptyPage(string $path): void
    {
        $token = $this->token();
        $req = (new ServerRequestFactory())->createServerRequest('GET', $path)
            ->withQueryParams(['page' => '9223372036854775807'])->withHeader('Authorization', "Bearer $token");
        $res = $this->app->handle($req);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame([], $this->json($res)['items']);
    }

    /** @return list<array{string}> */
    public static function hugePages(): array
    {
        return [['/api/posts'], ['/api/admin/posts']];
    }

    #[DataProvider('badSlugs')]
    public function testInvalidUtf8InAddressIsNotFound(string $path): void
    {
        self::assertSame(404, $this->request('GET', $path)->getStatusCode());
    }

    /** @return list<array{string}> */
    public static function badSlugs(): array
    {
        return [['/api/posts/%FF'], ['/api/groups/%FF'], ['/wpis/%FF'], ['/grupy/%FF']];
    }

    public function testInvalidUtf8InGroupFilterIsNotFound(): void
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/posts')->withQueryParams(['group' => "\xFF"]);
        self::assertSame(404, $this->app->handle($req)->getStatusCode());
    }

    public function testEmailTakenDuringUserCreationIsValidationError(): void
    {
        $clock = new HookClock($this->clock, fn () => $this->createUser('user', 'ta@test.pl'));
        $service = new UserService(new UserRepository($this->db), new SessionRepository($this->db), $clock);
        try {
            $service->create(['email' => 'ta@test.pl', 'password' => 'haslo-testowe-123', 'name' => 'T', 'role' => 'user']);
            self::fail('Oczekiwano błędu.');
        } catch (ApiException $e) {
            self::assertSame(400, $e->status);
        }
    }

    public function testDatabaseAddressFailureStillServesPageAndJsonError(): void
    {
        // Atlas (mongodb+srv) szuka adresu serwera już przy tworzeniu klienta: awaria DNS nie może dać gołego 500.
        $config = Config::fromEnv(['APP_ENV' => 'prod', 'MONGO_URI' => 'mongodb+srv://nie-ma.invalid/', 'MONGO_DB' => 'x', 'JWT_SECRET' => str_repeat('x', 40), 'UPLOAD_DIR' => $this->uploadDir]);
        $app = AppFactory::create($config, Database::lazy($config), $this->clock, dirname(__DIR__, 2), []);
        $log = ini_set('error_log', '/dev/null');
        try {
            $page = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/wpis/bal'));
            $api = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/posts'));
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<app-root>', (string) $page->getBody());
        self::assertSame(500, $api->getStatusCode());
        self::assertSame(['code' => 'INTERNAL', 'message' => 'Wystąpił błąd serwera.'], $this->json($api)['error']);
    }

    /** Tylko nazwa przypadku w argumencie: samo hasło byłoby w śladzie stosu przez ten test, a nie przez aplikację. */
    #[DataProvider('passwords')]
    public function testDatabasePasswordIsNotLogged(string $case): void
    {
        $password = self::PASSWORDS[$case];
        // Niezakodowane znaki specjalne: sterownik odrzuca adres i cytuje go w całości w komunikacie.
        $config = Config::fromEnv(['APP_ENV' => 'prod', 'MONGO_URI' => "mongodb+srv://dyrektor:$password@cluster.invalid/", 'MONGO_DB' => 'x', 'JWT_SECRET' => str_repeat('x', 40), 'UPLOAD_DIR' => $this->uploadDir]);
        $app = AppFactory::create($config, Database::lazy($config), $this->clock, dirname(__DIR__, 2), []);
        $file = $this->uploadDir . '/error.log';
        $log = ini_set('error_log', $file);
        try {
            $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/wpis/bal'));
            $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/posts'));
        } finally {
            ini_set('error_log', (string) $log);
        }
        $logged = (string) file_get_contents($file);
        self::assertStringContainsString('SEO: ', $logged);
        self::assertStringNotContainsString('Tajne', $logged);
        self::assertStringNotContainsString('Haslo99', $logged);
    }

    /** @return list<array{string}> */
    public static function passwords(): array
    {
        return array_map(fn (string $case) => [$case], array_keys(self::PASSWORDS));
    }

    public function testLazyDatabaseWorksLikeConnected(): void
    {
        $this->createUser('user', 'a@test.pl');
        self::assertSame('a@test.pl', (new UserRepository(Database::lazy($this->config)))->findByEmail('a@test.pl')['email'] ?? null);
    }
}
