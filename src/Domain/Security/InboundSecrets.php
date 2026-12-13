<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Security;

/** Every secret that may have signed an inbound request: during a rotation, the old one and the new one. */
final readonly class InboundSecrets
{
    /** @var list<InboundSecret> */
    private array $secrets;

    public function __construct(InboundSecret ...$secrets)
    {
        $this->secrets = array_values($secrets);
    }

    /**
     * @return list<InboundSecret>
     */
    public function all(): array
    {
        return $this->secrets;
    }

    public function isEmpty(): bool
    {
        return $this->secrets === [];
    }
}
