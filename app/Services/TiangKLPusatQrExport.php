<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * SAVR (Tiang) Quality Record for KUALA LUMPUR PUSAT.
 *
 * Fills the client's ENGR-750-44 workbook
 * (public/assets/excel-template/TIANG KL PUSAT QR.xlsx):
 *
 *   RINGKASAN                        (hidden)  one line per patrol date
 *   MAIN REPORT                      (hidden)  one line per pole
 *   Lamp 2 - QR01 Daftar Aset                  one line per road
 *   Lamp 3 - QR02 Pelan Senggaraan             one line per road
 *   Lamp 4 QR03 Kejanggalan(table)             one line per pole
 *
 * The other two hidden sheets (QR02B, Thermoscanning) are the client's blank
 * forms and pass through untouched.
 *
 * The template holds one formatted data row per sheet, with the JUMLAH rows
 * directly under it. Rows are inserted after that row, so every data line takes
 * its formatting and the totals move down with the data.
 *
 * The class knows nothing about Laravel or the database: it is handed plain
 * rows, which keeps the column mapping in one place and lets it run on its own.
 */
class TiangKLPusatQrExport
{
    public const SHEET_SUMMARY = 'RINGKASAN';
    public const SHEET_MAIN = 'MAIN REPORT';
    public const SHEET_QR01 = 'Lamp 2 - QR01 Daftar Aset';
    public const SHEET_QR02 = 'Lamp 3 - QR02 Pelan Senggaraan';
    public const SHEET_QR03 = 'Lamp 4 QR03 Kejanggalan(table)';

    /** First data row of each sheet (the formatted row the template ships with). */
    private const FIRST_ROW = [
        self::SHEET_MAIN => 9,
        self::SHEET_QR01 => 10,
        self::SHEET_QR02 => 10,
        self::SHEET_QR03 => 12,
    ];

    /**
     * "ID SAVR" — the column added to the right of the client's own columns on
     * the two per-pole sheets, holding the id the web app shows for the record.
     * It sits outside the print area, so the printed form is the delivered one.
     * The road sheets have no such column: a line there is a whole road.
     */
    private const ID_COLUMN = [
        self::SHEET_MAIN => 'AM',
        self::SHEET_QR03 => 'AQ',
    ];

    /** RINGKASAN lists dates on rows 11-40; row 41 is JUMLAH. */
    private const SUMMARY_FIRST_ROW = 11;
    private const SUMMARY_SLOTS = 30;

    private const DATE_FORMAT = 'dd/mm/yyyy';

    /** Span JSON key => column, on MAIN REPORT and QR01 alike (both use U..AD). */
    private const SPAN_COLUMNS = [
        'abc_span' => ['s3_185' => 'U', 's3_95' => 'V', 's3_16' => 'W', 's1_16' => 'X'],
        'pvc_span' => ['s19_064' => 'Y', 's7_083' => 'Z', 's7_044' => 'AA'],
        'bare_span' => ['s7_173' => 'AB', 's7_122' => 'AC', 's3_132' => 'AD'],
    ];

    /**
     * QR03 defect columns: column => [defect group, key, wording for Catatan].
     * The wording is the template's own column heading.
     */
    private const DEFECT_COLUMNS = [
        'R' => ['tiang_defect', 'cracked', 'Tiang reput/retak'],
        'S' => ['tiang_defect', 'leaning', 'Tiang condong'],
        'T' => ['tiang_defect', 'dim', 'No. tiang pudar/tiada'],
        'U' => ['talian_defect', 'joint', 'Penggunaan IPC/Maruku joint'],
        'V' => ['talian_defect', 'need_rentis', 'Perlu rentis'],
        'W' => ['talian_defect', 'ground', 'Tidak patuh ground clearance'],
        'X' => ['umbang_defect', 'breaking', 'Umbang kendur/putus'],
        'Y' => ['umbang_defect', 'creepers', 'Ulam (creepers)'],
        'Z' => ['umbang_defect', 'cracked', 'Tiada stay insulator/rosak'],
        'AA' => ['umbang_defect', 'stay_palte', 'Stay plate/pangkal stay terbongkah'],
        'AB' => ['ipc_defect', 'burn', 'IPC kesan bakar'],
        'AC' => ['blackbox_defect', 'cracked', 'Black box kesan bakar'],
        'AD' => ['jumper', 'sleeve', 'Jumper tiada UV sleeve'],
        'AE' => ['jumper', 'burn', 'Jumper kesan bakar'],
        'AF' => ['kilat_defect', 'broken', 'Penangkap kilat rosak'],
        'AG' => ['servis_defect', 'roof', 'Talian servis di atas bumbung'],
        'AH' => ['servis_defect', 'won_piece', 'Won piece tanggal'],
        'AI' => ['pembumian_defect', 'netural', 'Tiada sambungan ke neutral'],
        'AJ' => ['bekalan_dua_defect', 'damage', 'Papan tanda pudar/rosak/tiada'],
        'AK' => ['kaki_lima_defect', 'date_wire', 'Sesalur kaki lima wayar tanggal'],
        'AL' => ['kaki_lima_defect', 'burn', 'Junction box tanggal/kesan bakar'],
    ];

