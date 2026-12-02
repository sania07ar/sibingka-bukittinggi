<?php

namespace App\Http\Controllers\Concerns\TabelOpd;

/**
 * Trait untuk membangun struktur table_html lengkap (thead dan tbody) langsung dari baris Excel.
 */
trait BuildsExcelTableHtml
{
    /**
     * Memformat teks header sel tabel (misal memisahkan teks dwibahasa dengan slash / atau baris baru)
     */
    protected function formatHeaderCellText(string $val): string
    {
        $val = trim($val);
        if ($val === '') {
            return '';
        }
        if (str_contains($val, '/')) {
            $parts = explode('/', $val, 2);
            return '<div>' . htmlspecialchars(trim($parts[0])) . '</div><div class="italic font-normal text-[11px] sm:text-xs">' . htmlspecialchars(trim($parts[1])) . '</div>';
        }
        if (str_contains($val, "\n")) {
            $parts = preg_split('/\r?\n/', $val, 2);
            if (count($parts) === 2 && trim($parts[1]) !== '') {
                return '<div>' . htmlspecialchars(trim($parts[0])) . '</div><div class="italic font-normal text-[11px] sm:text-xs">' . htmlspecialchars(trim($parts[1])) . '</div>';
            }
        }
        return '<div>' . htmlspecialchars($val) . '</div>';
    }

