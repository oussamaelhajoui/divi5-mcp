<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\GroupInfo;
use Divi5Mcp\Admin\GroupToggle;
use Divi5Mcp\Tools\Providers;
use PHPUnit\Framework\TestCase;

final class GroupInfoTest extends TestCase
{
    public function testEveryGroupOfTheProvidersHasALabelAndADescription(): void
    {
        foreach (array_keys(Providers::mergedGroups(Providers::all())) as $group) {
            $this->assertArrayHasKey($group, GroupInfo::INFO, 'add "' . $group . '" to GroupInfo::INFO');
            $this->assertNotSame('', GroupInfo::description($group));
        }
    }

    public function testUnknownGroupFallsBackToItsName(): void
    {
        $this->assertSame('My new group', GroupInfo::label('my_new_group'));
        $this->assertSame('', GroupInfo::description('my_new_group'));
    }

    public function testSortedKeepsEveryGroupAndItsValue(): void
    {
        $groups = ['users' => false, 'zzz_new' => true, 'pages' => true, 'site' => true, 'plugins' => false];
        $sorted = GroupInfo::sorted($groups);
        $this->assertSame(['site', 'pages', 'zzz_new', 'plugins', 'users'], array_keys($sorted));
        $this->assertEquals($groups, $sorted);
    }

    public function testDangerousGroupsComeLast(): void
    {
        $ids = array_keys(GroupInfo::sorted(array_fill_keys(array_keys(GroupInfo::INFO), true)));
        $firstDangerous = null;
        foreach ($ids as $i => $id) {
            if (in_array($id, GroupToggle::DANGEROUS, true)) {
                $firstDangerous = $firstDangerous ?? $i;
            } elseif ($firstDangerous !== null) {
                $this->fail($id . ' is listed after a dangerous group');
            }
        }
        $this->assertNotNull($firstDangerous);
    }
}
