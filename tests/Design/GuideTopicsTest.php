<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\GuideTopics;
use PHPUnit\Framework\TestCase;

final class GuideTopicsTest extends TestCase
{
    private function sections(): array
    {
        return [
            ['id' => 'core_1', 'title' => '1. Workflow', 'order' => 100, 'text' => "x\n"],
            ['id' => 'images', 'title' => '10. Images', 'order' => 1000, 'text' => "- Rules.\n", 'core' => true],
            ['id' => 'site_settings', 'title' => '', 'order' => 1210, 'text' => "- Site identity and menus (tools a, b). Second sentence.\n- More.\n"],
            ['id' => 'cache', 'title' => 'Cache', 'order' => 1200, 'text' => "- get_cache_status lists layers.\n"],
            ['id' => 'theme_builder', 'title' => '12b. Theme Builder (headers and footers)', 'order' => 1250, 'text' => "- The default template is site-wide.\n"],
        ];
    }

    public function testSplitTakesCoreIdsAndCoreFlag(): void
    {
        [$core, $topics] = GuideTopics::split($this->sections());
        $this->assertSame(['core_1', 'images'], array_column($core, 'id'));
        $this->assertSame(['site_settings', 'cache', 'theme_builder'], array_column($topics, 'id'));
    }

    public function testTopicIdsAndTitles(): void
    {
        [, $topics] = GuideTopics::split($this->sections());
        $this->assertSame(['cache', 'site_identity', 'theme_builder'], array_keys(GuideTopics::index($topics)));
        $this->assertSame('Site identity', GuideTopics::title($topics[0]));
        $this->assertSame('Theme Builder (headers and footers)', GuideTopics::title($topics[2]));
    }

    public function testListTextHasInstructionAndOneLinePerTopic(): void
    {
        [, $topics] = GuideTopics::split($this->sections());
        $text = GuideTopics::listText($topics);
        $this->assertStringContainsString('Before using the tools of a topic, call get_authoring_guide with that topic.', $text);
        $this->assertStringContainsString("- site_identity: Site identity - Site identity and menus (tools a, b).\n", $text);
        $this->assertStringContainsString("- cache: Cache - get_cache_status lists layers.\n", $text);
        $this->assertStringNotContainsString('Second sentence', $text);
    }

    public function testListTextShortensSummariesToFitABudget(): void
    {
        [, $topics] = GuideTopics::split($this->sections());
        $full = GuideTopics::listText($topics);
        $this->assertSame($full, GuideTopics::listText($topics, strlen($full)), 'a budget that fits changes nothing');

        $tight = GuideTopics::listText($topics, strlen($full) - 1);
        $this->assertLessThan(strlen($full), strlen($tight));
        foreach (['- cache: Cache', '- site_identity: Site identity', '- theme_builder: Theme Builder (headers and footers)'] as $line) {
            $this->assertStringContainsString($line, $tight, 'ids and titles always stay');
        }

        $bare = GuideTopics::listText($topics, 1);
        $this->assertStringContainsString("- cache: Cache\n", $bare, 'with no room at all the summaries are left out');
        $this->assertStringContainsString('Before using the tools of a topic', $bare);
    }

    public function testFirstSentenceIsCapped(): void
    {
        $s = GuideTopics::firstSentence('- ' . str_repeat('word ', 100));
        $this->assertLessThanOrEqual(GuideTopics::FIRST_SENTENCE_MAX, mb_strlen($s));
        $this->assertStringEndsWith('...', $s);
        $cut = GuideTopics::firstSentence('get_cache_status lists the cache layers found (SiteGround Speed Optimizer, Divi static CSS, a CDN) and purges them.');
        $this->assertSame('get_cache_status lists the cache layers found (SiteGround Speed...', $cut, 'cut at a whole word');
    }

    public function testAnswerIsCaseInsensitiveAndHandlesAllAndUnknown(): void
    {
        [, $topics] = GuideTopics::split($this->sections());
        $one = GuideTopics::answer($topics, ' Cache ');
        $this->assertStringContainsString('get_cache_status', $one);
        $this->assertStringNotContainsString('site-wide', $one);
        $all = GuideTopics::answer($topics, 'ALL');
        $this->assertStringContainsString('get_cache_status', $all);
        $this->assertStringContainsString('site-wide', $all);
        $this->assertNull(GuideTopics::answer($topics, 'nope'));
        $this->assertSame(['cache', 'site_identity', 'theme_builder', 'all'], GuideTopics::validIds($topics));
    }
}
