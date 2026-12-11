<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Domain\Transport;

enum TransportResultKind: string
{
    case Response = 'response';
    case ConnectFailed = 'connect_failed';
    case Timeout = 'timeout';
    case TlsFailed = 'tls_failed';
    case DnsFailed = 'dns_failed';
    case Blocked = 'blocked';
    case ProtocolError = 'protocol_error';
}
