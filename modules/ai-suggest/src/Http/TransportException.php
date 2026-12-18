<?php

namespace AiSuggest\Http;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class TransportException extends RuntimeException implements NetworkExceptionInterface
{
    /**
     * @param  'timeout'|'connect_failed'|'blocked_target'  $kind
     */
    public function __construct(public readonly string $kind, private readonly RequestInterface $request, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $kind);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
