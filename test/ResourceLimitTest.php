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
use Com\Tecnick\Pdf\Parser\Parser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the limits on the work and the memory a document can ask for.
 */
class ResourceLimitTest extends TestCase
{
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
}