    /**
     * Membangun struktur table_html lengkap (thead dan tbody) langsung dari baris Excel,
     * dengan dukungan penuh terhadap sel tergabung vertikal/horizontal (rowspan & colspan),
     * gaya bold/indentasi, dan tema warna standar tabel BPS SiBingka.
     */
    public function buildTableHtmlFromExcelRows(array $excelRows, string $tableCode = '', int $year = 2025, array $merges = [], array $cellStyles = []): string
    {
        // Khusus Tabel 8.1.4 (Banyak & Panjang Jembatan): Gunakan builder terstruktur multi-tahun
        // agar tidak timbul 'Kolom 2', penomoran (2)(2) ganda, atau pemecahan merged cell
        if ($tableCode === '8.1.4') {
            $custom814 = $this->buildTabel814HtmlFromExcelRows($excelRows, $year);
            if (!empty($custom814)) {
                return $custom814;
            }
        }

        // Khusus Tabel 2.2.5 (Keputusan DPRD): Gunakan builder terstruktur 22 baris & 5 tahun
        // agar tidak timbul duplikasi/dobel tabel, penomoran -1, atau kurung pada header
        if ($tableCode === '2.2.5') {
            $custom225 = $this->buildTabel225HtmlFromExcelRows($excelRows, $year);
            if (!empty($custom225)) {
                return $custom225;
            }
        }

        // Bangun peta merge origin & covered cells dari daftar merge PhpSpreadsheet (indeks 0-based)
        $mergeOrigin = [];
        $mergeCovered = [];
        foreach ($merges as $m) {
            $sr = (int) ($m['startRow'] ?? 0);
            $sc = (int) ($m['startCol'] ?? 0);
            $er = (int) ($m['endRow'] ?? $sr);
            $ec = (int) ($m['endCol'] ?? $sc);
            if ($er < $sr || $ec < $sc) continue;

            $mergeOrigin[$sr][$sc] = ['endRow' => $er, 'endCol' => $ec];
            for ($mr = $sr; $mr <= $er; $mr++) {
                for ($mc = $sc; $mc <= $ec; $mc++) {
                    if ($mr === $sr && $mc === $sc) continue;
                    $mergeCovered[$mr][$mc] = ['originRow' => $sr, 'originCol' => $sc];
                }
            }
        }

        // 1. Temukan baris penomoran (1), (2), (3)... atau -1, -2, -3... atau 1, 2, 3...
        $numRowIdx = null;
        $minPhysicalCol = 0;
        $hasExplicitNumRow = false;

        foreach ($excelRows as $rIdx => $row) {
            if (!is_array($row)) continue;
            foreach ($row as $cIdx => $c) {
                $cStr = trim((string)$c);
                if ($cStr === '(1)' || $cStr === '-1' || (preg_match('/^\(1\)/', $cStr) && (in_array('(2)', array_map('trim', $row)) || in_array('-2', array_map('trim', $row))))) {
                    $numRowIdx = $rIdx;
                    $minPhysicalCol = $cIdx;
                    $hasExplicitNumRow = true;
                    break 2;
                }
            }
        }

        // Fallback pencarian baris penomoran jika penomoran berupa angka polos 1, 2, 3...
        if ($numRowIdx === null) {
            foreach ($excelRows as $rIdx => $row) {
                if (!is_array($row)) continue;
                $numericSequences = 0;
                $firstSeqCol = null;
                foreach ($row as $cIdx => $c) {
                    $cStr = trim((string)$c);
                    if ($cStr === '1' || $cStr === '01') {
                        $firstSeqCol = $cIdx;
                    }
                    if (is_numeric($cStr) && (int)$cStr >= 1 && (int)$cStr <= 20) {
                        $numericSequences++;
                    }
                }
                if ($numericSequences >= 2 && $firstSeqCol !== null) {
                    $numRowIdx = $rIdx;
                    $minPhysicalCol = $firstSeqCol;
                    $hasExplicitNumRow = true;
                    break;
                }
            }
        }

        // 2. Tentukan indeks baris header (thead) dan data (tbody)
        $headerStartRow = 0;
        $headerEndRow = 0;

        if ($hasExplicitNumRow && $numRowIdx !== null) {
            $headerEndRow = $numRowIdx;
            $dataStartRow = $numRowIdx + 1;

            // Scan mundur dari atas baris nomor kolom untuk menemukan awal header tabel yang sebenarnya
            $headerStartRow = $numRowIdx;
            $foundHeaderContent = false;
            for ($r = $numRowIdx - 1; $r >= 0; $r--) {
                $row = $excelRows[$r] ?? [];
                $nonEmpty = array_filter($row, fn($x) => trim((string)$x) !== '');
                $firstVal = trim((string)(reset($nonEmpty) ?: ''));

                $hasMergeCover = false;
                if (isset($mergeCovered[$r])) {
                    foreach ($mergeCovered[$r] as $mc => $covInfo) {
                        if ($mc >= $minPhysicalCol && $covInfo['originRow'] < $r) {
                            $hasMergeCover = true;
                            break;
                        }
                    }
                }

                if (preg_match('/^(Tabel|Table|Sumber|Source|Catatan|Note)\b/i', $firstVal)) {
                    break;
                }
                if ($foundHeaderContent && empty($nonEmpty) && !$hasMergeCover) {
                    break;
                }
                if (!empty($nonEmpty) || $hasMergeCover) {
                    $headerStartRow = $r;
                    $foundHeaderContent = true;
                }
            }
        } else {
            // Jika tidak ada baris (1), (2), ambil baris teratas yang berisi teks kolom
            $headerStartRow = 0;
            for ($r = 0; $r < min(count($excelRows), 15); $r++) {
                $row = $excelRows[$r] ?? [];
                $nonEmpty = array_filter($row, fn($x) => trim((string)$x) !== '');
                $firstVal = trim((string)(reset($nonEmpty) ?: ''));
                if (preg_match('/^(Tabel|Table|Sumber|Source|Catatan|Note)\b/i', $firstVal)) {
                    continue;
                }
                if (count($nonEmpty) >= 2) {
                    $headerStartRow = $r;
                    $headerEndRow = $r;
                    // Perluas headerEndRow jika baris ini punya merge vertikal ke bawah
                    if (isset($mergeOrigin[$r])) {
                        foreach ($mergeOrigin[$r] as $mc => $mInfo) {
                            if ($mc >= $minPhysicalCol && $mInfo['endRow'] > $headerEndRow) {
                                $headerEndRow = $mInfo['endRow'];
                            }
                        }
                    }
                    $dataStartRow = $headerEndRow + 1;
                    break;
                }
            }
            if (!isset($dataStartRow)) {
                $dataStartRow = 1;
                $headerStartRow = 0;
                $headerEndRow = 0;
            }
        }

        // 3. Tentukan batas akhir data (sebelum Sumber / Catatan / tabel berikutnya)
        $dataEndRow = count($excelRows) - 1;
        $seenData = 0;
        for ($r = $dataStartRow; $r < count($excelRows); $r++) {
            $row = $excelRows[$r] ?? [];
            if (!is_array($row)) continue;
            $rowNonEmpty = array_filter($row, fn($x) => trim((string)$x) !== '');
            if (empty($rowNonEmpty)) continue;
            $firstNonEmpty = trim((string)reset($rowNonEmpty));
            if (preg_match('/^(Sumber|Source|Catatan|Note|Keterangan)\b/i', $firstNonEmpty)) {
                $dataEndRow = $r - 1;
                break;
            }
            if ($seenData >= 3 && (preg_match('/^(Tabel|Table)\s*\d+/i', $firstNonEmpty) || preg_match('/^(Jenis Keputusan|Type Of Decision)/i', $firstNonEmpty))) {
                $dataEndRow = $r - 1;
                break;
            }
            $seenData++;
        }

        // 4. Tentukan batas kolom fisik maksimum dari header, data, dan merge cells di dalam tabel
        $maxPhysicalCol = $minPhysicalCol;
        for ($r = $headerStartRow; $r <= $dataEndRow; $r++) {
            $row = $excelRows[$r] ?? [];
            if (!is_array($row)) continue;
            foreach ($row as $cIdx => $val) {
                if ($cIdx >= $minPhysicalCol && trim((string)$val) !== '') {
                    if ($cIdx > $maxPhysicalCol) $maxPhysicalCol = $cIdx;
                }
            }
            if (isset($mergeOrigin[$r])) {
                foreach ($mergeOrigin[$r] as $sc => $mInfo) {
                    if ($sc >= $minPhysicalCol && trim((string)($excelRows[$r][$sc] ?? '')) !== '') {
                        if ($mInfo['endCol'] > $maxPhysicalCol) {
                            $maxPhysicalCol = $mInfo['endCol'];
                        }
                    }
                }
            }
        }

        $numCols = max(1, ($maxPhysicalCol - $minPhysicalCol + 1));

        // Deteksi apakah blok header memakai merge cell dari Excel
        $hasAnyHeaderMerge = false;
        for ($r = $headerStartRow; $r <= $headerEndRow; $r++) {
            for ($c = $minPhysicalCol; $c <= $maxPhysicalCol; $c++) {
                if (isset($mergeOrigin[$r][$c]) || isset($mergeCovered[$r][$c])) {
                    $hasAnyHeaderMerge = true;
                    break 2;
                }
            }
        }

        // 5. Bangun THEAD secara dinamis dengan dukungan penuh rowspan & colspan
        $theadHtml = '';
        for ($r = $headerStartRow; $r <= $headerEndRow; $r++) {
            $row = $excelRows[$r] ?? [];
            $hasRowVal = false;
            $hasRowCover = false;
            for ($c = $minPhysicalCol; $c <= $maxPhysicalCol; $c++) {
                if (trim((string)($row[$c] ?? '')) !== '') $hasRowVal = true;
                if (isset($mergeCovered[$r][$c])) $hasRowCover = true;
            }
            if (!$hasRowVal && !$hasRowCover) {
                continue;
            }

            // Cek apakah baris ini baris penomoran (1), (2), (3)...
            $isNumberingRow = ($hasExplicitNumRow && $r === $numRowIdx);
            if (!$isNumberingRow) {
                $numCount = 0;
                $nonEmptyCount = 0;
                for ($c = $minPhysicalCol; $c <= $maxPhysicalCol; $c++) {
                    $cellVal = trim((string)($row[$c] ?? ''));
                    if ($cellVal !== '') {
                        $nonEmptyCount++;
                        if (preg_match('/^\(?\-?\d+\)?$/', $cellVal)) $numCount++;
                    }
                }
                if ($nonEmptyCount > 0 && $numCount >= max(1, floor($numCols * 0.5)) && $numCount === $nonEmptyCount) {
                    $isNumberingRow = true;
                }
            }

            if ($isNumberingRow) {
                $theadHtml .= '<tr class="bg-[#fed7aa] text-slate-900 text-center font-bold text-xs">';
            } else {
                $theadHtml .= '<tr class="bg-[#f95a00] text-white text-center font-bold">';
            }

            $c = $minPhysicalCol;
            while ($c <= $maxPhysicalCol) {
                if (isset($mergeCovered[$r][$c])) {
                    $c++;
                    continue;
                }

                $val = trim((string)($row[$c] ?? ''));
                $colspan = 1;
                $rowspan = 1;

                if (isset($mergeOrigin[$r][$c])) {
                    $colspan = max(1, min($mergeOrigin[$r][$c]['endCol'], $maxPhysicalCol) - $c + 1);
                    $rowspan = max(1, min($mergeOrigin[$r][$c]['endRow'], $headerEndRow) - $r + 1);
                } elseif (!$hasAnyHeaderMerge && !$isNumberingRow && $val !== '') {
                    while ($c + $colspan <= $maxPhysicalCol && trim((string)($row[$c + $colspan] ?? '')) === '' && !isset($mergeCovered[$r][$c + $colspan])) {
                        $colspan++;
                    }
                }

                $colspanAttr = ($colspan > 1) ? " colspan=\"{$colspan}\"" : '';
                $rowspanAttr = ($rowspan > 1) ? " rowspan=\"{$rowspan}\"" : '';

                if ($isNumberingRow) {
                    $formattedVal = $val !== '' ? '(' . ltrim(trim($val, '() -'), '0') . ')' : '';
                    if ($formattedVal === '()') {
                        $formattedVal = '(' . ($c - $minPhysicalCol + 1) . ')';
                    }
                    $theadHtml .= "<th class=\"py-1 px-3 border border-slate-700 text-center font-bold text-xs\"{$colspanAttr}{$rowspanAttr}>{$formattedVal}</th>";
                } else {
                    $formattedCell = ($val !== '') ? $this->formatHeaderCellText($val) : '';
                    $theadHtml .= "<th class=\"py-3 px-4 font-bold border border-slate-700 text-center align-middle\"{$colspanAttr}{$rowspanAttr}>{$formattedCell}</th>";
                }

                $c += $colspan;
            }

            $theadHtml .= "</tr>\n";
        }

        if ($theadHtml === '') {
            $theadHtml .= '<tr class="bg-[#f95a00] text-white text-center font-bold">';
            for ($c = 1; $c <= $numCols; $c++) {
                $label = ($c === 1) ? '<div>Rincian</div><div class="italic font-normal text-[11px] sm:text-xs">Details</div>' : "<div>Kolom {$c}</div>";
                $theadHtml .= "<th class=\"py-3 px-4 font-bold border border-slate-700 text-center align-middle\">{$label}</th>";
            }
            $theadHtml .= "</tr>\n";
        }

        // 6. Bangun TBODY dari baris data Excel dengan dukungan merge cells & style BPS resmi
        $tbodyHtml = '';
        $dataRowsCount = 0;

        for ($r = $dataStartRow; $r <= $dataEndRow; $r++) {
            $row = $excelRows[$r] ?? [];
            if (!is_array($row)) continue;

            $hasRowVal = false;
            $hasRowCover = false;
            $firstVisibleVal = '';
            for ($c = $minPhysicalCol; $c <= $maxPhysicalCol; $c++) {
                $v = trim((string)($row[$c] ?? ''));
                if ($v !== '') {
                    $hasRowVal = true;
                    if ($firstVisibleVal === '') $firstVisibleVal = $v;
                }
                if (isset($mergeCovered[$r][$c])) $hasRowCover = true;
            }
            if (!$hasRowVal && !$hasRowCover) {
                continue;
            }

            // Identifikasi apakah baris ini baris Jumlah / Total
            $isTotalRow = (bool)preg_match('/^(Jumlah|Total|Rata-rata|Average|Bukittinggi)\b/i', $firstVisibleVal);

            $trClass = $isTotalRow
                ? 'bg-[#fed7aa] font-bold text-slate-900 border-t border-slate-700'
                : 'hover:bg-amber-100/60 transition-colors bg-[#fef9c3] text-slate-900 font-medium';

            $tbodyHtml .= "<tr class=\"{$trClass}\">";

            $c = $minPhysicalCol;
            while ($c <= $maxPhysicalCol) {
                if (isset($mergeCovered[$r][$c])) {
                    $c++;
                    continue;
                }

                $colspan = 1;
                $rowspan = 1;
                if (isset($mergeOrigin[$r][$c])) {
                    $colspan = max(1, min($mergeOrigin[$r][$c]['endCol'], $maxPhysicalCol) - $c + 1);
                    $rowspan = max(1, min($mergeOrigin[$r][$c]['endRow'], $dataEndRow) - $r + 1);
                }

                $colspanAttr = ($colspan > 1) ? " colspan=\"{$colspan}\"" : '';
                $rowspanAttr = ($rowspan > 1) ? " rowspan=\"{$rowspan}\"" : '';

                $rawCellVal = trim((string)($row[$c] ?? ''));
                $cellVal = $this->cleanExcelDateSerials($rawCellVal);
                $cStyle = $cellStyles[$r][$c] ?? [];
                $isBold = $isTotalRow || !empty($cStyle['bold']);
                $indent = (int)($cStyle['indent'] ?? 0);

                $inlineStyleAttr = '';
                if ($c === $minPhysicalCol) {
                    $weightCls = $isBold ? 'font-bold' : 'font-medium';
                    $tdClasses = "py-2.5 px-4 border border-slate-700 text-left align-middle {$weightCls}";
                    if ($indent > 0) {
                        $padRem = 1.0 + (min($indent, 6) * 0.85);
                        $inlineStyleAttr = " style=\"padding-left: {$padRem}rem;\"";
                    }
                    $displayVal = ($cellVal === '' || $cellVal === null) ? '-' : htmlspecialchars($cellVal);
                } else {
                    $isDash = ($cellVal === '' || $cellVal === null || $cellVal === '-' || $cellVal === '–' || $cellVal === '—');
                    $isNum = !$isDash && (bool)preg_match('/^-?[\d\.,\s]+%?$/', $cellVal);
                    $alignCls = $isDash ? 'text-center' : ($isNum ? 'text-right' : 'text-center');
                    $weightCls = $isBold ? 'font-bold' : 'font-medium';
                    $tdClasses = "py-2.5 px-4 border border-slate-700 align-middle {$alignCls} {$weightCls}";
                    $displayVal = $isDash ? '<span class="text-slate-400 font-normal">-</span>' : htmlspecialchars($cellVal);
                }

                $tbodyHtml .= "<td class=\"{$tdClasses}\"{$colspanAttr}{$rowspanAttr}{$inlineStyleAttr}>{$displayVal}</td>";
                $c += $colspan;
            }

            $tbodyHtml .= "</tr>\n";
            $dataRowsCount++;
        }

        // Jika tidak ada data yang masuk, buat 1 baris placeholder strip
        if ($dataRowsCount === 0) {
            $tbodyHtml .= "<tr>";
            for ($c = 0; $c < $numCols; $c++) {
                $align = ($c === 0) ? 'text-left font-medium' : 'text-center';
                $tbodyHtml .= "<td class=\"py-2.5 px-4 border border-slate-700 {$align}\">-</td>";
            }
            $tbodyHtml .= "</tr>\n";
        }

        return "<thead>\n{$theadHtml}</thead>\n<tbody class=\"bg-[#fef9c3] text-slate-900 font-medium\">\n{$tbodyHtml}</tbody>";
    }

