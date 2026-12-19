<?php

use Kanboard\Plugin\Primer\Model\Clock;
use Kanboard\Plugin\Primer\Plugin;
use KanboardTests\units\Base;

class PluginVersionTest extends Base
{
    public function testVersionAndRecommendations(): void
    {
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $mcp = json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('1.3.0', $metadata['version']);
        $this->assertSame($metadata['version'], (new Plugin($this->container))->getPluginVersion());
        $this->assertSame($metadata['version'], $mcp['version']);
        $this->assertEquals(
            ['Harbor' => '2.3.0', 'Broadside' => '1.0.0', 'McpServer' => '0.7.0'],
            array_column($metadata['recommends'], 'min_version', 'plugin')
        );
        foreach ($metadata['requires'] ?? [] as $dependency) {
            $this->assertNotContains($dependency['plugin'], ['Harbor', 'Broadside', 'McpServer']);
        }
    }

    public function testInitializeRegistersDefaultClock(): void
    {
        $before = time();
        (new Plugin($this->container))->initialize();
        $clock = $this->container['primerClock'];
        $now = $clock();

        $this->assertIsInt($now);
        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual(time(), $now);
    }

    public function testInitializePreservesInjectedClock(): void
    {
        $clock = new Clock(static fn (): int => 1764000000);
        $this->container['primerClock'] = $this->container->protect($clock);

        (new Plugin($this->container))->initialize();

        $this->assertSame($clock, $this->container['primerClock']);
        $this->assertSame(1764000000, ($this->container['primerClock'])());
    }
}
