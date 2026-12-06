<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * What every connector can read without credentials. Each method answers in
 * the shape of Response, so a caller can swap one exchange for another.
 */

namespace iAmirNet\Exchange\Contracts;

interface Market
{
    /**
     * Tests the connectivity of the section.
     *
     * @return array
     */
    public function ping(): array;

    /**
     * Reads the exchange's clock.
     *
     * @return array
     */
    public function time(): array;

    /**
     * Measures and keeps the difference between the clocks.
     *
     * @return array
     */
    public function sync(): array;

    /**
     * The instruments of the section, with their precision and limits.
     *
     * @return array
     */
    public function symbols(): array;

    /**
     * The order book of an instrument.
     *
     * @param string $symbol The instrument.
     * @param int|null $limit How many levels per side.
     * @return array
     */
    public function depth(string $symbol, $limit = null): array;

    /**
     * The 24 hour price change.
     *
     * @param string|null $symbol The instrument, where the exchange asks for one.
     * @return array
     */
    public function ticker($symbol = null): array;

    /**
     * The most recent trades of an instrument.
     *
     * @param string $symbol The instrument.
     * @param int|null $limit How many trades.
     * @return array
     */
    public function trades(string $symbol, $limit = null): array;

    /**
     * The candles of an instrument.
     *
     * @param string $symbol The instrument.
     * @param string $interval The candle interval.
     * @param int|null $limit How many candles.
     * @return array
     */
    public function klines(string $symbol, string $interval, $limit = null): array;
}
