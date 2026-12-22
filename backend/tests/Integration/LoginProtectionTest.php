<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Auth\AuthController;
use App\Auth\JwtService;
use App\Auth\LoginRateLimiter;
use App\Auth\SessionRepository;
use App\Auth\UserRepository;
use App\Http\ApiException;
use MongoDB\BSON\ObjectId;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\ApiTestCase;
use Tests\HookClock;

final class LoginProtectionTest extends ApiTestCase
{
    private const PASSWORD = 'haslo-testowe-123';

    protected function setUp(): void
    {
        parent::setUp();
        // Indeks TTL login_attempts liczy prawdziwym czasem (jak w AuthTest).
        $this->clock->set(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')));
    }

    private function login(string $email, string $password, string $ip): int
    {
        return $this->request('POST', '/api/auth/login', ['email' => $email, 'password' => $password], server: ['REMOTE_ADDR' => $ip])->getStatusCode();
    }

    /** Kontroler, w którym $hook wykonuje się po sprawdzeniu hasła albo sesji, a przed ich zapisem. */
    private function controllerWithHook(\Closure $hook): AuthController
    {
        return new AuthController(
            new UserRepository($this->db),
            new SessionRepository($this->db),
            new JwtService($this->config, $this->clock),
            new LoginRateLimiter($this->db, $this->clock),
            new HookClock($this->clock, $hook),
        );
    }

    public function testStrangerCannotLockAccountFromAnotherAddress(): void
    {
        $this->createUser('admin', 'a@test.pl');
        for ($i = 0; $i < 10; $i++) {
            $this->login('a@test.pl', "zle-haslo-$i", '10.0.0.66');
        }
        self::assertSame(429, $this->login('a@test.pl', self::PASSWORD, '10.0.0.66'));
        self::assertSame(200, $this->login('a@test.pl', self::PASSWORD, '10.0.0.1'));
    }

    public function testGuessingOneAccountFromManyAddressesIsLimited(): void
    {
        $this->createUser('admin', 'a@test.pl');
        for ($i = 0; $i < 50; $i++) {
            self::assertSame(401, $this->login('a@test.pl', "zle-haslo-$i", '10.0.1.' . intdiv($i, 5)));
        }
        self::assertSame(429, $this->login('a@test.pl', 'zle-haslo-x', '10.0.2.1'));
    }

    public function testAttemptsInProgressCountTowardsLimit(): void
    {
        // Równoległe żądania: limit musi zadziałać, zanim skończy się sprawdzanie hasła któregokolwiek z nich.
        $limiter = new LoginRateLimiter($this->db, $this->clock);
        for ($i = 0; $i < 5; $i++) {
            self::assertNotNull($limiter->reserve('10.0.0.1', 'a@test.pl'));
        }
        self::assertNull($limiter->reserve('10.0.0.1', 'a@test.pl'));
    }

    public function testAttemptsSavedBetweenCheckAndReservationCount(): void
    {
        $rivals = new LoginRateLimiter($this->db, $this->clock);
        // Odczyt nr 2 zegara w reserve() następuje po pierwszym sprawdzeniu limitu, a przed zapisem próby.
        $clock = new HookClock($this->clock, function () use ($rivals): void {
            for ($i = 0; $i < 5; $i++) {
                $rivals->reserve('10.0.0.1', 'a@test.pl');
            }
        }, 2);
        self::assertNull((new LoginRateLimiter($this->db, $clock))->reserve('10.0.0.1', 'a@test.pl'));
        self::assertSame(15, $this->db->collection('login_attempts')->countDocuments());
    }

    public function testBlockedAttemptsDoNotExtendBlockade(): void
    {
        $limiter = new LoginRateLimiter($this->db, $this->clock);
        for ($i = 0; $i < 8; $i++) {
            $limiter->reserve('10.0.0.1', 'a@test.pl');
        }
        self::assertSame(15, $this->db->collection('login_attempts')->countDocuments()); // 5 prób × 3 liczniki
    }

    public function testSuccessfulLoginsDoNotUseUpLimits(): void
    {
        $this->createUser('admin', 'a@test.pl');
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(200, $this->login('a@test.pl', self::PASSWORD, '10.0.0.1'));
        }
        self::assertSame(0, $this->db->collection('login_attempts')->countDocuments());
    }

    public function testPasswordChangedDuringLoginRejectsOldPassword(): void
    {
        $id = $this->createUser('user', 'u@test.pl');
        $controller = $this->controllerWithHook(function () use ($id): void {
            $this->request('PUT', "/api/admin/users/$id", ['name' => 'U', 'role' => 'user', 'active' => true, 'password' => 'nowe-haslo-12345'], $this->token());
        });
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/login', ['REMOTE_ADDR' => '10.0.0.1'])
            ->withParsedBody(['email' => 'u@test.pl', 'password' => self::PASSWORD]);

        $this->assertUnauthorized(fn () => $controller->login($req, new Response()));
        self::assertSame(0, $this->db->collection('sessions')->countDocuments(['userId' => new ObjectId($id)]));
    }

    public function testSessionClosedDuringRefreshGivesNoAccessToken(): void
    {
        $this->createUser('user', 'u@test.pl');
        $login = $this->request('POST', '/api/auth/login', ['email' => 'u@test.pl', 'password' => self::PASSWORD]);
        preg_match('/refresh_token=([^;]+)/', $login->getHeaderLine('Set-Cookie'), $m);
        $controller = $this->controllerWithHook(fn () => $this->db->collection('sessions')->deleteMany([]));
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/refresh')->withCookieParams(['refresh_token' => $m[1]]);

        $this->assertUnauthorized(fn () => $controller->refresh($req, new Response()));
    }

    public function testPanelResponsesAreNotCached(): void
    {
        self::assertSame('no-store', $this->request('GET', '/api/admin/me', token: $this->token())->getHeaderLine('Cache-Control'));
    }

    private function assertUnauthorized(callable $call): void
    {
        try {
            $call();
            self::fail('Oczekiwano odmowy (401).');
        } catch (ApiException $e) {
            self::assertSame(401, $e->status);
        }
    }
}
