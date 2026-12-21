<?php

namespace Valet\Tests\Unit;

use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use Valet\Configuration;
use Valet\DevTools;
use Valet\Filesystem;
use Valet\PhpFpm;
use Valet\Site;
use Valet\SiteIsolate;
use Valet\Supervisor;
use Valet\SupervisorJob;
use Valet\SupervisorJobs;
use Valet\Tests\TestCase;

class SupervisorJobsTest extends TestCase
{
    private const USER_PATH = '/home/u/.nvm/versions/node/v22.16.0/bin:/usr/bin';

    private Supervisor|MockInterface $supervisor;
    private Configuration|MockInterface $config;
    private Site|MockInterface $site;
    private SiteIsolate|MockInterface $siteIsolate;
    private PhpFpm|MockInterface $phpFpm;
    private DevTools|MockInterface $devTools;
    private Filesystem $files;
    private SupervisorJobs $jobs;
    private string $projects;

    public function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem();
        $this->projects = VALET_HOME_PATH . '/projects';
        foreach (['shop/app', 'legacy', 'plain'] as $directory) {
            $this->files->ensureDirExists($this->projects . '/' . $directory);
        }
        $this->files->put($this->projects . '/plain/.valetphprc', "php@8.2\n");

        $this->supervisor = Mockery::mock(Supervisor::class);
        $this->supervisor->shouldReceive('path')->andReturnUsing(
            fn (string $file = ''): string => VALET_HOME_PATH . '/Supervisor' . ($file !== '' ? '/' . $file : '')
        );
        $this->supervisor->shouldReceive('logPath')->andReturnUsing(
            fn (string $file = ''): string => VALET_HOME_PATH . '/Log' . ($file !== '' ? '/' . $file : '')
        );
        $this->supervisor->shouldReceive('isRunning')->andReturnFalse()->byDefault();

        $this->config = Mockery::mock(Configuration::class);
        $this->config->shouldReceive('parseDomain')->andReturnUsing(fn (string $site): string => $site . '.test');

        $sites = ['shop' => $this->projects . '/shop', 'legacy' => $this->projects . '/legacy'];
        $this->site = Mockery::mock(Site::class);
        $this->site->shouldReceive('nameContainingDirectory')->andReturnUsing(function (string $directory) use ($sites): ?string {
            foreach ($sites as $name => $path) {
                if ($directory === $path || str_starts_with($directory, $path . '/')) {
                    return $name;
                }
            }

            return null;
        });
        $this->site->shouldReceive('sitePath')->andReturnUsing(fn (string $site): ?string => $sites[$site] ?? null);

        $this->siteIsolate = Mockery::mock(SiteIsolate::class);
        $this->siteIsolate->shouldReceive('isolatedPhpVersion')->with('legacy.test')->andReturn('php7.4');
        $this->siteIsolate->shouldReceive('isolatedPhpVersion')->andReturnNull();

        $this->phpFpm = Mockery::mock(PhpFpm::class);
        $this->phpFpm->shouldReceive('getCurrentVersion')->andReturn('8.3');
        $this->phpFpm->shouldReceive('getPhpExecutablePath')->andReturn('/usr/bin/php');
        $this->phpFpm->shouldReceive('normalizePhpVersion')->andReturnUsing(
            fn (string $version): string => preg_match('/^(?:php[@-]?)?(\d)\.?(\d)$/i', $version, $m) === 1 ? $m[1] . '.' . $m[2] : ''
        );

        // Mockery checks the default expectations defined last first: the catch-all goes first.
        $this->devTools = Mockery::mock(DevTools::class);
        $this->devTools->shouldReceive('getBin')->andReturnFalse()->byDefault();
        $this->devTools->shouldReceive('getBin')->with('php7.4', ['/usr/local/bin/php'])->andReturn('/usr/bin/php7.4')->byDefault();
        $this->devTools->shouldReceive('getBin')->with('php8.2', ['/usr/local/bin/php'])->andReturn('/usr/bin/php8.2')->byDefault();
        $this->devTools->shouldReceive('getBin')->with('php8.3', ['/usr/local/bin/php'])->andReturn('/usr/bin/php8.3')->byDefault();

