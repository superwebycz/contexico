<?php

namespace Reports\Http;

/**
 * Sends one GET request (the module only reads from Contexico).
 */
interface Transport
{
    /**
     * @param  array<string, string>  $headers
     *
     * @throws TransportException
     */
    public function get(string $url, array $headers): HttpResponse;
}
