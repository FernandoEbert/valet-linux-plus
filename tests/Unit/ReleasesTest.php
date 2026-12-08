<?php

declare(strict_types=1);

namespace Valet\Tests\Unit;

use Httpful\Exception\ConnectionErrorException;
use Httpful\Handlers\JsonHandler;
use Httpful\Httpful;
use Httpful\Mime;
use Httpful\Response;
use Mockery;
use Valet\Exceptions\VersionException;
use Valet\Releases;
use Valet\Request;
use Valet\Tests\TestCase;

use function Valet\swap;

/**
 * @covers \Valet\Releases
 */
class ReleasesTest extends TestCase
{
    private const URL = 'https://api.github.com/repos/FernandoEbert/valet-linux-plus/releases?per_page=100';

    private const VERSIONS = ['2.4.10', '2.4.1', '2.4.0', '2.3.0', '2.2.0', '2.1.4', '2.1.0', '1.5.8', '1.5'];

    private Releases $releases;

    public function setUp(): void
    {
        parent::setUp();

        $this->releases = new Releases();
    }

    /**
     * @test
     */
    public function itWillListStableReleasesNewestFirst(): void
    {
        $this->mockGithub((string)file_get_contents(__DIR__ . '/MockResponse/github_releases.json'));

        $this->assertSame(self::VERSIONS, $this->releases->all());
    }

    /**
     * @test
     */
    public function itWillFailWhenGithubReturnsAnError(): void
    {
        $this->mockGithub('{"message": "API rate limit exceeded"}', 'HTTP/1.1 403 Forbidden');

        $this->expectException(VersionException::class);
        $this->expectExceptionMessage('HTTP 403');

        $this->releases->all();
    }

    /**
     * @test
     */
    public function itWillFailWhenGithubIsUnreachable(): void
    {
        $request = Mockery::mock(Request::class);
        $request->shouldReceive('get')->with(self::URL)->once()->andReturnSelf();
        $request->shouldReceive('send')->once()->andThrow(new ConnectionErrorException('Could not resolve host'));
        swap(Request::class, $request);

        $this->expectException(VersionException::class);
        $this->expectExceptionMessage('Could not resolve host');

        $this->releases->all();
    }

    /**
     * @test
     */
    public function itWillFailWhenThereIsNoStableRelease(): void
    {
        $this->mockGithub('[{"tag_name": "3.0.0-rc.1", "draft": false, "prerelease": true}]');

        $this->expectException(VersionException::class);
        $this->expectExceptionMessage('no published release');

        $this->releases->all();
    }

    /**
     * @test
     */
    public function itWillKeepTheHighestPatchOfEachMinor(): void
    {
        $versions = self::VERSIONS;
        shuffle($versions);

        $this->assertSame(
            ['2.4' => '2.4.10', '2.3' => '2.3.0', '2.2' => '2.2.0', '2.1' => '2.1.4', '1.5' => '1.5.8'],
            $this->releases->latestPerMinor($versions)
        );
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public function upgradesProvider(): array
    {
        return [
            'older minor'               => ['2.2.0', ['2.4' => '2.4.10', '2.3' => '2.3.0']],
            'new patch of its own line' => ['2.1.0', ['2.4' => '2.4.10', '2.3' => '2.3.0', '2.2' => '2.2.0', '2.1' => '2.1.4']],
            'prefixed version'          => ['v2.3.0', ['2.4' => '2.4.10']],
            'patch behind the latest'   => ['2.4.1', ['2.4' => '2.4.10']],
            'already on the latest'     => ['2.4.10', []],
            'ahead of the latest'       => ['3.0.0', []],
        ];
    }

    /**
     * @test
     * @dataProvider upgradesProvider
     * @param array<string, string> $expected
     */
    public function itWillListTheMinorsNewerThanTheCurrentVersion(string $current, array $expected): void
    {
        $this->assertSame($expected, $this->releases->upgradesFrom($current, self::VERSIONS));
    }

    /**
     * @test
     */
    public function itWillBuildTheUpgradeOptions(): void
    {
        $this->assertSame(
            ['latest' => 'Latest (2.4.10)', '2.3.0' => '2.3.0', '2.2.0' => '2.2.0'],
            $this->releases->upgradeOptions('2.1.4', self::VERSIONS)
        );
        $this->assertSame(['latest' => 'Latest (2.4.10)'], $this->releases->upgradeOptions('2.4.0', self::VERSIONS));
        $this->assertSame([], $this->releases->upgradeOptions('2.4.10', self::VERSIONS));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public function resolveProvider(): array
    {
        return [
            'latest'              => ['latest', '2.4.10'],
            'latest, any case'    => [' Latest ', '2.4.10'],
            'minor line'          => ['2.1', '2.1.4'],
            'prefixed minor line' => ['v2.4', '2.4.10'],
            'legacy minor tag'    => ['1.5', '1.5.8'],
            'exact version'       => ['2.4.0', '2.4.0'],
            'prefixed version'    => ['v2.1.0', '2.1.0'],
            'unknown patch'       => ['2.3.9', null],
            'unknown minor'       => ['9.9', null],
            'major only'          => ['2', null],
            'pre-release'         => ['3.0.0-rc.1', null],
            'garbage'             => ['2.4.0; rm -rf /', null],
        ];
    }

    /**
     * @test
     * @dataProvider resolveProvider
     */
    public function itWillResolveTheRequestedVersion(string $requested, ?string $expected): void
    {
        $this->assertSame($expected, $this->releases->resolve($requested, self::VERSIONS));
    }

    private function mockGithub(string $body, string $status = 'HTTP/1.1 200 OK'): void
    {
        $request = Mockery::mock(Request::class);
        swap(Request::class, $request);
        Httpful::register(Mime::JSON, new JsonHandler(['decode_as_array' => false]));

        $request->shouldReceive('get')->with(self::URL)->once()->andReturnSelf();
        $request->shouldReceive('send')->once()->withNoArgs()->andReturn(
            new Response($body, "$status\r\nContent-Type: application/json\r\n", $request)
        );
    }
}
