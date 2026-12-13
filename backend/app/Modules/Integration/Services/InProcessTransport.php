<?php

namespace App\Modules\Integration\Services;

/**
 * The in-process transport (shared SaaS): the hospital side lives in the same application, so events are handed to a registered handler instead
 * of crossing a network. The handler receives the SAME envelope a pull or push receiver gets and answers with the same acknowledgement shape,
 * so a shared-SaaS hospital exercises the identical event types, validation and acknowledgements.
 */
class InProcessTransport
{
    /** @var array<string, callable(array): array> */
    private array $handlers = [];

    /** @param callable(array): array $handler  envelope in, ['result' => 'received'|'processed'|'failed', 'error_code' => ?string] out */
    public function register(string $organizationId, callable $handler): void
    {
        $this->handlers[$organizationId] = $handler;
    }

    public function forget(string $organizationId): void
    {
        unset($this->handlers[$organizationId]);
    }

    public function has(string $organizationId): bool
    {
        return isset($this->handlers[$organizationId]);
    }

    public function deliver(string $organizationId, array $envelope): array
    {
        return ($this->handlers[$organizationId])($envelope);
    }
}
