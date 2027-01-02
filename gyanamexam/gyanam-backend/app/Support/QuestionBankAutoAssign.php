<?php

namespace App\Support;

use App\Models\QuestionBank;
use App\Models\QuestionBankAssignment;

/**
 * Automatically assigns Question Banks to ATC centres whose synced active courses
 * match the bank's subject, while persistently respecting any ATC that an Admin
 * explicitly unselected (stored in storage/app/qb_exclusions.json).
 */
class QuestionBankAutoAssign
{
    private const EXCLUSIONS_FILE = 'qb_exclusions.json';

    /** @return list<string> */
    public static function excludedCentres(int $bankId): array
    {
        $all = self::readExclusions();
        $list = $all[(string) $bankId] ?? [];
        if (!is_array($list)) {
            return [];
        }
        return array_values(array_unique(array_filter(
            array_map(static fn ($c) => trim((string) $c), $list),
            static fn ($c) => $c !== ''
        )));
    }

    public static function isExcluded(int $bankId, string $centreId): bool
    {
        $needle = strtolower(trim($centreId));
        if ($needle === '') {
            return false;
        }
        foreach (self::excludedCentres($bankId) as $c) {
            if (strtolower($c) === $needle) {
                return true;
            }
        }
        return false;
    }

    /**
     * Update exclusions for a bank after Admin saves assignments.
     * - Added centres ($selected) are always un-excluded.
     * - Removed centres ($previous minus $selected) are added to exclusions.
     * - mode === 'all' clears all exclusions for this bank.
     *
     * @param list<string> $selected
     * @param list<string> $previous
     */
    public static function recordAssignmentChange(int $bankId, array $selected, array $previous, string $mode = 'specific'): void
    {
        self::mutateExclusions(static function (array &$all) use ($bankId, $selected, $previous, $mode): void {
            $key = (string) $bankId;
            if ($mode === 'all') {
                unset($all[$key]);
                return;
            }

            $selectedMap = [];
            foreach ($selected as $c) {
                $t = trim((string) $c);
                if ($t !== '') {
                    $selectedMap[strtolower($t)] = $t;
                }
            }

            $excludedMap = [];
            foreach (is_array($all[$key] ?? null) ? $all[$key] : [] as $c) {
                $t = trim((string) $c);
                if ($t !== '' && !isset($selectedMap[strtolower($t)])) {
                    $excludedMap[strtolower($t)] = $t;
                }
            }

            foreach ($previous as $c) {
                $t = trim((string) $c);
                if ($t !== '' && !isset($selectedMap[strtolower($t)])) {
                    $excludedMap[strtolower($t)] = $t;
                }
            }

            if ($excludedMap === []) {
                unset($all[$key]);
            } else {
                $all[$key] = array_values($excludedMap);
            }
        });
    }

    public static function forgetBank(int $bankId): void
    {
        self::mutateExclusions(static function (array &$all) use ($bankId): void {
            unset($all[(string) $bankId]);
        });
    }

    /**
     * Ensure one ATC centre has assignment rows for every Question Bank matching
     * its synced active courses (unless explicitly excluded by Admin).
     */
    public static function ensureForCentre(?string $centreId): int
    {
        $centreId = trim((string) $centreId);
        if ($centreId === '') {
            return 0;
        }
        $activeCourses = PortalAtcCentres::activeCourseNames($centreId);
        if ($activeCourses === null || $activeCourses === []) {
            return 0;
        }

        $banks = QuestionBank::query()->get(['id', 'subject']);
        if ($banks->isEmpty()) {
            return 0;
        }

        $existing = QuestionBankAssignment::query()
            ->where('centre_id', $centreId)
            ->pluck('question_bank_id')
            ->map(static fn ($id) => (int) $id)
            ->all();
        $existingSet = array_fill_keys($existing, true);

        $exclusions = self::readExclusions();
        $needleLower = strtolower($centreId);
        $added = 0;

        foreach ($banks as $bank) {
            $bankId = (int) $bank->id;
            if (isset($existingSet[$bankId])) {
                continue;
            }
            if (!PortalAtcCentres::centreAllowsSubject($centreId, $bank->subject)) {
                continue;
            }
            $bankExcl = $exclusions[(string) $bankId] ?? [];
            if (is_array($bankExcl) && in_array($needleLower, array_map('strtolower', array_map('strval', $bankExcl)), true)) {
                continue;
            }
            QuestionBankAssignment::firstOrCreate([
                'question_bank_id' => $bankId,
                'centre_id'        => $centreId,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * Ensure every synced ATC centre with active courses has assignments for all
     * matching Question Banks (respecting Admin opt-outs in qb_exclusions.json).
     */
    public static function syncAllFromCache(): int
    {
        $centres = PortalAtcCentres::all();
        if ($centres === []) {
            return 0;
        }
        $banks = QuestionBank::query()->get(['id', 'subject']);
        if ($banks->isEmpty()) {
            return 0;
        }

        $existingRows = QuestionBankAssignment::query()->get(['question_bank_id', 'centre_id']);
        $existingSet = [];
        foreach ($existingRows as $row) {
            $existingSet[((int) $row->question_bank_id) . '|' . strtolower(trim((string) $row->centre_id))] = true;
        }

        $exclusions = self::readExclusions();
        $exclSet = [];
        foreach ($exclusions as $bankKey => $codes) {
            if (!is_array($codes)) {
                continue;
            }
            foreach ($codes as $code) {
                $exclSet[((int) $bankKey) . '|' . strtolower(trim((string) $code))] = true;
            }
        }

        $added = 0;
        foreach ($centres as $c) {
            $code = trim((string) ($c['code'] ?? ''));
            if ($code === '' || !array_key_exists('active_courses', $c) || !is_array($c['active_courses']) || $c['active_courses'] === []) {
                continue;
            }
            $codeLower = strtolower($code);
            foreach ($banks as $bank) {
                $bankId = (int) $bank->id;
                $pair = $bankId . '|' . $codeLower;
                if (isset($existingSet[$pair]) || isset($exclSet[$pair])) {
                    continue;
                }
                if (!PortalAtcCentres::centreAllowsSubject($code, $bank->subject)) {
                    continue;
                }
                QuestionBankAssignment::firstOrCreate([
                    'question_bank_id' => $bankId,
                    'centre_id'        => $code,
                ]);
                $existingSet[$pair] = true;
                $added++;
            }
        }

        return $added;
    }

    /** @return array<string, list<string>> */
    private static function readExclusions(): array
    {
        $path = storage_path('app/' . self::EXCLUSIONS_FILE);
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    private static function mutateExclusions(callable $change): void
    {
        $path = storage_path('app/' . self::EXCLUSIONS_FILE);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $all = json_decode($raw ?: '', true);
            if (!is_array($all)) {
                $all = [];
            }
            $change($all);
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, json_encode($all, JSON_PRETTY_PRINT));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
