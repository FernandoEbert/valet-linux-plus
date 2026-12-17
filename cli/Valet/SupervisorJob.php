<?php

declare(strict_types=1);

namespace Valet;

/**
 * A Supervisor job as stored in ~/.config/valet/Supervisor/jobs.json.
 */
final readonly class SupervisorJob
{
    /**
     * @param string|null $php `auto` (the PHP of the project), a version such as `8.3`, or null to leave the command as is
     */
    public function __construct(
        public string $name,
        public string $directory,
        public string $command,
        public ?string $php = SupervisorJobs::PHP_AUTO,
        public int $numprocs = 1,
        public bool $autostart = true,
        public bool $autorestart = true,
        public string $extra = '',
        public ?string $createdAt = null,
    ) {
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(string $name, array $data): self
    {
        return new self(
            name: $name,
            directory: \is_string($data['directory'] ?? null) ? $data['directory'] : '',
            command: \is_string($data['command'] ?? null) ? $data['command'] : '',
            php: \is_string($data['php'] ?? null) ? $data['php'] : null,
            numprocs: \is_int($data['numprocs'] ?? null) ? $data['numprocs'] : 1,
            autostart: \is_bool($data['autostart'] ?? null) ? $data['autostart'] : true,
            autorestart: \is_bool($data['autorestart'] ?? null) ? $data['autorestart'] : true,
            extra: \is_string($data['extra'] ?? null) ? $data['extra'] : '',
            createdAt: \is_string($data['created_at'] ?? null) ? $data['created_at'] : null,
        );
    }

    /**
     * @return array{directory: string, command: string, php: string|null, numprocs: int, autostart: bool, autorestart: bool, extra: string, created_at: string|null}
     */
    public function toArray(): array
    {
        return [
            'directory'   => $this->directory,
            'command'     => $this->command,
            'php'         => $this->php,
            'numprocs'    => $this->numprocs,
            'autostart'   => $this->autostart,
            'autorestart' => $this->autorestart,
            'extra'       => $this->extra,
            'created_at'  => $this->createdAt,
        ];
    }

    /**
     * A copy with the given fields changed, keyed as in {@see toArray()}.
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return self::fromArray($this->name, array_merge($this->toArray(), $changes));
    }
}