    /**
     * Defects the form records that the QR03 sheet has no column for. They are
     * written into Catitan so "Bil Janggal" never counts something the reader
     * cannot find on the line.
     */
    private const DEFECTS_WITHOUT_COLUMN = [
        ['tiang_defect', 'creepers', 'Tiang berulam'],
        ['tiang_defect', 'current_leakage', 'Arus bocor pada tiang'],
        ['talian_defect', 'talian_sbum', 'Talian SBUM'],
        ['umbang_defect', 'current_leakage', 'Arus bocor pada umbang'],
        ['ipc_defect', 'ipc_n_krg2', 'IPC neutral kurang 2'],
        ['ipc_defect', 'ec_tiada', 'End cap tiada'],
        ['kaki_lima_defect', 'usikan_pengguna', 'Usikan pengguna'],
    ];

    private const DEFECT_GROUPS = [
        'tiang_defect', 'talian_defect', 'umbang_defect', 'ipc_defect', 'blackbox_defect', 'jumper',
        'kilat_defect', 'servis_defect', 'pembumian_defect', 'bekalan_dua_defect', 'kaki_lima_defect',
    ];

    private string $templatePath;

    public function __construct(string $templatePath)
    {
        $this->templatePath = $templatePath;
    }

    /**
     * @param iterable $roads one row per road, as TiangExcelController's road
     *                        statistics query returns them
     * @param iterable $poles one row per pole (tbl_savr), in print order
     * @param array    $meta  ba            business area printed as KAWASAN
     *                        contractor    NAMA KONTRAKTOR on the summary
     *                        cycle         the cycle the poles belong to (1..)
     *                        from_date,
     *                        to_date       the filter's date range, if any
     *                        kawasan       [pole id => Taman / Kawasan name], used
     *                                      only where the pencawang name does not
     *                                      carry the estate (see resolveKawasan)
     *                        cycle_dates   ["{geom_id}_{cycle}" => date] for the
     *                                      earlier cycles of the same poles
     *                        repair_dates  [pole id => [defect name => date]]
     */
    public function build(iterable $roads, iterable $poles, array $meta = []): Spreadsheet
    {
        if (!is_file($this->templatePath)) {
            throw new \RuntimeException('QR template not found: ' . $this->templatePath);
        }

        $spreadsheet = IOFactory::load($this->templatePath);

        $poles = $this->toList($poles);
        $roads = $this->toList($roads);
        $kawasanByPole = $this->resolveKawasan($poles, $meta['kawasan'] ?? []);
        $roadIndex = $this->indexPolesByRoad($poles, $kawasanByPole);

        $this->fillMain($spreadsheet->getSheetByName(self::SHEET_MAIN), $poles, $kawasanByPole);
        $this->fillQr01($spreadsheet->getSheetByName(self::SHEET_QR01), $roads, $roadIndex);
        $this->fillQr02($spreadsheet->getSheetByName(self::SHEET_QR02), $roads, $roadIndex, $poles, $meta);
        $this->fillQr03($spreadsheet->getSheetByName(self::SHEET_QR03), $poles, $kawasanByPole, $meta);
        $this->fillSummary($spreadsheet->getSheetByName(self::SHEET_SUMMARY), $poles, $kawasanByPole, $meta);
        $this->fillHeadings($spreadsheet, $poles, $kawasanByPole, $meta);

        $spreadsheet->setActiveSheetIndexByName(self::SHEET_QR01);

        return $spreadsheet;
    }

