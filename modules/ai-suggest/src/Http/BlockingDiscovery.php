<?php

namespace AiSuggest\Http;

use Http\Discovery\Strategy\DiscoveryStrategy;
use Psr\Http\Client\ClientInterface;

/**
 * The Anthropic SDK always looks up a PSR-18 client when it is built, even when it is handed the module's own
 * transport. This discovery strategy answers that lookup with a transport that allows no address at all, so
 * nothing found by discovery could ever send a request; the SDK uses the transport it is given.
 */
final class BlockingDiscovery implements DiscoveryStrategy
{
    /**
     * @return list<array{class: \Closure(): CurlTransport, condition: bool}>
     */
    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => static fn () => new CurlTransport([], 1), 'condition' => true]] : [];
    }
}
