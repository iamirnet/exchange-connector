<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * What every connector can do with credentials. Each method answers in the
 * shape of Response.
 */

namespace iAmirNet\Exchange\Contracts;

interface Trader
{
    /**
     * Places an order.
     *
     * @param string $symbol The instrument.
     * @param string $side BUY or SELL.
     * @param string $type LIMIT or MARKET.
     * @param string|float $volume The quantity.
     * @param string|float|null $price The price, for a limit order.
     * @param string|null $client_id A client order id of your own.
     * @param array $extra Anything else the endpoint accepts.
     * @return array
     */
    public function order(string $symbol, string $side, string $type, $volume, $price = null, $client_id = null, array $extra = []): array;

    /**
     * Cancels an order.
     *
     * @param string $symbol The instrument.
     * @param string|int $order_id The order id.
     * @return array
     */
    public function cancel(string $symbol, $order_id): array;

    /**
     * Reads one order.
     *
     * @param string $symbol The instrument.
     * @param string|int $order_id The order id.
     * @return array
     */
    public function order_query(string $symbol, $order_id): array;

    /**
     * The orders that are still working.
     *
     * @param string $symbol The instrument.
     * @return array
     */
    public function open_orders(string $symbol): array;

    /**
     * Your own trades.
     *
     * @param string $symbol The instrument.
     * @param int|null $limit How many trades.
     * @return array
     */
    public function my_trades(string $symbol, $limit = null): array;

    /**
     * The balances of the account.
     *
     * @param string|array|null $assets The assets to read, where the exchange
     *                                  asks for them.
     * @return array
     */
    public function balance($assets = null): array;
}
