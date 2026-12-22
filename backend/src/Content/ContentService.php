<?php
declare(strict_types=1);

namespace App\Content;

use App\Database;
use App\Http\ApiException;
use App\Http\Input;
use App\Post\PostRepository;
use App\Support\Clock;
use App\Support\Dates;
use App\Support\HtmlSanitizer;
use App\Upload\UploadService;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;

final class ContentService
{
    public function __construct(
        private readonly ContentRepository $items,
        private readonly PostRepository $posts,
        private readonly HtmlSanitizer $sanitizer,
        private readonly UploadService $uploads,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Formularz nadaje nowemu elementowi `id` i ponawia zapis z tym samym `id` oraz kolejnym numerem próby: jeśli
     * poprzedni się udał, a telefon tylko zgubił odpowiedź, element zostaje poprawiony zamiast powstać drugi raz.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function create(array $in): array
    {
        $id = Input::newId($in) ?? new ObjectId();
        $attempt = Input::int($in, 'attempt', 1);
        if ($stored = $this->items->findById($id)) {
            return $this->repeatedCreate($stored, $in, $attempt);
        }
        $doc = ['_id' => $id] + $this->validate($in, $id);
        $doc['version'] = 1;
        $doc['createAttempt'] = $attempt;
        $doc['createdAt'] = $doc['updatedAt'] = Dates::now($this->clock);
        try {
            $this->items->insert($doc);
        } catch (BulkWriteException $e) {
            // Inna próba skończyła się w trakcie tej.
            $stored = Database::isDuplicateKey($e) ? $this->items->findById($id) : null;
            return $this->repeatedCreate($stored ?? throw $e, $in, $attempt);
        }
        return $doc;
    }

    /**
     * Element z tym `id` już jest. Nowsza próba tego samego formularza go poprawia. Spóźniona nie może cofnąć nowszego
     * tekstu ani skasować zdjęć, a po zwykłej edycji (createAttempt = null) to już cudza zmiana.
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function repeatedCreate(array $stored, array $in, int $attempt): array
    {
        if (($stored['createAttempt'] ?? PHP_INT_MAX) < $attempt) {
            return $this->update($stored['_id'], ['version' => $stored['version']] + $in, $attempt);
        }
        return $this->isAlreadySaved($stored, $in, $stored['_id']) ? $stored : throw ApiException::editConflict();
    }

    /**
     * @param array<string,mixed> $in
     * @param int|null $attempt numer próby, gdy to ponowiony zapis nowego elementu; null = zwykła edycja
     * @return array<string,mixed>
     */
    public function update(ObjectId $id, array $in, ?int $attempt = null): array
    {
        $old = $this->items->findById($id) ?? throw ApiException::notFound();
        $version = (int) ($old['version'] ?? 0);
        // Bez `version` w żądaniu (karta otwarta przed aktualizacją strony) porównujemy tylko z odczytem powyżej.
        if (Input::int($in, 'version', $version) !== $version) {
            return $this->isAlreadySaved($old, $in, $id) ? $old : throw ApiException::editConflict();
        }
        $set = $this->validate($in, $id);
        $set['updatedAt'] = Dates::now($this->clock);
        $set['createAttempt'] = $attempt;
        // Pliki usuwamy dopiero po udanym zapisie: konflikt nie może skasować cudzych załączników.
        if (!$this->items->update($id, $set, $version)) {
            throw ApiException::editConflict();
        }
        $kept = $this->files($set);
        foreach ($this->files($old) as $path) {
            if (!in_array($path, $kept, true)) {
                $this->uploads->delete($path);
            }
        }
        // Nie ponowny odczyt: mógłby zwrócić wersję zapisaną tuż po naszej przez kogoś innego.
        return ['version' => $version + 1] + $set + $old;
    }

    /**
     * Ponowione „Zapisz” po zgubionej odpowiedzi (słaby zasięg): w bazie jest już dokładnie to, co w formularzu.
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $in
     */
    private function isAlreadySaved(array $stored, array $in, ObjectId $id): bool
    {
        try {
            $submitted = $this->validate($in, $id);
        } catch (ApiException) {
            return false; // np. zdjęcie usunięte przez drugą osobę: to też konflikt, a nie błąd formularza
        }
        // Porównanie przez JSON: ObjectId według wartości, a teksty dokładnie (== uznałoby tytuły „1” i „01” za równe).
        $fields = array_map(fn (string $key): mixed => $stored[$key] ?? null, array_keys($submitted));
        return json_encode($fields) === json_encode(array_values($submitted));
    }

    public function delete(ObjectId $id): void
    {
        $old = $this->items->findById($id) ?? throw ApiException::notFound();
        $this->items->delete($id);
        foreach ($this->files($old) as $path) {
            $this->uploads->delete($path);
        }
    }

    /**
     * @param array<string,mixed> $doc
     * @return list<string>
     */
    private function files(array $doc): array
    {
        $paths = array_column($doc['attachments'] ?? [], 'file');
        foreach ($doc['images'] ?? [] as $img) {
            $paths[] = $img['file'];
            $paths[] = $img['thumb'];
        }
        return $paths;
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function validate(array $in, ?ObjectId $selfId): array
    {
        $body = $in['body'] ?? '';
        if (!is_string($body) || strlen($body) > 100_000) {
            throw ApiException::validation('Treść jest nieprawidłowa lub za długa.');
        }
        $attachments = [];
        foreach (Input::list($in, 'attachments') as $a) {
            if (!is_array($a) || !is_string($a['file'] ?? null) || !$this->uploads->isPdfPath($a['file'])) {
                throw ApiException::validation('Nieprawidłowy załącznik.');
            }
            if (!$this->uploads->exists($a['file'])) {
                throw ApiException::validation('Plik wygasł — dodaj go ponownie.');
            }
            $attachments[] = ['file' => $a['file'], 'name' => Input::string($a, 'name', 200), 'size' => Input::int($a, 'size')];
        }
        $images = [];
        foreach (Input::list($in, 'images') as $img) {
            if (!is_array($img)
                || !is_string($img['file'] ?? null) || !$this->uploads->isImagePath($img['file'], 'content')
                || !is_string($img['thumb'] ?? null) || !$this->uploads->isImagePath($img['thumb'], 'content')) {
                throw ApiException::validation('Nieprawidłowe zdjęcie.');
            }
            if ($img['thumb'] !== preg_replace('/\.(webp|jpg)\z/', '_thumb.$1', $img['file'])) {
                throw ApiException::validation('Miniatura nie pasuje do zdjęcia.');
            }
            if (!$this->uploads->exists($img['file']) || !$this->uploads->exists($img['thumb'])) {
                throw ApiException::validation('Zdjęcie wygasło — dodaj je ponownie.');
            }
            $images[] = ['file' => $img['file'], 'thumb' => $img['thumb'], 'w' => Input::int($img, 'w'), 'h' => Input::int($img, 'h'), 'alt' => Input::string($img, 'alt', 300, false)];
        }
        if (count($attachments) > 50 || count($images) > 30) {
            throw ApiException::validation('Za dużo plików w jednym elemencie.');
        }
        $paths = array_merge(array_column($attachments, 'file'), array_column($images, 'file'), array_column($images, 'thumb'));
        if ($paths !== [] && ($this->items->filesUsedByOther($paths, $selfId) || $this->posts->filesUsedByOther($paths, null))) {
            throw ApiException::validation('Plik jest już używany w innym miejscu.');
        }
        return [
            'page' => Input::oneOf($in, 'page', ContentPages::ALL),
            'title' => Input::string($in, 'title', 200),
            'body' => $this->sanitizer->clean($body),
            'attachments' => $attachments,
            'images' => $images,
            'order' => Input::int($in, 'order', 0),
            'status' => Input::oneOf($in, 'status', ['draft', 'published']),
        ];
    }
}
