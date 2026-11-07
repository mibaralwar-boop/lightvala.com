<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Authenticated request context. Tenant always comes from the server-side session, never from the client. */
final class Ctx
{
    public function __construct(
        public readonly array $tenant,
        public readonly array $user,
        public readonly array $caps,
        public readonly string $sessionId,
        public readonly ?string $deviceBindingId,
        public readonly string $ip,
        public readonly bool $readOnly = false,
    ) {}
    public function tid(): string { return $this->tenant['id']; }
    public function uid(): string { return $this->user['id']; }
    public function role(): string { return $this->user['role']; }
    public function workerId(): ?string { return $this->user['worker_id']; }
    public function isAdmin(): bool { return $this->user['role'] === 'ADMIN'; }
    public function isManager(): bool { return $this->user['role'] === 'MANAGER'; }
    public function isLabour(): bool { return $this->user['role'] === 'LABOUR'; }
    public function tz(): string { return $this->tenant['timezone'] ?: 'Asia/Kolkata'; }
    public function setting(string $k, mixed $default = null): mixed
    {
        $s = Util::dejson($this->tenant['settings_json'] ?? null, []);
        return $s[$k] ?? $default;
    }
}
