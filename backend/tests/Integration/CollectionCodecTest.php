<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Backup\CollectionCodec;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use Tests\ApiTestCase;

final class CollectionCodecTest extends ApiTestCase
{
    private const TYPE_MAP = ['root' => 'stdClass', 'document' => 'stdClass', 'array' => 'array'];

    /** @return list<string> */
    private function export(Collection $collection): array
    {
        $lines = [];
        $count = (new CollectionCodec())->export($collection, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertSame(count($lines), $count);
        return $lines;
    }

    /** @return list<object> */
    private function readAll(Collection $collection): array
    {
        return $collection->find([], ['sort' => ['_id' => 1], 'typeMap' => self::TYPE_MAP])->toArray();
    }

    public function testRoundTripPreservesBsonTypes(): void
    {
        $posts = $this->db->collection('posts');
        $posts->insertOne([
            '_id' => new ObjectId(),
            'slug' => 'zazolc',
            'createdAt' => new UTCDateTime(1760522400123),
            'emptyObject' => (object) [],
            'emptyArray' => [],
            'images' => [['file' => 'a.webp', 'thumb' => 'a_thumb.webp'], ['file' => 'b.webp', 'meta' => (object) []]],
            'order' => 42,
            'ratio' => 0.1,
            'published' => true,
            'deletedAt' => null,
            'title' => 'Zażółć gęślą jaźń',
        ]);
        $posts->insertOne(['_id' => new ObjectId(), 'slug' => 'liczby', 'big' => PHP_INT_MAX, 'whole' => 3.0]);
        $originals = $this->readAll($posts);

        $lines = $this->export($posts);
        $posts->drop();
        $this->assertSame(2, (new CollectionCodec())->import($posts, $lines));

        $restored = $this->readAll($posts);
        $this->assertEquals($originals, $restored);
        $this->assertInstanceOf(\stdClass::class, $restored[0]->emptyObject);
        $this->assertSame([], $restored[0]->emptyArray);
        foreach ($originals as $i => $original) {
            $this->assertSame(\MongoDB\BSON\fromPHP($original), \MongoDB\BSON\fromPHP($restored[$i]));
        }
    }

    public function testExportIsOneLinePerDocumentInIdOrder(): void
    {
        $ids = [new ObjectId('000000000000000000000003'), new ObjectId('000000000000000000000001'), new ObjectId('000000000000000000000002')];
        $groups = $this->db->collection('groups');
        foreach ($ids as $i => $id) {
            $groups->insertOne(['_id' => $id, 'slug' => 'g' . $i, 'description' => "wiersz 1\nwiersz 2"]);
        }

        $lines = $this->export($groups);

        $this->assertCount(3, $lines);
        $exportedIds = [];
        foreach ($lines as $line) {
            $this->assertStringNotContainsString("\n", $line);
            $exportedIds[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR)['_id']['$oid'];
        }
        $this->assertSame(['000000000000000000000001', '000000000000000000000002', '000000000000000000000003'], $exportedIds);
    }

    public function testImportSkipsEmptyLines(): void
    {
        $themes = $this->db->collection('themes');
        $line = '{"_id":{"$oid":"000000000000000000000001"},"key":"zima"}';

        $this->assertSame(1, (new CollectionCodec())->import($themes, ['', $line . "\n", "\n"]));
        $this->assertSame(1, $themes->countDocuments());
    }

    public function testImportRejectsInvalidLineWithLineNumber(): void
    {
        $valid = '{"_id":{"$oid":"000000000000000000000001"},"key":"wiosna"}';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\b2\b/');
        (new CollectionCodec())->import($this->db->collection('themes'), [$valid, 'not json']);
    }

    public function testImportRejectsTopLevelArrayInsteadOfDocument(): void
    {
        // fromJSON('[1]') zwraca dokument {"0": 1} - taki wiersz to uszkodzony plik, nie dokument.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\b1\b/');
        (new CollectionCodec())->import($this->db->collection('themes'), ['[1]']);
    }

    public function testImportBatchesLargeInput(): void
    {
        $settings = $this->db->collection('settings');
        $docs = [];
        for ($i = 0; $i < 1201; $i++) {
            $docs[] = ['_id' => new ObjectId(), 'n' => $i];
        }
        $settings->insertMany($docs);
        $lines = $this->export($settings);
        $settings->drop();

        $this->assertSame(1201, (new CollectionCodec())->import($settings, (static fn () => yield from $lines)()));
        $this->assertSame(1201, $settings->countDocuments());
        $this->assertSame(1200, $settings->findOne(['n' => 1200], ['typeMap' => self::TYPE_MAP])->n);
    }

    public function testValidateCountsDocumentsWithoutWriting(): void
    {
        $line = '{"_id":{"$oid":"000000000000000000000001"},"key":"zima"}';

        $this->assertSame(2, (new CollectionCodec())->validate('themes', [$line, '', $line]));
        $this->assertSame(0, $this->db->collection('themes')->countDocuments());
    }

    public function testValidateRejectsInvalidLineWithCollectionAndLineNumber(): void
    {
        $valid = '{"_id":{"$oid":"000000000000000000000001"},"key":"wiosna"}';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/themes.*\b3\b/');
        (new CollectionCodec())->validate('themes', [$valid, $valid, '[1]']);
    }
}
