<?php
namespace Restaurant\Booking;

use DateTimeImmutable;
use XMLWriter;
use ZipArchive;

final class AnalyticsWorkbook
{
    private const SHEET = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private function sheets(array $report, array $t): array
    {
        $periods = $report['periods'];
        $labels = [];
        $summary = [
            [$t['GENERATED'], $report['generated']], [$t['SINCE'], $report['since']],
            [$t['HALL'], $report['hallName'] ?: $t['ALL']], [$t['MODE'], $t[strtoupper($report['mode'])]],
            [$t['FROM'], $t['TO'], $t['DAYS']],
        ];
        $heat = [[$t['HEAT_NOTE']]];
        $tables = [[$t['MAP_NOTE']], [$t['HALL'], $t['TABLE'], 'ID']];
        foreach ($periods as $period) {
            $label = $period['from'] . ' – ' . $period['to'];
            $labels[] = $label;
            $summary[] = [new DateTimeImmutable($period['from']), new DateTimeImmutable($period['to']),
                $period['days'], $period['partial'] ? $t['PARTIAL'] : '',
                $period['unavailable'] ? $t['NO_DATA'] : ($period['incomplete'] ? $t['INCOMPLETE'] : '')];
            $heat[] = [$label, ...range(0, 23)];
            foreach (explode(',', $t['WEEK']) as $day => $name) {
                $heat[] = [$name, ...$period['heat'][$day]];
            }
            $tables[1][] = $t['VISITS'] . ' ' . $label;
            $tables[1][] = $t['MINUTES'] . ' ' . $label;
        }
        $summary[] = [$t['NOTE']];
        $summary[] = count($labels) === 2 ? [$t['VALUE'], ...$labels, $t['DELTA'], $t['GROWTH']] : [$t['VALUE'], ...$labels];
        foreach ($report['metrics'] as $item) {
            if ($item['key'] === 'MISSING') {
                $summary[] = [$t['BASE_NOTE']];
            }
            $summary[] = [$t[$item['key']], ...array_slice($item['values'], 0, count($labels) === 2 ? 4 : 1)];
        }
        $ranking = [[$t['HALL'], ...$labels]];
        foreach ($report['ranking'] as $hall) {
            $ranking[] = [$hall['name'], ...$hall['values']];
        }
        foreach ($report['tables'] as $table) {
            $row = [$table['hallName'], $table['name'], $table['id']];
            foreach ($table['counts'] as $i => $count) {
                $row[] = $count;
                $row[] = $table['minutes'][$i];
            }
            $tables[] = $row;
        }
        return [$t['OVERVIEW'] => $summary, $t['HEAT'] => $heat, $t['RANKING'] => $ranking, $t['TABLES'] => $tables];
    }

    private function sheet(array $rows): string
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startElementNS(null, 'worksheet', self::SHEET);
        $xml->startElement('cols');
        foreach ([[1, 1, 42], [2, 7, 40], [8, 25, 12]] as [$min, $max, $width]) {
            $xml->startElement('col');
            $xml->writeAttribute('min', (string)$min);
            $xml->writeAttribute('max', (string)$max);
            $xml->writeAttribute('width', (string)$width);
            $xml->writeAttribute('customWidth', '1');
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        foreach ($rows as $row) {
            $xml->startElement('row');
            foreach ($row as $value) {
                $xml->startElement('c');
                if ($value instanceof DateTimeImmutable) {
                    $xml->writeAttribute('s', '1');
                    $xml->writeElement('v', (string)(new DateTimeImmutable('1899-12-30'))->diff($value)->days);
                } elseif (is_int($value) || is_float($value)) {
                    $xml->writeElement('v', (string)$value);
                } else {
                    $xml->writeAttribute('t', 'inlineStr');
                    $xml->startElement('is');
                    $xml->writeElement('t', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)($value ?? '—')));
                    $xml->endElement();
                }
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        return $xml->outputMemory();
    }

    public function build(array $report, array $messages): string
    {
        if (!class_exists(ZipArchive::class) || !class_exists(XMLWriter::class)) {
            throw new \RuntimeException('XLSX_UNAVAILABLE');
        }
        $file = tempnam(sys_get_temp_dir(), 'rb-report-');
        if (!$file) {
            throw new \RuntimeException('XLSX_TEMP');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('XLSX_OPEN');
            }
            try {
                $this->package($zip, $this->sheets($report, $messages));
            } finally {
                if (!$zip->close()) {
                    throw new \RuntimeException('XLSX_CLOSE');
                }
            }
            $data = file_get_contents($file);
            if (!$data) {
                throw new \RuntimeException('XLSX_EMPTY');
            }
            return $data;
        } finally {
            unlink($file);
        }
    }

    private function package(ZipArchive $zip, array $sheets): void
    {
        $add = static function (string $path, string $xml) use ($zip) {
            if (!$zip->addFromString($path, $xml)) {
                throw new \RuntimeException('XLSX_WRITE');
            }
        };
        $rel = self::REL;
        $ns = self::SHEET;
        $relationships = '<Relationships xmlns="' . self::PACKAGE . '">';
        $add('_rels/.rels', $relationships . '<Relationship Id="book" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $mime . 'sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="' . $mime . 'styles+xml"/>';
        $relationships .= '<Relationship Id="styles" Type="' . $rel . '/styles" Target="styles.xml"/>';
        $add('xl/styles.xml', '<styleSheet xmlns="' . $ns . '"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        $book = '<workbook xmlns="' . $ns . '" xmlns:r="' . $rel . '"><sheets>';
        $id = 0;
        foreach ($sheets as $name => $rows) {
            $id++;
            $path = "worksheets/sheet$id.xml";
            $book .= '<sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $id . '" r:id="r' . $id . '"/>';
            $relationships .= '<Relationship Id="r' . $id . '" Type="' . $rel . '/worksheet" Target="' . $path . '"/>';
            $types .= '<Override PartName="/xl/' . $path . '" ContentType="' . $mime . 'worksheet+xml"/>';
            $add('xl/' . $path, $this->sheet($rows));
        }
        $add('xl/workbook.xml', $book . '</sheets></workbook>');
        $add('xl/_rels/workbook.xml.rels', $relationships . '</Relationships>');
        $add('[Content_Types].xml', $types . '</Types>');
    }
}
