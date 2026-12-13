<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Inbox;

/** The outcome of checking the signature of an inbound request. */
final readonly class VerificationResult
{
    private function __construct(
        public ?RejectionReason $reason,
        public ?string $externalId,
        public ?\DateTimeImmutable $signedAt,
    ) {}

    /**
     * @param  ?string  $externalId  the sender's own id for the message, when the scheme has one
     * @param  ?\DateTimeImmutable  $signedAt  when the sender signed it, when the scheme says
     */
    public static function verified(?string $externalId = null, ?\DateTimeImmutable $signedAt = null): self
    {
        return new self(null, $externalId, $signedAt);
    }

    public static function rejected(RejectionReason $reason): self
    {
        return new self($reason, null, null);
    }

    public function isVerified(): bool
    {
        return $this->reason === null;
    }
}
