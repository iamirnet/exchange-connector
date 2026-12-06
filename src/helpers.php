<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 */

// Check if the 'i_exchange_response' function already exists before declaring it
if ( !function_exists('i_exchange_response'))
{
    /**
     * Builds a response in the shape every connector answers with.
     *
     * @param array $values The keys that are known; the rest get their default.
     *
     * @return array
     */
    function i_exchange_response(array $values = [])
    {
        return \iAmirNet\Exchange\Response::make($values);
    }
}

// Check if the 'i_exchange_proxy' function already exists before declaring it
if ( !function_exists('i_exchange_proxy'))
{
    /**
     * Reads a proxy url into the forms each transport needs.
     *
     * @param string|null $proxy A proxy url, e.g. 'socks5://127.0.0.1:1080'.
     *
     * @return array ['valid' => bool, 'parts' => array|null, 'curl' => string|null,
     *               'guzzle' => string|null, 'stream' => array|null]
     */
    function i_exchange_proxy($proxy)
    {
        return [
            'valid' => \iAmirNet\Exchange\Proxy::valid($proxy),
            'parts' => \iAmirNet\Exchange\Proxy::parse($proxy),
            'curl' => \iAmirNet\Exchange\Proxy::curl($proxy),
            'guzzle' => \iAmirNet\Exchange\Proxy::guzzle($proxy),
            'stream' => \iAmirNet\Exchange\Proxy::stream($proxy),
        ];
    }
}
