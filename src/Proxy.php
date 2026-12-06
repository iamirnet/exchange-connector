<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * One proxy setting for every transport a connector uses: iAmirNet\Curl,
 * a Guzzle-based vendor SDK, and the stream socket a websocket runs on.
 * A proxy is written as a url: 'http://host:port', 'https://user:pass@host:port',
 * 'socks5://host:1080', 'socks4://host:1080'.
 */

namespace iAmirNet\Exchange;

class Proxy
{
    /**
     * The schemes a proxy url may use.
     */
    const SCHEMES = ['http', 'https', 'socks', 'socks4', 'socks5', 'socks5h'];

    /**
     * Reads a proxy url into its parts.
     *
     * @param string|null $proxy The proxy url.
     * @return array|null ['scheme', 'host', 'port', 'user', 'pass'] or null
     *                    when there is no usable proxy.
     */
    public static function parse($proxy)
    {
        if (!$proxy || !is_string($proxy))
            return null;
        $parts = parse_url(trim($proxy));
        if (!$parts || empty($parts['host']))
            return null;
        $scheme = strtolower(isset($parts['scheme']) ? $parts['scheme'] : 'http');
        if (!in_array($scheme, static::SCHEMES, true))
            return null;
        return [
            'scheme' => $scheme,
            'host' => $parts['host'],
            'port' => isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 8080),
            'user' => isset($parts['user']) ? $parts['user'] : null,
            'pass' => isset($parts['pass']) ? $parts['pass'] : null,
        ];
    }

    /**
     * Tells whether a proxy url can be used.
     *
     * @param string|null $proxy The proxy url.
     * @return bool
     */
    public static function valid($proxy): bool
    {
        return static::parse($proxy) !== null;
    }

    /**
     * The proxy as iAmirNet\Curl wants it, which is the url itself.
     *
     * @param string|null $proxy The proxy url.
     * @return string|null
     */
    public static function curl($proxy)
    {
        $parts = static::parse($proxy);
        if (!$parts)
            return null;
        return static::url($parts);
    }

    /**
     * The proxy as Guzzle, and so a vendor SDK built on it, wants it.
     *
     * @param string|null $proxy The proxy url.
     * @return string|null
     */
    public static function guzzle($proxy)
    {
        $parts = static::parse($proxy);
        if (!$parts)
            return null;
        return static::url($parts, true);
    }

    /**
     * The stream context options a websocket needs to go through the proxy.
     *
     * A socks proxy cannot be used this way: PHP's stream layer only speaks
     * HTTP CONNECT, so null is returned and the caller connects directly.
     *
     * @param string|null $proxy The proxy url.
     * @return array|null The 'http' context options, or null.
     */
    public static function stream($proxy)
    {
        $parts = static::parse($proxy);
        if (!$parts || strpos($parts['scheme'], 'socks') === 0)
            return null;
        $options = [
            'proxy' => 'tcp://' . $parts['host'] . ':' . $parts['port'],
            'request_fulluri' => true,
        ];
        if ($parts['user'] !== null)
            $options['header'] = ['Proxy-Authorization: Basic ' . base64_encode($parts['user'] . ':' . $parts['pass'])];
        return $options;
    }

    /**
     * Rebuilds a proxy url out of its parts.
     *
     * @param array $parts The parts parse() returned.
     * @param bool $credentials Whether to keep the user and the password.
     * @return string
     */
    protected static function url(array $parts, bool $credentials = true): string
    {
        $authority = '';
        if ($credentials && $parts['user'] !== null)
            $authority = rawurlencode($parts['user']) . ($parts['pass'] !== null ? ':' . rawurlencode($parts['pass']) : '') . '@';
        return $parts['scheme'] . '://' . $authority . $parts['host'] . ':' . $parts['port'];
    }
}
