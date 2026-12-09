<?php

namespace Valet\Tests;

use ConsoleComponents\Writer;
use Mockery;
use Symfony\Component\Console\Output\BufferedOutput;
use Valet\CommandLine;
use Valet\Configuration;
use Valet\DnsMasq;
use Valet\Exceptions\VersionException;
use Valet\Facades\Configuration as ConfigurationFacade;
use Valet\Filesystem;
use Valet\Interact;
use Valet\Mysql;
use Valet\Nginx;
use Valet\Ngrok;
use Valet\PhpFpm;
use Valet\Releases;
use Valet\Site;
use Valet\SiteDriver;
use Valet\SiteIsolate;
use Valet\SiteLink;
use Valet\SiteProxy;
use Valet\SiteSecure;
use Valet\StateReporter;

use function Valet\swap;

class CliTest extends TestCase
{
    /**
     * @test
     */
    public function itWillReadDomainFromConfig(): void
    {
        Writer::fake();
        $this->tester->run(['command' => 'domain']);

        $this->tester->assertCommandIsSuccessful();
        $domain = ConfigurationFacade::get('domain');

        $this->assertSame('test', $domain);

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('Your current Valet domain is [test]', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillSetDomainInConfig(): void
    {
        Writer::fake();
        $dnsmasq = Mockery::mock(DnsMasq::class);
        $dnsmasq->shouldReceive('updateDomain')->once()->with('localhost');
        swap(DnsMasq::class, $dnsmasq);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('get')->with('domain')->andReturn('test')->once();
        $config->shouldReceive('set')->with('domain', 'localhost')->once();
        swap(Configuration::class, $config);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('reSecureForNewDomain')->with('test', 'localhost')->once();
        swap(SiteSecure::class, $siteSecure);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('restart')->withNoArgs()->once();
        swap(PhpFpm::class, $phpFpm);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'domain', 'domain' => 'localhost']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('Your Valet domain has been updated to [localhost]', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillReadNginxPortFromConfig(): void
    {
        Writer::fake();

        $this->tester->run(['command' => 'port']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Current Nginx port (HTTP): 80', $content);
        $this->assertStringContainsString('Current Nginx port (HTTPS): 443', $content);
    }

    public function nginxPortDataProvider(): array
    {
        return [
            [8443, true, 'https_port', 'Your Nginx HTTPS port has been updated to [8443]'],
            [88, false, 'port', 'Your Nginx HTTP port has been updated to [88]'],
        ];
    }

    /**
     * @test
     * @dataProvider nginxPortDataProvider
     */
    public function itWillUpdateNginxPortSuccessfully(
        int $port,
        bool $isHttps,
        string $updateKey,
        string $expectedOutput
    ): void {
        Writer::fake();

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();

        if ($isHttps === false) {
            $nginx->shouldReceive('updatePort')->with($port)->once();
        }

        swap(Nginx::class, $nginx);

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('set')->with($updateKey, $port)->once();
        swap(Configuration::class, $config);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('regenerateSecuredSitesConfig')->withNoArgs()->once();
        swap(SiteSecure::class, $siteSecure);

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('restart')->withNoArgs()->once();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'port', 'port' => $port, '--https' => $isHttps]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString($expectedOutput, $output->fetch());
    }

    /**
     * @test
     */
    public function itWillValidateWhichCommand(): void
    {
        Writer::fake();

        $this->tester->run(['command' => 'which']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString('This site is served by [Valet\Drivers\BasicValetDriver]', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillReportThePinnedDriverInWhichCommand(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('nameForDirectory')->with(getcwd())->once()->andReturn('shop');
        swap(Site::class, $site);

        $siteDriver = Mockery::mock(SiteDriver::class);
        $siteDriver->shouldReceive('pinned')->with('shop')->once()->andReturn('Specific\WordPressValetDriver');
        swap(SiteDriver::class, $siteDriver);

        $this->tester->run(['command' => 'which']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'This site is served by [Valet\Drivers\Specific\WordPressValetDriver], pinned with `valet driver`.',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillPinTheDriverChosenInThePrompt(): void
    {
        Writer::fake();

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('isInteractive')->andReturnTrue();
        $interact->shouldReceive('select')
            ->once()
            ->withArgs(function (string $label, array $options, ?string $default, int $scroll = 10, string $hint = '') {
                return array_keys($options) === ['auto', 'LaravelValetDriver', 'Specific\WordPressValetDriver']
                    && $options['LaravelValetDriver'] === 'Laravel (detected)'
                    && $default === 'LaravelValetDriver'
                    && $hint === '[shop] is detected as Laravel.';
            })
            ->andReturn('Specific\WordPressValetDriver');
        swap(Interact::class, $interact);

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('nameForDirectory')->with(getcwd())->once()->andReturn('shop');
        $site->shouldReceive('getSiteUrl')->with('shop')->andReturn('shop.test');
        $site->shouldReceive('sitePath')->with('shop.test')->andReturn('/srv/shop');
        swap(Site::class, $site);

        $siteDriver = $this->mockSiteDriver(pinned: null, detected: 'LaravelValetDriver');
        $siteDriver->shouldReceive('find')
            ->with('Specific\WordPressValetDriver')
            ->andReturn('Specific\WordPressValetDriver');
        $siteDriver->shouldReceive('pin')->with('shop', 'Specific\WordPressValetDriver')->once();

        $this->tester->run(['command' => 'driver']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'The site [shop] is now served by the WordPress driver.',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillPreselectThePinnedDriverInThePrompt(): void
    {
        Writer::fake();

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('isInteractive')->andReturnTrue();
        $interact->shouldReceive('select')
            ->once()
            ->withArgs(function (string $label, array $options, ?string $default, int $scroll = 10, string $hint = '') {
                return $default === 'Specific\WordPressValetDriver' && $hint === '[shop] is pinned to WordPress.';
            })
            ->andReturn('auto');
        swap(Interact::class, $interact);

        $this->mockServedSite();

        $siteDriver = $this->mockSiteDriver(pinned: 'Specific\WordPressValetDriver', detected: 'LaravelValetDriver');
        $siteDriver->shouldReceive('unpin')->with('shop')->once();
        $siteDriver->shouldNotReceive('pin');

        $this->tester->run(['command' => 'driver', '--site' => 'shop']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'The site [shop] now detects its driver automatically (currently Laravel).',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillPinTheDriverGivenAsArgument(): void
    {
        Writer::fake();

        $this->mockServedSite();

        $siteDriver = $this->mockSiteDriver(pinned: null, detected: 'LaravelValetDriver');
        $siteDriver->shouldReceive('find')->with('wordpress')->andReturn('Specific\WordPressValetDriver');
        $siteDriver->shouldReceive('pin')->with('shop', 'Specific\WordPressValetDriver')->once();

        $this->tester->run(['command' => 'driver', 'driver' => 'wordpress', '--site' => 'shop']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'The site [shop] is now served by the WordPress driver.',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillRemoveThePinnedDriver(): void
    {
        Writer::fake();

        $this->mockServedSite();

        $siteDriver = $this->mockSiteDriver(pinned: 'Specific\WordPressValetDriver', detected: 'LaravelValetDriver');
        $siteDriver->shouldReceive('unpin')->with('shop')->once();

        $this->tester->run(['command' => 'driver', '--auto' => true, '--site' => 'shop']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'The site [shop] now detects its driver automatically (currently Laravel).',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillShowTheCurrentDriverWithoutInteraction(): void
    {
        Writer::fake();

        $this->mockServedSite();

        $siteDriver = $this->mockSiteDriver(pinned: 'Specific\WordPressValetDriver', detected: 'LaravelValetDriver');
        $siteDriver->shouldNotReceive('pin');
        $siteDriver->shouldNotReceive('unpin');

        $this->tester->run(['command' => 'driver', '--site' => 'shop']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            'The site [shop] is served by the WordPress driver (pinned).',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillRejectAnUnknownDriver(): void
    {
        Writer::fake();

        $this->mockServedSite();

        $siteDriver = $this->mockSiteDriver(pinned: null, detected: 'LaravelValetDriver');
        $siteDriver->shouldReceive('find')->with('nope')->andReturnNull();
        $siteDriver->shouldNotReceive('pin');

        $this->tester->run(['command' => 'driver', 'driver' => 'nope', '--site' => 'shop']);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString(
            'The [nope] driver does not exist. Available drivers: Laravel, WordPress.',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillRejectADriverTogetherWithAuto(): void
    {
        Writer::fake();

        $this->tester->run(['command' => 'driver', 'driver' => 'laravel', '--auto' => true]);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString('Pass a driver or --auto, not both.', $this->normalizedOutput());
    }

    /**
     * @test
     */
    public function itWillNotPinADriverOutsideAServedDirectory(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('nameForDirectory')->with(getcwd())->once()->andReturnNull();
        swap(Site::class, $site);

        $siteDriver = Mockery::mock(SiteDriver::class);
        $siteDriver->shouldNotReceive('pin');
        swap(SiteDriver::class, $siteDriver);

        $this->tester->run(['command' => 'driver', 'driver' => 'laravel']);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString(
            'The current directory is not served by Valet. Use --site to choose a site.',
            $this->normalizedOutput()
        );
    }

    /**
     * @test
     */
    public function itWillNotPinADriverToAnUnknownSite(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('getSiteUrl')
            ->with('ghost')
            ->andThrow(new \DomainException("The [ghost] site could not be found in Valet's site list."));
        swap(Site::class, $site);

        $siteDriver = Mockery::mock(SiteDriver::class);
        $siteDriver->shouldNotReceive('pin');
        swap(SiteDriver::class, $siteDriver);

        $this->tester->run(['command' => 'driver', 'driver' => 'laravel', '--site' => 'ghost']);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString('The [ghost] site could not be found', $this->normalizedOutput());
    }

    /**
     * @test
     */
    public function itWillRemoveThePinnedDriverOnUnlink(): void
    {
        Writer::fake();

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('unlink')->with('shop')->once();
        swap(SiteLink::class, $siteLink);

        $siteDriver = Mockery::mock(SiteDriver::class);
        $siteDriver->shouldReceive('unpin')->with('shop')->once();
        swap(SiteDriver::class, $siteDriver);

        $this->tester->run(['command' => 'unlink', 'name' => 'shop']);

        $this->tester->assertCommandIsSuccessful();
    }

    private function mockServedSite(): void
    {
        $site = Mockery::mock(Site::class);
        $site->shouldReceive('getSiteUrl')->with('shop')->andReturn('shop.test');
        $site->shouldReceive('sitePath')->with('shop.test')->andReturn('/srv/shop');
        swap(Site::class, $site);
    }

    private function mockSiteDriver(?string $pinned, ?string $detected): SiteDriver|Mockery\MockInterface
    {
        $labels = [
            'LaravelValetDriver' => 'Laravel',
            'Specific\WordPressValetDriver' => 'WordPress',
        ];

        $siteDriver = Mockery::mock(SiteDriver::class);
        $siteDriver->shouldReceive('siteName')->with('shop.test')->andReturn('shop');
        $siteDriver->shouldReceive('pinned')->with('shop')->andReturn($pinned);
        $siteDriver->shouldReceive('isAvailable')->andReturnUsing(fn (string $driver) => isset($labels[$driver]));
        $siteDriver->shouldReceive('detected')->with('/srv/shop', 'shop')->andReturn($detected);
        $siteDriver->shouldReceive('label')->andReturnUsing(fn (string $driver) => $labels[$driver]);
        $siteDriver->shouldReceive('available')->andReturn([
            ['id' => 'LaravelValetDriver', 'name' => 'Laravel', 'custom' => false],
            ['id' => 'Specific\WordPressValetDriver', 'name' => 'WordPress', 'custom' => false],
        ]);
        swap(SiteDriver::class, $siteDriver);

        return $siteDriver;
    }

    /**
     * Writer wraps long lines, so collapse the whitespace before asserting on a message.
     */
    private function normalizedOutput(): string
    {
        /** @var BufferedOutput $output */
        $output = Writer::output();

        return (string)preg_replace('/\s+/', ' ', $output->fetch());
    }

    public function parkedDirectoryProvider(): array
    {
        return [
            ['/test/directory', '/test/directory'],
            [null, getcwd()],
        ];
    }

    /**
     * @test
     * @dataProvider parkedDirectoryProvider
     */
    public function itWillParkDirectoryToConfig(?string $directory, string $expectedDirectory): void
    {
        Writer::fake();

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('addPath')->with($expectedDirectory)->once();
        swap(Configuration::class, $config);

        $this->tester->run(['command' => 'park', 'path' => $directory]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            \sprintf('The [%s] directory has been added to Valet\'s paths.', $expectedDirectory),
            $output->fetch()
        );
    }

    public function directoryProvider(): array
    {
        return [
            [null, 'No paths have been registered.'],
            ['/test/directory', '/test/directory'],
        ];
    }

    /**
     * @test
     * @dataProvider directoryProvider
     */
    public function itWillReadParkedDirectories(?string $path, string $expectedMessage): void
    {
        Writer::fake();

        if ($path !== null) {
            ConfigurationFacade::addPath($path);
        }

        $this->tester->run(['command' => 'paths']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     * @dataProvider parkedDirectoryProvider
     */
    public function itWillForgetParkedDirectory(?string $directory, string $expectedDirectory): void
    {
        Writer::fake();

        $config = Mockery::mock(Configuration::class);
        $config->shouldReceive('removePath')->with($expectedDirectory)->once();
        swap(Configuration::class, $config);

        $this->tester->run(['command' => 'forget', 'path' => $directory]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            \sprintf('The [%s] directory has been removed from Valet\'s paths.', $expectedDirectory),
            $output->fetch()
        );
    }

    public function nginxProxyDataProvider(): array
    {
        return [
            [
                'mails',
                'http://localhost:8045',
                true,
                'mails.test',
                'Valet will now proxy [https://mails.test] traffic to [http://localhost:8045]'
            ],
            [
                'withtld.test',
                'http://localhost:8045',
                true,
                'withtld.test',
                'Valet will now proxy [https://withtld.test] traffic to [http://localhost:8045]'
            ],
            [
                'mails',
                'http://localhost:8045',
                false,
                'mails.test',
                'Valet will now proxy [http://mails.test] traffic to [http://localhost:8045]'
            ]
        ];
    }

    /**
     * @test
     * @dataProvider nginxProxyDataProvider
     */
    public function itWillCreateNginxProxy(
        string $domain,
        string $host,
        bool $isSecure,
        string $expectedDomain,
        string $expectedMessage
    ): void {
        Writer::fake();

        $siteProxy = Mockery::mock(SiteProxy::class);
        $siteProxy->shouldReceive('proxyCreate')->with($expectedDomain, $host, $isSecure)->once();
        swap(SiteProxy::class, $siteProxy);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'proxy', 'domain' => $domain, 'host' => $host, '--secure' => $isSecure]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function invalidProxyDataProvider(): array
    {
        return [
            [
                [
                    'domain' => null,
                ],
                'Please provide domain'
            ],
            [
                [
                    'host' => null,
                ],
                'Please provide host'
            ],
            [
                [
                    'host' => 'invalid-url',
                ],
                '"invalid-url" is not a valid URL'
            ],
        ];
    }

    /**
     * @test
     * @dataProvider invalidProxyDataProvider
     */
    public function itWillFailToProxyDomainWhenValidParametersNotAvailable(
        array $overrides,
        string $expectedMessage
    ): void {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'mails';
        $host = array_key_exists('host', $overrides) ? $overrides['host'] : 'http://127.0.0.1:8025';

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('proxyDelete')->never();
        swap(Site::class, $site);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->never();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'proxy', 'domain' => $domain, 'host' => $host]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function nginxUnproxyDataProvider(): array
    {
        return [
            [
                'mails',
                'mails.test',
                'Valet will no longer proxy [mails.test]'
            ],
            [
                'withtld.test',
                'withtld.test',
                'Valet will no longer proxy [withtld.test]'
            ]
        ];
    }

    /**
     * @test
     * @dataProvider nginxUnproxyDataProvider
     */
    public function itWillRemoveNginxProxy(string $domain, string $expectedDomain, string $expectedMessage): void
    {
        Writer::fake();

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('unsecure')->with($expectedDomain)->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unproxy', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function invalidUnproxyDataProvider(): array
    {
        return [
            [
                [
                    'domain' => null,
                ],
                'Please provide domain'
            ],
        ];
    }

    /**
     * @test
     * @dataProvider invalidUnproxyDataProvider
     */
    public function itWillFailToUnproxyDomainWhenValidParametersNotAvailable(
        array $overrides,
        string $expectedMessage
    ): void {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'mails';

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('proxyDelete')->never();
        swap(Site::class, $site);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->never();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unproxy', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillListProxies(): void
    {
        Writer::fake();

        $siteProxies = Mockery::mock(SiteProxy::class);
        $siteProxies->shouldReceive('proxies')->withNoArgs()->once()->andReturn(collect([
            [
                'url'     => 'https://mails.localhost',
                'secured' => '✓',
                'path'    => 'http://127.0.0.1:8045',
            ],
            [
                'url'     => 'http://docker-host.localhost',
                'secured' => '✕',
                'path'    => 'http://127.0.0.1:8888',
            ],
        ]));
        swap(SiteProxy::class, $siteProxies);

        $this->tester->run(['command' => 'proxies']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'https://mails.localhost      | ✓   | http://127.0.0.1:8045',
            $content
        );
        $this->assertStringContainsString(
            'http://docker-host.localhost | ✕   | http://127.0.0.1:8888',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillLinkCwdToNginx(): void
    {
        Writer::fake();

        $currentDirectory = getcwd();
        $domainName = basename($currentDirectory);

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('link')
            ->with($currentDirectory, $domainName)
            ->once()
            ->andReturn('direct-path');
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'link']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'A [' . $domainName . '] symbolic link has been created in [direct-path]',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillUnlinkCwdToNginx(): void
    {
        Writer::fake();

        $domainName = basename(getcwd());

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('unlink')->with($domainName)->once();
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'unlink']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'The [' . $domainName . '] symbolic link has been removed',
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListLinks(): void
    {
        Writer::fake();

        $siteLink = Mockery::mock(SiteLink::class);
        $siteLink->shouldReceive('links')->withNoArgs()->once()->andReturn(collect([
            [
                'url'        => 'http://scripts.test',
                'secured'    => '✕',
                'path'       => '/test/path',
            ],
        ]));
        swap(SiteLink::class, $siteLink);

        $this->tester->run(['command' => 'links']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'http://scripts.test | ✕   | /test/path',
            $content
        );
    }

    public function secureNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'test-domain',
                ],
                'The [test-domain.test] site has been secured with a fresh TLS certificate',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider secureNginxDomainProvider
     */
    public function itWillSecureNginxDomain(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('secure')->with($domain . '.test')->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'secure', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function unsecureNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'test-domain',
                ],
                'The [test-domain.test] site will now serve traffic over HTTP',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider unsecureNginxDomainProvider
     */
    public function itWillUnsecureNginxDomain(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('unsecure')->with($domain . '.test', true)->once();
        swap(SiteSecure::class, $siteSecure);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->withNoArgs()->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'unsecure', 'domain' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    public function securedNginxDomainProvider(): array
    {
        return [
            [
                [
                    'domain' => 'domain-1',
                ],
                'domain-1.test is secured',
            ],
            [
                [
                    'domain' => null,
                ],
                'valet-linux-plus.test is secured',
            ],
            [
                [
                    'domain' => 'unsecure-domain.test',
                ],
                'unsecure-domain.test is not secured',
            ],
        ];
    }

    /**
     * @test
     * @dataProvider securedNginxDomainProvider
     */
    public function itWillListSecuredNginxDomains(array $overrides, string $expectedMessage): void
    {
        Writer::fake();

        $domain = array_key_exists('domain', $overrides) ? $overrides['domain'] : 'test-domain';

        $siteSecured = Mockery::mock(SiteSecure::class);
        $siteSecured->shouldReceive('secured')->withNoArgs()->once()->andReturn(collect([
            'domain-1.test',
            'domain-2.test',
            'valet-linux-plus.test',
        ]));
        swap(SiteSecure::class, $siteSecured);

        $this->tester->run(['command' => 'secured', 'site' => $domain]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            $expectedMessage,
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillChangePhpVersion(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('8.2')->andReturn('8.2');
        $phpFpm->shouldReceive('validateVersion')->with('8.2')->andReturnTrue();
        $phpFpm->shouldReceive('switchVersion')->with('8.2', true, false)->once();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'use', 'preferredVersion' => '8.2', '--update-cli' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $this->assertStringContainsString(
            'PHP version successfully changed to [8.2]',
            $output->fetch()
        );
    }

    /**
     * @test
     */
    public function itWillHandleInvalidPhpVersion(): void
    {
        Writer::fake();

        $phpFpm = Mockery::mock(PhpFpm::class);
        $phpFpm->shouldReceive('normalizePhpVersion')->with('7.2')->andReturn('7.2');
        $phpFpm->shouldReceive('validateVersion')->with('7.2')->andReturnFalse();
        $phpFpm->shouldReceive('switchVersion')->never();
        swap(PhpFpm::class, $phpFpm);

        $this->tester->run(['command' => 'use', 'preferredVersion' => '7.2', '--update-cli' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'Invalid version [7.2] used. Supported versions are: 8.2, 8.3',
            $content
        );
        $this->assertStringContainsString(
            \sprintf(
                'You can still use any version from [%s] list using `valet isolate` command',
                '7.0, 7.1, 7.2, 7.3, 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6',
            ),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListDatabases(): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('getDatabases')->withNoArgs()->andReturn([['database1'], ['database2']]);
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:list']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'database1',
            $content
        );
        $this->assertStringContainsString(
            'database2',
            $content
        );
    }

    public function databaseNamesProvider(): array
    {
        return [
            [
                'database1',
                'database1',
            ],
            [
                null,
                basename((string)getcwd())
            ]
        ];
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillCreateDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('createDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:create', 'databaseName' => $databaseName]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] created successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillDropDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('dropDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:drop', 'databaseName' => $databaseName, '-y' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] dropped successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     * @dataProvider databaseNamesProvider
     */
    public function itWillResetDatabase(?string $databaseName, string $expectedDatabaseName): void
    {
        Writer::fake();

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('dropDatabase')->with($expectedDatabaseName)->andReturnTrue();
        $mysql->shouldReceive('createDatabase')->with($expectedDatabaseName)->andReturnTrue();
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:reset', 'databaseName' => $databaseName, '-y' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] reset successfully', $expectedDatabaseName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillImportDatabase(): void
    {
        Writer::fake();

        $databaseName = 'database1';
        $dumpFilePath = '/path/to/sql-file';
        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('importDatabase')->with($dumpFilePath, $databaseName);
        swap(Mysql::class, $mysql);

        $fileSystem = Mockery::mock(Filesystem::class);
        $fileSystem->shouldReceive('exists')->with($dumpFilePath)->andReturnTrue();
        swap(Filesystem::class, $fileSystem);

        $this->tester->run(['command' => 'db:import', 'databaseName' => $databaseName, 'dumpFile' => $dumpFilePath]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            'Importing database...',
            $content
        );
        $this->assertStringContainsString(
            \sprintf('Database [%s] imported successfully', $databaseName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillExportDatabase(): void
    {
        Writer::fake();

        $databaseName = 'database1';
        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('exportDatabase')->with($databaseName, true)->andReturn([
            'database' => $databaseName,
            'filename' => 'database1.sql',
        ]);
        swap(Mysql::class, $mysql);

        $this->tester->run(['command' => 'db:export', 'databaseName' => $databaseName, '--sql' => true]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            \sprintf('Database [%s] exported into file database1.sql', $databaseName),
            $content
        );
    }

    public function isolateDirectoryDataProvider(): array
    {
        return [
            [
                '7.4',
                'info.test',
                'info.test',
                true,
            ],
            [
                '7.4',
                null,
                basename((string)getcwd()),
                true,
            ],
        ];
    }

    /**
     * @test
     * @dataProvider isolateDirectoryDataProvider
     */
    public function itWillIsolatePhpVersion(
        string $phpVersion,
        ?string $siteName,
        string $expectedSiteName,
        bool $isSecure
    ): void {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolateDirectory')
            ->with($expectedSiteName, $phpVersion, $isSecure)
            ->once()
            ->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $arguments = [
            'phpVersion' => $phpVersion,
            '--secure'   => $isSecure
        ];
        if ($siteName) {
            $arguments['--site'] = $siteName;
        }

        $this->tester->run([
            'command'    => 'isolate',
            ...$arguments
        ]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('The site [%s] is now using %s.', $expectedSiteName, $phpVersion),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillFailWhenRequireArgumentIsNotAvailable(): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolateDirectory')->never();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolate']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('Please select version to isolate'),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillIsolateWithInteractivePrompts(): void
    {
        Writer::fake();

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('isInteractive')->andReturnTrue();
        $interact->shouldReceive('select')->once()->andReturn('8.3');
        $interact->shouldReceive('multiselect')
            ->once()
            ->withArgs(fn (string $label, array $options) => $options === ['alpha', 'beta'])
            ->andReturn(['alpha', 'beta']);
        swap(Interact::class, $interact);

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('phpRcVersion')->andReturnNull();
        $site->shouldReceive('servedSites')->andReturn(collect(['alpha' => '/srv/alpha', 'beta' => '/srv/beta']));
        swap(Site::class, $site);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('secured')->once()->andReturn(collect(['beta.test']));
        swap(SiteSecure::class, $siteSecure);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedPhpVersion')->andReturnNull();
        $siteIsolate->shouldReceive('isolateDirectory')->with('alpha', '8.3', false)->once()->andReturnTrue();
        $siteIsolate->shouldReceive('isolateDirectory')->with('beta', '8.3', true)->once()->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolate']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $content = $output->fetch();
        $this->assertStringContainsString('The site [alpha] is now using 8.3.', $content);
        $this->assertStringContainsString('The site [beta] is now using 8.3.', $content);
    }

    /**
     * @test
     */
    public function itWillPreselectTheSiteIsolatedPhpVersion(): void
    {
        Writer::fake();

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('phpRcVersion')->andReturnNull();
        swap(Site::class, $site);

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('isInteractive')->andReturnTrue();
        $interact->shouldReceive('select')
            ->once()
            ->withArgs(fn (string $label, array $options, ?string $default, int $scroll, string $hint) => $default === '8.1'
                && str_contains($hint, 'currently isolated with PHP 8.1'))
            ->andReturn('8.1');
        swap(Interact::class, $interact);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('secured')->andReturn(collect());
        swap(SiteSecure::class, $siteSecure);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedPhpVersion')->with('legacy.test')->once()->andReturn('8.1');
        $siteIsolate->shouldReceive('isolateDirectory')->with('legacy', '8.1', false)->once()->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolate', '--site' => 'legacy']);

        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillPreferValetPhpRcOverInteractivePrompt(): void
    {
        Writer::fake();

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('isInteractive')->andReturnTrue();
        $interact->shouldReceive('select')->never();
        $interact->shouldReceive('multiselect')->never();
        swap(Interact::class, $interact);

        $site = Mockery::mock(Site::class);
        $site->shouldReceive('phpRcVersion')->with('my-site')->andReturn('8.1');
        swap(Site::class, $site);

        $siteSecure = Mockery::mock(SiteSecure::class);
        $siteSecure->shouldReceive('secured')->andReturn(collect());
        swap(SiteSecure::class, $siteSecure);

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolateDirectory')->with('my-site', '8.1', false)->once()->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolate', '--site' => 'my-site']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $content = $output->fetch();
        $this->assertStringContainsString("Found 'my-site/.valetphprc' specifying version: 8.1", $content);
        $this->assertStringContainsString('The site [my-site] is now using 8.1.', $content);
    }

    /**
     * @test
     */
    public function itWillSkipDisabledServicesOnRestart(): void
    {
        Writer::fake();
        ConfigurationFacade::set('services', ['redis']);

        $mysql = Mockery::mock(Mysql::class);
        $mysql->shouldReceive('restart')->never();
        swap(Mysql::class, $mysql);

        $nginx = Mockery::mock(Nginx::class);
        $nginx->shouldReceive('restart')->once();
        swap(Nginx::class, $nginx);

        $this->tester->run(['command' => 'restart', 'services' => ['nginx', 'mysql']]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $content = $output->fetch();
        $this->assertStringContainsString('Skipped service(s) not enabled during install: mysql', $content);
        $this->assertStringContainsString('Specified Valet services have been restarted.', $content);
    }

    public function unIsolateDirectoryDataProvider(): array
    {
        return [
            [
                'info.test',
                'info.test',
            ],
            [
                null,
                basename((string)getcwd()),
            ],
        ];
    }

    /**
     * @test
     * @dataProvider unIsolateDirectoryDataProvider
     */
    public function itWillUnIsolateDirectory(?string $domainName, string $expectedDomainName): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('unIsolateDirectory')->with($expectedDomainName)->once()->andReturnTrue();
        swap(SiteIsolate::class, $siteIsolate);

        $arguments = [];
        if ($domainName) {
            $arguments['--site'] = $domainName;
        }
        $this->tester->run(['command' => 'unisolate', ...$arguments]);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString(
            sprintf('The site [%s] is now using the default PHP version.', $expectedDomainName),
            $content
        );
    }

    /**
     * @test
     */
    public function itWillListIsolatedDirectories(): void
    {
        Writer::fake();

        $siteIsolate = Mockery::mock(SiteIsolate::class);
        $siteIsolate->shouldReceive('isolatedDirectories')
            ->withNoArgs()
            ->andReturn(
                collect([
                    [
                        'url'     => 'fpm-site.test',
                        'secured'     => '✓',
                        'version' => '7.2',
                    ],
                    [
                        'url'     => 'second.test',
                        'secured'     => '✕',
                        'version' => '8.1'
                    ]
                ])
            )->once();
        swap(SiteIsolate::class, $siteIsolate);

        $this->tester->run(['command' => 'isolated']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('fpm-site.test | ✓   | 7.2', $content);
        $this->assertStringContainsString('second.test   | ✕   | 8.1', $content);
    }

    /**
     * @test
     */
    public function itWillOutputStateAsJson(): void
    {
        $stateReporter = Mockery::mock(StateReporter::class);
        $stateReporter->shouldReceive('state')
            ->once()
            ->andReturn([
                'schema_version' => 1,
                'domain' => 'test',
                'sites' => [['name' => 'blog', 'url' => 'http://blog.test']],
            ]);
        swap(StateReporter::class, $stateReporter);

        $this->tester->run(['command' => 'state', '--json' => true]);

        $this->tester->assertCommandIsSuccessful();

        $state = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $state['schema_version']);
        $this->assertSame('http://blog.test', $state['sites'][0]['url']);
    }

    /**
     * @test
     */
    public function itWillPrintStatusOfEnabledServices(): void
    {
        Writer::fake();

        $stateReporter = Mockery::mock(StateReporter::class);
        $stateReporter->shouldReceive('enabledServices')
            ->once()
            ->andReturn([
                ['name' => 'nginx', 'unit' => 'nginx', 'active' => true],
                ['name' => 'php8.3', 'unit' => 'php8.3-fpm', 'active' => false],
                ['name' => 'redis', 'unit' => 'redis-server', 'active' => null],
            ]);
        swap(StateReporter::class, $stateReporter);

        $this->tester->run(['command' => 'status']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('nginx   | nginx        | running', $content);
        $this->assertStringContainsString('php8.3  | php8.3-fpm   | stopped', $content);
        $this->assertStringContainsString('redis   | redis-server | not installed', $content);
    }

    /**
     * @test
     */
    public function itWillStoreNgrokAuthToken(): void
    {
        Writer::fake();

        $ngrok = Mockery::mock(Ngrok::class);
        $ngrok->shouldReceive('setAuthToken')
            ->with('auth-token')->once();
        swap(Ngrok::class, $ngrok);

        $this->tester->run(['command' => 'ngrok-auth', 'authtoken' => 'auth-token']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Ngrok authentication token set', $content);
    }

    /**
     * @test
     */
    public function itWillThrowErrorWhenTokenNotProvided(): void
    {
        Writer::fake();

        $ngrok = Mockery::mock(Ngrok::class);
        $ngrok->shouldReceive('setAuthToken')->never();
        swap(Ngrok::class, $ngrok);

        $this->tester->run(['command' => 'ngrok-auth']);

        $this->tester->assertCommandIsSuccessful();

        /** @var BufferedOutput $output */
        $output = Writer::output();

        $content = $output->fetch();
        $this->assertStringContainsString('Please provide ngrok auth token', $content);
    }

    /**
     * @test
     */
    public function itWillUpdateToTheVersionPickedFromTheMenu(): void
    {
        Writer::fake();

        $installed = $this->app->getVersion();
        $this->mockReleases(['99.0.3', '99.0.0', '98.2.1', '98.2.0', $installed]);

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('select')
            ->once()
            ->withArgs(fn (string $label, array $options, ?string $default) => $default === 'latest'
                && $options === ['latest' => 'Latest (99.0.3)', '98.2.1' => '98.2.1'])
            ->andReturn('98.2.1');
        swap(Interact::class, $interact);

        $this->expectUpdateScript(" update '98.2.1'");

        $this->tester->run(['command' => 'update']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            "Updating Valet Linux+ from $installed to 98.2.1",
            $this->writerOutput()
        );
    }

    /**
     * @test
     */
    public function itWillUpdateToTheLatestVersionWithoutATerminal(): void
    {
        Writer::fake();

        $this->mockReleases(['99.0.3', '99.0.0', '98.2.1', $this->app->getVersion()]);
        $this->expectUpdateScript(" update '99.0.3'");

        $this->tester->run(['command' => 'update']);

        $this->tester->assertCommandIsSuccessful();
    }

    /**
     * @test
     */
    public function itWillOnlyCleanUpWhenAlreadyOnTheLatestVersion(): void
    {
        Writer::fake();

        $this->mockReleases([$this->app->getVersion(), '1.0.4', '1.0.0']);

        $interact = Mockery::mock(Interact::class);
        $interact->shouldReceive('setInteractive')->andReturnSelf();
        $interact->shouldReceive('select')->never();
        swap(Interact::class, $interact);

        $this->expectUpdateScript('');

        $this->tester->run(['command' => 'update']);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('You have the latest version of Valet Linux+', $this->writerOutput());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function requestedVersionProvider(): array
    {
        return [
            'latest'          => ['latest', '99.0.3', 'Updating'],
            'minor line'      => ['98.2', '98.2.1', 'Updating'],
            'exact version'   => ['v99.0.0', '99.0.0', 'Updating'],
            'older minor'     => ['1.0', '1.0.4', 'Downgrading'],
            'older exact one' => ['1.0.0', '1.0.0', 'Downgrading'],
        ];
    }

    /**
     * @test
     * @dataProvider requestedVersionProvider
     */
    public function itWillInstallTheRequestedVersion(string $requested, string $expected, string $verb): void
    {
        Writer::fake();

        $installed = $this->app->getVersion();
        $this->mockReleases(['99.0.3', '99.0.0', '98.2.1', '98.2.0', $installed, '1.0.4', '1.0.0']);
        $this->expectUpdateScript(" update '$expected'");

        $this->tester->run(['command' => 'update', 'release' => $requested]);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(
            "$verb Valet Linux+ from $installed to $expected",
            $this->writerOutput()
        );
    }

    /**
     * @test
     */
    public function itWillNotReinstallTheRequestedVersionWhenItIsTheInstalledOne(): void
    {
        Writer::fake();

        $installed = $this->app->getVersion();
        $this->mockReleases(['99.0.3', $installed]);
        $this->expectUpdateScript('');

        $this->tester->run(['command' => 'update', 'release' => $installed]);

        $this->tester->assertCommandIsSuccessful();
        $this->assertStringContainsString("Valet Linux+ $installed is already installed", $this->writerOutput());
    }

    /**
     * @test
     */
    public function itWillRejectAVersionThatWasNotPublished(): void
    {
        Writer::fake();

        $this->mockReleases(['99.0.3', '98.2.1']);

        $commandLine = Mockery::mock(CommandLine::class);
        $commandLine->shouldReceive('passthru')->never();
        swap(CommandLine::class, $commandLine);

        $this->tester->run(['command' => 'update', 'release' => '97.0']);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString(
            'Version [97.0] is not a published release of Valet Linux+. Available: 99.0.3, 98.2.1.',
            $this->writerOutput()
        );
    }

    /**
     * @test
     */
    public function itWillNotUpdateWhenTheReleasesCannotBeListed(): void
    {
        Writer::fake();

        $releases = Mockery::mock(Releases::class);
        $releases->shouldReceive('all')->once()->andThrow(new VersionException('GitHub is unreachable'));
        swap(Releases::class, $releases);

        $commandLine = Mockery::mock(CommandLine::class);
        $commandLine->shouldReceive('passthru')->never();
        swap(CommandLine::class, $commandLine);

        $this->tester->run(['command' => 'update']);

        $this->assertSame(1, $this->tester->getStatusCode());
        $this->assertStringContainsString('GitHub is unreachable', $this->writerOutput());
    }

    /**
     * Fake the published releases, keeping the real version logic.
     *
     * @param array<int, string> $versions
     */
    private function mockReleases(array $versions): void
    {
        $releases = Mockery::mock(Releases::class)->makePartial();
        $releases->shouldReceive('all')->once()->andReturn($versions);
        swap(Releases::class, $releases);
    }

    /**
     * Expect one single run of the update script, so that no test ever runs the real one.
     */
    private function expectUpdateScript(string $arguments): void
    {
        $commandLine = Mockery::mock(CommandLine::class);
        $commandLine->shouldReceive('passthru')
            ->once()
            ->with(VALET_ROOT_PATH . '/cli/scripts/update.sh' . $arguments);
        swap(CommandLine::class, $commandLine);
    }

    private function writerOutput(): string
    {
        /** @var BufferedOutput $output */
        $output = Writer::output();

        return $output->fetch();
    }
}
