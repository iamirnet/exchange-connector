<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * The one shape every connector answers with, whichever exchange and
 * whichever transport produced it. A caller written against these keys
 * works the same against FameEX, Binance or anything added later.
 */

namespace iAmirNet\Exchange;

class Response
{
    /**
     * The keys of a response, with the value each one carries when nothing
     * sets it.
     */
    const SHAPE = [
        'status' => false,
        'exchange' => null,
        'section' => null,
        'http' => 0,
        'code' => null,
        'tag' => null,
        'cause' => null,
        'message' => null,
        'data' => null,
        'error' => null,
        'rate_limited' => false,
        'banned' => false,
        'unknown' => false,
        'auth_failed' => false,
        'limits' => null,
        'time' => null,
        'raw' => null,
    ];

    /**
     * Builds a response, filling in whatever was not given.
     *
     * @param array $values The keys of SHAPE that are known.
     * @return array
     */
    public static function make(array $values = []): array
    {
        $response = static::SHAPE;
        foreach ($values as $index => $value)
            if (array_key_exists($index, $response))
                $response[$index] = $value;
        if ($response['message'] === null)
            $response['message'] = $response['status'] ? 'The operation was successful.' : 'The exchange request failed.';
        return $response;
    }

    /**
     * Builds a successful response.
     *
     * @param mixed $data The payload.
     * @param array $values Any other key of SHAPE.
     * @return array
     */
    public static function ok($data, array $values = []): array
    {
        return static::make(array_merge(['status' => true, 'http' => 200, 'data' => $data], $values));
    }

    /**
     * Builds a failed response.
     *
     * @param int|string|null $code The exchange's return code, when known.
     * @param string|null $message What went wrong.
     * @param array $values Any other key of SHAPE.
     * @return array
     */
    public static function fail($code = null, $message = null, array $values = []): array
    {
        return static::make(array_merge(['status' => false, 'code' => $code, 'message' => $message], $values));
    }

    /**
     * Tells whether an HTTP status means the outcome is unknown rather than
     * failed: a 504 or any 5XX may well have been executed, so a caller must
     * confirm instead of resending.
     *
     * @param int $http The HTTP status.
     * @return bool
     */
    public static function is_unknown(int $http): bool
    {
        return $http === 504 || ($http >= 500 && $http < 600);
    }

    /**
     * Tells whether an HTTP status is the access frequency warning.
     *
     * @param int $http The HTTP status.
     * @return bool
     */
    public static function is_rate_limited(int $http): bool
    {
        return in_array($http, [429, 418], true);
    }
}
