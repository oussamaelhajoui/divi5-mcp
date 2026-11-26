<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\AuditResult;
use PHPUnit\Framework\TestCase;

final class AuditResultTest extends TestCase
{
    private function check(string $id, string $status): array
    {
        return ['id' => $id, 'group' => 'basics', 'status' => $status, 'message' => 'm', 'fix' => ''];
    }

    public function testScoreWeightsPassWarnFailAndIgnoresSkipped(): void
    {
        $this->assertSame(100, (new AuditResult([$this->check('single_h1', 'pass'), $this->check('word_count', 'pass')]))->score());
        $this->assertSame(0, (new AuditResult([$this->check('single_h1', 'fail')]))->score());
        $this->assertSame(50, (new AuditResult([$this->check('single_h1', 'warn')]))->score());
        $this->assertSame(100, (new AuditResult([$this->check('single_h1', 'pass'), $this->check('word_count', 'skipped')]))->score());
        $this->assertSame(0, (new AuditResult([]))->score());
        // 4 earned of 4 + 3 possible
        $this->assertSame(57, (new AuditResult([$this->check('single_h1', 'pass'), $this->check('word_count', 'fail')]))->score());
    }

    public function testSummaryListsFailuresAndToArrayNamesTheScoreHonestly(): void
    {
        $result = new AuditResult([$this->check('single_h1', 'fail'), $this->check('word_count', 'warn'), $this->check('image_count', 'pass'), $this->check('image_alt', 'skipped')]);
        $array = $result->toArray();

        $this->assertTrue($result->hasFailures());
        $this->assertSame(['pass' => 1, 'warn' => 1, 'fail' => 1, 'skipped' => 1], $array['counts']);
        $this->assertStringContainsString('Fix these first: single_h1', $array['summary']);
        $this->assertArrayHasKey('mcp_seo_score', $array);
        $this->assertArrayNotHasKey('score', $array);
        $this->assertCount(4, $array['checks']);
    }

    public function testNoKeyphraseCountsDependentsAsFailedForTheScore(): void
    {
        $checks = [$this->check('single_h1', 'pass'), $this->check('keyphrase_set', 'fail'), $this->check('keyphrase_in_title', 'skipped'), $this->check('keyphrase_density', 'skipped')];
        $withoutKeyphrase = (new AuditResult($checks))->score();
        // 4 earned of 4 + 4 + 3 + 2 possible
        $this->assertSame(31, $withoutKeyphrase);
        $this->assertSame('skipped', $checks[2]['status']);

        $wrong = (new AuditResult([$this->check('single_h1', 'pass'), $this->check('keyphrase_set', 'pass'), $this->check('keyphrase_in_title', 'fail'), $this->check('keyphrase_density', 'fail')]))->score();
        $this->assertLessThanOrEqual($wrong, $withoutKeyphrase);
    }

    public function testWithoutAioseoKeyphraseDependentsDoNotCountAsFailed(): void
    {
        $checks = [$this->check('single_h1', 'pass'), $this->check('keyphrase_set', 'fail'), $this->check('keyphrase_in_title', 'skipped')];

        $this->assertSame(50, (new AuditResult($checks, false))->score()); // 4 of 4 + 4
        $this->assertSame(36, (new AuditResult($checks, true))->score());  // 4 of 4 + 4 + 3
    }
}
