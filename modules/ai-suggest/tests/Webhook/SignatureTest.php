<?php

namespace AiSuggest\Tests\Webhook;

use AiSuggest\Webhook\Signature;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    public function test_the_published_test_vector(): void
    {
        $this->assertSame('t=1700000000,v1=c89214b5b5da833daed6f0b8c5bb6bd58cea9022bd80ccc78230f3942d632925', Signature::sign('whsec_test', 1700000000, '{"id":"evt_1"}'));
        $this->assertTrue(Signature::valid('t=1700000000,v1=c89214b5b5da833daed6f0b8c5bb6bd58cea9022bd80ccc78230f3942d632925', '{"id":"evt_1"}', 'whsec_test', 1700000100));
    }

    public function test_wrong_old_future_missing_or_malformed_signatures_are_refused(): void
    {
        $body = '{"id":"evt_1","type":"inbox.item_text_ready"}';
        $now = 1_800_000_000;
        $good = Signature::sign('whsec_tajne', $now, $body);

        $this->assertTrue(Signature::valid($good, $body, 'whsec_tajne', $now));
        $this->assertTrue(Signature::valid(Signature::sign('whsec_tajne', $now - 300, $body), $body, 'whsec_tajne', $now), 'Exactly five minutes is still fine.');
        $this->assertFalse(Signature::valid(Signature::sign('whsec_tajne', $now - 301, $body), $body, 'whsec_tajne', $now), 'Older than five minutes.');
        $this->assertFalse(Signature::valid(Signature::sign('whsec_tajne', $now + 301, $body), $body, 'whsec_tajne', $now), 'From the future.');
        $this->assertFalse(Signature::valid($good, $body.' ', 'whsec_tajne', $now), 'Signature over a different body.');
        $this->assertFalse(Signature::valid($good, $body, 'whsec_jine', $now));
        $this->assertFalse(Signature::valid($good, $body, '', $now), 'No secret configured = nothing is accepted.');
        foreach ([null, '', 'v1=abc', 't=1,v1=xyz', strtoupper($good), $good.',v0=1', 't=abc,v1='.str_repeat('a', 64)] as $header) {
            $this->assertFalse(Signature::valid($header, $body, 'whsec_tajne', $now), (string) $header);
        }
    }
}
