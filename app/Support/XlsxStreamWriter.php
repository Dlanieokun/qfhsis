<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;
use ZipArchive;

/**
 * Streams a single-sheet .xlsx file to disk one row at a time.
 *
 * PhpSpreadsheet keeps every cell and style in memory, which exhausts PHP's
 * memory limit on large exports. This writer only holds the current row:
 * rows are appended to a temp file, and the workbook is zipped at finish().
 *
 * Styling uses the fixed palette of STYLE_* constants below.
 */
class XlsxStreamWriter
{
    public const STYLE_DEFAULT = 0;
    public const STYLE_TITLE = 1;
    public const STYLE_META_BOLD = 2;
    public const STYLE_META = 3;
    public const STYLE_META_SMALL = 4;
    public const STYLE_META_SMALL_BOLD = 5;
    public const STYLE_HEADER = 6;
    public const STYLE_DATA_CENTER = 7;
    public const STYLE_DATA_LEFT = 8;
    public const STYLE_NOTE = 9;

    /** @var resource */
    private $sheetHandle;

    private string $sheetPath;

    /** @var string[] */
    private array $merges = [];

    private bool $finished = false;

    /**
     * @param array<string, float|int> $columnWidths column letter => width
     */
    public function __construct(array $columnWidths)
    {
        $sheetPath = tempnam(sys_get_temp_dir(), 'xlsx_sheet_');
        if ($sheetPath === false) {
            throw new RuntimeException('Unable to create a temp file for the spreadsheet.');
        }

        $this->sheetPath = $sheetPath;
        $this->sheetHandle = fopen($sheetPath, 'wb');

        $cols = '';
        foreach ($columnWidths as $letter => $width) {
            $idx = Coordinate::columnIndexFromString($letter);
            $cols .= "<col min=\"{$idx}\" max=\"{$idx}\" width=\"{$width}\" customWidth=\"1\"/>";
        }

        fwrite(
            $this->sheetHandle,
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0" showGridLines="1"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . ($cols !== '' ? "<cols>{$cols}</cols>" : '')
            . '<sheetData>'
        );
    }

    /**
     * Writes one row. Rows must be written in ascending order.
     *
     * @param array<string, array{0: ?string, 1: int}> $cells column letter => [value, style]
     */
    public function writeRow(int $rowNumber, array $cells, ?float $height = null): void
    {
        if ($cells === []) {
            return;
        }

        uksort($cells, fn (string $a, string $b) => Coordinate::columnIndexFromString($a) <=> Coordinate::columnIndexFromString($b));

        $attrs = $height !== null ? " ht=\"{$height}\" customHeight=\"1\"" : '';
        $xml = "<row r=\"{$rowNumber}\"{$attrs}>";

        foreach ($cells as $letter => [$value, $style]) {
            $xml .= $this->cellXml($letter . $rowNumber, $value, $style);
        }

        fwrite($this->sheetHandle, $xml . '</row>');
    }

    /**
     * Registers a merged range such as "A1:C1". The caller is responsible for
     * writing empty, styled cells inside the range so borders render.
     */
    public function addMerge(string $range): void
    {
        $this->merges[] = $range;
    }

    /**
     * Completes the sheet, zips the workbook to $outputPath and returns that path.
     */
    public function finish(string $outputPath): string
    {
        if ($this->finished) {
            throw new RuntimeException('XlsxStreamWriter::finish() may only be called once.');
        }
        $this->finished = true;

        fwrite($this->sheetHandle, '</sheetData>');

        if ($this->merges !== []) {
            $merges = '';
            foreach ($this->merges as $range) {
                $merges .= "<mergeCell ref=\"{$range}\"/>";
            }
            fwrite($this->sheetHandle, '<mergeCells count="' . count($this->merges) . '">' . $merges . '</mergeCells>');
        }

        fwrite(
            $this->sheetHandle,
            '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>'
        );
        fclose($this->sheetHandle);

        $zip = new ZipArchive();
        if ($zip->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create spreadsheet file: {$outputPath}");
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::rootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFile($this->sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();

        @unlink($this->sheetPath);

        return $outputPath;
    }

    public function __destruct()
    {
        if (is_resource($this->sheetHandle)) {
            fclose($this->sheetHandle);
        }
        if (!$this->finished && isset($this->sheetPath) && file_exists($this->sheetPath)) {
            @unlink($this->sheetPath);
        }
    }

    private function cellXml(string $ref, ?string $value, int $style): string
    {
        if ($value === null || $value === '') {
            return "<c r=\"{$ref}\" s=\"{$style}\"/>";
        }

        // Strip control characters that are illegal in XML 1.0.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
        $text = htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<c r=\"{$ref}\" s=\"{$style}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$text}</t></is></c>";
    }

    private static function contentTypesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>
XML;
    }

    private static function rootRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>
XML;
    }

    private static function workbookXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>
XML;
    }

    private static function workbookRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>
XML;
    }

    /**
     * Fixed style palette. The cellXfs order must match the STYLE_* constants.
     */
    private static function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="7"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="16"/><name val="Arial"/></font><font><b/><sz val="10"/><name val="Arial"/></font><font><sz val="10"/><name val="Arial"/></font><font><sz val="9"/><name val="Arial"/></font><font><b/><sz val="9"/><name val="Arial"/></font><font><i/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="10"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="5" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="6" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>
XML;
    }
}
