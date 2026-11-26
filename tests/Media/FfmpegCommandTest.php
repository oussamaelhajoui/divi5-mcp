<?php
namespace Divi5Mcp\Tests\Media;

use Divi5Mcp\Media\FfmpegCommand;
use PHPUnit\Framework\TestCase;

final class FfmpegCommandTest extends TestCase
{
    public function testVideoWebArgv(): void
    {
        $this->assertSame([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            '-protocol_whitelist', 'file', '-i', 'file:/tmp/in.mp4',
            '-map', '0:v:0', '-map', '0:a:0?', '-map_metadata', '-1',
            '-vf', 'scale=trunc(min(1280\\,iw)/2)*2:-2',
            '-c:v', 'libvpx-vp9', '-crf', '33', '-b:v', '0', '-row-mt', '1', '-deadline', 'good', '-cpu-used', '5',
            '-c:a', 'libopus', '-b:a', '96k',
            '-threads', '2', '-fs', '62914560',
            '-f', 'webm',
            '/tmp/out.webm',
        ], FfmpegCommand::video('/tmp/in.mp4', '/tmp/out.webm', 1280, 'web'));
    }

    public function testHighQualityAndWidthClamp(): void
    {
        $argv = FfmpegCommand::video('/a', '/b', 99999, 'high');
        $this->assertSame('28', $argv[array_search('-crf', $argv, true) + 1]);
        $this->assertSame('scale=trunc(min(1920\\,iw)/2)*2:-2', $argv[array_search('-vf', $argv, true) + 1]);
        $argv = FfmpegCommand::video('/a', '/b', 800, 'nonsense');
        $this->assertSame('33', $argv[array_search('-crf', $argv, true) + 1], 'unknown preset falls back to web');
    }

    public function testPosterArgv(): void
    {
        $this->assertSame([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error', '-protocol_whitelist', 'file', '-ss', '1', '-i', 'file:/tmp/in.mov',
            '-frames:v', '1', '-vf', 'scale=trunc(min(1920\\,iw)/2)*2:-2', '-threads', '2', '-fs', '62914560', '-f', 'image2', '-c:v', 'png', '-update', '1', '/tmp/p.png',
        ], FfmpegCommand::poster('/tmp/in.mov', '/tmp/p.png', 1920));
    }

    public function testInputIsAlwaysALocalFileOnTheWhitelist(): void
    {
        foreach ([
            FfmpegCommand::video('/tmp/in.mp4', '/tmp/o', 1280),
            FfmpegCommand::poster('/tmp/in.mp4', '/tmp/o', 1280, 0),
            FfmpegCommand::video('http://evil.test/x.m3u8', '/tmp/o', 1280),
            FfmpegCommand::poster('concat:a|b', '/tmp/o', 1280),
        ] as $argv) {
            $i = array_search('-i', $argv, true);
            $this->assertSame(1, count(array_keys($argv, '-i', true)), 'exactly one input');
            $pw = array_search('-protocol_whitelist', $argv, true);
            $this->assertNotFalse($pw);
            $this->assertLessThan($i, $pw, 'the whitelist is an input option, before -i');
            $this->assertSame('file', $argv[$pw + 1]);
            $this->assertStringStartsWith('file:', $argv[$i + 1]);
            $this->assertSame('62914560', $argv[array_search('-fs', $argv, true) + 1]);
            $this->assertSame('2', $argv[array_search('-threads', $argv, true) + 1]);
        }
        $argv = FfmpegCommand::video('http://evil.test/x.m3u8', '/tmp/o', 1280);
        $this->assertSame('file:http://evil.test/x.m3u8', $argv[array_search('-i', $argv, true) + 1]);
    }

    public function testOutputMustBeAPlainPath(): void
    {
        foreach (['pipe:1', 'http://evil.test/up', 'tcp://a:1', 'file:/tmp/x', '-f'] as $bad) {
            try {
                FfmpegCommand::video('/tmp/in.mp4', $bad, 1280);
                $this->fail('accepted ' . $bad);
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $argv = FfmpegCommand::video('C:\\in.mp4', 'C:\\Temp\\a.tmp', 1280);
        $this->assertSame('C:\\Temp\\a.tmp', end($argv), 'a Windows drive path is a path');
    }

    public function testTimeBudgetNeverExceedsTotal(): void
    {
        $t0 = 1000.0;
        $this->assertSame(120, FfmpegCommand::timeLeft($t0, $t0, FfmpegCommand::TIMEOUT_SECONDS));
        // Video used its full 120 s: 30 s are left, so a poster gets 20 and the retry only 10.
        $this->assertSame(20, FfmpegCommand::timeLeft($t0, $t0 + 120, FfmpegCommand::POSTER_TIMEOUT_SECONDS));
        $this->assertSame(10, FfmpegCommand::timeLeft($t0, $t0 + 140, FfmpegCommand::POSTER_TIMEOUT_SECONDS));
        $this->assertSame(0, FfmpegCommand::timeLeft($t0, $t0 + 148, FfmpegCommand::POSTER_TIMEOUT_SECONDS), 'less than 3 s left: not started');
        $this->assertSame(0, FfmpegCommand::timeLeft($t0, $t0 + 500, FfmpegCommand::TIMEOUT_SECONDS));
        // Worst case: the sum of what is granted in sequence is within the total.
        $now = $t0;
        $sum = 0;
        foreach ([FfmpegCommand::TIMEOUT_SECONDS, FfmpegCommand::POSTER_TIMEOUT_SECONDS, FfmpegCommand::POSTER_TIMEOUT_SECONDS] as $cap) {
            $s = FfmpegCommand::timeLeft($t0, $now, $cap);
            $now += $s;
            $sum += $s;
        }
        $this->assertLessThanOrEqual(150, $sum);
    }

    public function testPathsCannotAddArguments(): void
    {
        $evil = '/tmp/a b; rm -rf / -c:v copy "x" $(id) `id`';
        $plain = FfmpegCommand::video('/tmp/in.mp4', '/tmp/out.webm', 1280);
        $argv = FfmpegCommand::video($evil, $evil . '.webm', 1280);
        $this->assertCount(count($plain), $argv);
        $this->assertSame('file:' . $evil, $argv[array_search('-i', $argv, true) + 1]);
        $this->assertSame($evil . '.webm', end($argv));
        $this->assertCount(count(FfmpegCommand::poster('/a', '/b', 1)), FfmpegCommand::poster($evil, $evil, 1));
    }

    public function testRefusedPaths(): void
    {
        foreach (['-i', '', "/a\nb", "/a\0b"] as $bad) {
            try {
                FfmpegCommand::video($bad, '/out.webm', 1280);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        FfmpegCommand::poster('/in', '-out', 1280);
    }

    public function testQuality(): void
    {
        $this->assertSame('web', FfmpegCommand::quality(null));
        $this->assertSame('high', FfmpegCommand::quality('high'));
        $this->expectException(\InvalidArgumentException::class);
        FfmpegCommand::quality('ultra; rm');
    }

    public function testCommandLineQuotesPaths(): void
    {
        $line = FfmpegCommand::commandLine(FfmpegCommand::video("/tmp/it's.mp4", '/tmp/o.webm', 1280));
        $this->assertStringContainsString("'file:/tmp/it'\\''s.mp4'", $line);
    }
}
