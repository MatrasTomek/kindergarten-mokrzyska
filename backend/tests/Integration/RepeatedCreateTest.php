<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Content\ContentRepository;
use App\Content\ContentService;
use App\Group\GroupRepository;
use App\Http\AuthUser;
use App\Post\PostRepository;
use App\Post\PostService;
use App\Support\HtmlSanitizer;
use App\Upload\UploadService;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApiTestCase;
use Tests\Fixtures;
use Tests\HookClock;

/** Zapis nowego elementu się udał, ale telefon zgubił odpowiedź: ponowne „Zapisz” nie może utworzyć drugiego. */
final class RepeatedCreateTest extends ApiTestCase
{
    private const ID = '6769a1f0c0ffee0123456789';

    /** @return array<string,array{string,string,string,array<string,mixed>}> */
    public static function editors(): array
    {
        return [
            'wpis' => ['/api/admin/posts', 'posts', 'posts', ['id' => self::ID, 'title' => 'Bal', 'excerpt' => '', 'body' => '', 'targets' => ['news' => true, 'groupIds' => []], 'status' => 'published']],
            'treść' => ['/api/admin/content', 'content_items', 'content', ['id' => self::ID, 'page' => 'dokumenty', 'title' => 'Statut', 'body' => '', 'attachments' => [], 'order' => 1, 'status' => 'draft']],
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
    public function testSecondSaveUpdatesTheItemFromTheFirst(string $url, string $collection, string $context, array $input): void
    {
        $t = $this->token();
        $input['images'] = [$this->image($context, $t)];
        $first = $this->json($this->request('POST', $url, $input, $t));
        self::assertSame(self::ID, $first['id']);

        $res = $this->request('POST', $url, ['title' => 'Poprawiony'] + $input, $t);
        self::assertSame(201, $res->getStatusCode());
        $again = $this->json($res);
        self::assertSame([self::ID, 'Poprawiony', 2], [$again['id'], $again['title'], $again['version']]);
        self::assertSame(1, $this->db->collection($collection)->countDocuments([]));
        self::assertFileExists("{$this->uploadDir}/{$input['images'][0]['file']}");
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testSecondSaveDoesNotOverwriteLaterEditByAnotherPerson(string $url, string $collection, string $context, array $input): void
    {
        $t = $this->token();
        $this->request('POST', $url, $input, $t);
        $this->request('PUT', "$url/" . self::ID, ['title' => 'Cudza zmiana', 'version' => 1] + $input, $t);

        self::assertSame(409, $this->request('POST', $url, ['title' => 'Mój'] + $input, $t)->getStatusCode());
        self::assertSame('Cudza zmiana', $this->json($this->request('GET', "$url/" . self::ID, token: $t))['title']);
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testInvalidIdIsRejected(string $url, string $collection, string $context, array $input): void
    {
        $t = $this->token();
        foreach (['', 'abc', self::ID . "\n", 5, ['$ne' => 1]] as $id) {
            self::assertSame(400, $this->request('POST', $url, ['id' => $id] + $input, $t)->getStatusCode());
        }
        self::assertSame(0, $this->db->collection($collection)->countDocuments([]));
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('editors')]
    public function testSaveWithoutIdStillWorks(string $url, string $collection, string $context, array $input): void
    {
        unset($input['id']);
        $t = $this->token();
        self::assertSame(201, $this->request('POST', $url, $input, $t)->getStatusCode());
        self::assertSame(201, $this->request('POST', $url, $input, $t)->getStatusCode());
        self::assertSame(2, $this->db->collection($collection)->countDocuments([]));
    }

    /** Pierwszy zapis kończy się dopiero w trakcie drugiego (już po sprawdzeniu, czy element istnieje). */
    public function testBothSavesAtTheSameTimeCreateOneItem(): void
    {
        [$postInput, $contentInput] = [self::editors()['wpis'][3], self::editors()['treść'][3]];
        $posts = new PostRepository($this->db);
        $uploads = new UploadService($this->config, $this->clock);
        $user = new AuthUser((string) new ObjectId(), 'user');

        $post = fn ($clock) => new PostService($posts, new GroupRepository($this->db), new HtmlSanitizer(), $uploads, $clock);
        $saved = $post(new HookClock($this->clock, fn () => $post($this->clock)->create($postInput, $user)))->create($postInput, $user);
        self::assertSame(2, $saved['version']);
        self::assertSame(1, $this->db->collection('posts')->countDocuments([]));

        $content = fn ($clock) => new ContentService(new ContentRepository($this->db), $posts, new HtmlSanitizer(), $uploads, $clock);
        $saved = $content(new HookClock($this->clock, fn () => $content($this->clock)->create($contentInput)))->create($contentInput);
        self::assertSame(2, $saved['version']);
        self::assertSame(1, $this->db->collection('content_items')->countDocuments([]));
    }
}