    public function save(Spreadsheet $spreadsheet, string $path): string
    {
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    // ─── Sheets ─────────────────────────────────────────────────────────────

    /** MAIN REPORT: the checklist, one line per pole. */
    private function fillMain(?Worksheet $sheet, array $poles, array $kawasanByPole): void
    {
        if ($sheet === null) {
            return;
        }
        $first = self::FIRST_ROW[self::SHEET_MAIN];
        $this->makeRoom($sheet, $first, count($poles));

        $row = $first;
        foreach ($poles as $index => $pole) {
            $this->number($sheet, 'B', $row, $index + 1);
            $this->text($sheet, 'D', $row, $pole->fp_name ?? null);
            $this->date($sheet, 'E', $row, $pole->review_date ?? null);
            $this->text($sheet, 'F', $row, $kawasanByPole[$pole->id ?? null] ?? null);
            $this->text($sheet, 'G', $row, $pole->fp_road ?? null);
            $this->text($sheet, 'J', $row, $pole->section_from ?? null);
            $this->text($sheet, 'K', $row, $pole->section_to ?? null);
            $this->text($sheet, 'L', $row, $pole->tiang_no ?? null);

            $sizeColumn = $this->sizeColumn($pole->size_tiang ?? null);
            if ($sizeColumn !== null) {
                $this->number($sheet, $sizeColumn, $row, 1);
            }
            $typeColumn = $this->typeColumn($pole->jenis_tiang ?? null);
            if ($typeColumn !== null) {
                $this->number($sheet, $typeColumn, $row, 1);
            }

            $spanTotal = 0;
            foreach (self::SPAN_COLUMNS as $attribute => $columns) {
                $spans = $this->decode($pole->{$attribute} ?? null);
                foreach ($columns as $key => $column) {
                    $value = $this->toInt($spans[$key] ?? null);
                    if ($value > 0) {
                        $this->number($sheet, $column, $row, $value);
                        $spanTotal += $value;
                    }
                }
            }
            if ($spanTotal > 0) {
                $this->number($sheet, 'AE', $row, $spanTotal);
            }

            $line = $this->lineKind($pole->talian_utama_connection ?? null);
            if ($line !== null) {
                $this->text($sheet, 'AF', $row, $line);
            }
            $this->positive($sheet, 'AG', $row, $pole->bil_umbang ?? null);
            $this->positive($sheet, 'AH', $row, $pole->bil_black_box ?? null);
            $this->positive($sheet, 'AI', $row, $pole->bil_lvpt ?? null);
            if ($this->isSingleService($pole->talian_utama_connection ?? null)) {
                $this->number($sheet, 'AK', $row, 1);
            }
            $this->text($sheet, 'AL', $row, $this->defectNotes($pole));
            $this->text($sheet, self::ID_COLUMN[self::SHEET_MAIN], $row, $this->savrId($pole));
            $row++;
        }

        $this->formatDates($sheet, ['E'], $first, count($poles));
        $this->finishTotals($sheet, $first, count($poles));
    }

    /** QR01 Daftar Aset: the asset register, one line per road. */
    private function fillQr01(?Worksheet $sheet, array $roads, array $roadIndex): void
    {
        if ($sheet === null) {
            return;
        }
        $first = self::FIRST_ROW[self::SHEET_QR01];
        $this->makeRoom($sheet, $first, count($roads));

        $row = $first;
        foreach ($roads as $index => $road) {
            $info = $roadIndex[$this->roadKey($road->road ?? null)] ?? [];

            $this->number($sheet, 'B', $row, $index + 1);
            $this->text($sheet, 'D', $row, $road->fp_name ?? null);
            $this->text($sheet, 'F', $row, $info['kawasan'] ?? null);
            $this->text($sheet, 'G', $row, $road->road ?? null);
            $this->text($sheet, 'J', $row, $road->section_from ?? null);
            $this->text($sheet, 'K', $row, $road->section_to ?? null);

            $this->number($sheet, 'M', $row, $this->toInt($road->size_tiang_75 ?? 0));
            $this->number($sheet, 'N', $row, $this->toInt($road->size_tiang_9 ?? 0));
            $this->number($sheet, 'O', $row, $this->toInt($road->size_tiang_10 ?? 0));
            $this->number($sheet, 'P', $row, $this->toInt($road->jenis_tiang_spun ?? 0));
            $this->number($sheet, 'Q', $row, $this->toInt($road->jenis_tiang_concrete ?? 0));
            $this->number($sheet, 'R', $row, $this->toInt($road->jenis_tiang_iron ?? 0));
            $this->number($sheet, 'S', $row, $this->toInt($road->jenis_tiang_wood ?? 0));

            // The aliases are the existing query's (typos included), so the
            // standard QR and this one read the same figures.
            $spans = [
                'U' => $road->abc_s3186 ?? 0, 'V' => $road->abc_s3195 ?? 0,
                'W' => $road->abc_s316 ?? 0, 'X' => $road->abc_s116 ?? 0,
                'Y' => $road->pvc_s9064 ?? 0, 'Z' => $road->pvc_s7083 ?? 0, 'AA' => $road->pvc_s7044 ?? 0,
                'AB' => $road->bare_s7173 ?? 0, 'AC' => $road->bare_s7122 ?? 0, 'AD' => $road->bare_s7132 ?? 0,
            ];
            $spanTotal = 0;
            foreach ($spans as $column => $value) {
                $value = $this->toInt($value);
                $this->number($sheet, $column, $row, $value);
                $spanTotal += $value;
            }
            $this->number($sheet, 'AE', $row, $spanTotal);

            $this->text($sheet, 'AF', $row, $this->toInt($road->main_line_count ?? 0) > 0 ? 'M' : 'S');
            $this->number($sheet, 'AG', $row, $this->toInt($road->umbagan ?? 0));
            $this->number($sheet, 'AH', $row, $this->toInt($road->blackbox ?? 0));
            $this->number($sheet, 'AI', $row, $this->toInt($road->ipc ?? 0));
            $this->number($sheet, 'AK', $row, $this->toInt($road->service ?? 0));
            $row++;
        }

        $this->finishTotals($sheet, $first, count($roads));
        $sheet->getPageSetup()->setPrintArea('B1:AL' . ($first + max(count($roads), 1) + 1));
    }

    /** QR02 Pelan Senggaraan: the same roads, with the date each cycle was walked. */
    private function fillQr02(?Worksheet $sheet, array $roads, array $roadIndex, array $poles, array $meta): void
    {
        if ($sheet === null) {
            return;
        }
        $first = self::FIRST_ROW[self::SHEET_QR02];
        $this->makeRoom($sheet, $first, count($roads));

        $cycle = max(1, (int) ($meta['cycle'] ?? 1));
        $earlier = $this->earlierCycleDatesByRoad($poles, $meta['cycle_dates'] ?? []);
        // Pusingan 1 / 2 / 3 — the sheet has no column past the third cycle.
        $cycleColumns = [1 => 'AA', 2 => 'AB', 3 => 'AC'];

        $row = $first;
        foreach ($roads as $index => $road) {
            $key = $this->roadKey($road->road ?? null);
            $info = $roadIndex[$key] ?? [];

            $this->number($sheet, 'B', $row, $index + 1);
            $this->text($sheet, 'C', $row, $road->fp_name ?? null);
            $this->text($sheet, 'D', $row, $info['kawasan'] ?? null);
            $this->text($sheet, 'E', $row, $road->road ?? null);
            $this->text($sheet, 'G', $row, $road->section_from ?? null);
            $this->text($sheet, 'H', $row, $road->section_to ?? null);

            foreach ($cycleColumns as $number => $column) {
                if ($number === $cycle) {
                    $this->date($sheet, $column, $row, $info['first_date'] ?? null);
                } elseif ($number < $cycle) {
                    $this->date($sheet, $column, $row, $earlier[$key][$number] ?? null);
                }
            }
            $row++;
        }
        $this->formatDates($sheet, array_values($cycleColumns), $first, count($roads));
    }

    /** QR03 Kejanggalan: the defect report, one line per pole. */
    private function fillQr03(?Worksheet $sheet, array $poles, array $kawasanByPole, array $meta): void
    {
        if ($sheet === null) {
            return;
        }
        $first = self::FIRST_ROW[self::SHEET_QR03];
        $this->makeRoom($sheet, $first, count($poles));
        $repairDates = $meta['repair_dates'] ?? [];
        $hasRepairDate = false;

        $row = $first;
        foreach ($poles as $index => $pole) {
            $this->number($sheet, 'B', $row, $index + 1);
            $this->text($sheet, 'C', $row, $pole->fp_name ?? null);
            $this->date($sheet, 'D', $row, $pole->review_date ?? null);
            $this->text($sheet, 'E', $row, $kawasanByPole[$pole->id ?? null] ?? null);
            $this->text($sheet, 'F', $row, $pole->fp_road ?? null);
            $this->text($sheet, 'I', $row, $pole->section_from ?? null);
            $this->text($sheet, 'J', $row, $pole->section_to ?? null);
            $this->text($sheet, 'L', $row, $pole->fp_name ?? null);
            $this->text($sheet, 'Q', $row, $pole->tiang_no ?? null);

            $defects = $this->defects($pole);
            foreach (self::DEFECT_COLUMNS as $column => [$group, $key]) {
                if (!empty($defects[$group][$key])) {
                    $this->number($sheet, $column, $row, 1);
                }
            }

            $total = $this->toInt($pole->total_defects ?? 0);
            if ($total > 0) {
                $this->number($sheet, 'AM', $row, $total);
            }

            // Dilaksanakan: the pole's own repair date, else the latest of the
            // per-defect repair dates recorded against it.
            $done = $pole->repair_date ?? null;
            if (empty($done) && !empty($repairDates[$pole->id ?? null])) {
                $done = max(array_filter(array_map('strval', (array) $repairDates[$pole->id])) ?: [null]);
            }
            $this->date($sheet, 'AO', $row, $done);
            $hasRepairDate = $hasRepairDate || $this->dayKey($done) !== null;

            $this->text($sheet, 'AP', $row, $this->catitan($pole, $defects));
            $this->text($sheet, self::ID_COLUMN[self::SHEET_QR03], $row, $this->savrId($pole));
            $row++;
        }

        $this->formatDates($sheet, ['D', 'AO'], $first, count($poles));
        // The template leaves this column a few characters wide for a handwritten
        // tick; a printed date needs room or Excel shows ####.
        if ($hasRepairDate && $sheet->getColumnDimension('AO')->getWidth() < 11) {
            $sheet->getColumnDimension('AO')->setWidth(11);
        }
        $this->finishTotals($sheet, $first, count($poles));
        $sheet->getPageSetup()->setPrintArea('A1:AP' . ($first + max(count($poles), 1)));
    }

    /** RINGKASAN: how many poles were patrolled on each date. */
    private function fillSummary(?Worksheet $sheet, array $poles, array $kawasanByPole, array $meta): void
    {
        if ($sheet === null) {
            return;
        }

        $days = [];
        foreach ($poles as $pole) {
            $day = $this->dayKey($pole->review_date ?? null);
            if ($day === null) {
                continue;
            }
            $days[$day]['count'] = ($days[$day]['count'] ?? 0) + 1;
            $name = trim((string) ($kawasanByPole[$pole->id ?? null] ?? ''));
            if ($name !== '') {
                $days[$day]['kawasan'][$name] = true;
            }
        }
        ksort($days);

        $first = self::SUMMARY_FIRST_ROW;
        $extra = count($days) - self::SUMMARY_SLOTS;
        if ($extra > 0) {
            // Inserted inside the list, so the JUMLAH formula below widens with it.
            $lastSlot = $first + self::SUMMARY_SLOTS - 1;
            $sheet->insertNewRowBefore($lastSlot, $extra);
            for ($r = $lastSlot; $r < $lastSlot + $extra; $r++) {
                $sheet->mergeCells("C{$r}:G{$r}");
                $sheet->getRowDimension($r)->setRowHeight($sheet->getRowDimension($first)->getRowHeight());
            }
        }

        $row = $first;
        foreach ($days as $day => $entry) {
            $this->number($sheet, 'A', $row, $row - $first + 1);
            $this->date($sheet, 'B', $row, $day);
            $this->text($sheet, 'C', $row, implode(', ', array_keys($entry['kawasan'] ?? [])));
            $this->number($sheet, 'H', $row, $entry['count']);
            $row++;
        }
        $this->formatDates($sheet, ['B'], $first, count($days));

        $ba = (string) ($meta['ba'] ?? '');
        $this->text($sheet, 'A', 2, $ba);
        $this->text($sheet, 'C', 6, $meta['contractor'] ?? null);
        $this->text($sheet, 'C', 7, $ba);
    }

    /** The KAWASAN / TARIKH PEMERIKSAAN lines above the three printed sheets. */
    private function fillHeadings(Spreadsheet $spreadsheet, array $poles, array $kawasanByPole, array $meta): void
    {
        $names = [];
        foreach ($kawasanByPole as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        ksort($names);
        $ba = (string) ($meta['ba'] ?? '');
        $kawasan = $names ? implode(', ', array_keys($names)) : $ba;

        foreach ([self::SHEET_QR01 => 'F4', self::SHEET_QR02 => 'D4', self::SHEET_QR03 => 'E4'] as $name => $cell) {
            $sheet = $spreadsheet->getSheetByName($name);
            if ($sheet !== null) {
                $sheet->setCellValueExplicit($cell, $kawasan, DataType::TYPE_STRING);
            }
        }
        $main = $spreadsheet->getSheetByName(self::SHEET_MAIN);
        if ($main !== null) {
            $main->setCellValueExplicit('B4', 'KAWASAN : ' . $kawasan, DataType::TYPE_STRING);
        }

        // Inspection period: the filter's range when one was given, otherwise
        // the first and last patrol date actually in the file.
        $days = array_filter(array_map(fn ($pole) => $this->dayKey($pole->review_date ?? null), $poles));
        $from = $this->dayKey($meta['from_date'] ?? null) ?? ($days ? min($days) : null);
        $to = $this->dayKey($meta['to_date'] ?? null) ?? ($days ? max($days) : null);
        $period = implode(' - ', array_filter([
            $from ? date('d/m/Y', strtotime($from)) : null,
            $to ? date('d/m/Y', strtotime($to)) : null,
        ]));
        $qr03 = $spreadsheet->getSheetByName(self::SHEET_QR03);
        if ($qr03 !== null) {
            $qr03->setCellValueExplicit('B7', 'TARIKH PEMERIKSAAN : ' . $period, DataType::TYPE_STRING);
        }
    }

    // ─── Rows and totals ────────────────────────────────────────────────────

    /** Open `$count` formatted rows starting at `$first` (the template has one). */
    private function makeRoom(Worksheet $sheet, int $first, int $count): void
    {
        if ($count > 1) {
            // New rows take the formatting of the row above them.
            $sheet->insertNewRowBefore($first + 1, $count - 1);
            $height = $sheet->getRowDimension($first)->getRowHeight();
            if ($height > 0) {
                for ($row = $first + 1; $row < $first + $count; $row++) {
                    $sheet->getRowDimension($row)->setRowHeight($height);
                }
            }
        }
    }

    /**
     * Point the per-column totals under the data at the rows just written.
     *
     * The template's totals read `=SUM(X{first}:X{first})`. Inserting rows moves
     * them down but does not widen them, so they are rewritten here. The grand
     * totals on the line below add those cells up and follow on their own.
     */
    private function finishTotals(Worksheet $sheet, int $first, int $count): void
    {
        $last = $first + max($count, 1) - 1;
        $totalsRow = $last + 1;
        $highest = Coordinate::columnIndexFromString($sheet->getHighestColumn($totalsRow));

        for ($index = 1; $index <= $highest; $index++) {
            $column = Coordinate::stringFromColumnIndex($index);
            $cell = $sheet->getCell($column . $totalsRow, false);
            if ($cell === null) {
                continue;
            }
            $value = $cell->getValue();
            if (is_string($value) && preg_match('/^=SUM\(([A-Z]+)\d+:\1\d+\)$/', $value)) {
                $cell->setValueExplicit("=SUM({$column}{$first}:{$column}{$last})", DataType::TYPE_FORMULA);
            }
        }
    }

    // ─── Cell writers ───────────────────────────────────────────────────────

    /** Text is always written as text, so a note starting with "=" is not a formula. */
    private function text(Worksheet $sheet, string $column, int $row, $value): void
    {
        if ($value === null) {
            return;
        }
        $value = trim((string) $value);
        if ($value !== '') {
            $sheet->setCellValueExplicit($column . $row, $value, DataType::TYPE_STRING);
        }
    }

    private function number(Worksheet $sheet, string $column, int $row, $value): void
    {
        $sheet->setCellValueExplicit($column . $row, $value, DataType::TYPE_NUMERIC);
    }

    /** A count column that stays empty instead of showing 0. */
    private function positive(Worksheet $sheet, string $column, int $row, $value): void
    {
        $value = $this->toInt($value);
        if ($value > 0) {
            $this->number($sheet, $column, $row, $value);
        }
    }

    private function date(Worksheet $sheet, string $column, int $row, $value): void
    {
        $day = $this->dayKey($value);
        if ($day === null) {
            return;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $day));
        $sheet->setCellValueExplicit(
            $column . $row,
            ExcelDate::formattedPHPToExcel($y, $m, $d),
            DataType::TYPE_NUMERIC
        );
    }

    /**
     * Show the date columns as dates. Done once per column over the whole data
     * range — styling cell by cell is what makes a large export slow.
     */
    private function formatDates(Worksheet $sheet, array $columns, int $first, int $count): void
    {
        $last = $first + max($count, 1) - 1;
        foreach ($columns as $column) {
            $sheet->getStyle("{$column}{$first}:{$column}{$last}")
                ->getNumberFormat()
                ->setFormatCode(self::DATE_FORMAT);
        }
    }

    // ─── Taman / Kawasan ────────────────────────────────────────────────────

    /**
     * Words that open an estate name, and the ones that open a street. Used to
     * cut the estate out of a pencawang name — see `kawasanFromFpName`.
     *
     * DESA is deliberately not an estate word: on its own it is nearly always
     * part of a street ("JALAN DESA RIA 1"), and the estates that carry it are
     * caught by TAMAN anyway ("TAMAN DANAU DESA").
     */
    private const ESTATE_WORDS = 'TAMAN|TMN|KAMPUNG|KAMPONG|KG|KPG|BANDAR|BDR|PANGSAPURI|PPR|FLAT|SEKSYEN|SEKSEN|PERUMAHAN|PERINDUSTRIAN';
    private const STREET_WORDS = 'JALAN|JLN|JL|LORONG|LRG|PERSIARAN|PSN|LEBUH(?:RAYA)?|SIMPANG|LINGKUNGAN|LINKUNGAN';

    /** Pencawang / feeder pillar type, at the front of the name. */
    private const SUPPLY_PREFIX = '#^(P\s*[/.]?\s*E|PE|PPU|PMU|SSU|[SMLH]?FP|FP)\b[\s.:-]*#u';

    /**
     * Taman / Kawasan for each pole: [pole id => name].
     *
     * The survey has no field for the estate, so it is read out of the pencawang
     * name, which is where the client's own workbook has it — "P/E TAMAN DESA
     * JALAN DESA BAKTI" stands in Taman Desa, and a pencawang named after a
     * building ("P/E MASJID ABD RAHMAN") gives that building. A name that is only
     * a street carries no estate, and those poles fall back to `$supplied`, the
     * work package they stand in.
     */
    private function resolveKawasan(array $poles, $supplied): array
    {
        $supplied = is_array($supplied) ? $supplied : (array) $supplied;
        $names = [];
        $cache = [];
        foreach ($poles as $pole) {
            $id = $pole->id ?? null;
            if ($id === null) {
                continue;
            }
            $fpName = (string) ($pole->fp_name ?? '');
            if (!array_key_exists($fpName, $cache)) {
                // One pencawang feeds many poles; work each name out once.
                $cache[$fpName] = $this->kawasanFromFpName($fpName);
            }
            $name = $cache[$fpName] ?? ($supplied[$id] ?? null);
            if ($name !== null && $name !== '') {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /**
     * The estate inside one pencawang / feeder pillar name, or null when the
     * name holds only a street.
     *
     * Written upper case, and TMN / KG / BDR spelled out, so one estate does not
     * appear under two spellings on the sheet.
     */
    private function kawasanFromFpName(?string $name): ?string
    {
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', mb_strtoupper(trim((string) $name)));
        if ($text === '') {
            return null;
        }
        $text = trim(preg_replace(self::SUPPLY_PREFIX, '', $text, 1), ' .,-:');
        if ($text === '') {
            return null;
        }

        if (preg_match('/\b(?:' . self::ESTATE_WORDS . ')\b.*$/u', $text, $match, PREG_OFFSET_CAPTURE)) {
            // From the estate word to the end, stopping at a street that follows
            // it ("TAMAN SHANGHAI JALAN PISANG" is in Taman Shanghai).
            $part = substr($text, $match[0][1]);
            $part = preg_split('/\s*\b(?:' . self::STREET_WORDS . ')\b/u', $part)[0];
        } else {
            // No estate word: whatever stands before the street is the building
            // the pencawang is named after. A bare number is not a place.
            $part = preg_split('/\s*\b(?:' . self::STREET_WORDS . ')\b/u', $text)[0];
            $part = preg_replace('/^(?:NO\.?\s*)?[0-9][0-9\/.-]*\s*/u', '', $part, 1);
            if (mb_strlen(trim($part)) < 4) {
                return null;
            }
        }

        $part = trim(preg_replace('/\s+/', ' ', $part), ' .,-:');
        $part = preg_replace('/\b(?:TMN|TM)\b/u', 'TAMAN', $part);
        $part = preg_replace('/\b(?:KG|KPG|KAMPONG)\b/u', 'KAMPUNG', $part);
        $part = preg_replace('/\bBDR\b/u', 'BANDAR', $part);

        return $part === '' ? null : $part;
    }

    // ─── Value helpers ──────────────────────────────────────────────────────

    private function toList(iterable $rows): array
    {
        return is_array($rows) ? array_values($rows) : array_values(iterator_to_array($rows, false));
    }

    /** JSON column (string, array or object) as an array; anything else as []. */
    private function decode($value): array
    {
        if (is_string($value) && $value !== '') {
            $value = json_decode($value, true);
        }
        if (is_object($value)) {
            $value = (array) $value;
        }

        return is_array($value) ? $value : [];
    }

    private function toInt($value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return is_numeric($value) ? (int) $value : 0;
    }

    /** `YYYY-MM-DD` for anything that holds a date, null otherwise. */
    private function dayKey($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $time = strtotime((string) $value);

        return $time === false ? null : date('Y-m-d', $time);
    }

    /**
     * The record's id as the web app spells it ("SAVR-123"), so a line on the
     * sheet can be looked up in the SAVR table without translating anything.
     */
    private function savrId($pole): ?string
    {
        $id = $pole->id ?? null;

        return ($id === null || $id === '') ? null : 'SAVR-' . $id;
    }

    private function roadKey($road): string
    {
        return (string) $road;
    }

    private function sizeColumn($size): ?string
    {
        $size = rtrim(strtolower(trim((string) $size)), 'm ');
        if ($size === '') {
            return null;
        }

        return ['7.5' => 'M', '9' => 'N', '10' => 'O'][(string) (float) $size] ?? null;
    }

    private function typeColumn($type): ?string
    {
        $type = strtolower(trim((string) $type));
        foreach (['spun' => 'P', 'concrete' => 'Q', 'konkrit' => 'Q', 'iron' => 'R', 'besi' => 'R', 'wood' => 'S', 'kayu' => 'S'] as $needle => $column) {
            if ($type !== '' && strpos($type, $needle) !== false) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Talian Utama (M) / Serbis (S). The web form stores 's', 'm' or 's,m'; older
     * records hold 'main_line' / 'one'.
     */
    private function lineKind($connection): ?string
    {
        $connection = strtolower(trim((string) $connection));
        if ($connection === '') {
            return null;
        }
        if ($connection === 'main_line' || in_array('m', array_map('trim', explode(',', $connection)), true)) {
            return 'M';
        }

        return 'S';
    }

    private function isSingleService($connection): bool
    {
        $connection = strtolower(trim((string) $connection));

        return $connection === 'one' || in_array('s', array_map('trim', explode(',', $connection)), true);
    }

    /** Every defect group of the pole, decoded: [group => [key => value]]. */
    private function defects($pole): array
    {
        $defects = [];
        foreach (self::DEFECT_GROUPS as $group) {
            $defects[$group] = $this->decode($pole->{$group} ?? null);
        }
        // Current leakage also lives in its own Yes/No columns on older records.
        foreach (['tiang_defect', 'umbang_defect'] as $group) {
            if (($pole->{$group . '_current_leakage'} ?? null) === 'Yes') {
                $defects[$group]['current_leakage'] = true;
            }
        }

        return $defects;
    }

    /** The surveyor's own words: every "other" box that was filled in. */
    private function otherValues(array $defects): array
    {
        $values = [];
        foreach ($defects as $group) {
            $value = trim((string) ($group['other_value'] ?? ''));
            if ($value !== '' && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * QR03 Catitan: what the tick columns cannot show — defects with no column,
     * the "other" remarks, the hazard note and the record's remarks.
     */
    private function catitan($pole, array $defects): ?string
    {
        $parts = [];
        foreach (self::DEFECTS_WITHOUT_COLUMN as [$group, $key, $label]) {
            if (!empty($defects[$group][$key])) {
                $parts[] = $label;
            }
        }
        $parts = array_merge($parts, $this->otherValues($defects));
        foreach (['hazard_defect', 'remarks'] as $attribute) {
            $value = trim((string) ($pole->{$attribute} ?? ''));
            if ($value !== '' && !in_array($value, $parts, true)) {
                $parts[] = $value;
            }
        }

        return $parts ? implode(', ', $parts) : null;
    }

    /** MAIN REPORT "Catatan Segala Jenis Kejanggalan": every defect, in words. */
    private function defectNotes($pole): ?string
    {
        $defects = $this->defects($pole);
        $parts = [];
        foreach (self::DEFECT_COLUMNS as [$group, $key, $label]) {
            if (!empty($defects[$group][$key])) {
                $parts[] = $label;
            }
        }
        $rest = $this->catitan($pole, $defects);
        if ($rest !== null) {
            $parts[] = $rest;
        }

        return $parts ? implode(', ', $parts) : null;
    }

    /**
     * What the road sheets need from the poles: each road's Taman / Kawasan and
     * the first day it was patrolled in this cycle.
     */
    private function indexPolesByRoad(array $poles, array $kawasanByPole): array
    {
        $index = [];
        foreach ($poles as $pole) {
            $key = $this->roadKey($pole->fp_road ?? null);
            $name = trim((string) ($kawasanByPole[$pole->id ?? null] ?? ''));
            if ($name !== '') {
                $index[$key]['names'][$name] = true;
            }
            $day = $this->dayKey($pole->review_date ?? null);
            if ($day !== null && (!isset($index[$key]['first_date']) || $day < $index[$key]['first_date'])) {
                $index[$key]['first_date'] = $day;
            }
        }
        foreach ($index as $key => $entry) {
            $index[$key]['kawasan'] = implode(', ', array_keys($entry['names'] ?? []));
        }

        return $index;
    }

    /** [road => [cycle => first patrol date]] for the cycles before this one. */
    private function earlierCycleDatesByRoad(array $poles, $cycleDates): array
    {
        $byRoad = [];
        if (empty($cycleDates)) {
            return $byRoad;
        }
        foreach ($poles as $pole) {
            $geom = $pole->geom_id ?? null;
            if ($geom === null) {
                continue;
            }
            $key = $this->roadKey($pole->fp_road ?? null);
            foreach ([1, 2] as $cycle) {
                $day = $this->dayKey($cycleDates[$geom . '_' . $cycle] ?? null);
                if ($day !== null && (!isset($byRoad[$key][$cycle]) || $day < $byRoad[$key][$cycle])) {
                    $byRoad[$key][$cycle] = $day;
                }
            }
        }

        return $byRoad;
    }
}
