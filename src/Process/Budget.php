<?php

declare(strict_types=1);

/**
 * Budget.php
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

namespace Com\Tecnick\Pdf\Parser\Process;

use Com\Tecnick\Pdf\Parser\LimitException as PPLimitException;

/**
 * Com\Tecnick\Pdf\Parser\Process\Budget
 *
 * Limit the work and the memory used to parse one document
 *
 * @category  Library
 * @package   PdfParser
 * @author    Nicola Asuni <info@tecnick.com>
 * @copyright 2011-2026 Nicola Asuni - Tecnick.com LTD
 * @license   https://www.gnu.org/copyleft/lesser.html GNU-LGPL v3 (see LICENSE)
 * @link      https://github.com/tecnickcom/tc-lib-pdf-parser
 */
final class Budget
{
    /**
     * Number of bytes that can be read whatever the length of the source.
     */
    public const int WORK_FLOOR = 65_536;

    /**
     * Number of times the source can be read on top of WORK_FLOOR.
     */
    public const int WORK_RATIO = 8;

    /**
     * Default memory limit in bytes when PHP has no memory_limit (1GB).
     */
    public const int DEFAULT_MAX_MEMORY = 1_073_741_824;

    /**
     * Number of bytes that can still be read.
     */
    private int $work;

    /**
     * @param int $sourceLength Length in bytes of the source to parse.
     * @param int $baseMemory   Memory usage in bytes from which the growth is measured.
     * @param int $maxMemory    Maximum memory growth in bytes, 0 means unlimited.
     */
    private function __construct(
        int $sourceLength,
        private readonly int $baseMemory,
        private readonly int $maxMemory,
    ) {
        $this->work = self::WORK_FLOOR + (self::WORK_RATIO * $sourceLength);
    }

    /**
     * Create the budget of a document.
     *
     * @param int      $sourceLength Length in bytes of the document.
     * @param int|null $maxMemory    Maximum memory growth in bytes, 0 means unlimited, null means
     *                               the value returned by defaultMaxMemory().
     */
    public static function forDocument(int $sourceLength, ?int $maxMemory = null): self
    {
        $baseMemory = \memory_get_usage();
        $maxMemory ??= self::defaultMaxMemory(\ini_get('memory_limit'), $baseMemory);

        return new self($sourceLength, $baseMemory, $maxMemory);
    }

    /**
     * Return three quarters of the memory PHP has left, or DEFAULT_MAX_MEMORY when PHP has
     * no memory limit.
     *
     * @param string $memoryLimit Value of the PHP memory_limit setting.
     * @param int    $usedMemory  Memory in bytes already in use.
     */
    public static function defaultMaxMemory(string $memoryLimit, int $usedMemory): int
    {
        $phpLimit = \ini_parse_quantity($memoryLimit);
        if ($phpLimit <= 0) {
            return self::DEFAULT_MAX_MEMORY;
        }

        return \max(1, \intdiv($phpLimit - $usedMemory, 4) * 3);
    }

    /**
     * Create the budget of an object stream body: the work is counted separately, the
     * memory is shared with the document.
     *
     * @param int $sourceLength Length in bytes of the body.
     */
    public function forBody(int $sourceLength): self
    {
        return new self($sourceLength, $this->baseMemory, $this->maxMemory);
    }

    /**
     * Count the bytes read from the source.
     *
     * @param int $bytes Number of bytes read.
     *
     * @throws \Com\Tecnick\Pdf\Parser\LimitException
     */
    public function spend(int $bytes): void
    {
        $this->work -= $bytes;
        if ($this->work < 0) {
            throw new PPLimitException('Maximum parsing work exceeded for the size of the document');
        }
    }

    /**
     * Check the memory growth against the limit.
     *
     * @throws \Com\Tecnick\Pdf\Parser\LimitException
     */
    public function checkMemory(): void
    {
        if ($this->maxMemory > 0 && (\memory_get_usage() - $this->baseMemory) > $this->maxMemory) {
            throw new PPLimitException('Maximum parsing memory exceeded: ' . $this->maxMemory);
        }
    }

    /**
     * Return the number of bytes left before the memory limit, or null when unlimited.
     */
    public function memoryLeft(): ?int
    {
        if ($this->maxMemory <= 0) {
            return null;
        }

        return \max(0, $this->maxMemory - (\memory_get_usage() - $this->baseMemory));
    }
}
