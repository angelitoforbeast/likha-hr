<?php

namespace App\Services\PayrollExcel;

use XMLReader;
use ZipArchive;

/**
 * Reads the values saved in an .xlsx file with PHP's own ZipArchive and XMLReader (spec 023;
 * the project has no Excel package). The file is untrusted: no formula or macro is run, no
 * entity or outside file is loaded, and the file, its parts, tabs, rows and cells have limits.
 *
 * A cell is [kind, value]: 'n' a number, 's' text, 'e' an Excel error such as #REF!, and 'm' a
 * formula whose result was not saved in the file.
 */
final class XlsxReader
{
    public const MAX_FILE = 2 * 1024 * 1024;
    private const MAX_PARTS = 1000;
    private const MAX_UNPACKED = 40 * 1024 * 1024;
    private const MAX_PART = 12 * 1024 * 1024;
    private const MAX_TABS = 200;
    private const MAX_ROW = 5000;
    private const MAX_COLUMN = 60;
    private const MAX_CELLS = 60000;
    private const MAX_STRINGS = 60000;

    private ZipArchive $zip;
    private int $unpacked = 0;
    private int $cells = 0;

    /** @var string[] */
    private array $strings = [];

    /** @var array<int, array{name: string, part: string, hidden: bool}> */
    private array $tabs = [];

    /** Whether the file counts its dates from 1904 (Excel for old Macs). */
    public bool $from1904 = false;