    /**
     * Membangun HTML khusus untuk Tabel 8.1.4 yang memiliki struktur multi-tahun (Kecamatan + Jumlah per Tahun)
     * Mencegah timbulnya 'Kolom 2', penomoran (2)(2) ganda, atau baris bertumpuk.
     */
    protected function buildTabel814HtmlFromExcelRows(array $excelRows, int $year = 2025): ?string
    {
        $gp_u = '-'; $gp_p = '-';
        $mks_u = '-'; $mks_p = '-';
        $abt_u = '-'; $abt_p = '-';
        
        $yearsData = [
            2025 => ['u' => '-', 'p' => '-'],
            2024 => ['u' => '-', 'p' => '-'],
            2023 => ['u' => '-', 'p' => '-'],
            2022 => ['u' => '-', 'p' => '-'],
            2021 => ['u' => '-', 'p' => '-'],
        ];

        foreach ($excelRows as $row) {
            if (!is_array($row)) continue;
            $rowStr = implode(' ', array_map('strval', $row));
            
            if (stripos($rowStr, 'Guguk Panjang') !== false) {
                $nums = $this->extractTrailingNumbersFromRow($row);
                if (isset($nums[0])) $gp_u = $nums[0];
                if (isset($nums[1])) $gp_p = $nums[1];
            } elseif (stripos($rowStr, 'Mandiangin') !== false) {
                $nums = $this->extractTrailingNumbersFromRow($row);
                if (isset($nums[0])) $mks_u = $nums[0];
                if (isset($nums[1])) $mks_p = $nums[1];
            } elseif (stripos($rowStr, 'Aur Birugo') !== false) {
                $nums = $this->extractTrailingNumbersFromRow($row);
                if (isset($nums[0])) $abt_u = $nums[0];
                if (isset($nums[1])) $abt_p = $nums[1];
            } else {
                foreach ([2025, 2024, 2023, 2022, 2021, 2026, 2027, 2028, 2029, 2030] as $y) {
                    if (preg_match('/\b' . $y . '\b/', $rowStr)) {
                        $nums = $this->extractTrailingNumbersFromRow($row, (string)$y);
                        if (isset($nums[0])) $yearsData[$y]['u'] = $nums[0];
                        if (isset($nums[1])) $yearsData[$y]['p'] = $nums[1];
                        break;
                    }
                }
            }
        }

        $p = [2025, 2024, 2023, 2022, 2021];
        if ($year >= 2026) {
            $p = range($year, $year - 4);
        }

        $jumlahRowsHtml = '';
        foreach ($p as $idx => $y) {
            $uVal = $yearsData[$y]['u'] ?? '-';
            $pVal = $yearsData[$y]['p'] ?? '-';
            $fontSemibold = ($idx === 0) ? 'font-semibold' : '';

            $jumlahRowsHtml .= '<tr>';
            if ($idx === 0) {
                $spanCount = count($p);
                $jumlahRowsHtml .= "<td class=\"py-2.5 px-4 font-bold border border-slate-700 text-center align-middle bg-amber-50/70\" rowspan=\"{$spanCount}\">
                    <div>Jumlah</div>
                    <div class=\"italic font-normal text-xs text-slate-600\">Total</div>
                </td>";
            }
            $jumlahRowsHtml .= "<td class=\"py-2 px-3 font-bold border border-slate-700 text-center\">{$y}</td>
                <td class=\"py-2 px-3 text-center border border-slate-700 {$fontSemibold}\">{$uVal}</td>
                <td class=\"py-2 px-3 text-center border border-slate-700 {$fontSemibold}\">{$pVal}</td>
            </tr>\n";
        }

        return "<thead>
    <tr class=\"bg-[#f95a00] text-white text-center font-bold\">
        <th class=\"py-3 px-4 font-bold border border-slate-700 w-[50%]\" colspan=\"2\" rowspan=\"2\">
            <div>Kecamatan</div>
            <div class=\"italic font-normal text-[11px] sm:text-xs\">District</div>
        </th>
        <th class=\"py-2.5 px-4 font-bold border border-slate-700 text-center w-[50%]\" colspan=\"2\">
            <div>Jembatan</div>
            <div class=\"italic font-normal text-[11px] sm:text-xs\">Bridge</div>
        </th>
    </tr>
    <tr class=\"bg-[#f95a00] text-white text-center font-bold\">
        <th class=\"py-2 px-3 font-bold border border-slate-700 w-[25%]\">
            <div>Banyaknya</div>
            <div class=\"italic font-normal text-[11px] sm:text-xs\">Number</div>
        </th>
        <th class=\"py-2 px-3 font-bold border border-slate-700 w-[25%]\">
            <div>Panjang</div>
            <div class=\"italic font-normal text-[11px] sm:text-xs\">Length</div>
        </th>
    </tr>
    <tr class=\"bg-[#fed7aa] text-slate-900 text-center font-bold text-xs\">
        <th class=\"py-1 px-3 border border-slate-700 text-center\" colspan=\"2\">(1)</th>
        <th class=\"py-1 px-3 border border-slate-700 text-center\">(2)</th>
        <th class=\"py-1 px-3 border border-slate-700 text-center\">(3)</th>
    </tr>
</thead>
<tbody class=\"bg-[#fef9c3] text-slate-900 font-medium\">
    <tr>
        <td class=\"py-2.5 px-4 font-semibold border border-slate-700 text-left\" colspan=\"2\">01. GUGUK PANJANG</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$gp_u}</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$gp_p}</td>
    </tr>
    <tr>
        <td class=\"py-2.5 px-4 font-semibold border border-slate-700 text-left\" colspan=\"2\">02. MANDIANGIN KOTO SELAYAN</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$mks_u}</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$mks_p}</td>
    </tr>
    <tr>
        <td class=\"py-2.5 px-4 font-semibold border border-slate-700 text-left\" colspan=\"2\">03. AUR BIRUGO TIGO BALEH</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$abt_u}</td>
        <td class=\"py-2.5 px-4 text-center border border-slate-700\">{$abt_p}</td>
    </tr>
    {$jumlahRowsHtml}
</tbody>";
    }

