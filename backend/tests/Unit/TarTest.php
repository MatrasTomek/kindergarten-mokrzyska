<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Backup\TarReader;
use App\Backup\TarWriter;
use PHPUnit\Framework\TestCase;

final class TarTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tar-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testRoundTripStringsAndFiles(): void
    {
        $empty = $this->dir . '/empty.bin';
        touch($empty, 1_700_000_000);
        $big = $this->dir . '/big.bin';
        $bigContents = random_bytes(1024 * 1024 + 1);
        file_put_contents($big, $bigContents);
        $tar = $this->dir . '/a.tar';

        $writer = TarWriter::open($tar);
        $writer->addString('manifest.json', '{"a":1}');
        self::assertSame(0, $writer->addFile('uploads/empty.bin', $empty));
        self::assertSame(1024 * 1024 + 1, $writer->addFile('uploads/posts/big.bin', $big));
        $writer->addString('db/zażółć.jsonl', "x\ny\n");
        $writer->close();

        self::assertSame(0, filesize($tar) % 512);
        $reader = TarReader::open($tar);
        $entries = iterator_to_array($reader->entries(), false);
        self::assertSame(
            ['manifest.json', 'uploads/empty.bin', 'uploads/posts/big.bin', 'db/zażółć.jsonl'],
            array_column($entries, 'name')
        );
        self::assertSame([7, 0, 1024 * 1024 + 1, 4], array_column($entries, 'size'));
        self::assertSame('{"a":1}', $reader->read('manifest.json'));
        self::assertSame('', $reader->read('uploads/empty.bin'));
        self::assertSame("x\ny\n", $reader->read('db/zażółć.jsonl'));

        $byName = array_column($entries, null, 'name');
        $out = $this->dir . '/out.bin';
        $reader->copyEntryTo($byName['uploads/posts/big.bin'], $out);
        self::assertSame(hash('sha256', $bigContents), hash_file('sha256', $out));
        $reader->copyEntryTo($byName['uploads/empty.bin'], $this->dir . '/out-empty.bin');
        self::assertSame(0, filesize($this->dir . '/out-empty.bin'));
    }

    public function testReadOfMissingEntryThrows(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('a.txt', 'a');
        $writer->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('nie.txt');
        TarReader::open($tar)->read('nie.txt');
    }

    public function testGnuTarCanListArchive(): void
    {
        $tarBin = trim((string) shell_exec('command -v tar'));
        if ($tarBin === '') {
            self::markTestSkipped('Brak programu tar.');
        }
        $file = $this->dir . '/f.bin';
        file_put_contents($file, str_repeat('z', 3000));
        $longName = str_repeat('d', 60) . '/' . str_repeat('e', 60) . '/' . str_repeat('f', 50) . '.jpg';
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('manifest.json', '{}');
        $writer->addFile('uploads/f.bin', $file);
        $writer->addFile($longName, $file);
        $writer->close();

        exec('tar -tf ' . escapeshellarg($tar) . ' 2>&1', $lines, $code);
        self::assertSame(0, $code, implode("\n", $lines));
        self::assertSame(['manifest.json', 'uploads/f.bin', $longName], $lines);

        $extract = $this->dir . '/x';
        mkdir($extract);
        exec('tar -xf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($extract) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertSame(str_repeat('z', 3000), file_get_contents($extract . '/' . $longName));
    }

    public function testLongPathUsesPrefix(): void
    {
        $name = str_repeat('a', 80) . '/' . str_repeat('b', 69);
        self::assertSame(150, strlen($name));
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString($name, 'treść');
        $writer->close();

        $reader = TarReader::open($tar);
        self::assertSame([$name], array_column(iterator_to_array($reader->entries(), false), 'name'));
        self::assertSame('treść', $reader->read($name));
    }

    public function testTooLongPathThrows(): void
    {
        // Ostatni segment > 100 bajtów - nie da się podzielić na prefix + name.
        $name = 'uploads/' . str_repeat('x', 101);
        $writer = TarWriter::open($this->dir . '/a.tar');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($name);
        $writer->addString($name, 'x');
    }

    public function testTooLongPrefixThrows(): void
    {
        $name = str_repeat('p', 156) . '/x.txt';
        $writer = TarWriter::open($this->dir . '/a.tar');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($name);
        $writer->addString($name, 'x');
    }

    public function testRejectsUnsafeNames(): void
    {
        $writer = TarWriter::open($this->dir . '/a.tar');
        foreach (['../x', '/etc/x', 'a/../../x', '', 'a//b', "a\0b"] as $name) {
            self::assertThrows(fn () => $writer->addString($name, 'x'), 'Niedozwolona nazwa');
        }
    }

    public function testReaderRejectsUnsafeNames(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('aa/x', 'x');
        $writer->close();
        // Podmiana nazwy w nagłówku na "../x" z poprawioną sumą kontrolną.
        $bytes = (string) file_get_contents($tar);
        $header = '../x' . substr($bytes, 4, 508);
        $header = substr_replace($header, '        ', 148, 8);
        $sum = array_sum(array_map('ord', str_split($header)));
        $header = substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
        file_put_contents($tar, $header . substr($bytes, 512));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('../x');
        iterator_to_array(TarReader::open($tar)->entries(), false);
    }

    public function testTruncatedArchiveIsDetected(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('a.txt', str_repeat('a', 2000));
        $writer->addString('b.txt', 'b');
        $writer->close();
        $bytes = (string) file_get_contents($tar);
        file_put_contents($tar, substr($bytes, 0, -700));

        $this->expectException(\RuntimeException::class);
        iterator_to_array(TarReader::open($tar)->entries(), false);
    }

    public function testTruncatedEntryDataIsDetected(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('a.txt', str_repeat('a', 5000));
        $writer->close();
        $bytes = (string) file_get_contents($tar);
        file_put_contents($tar, substr($bytes, 0, 512 + 1024));

        $this->expectException(\RuntimeException::class);
        iterator_to_array(TarReader::open($tar)->entries(), false);
    }

    public function testBadChecksumIsDetected(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('a.txt', 'a');
        $writer->close();
        $bytes = (string) file_get_contents($tar);
        $bytes[0] = 'b';
        file_put_contents($tar, $bytes);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sum');
        iterator_to_array(TarReader::open($tar)->entries(), false);
    }

    public function testLinesStreamsTextEntry(): void
    {
        $tar = $this->dir . '/a.tar';
        $longLine = str_repeat('L', 1024 * 1024 + 10);
        $writer = TarWriter::open($tar);
        $writer->addString('posts.jsonl', "{\"a\":1}\n\n{\"b\":2}\n" . $longLine . "\nostatni");
        $writer->addString('next.txt', 'nie-czytać');
        $writer->addString('trailing.jsonl', "x\ny\n");
        $writer->close();

        $reader = TarReader::open($tar);
        self::assertSame(['{"a":1}', '', '{"b":2}', $longLine, 'ostatni'], iterator_to_array($reader->lines('posts.jsonl'), false));
        self::assertSame(['x', 'y'], iterator_to_array($reader->lines('trailing.jsonl'), false));
    }

    public function testLinesInterleavedWithOtherReads(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('a.jsonl', "1\n2\n3\n");
        $writer->addString('b.txt', 'bbb');
        $writer->close();

        $reader = TarReader::open($tar);
        $seen = [];
        foreach ($reader->lines('a.jsonl') as $line) {
            $seen[] = $line . ':' . $reader->read('b.txt');
        }
        self::assertSame(['1:bbb', '2:bbb', '3:bbb'], $seen);
    }

    public function testCopyEntryToCopiesByOffsetInOnePass(): void
    {
        $big = random_bytes(1024 * 1024 + 1);
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('uploads/a.txt', 'aaa');
        $writer->addString('uploads/big.bin', $big);
        $writer->addString('uploads/empty.bin', '');
        $writer->close();

        $reader = TarReader::open($tar);
        $copied = [];
        foreach ($reader->entries() as $i => $entry) {
            $reader->copyEntryTo($entry, $this->dir . '/out-' . $i);
            $copied[] = (string) file_get_contents($this->dir . '/out-' . $i);
        }

        self::assertSame(['aaa', $big, ''], $copied);
    }

    public function testCopyEntryToNeverOverwritesOrFollowsSymlink(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('uploads/a.txt', 'nowe');
        $writer->close();
        $entry = iterator_to_array(TarReader::open($tar)->entries(), false)[0];
        $existing = $this->dir . '/istniejacy.txt';
        file_put_contents($existing, 'stare');
        $link = $this->dir . '/dowiazanie.txt';
        symlink($existing, $link);

        foreach ([$existing, $link] as $dest) {
            try {
                TarReader::open($tar)->copyEntryTo($entry, $dest);
                self::fail('Nadpisano ' . $dest);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($dest, $e->getMessage());
            }
        }
        self::assertSame('stare', file_get_contents($existing));
        self::assertTrue(is_link($link));
    }

    public function testOpenFailureThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        TarWriter::open($this->dir . '/brak/katalogu/a.tar');
    }

    public function testShortWriteThrows(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('Brak /dev/full.');
        }
        $writer = TarWriter::open('/dev/full');

        $this->expectException(\RuntimeException::class);
        $writer->addString('a.txt', 'a');
        $writer->close();
    }

    public function testFailedAddBlocksFurtherWritesAndClose(): void
    {
        // Plik sysfs: fstat podaje 4096 bajtów, a treść ma kilka - realny "plik skrócił się w trakcie".
        $shrinking = '/sys/devices/system/cpu/online';
        if (!is_readable($shrinking) || (int) @filesize($shrinking) <= strlen((string) @file_get_contents($shrinking))) {
            self::markTestSkipped('Brak pliku sysfs o zawyżonym rozmiarze.');
        }
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addString('ok.txt', 'ok');
        self::assertThrows(fn () => $writer->addFile('uploads/x.bin', $shrinking), 'skrócił się');
        $sizeAfterFailure = filesize($tar);

        self::assertThrows(fn () => $writer->addString('b.txt', 'b'), 'niekompletne');
        self::assertThrows(fn () => $writer->close(), 'niekompletne');
        clearstatcache();
        self::assertSame($sizeAfterFailure, filesize($tar), 'Po błędzie nic nie może zostać dopisane (bloki końcowe też nie).');
        $this->expectException(\RuntimeException::class);
        iterator_to_array(TarReader::open($tar)->entries(), false);
    }

    public function testCloseAfterFailedWriteThrows(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('Brak /dev/full.');
        }
        $writer = TarWriter::open('/dev/full');
        self::assertThrows(fn () => $writer->addString('a.txt', 'a'), 'No space left');
        self::assertThrows(fn () => $writer->close(), 'niekompletne');
    }

    public function testRejectedNameDoesNotBlockWriter(): void
    {
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        self::assertThrows(fn () => $writer->addString('../x', 'x'), 'Niedozwolona nazwa');
        $writer->addString('a.txt', 'a');
        $writer->close();

        self::assertSame('a', TarReader::open($tar)->read('a.txt'));
    }

    public function testAddFileOfMissingSourceThrows(): void
    {
        $writer = TarWriter::open($this->dir . '/a.tar');

        $this->expectException(\RuntimeException::class);
        $writer->addFile('uploads/x.jpg', $this->dir . '/nie-ma.jpg');
    }

    public function testAddFileCopiesMtimeAndMode(): void
    {
        $file = $this->dir . '/f.txt';
        file_put_contents($file, 'abc');
        chmod($file, 0600);
        touch($file, 1_700_000_000);
        $tar = $this->dir . '/a.tar';
        $writer = TarWriter::open($tar);
        $writer->addFile('f.txt', $file);
        $writer->close();

        $header = substr((string) file_get_contents($tar), 0, 512);
        self::assertSame('0000644', substr($header, 100, 7));
        self::assertSame(1_700_000_000, octdec(substr($header, 136, 11)));
        self::assertSame("ustar\x0000", substr($header, 257, 8));
    }

    /**
     * Wyjątek PHPUnit (fail) też jest \RuntimeException, więc try/catch w teście połknąłby porażkę - stąd pomocnik.
     */
    private static function assertThrows(callable $call, string $messagePart): void
    {
        $thrown = null;
        try {
            $call();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'Oczekiwano \RuntimeException zawierającego: ' . $messagePart);
        self::assertNotInstanceOf(\PHPUnit\Framework\Exception::class, $thrown, $thrown->getMessage());
        self::assertStringContainsString($messagePart, $thrown->getMessage());
    }
}