        $this->jobs = $this->newJobs();
        $this->jobs->rebuild(self::USER_PATH);
    }

    /**
     * @test
     */
    public function itWillRenderAJobWithThePhpOfTheProject(): void
    {
        $job = $this->job('shop-horizon', 'shop', 'php artisan horizon');
        $home = VALET_HOME_PATH;

        $this->assertSame(<<<CONF
            ; Managed by Valet Linux+ (valet supervisor:*). Changes here are overwritten.
            [program:shop-horizon]
            command=/usr/bin/php8.3 artisan horizon
            directory={$this->projects}/shop
            process_name=%(program_name)s_%(process_num)02d
            numprocs=1
            autostart=true
            autorestart=true
            redirect_stderr=true
            stdout_logfile={$home}/Log/supervisor-shop-horizon.log
            stdout_logfile_maxbytes=10MB
            stdout_logfile_backups=2
            stopwaitsecs=60
            stopasgroup=true
            killasgroup=true
            environment=PATH="/home/u/.nvm/versions/node/v22.16.0/bin:/usr/bin"

            CONF, $this->jobs->render($job));
    }

    /**
     * @test
     */
    public function itWillUseTheIsolatedVersionThenTheValetphprcThenTheGlobalVersion(): void
    {
        $this->assertSame('7.4', $this->jobs->projectPhpVersion($this->projects . '/legacy'));
        $this->assertSame('8.2', $this->jobs->projectPhpVersion($this->projects . '/plain'));
        $this->assertSame('8.3', $this->jobs->projectPhpVersion($this->projects . '/shop/app'));

        $this->assertStringContainsString(
            'command=/usr/bin/php7.4 artisan queue:work',
            $this->jobs->render($this->job('legacy-queue', 'legacy', 'php artisan queue:work'))
        );
    }

    /**
     * @test
     */
    public function itWillUseAFixedPhpVersionOrLeaveTheCommandAsIs(): void
    {
        $this->assertStringContainsString(
            'command=/usr/bin/php8.2 artisan horizon',
            $this->jobs->render($this->job('a', 'shop', 'php artisan horizon', php: '8.2'))
        );
        $this->assertStringContainsString(
            'command=php artisan horizon',
            $this->jobs->render($this->job('b', 'shop', 'php artisan horizon', php: null))
        );

        $npm = $this->job('c', 'shop', 'npm run dev');
        $this->assertStringContainsString("command=npm run dev\n", $this->jobs->render($npm));
        $this->assertNull($this->jobs->phpVersion($npm));
        $this->assertStringContainsString('command=phpunit', $this->jobs->render($this->job('d', 'shop', 'phpunit')));
    }

    /**
     * @test
     */
    public function itWillFallBackToThePhpOnThePathForTheGlobalVersion(): void
    {
        $this->devTools->shouldReceive('getBin')->with('php8.3', ['/usr/local/bin/php'])->andReturnFalse();

        $this->assertStringContainsString(
            'command=/usr/bin/php artisan horizon',
            $this->newJobs()->render($this->job('a', 'shop', 'php artisan horizon'))
        );
    }

    /**
     * @test
     */
    public function itWillEscapePercentSigns(): void
    {
        $this->assertStringContainsString(
            "command=sh -c 'date +%%F'",
            $this->jobs->render($this->job('a', 'shop', "sh -c 'date +%F'"))
        );
    }

    /**
     * @test
     */
    public function itWillAppendTheExtraConfigAndMergeItsEnvironment(): void
    {
        $extra = "; Horizon needs time to finish its jobs\nstopwaitsecs=3600\nenvironment=APP_ENV=\"local\",QUEUE=%(program_name)s\n";
        $config = $this->jobs->render($this->job('a', 'shop', 'php artisan horizon', extra: $extra));

        $this->assertStringEndsWith(
            "killasgroup=true\nenvironment=PATH=\"" . self::USER_PATH . "\",APP_ENV=\"local\",QUEUE=%(program_name)s\nstopwaitsecs=3600\n",
            $config
        );
        $this->assertSame(1, substr_count($config, 'environment='));
    }

    /**
     * @test
     */
    public function itWillKeepAPathSetInTheExtraConfig(): void
    {
        $config = $this->jobs->render($this->job('a', 'shop', 'npm run dev', extra: 'environment=PATH="/opt/node/bin:/usr/bin"'));

        $this->assertStringContainsString("environment=PATH=\"/opt/node/bin:/usr/bin\"\n", $config);
        $this->assertStringNotContainsString('.nvm', $config);
    }

    public static function invalidJobProvider(): array
    {
        return [
            'name with spaces'   => [['name' => 'my job'], 'Invalid job name'],
            'name too long'      => [['name' => str_repeat('a', 65)], 'Invalid job name'],
            'missing directory'  => [['directory' => '/nowhere/at/all'], 'does not exist'],
            'relative directory' => [['directory' => 'shop'], 'does not exist'],
            'empty command'      => [['command' => '  '], 'single, non-empty line'],
            'two lines'          => [['command' => "php artisan horizon\nuser=root"], 'single, non-empty line'],
            'invalid php'        => [['php' => 'latest'], 'Invalid PHP option'],
            'no processes'       => [['numprocs' => 0], 'between 1 and 50'],
            'too many processes' => [['numprocs' => 51], 'between 1 and 50'],
            'reserved key'       => [['extra' => 'numprocs=3'], 'cannot set [numprocs]'],
            'user key'           => [['extra' => 'user=root'], 'always run as your user'],
            'section'            => [['extra' => '[program:other]'], 'Invalid line'],
            'bare percent'       => [['extra' => 'stdout_logfile=/tmp/log-%Y'], 'Write % as %%'],
        ];
    }

    /**
     * @test
     * @dataProvider invalidJobProvider
     * @param array<string, mixed> $changes
     */
    public function itWillRejectAnInvalidJob(array $changes, string $message): void
    {
        $base = $this->job('shop-horizon', 'shop', 'php artisan horizon');
        $name = \is_string($changes['name'] ?? null) ? $changes['name'] : $base->name;
        unset($changes['name']);
        $job = SupervisorJob::fromArray($name, array_merge($base->toArray(), $changes));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->jobs->validate($job);
    }

    /**
     * @test
     */
    public function itWillRejectAPhpVersionThatIsNotInstalled(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHP 8.1 is not installed');

        $this->jobs->validate($this->job('a', 'shop', 'php artisan horizon', php: '8.1'));
    }

    /**
     * @test
     */
    public function itWillStoreANewJobAndLoadIt(): void
    {
        $this->supervisor->shouldReceive('isRunning')->andReturnTrue();
        $this->supervisor->shouldReceive('ctl')->once()->ordered()->with('reread');
        $this->supervisor->shouldReceive('ctl')->once()->ordered()->with('update');

        $result = $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon', createdAt: '2026-12-17T10:00:00-03:00'));

        $this->assertSame(['changed' => ['shop-horizon'], 'errors' => []], $result);
        $this->assertFileExists(VALET_HOME_PATH . '/Supervisor/conf.d/shop-horizon.conf');

        $stored = json_decode($this->files->get(VALET_HOME_PATH . '/Supervisor/jobs.json'), true);
        $this->assertSame([
            'version' => 1,
            'path'    => self::USER_PATH,
            'jobs'    => ['shop-horizon' => [
                'directory'   => $this->projects . '/shop',
                'command'     => 'php artisan horizon',
                'php'         => 'auto',
                'numprocs'    => 1,
                'autostart'   => true,
                'autorestart' => true,
                'extra'       => '',
                'created_at'  => '2026-12-17T10:00:00-03:00',
            ]],
        ], $stored);
        $this->assertEquals($this->job('shop-horizon', 'shop', 'php artisan horizon', createdAt: '2026-12-17T10:00:00-03:00'), $this->jobs->find('shop-horizon'));
    }

    /**
     * @test
     */
    public function itWillRejectADuplicateJob(): void
    {
        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The job [shop-horizon] already exists.');

        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
    }

    /**
     * @test
     */
    public function itWillOnlyReloadTheDaemonWhenAConfigChanged(): void
    {
        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
        $this->supervisor->shouldReceive('isRunning')->andReturnTrue();
        $this->supervisor->shouldNotReceive('ctl');

        $this->assertSame(['changed' => [], 'errors' => []], $this->jobs->apply());
    }

    /**
     * @test
     */
    public function itWillUpdateAndRemoveJobs(): void
    {
        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
        $this->jobs->create($this->job('shop-queue', 'shop', 'php artisan queue:work'));

        $job = $this->jobs->find('shop-queue');
        $this->assertNotNull($job);
        $this->assertSame(['changed' => ['shop-queue'], 'errors' => []], $this->jobs->update($job->with(['numprocs' => 5])));
        $this->assertStringContainsString('numprocs=5', $this->files->get(VALET_HOME_PATH . '/Supervisor/conf.d/shop-queue.conf'));

        $this->assertSame(['changed' => ['shop-queue'], 'errors' => []], $this->jobs->remove('shop-queue'));
        $this->assertFileDoesNotExist(VALET_HOME_PATH . '/Supervisor/conf.d/shop-queue.conf');
        $this->assertSame(['shop-horizon'], array_keys($this->jobs->all()));
    }

    /**
     * @test
     */
    public function itWillKeepThePreviousFileOfAJobThatCannotBeRendered(): void
    {
        $this->jobs->create($this->job('shop-old', 'shop', 'php artisan horizon', php: '8.2'));
        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
        $file = VALET_HOME_PATH . '/Supervisor/conf.d/shop-old.conf';
        $before = $this->files->get($file);

        // PHP 8.2 was removed from the system.
        $this->devTools->shouldReceive('getBin')->with('php8.2', ['/usr/local/bin/php'])->andReturnFalse();
        $result = $this->newJobs()->rebuild('/usr/local/bin:/usr/bin');

        $this->assertSame(['shop-horizon'], $result['changed']);
        $this->assertSame(['shop-old' => 'PHP 8.2 is not installed: no php8.2 binary was found.'], $result['errors']);
        $this->assertSame($before, $this->files->get($file));
    }

    /**
     * @test
     */
    public function itWillSuggestNamesFromTheSiteAndTheCommand(): void
    {
        $shop = $this->projects . '/shop';

        $this->assertSame('shop-queue-work', $this->jobs->suggestName($shop, 'php artisan queue:work --tries=3'));
        $this->assertSame('shop-horizon', $this->jobs->suggestName($shop . '/app', '/usr/bin/php8.3 ./artisan horizon'));
        $this->assertSame('shop-npm-dev', $this->jobs->suggestName($shop, 'npm run dev'));
        $this->assertSame('plain-node-server', $this->jobs->suggestName($this->projects . '/plain', 'node server.js --port=3000'));

        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
        $this->assertSame('shop-horizon-2', $this->jobs->suggestName($shop, 'php artisan horizon'));
    }

    /**
     * @test
     */
    public function itWillReportTheStateOfEachJob(): void
    {
        foreach (['a' => 5, 'b' => 2, 'c' => 1, 'd' => 1] as $name => $numprocs) {
            $this->jobs->create($this->job($name, 'shop', 'php artisan queue:work', numprocs: $numprocs));
        }

        $this->supervisor->shouldReceive('processes')->andReturn([
            $this->process('a', 0, 'RUNNING'),
            $this->process('a', 1, 'RUNNING'),
            $this->process('a', 2, 'FATAL'),
            $this->process('a', 3, 'FATAL'),
            $this->process('a', 4, 'BACKOFF'),
            $this->process('b', 0, 'RUNNING'),
            $this->process('b', 1, 'RUNNING'),
            $this->process('c', 0, 'FATAL'),
        ]);

        $report = $this->jobs->report(true);
        $jobs = array_column($report['jobs'], null, 'name');

        $this->assertTrue($report['active']);
        $this->assertSame(['PARTIAL', 2], [$jobs['a']['state'], $jobs['a']['running']]);
        $this->assertSame(['RUNNING', 2], [$jobs['b']['state'], $jobs['b']['running']]);
        $this->assertSame(['FATAL', 0], [$jobs['c']['state'], $jobs['c']['running']]);
        $this->assertSame('UNKNOWN', $jobs['d']['state']);
        $this->assertCount(5, $jobs['a']['processes'] ?? []);
        $this->assertSame(['shop', '8.3', 'supervisor-a.log'], [$jobs['a']['site'], $jobs['a']['php_resolved'], $jobs['a']['log']]);
    }

    /**
     * @test
     */
    public function itWillReportUnknownStatesWhenTheDaemonIsDown(): void
    {
        $this->jobs->create($this->job('a', 'shop', 'php artisan horizon'));
        $this->supervisor->shouldReceive('processes')->andReturnNull();

        $report = $this->jobs->report();

        $this->assertFalse($report['active']);
        $this->assertSame('UNKNOWN', $report['jobs'][0]['state']);
        $this->assertArrayNotHasKey('processes', $report['jobs'][0]);
    }

    /**
     * @test
     */
    public function itWillListTheJobsInsideADirectory(): void
    {
        $this->jobs->create($this->job('shop-horizon', 'shop', 'php artisan horizon'));
        $this->jobs->create($this->job('shop-app', 'shop/app', 'php ../artisan queue:work'));
        $this->jobs->create($this->job('legacy-queue', 'legacy', 'php artisan queue:work'));

        $this->assertSame(['shop-app', 'shop-horizon'], $this->jobs->inside($this->projects . '/shop/'));
        $this->assertSame([], $this->jobs->inside($this->projects . '/sh'));
    }

    /**
     * @test
     */
    public function itWillClearTheLogOfAJobAndItsBackups(): void
    {
        $log = VALET_HOME_PATH . '/Log/supervisor-shop-horizon.log';
        $this->files->put($log, "first\nsecond\n");
        $this->files->put($log . '.1', 'rotated');
        $this->files->put($log . '.2', 'rotated');
        $this->files->put(VALET_HOME_PATH . '/Log/supervisor-shop-horizon-2.log', 'other job');
        $inode = fileinode($log);

        $this->jobs->clearLog('shop-horizon');

        clearstatcache();
        $this->assertSame('', $this->files->get($log));
        $this->assertSame($inode, fileinode($log), 'truncated in place, not replaced');
        $this->assertFileDoesNotExist($log . '.1');
        $this->assertFileDoesNotExist($log . '.2');
        $this->assertSame('other job', $this->files->get(VALET_HOME_PATH . '/Log/supervisor-shop-horizon-2.log'));
    }

    /**
     * @test
     */
    public function itWillNotCreateALogWhenClearingAJobThatNeverLogged(): void
    {
        $this->jobs->clearLog('shop-horizon');

        $this->assertFileDoesNotExist(VALET_HOME_PATH . '/Log/supervisor-shop-horizon.log');
    }

    private function newJobs(): SupervisorJobs
    {
        return new SupervisorJobs(
            $this->supervisor,
            $this->files,
            $this->config,
            $this->site,
            $this->siteIsolate,
            $this->phpFpm,
            $this->devTools
        );
    }

    private function job(
        string $name,
        string $project,
        string $command,
        ?string $php = SupervisorJobs::PHP_AUTO,
        int $numprocs = 1,
        string $extra = '',
        ?string $createdAt = null
    ): SupervisorJob {
        return new SupervisorJob(
            name: $name,
            directory: $this->projects . '/' . $project,
            command: $command,
            php: $php,
            numprocs: $numprocs,
            extra: $extra,
            createdAt: $createdAt,
        );
    }

    /**
     * @return array{group: string, name: string, state: string, pid: int|null, uptime: string|null, description: string}
     */
    private function process(string $job, int $number, string $state): array
    {
        $running = $state === 'RUNNING';

        return [
            'group'       => $job,
            'name'        => \sprintf('%s_%02d', $job, $number),
            'state'       => $state,
            'pid'         => $running ? 1000 + $number : null,
            'uptime'      => $running ? '0:01:00' : null,
            'description' => $running ? 'pid ' . (1000 + $number) . ', uptime 0:01:00' : 'Exited too quickly',
        ];
    }
}