    public function __construct(string $path)
    {
        $this->checkKind($path);
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ExcelRefused(ExcelRefused::DAMAGED);
        }
        if ($this->zip->numFiles > self::MAX_PARTS) {
            throw new ExcelRefused(ExcelRefused::TOO_MUCH);
        }
        $this->readTabs();
        $this->readStrings();
    }

    /** @return array<int, array{name: string, hidden: bool, rows: array<int, array<int, array{0: string, 1: mixed}>>}> every tab, its cells by row and column number */
    public function tabs(): array
    {
        return array_map(fn ($tab) => ['name' => $tab['name'], 'hidden' => $tab['hidden'], 'rows' => $this->readRows($tab['part'])], $this->tabs);
    }

    /** "E27" for row 27, column 5. */
    public static function cellName(int $row, int $column): string
    {
        $letters = '';
        for (; $column > 0; $column = intdiv($column - 1, 26)) {
            $letters = chr(65 + ($column - 1) % 26) . $letters;
        }

        return $letters . $row;
    }

    private function checkKind(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size > self::MAX_FILE) {
            throw new ExcelRefused($size === false ? ExcelRefused::DAMAGED : ExcelRefused::TOO_BIG);
        }
        $content = (string) file_get_contents($path);
        // An old .xls and an .xlsx with a password are both this older container.
        if (str_starts_with($content, "\xD0\xCF\x11\xE0")) {
            $locked = str_contains($content, implode("\0", str_split('EncryptedPackage')));
            throw new ExcelRefused($locked ? ExcelRefused::PASSWORD : ExcelRefused::OLD);
        }
        if (!str_starts_with($content, "PK\x03\x04")) {
            throw new ExcelRefused(ExcelRefused::NOT_EXCEL);
        }
    }

    private function readTabs(): void
    {
        $targets = [];
        $this->each($this->part('xl/_rels/workbook.xml.rels', ExcelRefused::NOT_EXCEL), function (XMLReader $xml) use (&$targets) {
            if ($xml->localName === 'Relationship') {
                $target = (string) $xml->getAttribute('Target');
                $targets[(string) $xml->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            }
        });
        $this->each($this->part('xl/workbook.xml', ExcelRefused::NOT_EXCEL), function (XMLReader $xml) use ($targets) {
            if ($xml->localName === 'workbookPr') {
                $this->from1904 = in_array($xml->getAttribute('date1904'), ['1', 'true'], true);
            }
            if ($xml->localName !== 'sheet') {
                return;
            }
            if (count($this->tabs) >= self::MAX_TABS) {
                throw new ExcelRefused(ExcelRefused::TOO_MUCH);
            }
            $id = '';
            $name = (string) $xml->getAttribute('name');
            $hidden = in_array($xml->getAttribute('state'), ['hidden', 'veryHidden'], true);
            while ($xml->moveToNextAttribute()) {
                if ($xml->localName === 'id' && $xml->prefix !== '') {
                    $id = $xml->value;
                }
            }
            $xml->moveToElement();
            // A chart tab has no cells and is left out.
            if (isset($targets[$id]) && str_contains($targets[$id], 'worksheets/')) {
                $this->tabs[] = ['name' => $name, 'part' => $targets[$id], 'hidden' => $hidden];
            }
        });
    }

    private function readStrings(): void
    {
        if ($this->zip->locateName('xl/sharedStrings.xml') === false) {
            return;
        }
        $text = null;
        $phonetic = 0;
        $this->each($this->part('xl/sharedStrings.xml'), function (XMLReader $xml, bool $ends) use (&$text, &$phonetic) {
            if ($xml->localName === 'rPh') {
                $phonetic += $ends ? -1 : ($xml->isEmptyElement ? 0 : 1);
            } elseif ($xml->localName === 't' && !$ends && $phonetic === 0) {
                $text .= $xml->readString();
            } elseif ($xml->localName === 'si') {
                if (!$ends) {
                    $text = '';
                }
                if ($ends || $xml->isEmptyElement) {
                    if (count($this->strings) >= self::MAX_STRINGS) {
                        throw new ExcelRefused(ExcelRefused::TOO_MUCH);
                    }
                    $this->strings[] = (string) $text;
                }
            }
        }, true);
    }

    /** @return array<int, array<int, array{0: string, 1: mixed}>> */
    private function readRows(string $part): array
    {
        $rows = [];
        $row = $column = 0;
        $type = '';
        $value = null;
        $formula = false;
        $this->each($this->part($part), function (XMLReader $xml, bool $ends) use (&$rows, &$row, &$column, &$type, &$value, &$formula) {
            switch ($xml->localName) {
                case 'row':
                    if (!$ends) {
                        $row = (int) ($xml->getAttribute('r') ?? $row + 1);
                        $column = 0;
                    }
                    break;
                case 'c':
                    if (!$ends) {
                        $column = self::columnOf($xml->getAttribute('r')) ?? $column + 1;
                        $type = (string) $xml->getAttribute('t');
                        $value = null;
                        $formula = false;
                    }
                    if ($ends || $xml->isEmptyElement) {
                        $cell = $this->cell($type, $value, $formula);
                        if ($cell !== null && $column <= self::MAX_COLUMN) {
                            if ($row > self::MAX_ROW || ++$this->cells > self::MAX_CELLS) {
                                throw new ExcelRefused(ExcelRefused::TOO_MUCH);
                            }
                            $rows[$row][$column] = $cell;
                        }
                    }
                    break;
                case 'f':
                    $formula = true;
                    break;
                case 'v':
                case 't':
                    if (!$ends) {
                        $value .= $xml->readString();
                    }
                    break;
            }
        }, true);
        ksort($rows);
        foreach ($rows as $number => $cells) {
            ksort($rows[$number]);
        }

        return $rows;
    }

    /** @return array{0: string, 1: mixed}|null null for an empty cell */
    private function cell(string $type, ?string $value, bool $formula): ?array
    {
        if ($value === null || ($value === '' && $type !== 'str')) {
            return $formula ? ['m', null] : null;
        }
        if ($type === 'e') {
            return ['e', $value];
        }
        if (in_array($type, ['s', 'str', 'inlineStr', 'd'], true)) {
            $text = trim($type === 's' ? ($this->strings[(int) $value] ?? '') : $value);

            return $text === '' ? null : ['s', $text];
        }

        return is_numeric($value) && is_finite((float) $value) ? ['n', (float) $value] : null;
    }

    private static function columnOf(?string $ref): ?int
    {
        if (!preg_match('/^([A-Z]{1,3})\d+$/', (string) $ref, $m)) {
            return null;
        }

        return array_reduce(str_split($m[1]), fn ($n, $c) => $n * 26 + ord($c) - 64, 0);
    }

    /** One part of the file, never more than its limit whatever size the file claims. */
    private function part(string $name, string $missing = ExcelRefused::DAMAGED): string
    {
        if ($this->zip->locateName($name) === false) {
            throw new ExcelRefused($missing);
        }
        $xml = $this->zip->getFromName($name, self::MAX_PART + 1);
        if ($xml === false) {
            throw new ExcelRefused(ExcelRefused::DAMAGED);
        }
        $this->unpacked += strlen($xml);
        if (strlen($xml) > self::MAX_PART || $this->unpacked > self::MAX_UNPACKED) {
            throw new ExcelRefused(ExcelRefused::TOO_MUCH);
        }
        // Excel never writes a DOCTYPE, nor any encoding but UTF-8 (another one could hide it).
        if (stripos($xml, '<!DOCTYPE') !== false || str_contains($xml, "\0")) {
            throw new ExcelRefused(ExcelRefused::DAMAGED);
        }

        return $xml;
    }

    /** Calls $visit($xml, $ends) for every start tag and, when asked, every end tag. */
    private function each(string $content, callable $visit, bool $ends = false): void
    {
        $before = libxml_use_internal_errors(true);
        try {
            $xml = new XMLReader();
            $xml->XML($content, null, LIBXML_NONET);
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    throw new ExcelRefused(ExcelRefused::DAMAGED);
                }
                if ($xml->nodeType === XMLReader::ELEMENT) {
                    $visit($xml, false);
                } elseif ($ends && $xml->nodeType === XMLReader::END_ELEMENT) {
                    $visit($xml, true);
                }
            }
            if (libxml_get_errors()) {
                throw new ExcelRefused(ExcelRefused::DAMAGED);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }
}
