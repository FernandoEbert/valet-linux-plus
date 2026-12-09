<?php

namespace Valet\Tests\Unit;

use Valet\Drivers\BasicValetDriver;
use Valet\Drivers\Custom\SampleValetDriver;
use Valet\Drivers\LaravelValetDriver;
use Valet\Drivers\Specific\WordPressValetDriver;
use Valet\Drivers\ValetDriver;
use Valet\Tests\TestCase;

class ValetDriverTest extends TestCase
{
    public static function pinnedDriverProvider(): array
    {
        return [
            'shipped' => ['LaravelValetDriver', LaravelValetDriver::class],
            'fallback' => ['BasicValetDriver', BasicValetDriver::class],
            'specific' => ['Specific\WordPressValetDriver', WordPressValetDriver::class],
            'custom' => ['Custom\SampleValetDriver', SampleValetDriver::class],
        ];
    }

    /**
     * @test
     * @dataProvider pinnedDriverProvider
     */
    public function itWillResolveAPinnedDriver(string $driver, string $expected): void
    {
        $this->assertInstanceOf($expected, ValetDriver::resolve($driver));
    }

    public static function unknownDriverProvider(): array
    {
        return [
            'removed custom driver' => ['Custom\GoneValetDriver'],
            'unknown specific driver' => ['Specific\NopeValetDriver'],
            'abstract base' => ['ValetDriver'],
            'not a driver' => ['Specific\Something'],
            'unknown group' => ['Other\WordPressValetDriver'],
            'full class name' => ['Valet\Drivers\LaravelValetDriver'],
            'path traversal' => ['../LaravelValetDriver'],
            'empty' => [''],
        ];
    }

    /**
     * @test
     * @dataProvider unknownDriverProvider
     */
    public function itWillNotResolveAnUnknownDriver(string $driver): void
    {
        $this->assertNull(ValetDriver::resolve($driver));
    }
}