    /**
     * Ekstrak angka-angka numerik dari baris Excel
     */
    protected function extractTrailingNumbersFromRow(array $row, ?string $skipValue = null): array
    {
        $numbers = [];
        $foundSkip = false;
        
        foreach ($row as $cell) {
            $val = trim((string)$cell);
            if ($val === '') continue;
            
            if ($skipValue !== null && !$foundSkip && $val === $skipValue) {
                $foundSkip = true;
                continue;
            }

            $val = $this->cleanExcelDateSerials($val);
            $cleanNum = str_replace(['.', ',', ' '], '', $val);
            if (is_numeric($cleanNum) || $val === '-' || $val === '–') {
                $numbers[] = $val;
            }
        }

        if (count($numbers) > 2) {
            $numbers = array_slice($numbers, -2);
        }

        return $numbers;
    }

    /**
     * Membangun HTML khusus untuk Tabel 2.2.5 (Keputusan DPRD)
     * Mencegah timbulnya tabel ganda/dobel vertikal, -1, atau tanda kurung pada header.
     */
    protected function buildTabel225HtmlFromExcelRows(array $excelRows, int $year = 2025): ?string
    {
        $p = ($year >= 2026) ? range($year - 4, $year) : [2021, 2022, 2023, 2024, 2025];
        
        $rowDefs = [
            'peraturan_daerah' => ['label' => '01. Peraturan daerah', 'match' => 'Peraturan daerah'],
            'keputusan_dprd' => ['label' => '02. Keputusan DPRD', 'match' => 'Keputusan DPRD'],
            'keputusan_pimpinan' => ['label' => '03. Keputusan Pimpinan', 'match' => 'Keputusan Pimpinan'],
            'pernyataan' => ['label' => '04. Pernyataan', 'match' => 'Pernyataan'],
            'pernyataan_pendapat' => ['label' => '05. Pernyataan Pendapat', 'match' => 'Pernyataan Pendapat'],
            'resolusi' => ['label' => '06. Resolusi', 'match' => 'Resolusi'],
            'dengar_pendapat' => ['label' => '07. Dengar Pendapat dengan Pemerintah', 'match' => 'Dengar Pendapat'],
            'paripurna_terbuka' => ['label' => '08. Rapat Paripurna Terbuka', 'match' => 'Paripurna Terbuka'],
            'paripurna_istimewa' => ['label' => '09. Rapat Paripurna Istimewa', 'match' => 'Paripurna Istimewa'],
            'panitia_musyawarah' => ['label' => '10. Rapat Panitia Musyawarah', 'match' => 'Panitia Musyawarah'],
            'badan_kehormatan' => ['label' => '11. Rapat Badan Kehormatan', 'match' => 'Badan Kehormatan'],
            'badan_anggaran' => ['label' => '12. Rapat Panitia / Badan Anggaran', 'match' => 'Badan Anggaran'],
            'panitia_khusus' => ['label' => '13. Rapat Panitia Khusus', 'match' => 'Panitia Khusus'],
            'gabungan_komisi' => ['label' => '14. Rapat Gabungan Komisi', 'match' => 'Gabungan Komisi'],
            'rapat_komisi' => ['label' => '15. Rapat Komisi', 'match' => 'Rapat Komisi'],
            'turun_lapangan' => ['label' => '16. Turun ke Lapangan ke Kelurahan', 'match' => 'Turun ke Lapangan'],
            'keluar_daerah' => ['label' => '17. Keluar Daerah', 'match' => 'Keluar Daerah'],
            'rapat_kerja' => ['label' => '18. Rapat Kerja', 'match' => 'Rapat Kerja'],
            'penyampaian_aspirasi' => ['label' => '19. Penyampaian Aspirasi', 'match' => 'Penyampaian Aspirasi'],
            'study_banding' => ['label' => '20. Study Banding', 'match' => 'Study Banding'],
            'reses' => ['label' => '21. Reses', 'match' => 'Reses'],
            'kunker_komisi' => ['label' => '22. Kunker Komisi', 'match' => 'Kunker Komisi'],
        ];

        $matchedValues = [];
        foreach ($rowDefs as $k => $d) {
            $matchedValues[$k] = array_fill_keys($p, '-');
        }

        foreach ($excelRows as $row) {
            if (!is_array($row)) continue;
            
            foreach ($rowDefs as $k => $d) {
                // Cari kolom mana yang memuat teks kategori ini
                $labelCol = null;
                foreach ($row as $cIdx => $cell) {
                    if (stripos((string)$cell, $d['match']) !== false) {
                        $labelCol = $cIdx;
                        break;
                    }
                }

                if ($labelCol !== null) {
                    // Ambil nilai dari kolom-kolom setelah labelCol secara berurutan
                    $nums = [];
                    for ($c = $labelCol + 1; $c < count($row); $c++) {
                        $rawVal = trim((string)($row[$c] ?? ''));
                        if ($rawVal === '') {
                            $nums[] = '-';
                        } else {
                            $cleanVal = $this->cleanExcelDateSerials($rawVal);
                            $cleanVal = trim((string)$cleanVal);
                            $nums[] = ($cleanVal === '' || $cleanVal === '–') ? '-' : $cleanVal;
                        }
                    }

                    if (count($nums) >= count($p)) {
                        foreach ($p as $idx => $y) {
                            $val = $nums[$idx] ?? '-';
                            if ($val === '' || $val === '–') $val = '-';
                            $matchedValues[$k][$y] = $val;
                        }
                    }
                    break;
                }
            }
        }

        $yearsHeaders = '';
        $numHeaders = '';
        foreach ($p as $idx => $y) {
            $yearsHeaders .= "<th class=\"py-3 px-4 border border-slate-700 text-center font-bold bg-[#f95a00] text-white\">{$y}</th>";
            $numHeaders .= "<th class=\"py-1 px-3 border border-slate-700 text-center font-bold text-xs bg-[#fed7aa] text-slate-900\">(" . ($idx + 2) . ")</th>";
        }

        $tbodyHtml = '';
        foreach ($rowDefs as $k => $d) {
            $tbodyHtml .= "<tr>\n<td class=\"py-2.5 px-4 font-semibold border border-slate-700 text-left\">{$d['label']}</td>\n";
            foreach ($p as $y) {
                $val = $matchedValues[$k][$y] ?? '-';
                $tbodyHtml .= "<td class=\"py-2 px-3 text-center border border-slate-700\">{$val}</td>\n";
            }
            $tbodyHtml .= "</tr>\n";
        }

        return "<thead>
    <tr class=\"bg-[#f95a00] text-white text-center font-bold\">
        <th class=\"py-3 px-4 font-bold border border-slate-700 text-left align-middle min-w-[280px]\">
            <div>Jenis Keputusan</div>
            <div class=\"italic font-normal text-[11px] sm:text-xs\">Type Of Decision</div>
        </th>
        {$yearsHeaders}
    </tr>
    <tr class=\"bg-[#fed7aa] text-slate-900 text-center font-bold text-xs\">
        <th class=\"py-1 px-3 border border-slate-700 text-center\">(1)</th>
        {$numHeaders}
    </tr>
</thead>
<tbody class=\"bg-[#fef9c3] text-slate-900 font-medium\">
{$tbodyHtml}
</tbody>";
    }
}
