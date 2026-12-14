<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Circuit;

/** What one finished attempt says about the endpoint's health. */
enum CircuitSignal: string
{
    /** The endpoint answered successfully. */
    case Success = 'success';
    /** The endpoint is evidently unwell: a network error, a timeout or a 5xx. */
    case Failure = 'failure';
    /** The endpoint answered with a permanent 4xx. It is up, but the request was refused. */
    case Reachable = 'reachable';
    /** Says nothing about the endpoint: a bug in LRM, an unknown cause, a local refusal. */
    case Ignored = 'ignored';
}
