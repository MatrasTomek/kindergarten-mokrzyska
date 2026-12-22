<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Post\PostRepository;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApiTestCase;
use Tests\Fixtures;

/** Dwie osoby edytują to samo: późniejszy zapis ze starego formularza nie może skasować zmian ani plików pierwszej. */
final class EditConflictTest extends ApiTestCase
{
    /** @return array<string,array{string,string,array<string,mixed>}> */
    public static function editors(): array
    {
        return [
            'wpis' => ['/api/admin/posts', 'posts', ['title' => 'Bal', 'excerpt' => '', 'body' => '', 'targets' => ['news' => true, 'groupIds' => []], 'status' => 'draft']],
            'treść' => ['/api/admin/content', 'content', ['page' => 'dokumenty', 'title' => 'Statut', 'body' => '', 'attachments' => [], 'order' => 1, 'status' => 'draft']],
        ];
    }

    /** @return array<string,mixed> */
    private function image(string $context, string $token): array
    {
        return $this->json($this->request('POST', '/api/admin/uploads/image', ['context' => $context], $token, files: [
            'image' => Fixtures::uploaded(Fixtures::webp(), 'a.webp'),
            'thumb' => Fixtures::uploaded(Fixtures::webp(10, 8), 't.webp'),
        ])) + ['alt' => ''];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testStaleSaveIsRejectedAndKeepsOtherPersonsPhoto(string $url, string $context, array $input): void
    {
        $t = $this->token();
        $one = $this->image($context, $t);
        $two = $this->image($context, $t);
        $loaded = $this->json($this->request('POST', $url, $input + ['images' => [$one]], $t));
        self::assertSame(1, $loaded['version']);

        $first = $this->json($this->request('PUT', "$url/{$loaded['id']}", ['images' => [$one, $two], 'version' => 1] + $input, $t));
        self::assertSame(2, $first['version']);

        $res = $this->request('PUT', "$url/{$loaded['id']}", ['title' => 'Stary formularz', 'images' => [$one], 'version' => 1] + $input, $t);
        self::assertSame(409, $res->getStatusCode());
        self::assertSame('EDIT_CONFLICT', $this->json($res)['error']['code']);
        self::assertFileExists("{$this->uploadDir}/{$two['file']}");
        self::assertSame($first, $this->json($this->request('GET', "$url/{$loaded['id']}", token: $t)));
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testItemsSavedBeforeVersionsWereIntroducedCanBeEdited(string $url, string $context, array $input): void
    {
        $t = $this->token();
        $item = $this->json($this->request('POST', $url, $input + ['images' => []], $t));
        $this->db->collection($context === 'posts' ? 'posts' : 'content_items')->updateMany([], ['$unset' => ['version' => '']]);
        self::assertSame(0, $this->json($this->request('GET', "$url/{$item['id']}", token: $t))['version']);

        self::assertSame(200, $this->request('PUT', "$url/{$item['id']}", $input + ['images' => [], 'version' => 0], $t)->getStatusCode());
        self::assertSame(409, $this->request('PUT', "$url/{$item['id']}", ['title' => 'Inny'] + $input + ['images' => [], 'version' => 0], $t)->getStatusCode());
    }

    /** Zapis się udał, ale telefon zgubił odpowiedź: ponowne „Zapisz” to nie cudza zmiana. */
    #[DataProvider('editors')]
    public function testRepeatedIdenticalSaveIsNotConflict(string $url, string $context, array $input): void
    {
        $t = $this->token();
        $item = $this->json($this->request('POST', $url, $input + ['images' => []], $t));
        $save = ['title' => 'Nowy', 'images' => [$this->image($context, $t)], 'version' => 1] + $input;
        $first = $this->json($this->request('PUT', "$url/{$item['id']}", $save, $t));
        $again = $this->request('PUT', "$url/{$item['id']}", $save, $t);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame($first, $this->json($again));
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testVersionMustBeInteger(string $url, string $context, array $input): void
    {
        $t = $this->token();
        $item = $this->json($this->request('POST', $url, $input + ['images' => []], $t));
        self::assertSame(400, $this->request('PUT', "$url/{$item['id']}", $input + ['images' => [], 'version' => ['$gt' => 0]], $t)->getStatusCode());
    }

    public function testStaleSaveWithSimilarNumericTitleIsConflict(): void
    {
        // PHP uważa '1' i '01' za równe przy ==; to nadal inny tytuł, więc nie „już zapisane”.
        $t = $this->token();
        $input = ['title' => '1', 'images' => []] + self::editors()['wpis'][2];
        $item = $this->json($this->request('POST', '/api/admin/posts', $input, $t));
        $this->request('PUT', "/api/admin/posts/{$item['id']}", $input + ['version' => 1], $t);
        self::assertSame(409, $this->request('PUT', "/api/admin/posts/{$item['id']}", ['title' => '01', 'version' => 1] + $input, $t)->getStatusCode());
    }

    public function testOnlyOneOfTwoSimultaneousUpdatesWins(): void
    {
        $item = $this->json($this->request('POST', '/api/admin/posts', self::editors()['wpis'][2] + ['images' => []], $this->token()));
        $posts = new PostRepository($this->db);
        $id = new ObjectId($item['id']);
        self::assertTrue($posts->update($id, ['title' => 'A'], 1));
        self::assertFalse($posts->update($id, ['title' => 'B'], 1));
        self::assertSame('A', $posts->findById($id)['title']);
    }

    public function testPublicContentDoesNotShowVersion(): void
    {
        $this->request('POST', '/api/admin/content', ['status' => 'published', 'images' => []] + self::editors()['treść'][2], $this->token());
        self::assertArrayNotHasKey('version', $this->json($this->request('GET', '/api/content/dokumenty'))[0]);
    }
}
