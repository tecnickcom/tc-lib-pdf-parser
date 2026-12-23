<?php

/**
 * ResourceLimitTest.php
 *
 * @category  Library
 * @package   PdfParser
 * @author    Nicola Asuni <info@tecnick.com>
 * @copyright 2011-2026 Nicola Asuni - Tecnick.com LTD
 * @license   https://www.gnu.org/copyleft/lesser.html GNU-LGPL v3 (see LICENSE)
 * @link      https://github.com/tecnickcom/tc-lib-pdf-parser
 *
 * This file is part of tc-lib-pdf-parser software library.
 */

namespace Test;

use Com\Tecnick\Pdf\Parser\Exception as PPException;
use Com\Tecnick\Pdf\Parser\LimitException as PPLimitException;
use Com\Tecnick\Pdf\Parser\Parser;
use Com\Tecnick\Pdf\Parser\Process\Budget;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the limits on the work and the memory a document can ask for.
 */
class ResourceLimitTest extends TestCase
{
    /**
     * Memory limit used by the tests, in bytes.
     */
    private const int MAX_MEMORY = 33_554_432;

    /**
     * Each object extends over all the following ones.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getOverlapProvider')]
    public function testOverlappingObjectsExceedTheWorkLimit(string $prefix, string $tail): void
    {
        $this->expectException(PPLimitException::class);
        $this->expectExceptionMessageContains('Maximum parsing work exceeded');
        (new Parser(['max_memory' => 0]))->parse($this->buildOverlappingPdf(1000, $prefix, $tail));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function getOverlapProvider(): array
    {
        return [
            'literal strings' => ['(', \str_repeat(')', 1000)],
            'one comment line' => ['%', "\n" . \str_repeat('0 ', 1000)],
            'streams' => ["<<>>stream\n", "\nendstream"],
        ];
    }

    /**
     * An object without "endobj" ends at the header of the next object.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getUnterminatedProvider')]
    public function testObjectWithoutEndobjEndsAtTheNextHeader(string $body, string $type): void
    {
        $objects = (new Parser())->parse($this->buildOverlappingPdf(1000, $body, ''))[1];

        $this->assertCount(1000, $objects);
        foreach ($objects as $object) {
            $this->assertCount(1, $object);
            $this->assertSame($type, $object[0][0] ?? null);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function getUnterminatedProvider(): array
    {
        return [
            'number' => [" 7\n", 'numeric'],
            'open array' => ["[7\n", '['],
            'open dictionary' => ["<</Key 7\n", '<<'],
        ];
    }

    /**
     * The bodies of an object stream never overlap, whatever the order of the offsets.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testObjectStreamBodiesDoNotOverlap(): void
    {
        $entries = [
            [10, '3'],
            [11, '0'],
            [12, '6'],
            [13, '0'],
            [14, '-4'],
            [15, '9'],
            [16, '99999999999999999999'],
        ];
        $objects = (new Parser())->parse($this->buildObjectStreamPdf($entries, '11 22 33 ', 10, 7))[1];

        $values = [];
        foreach ($objects as $ref => $object) {
            if ($ref === '5_0') {
                continue;
            }

            $this->assertCount(1, $object);
            $values[$ref] = $object[0][1] ?? null;
        }

        $this->assertSame(['10_0' => '22', '11_0' => '11', '12_0' => '33', '13_0' => '11'], $values);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testAlternatingObjectStreamOffsetsAreReadOnce(): void
    {
        $entries = [];
        for ($idx = 0; $idx < 10_000; ++$idx) {
            $entries[] = [0, ($idx % 2) === 0 ? '0' : '20000'];
        }

        $entries[] = [10, '0'];
        $document = $this->buildObjectStreamPdf($entries, \str_repeat('0 ', 10_000) . 'null', 10, 1);
        $objects = (new Parser(['max_memory' => self::MAX_MEMORY]))->parse($document)[1];

        $this->assertCount(10_000, $objects['10_0'] ?? []);
    }

    /**
     * Only the pairs declared by /N are read from the header of an object stream.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testObjectStreamHeaderIsReadUpToTheDeclaredCount(): void
    {
        $document = $this->buildObjectStreamPdf([[10, '0']], 'null', 10, 1, \str_repeat('10 0 ', 1_000_000));
        $objects = (new Parser(['max_memory' => self::MAX_MEMORY]))->parse($document)[1];

        $this->assertSame('null', $objects['10_0'][0][0] ?? null);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testObjectStreamWithTruncatedHeaderIsIgnored(): void
    {
        $document = $this->buildObjectStreamPdf([[10, '0'], [11, '']], 'null', 10, 2);

        $this->assertArrayNotHasKey('10_0', (new Parser())->parse($document)[1]);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testXrefStreamIndexBeyondTheIntegerRangeIsRejected(): void
    {
        $document = $this->buildXrefStreamPdf(
            "%PDF-1.7\n",
            \str_repeat("\x01", 4096),
            '/Size 2/W[0 1 0]/Index[9223372036854775807 4096]',
        );

        $this->expectException(PPException::class);
        $this->expectExceptionMessageContains('Invalid xref stream Index array: values out of range');
        (new Parser())->parse($document);
    }

    /**
     * The row limit applies to the sum of the sections.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testXrefStreamRowsAreLimited(): void
    {
        $parser = new class(['max_memory' => 0]) extends Parser {
            protected const int MAX_XREF_ROWS = 5;
        };
        $document = $this->buildXrefStreamPdf("%PDF-1.7\n", \str_repeat("\x01", 6), '/Size 6/W[0 1 0]/Index[0 3 3 3]');

        $this->expectException(PPLimitException::class);
        $this->expectExceptionMessageContains('Maximum number of xref stream rows exceeded: 5');
        $parser->parse($document);
    }

    /**
     * Rows decoded in several batches keep their object numbers.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testXrefStreamSectionsLargerThanABatchAreNumbered(): void
    {
        $rows = '';
        for ($idx = 0; $idx < 9001; ++$idx) {
            $rows .= \pack('CN', 1, 1_000_000 + $idx);
        }

        $document = $this->buildXrefStreamPdf("%PDF-1.7\n", $rows, '/Size 9999/W[1 4 0]/Index[1 9000 9500 1]');
        $entries = (new Parser())->parse($document)[0]['xref'];

        $this->assertCount(9001, $entries);
        $this->assertSame(1_000_000, $entries['1_0'] ?? null);
        $this->assertSame(1_008_999, $entries['9000_0'] ?? null);
        $this->assertSame(1_009_000, $entries['9500_0'] ?? null);
    }

    /**
     * Small documents that expand to more than the memory limit.
     *
     * @param array<string, bool|int> $cfg Extra parser configuration.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getMemoryProvider')]
    public function testMemoryIsLimited(string $kind, array $cfg): void
    {
        $document = match ($kind) {
            'tokens' => $this->buildObjectStreamPdf([[10, '0']], '[' . \str_repeat('0 ', 1_000_000) . ']', 10, 1),
            'rows' => $this->buildXrefStreamPdf(
                "%PDF-1.7\n",
                \str_repeat("\x01", 1_000_000),
                '/Size 1000000/W[0 1 0]/Index[0 1000000]',
            ),
            default => $this->buildStreamsPdf(10, 8_000_000),
        };

        $this->assertLessThan(100_000, \strlen($document));
        $this->expectException(PPLimitException::class);
        $this->expectExceptionMessageContains('Maximum parsing memory exceeded');
        (new Parser($cfg + ['max_memory' => self::MAX_MEMORY]))->parse($document);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, bool|int>}>
     */
    public static function getMemoryProvider(): array
    {
        return [
            'object stream tokens' => ['tokens', []],
            'xref stream rows' => ['rows', []],
            'decoded streams' => ['streams', []],
            'decoded streams ignoring filter errors' => ['streams', ['ignore_filter_errors' => true]],
            'decoded streams of any size' => ['streams', ['max_stream_size' => 0]],
        ];
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testMemoryLimitCanBeDisabled(): void
    {
        $document = $this->buildStreamsPdf(5, 8_000_000);
        foreach ([0, -1] as $limit) {
            $this->assertCount(5, (new Parser(['max_memory' => $limit]))->parse($document)[1]);
        }
    }

    /**
     * A filter failure that is not caused by the memory limit keeps its own message.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testStreamSizeLimitIsReportedAsAFilterError(): void
    {
        try {
            (new Parser(['max_stream_size' => 1000]))->parse($this->buildStreamsPdf(1, 100_000));
            $this->fail('Expected a filter exception.');
        } catch (PPException $exception) {
            $this->assertNotInstanceOf(PPLimitException::class, $exception);
        }
    }

    /**
     * A corrupt stream is not reported as a memory limit.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getCorruptStreamProvider')]
    public function testCorruptStreamIsNotAMemoryLimit(string $filter, string $data): void
    {
        $stream = '<</Filter' . $filter . '/Length ' . \strlen($data) . ">>stream\n" . $data . "\nendstream";
        $document = $this->buildPdf([1 => '42', 2 => $stream]);
        $cfg = ['max_memory' => self::MAX_MEMORY, 'max_stream_size' => 0];

        $objects = (new Parser($cfg + ['ignore_filter_errors' => true]))->parse($document)[1];
        $this->assertSame('42', $objects['1_0'][0][1] ?? null);
        $this->assertSame($data, $objects['2_0'][1][3][0] ?? null);

        try {
            (new Parser($cfg))->parse($document);
            $this->fail('Expected a filter exception.');
        } catch (PPException $exception) {
            $this->assertNotInstanceOf(PPLimitException::class, $exception);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function getCorruptStreamProvider(): array
    {
        $valid = (string) \gzcompress(\str_repeat('corrupt stream ', 1000));

        return [
            'not compressed' => ['/FlateDecode', 'not a stream'],
            'truncated' => ['/FlateDecode', \substr($valid, 0, -20)],
            'second filter' => ['[/ASCIIHexDecode/FlateDecode]', \bin2hex('not a stream') . '>'],
        ];
    }

    /**
     * The declared /Length bounds a stream whose "endstream" is not followed by a white space.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getStreamLengthProvider')]
    public function testDeclaredLengthBoundsTheStream(string $data, string $length): void
    {
        $document = "%PDF-1.7\n";
        $offsets = [];
        for ($num = 1; $num <= 40; ++$num) {
            $offsets[$num] = \strlen($document);
            $document .= $num . ' 0 obj<</Length ' . $length . ">>stream\n" . $data . "\nendstreamendobj\n";
        }

        $offsets[41] = \strlen($document);
        $document .= '41 0 obj ' . \strlen($data) . " endobj\n%" . \str_repeat('x', 100_000) . "\n";
        $offsets[42] = \strlen($document);
        $document .= "42 0 obj<</Length 1>>stream\nx\nendstream\nendobj\n";

        $objects = (new Parser())->parse($this->appendXref($document, $offsets))[1];
        for ($num = 1; $num <= 40; ++$num) {
            $this->assertCount(3, $objects[$num . '_0'] ?? []);
            $this->assertSame($data, $objects[$num . '_0'][1][1] ?? null);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function getStreamLengthProvider(): array
    {
        return [
            'direct length' => [\str_repeat('a', 20_000), '20000'],
            'indirect length' => [\str_repeat('a', 20_000), '41 0 R'],
            'empty stream' => ['', '0'],
        ];
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getFieldWidthProvider')]
    public function testXrefStreamFieldWidthIsLimited(string $widths): void
    {
        $document = $this->buildXrefStreamPdf(
            "%PDF-1.7\n",
            \str_repeat("\x01", 1000),
            '/Size 1/W[' . $widths . ']/Index[0 1]',
        );

        $this->expectException(PPException::class);
        $this->expectExceptionMessageContains('Invalid xref stream field width');
        (new Parser())->parse($document);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getFieldWidthProvider(): array
    {
        return [
            'too wide' => ['1 2 997'],
            'negative' => ['1 -1 1000'],
            'integer overflow' => ['1 9223372036854775807 1'],
        ];
    }

    /**
     * The bytes that follow the entry in a wide predicted row are not unpacked.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testWideXrefStreamRowsAreReadUpToTheEntry(): void
    {
        $columns = 100_000;
        $rows = '';
        for ($offset = 1; $offset <= 20; ++$offset) {
            $rows .= "\x00" . \str_pad(\pack('CN', 1, $offset), $columns, "\xff");
        }

        $document = $this->buildXrefStreamPdf(
            "%PDF-1.7\n",
            $rows,
            '/Size 21/W[1 4 0]/Index[1 20]/DecodeParms<</Predictor 12/Columns ' . $columns . '>>',
        );

        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $entries = (new Parser())->parse($document)[0]['xref'];

        $this->assertCount(20, $entries);
        $this->assertSame(20, $entries['20_0'] ?? null);
        $this->assertLessThan(self::MAX_MEMORY / 2, \memory_get_peak_usage() - $before);
    }

    /**
     * The predictor of the filter layer needs many times the length of a row.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    #[DataProvider('getPredictorProvider')]
    public function testPredictorRowMemoryIsLimited(string $predictor): void
    {
        $columns = 2_000_000;
        $data = (string) \gzcompress(\str_repeat("\x00", $columns + 1), 9);
        $document = $this->buildPdf([
            1 => \sprintf(
                "<</Filter/FlateDecode/DecodeParms<</Predictor %s/Columns %d>>/Length %d>>stream\n%s\nendstream",
                $predictor,
                $columns,
                \strlen($data),
                $data,
            ),
        ]);

        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        try {
            (new Parser(['max_memory' => self::MAX_MEMORY]))->parse($document);
            $this->fail('Expected a limit exception.');
        } catch (PPLimitException) {
            $this->assertLessThan(self::MAX_MEMORY, \memory_get_peak_usage() - $before);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getPredictorProvider(): array
    {
        return ['TIFF' => ['2'], 'PNG' => ['12']];
    }

    /**
     * A /Prev of 0 means that there is no previous section.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testZeroPrevEndsTheXrefChain(): void
    {
        $table = \str_replace('/Root', '/Prev 0/Root', $this->buildPdf([1 => '42']));
        $this->assertSame('42', (new Parser())->parse($table)[1]['1_0'][0][1] ?? null);

        $stream = $this->buildXrefStreamPdf(
            "%PDF-1.7\n1 0 obj 42 endobj\n",
            \pack('CN', 1, 9),
            '/Size 2/W[1 4 0]/Index[1 1]/Prev 0',
        );
        $this->assertSame('42', (new Parser())->parse($stream)[1]['1_0'][0][1] ?? null);
    }

    /**
     * The default limit follows the PHP memory_limit.
     */
    public function testDefaultMemoryLimit(): void
    {
        $this->assertSame(1_073_741_824, Budget::defaultMaxMemory('-1', 1_000_000));
        $this->assertSame(94_371_840, Budget::defaultMaxMemory('128M', 8_388_608));
        $this->assertSame(1, Budget::defaultMaxMemory('1M', 8_388_608));

        $this->assertNull(Budget::forDocument(0, 0)->memoryLeft());
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testBudgetWorkLimit(): void
    {
        $budget = Budget::forDocument(10);
        $budget->spend(Budget::WORK_FLOOR + (10 * Budget::WORK_RATIO));
        // the work of a body is counted separately
        $budget->forBody(0)->spend(Budget::WORK_FLOOR);

        $this->expectException(PPLimitException::class);
        $budget->spend(1);
    }

    /**
     * A chain of sections shares one map of the entries.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testXrefChainDoesNotCopyTheEntries(): void
    {
        $document = "%PDF-1.7\n1 0 obj null endobj\n";
        $prev = '';
        for ($idx = 0; $idx < 1000; ++$idx) {
            $offset = \strlen($document);
            $document .= 'xref' . "\n" . (2 + $idx) . " 1\n0000000009 00000 n \ntrailer<<" . $prev . ">>\n";
            $prev = '/Prev ' . $offset;
        }

        $offset = \strlen($document);
        $document .= "xref\n5000 10000\n" . \str_repeat("0000000009 00000 n \n", 10_000);
        $document .= 'trailer<</Size 15000/Root 1 0 R' . $prev . ">>\nstartxref\n" . $offset . "\n%%EOF\n";

        $xref = (new Parser(['max_memory' => self::MAX_MEMORY]))->parse($document)[0];

        $this->assertCount(11_000, $xref['xref']);
        $this->assertSame('1_0', $xref['trailer']['root']);
    }

    /**
     * The first section of a linearized document may hold no entry.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testEmptyNewestXrefSectionIsFollowed(): void
    {
        $document = "%PDF-1.7\n1 0 obj 42 endobj\n";
        $prev = \strlen($document);
        $document .= "xref\n1 1\n0000000009 00000 n \ntrailer<</Size 2>>\n";
        $offset = \strlen($document);
        $document .= "xref\n0 0\ntrailer<</Size 2/Root 1 0 R/Prev " . $prev . ">>\nstartxref\n" . $offset . "\n%%EOF\n";

        $this->assertSame('42', (new Parser())->parse($document)[1]['1_0'][0][1] ?? null);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testFilterChainIsLimited(): void
    {
        $limit = \str_repeat('/ASCIIHexDecode', 32);
        $build = fn(string $filters): string => $this->buildPdf([
            1 => '<</Filter[' . $filters . "]>>stream\n>\nendstream",
        ]);
        $cfg = ['ignore_filter_errors' => true];
        $this->assertCount(1, (new Parser($cfg))->parse($build($limit))[1]);

        $this->expectException(PPLimitException::class);
        $this->expectExceptionMessageContains('Maximum number of stream filters exceeded: 32');
        (new Parser($cfg))->parse($build($limit . '/ASCIIHexDecode'));
    }

    /**
     * Only the first occurrence of a stream dictionary key is used.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testRepeatedStreamDictionaryKeysAreIgnored(): void
    {
        $document = $this->buildPdf([
            1 => '[' . \str_repeat('/ASCIIHexDecode', 30) . ']',
            2 => '<</Filter/ASCIIHexDecode' . \str_repeat('/Filter 1 0 R', 1000) . ">>stream\n4142>\nendstream",
        ]);

        $this->assertSame(['AB', []], (new Parser())->parse($document)[1]['2_0'][1][3] ?? null);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testDecodeParmsListIsLimited(): void
    {
        $dict = '';
        for ($idx = 0; $idx < 1000; ++$idx) {
            $dict .= '/K' . $idx . ' 0';
        }

        $document = $this->buildPdf([
            1 => '<<' . $dict . '>>',
            2 => '<</DecodeParms[' . \str_repeat('1 0 R ', 2000) . "]>>stream\nx\nendstream",
        ]);
        $objects = (new Parser(['max_memory' => self::MAX_MEMORY]))->parse($document)[1];

        $this->assertSame(['x', []], $objects['2_0'][1][3] ?? null);
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testUnbalancedTrailersExceedTheWorkLimit(): void
    {
        $document = "%PDF-1.7\n";
        $offset = \strlen($document);
        $document .= "xref\n1 1\n0000000009 00000 n \n" . \str_repeat('trailer<<', 20_000);

        $this->expectException(PPLimitException::class);
        $this->expectExceptionMessageContains('Maximum parsing work exceeded');
        (new Parser())->parse($document . "\nstartxref\n" . $offset . "\n%%EOF\n");
    }

    /**
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testStartxrefWithoutOffsetIsRejected(): void
    {
        $this->expectException(PPException::class);
        $this->expectExceptionMessageContains('Unable to find startxref (1)');
        (new Parser())->parse("%PDF-1.7\nstartxref" . \str_repeat("\n", 100_000) . 'x');
    }

    /**
     * Repeated "stream" keywords reuse the search for a missing "endstream".
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testRepeatedStreamKeywordsAreTokenized(): void
    {
        $objects = (new Parser())->parse($this->buildPdf([1 => \str_repeat("stream\n", 1000)]))[1];

        $this->assertCount(1000, $objects['1_0'] ?? []);
    }

    /**
     * A refused document leaves no state behind.
     *
     * @throws \Com\Tecnick\Pdf\Parser\Exception
     */
    public function testInstanceIsReusableAfterALimit(): void
    {
        $parser = new Parser();
        try {
            $parser->parse($this->buildOverlappingPdf(1000, '(', \str_repeat(')', 1000)));
            $this->fail('Expected a limit exception.');
        } catch (PPLimitException) {
            $this->assertSame('42', $parser->parse($this->buildPdf([1 => '42']))[1]['1_0'][0][1] ?? null);
        }
    }

    /**
     * Build a document from the bodies of its objects.
     *
     * @param array<int, string> $bodies Object bodies keyed by consecutive numbers from 1.
     */
    private function buildPdf(array $bodies): string
    {
        $document = "%PDF-1.7\n";
        $offsets = [];
        foreach ($bodies as $num => $body) {
            $offsets[$num] = \strlen($document);
            $document .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }

        return $this->appendXref($document, $offsets);
    }

    /**
     * Build a document where no object but the last one is terminated.
     *
     * @param int    $count  Number of objects.
     * @param string $prefix Content that follows each object header.
     * @param string $tail   Content that follows the last object.
     */
    private function buildOverlappingPdf(int $count, string $prefix, string $tail): string
    {
        $document = "%PDF-1.7\n";
        $offsets = [];
        for ($num = 1; $num <= $count; ++$num) {
            $offsets[$num] = \strlen($document);
            $document .= $num . ' 0 obj' . $prefix;
        }

        return $this->appendXref($document . $tail . "\nendobj\n", $offsets);
    }

    /**
     * Append the cross-reference table and the trailer.
     *
     * @param array<int, int> $offsets Offsets of the objects, keyed by consecutive numbers from 1.
     */
    private function appendXref(string $document, array $offsets): string
    {
        $startxref = \strlen($document);
        $document .= "xref\n1 " . \count($offsets) . "\n";
        foreach ($offsets as $offset) {
            $document .= \sprintf("%010d 00000 n \n", $offset);
        }

        return (
            $document
            . 'trailer<</Size '
            . (\count($offsets) + 1)
            . "/Root 1 0 R>>\nstartxref\n"
            . $startxref
            . "\n%%EOF\n"
        );
    }

    /**
     * Build a document of Flate streams that decode to NUL bytes.
     *
     * @param non-negative-int $count Number of streams.
     * @param non-negative-int $size  Decoded size of each stream.
     */
    private function buildStreamsPdf(int $count, int $size): string
    {
        $data = (string) \gzcompress(\str_repeat("\x00", $size), 9);
        $body = '<</Filter/FlateDecode/Length ' . \strlen($data) . ">>stream\n" . $data . "\nendstream";

        return $this->buildPdf(\array_fill(1, $count, $body));
    }

    /**
     * Append a cross-reference stream to a document.
     *
     * @param string $document Document content.
     * @param string $rows     Row data.
     * @param string $entries  Dictionary entries that describe the rows.
     */
    private function buildXrefStreamPdf(string $document, string $rows, string $entries): string
    {
        $startxref = \strlen($document);
        $data = (string) \gzcompress($rows, 9);

        return (
            $document
            . '900000 0 obj<</Type/XRef/Root 1 0 R'
            . $entries
            . '/Filter/FlateDecode/Length '
            . \strlen($data)
            . ">>stream\n"
            . $data
            . "\nendstream endobj\nstartxref\n"
            . $startxref
            . "\n%%EOF\n"
        );
    }

    /**
     * Build a document with one object stream, stored as object 5.
     *
     * @param array<int, array{0: int, 1: string}> $entries Object number and offset pairs.
     * @param string                               $bodies  Object bodies.
     * @param int                                  $first   First compressed object in the xref.
     * @param int                                  $count   Number of compressed objects in the xref.
     * @param string                               $padding Data between the pairs and the bodies.
     */
    private function buildObjectStreamPdf(
        array $entries,
        string $bodies,
        int $first,
        int $count,
        string $padding = '',
    ): string {
        $header = '';
        foreach ($entries as [$num, $offset]) {
            $header .= $num . ' ' . $offset . ' ';
        }

        $header .= $padding;
        $data = (string) \gzcompress($header . $bodies, 9);
        $document = "%PDF-1.7\n";
        $rows = \pack('CNN', 1, \strlen($document), 0);
        for ($idx = 0; $idx < $count; ++$idx) {
            $rows .= \pack('CNN', 2, 5, $idx);
        }

        $document .=
            '5 0 obj<</Type/ObjStm/N '
            . \count($entries)
            . '/First '
            . \strlen($header)
            . '/Filter/FlateDecode/Length '
            . \strlen($data)
            . ">>stream\n"
            . $data
            . "\nendstream endobj\n";

        return $this->buildXrefStreamPdf(
            $document,
            $rows,
            '/Size 900001/W[1 4 4]/Index[5 1 ' . $first . ' ' . $count . ']',
        );
    }
}
