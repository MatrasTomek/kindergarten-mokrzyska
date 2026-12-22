<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Content\ContentRepository;
use App\Content\ContentService;
use App\Group\GroupRepository;
use App\Http\ApiException;
use App\Http\AuthUser;
use App\Post\PostRepository;
use App\Post\PostService;
use App\Support\Clock;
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

        $res = $this->request('POST', $url, ['title' => 'Poprawiony', 'attempt' => 2] + $input, $t);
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

        self::assertSame(409, $this->request('POST', $url, ['title' => 'Mój', 'attempt' => 2] + $input, $t)->getStatusCode());
        self::assertSame('Cudza zmiana', $this->json($this->request('GET', "$url/" . self::ID, token: $t))['title']);
    }

    /** Zgubione dwie odpowiedzi pod rząd, a między nimi poprawki. */
    #[DataProvider('editors')]
    public function testThirdSaveIsNotMistakenForAnotherPersonsEdit(string $url, string $collection, string $context, array $input): void
    {
        $t = $this->token();
        foreach (['Raz', 'Dwa', 'Trzy'] as $i => $title) {
            self::assertSame(201, $this->request('POST', $url, ['title' => $title, 'attempt' => $i + 1] + $input, $t)->getStatusCode());
        }
        self::assertSame('Trzy', $this->json($this->request('GET', "$url/" . self::ID, token: $t))['title']);
    }

    /** Pierwszy zapis utknął na serwerze i dociera po poprawionym: nie może cofnąć tekstu ani skasować zdjęć. */
    #[DataProvider('editors')]
    public function testLateFirstSaveDoesNotUndoTheCorrectedOne(string $url, string $collection, string $context, array $input): void
    {
        $t = $this->token();
        $one = $this->image($context, $t);
        $two = $this->image($context, $t);
        $corrected = ['title' => 'Poprawiony', 'images' => [$one, $two], 'attempt' => 2] + $input;
        $saved = $this->json($this->request('POST', $url, $corrected, $t));

        self::assertSame(409, $this->request('POST', $url, ['images' => [$one], 'attempt' => 1] + $input, $t)->getStatusCode());
        self::assertSame($saved, $this->json($this->request('GET', "$url/" . self::ID, token: $t)));
        self::assertFileExists("{$this->uploadDir}/{$two['file']}");
        // Ta sama próba dostarczona dwa razy: już zapisana, bez nowej wersji.
        $again = $this->request('POST', $url, $corrected, $t);
        self::assertSame([201, $saved], [$again->getStatusCode(), $this->json($again)]);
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

    /**
     * Druga próba kończy się, gdy trwa pierwsza (już po sprawdzeniu, czy element istnieje), albo odwrotnie.
     *
     * @return array<string,array{int,int,string}>
     */
    public static function overlapping(): array
    {
        return ['pierwsza kończy się wcześniej' => [2, 1, 'próba 2'], 'pierwsza kończy się później' => [1, 2, 'próba 2']];
    }

    #[DataProvider('overlapping')]
    public function testOverlappingSavesCreateOneItemWithTheNewestText(int $outer, int $inner, string $expected): void
    {
        [$postInput, $contentInput] = [self::editors()['wpis'][3], self::editors()['treść'][3]];
        $input = fn (array $base, int $attempt) => ['title' => "próba $attempt", 'attempt' => $attempt] + $base;
        $posts = new PostRepository($this->db);
        $content = new ContentRepository($this->db);
        $uploads = new UploadService($this->config, $this->clock);
        $user = new AuthUser((string) new ObjectId(), 'user');

        $post = fn (Clock $clock) => new PostService($posts, new GroupRepository($this->db), new HtmlSanitizer(), $uploads, $clock);
        $this->ignoreConflict(fn () => $post(new HookClock($this->clock, fn () => $post($this->clock)->create($input($postInput, $inner), $user)))->create($input($postInput, $outer), $user));
        self::assertSame([$expected], array_column($this->db->collection('posts')->find()->toArray(), 'title'));

        $item = fn (Clock $clock) => new ContentService($content, $posts, new HtmlSanitizer(), $uploads, $clock);
        $this->ignoreConflict(fn () => $item(new HookClock($this->clock, fn () => $item($this->clock)->create($input($contentInput, $inner))))->create($input($contentInput, $outer)));
        self::assertSame([$expected], array_column($this->db->collection('content_items')->find()->toArray(), 'title'));
    }

    private function ignoreConflict(\Closure $save): void
    {
        try {
            $save();
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
    }
}
