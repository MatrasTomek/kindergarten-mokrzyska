<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Backup\BackupArchive;
use App\Backup\BackupDir;
use App\Backup\BackupResult;
use App\Backup\BackupService;
use App\Backup\PhpMailNotifier;
use App\Backup\RestoreService;
use App\Backup\TarReader;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use Tests\ApiTestCase;
use Tests\FakeMongoUri;
use Tests\RecordingNotifier;

final class BackupServiceTest extends ApiTestCase
{
    private string $tmp;
    private string $backupDir;
    private RecordingNotifier $notifier;
    /** Liczba listowań uploads w serviceHookedAfterListing (2 = hak wywołany). */
    private int $hookCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/przedszkole-backup-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        $this->backupDir = $this->tmp . '/backups';
        $this->notifier = new RecordingNotifier();
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmp);
        parent::tearDown();
    }

    private function service(?string $backupDir = null, ?RecordingNotifier $notifier = null): BackupService
    {
        return new BackupService($this->db, $this->uploadDir, $backupDir ?? $this->backupDir, $this->clock, $notifier ?? $this->notifier);
    }

    /**
     * Serwis, którego archiwum woła $duringWrite(ścieżka .part albo '' gdy jej nie ma) zaraz po wylistowaniu uploads
     * do zapisu. Pierwsze listowanie służy oszacowaniu miejsca, drugie - zapisowi; hak działa tylko przy drugim.
     *
     * @param \Closure(string): void $duringWrite
     */
    private function serviceHookedAfterListing(\Closure $duringWrite): BackupService
    {
        $scanner = new BackupArchive($this->db, $this->uploadDir);
        $list = function () use ($scanner, $duringWrite): array {
            $files = $scanner->uploadFiles();
            if (++$this->hookCalls === 2) {
                $duringWrite((glob($this->backupDir . '/backup-*.tar.part') ?: [''])[0]);
            }
            return $files;
        };
        $archive = new BackupArchive($this->db, $this->uploadDir, $list);
        return new BackupService($this->db, $this->uploadDir, $this->backupDir, $this->clock, $this->notifier, null, $archive);
    }

    private function backup(bool $force = false): BackupResult
    {
        return $this->service()->run($force);
    }

    private function upload(string $relative, string $contents): void
    {
        $path = $this->uploadDir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /** @return list<string> nazwy plików w katalogu kopii pasujące do wzorca, posortowane */
    private function backupFiles(string $pattern = 'backup-*.tar'): array
    {
        $names = array_map('basename', glob($this->backupDir . '/' . $pattern) ?: []);
        sort($names);
        return $names;
    }

    /** @return list<string> wszystkie wpisy katalogu kopii (także ukryte), posortowane */
    private function backupDirListing(): array
    {
        $names = array_values(array_diff(scandir($this->backupDir) ?: [], ['.', '..']));
        sort($names);
        return $names;
    }

    private function assertFailureMail(string $message, int $index = 0): void
    {
        $this->assertCount($index + 1, $this->notifier->sent);
        $this->assertSame('Kopia zapasowa NIEUDANA – 2026-10-15', $this->notifier->sent[$index]['subject']);
        $this->assertStringContainsString($message, $this->notifier->sent[$index]['body']);
    }

    /** @return list<string> */
    private static function entryNames(string $archive): array
    {
        $names = [];
        foreach (TarReader::open($archive)->entries() as $entry) {
            $names[] = $entry['name'];
        }
        return $names;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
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

    public function testCreatesArchiveWithAllCollectionsAndUploads(): void
    {
        $this->db->collection('posts')->insertMany([['_id' => new ObjectId(), 'slug' => 'a'], ['_id' => new ObjectId(), 'slug' => 'b']]);
        $this->db->collection('content_items')->insertOne(['page' => 'o-nas', 'meta' => (object) []]);
        $this->db->collection('sessions')->insertOne(['userId' => 'x']);
        $this->db->collection('login_attempts')->insertOne(['key' => 'k']);
        $this->upload('posts/2026/10/zdjecie.webp', 'obraz');
        $this->upload('content/2026/10/plik.pdf', '%PDF-1.4');
        $this->upload('.htaccess', 'Options -Indexes');
        file_put_contents($this->tmp . '/sekret.txt', 'poza uploads');
        symlink($this->tmp . '/sekret.txt', $this->uploadDir . '/dowiazanie.txt');

        $result = $this->backup();

        $archive = $this->backupDir . '/backup-2026-10-15.tar';
        $this->assertSame('done', $result->status);
        $this->assertNull($result->message);
        $this->assertSame($archive, $result->archivePath);
        $this->assertSame(['posts' => 2, 'content_items' => 1, 'groups' => 0, 'themes' => 0, 'settings' => 0, 'users' => 0], $result->counts);
        $this->assertSame(3, $result->files);
        $this->assertSame(strlen('obraz') + strlen('%PDF-1.4') + strlen('Options -Indexes'), $result->bytes);

        $this->assertEqualsCanonicalizing([
            'db/posts.json', 'db/content_items.json', 'db/groups.json', 'db/themes.json', 'db/settings.json', 'db/users.json',
            'uploads/.htaccess', 'uploads/content/2026/10/plik.pdf', 'uploads/posts/2026/10/zdjecie.webp', 'manifest.json',
        ], self::entryNames($archive));
        $reader = TarReader::open($archive);
        $this->assertSame('obraz', $reader->read('uploads/posts/2026/10/zdjecie.webp'));
        $this->assertCount(2, iterator_to_array($reader->lines('db/posts.json'), false));
        $this->assertSame([
            'format' => 1,
            'createdAt' => '2026-10-15T12:00:00+02:00',
            'collections' => ['posts' => 2, 'content_items' => 1, 'groups' => 0, 'themes' => 0, 'settings' => 0, 'users' => 0],
            'files' => 3,
            'bytes' => $result->bytes,
        ], json_decode($reader->read('manifest.json'), true, 512, JSON_THROW_ON_ERROR));

        $this->assertSame(0o600, fileperms($archive) & 0o777);
        $this->assertSame(
            ['createdAt' => '2026-10-15T12:00:00+02:00', 'archive' => 'backup-2026-10-15.tar'],
            json_decode((string) file_get_contents($this->backupDir . '/last-backup.json'), true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(['.lock', 'backup-2026-10-15.tar', 'last-backup.json'], $this->backupDirListing());

        $this->assertCount(1, $this->notifier->sent);
        $mail = $this->notifier->sent[0];
        $this->assertSame('Kopia zapasowa gotowa – 2026-10-15', $mail['subject']);
        $this->assertStringContainsString($archive, $mail['body']);
        $this->assertStringContainsString('posts: 2', $mail['body']);
        $this->assertStringContainsString('Pobierz plik FileZillą i przenieś na dysk sieciowy.', $mail['body']);
    }

    public function testSkipsWhenLastBackupYoungerThanThreshold(): void
    {
        $this->assertSame('done', $this->backup()->status);

        $this->clock->advance('+13 days +11 hours');
        $skipped = $this->backup();
        $this->assertSame('skipped', $skipped->status);
        $this->assertNotNull($skipped->nextDue);
        $this->assertSame('2026-10-29 00:00', $skipped->nextDue->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d H:i'));
        $this->assertCount(1, $this->notifier->sent);
        $this->assertSame(['backup-2026-10-15.tar'], $this->backupFiles());

        $this->clock->advance('+1 hour');
        $this->assertSame('done', $this->backup()->status);
        $this->assertSame(['backup-2026-10-29.tar'], $this->backupFiles());
        $this->assertCount(2, $this->notifier->sent);
    }

    public function testForceIgnoresSchedule(): void
    {
        $this->assertSame('done', $this->backup()->status);
        $this->clock->advance('+1 day');

        $this->assertSame('skipped', $this->backup()->status);
        $this->assertSame('done', $this->backup(true)->status);
        $this->assertSame(['backup-2026-10-16.tar'], $this->backupFiles());
    }

    public function testDeletedArchiveDoesNotTriggerNewBackup(): void
    {
        $first = $this->backup();
        unlink((string) $first->archivePath);
        $this->clock->advance('+1 day');

        $this->assertSame('skipped', $this->backup()->status);
        $this->assertSame([], $this->backupFiles());
    }

    public function testKeepsOnlyNewestArchive(): void
    {
        $this->backup();
        $this->clock->advance('+14 days');

        $result = $this->backup();

        $this->assertSame('done', $result->status);
        $this->assertSame(['backup-2026-10-29.tar'], $this->backupFiles());
    }

    public function testFailureKeepsPreviousArchiveAndState(): void
    {
        $this->db->collection('posts')->insertOne(['slug' => 'a']);
        $this->upload('posts/zdjecie.webp', 'obraz');
        $this->backup();
        $archiveHash = hash_file('sha256', $this->backupDir . '/backup-2026-10-15.tar');
        $state = file_get_contents($this->backupDir . '/last-backup.json');
        // Nazwa dłuższa niż 100 bajtów bez "/" nie mieści się w ustar: TarWriter rzuca wyjątek po zapisaniu kolekcji.
        $this->upload('posts/' . str_repeat('x', 120) . '.webp', 'za długa nazwa');
        $this->clock->advance('+14 days');

        $result = $this->backup();

        $this->assertSame('failed', $result->status);
        $this->assertNull($result->archivePath);
        $this->assertStringContainsString('za długa', (string) $result->message);
        $this->assertSame(['backup-2026-10-15.tar'], $this->backupFiles());
        $this->assertSame($archiveHash, hash_file('sha256', $this->backupDir . '/backup-2026-10-15.tar'));
        $this->assertSame($state, file_get_contents($this->backupDir . '/last-backup.json'));
        $this->assertSame(['.lock', 'backup-2026-10-15.tar', 'last-backup.json'], $this->backupDirListing());
        $this->assertCount(2, $this->notifier->sent);
        $this->assertSame('Kopia zapasowa NIEUDANA – 2026-10-29', $this->notifier->sent[1]['subject']);
        $this->assertStringContainsString((string) $result->message, $this->notifier->sent[1]['body']);
    }

    public function testStalePartFilesAreRemoved(): void
    {
        mkdir($this->backupDir, 0700);
        file_put_contents($this->backupDir . '/backup-2026-09-01.tar.part', 'przerwana kopia');
        file_put_contents($this->backupDir . '/inny.part', 'resztka');
        file_put_contents($this->backupDir . '/db-export.part', 'resztka eksportu');

        $this->assertSame('done', $this->backup()->status);

        $this->assertSame([], $this->backupFiles('*.part'));
        $this->assertSame(['backup-2026-10-15.tar'], $this->backupFiles());
    }

    public function testUnwritableBackupDirFailsWithHint(): void
    {
        file_put_contents($this->tmp . '/plik', 'to nie katalog');

        $result = $this->service($this->tmp . '/plik/backups')->run(true);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString($this->tmp . '/plik/backups', (string) $result->message);
        $this->assertStringContainsString('BACKUP_DIR', (string) $result->message);
        $this->assertStringContainsString('open_basedir', (string) $result->message);
        $this->assertFailureMail((string) $result->message);
    }

    public function testConcurrentRunFails(): void
    {
        mkdir($this->backupDir, 0700);
        $lock = fopen($this->backupDir . '/.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $result = $this->backup(true);
        } finally {
            fclose($lock);
        }

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('Inna kopia jest w trakcie', (string) $result->message);
        $this->assertSame([], $this->backupFiles());
        $this->assertFailureMail((string) $result->message);
    }

    public function testMissingUploadDirFails(): void
    {
        $service = new BackupService($this->db, $this->tmp . '/brak-uploads', $this->backupDir, $this->clock, $this->notifier);

        $result = $service->run(true);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString($this->tmp . '/brak-uploads', (string) $result->message);
        $this->assertSame([], $this->backupFiles());
        $this->assertFalse(is_file($this->backupDir . '/last-backup.json'));
        $this->assertFailureMail((string) $result->message);
    }

    public function testFailureMessageAndMailNeverContainMongoCredentials(): void
    {
        // Komunikat błędu z adresem bazy z hasłem (np. z wyjątku sterownika) - tu podany przez ścieżkę katalogu.
        $service = new BackupService($this->db, $this->tmp . '/' . FakeMongoUri::build('admin:Tajne123', 'db.x.net'), $this->backupDir, $this->clock, $this->notifier);

        $result = $service->run(true);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('mongodb://***@db.x.net', (string) $result->message);
        $this->assertStringNotContainsString('Tajne123', (string) $result->message);
        $this->assertCount(1, $this->notifier->sent);
        $this->assertStringNotContainsString('Tajne123', $this->notifier->sent[0]['body']);
    }

    public function testFailureMailFailureIsReported(): void
    {
        file_put_contents($this->tmp . '/plik', 'to nie katalog');
        $notifier = new RecordingNotifier(false);

        $result = (new BackupService($this->db, $this->uploadDir, $this->tmp . '/plik/backups', $this->clock, $notifier))->run(true);

        $this->assertSame('failed', $result->status);
        $this->assertCount(1, $notifier->sent);
        $this->assertStringContainsString('Nie udało się też wysłać powiadomienia e-mail.', (string) $result->message);
    }

    public function testFailedEmailKeepsDoneWithMessage(): void
    {
        $notifier = new RecordingNotifier(false);

        $result = $this->service(null, $notifier)->run();

        $this->assertSame('done', $result->status);
        $this->assertNotNull($result->message);
        $this->assertStringContainsString('e-mail', $result->message);
        $this->assertCount(1, $notifier->sent);
        $this->assertSame(['backup-2026-10-15.tar'], $this->backupFiles());
    }

    public function testUploadChangedAfterListingStillGivesRestorableArchive(): void
    {
        $this->upload('posts/zdjecie.webp', 'obraz');
        $this->upload('posts/inne.webp', 'inne');
        $grown = 'obraz po zmianie - dłuższy';
        // Np. FileZilla nadpisuje plik w chwili tworzenia kopii: rozmiar z listy jest już nieaktualny.
        $service = $this->serviceHookedAfterListing(function () use ($grown): void {
            file_put_contents($this->uploadDir . '/posts/zdjecie.webp', $grown);
        });

        $result = $service->run(true);

        $this->assertSame(2, $this->hookCalls);
        $this->assertSame('done', $result->status, (string) $result->message);
        $this->assertSame(strlen($grown) + strlen('inne'), $result->bytes);
        $plan = (new RestoreService($this->db, $this->config))->plan((string) $result->archivePath);
        $this->assertSame(2, $plan['files']);
        $this->assertSame($result->bytes, $plan['bytes']);
        $this->assertSame($grown, TarReader::open((string) $result->archivePath)->read('uploads/posts/zdjecie.webp'));
    }

    public function testUploadsAreListedAfterDatabaseExport(): void
    {
        $this->db->collection('posts')->insertOne(['slug' => 'przed']);
        // Wpis dodany w chwili listowania plików nie trafia już do archiwum: baza jest eksportowana wcześniej, więc
        // wpis z archiwum nigdy nie wskaże zdjęcia dodanego po liście plików (najwyżej zdjęcie zostanie bez wpisu).
        $service = $this->serviceHookedAfterListing(function (): void {
            $this->db->collection('posts')->insertOne(['slug' => 'w-trakcie']);
        });

        $result = $service->run(true);

        $this->assertSame(2, $this->hookCalls);
        $this->assertSame('done', $result->status, (string) $result->message);
        $this->assertSame(1, $result->counts['posts']);
        $this->assertStringNotContainsString('w-trakcie', TarReader::open((string) $result->archivePath)->read('db/posts.json'));
    }

    public function testCorruptedPartFailsVerificationAndKeepsPreviousArchive(): void
    {
        $this->db->collection('posts')->insertOne(['slug' => 'a']);
        $this->upload('posts/zdjecie.webp', 'obraz');
        $this->assertSame('done', $this->backup()->status);
        $archiveHash = hash_file('sha256', $this->backupDir . '/backup-2026-10-15.tar');
        $state = file_get_contents($this->backupDir . '/last-backup.json');
        $this->clock->advance('+14 days');
        // Uszkodzenie na dysku, którego zapis nie zgłosił: pierwszy nagłówek w .part przestaje się zgadzać z sumą kontrolną.
        $service = $this->serviceHookedAfterListing(function (string $part): void {
            $this->assertFileExists($part);
            $handle = fopen($part, 'r+b');
            $this->assertNotFalse($handle);
            fwrite($handle, 'X');
            fclose($handle);
        });

        $result = $service->run();

        $this->assertSame(2, $this->hookCalls);
        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('Weryfikacja kopii', (string) $result->message);
        $this->assertStringContainsString('sum', (string) $result->message);
        $this->assertSame($archiveHash, hash_file('sha256', $this->backupDir . '/backup-2026-10-15.tar'));
        $this->assertSame($state, file_get_contents($this->backupDir . '/last-backup.json'));
        $this->assertSame(['.lock', 'backup-2026-10-15.tar', 'last-backup.json'], $this->backupDirListing());
        $this->assertCount(2, $this->notifier->sent);
        $this->assertSame('Kopia zapasowa NIEUDANA – 2026-10-29', $this->notifier->sent[1]['subject']);
        $this->assertStringContainsString((string) $result->message, $this->notifier->sent[1]['body']);
    }

    public function testFailureDuringCollectionExportLeavesNoTemporaryFiles(): void
    {
        $this->db->collection('posts')->insertOne(['slug' => 'a']);
        // groups jako widok, którego odczyt kończy się błędem serwera - eksport pada po zapisaniu posts i content_items.
        $this->db->collection('groups')->drop();
        $this->db->collection('zrodlo')->insertOne(['a' => 1]);
        (new Client($this->config->mongoUri))->selectDatabase($this->config->mongoDb)->createCollection('groups', [
            'viewOn' => 'zrodlo',
            'pipeline' => [['$project' => ['x' => ['$divide' => ['$a', 0]]]]],
        ]);

        $result = $this->backup(true);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('divide', (string) $result->message);
        $this->assertSame(['.lock'], $this->backupDirListing());
        $this->assertFailureMail((string) $result->message);
    }

    public function testVerifyRejectsManifestDifferentFromWritten(): void
    {
        $this->upload('a.webp', 'obraz');
        mkdir($this->backupDir, 0700);
        $part = $this->backupDir . '/backup-2026-10-15.tar.part';
        $archive = new BackupArchive($this->db, $this->uploadDir);
        $manifest = $archive->write($part, new \DateTimeImmutable('2026-10-15T12:00:00+02:00'));
        $archive->verify($part, $manifest);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Weryfikacja kopii: manifest w archiwum różni się od zapisanego.');
        $archive->verify($part, ['files' => 2] + $manifest);
    }

    public function testRelativeBackupDirIsRejected(): void
    {
        $relative = 'kopie-wzgledne';
        $cwd = (string) getcwd();
        chdir($this->tmp); // gdyby katalog jednak powstał, to w katalogu tymczasowym testu
        try {
            $result = (new BackupService($this->db, $this->uploadDir, $relative, $this->clock, $this->notifier, '/home/login/przedszkole/api/backups'))->run(true);
        } finally {
            chdir($cwd);
        }

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('bezwzględn', (string) $result->message);
        $this->assertStringContainsString('BACKUP_DIR=/home/login/przedszkole/api/backups', (string) $result->message);
        $this->assertDirectoryDoesNotExist($this->tmp . '/' . $relative);
        $this->assertFailureMail((string) $result->message);
    }

    public function testUnwritableBackupDirHintNamesFallbackPath(): void
    {
        file_put_contents($this->tmp . '/plik', 'to nie katalog');

        $result = (new BackupService($this->db, $this->uploadDir, $this->tmp . '/plik/backups', $this->clock, $this->notifier, '/home/login/przedszkole/api/backups'))->run(true);

        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('BACKUP_DIR=/home/login/przedszkole/api/backups', (string) $result->message);
        $this->assertFailureMail((string) $result->message);
    }

    public function testBackupDirDefault(): void
    {
        $this->assertSame('/home/login/przedszkole-backups', BackupDir::default('/home/login/przedszkole/api'));
    }

    public function testLargeUploadIsStreamed(): void
    {
        $contents = random_bytes(3 * 1024 * 1024 + 123);
        $this->upload('content/duzy.pdf', $contents);

        $result = $this->backup();

        $copy = $this->tmp . '/kopia.pdf';
        $reader = TarReader::open((string) $result->archivePath);
        foreach ($reader->entries() as $entry) {
            if ($entry['name'] === 'uploads/content/duzy.pdf') {
                $reader->copyEntryTo($entry, $copy);
            }
        }
        $this->assertSame(hash('sha256', $contents), hash_file('sha256', $copy));
        $this->assertSame(strlen($contents), $result->bytes);
    }

    public function testEncodeSubjectIsUtf8Base64(): void
    {
        $subject = 'Kopia zapasowa gotowa – 2026-10-15';
        $encoded = PhpMailNotifier::encodeSubject($subject);

        $this->assertSame('=?UTF-8?B?' . base64_encode($subject) . '?=', $encoded);
        $this->assertSame($subject, iconv_mime_decode($encoded, 0, 'UTF-8'));
    }

    public function testMailHeadersDeclareUtf8PlainText(): void
    {
        $this->assertSame([
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ], PhpMailNotifier::headers());
    }
}
