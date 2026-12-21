<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Usuwa dane logowania do bazy z komunikatów błędów, zanim trafią na STDERR lub do e-maila (raport crona OVH).
 * Sterownik MongoDB cytuje cały MONGO_URI w wyjątkach (np. "Failed to parse MongoDB URI: '...'"), razem z hasłem.
 */
final class MongoUriRedactor
{
    public const CONNECT_ERROR = 'Nieprawidłowy MONGO_URI albo brak połączenia z bazą - sprawdź plik env '
        . '(znaki specjalne w loginie i haśle trzeba zakodować jako %XX, np. @ jako %40, / jako %2F).';
    /** Dotenv cytuje w wyjątku fragment błędnej linii (np. hasło ze spacją), zanim MONGO_URI jest znany - bez szczegółów. */
    public const ENV_SYNTAX_ERROR = 'Błąd składni pliku env - sprawdź spacje i cudzysłowy w wartościach (np. w MONGO_URI); '
        . 'wartość ze spacją albo znakiem # weź w cudzysłów "...".';
    private const MASK = '***';
    /** Krótsze fragmenty (np. jednoliterowe hasło) zamazałyby zwykły tekst komunikatu. */
    private const MIN_SECRET_LENGTH = 4;
    /** Dowolny adres mongodb:// lub mongodb+srv:// z danymi logowania, także inny niż skonfigurowany. */
    private const URI_WITH_CREDENTIALS = '~(mongodb(?:\+srv)?://)[^\s\'"]*@~i';

    /**
     * Zastępuje "***": cały $uri (jeśli ma dane logowania), login:hasło i samo hasło (w postaci z URI i po zdekodowaniu %XX),
     * a w każdym innym adresie mongodb(+srv):// część przed "@".
     */
    public static function redact(string $message, string $uri = ''): string
    {
        $userinfo = self::userinfo($uri);
        $secrets = [];
        if ($userinfo !== '') {
            $colon = strpos($userinfo, ':');
            $password = $colon === false ? '' : substr($userinfo, $colon + 1);
            foreach ([$uri, $userinfo, $password] as $secret) {
                $secrets[] = $secret;
                $secrets[] = rawurldecode($secret);
            }
        }
        $secrets = array_unique(array_filter($secrets, fn (string $secret): bool => strlen($secret) >= self::MIN_SECRET_LENGTH));
        usort($secrets, fn (string $a, string $b): int => strlen($b) <=> strlen($a)); // najpierw całość, potem fragmenty
        $message = str_replace($secrets, self::MASK, $message);
        return preg_replace(self::URI_WITH_CREDENTIALS, '$1' . self::MASK . '@', $message) ?? $message;
    }

    /** Komunikat wyjątku do wypisania na STDERR lub w e-mailu: bez danych logowania i bez cytatu z pliku env. */
    public static function message(\Throwable $e, string $uri = ''): string
    {
        if ($e instanceof \Dotenv\Exception\InvalidFileException) {
            return self::ENV_SYNTAX_ERROR;
        }
        return self::redact($e->getMessage(), $uri);
    }

    /** Błąd połączenia/parsowania URI do wypisania: stały komunikat i szczegóły sterownika bez danych logowania. */
    public static function connectError(\Throwable $e, string $uri): \RuntimeException
    {
        return new \RuntimeException(self::CONNECT_ERROR . ' Szczegóły: ' . self::redact($e->getMessage(), $uri));
    }

    /** Część przed ostatnim "@" (przed opcjami "?"); "/" w niezakodowanym haśle jej nie ucina. Pusty, gdy brak danych logowania. */
    private static function userinfo(string $uri): string
    {
        $schemeEnd = strpos($uri, '://');
        $rest = $schemeEnd === false ? $uri : substr($uri, $schemeEnd + 3);
        $rest = substr($rest, 0, strcspn($rest, '?#'));
        $at = strrpos($rest, '@');
        return $at === false ? '' : substr($rest, 0, $at);
    }
}
