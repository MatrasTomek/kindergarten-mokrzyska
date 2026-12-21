<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\MongoUriRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\FakeMongoUri;

final class MongoUriRedactorTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> URI => fragmenty, które nie mogą zostać w komunikacie (pierwszy: hasło) */
    public static function uris(): iterable
    {
        yield 'mongodb z hasłem' => [FakeMongoUri::build('admin:Tajne123', 'db.x.net:27017/przedszkole'), ['Tajne123', 'admin:']];
        yield 'srv z zakodowanymi znakami' => [
            FakeMongoUri::build('admin:p%40ss%2Fw%3Ard!', 'cluster0.x.mongodb.net/?retryWrites=true&w=majority', true),
            ['p%40ss%2Fw%3Ard!', 'p@ss/w:rd!', 'admin:'],
        ];
        yield 'niezakodowany "/" i "@" w haśle (błędny URI)' => [FakeMongoUri::build('u:pa/ss@wo', 'db.x.net'), ['pa/ss@wo', 'pa/ss', 'ss@wo', 'u:pa']];
        yield 'spacja i cudzysłów w haśle' => [FakeMongoUri::build("u:pa ss'x", 'db.x.net'), ["pa ss'x", 'pa ss', "ss'x"]];
        yield 'lista hostów' => [FakeMongoUri::build('user:S3cret!x', 'h1:27017,h2:27017/?replicaSet=rs0'), ['S3cret!x', 'user:']];
    }

    /** @param list<string> $secrets */
    #[DataProvider('uris')]
    public function testRedactsConfiguredUriInDriverMessage(string $uri, array $secrets): void
    {
        $messages = [
            "Failed to parse MongoDB URI: '$uri'. Invalid host string in URI.",
            'Błąd: ' . $uri,
            'Hasło po zdekodowaniu: ' . rawurldecode($secrets[0]),
        ];
        foreach ($messages as $message) {
            $redacted = MongoUriRedactor::redact($message, $uri);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $redacted, $message);
            }
            self::assertStringContainsString('***', $redacted);
        }
    }

    public function testRedactsAnyMongoUriWithCredentialsWithoutConfiguredUri(): void
    {
        $upperCase = str_replace('mongodb', 'MONGODB', FakeMongoUri::build('jan:sekret', 'h:1'));
        $redacted = MongoUriRedactor::redact(sprintf("connect '%s' oraz %s failed", FakeMongoUri::build('ala:ma%2Fkota', 'c.x.net/?a=b', true), $upperCase));

        self::assertSame("connect 'mongodb+srv://***@c.x.net/?a=b' oraz MONGODB://***@h:1 failed", $redacted);
    }

    public function testEnvFileSyntaxErrorIsReplacedByFixedMessage(): void
    {
        // Dotenv cytuje fragment błędnej linii pliku env (np. hasło ze spacją), a URI nie jest jeszcze znany.
        $e = new \Dotenv\Exception\InvalidFileException(
            'Failed to parse dotenv file. Encountered unexpected whitespace at [' . FakeMongoUri::build('admin:pa ss', 'db.x.net') . '].'
        );

        $message = MongoUriRedactor::message($e);

        self::assertSame(MongoUriRedactor::ENV_SYNTAX_ERROR, $message);
        self::assertStringNotContainsString('pa ss', $message);
    }

    public function testMessageRedactsOtherExceptions(): void
    {
        $uri = FakeMongoUri::build('u:Tajne123', 'h');
        $e = new \RuntimeException("Failed to parse MongoDB URI: '$uri'.");

        self::assertSame("Failed to parse MongoDB URI: '***'.", MongoUriRedactor::message($e, $uri));
    }

    public function testLeavesMessagesWithoutSecretsIntact(): void
    {
        $message = 'Katalog uploads /tmp/a nie istnieje (mongodb://mongo:27017, baza przedszkole).';

        self::assertSame($message, MongoUriRedactor::redact($message, 'mongodb://mongo:27017'));
        // Krótkie hasło nie może zamazać zwykłych liter w komunikacie; para user:hasło nadal jest usuwana.
        self::assertSame('Brak katalogu a/b; *** odrzucone', MongoUriRedactor::redact('Brak katalogu a/b; u:ab odrzucone', FakeMongoUri::build('u:ab', 'h')));
    }
}
