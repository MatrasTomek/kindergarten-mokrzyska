<?php
declare(strict_types=1);

namespace App\Auth;

use App\Database;
use App\Support\Clock;
use App\Support\Dates;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;

final class LoginRateLimiter
{
    /**
     * Zgadywanie hasła do konta z jednego adresu. Licznik dla pary (e-mail, IP), nie dla samego e-maila:
     * inaczej każdy, kto zna adres dyrektora, mógłby pięcioma złymi hasłami stale blokować mu logowanie.
     */
    private const PAIR_LIMIT = 5;
    /**
     * Wiele kont z jednego adresu. Wyraźnie wyżej niż PAIR_LIMIT: cały personel przedszkola wychodzi
     * do internetu przez jeden router (jedno publiczne IP), więc kilka pomyłek różnych osób
     * nie może blokować logowania wszystkim pozostałym.
     */
    private const IP_LIMIT = 60;
    /** Zgadywanie hasła do jednego konta z wielu adresów naraz. */
    private const EMAIL_LIMIT = 50;
    private const WINDOW_SECONDS = 900;
    private Collection $col;

    public function __construct(Database $db, private readonly Clock $clock)
    {
        $this->col = $db->collection('login_attempts');
    }

    /**
     * Zapisuje próbę PRZED sprawdzeniem hasła (sprawdzanie trwa ułamek sekundy, więc równoległe żądania
     * ominęłyby limit liczony po fakcie). Udane logowanie wycofuje próbę przez succeeded().
     *
     * @return list<ObjectId>|null identyfikatory próby; null = limit przekroczony (taka próba nie przedłuża blokady)
     */
    public function reserve(string $ip, string $email): ?array
    {
        $limits = $this->limits($ip, $email);
        if ($this->reached($limits, 0)) {
            return null;
        }
        $now = Dates::now($this->clock);
        $ids = array_values($this->col->insertMany(
            array_map(fn (string $key) => ['key' => $key, 'createdAt' => $now], array_keys($limits))
        )->getInsertedIds());
        // Ponowne liczenie razem z własną próbą: równoległe żądania mogły zapisać swoje w międzyczasie.
        if ($this->reached($limits, 1)) {
            $this->col->deleteMany(['_id' => ['$in' => $ids]]);
            return null;
        }
        return $ids;
    }

    /** @param list<ObjectId> $attempt wynik reserve() */
    public function succeeded(array $attempt, string $ip, string $email): void
    {
        $this->col->deleteMany(['$or' => [['_id' => ['$in' => $attempt]], ['key' => self::pairKey($ip, $email)]]]);
    }

    /** @return array<string,int> klucz licznika => limit */
    private function limits(string $ip, string $email): array
    {
        return [self::pairKey($ip, $email) => self::PAIR_LIMIT, "ip:$ip" => self::IP_LIMIT, "email:$email" => self::EMAIL_LIMIT];
    }

    /** @param array<string,int> $limits */
    private function reached(array $limits, int $own): bool
    {
        $since = new UTCDateTime(($this->clock->now()->getTimestamp() - self::WINDOW_SECONDS) * 1000);
        foreach ($limits as $key => $limit) {
            if ($this->col->countDocuments(['key' => $key, 'createdAt' => ['$gte' => $since]]) >= $limit + $own) {
                return true;
            }
        }
        return false;
    }

    private static function pairKey(string $ip, string $email): string
    {
        return "pair:$ip:$email";
    }
}
