<?php
declare(strict_types=1);

namespace App\Post;

use App\Database;
use App\Group\GroupRepository;
use App\Http\ApiException;
use App\Http\AuthUser;
use App\Http\Input;
use App\Support\Clock;
use App\Support\Dates;
use App\Support\HtmlSanitizer;
use App\Support\Slugger;
use App\Upload\UploadService;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;

final class PostService
{
    public const MAX_IMAGES = 30;

    public function __construct(
        private readonly PostRepository $posts,
        private readonly GroupRepository $groups,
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
    public function create(array $in, AuthUser $user): array
    {
        $id = Input::newId($in) ?? new ObjectId();
        $attempt = Input::int($in, 'attempt', 1);
        if ($stored = $this->posts->findById($id)) {
            return $this->repeatedCreate($stored, $in, $attempt, $user);
        }
        $doc = ['_id' => $id] + $this->validate($in, $id);
        $now = Dates::now($this->clock);
        $doc += [
            'publishedAt' => $doc['status'] === 'published' ? $now : null,
            'createdBy' => new ObjectId($user->id),
            'updatedBy' => new ObjectId($user->id),
            'createdAt' => $now,
            'updatedAt' => $now,
            'version' => 1,
            'createAttempt' => $attempt,
        ];
        try {
            return Slugger::insertUnique(
                Slugger::slugify($doc['title']),
                $this->posts->slugExists(...),
                function (string $slug) use ($doc): array {
                    $doc['slug'] = $slug;
                    $this->posts->insert($doc);
                    return $doc;
                }
            );
        } catch (BulkWriteException $e) {
            // Inna próba skończyła się w trakcie tej (albo pięć razy zajęty slug: wtedy elementu nie ma).
            $stored = Database::isDuplicateKey($e) ? $this->posts->findById($id) : null;
            return $this->repeatedCreate($stored ?? throw $e, $in, $attempt, $user);
        }
    }

    /**
     * Element z tym `id` już jest. Nowsza próba tego samego formularza go poprawia. Spóźniona nie może cofnąć nowszego
     * tekstu ani skasować zdjęć, a po zwykłej edycji (createAttempt = null) to już cudza zmiana.
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function repeatedCreate(array $stored, array $in, int $attempt, AuthUser $user): array
    {
        if (($stored['createAttempt'] ?? PHP_INT_MAX) < $attempt) {
            return $this->update($stored['_id'], ['version' => $stored['version']] + $in, $user, $attempt);
        }
        return $this->isAlreadySaved($stored, $in, $stored['_id']) ? $stored : throw ApiException::editConflict();
    }

    /**
     * @param array<string,mixed> $in
     * @param int|null $attempt numer próby, gdy to ponowiony zapis nowego elementu; null = zwykła edycja
     * @return array<string,mixed>
     */
    public function update(ObjectId $id, array $in, AuthUser $user, ?int $attempt = null): array
    {
        $old = $this->posts->findById($id) ?? throw ApiException::notFound();
        $version = (int) ($old['version'] ?? 0);
        // Bez `version` w żądaniu (karta otwarta przed aktualizacją strony) porównujemy tylko z odczytem powyżej.
        if (Input::int($in, 'version', $version) !== $version) {
            return $this->isAlreadySaved($old, $in, $id) ? $old : throw ApiException::editConflict();
        }
        $set = $this->validate($in, $id);
        $now = Dates::now($this->clock);
        $set['updatedBy'] = new ObjectId($user->id);
        $set['updatedAt'] = $now;
        $set['createAttempt'] = $attempt;
        if ($set['status'] === 'published' && ($old['publishedAt'] ?? null) === null) {
            $set['publishedAt'] = $now;
        }
        // Pliki usuwamy dopiero po udanym zapisie: konflikt nie może skasować cudzych zdjęć.
        if (!$this->posts->update($id, $set, $version)) {
            throw ApiException::editConflict();
        }

        $kept = array_merge(array_column($set['images'], 'file'), array_column($set['images'], 'thumb'));
        foreach ($old['images'] ?? [] as $img) {
            foreach ([$img['file'], $img['thumb']] as $path) {
                if (!in_array($path, $kept, true)) {
                    $this->uploads->delete($path);
                }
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
        $post = $this->posts->findById($id) ?? throw ApiException::notFound();
        $this->posts->delete($id);
        foreach ($post['images'] ?? [] as $img) {
            $this->uploads->delete($img['file']);
            $this->uploads->delete($img['thumb']);
        }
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
        $targets = is_array($in['targets'] ?? null) ? $in['targets'] : [];

        return [
            'title' => Input::string($in, 'title', 200),
            'excerpt' => Input::string($in, 'excerpt', 500, false),
            'body' => $this->sanitizer->clean($body),
            'images' => $this->validateImages(Input::list($in, 'images'), $selfId),
            'targets' => [
                'news' => Input::bool($targets, 'news'),
                'groupIds' => $this->validateGroupIds(Input::list($targets, 'groupIds')),
            ],
            'status' => Input::oneOf($in, 'status', ['draft', 'published']),
        ];
    }

    /**
     * @param list<mixed> $images
     * @return list<array{file:string,thumb:string,w:int,h:int,alt:string}>
     */
    private function validateImages(array $images, ?ObjectId $selfId): array
    {
        if (count($images) > self::MAX_IMAGES) {
            throw ApiException::validation('Wpis może mieć maksymalnie ' . self::MAX_IMAGES . ' zdjęć.');
        }
        $out = [];
        foreach ($images as $img) {
            if (!is_array($img)
                || !is_string($img['file'] ?? null) || !$this->uploads->isImagePath($img['file'], 'posts')
                || !is_string($img['thumb'] ?? null) || !$this->uploads->isImagePath($img['thumb'], 'posts')) {
                throw ApiException::validation('Nieprawidłowe zdjęcie.');
            }
            if ($img['thumb'] !== preg_replace('/\.(webp|jpg)\z/', '_thumb.$1', $img['file'])) {
                throw ApiException::validation('Miniatura nie pasuje do zdjęcia.');
            }
            if (!$this->uploads->exists($img['file']) || !$this->uploads->exists($img['thumb'])) {
                throw ApiException::validation('Zdjęcie wygasło — dodaj je ponownie.');
            }
            $out[] = [
                'file' => $img['file'],
                'thumb' => $img['thumb'],
                'w' => Input::int($img, 'w'),
                'h' => Input::int($img, 'h'),
                'alt' => Input::string($img, 'alt', 300, false),
            ];
        }
        $paths = array_merge(array_column($out, 'file'), array_column($out, 'thumb'));
        if ($paths !== [] && $this->posts->filesUsedByOther($paths, $selfId)) {
            throw ApiException::validation('Zdjęcie jest już używane w innym wpisie.');
        }
        return $out;
    }

    /**
     * @param list<mixed> $ids
     * @return list<ObjectId>
     */
    private function validateGroupIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[0-9a-f]{24}\z/', $id)) {
                throw ApiException::validation('Nieznana grupa.');
            }
            $unique[$id] = new ObjectId($id);
        }
        $list = array_values($unique);
        if ($this->groups->countExisting($list) !== count($list)) {
            throw ApiException::validation('Nieznana grupa.');
        }
        return $list;
    }
}
