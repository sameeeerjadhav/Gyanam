<?php

namespace Tests\Unit;

use App\Support\CentreExamAccess;
use Tests\TestCase;

class CentreExamAccessTest extends TestCase
{
    private string $accessFile;
    private ?string $originalContents = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accessFile = storage_path('app/centre_exam_access.json');
        $this->originalContents = is_file($this->accessFile)
            ? (string) file_get_contents($this->accessFile)
            : null;
        if (is_file($this->accessFile)) {
            @unlink($this->accessFile);
        }
    }

    protected function tearDown(): void
    {
        if ($this->originalContents === null) {
            if (is_file($this->accessFile)) {
                @unlink($this->accessFile);
            }
        } else {
            file_put_contents($this->accessFile, $this->originalContents);
        }
        parent::tearDown();
    }

    public function test_open_clamps_hours_between_1_and_12(): void
    {
        $low = CentreExamAccess::open('QA_CENTRE_LOW', 1, 0);
        $this->assertTrue($low['open']);
        $lowDiff = (strtotime($low['expires_at']) - strtotime($low['opened_at'])) / 3600;
        $this->assertEqualsWithDelta(1, $lowDiff, 0.05);

        $high = CentreExamAccess::open('QA_CENTRE_HIGH', 1, 25);
        $this->assertTrue($high['open']);
        $highDiff = (strtotime($high['expires_at']) - strtotime($high['opened_at'])) / 3600;
        $this->assertEqualsWithDelta(12, $highDiff, 0.05);

        $exact12 = CentreExamAccess::open('QA_CENTRE_12', 1, 12);
        $diff12 = (strtotime($exact12['expires_at']) - strtotime($exact12['opened_at'])) / 3600;
        $this->assertEqualsWithDelta(12, $diff12, 0.05);

        $exact3 = CentreExamAccess::open('QA_CENTRE_3', 1, 3);
        $diff3 = (strtotime($exact3['expires_at']) - strtotime($exact3['opened_at'])) / 3600;
        $this->assertEqualsWithDelta(3, $diff3, 0.05);
    }

    public function test_open_many_clamps_hours_to_12_and_closes_cleanly(): void
    {
        $opened = CentreExamAccess::openMany(['QA_A', 'QA_B', 'QA_A', ''], 9, 99);
        $this->assertSame(2, $opened);
        $this->assertTrue(CentreExamAccess::isOpen('QA_A'));
        $this->assertTrue(CentreExamAccess::isOpen('QA_B'));

        $status = CentreExamAccess::status('QA_A');
        $diff = (strtotime($status['expires_at']) - strtotime($status['opened_at'])) / 3600;
        $this->assertEqualsWithDelta(12, $diff, 0.05);

        $closed = CentreExamAccess::closeMany(['QA_A', 'QA_B']);
        $this->assertSame(2, $closed);
        $this->assertFalse(CentreExamAccess::isOpen('QA_A'));
        $this->assertFalse(CentreExamAccess::isOpen('QA_B'));
    }

    public function test_student_scope_allows_only_selected_students(): void
    {
        CentreExamAccess::open('QA_SCOPE', 1, 2, 'students', [101, 202, 101]);
        $this->assertTrue(CentreExamAccess::allowsStudent('QA_SCOPE', 101));
        $this->assertTrue(CentreExamAccess::allowsStudent('QA_SCOPE', 202));
        $this->assertFalse(CentreExamAccess::allowsStudent('QA_SCOPE', 303));

        $status = CentreExamAccess::status('QA_SCOPE');
        $this->assertSame('students', $status['scope']);
        $this->assertSame([101, 202], $status['student_ids']);
    }

    public function test_all_scope_allows_any_student_until_closed(): void
    {
        CentreExamAccess::open('QA_ALL', 1, 4, 'all');
        $this->assertTrue(CentreExamAccess::allowsStudent('QA_ALL', 999));
        CentreExamAccess::close('QA_ALL');
        $this->assertFalse(CentreExamAccess::isOpen('QA_ALL'));
        $this->assertFalse(CentreExamAccess::allowsStudent('QA_ALL', 999));
    }

    public function test_expired_window_reports_closed(): void
    {
        file_put_contents($this->accessFile, json_encode([
            'QA_EXPIRED' => [
                'opened_at' => now()->subHours(5)->toIso8601String(),
                'expires_at' => now()->subMinute()->toIso8601String(),
                'opened_by' => 1,
                'hours' => 3,
                'scope' => 'all',
            ],
        ]));
        $this->assertFalse(CentreExamAccess::isOpen('QA_EXPIRED'));
        $this->assertFalse(CentreExamAccess::allowsStudent('QA_EXPIRED', 1));
        $this->assertNull(CentreExamAccess::status('QA_EXPIRED')['expires_at']);
    }
}
