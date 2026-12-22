<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Backup\BackupCollections;
use App\Backup\BackupService;
use App\Backup\RestoreService;
use App\Backup\TarReader;
use App\Backup\TarWriter;
use App\Config;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApiTestCase;
use Tests\FakeMongoUri;
use Tests\RecordingNotifier;

final class RestoreServiceTest extends ApiTestCase
{
    private const TYPE_MAP = ['root' => 'stdClass', 'document' => 'stdClass', 'array' => 'array'];
    private const ARCHIVE_NAME = 'backup-2026-10-15.tar';

    private string $tmp;
    private string $uploadsOut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/przedszkole-restore-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->uploadsOut = $this->tmp . '/restore-uploads';
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmp);
        parent::tearDown();
    }

    private function service(?Config $config = null): RestoreService
    {
        return new RestoreService($this->db, $config ?? $this->config);
    }

    private function configWith(string $env, ?string $mongoUri = null, ?string $mongoDb = null): Config
    {
        return new Config($env, $mongoUri ?? $this->config->mongoUri, $mongoDb ?? $this->config->mongoDb, $this->config->jwtSecret, $this->config->uploadDir);
    }

    /** Kopia bieżącej bazy i uploads/ przez BackupService - to samo archiwum, które robi cron. */
    private function backup(): string
    {
        $result = (new BackupService($this->db, $this->uploadDir, $this->tmp . '/backups', $this->clock, new RecordingNotifier()))->run(true);
        $this->assertSame('done', $result->status, (string) $result->message);
        return (string) $result->archivePath;
    }

    private function upload(string $relative, string $contents): void
    {
        $path = $this->uploadDir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function seed(): void
    {
        $this->db->collection('posts')->insertMany([
            ['_id' => new ObjectId(), 'slug' => 'jesien', 'publishedAt' => new UTCDateTime(1760522400123), 'meta' => (object) [], 'tags' => []],
            ['_id' => new ObjectId(), 'slug' => 'zima', 'images' => [['file' => 'posts/2026/10/a.webp']]],
        ]);
        $this->db->collection('content_items')->insertOne(['page' => 'o-nas', 'order' => 1, 'title' => 'Zażółć gęślą jaźń']);
        $this->db->collection('groups')->insertOne(['slug' => 'biedronki', 'name' => 'Biedronki']);
        $this->db->collection('themes')->insertOne(['key' => 'zima', 'active' => true]);
        $this->db->collection('settings')->insertOne(['_id' => 'site', 'contact' => (object) ['phone' => '123']]);
        $this->createUser('admin', 'admin@test.pl');
    }

    /** @return array<string, list<object>> */
    private function snapshot(): array
    {
        $all = [];
        foreach (BackupCollections::NAMES as $name) {
            $all[$name] = $this->db->collection($name)->find([], ['sort' => ['_id' => 1], 'typeMap' => self::TYPE_MAP])->toArray();
        }
        return $all;
    }

    /** @param array<string, string> $entries */
    private function customArchive(array $entries): string
    {
        $path = $this->tmp . '/custom.tar';
        $writer = TarWriter::open($path);
        foreach ($entries as $name => $contents) {
            $writer->addString($name, $contents);
        }
        $writer->close();
        return $path;
    }

    /**
     * @param array<string, mixed> $manifestOverride
     * @return array<string, string> poprawny, pusty układ archiwum (do psucia w testach)
     */
    private static function emptyLayout(array $manifestOverride = []): array
    {
        $entries = [];
        foreach (BackupCollections::NAMES as $name) {
            $entries['db/' . $name . '.json'] = '';
        }
        $manifest = $manifestOverride + [
            'format' => 1,
            'createdAt' => '2026-10-15T12:00:00+02:00',
            'collections' => array_fill_keys(BackupCollections::NAMES, 0),
            'files' => 0,
            'bytes' => 0,
        ];
        $entries['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** Stan, który nie może się zmienić po odmowie: dodatkowy post, sesja, brak katalogu na pliki. */
    private function assertNothingChanged(): void
    {
        $this->assertSame(1, $this->db->collection('posts')->countDocuments(['slug' => 'po-kopii']));
        $this->assertSame(1, $this->db->collection('sessions')->countDocuments());
        $this->assertFileDoesNotExist($this->uploadsOut);
    }

    private function changeAfterBackup(): void
    {
        $this->db->collection('posts')->insertOne(['slug' => 'po-kopii']);
        $this->db->collection('sessions')->insertOne(['userId' => 'x', 'expiresAt' => new UTCDateTime()]);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function testRestoreRoundTrip(): void
    {
        $this->seed();
        $big = random_bytes(1024 * 1024 + 1); // większy niż kawałek TarReader
        $this->upload('posts/2026/10/a.webp', 'obraz');
        $this->upload('content/2026/10/duzy.pdf', $big);
        $this->upload('.htaccess', 'Options -Indexes');
        $originals = $this->snapshot();
        $archive = $this->backup();

        // Katastrofa: baza skasowana (z indeksami), ktoś zdążył coś dodać i się zalogować.
        $this->db->drop();
        $this->db->collection('posts')->insertOne(['slug' => 'smiec']);
        $this->db->collection('sessions')->insertOne(['userId' => 'x']);

        $service = $this->service();
        $result = $service->restore($archive, $this->uploadsOut, $service->target(), false);

        $this->assertSame(['posts' => 2, 'content_items' => 1, 'groups' => 1, 'themes' => 1, 'settings' => 1, 'users' => 1], $result['collections']);
        $this->assertSame(3, $result['files']);
        $this->assertEquals($originals, $this->snapshot());
        $this->assertInstanceOf(\stdClass::class, $this->snapshot()['posts'][0]->meta);
        $this->assertSame(0, $this->db->collection('sessions')->countDocuments());

        $emailIndex = array_filter(
            iterator_to_array($this->db->collection('users')->listIndexes()),
            fn ($index): bool => $index->getKey() === ['email' => 1]
        );
        $this->assertCount(1, $emailIndex);
        $this->assertTrue(array_values($emailIndex)[0]->isUnique());

        $this->assertSame('obraz', file_get_contents($this->uploadsOut . '/posts/2026/10/a.webp'));
        $this->assertSame(hash('sha256', $big), hash_file('sha256', $this->uploadsOut . '/content/2026/10/duzy.pdf'));
        $this->assertSame('Options -Indexes', file_get_contents($this->uploadsOut . '/.htaccess'));
    }

    public function testRestoreIntoExistingEmptyUploadsOut(): void
    {
        $this->upload('a.webp', 'a');
        $archive = $this->backup();
        mkdir($this->uploadsOut);

        $service = $this->service();
        $this->assertSame(1, $service->restore($archive, $this->uploadsOut . '/', $service->target(), false)['files']);
        $this->assertSame('a', file_get_contents($this->uploadsOut . '/a.webp'));
    }

    public function testPlanReadsManifestWithoutWriting(): void
    {
        $this->seed();
        $this->upload('posts/a.webp', 'obraz');
        $archive = $this->backup();
        $this->changeAfterBackup();

        $plan = $this->service()->plan($archive);

        $this->assertSame([
            'target' => parse_url($this->config->mongoUri, PHP_URL_HOST) . ':27017/' . $this->config->mongoDb,
            'createdAt' => '2026-10-15T12:00:00+02:00',
            'collections' => ['posts' => 2, 'content_items' => 1, 'groups' => 1, 'themes' => 1, 'settings' => 1, 'users' => 1],
            'files' => 1,
            'bytes' => strlen('obraz'),
        ], $plan);
        $this->assertNothingChanged();
    }

    public function testWrongConfirmChangesNothing(): void
    {
        $this->seed();
        $this->upload('a.webp', 'a');
        $archive = $this->backup();
        $this->changeAfterBackup();

        foreach (['', 'mongo:27017/przedszkole', 'MONGO:27017/przedszkole_test', 'mongo:27017/przedszkole_test '] as $confirm) {
            try {
                $this->service()->restore($archive, $this->uploadsOut, $confirm, true);
                $this->fail('Restore przyjął błędne potwierdzenie: ' . $confirm);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString(parse_url($this->config->mongoUri, PHP_URL_HOST) . ':27017/' . $this->config->mongoDb, $e->getMessage());
            }
            $this->assertNothingChanged();
        }
    }

    public function testProdRequiresProductionFlag(): void
    {
        $this->seed();
        $archive = $this->backup();
        $this->changeAfterBackup();
        $prod = $this->service($this->configWith('prod'));

        try {
            $prod->restore($archive, $this->uploadsOut, $prod->target(), false);
            $this->fail('Restore przy APP_ENV=prod bez --production');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('--production', $e->getMessage());
        }
        $this->assertNothingChanged();

        $prod->restore($archive, $this->uploadsOut, $prod->target(), true);
        $this->assertSame(0, $this->db->collection('posts')->countDocuments(['slug' => 'po-kopii']));
        $this->assertSame(0, $this->db->collection('sessions')->countDocuments());
    }

    public function testTargetNeverContainsCredentials(): void
    {
        $cases = [
            'mongodb://mongo:27017' => 'mongo:27017/przedszkole',
            'mongodb://mongo:27017/' => 'mongo:27017/przedszkole',
            FakeMongoUri::build('u:p', 'c.x.net/?retryWrites=true', true) => 'c.x.net/przedszkole',
            FakeMongoUri::build('admin:s3cr%40t', 'cluster0.x.mongodb.net/?retryWrites=true&w=majority', true) => 'cluster0.x.mongodb.net/przedszkole',
            FakeMongoUri::build('u:p', 'h1.x.net:27017,h2.x.net:27017/admin?replicaSet=rs0') => 'h1.x.net:27017,h2.x.net:27017/przedszkole',
            // Niezakodowany "/" w haśle (błędny URI) - mimo to nic z hasła nie trafia do wyniku.
            FakeMongoUri::build('u:pa/ss', 'db.x.net') => 'db.x.net/przedszkole',
            'mongodb://[::1]:27017/?directConnection=true' => '[::1]:27017/przedszkole',
        ];
        foreach ($cases as $uri => $expected) {
            $target = $this->service($this->configWith('dev', $uri, 'przedszkole'))->target();
            $this->assertSame($expected, $target, $uri);
            $this->assertStringNotContainsString('@', $target);
        }
    }

    public function testUnreadableHostIsRejected(): void
    {
        foreach (['mongodb:///tmp/mongo.sock', 'mongodb://?appName=x', 'mongo:27017', FakeMongoUri::build('u:p', '')] as $uri) {
            try {
                $this->service($this->configWith('dev', $uri))->target();
                $this->fail('Przyjęto URI: ' . $uri);
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString('u:p', $e->getMessage());
            }
        }
    }

    /** @return iterable<string, array{\Closure(string): string, string}> uszkodzenie archiwum => fragment komunikatu */
    public static function corruptions(): iterable
    {
        yield 'ucięte' => [static function (string $archive): string {
            $copy = $archive . '.cut';
            file_put_contents($copy, substr((string) file_get_contents($archive), 0, (int) (filesize($archive) / 2)));
            return $copy;
        }, 'ucięte'];
        yield 'zepsuty wiersz w danych kolekcji (sumy nagłówków się zgadzają)' => [static function (string $archive): string {
            // Ostatnia kolekcja (users): uszkodzenie wykryte dopiero przy jej odczycie, a wcześniejsze kolekcje są poprawne.
            $offset = null;
            foreach (TarReader::open($archive)->entries() as $entry) {
                if ($entry['name'] === 'db/users.json') {
                    $offset = $entry['offset'];
                }
            }
            $bytes = (string) file_get_contents($archive);
            $bytes[(int) $offset] = 'X';
            file_put_contents($archive, $bytes);
            return $archive;
        }, 'users'];
    }

    #[DataProvider('corruptions')]
    public function testCorruptArchiveIsRejectedBeforeWriting(\Closure $corrupt, string $message): void
    {
        $this->seed();
        $this->upload('a.webp', 'a');
        $archive = $corrupt($this->backup());
        $this->changeAfterBackup();

        try {
            $this->service()->restore($archive, $this->uploadsOut, $this->service()->target(), false);
            $this->fail('Uszkodzone archiwum zostało przyjęte');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertNothingChanged();
        $this->assertSame(1, $this->db->collection('users')->countDocuments());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidLayouts(): iterable
    {
        yield 'inny format' => [self::emptyLayout(['format' => 2]), 'format'];
        yield 'brak manifestu' => [array_diff_key(self::emptyLayout(), ['manifest.json' => '']), 'manifest.json'];
        yield 'manifest nie jest JSON-em' => [['manifest.json' => '{'] + self::emptyLayout(), 'manifest.json'];
        yield 'brak kolekcji' => [array_diff_key(self::emptyLayout(), ['db/users.json' => '']), 'db/users.json'];
        yield 'nieznany wpis' => [self::emptyLayout() + ['db/sessions.json' => ''], 'db/sessions.json'];
        yield 'zła liczba dokumentów' => [['db/posts.json' => "{\"slug\":\"a\"}\n"] + self::emptyLayout(), 'posts'];
        yield 'zła liczba plików' => [self::emptyLayout() + ['uploads/a.webp' => 'a'], 'plików'];
        yield 'zła liczba bajtów' => [self::emptyLayout(['files' => 1, 'bytes' => 5]) + ['uploads/a.webp' => 'a'], 'bajtów'];
        yield 'liczniki kolekcji nie pasują do listy' => [self::emptyLayout(['collections' => ['posts' => 0]]), 'kolekcj'];
    }

    /** @param array<string, string> $entries */
    #[DataProvider('invalidLayouts')]
    public function testInvalidArchiveIsRejectedBeforeWriting(array $entries, string $message): void
    {
        $archive = $this->customArchive($entries);
        $this->changeAfterBackup();

        foreach ([fn () => $this->service()->plan($archive), fn () => $this->service()->restore($archive, $this->uploadsOut, $this->service()->target(), false)] as $call) {
            try {
                $call();
                $this->fail('Niepoprawne archiwum zostało przyjęte');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertNothingChanged();
        }
    }

    public function testDuplicateUploadEntryIsRejectedBeforeWriting(): void
    {
        $path = $this->tmp . '/dup.tar';
        $layout = self::emptyLayout(['files' => 2, 'bytes' => 2]);
        $writer = TarWriter::open($path);
        $writer->addString('uploads/a.webp', 'a');
        $writer->addString('uploads/a.webp', 'b');
        foreach ($layout as $name => $contents) {
            $writer->addString($name, $contents);
        }
        $writer->close();
        $this->changeAfterBackup();

        try {
            $this->service()->restore($path, $this->uploadsOut, $this->service()->target(), false);
            $this->fail('Powtórzony wpis został przyjęty');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('uploads/a.webp', $e->getMessage());
        }
        $this->assertNothingChanged();
    }

    public function testNonEmptyUploadsOutIsRefused(): void
    {
        $this->seed();
        $this->upload('a.webp', 'nowy');
        $archive = $this->backup();
        $this->changeAfterBackup();
        mkdir($this->uploadsOut);
        file_put_contents($this->uploadsOut . '/a.webp', 'stary');

        try {
            $this->service()->restore($archive, $this->uploadsOut, $this->service()->target(), false);
            $this->fail('Niepusty katalog na pliki został przyjęty');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('nie jest pusty', $e->getMessage());
        }
        $this->assertSame('stary', file_get_contents($this->uploadsOut . '/a.webp'));
        $this->assertSame(1, $this->db->collection('posts')->countDocuments(['slug' => 'po-kopii']));
        $this->assertSame(1, $this->db->collection('sessions')->countDocuments());
    }

    public function testUploadsOutSymlinkOrFileIsRefused(): void
    {
        $archive = $this->backup();
        $this->changeAfterBackup();
        mkdir($this->tmp . '/gdzie-indziej');
        symlink($this->tmp . '/gdzie-indziej', $this->uploadsOut);
        file_put_contents($this->tmp . '/plik', 'x');

        foreach ([$this->uploadsOut, $this->tmp . '/plik'] as $out) {
            try {
                $this->service()->restore($archive, $out, $this->service()->target(), false);
                $this->fail('Przyjęto katalog na pliki: ' . $out);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($out, $e->getMessage());
            }
        }
        $this->assertSame([], array_values(array_diff(scandir($this->tmp . '/gdzie-indziej') ?: [], ['.', '..'])));
        $this->assertSame(1, $this->db->collection('posts')->countDocuments(['slug' => 'po-kopii']));
        $this->assertSame(1, $this->db->collection('sessions')->countDocuments());
    }
}
