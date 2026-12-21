<?php
declare(strict_types=1);

namespace App\Backup;

use MongoDB\Collection;
use MongoDB\Driver\Exception\UnexpectedValueException;

use function MongoDB\BSON\fromJSON;
use function MongoDB\BSON\fromPHP;
use function MongoDB\BSON\toCanonicalExtendedJSON;
use function MongoDB\BSON\toPHP;

/**
 * Eksport i import kolekcji jako kanoniczny Extended JSON, jeden dokument na wiersz.
 * Własna mapa typów nadpisuje tablicową mapę klienta (Database::connect), żeby `{}` nie stało się `[]`.
 * Ograniczenie ext-mongodb 1.15: Int64 o małej wartości wraca z importu jako Int32 (aplikacja zapisuje liczby jako int
 * PHP, więc nie ma to wpływu na dane strony).
 */
final class CollectionCodec
{
    private const TYPE_MAP = ['root' => 'stdClass', 'document' => 'stdClass', 'array' => 'array'];
    private const BATCH_SIZE = 500;

    /**
     * @param callable(string): void $writeLine wywoływane raz na dokument, wiersz bez końcowego "\n"
     * @return int liczba wyeksportowanych dokumentów
     */
    public function export(Collection $collection, callable $writeLine): int
    {
        $count = 0;
        foreach ($collection->find([], ['sort' => ['_id' => 1], 'typeMap' => self::TYPE_MAP]) as $document) {
            $writeLine(toCanonicalExtendedJSON(fromPHP($document)));
            $count++;
        }
        return $count;
    }

    /**
     * Wstawia dokumenty partiami; niczego nie usuwa (o wyczyszczeniu kolekcji decyduje wołający).
     *
     * @param iterable<string> $lines wiersze Extended JSON; puste są pomijane
     * @return int liczba wstawionych dokumentów
     * @throws \RuntimeException gdy wiersz nie jest poprawnym dokumentem Extended JSON (z numerem wiersza)
     */
    public function import(Collection $collection, iterable $lines): int
    {
        $count = 0;
        $batch = [];
        $lineNumber = 0;
        foreach ($lines as $line) {
            $lineNumber++;
            if (trim($line) === '') {
                continue;
            }
            $batch[] = $this->decode($collection->getCollectionName(), $line, $lineNumber);
            if (count($batch) === self::BATCH_SIZE) {
                $count += $this->insert($collection, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $count += $this->insert($collection, $batch);
        }
        return $count;
    }

    /**
     * Sprawdza wiersze tak jak import, ale niczego nie zapisuje - przed przywracaniem, żeby uszkodzone archiwum
     * nie zostawiło bazy w połowie wyczyszczonej.
     *
     * @param iterable<string> $lines wiersze Extended JSON; puste są pomijane
     * @return int liczba dokumentów
     * @throws \RuntimeException gdy wiersz nie jest poprawnym dokumentem Extended JSON (z nazwą kolekcji i numerem wiersza)
     */
    public function validate(string $collectionName, iterable $lines): int
    {
        $count = 0;
        $lineNumber = 0;
        foreach ($lines as $line) {
            $lineNumber++;
            if (trim($line) !== '') {
                $this->decode($collectionName, $line, $lineNumber);
                $count++;
            }
        }
        return $count;
    }

    private function decode(string $collectionName, string $line, int $lineNumber): object
    {
        $error = sprintf('Kolekcja %s, wiersz %d: niepoprawny dokument Extended JSON', $collectionName, $lineNumber);
        // fromJSON przyjmuje też tablicę JSON (np. "[1]" -> {"0": 1}); dokument musi być obiektem.
        if (!str_starts_with(ltrim($line), '{')) {
            throw new \RuntimeException($error . '.');
        }
        try {
            return toPHP(fromJSON($line), self::TYPE_MAP);
        } catch (UnexpectedValueException $e) {
            throw new \RuntimeException($error . ' (' . $e->getMessage() . ').', 0, $e);
        }
    }

    /** @param list<object> $batch */
    private function insert(Collection $collection, array $batch): int
    {
        return $collection->insertMany($batch)->getInsertedCount();
    }
}
