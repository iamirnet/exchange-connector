<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * An exchange's return-code table, so that a response can be named and
 * classified the same way whichever exchange produced it.
 */

namespace iAmirNet\Exchange\Contracts;

interface Codes
{
    /**
     * The tag of a return code, e.g. 'INVALID_SIGNATURE'.
     *
     * @param int|string $code The code the exchange sent.
     * @return string|null
     */
    public static function tag($code);

    /**
     * The documented message of a return code.
     *
     * @param int|string $code The code the exchange sent.
     * @return string|null
     */
    public static function message($code);

    /**
     * The documented cause of a return code.
     *
     * @param int|string $code The code the exchange sent.
     * @return string|null
     */
    public static function cause($code);

    /**
     * Whether the code leaves the request in an unknown state, so that the
     * caller must confirm rather than resend.
     *
     * @param int|string $code The code the exchange sent.
     * @return bool
     */
    public static function is_unknown_state($code): bool;

    /**
     * Whether the code means the access frequency limit was hit.
     *
     * @param int|string $code The code the exchange sent.
     * @return bool
     */
    public static function is_rate_limited($code): bool;

    /**
     * Whether the code means the credentials, the signature, the timestamp or
     * the IP were refused.
     *
     * @param int|string $code The code the exchange sent.
     * @return bool
     */
    public static function is_auth_failed($code): bool;
}
