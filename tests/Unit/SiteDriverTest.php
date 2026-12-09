<?php

namespace Valet\Tests\Unit;

use Valet\Configuration;
use Valet\Filesystem;
use Valet\SiteDriver;
use Valet\Tests\TestCase;

use function Valet\resolve;

class SiteDriverTest extends TestCase
{
    private Filesystem $files;
    private Configuration $config;
    private SiteDriver $siteDriver;
    private string $projectPath;

    public function setUp(): void
    {
        parent::setUp();

        $this->files = resolve(Filesystem::class);
        $this->config = resolve(Configuration::class);
        $this->siteDriver = new SiteDriver($this->config, $this->files);

        $this->projectPath = VALET_HOME_PATH . '/Projects/shop';
        $this->files->ensureDirExists($this->projectPath . '/public');
    }

    /**
     * @test
     */
    public function itWillListTheAvailableDrivers(): void
    {
        $drivers = collect($this->siteDriver->available())->keyBy('id');

        $this->assertSame(['id' => 'LaravelValetDriver', 'name' => 'Laravel', 'custom' => false], $drivers['LaravelValetDriver']);
        $this->assertSame('WordPress', $drivers['Specific\WordPressValetDriver']['name']);
        $this->assertSame('BasicWithPublic', $drivers['BasicWithPublicValetDriver']['name']);
        $this->assertTrue($drivers['Custom\SampleValetDriver']['custom']);
        $this->assertFalse($drivers->has(SiteDriver::LOCAL));

        $names = $drivers->pluck('name')->all();
        $sorted = $names;
        natcasesort($sorted);
        $this->assertSame(array_values($sorted), $names);
    }

    public static function driverNameProvider(): array
    {
        return [
            'identifier' => ['Specific\WordPressValetDriver', 'Specific\WordPressValetDriver'],
            'identifier in another case' => ['specific\wordpressvaletdriver', 'Specific\WordPressValetDriver'],
            'short name' => ['wordpress', 'Specific\WordPressValetDriver'],
            'class name' => ['LaravelValetDriver', 'LaravelValetDriver'],
            'short name of a shipped driver' => ['Laravel', 'LaravelValetDriver'],
            'custom driver' => ['sample', 'Custom\SampleValetDriver'],
            'unknown' => ['nope', null],
            'local driver cannot be pinned' => ['LocalValetDriver', null],
        ];
    }

    /**
     * @test
     * @dataProvider driverNameProvider
     */
    public function itWillFindADriverByName(string $name, ?string $expected): void
    {
        $this->assertSame($expected, $this->siteDriver->find($name));
    }

    /**
     * @test
     */
    public function itWillLabelDrivers(): void
    {
        $this->assertSame('WordPress', $this->siteDriver->label('Specific\WordPressValetDriver'));
        $this->assertSame('Sample (custom)', $this->siteDriver->label('Custom\SampleValetDriver'));
        $this->assertSame('Local (LocalValetDriver.php)', $this->siteDriver->label(SiteDriver::LOCAL));
    }

    /**
     * @test
     */
    public function itWillPinAndUnpinADriver(): void
    {
        $this->assertNull($this->siteDriver->pinned('shop'));

        $this->siteDriver->pin('shop.test', 'Specific\WordPressValetDriver');
        $this->siteDriver->pin('blog', 'LaravelValetDriver');

        $this->assertSame(
            ['shop' => 'Specific\WordPressValetDriver', 'blog' => 'LaravelValetDriver'],
            $this->config->get(SiteDriver::CONFIG_KEY)
        );
        $this->assertSame('Specific\WordPressValetDriver', $this->siteDriver->pinned('shop'));
        $this->assertSame('Specific\WordPressValetDriver', $this->siteDriver->pinned('shop.test'));

        $this->siteDriver->unpin('shop.test');

        $this->assertNull($this->siteDriver->pinned('shop'));
        $this->assertSame(['blog' => 'LaravelValetDriver'], $this->config->get(SiteDriver::CONFIG_KEY));

        $this->siteDriver->unpin('blog');
        $this->siteDriver->unpin('never-pinned');

        $this->assertSame([], $this->config->get(SiteDriver::CONFIG_KEY));
        $this->assertStringContainsString('"site_drivers": {}', $this->files->get(VALET_HOME_PATH . '/config.json'));
    }

    /**
     * @test
     */
    public function itWillDetectTheDriverOfAProject(): void
    {
        $this->assertSame('BasicWithPublicValetDriver', $this->siteDriver->detected($this->projectPath, 'shop'));

        $this->files->put($this->projectPath . '/artisan', '');
        $this->files->put($this->projectPath . '/public/index.php', '');

        $this->assertSame('LaravelValetDriver', $this->siteDriver->detected($this->projectPath, 'shop'));
    }

    /**
     * @test
     */
    public function itWillReportALocalDriverWithoutLoadingIt(): void
    {
        $this->files->put($this->projectPath . '/LocalValetDriver.php', '<?php throw new \Exception("loaded");');

        $this->assertSame(SiteDriver::LOCAL, $this->siteDriver->detected($this->projectPath, 'shop'));
    }

    /**
     * @test
     */
    public function itWillPreferThePinnedDriverWhileItExists(): void
    {
        $this->assertSame('BasicWithPublicValetDriver', $this->siteDriver->effective('shop', $this->projectPath));

        $this->siteDriver->pin('shop', 'BasicValetDriver');
        $this->assertSame('BasicValetDriver', $this->siteDriver->effective('shop', $this->projectPath));

        $this->siteDriver->pin('shop', 'Custom\GoneValetDriver');
        $this->assertSame('BasicWithPublicValetDriver', $this->siteDriver->effective('shop', $this->projectPath));
        $this->assertSame('Custom\GoneValetDriver', $this->siteDriver->pinned('shop'));
    }
}
