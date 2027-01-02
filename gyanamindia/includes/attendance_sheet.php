<?php
/**
 * Printable exam-day attendance sheet.
 * Columns: Sr. No., Student Name, Course, Roll No, Student Photo, Sign.
 */

function attendanceSheetTitle(string $text): string
{
    $collapsed = preg_replace('/\s+/u', ' ', trim($text));
    $text = is_string($collapsed) ? $collapsed : trim($text);
    if ($text === '' || $text === '—') {
        return $text;
    }
    if (function_exists('mb_convert_case') && function_exists('mb_strtolower')) {
        return mb_convert_case(mb_strtolower($text, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }
    return ucwords(strtolower($text));
}

function attendanceSheetSampleRows(string $institute): array
{
    $samples = [
        ['roll' => '6IIT28265', 'name' => 'Aarav Sharma',    'course' => 'CCCP (Certificate Course in C Programming)'],
        ['roll' => '6IIT28266', 'name' => 'Priya Kulkarni',  'course' => 'EXCEL PRO – Advanced Excel & Data Analytics'],
        ['roll' => 'GYANAM6',   'name' => 'Rohan Deshmukh',  'course' => 'Certificate Course in Financial Accounting'],
        ['roll' => '6AB28401',  'name' => 'Sneha Patil',     'course' => 'Abacus Level-1'],
        ['roll' => '6VM11022',  'name' => 'Omkar Joshi',     'course' => 'Vedic Mathematics Level-1'],
    ];
    $rows = [];
    foreach ($samples as $s) {
        $rows[] = [
            'name' => $s['name'],
            'course' => $s['course'],
            'roll' => $s['roll'],
            'photo' => '',
            'institute' => $institute,
        ];
    }
    return $rows;
}

function attendanceSheetCss(): string
{
    return <<<'CSS'
    @page { size: A4 portrait; margin: 0; }
    .as-sheet, .as-sheet * { box-sizing: border-box; }
    .as-sheet { margin: 0; background: #e5e7eb; color: #111; font-family: "Times New Roman", Times, serif; }
    .as-toolbar { position: sticky; top: 0; z-index: 2; display: flex; gap: .6rem; align-items: center; justify-content: flex-end; padding: .7rem 1rem; background: #fff; border-bottom: 1px solid #e5e7eb; }
    .as-toolbar button, .as-toolbar a { height: 36px; padding: 0 .9rem; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; font: 700 13px/36px Arial, sans-serif; text-decoration: none; color: #111; cursor: pointer; }
    .as-toolbar .primary { background: #1e3a8a; border-color: #1e3a8a; color: #fff; }
    .as-hint { margin: 0 auto 0 0; font: 500 12px/1.4 Arial, sans-serif; color: #4b5563; }
    .as-page { width: 210mm; min-height: 297mm; margin: 16px auto; background: #fff; padding: 12mm; box-shadow: 0 8px 28px rgba(0,0,0,.12); display: flex; flex-direction: column; }
    .as-head { display: grid; grid-template-columns: 76px 1fr 76px; align-items: center; gap: 12px; border-bottom: 2px solid #111; padding-bottom: 8px; margin-bottom: 10px; }
    .as-head-logo { width: 72px; height: auto; max-height: 68px; object-fit: contain; display: block; filter: grayscale(100%) contrast(1.15); -webkit-filter: grayscale(100%) contrast(1.15); }
    .as-head-center { text-align: center; }
    .as-brand { font-size: 22px; font-weight: 700; line-height: 1.25; }
    .as-title { font-size: 15px; font-weight: 700; margin: 4px 0 2px; }
    .as-meta-row { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; font-size: 13px; margin: 2px 0 10px; }
    .as-meta-row strong { font-weight: 700; }
    .as-meta-note { font-size: 12.5px; margin: 0 0 8px; }
    table.as-grid { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.as-grid th, table.as-grid td { border: 1px solid #111; vertical-align: middle; }
    table.as-grid th { font-size: 12px; font-weight: 700; text-transform: none; padding: 6px 6px; background: #f3f4f6; text-align: center; }
    table.as-grid td { padding: 6px 6px; font-size: 12.5px; word-break: break-word; }
    th.col-sr, td.sr { width: 7%; text-align: center; font-weight: 700; }
    th.col-name, td.name { width: 22%; font-weight: 700; text-align: left; }
    th.col-course, td.course { width: 21%; font-size: 11.5px; line-height: 1.3; text-align: left; }
    th.col-roll, td.roll { width: 16%; font-weight: 700; font-family: Arial, Helvetica, sans-serif; font-size: 12.5px; text-align: center; white-space: nowrap; letter-spacing: 0; }
    th.col-photo, td.photo { width: 14%; text-align: center; }
    td.photo img, .as-nophoto { width: 60px; height: 75px; object-fit: cover; border: 1px solid #111; display: inline-block; background: #f9fafb; }
    .as-nophoto { line-height: 75px; font: 11px Arial, sans-serif; color: #6b7280; }
    th.col-sign, td.sign { width: 20%; height: 92px; }
    .as-foot { display: flex; justify-content: space-between; margin-top: auto; padding-top: 18px; font-size: 13px; }
    .as-signline { margin-top: 36px; border-top: 1px solid #111; width: 180px; padding-top: 4px; text-align: center; }
    .as-empty { padding: 18px 8px; text-align: center; font-size: 14px; }
    .as-blank-roll { border-bottom: 1px solid #111; height: 22px; margin: 0 8px; }
    @media print {
        .as-sheet { background: #fff; }
        .as-toolbar { display: none !important; }
        .as-page { width: 210mm; min-height: 297mm; margin: 0; box-shadow: none; page-break-after: always; }
        .as-page:last-child { page-break-after: auto; }
        td.roll { white-space: nowrap; }
        table.as-grid tr { break-inside: avoid; page-break-inside: avoid; }
        table.as-grid thead { display: table-header-group; }
    }
CSS;
}

function renderAttendanceSheetPages(array $opts): void
{
    $dateLabel = (string)($opts['date_label'] ?? '');
    $institute = (string)($opts['institute'] ?? '');
    $code = (string)($opts['code'] ?? '');
    $rows = is_array($opts['rows'] ?? null) ? $opts['rows'] : [];
    $notice = trim((string)($opts['notice'] ?? ''));
    $count = count($rows);
    ?>
<div class="as-page">
    <div class="as-head">
        <div>
            <img src="../assets/giit_logo.png" alt="GIIT" class="as-head-logo">
        </div>
        <div class="as-head-center">
            <div class="as-brand"><?= htmlspecialchars(attendanceSheetTitle('Gyanam India Educational Services')) ?></div>
            <div class="as-title"><?= htmlspecialchars(attendanceSheetTitle('Examination Attendance Sheet')) ?></div>
        </div>
        <div aria-hidden="true"></div>
    </div>
    <div class="as-meta-row">
        <div><strong>Date:</strong> <?= htmlspecialchars(attendanceSheetTitle($dateLabel)) ?></div>
        <div style="text-align:right"><strong>Institute:</strong> <?= htmlspecialchars($institute !== '' ? attendanceSheetTitle($institute) : '—') ?><?= $code !== '' ? ' (' . htmlspecialchars($code) . ')' : '' ?></div>
    </div>
    <?php if ($notice !== ''): ?>
    <div class="as-meta-note"><strong>Note:</strong> <?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>
    <table class="as-grid">
        <thead>
            <tr>
                <th class="col-sr">Sr. No.</th>
                <th class="col-name">Student Name</th>
                <th class="col-course">Course</th>
                <th class="col-roll">Roll No</th>
                <th class="col-photo">Student Photo</th>
                <th class="col-sign">Sign</th>
            </tr>
        </thead>
        <tbody>
        <?php if ($rows === []): ?>
            <tr><td colspan="6" class="as-empty"><?= htmlspecialchars($notice !== '' ? $notice : 'No students for this day.') ?></td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $idx => $row): ?>
            <tr>
                <td class="sr"><?= (int)$idx + 1 ?></td>
                <td class="name"><?= htmlspecialchars(trim((string)($row['name'] ?? '')) !== '' ? attendanceSheetTitle((string)$row['name']) : '—') ?></td>
                <td class="course"><?= htmlspecialchars(trim((string)($row['course'] ?? '')) !== '' ? (string)$row['course'] : '—') ?></td>
                <td class="roll"><?= htmlspecialchars((string)($row['roll'] ?? '—')) ?></td>
                <td class="photo">
                    <?php if (!empty($row['photo'])): ?>
                        <img src="<?= htmlspecialchars((string)$row['photo']) ?>" alt="">
                    <?php else: ?>
                        <span class="as-nophoto">Photo</span>
                    <?php endif; ?>
                </td>
                <td class="sign"></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="as-foot">
        <div>Total Present: ________ &nbsp;&nbsp; Total Absent: ________</div>
        <div class="as-signline">Invigilator Signature</div>
    </div>
</div>
    <?php
}

function renderAttendanceSheetDocument(array $opts): void
{
    $dateLabel = (string)($opts['date_label'] ?? '');
    $autoPrint = !empty($opts['print']);
    $showToolbar = !empty($opts['toolbar']);
    $downloadUrl = trim((string)($opts['download_url'] ?? ''));
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/../includes/favicon.php'; ?>

<meta charset="UTF-8">
<title>Attendance Sheet — <?= htmlspecialchars($dateLabel) ?></title>
<style>
<?= attendanceSheetCss() ?>
</style>
</head>
<body class="as-sheet">
<?php if ($showToolbar): ?>
<div class="as-toolbar">
    <p class="as-hint">Click <b>Print</b> to print or <b>Download PDF</b> to save directly.</p>
    <button type="button" onclick="window.close()">Close</button>
    <?php if ($downloadUrl !== ''): ?>
    <a class="primary" href="<?= htmlspecialchars($downloadUrl) ?>">Download PDF</a>
    <?php else: ?>
    <button type="button" class="primary" onclick="window.print()">Download PDF</button>
    <?php endif; ?>
    <button type="button" onclick="window.print()">Print</button>
</div>
<?php endif; ?>
<?php renderAttendanceSheetPages($opts); ?>
<?php if ($autoPrint): ?>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });</script>
<?php endif; ?>
</body>
</html>
    <?php
}

function attendanceSheetPdfText(string $s): string
{
    $s = str_replace(
        ["\xE2\x80\x93", "\xE2\x80\x94", "\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\xA6", "\xC2\xA0"],
        ['-', '-', "'", "'", '"', '"', '...', ' '],
        $s
    );
    $s = preg_replace('/\s+/u', ' ', trim($s));
    if (!is_string($s)) {
        $s = '';
    }
    if (function_exists('iconv')) {
        $out = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
        if ($out !== false) {
            return $out;
        }
    }
    return utf8_decode($s);
}

function attendanceSheetBwLogoFile(string $srcPath): ?array
{
    if (!is_file($srcPath)) {
        return null;
    }
    if (function_exists('imagecreatefrompng') && function_exists('imagecreatetruecolor') && function_exists('imagefilter')) {
        $hash = @md5_file($srcPath) ?: 'logo';
        $bwPath = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gyanam_giit_bw_' . $hash . '.png';
        if (is_file($bwPath) && filesize($bwPath) > 0) {
            return ['path' => $bwPath, 'type' => 'PNG'];
        }
        $src = @imagecreatefrompng($srcPath);
        if ($src) {
            $w = imagesx($src);
            $h = imagesy($src);
            $canvas = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagealphablending($canvas, true);
            imagecopy($canvas, $src, 0, 0, 0, 0, $w, $h);
            imagefilter($canvas, IMG_FILTER_GRAYSCALE);
            imagefilter($canvas, IMG_FILTER_CONTRAST, -12);
            $ok = @imagepng($canvas, $bwPath);
            imagedestroy($src);
            imagedestroy($canvas);
            if ($ok && is_file($bwPath)) {
                return ['path' => $bwPath, 'type' => 'PNG'];
            }
        }
    }
    return ['path' => $srcPath, 'type' => 'PNG'];
}

function attendanceSheetPdfPhoto(string $relPath, array &$tmpFiles): ?array
{
    $rel = trim($relPath);
    if ($rel === '') {
        return null;
    }
    $clean = ltrim(str_replace(['../', '..\\', '\\'], ['', '', '/'], $rel), '/');
    $baseDir = realpath(__DIR__ . '/..');
    $full = realpath(__DIR__ . '/../' . $clean);
    if (!$baseDir || !$full || strpos($full, $baseDir) !== 0 || !is_file($full)) {
        return null;
    }
    $info = @getimagesize($full);
    if (!$info || empty($info[0]) || empty($info[1])) {
        return null;
    }
    $type = $info[2];
    if ($type === IMAGETYPE_JPEG) {
        return ['path' => $full, 'type' => 'JPG', 'w' => (int)$info[0], 'h' => (int)$info[1]];
    }
    if ($type === IMAGETYPE_PNG) {
        return ['path' => $full, 'type' => 'PNG', 'w' => (int)$info[0], 'h' => (int)$info[1]];
    }
    if ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp') && function_exists('imagejpeg')) {
        $im = @imagecreatefromwebp($full);
        if ($im) {
            $tmp = tempnam(sys_get_temp_dir(), 'asph_');
            $jpg = $tmp . '.jpg';
            @rename($tmp, $jpg);
            $canvas = imagecreatetruecolor((int)$info[0], (int)$info[1]);
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);
            imagecopy($canvas, $im, 0, 0, 0, 0, (int)$info[0], (int)$info[1]);
            $ok = @imagejpeg($canvas, $jpg, 88);
            imagedestroy($im);
            imagedestroy($canvas);
            if ($ok && is_file($jpg)) {
                $tmpFiles[] = $jpg;
                return ['path' => $jpg, 'type' => 'JPG', 'w' => (int)$info[0], 'h' => (int)$info[1]];
            }
        }
    }
    return null;
}

/**
 * Stream a downloadable A4 portrait PDF of the attendance sheet via FPDF.
 */
function renderAttendanceSheetPdf(array $opts): void
{
    $fpdfPath = __DIR__ . '/../assets/fpdi/fpdf/fpdf.php';
    if (!is_file($fpdfPath)) {
        renderAttendanceSheetDocument(array_merge($opts, ['print' => true, 'toolbar' => true]));
        return;
    }
    require_once $fpdfPath;

    if (!class_exists('GyanamAttendancePdf')) {
        class GyanamAttendancePdf extends FPDF
        {
            public array $sheetMeta = [];
            public ?array $logoInfo = null;
            public array $colWidths = [13, 41, 39, 30, 26, 37]; // sum = 186mm
            public array $colHeaders = ['Sr. No.', 'Student Name', 'Course', 'Roll No', 'Student Photo', 'Sign'];

            public function Header(): void
            {
                $x = 12;
                $y = 11;
                if ($this->logoInfo && is_file($this->logoInfo['path'])) {
                    @$this->Image($this->logoInfo['path'], $x, $y - 1, 18, 0, $this->logoInfo['type']);
                }
                $this->SetXY($x + 20, $y);
                $this->SetFont('Times', 'B', 17);
                $this->SetTextColor(17, 17, 17);
                $this->Cell(146, 8, attendanceSheetPdfText(attendanceSheetTitle('Gyanam India Educational Services')), 0, 1, 'C');
                $this->SetX($x + 20);
                $this->SetFont('Times', 'B', 12);
                $this->Cell(146, 6, attendanceSheetPdfText(attendanceSheetTitle('Examination Attendance Sheet')), 0, 1, 'C');

                $lineY = $y + 18;
                $this->SetDrawColor(17, 17, 17);
                $this->SetLineWidth(0.5);
                $this->Line($x, $lineY, $x + 186, $lineY);
                $this->SetLineWidth(0.2);

                // Date left, Institute right on the same line
                $this->SetXY($x, $lineY + 2.5);
                $this->SetFont('Times', 'B', 10);
                $dateStr = 'Date: ' . attendanceSheetTitle((string)($this->sheetMeta['date_label'] ?? ''));
                $instLabel = trim((string)($this->sheetMeta['institute'] ?? ''));
                $codeStr = trim((string)($this->sheetMeta['code'] ?? ''));
                $instText = 'Institute: ' . ($instLabel !== '' ? attendanceSheetTitle($instLabel) : '-') . ($codeStr !== '' ? ' (' . $codeStr . ')' : '');
                $this->Cell(93, 6, attendanceSheetPdfText($dateStr), 0, 0, 'L');
                $this->Cell(93, 6, attendanceSheetPdfText($instText), 0, 1, 'R');

                $this->drawTableHeader($lineY + 10.5);
            }

            public function drawTableHeader(float $y): void
            {
                $x = 12;
                $this->SetXY($x, $y);
                $this->SetFillColor(243, 244, 246);
                $this->SetDrawColor(17, 17, 17);
                $this->SetFont('Times', 'B', 9.5);
                foreach ($this->colHeaders as $i => $h) {
                    $this->Cell($this->colWidths[$i], 8.5, attendanceSheetPdfText($h), 1, 0, 'C', true);
                }
                $this->Ln();
            }

            public function Footer(): void
            {
                $this->SetY(-26);
                $this->SetFont('Times', '', 10);
                $this->SetTextColor(17, 17, 17);
                $this->Cell(120, 6, 'Total Present: ____________     Total Absent: ____________', 0, 0, 'L');
                $xLine = 148;
                $yLine = $this->GetY() + 5;
                $this->SetDrawColor(17, 17, 17);
                $this->Line($xLine, $yLine, $xLine + 50, $yLine);
                $this->SetXY($xLine, $yLine + 1);
                $this->Cell(50, 5, 'Invigilator Signature', 0, 0, 'C');
            }

            public function nbLines(float $w, string $txt): int
            {
                $cw = $this->CurrentFont['cw'];
                if ($w == 0) {
                    $w = $this->w - $this->rMargin - $this->x;
                }
                $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
                $s = str_replace("\r", '', $txt);
                $nb = strlen($s);
                if ($nb > 0 && $s[$nb - 1] === "\n") {
                    $nb--;
                }
                $sep = -1;
                $i = 0;
                $j = 0;
                $l = 0;
                $nl = 1;
                while ($i < $nb) {
                    $c = $s[$i];
                    if ($c === "\n") {
                        $i++;
                        $sep = -1;
                        $j = $i;
                        $l = 0;
                        $nl++;
                        continue;
                    }
                    if ($c === ' ') {
                        $sep = $i;
                    }
                    $l += $cw[$c] ?? 500;
                    if ($l > $wmax) {
                        if ($sep === -1) {
                            if ($i === $j) {
                                $i++;
                            }
                        } else {
                            $i = $sep + 1;
                        }
                        $sep = -1;
                        $j = $i;
                        $l = 0;
                        $nl++;
                    } else {
                        $i++;
                    }
                }
                return $nl;
            }
        }
    }

    $tmpFiles = [];
    $dateSlug = preg_replace('/[^0-9-]/', '', (string)($opts['date_slug'] ?? ''));
    if ($dateSlug === '') {
        $ts = strtotime((string)($opts['date_label'] ?? ''));
        $dateSlug = $ts ? date('Y-m-d', $ts) : date('Y-m-d');
    }

    $pdf = new GyanamAttendancePdf('P', 'mm', 'A4');
    $pdf->SetMargins(12, 11, 12);
    $pdf->SetAutoPageBreak(true, 30);
    $pdf->sheetMeta = [
        'date_label' => (string)($opts['date_label'] ?? ''),
        'institute' => (string)($opts['institute'] ?? ''),
        'code' => (string)($opts['code'] ?? ''),
    ];
    $pdf->logoInfo = attendanceSheetBwLogoFile(__DIR__ . '/../assets/giit_logo.png');
    $pdf->SetTitle('Attendance Sheet - ' . $dateSlug);
    $pdf->AddPage();

    $rows = is_array($opts['rows'] ?? null) ? $opts['rows'] : [];
    $notice = trim((string)($opts['notice'] ?? ''));
    $w = $pdf->colWidths;

    if ($rows === []) {
        $pdf->SetFont('Times', '', 11);
        $pdf->Cell(array_sum($w), 14, attendanceSheetPdfText($notice !== '' ? $notice : 'No students for this day.'), 1, 1, 'C');
    } else {
        $minRowH = 26.0;
        $lineH = 4.6;
        foreach ($rows as $idx => $row) {
            $srTxt = (string)((int)$idx + 1);
            $nameRaw = trim((string)($row['name'] ?? ''));
            $nameTxt = attendanceSheetPdfText($nameRaw !== '' ? attendanceSheetTitle($nameRaw) : '-');
            $courseRaw = trim((string)($row['course'] ?? ''));
            $courseTxt = attendanceSheetPdfText($courseRaw !== '' ? $courseRaw : '-');
            $rollTxt = attendanceSheetPdfText(trim((string)($row['roll'] ?? '-')));

            $pdf->SetFont('Times', 'B', 9.5);
            $nameLines = $pdf->nbLines($w[1] - 2, $nameTxt);
            $pdf->SetFont('Times', '', 8.5);
            $courseLines = $pdf->nbLines($w[2] - 2, $courseTxt);
            $textH = max($nameLines * $lineH, $courseLines * 4.1) + 4;
            $rowH = max($minRowH, $textH);

            if ($pdf->GetY() + $rowH > $pdf->GetPageHeight() - 30) {
                $pdf->AddPage();
            }

            $x = 12;
            $y = $pdf->GetY();
            $pdf->SetDrawColor(17, 17, 17);
            $pdf->SetLineWidth(0.2);

            // Outer borders for all 6 columns
            $cx = $x;
            foreach ($w as $cw) {
                $pdf->Rect($cx, $y, $cw, $rowH);
                $cx += $cw;
            }

            // Sr. No.
            $pdf->SetFont('Times', 'B', 10);
            $pdf->SetXY($x, $y + ($rowH - 5) / 2);
            $pdf->Cell($w[0], 5, $srTxt, 0, 0, 'C');

            // Student Name (vertically centered)
            $pdf->SetFont('Times', 'B', 9.5);
            $nameBlockH = $nameLines * $lineH;
            $pdf->SetXY($x + $w[0] + 1, $y + ($rowH - $nameBlockH) / 2);
            $pdf->MultiCell($w[1] - 2, $lineH, $nameTxt, 0, 'L');

            // Course (vertically centered)
            $pdf->SetFont('Times', '', 8.5);
            $courseBlockH = $courseLines * 4.1;
            $pdf->SetXY($x + $w[0] + $w[1] + 1, $y + ($rowH - $courseBlockH) / 2);
            $pdf->MultiCell($w[2] - 2, 4.1, $courseTxt, 0, 'L');

            // Roll No
            $pdf->SetFont('Helvetica', 'B', 9.2);
            $pdf->SetXY($x + $w[0] + $w[1] + $w[2], $y + ($rowH - 5) / 2);
            $pdf->Cell($w[3], 5, $rollTxt, 0, 0, 'C');

            // Student Photo (max 17mm x 21mm centered)
            $phCellX = $x + $w[0] + $w[1] + $w[2] + $w[3];
            $maxPW = 17.0;
            $maxPH = 21.0;
            $phInfo = attendanceSheetPdfPhoto((string)($row['photo'] ?? ''), $tmpFiles);
            if ($phInfo) {
                $ratio = min($maxPW / $phInfo['w'], $maxPH / $phInfo['h']);
                $dw = $phInfo['w'] * $ratio;
                $dh = $phInfo['h'] * $ratio;
                $px = $phCellX + ($w[4] - $dw) / 2;
                $py = $y + ($rowH - $dh) / 2;
                @$pdf->Image($phInfo['path'], $px, $py, $dw, $dh, $phInfo['type']);
                $pdf->Rect($px, $py, $dw, $dh);
            } else {
                $px = $phCellX + ($w[4] - $maxPW) / 2;
                $py = $y + ($rowH - $maxPH) / 2;
                $pdf->SetFillColor(249, 250, 251);
                $pdf->Rect($px, $py, $maxPW, $maxPH, 'DF');
                $pdf->SetFont('Helvetica', '', 7.5);
                $pdf->SetTextColor(107, 114, 128);
                $pdf->SetXY($px, $py + ($maxPH - 4) / 2);
                $pdf->Cell($maxPW, 4, 'Photo', 0, 0, 'C');
                $pdf->SetTextColor(17, 17, 17);
            }

            // Sign cell left intentionally blank
            $pdf->SetY($y + $rowH);
        }
    }

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $filename = 'Attendance_Sheet_' . $dateSlug . '.pdf';
    $pdf->Output('D', $filename);

    foreach ($tmpFiles as $tf) {
        @unlink($tf);
    }
}
