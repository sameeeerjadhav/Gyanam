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
    .as-head { text-align: center; border-bottom: 2px solid #111; padding-bottom: 8px; margin-bottom: 10px; }
    .as-brand { font-size: 22px; font-weight: 700; line-height: 1.25; }
    .as-title { font-size: 15px; font-weight: 700; margin: 4px 0 6px; }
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
        <div class="as-brand"><?= htmlspecialchars(attendanceSheetTitle('Gyanam India Educational Services')) ?></div>
        <div class="as-title"><?= htmlspecialchars(attendanceSheetTitle('Examination Attendance Sheet')) ?></div>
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
    <p class="as-hint">In the print dialog choose <b>Save as PDF</b> and turn off headers and footers.</p>
    <button type="button" onclick="window.close()">Close</button>
    <button type="button" class="primary" onclick="window.print()">Download PDF</button>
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
