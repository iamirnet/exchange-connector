<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * A local copy of a spot order book, kept correct through the procedure the
 * documentation gives: buffer the incremental events, take a snapshot, drop
 * the events the snapshot already contains, then apply the rest, resyncing
 * whenever a gap in the update ids shows that an event was missed.
 */

namespace iAmirNet\Exchange\WebSocket;

class OrderBook
{
    /**
     * @var string The pair this book belongs to.
     */
    public $symbol;

    /**
     * @var \iAmirNet\FameEX\Spot The client that reads the snapshot.
     */
    public $rest;

    /**
     * @var array price => quantity, highest price first.
     */
    public $bids = [];

    /**
     * @var array price => quantity, lowest price first.
     */
    public $asks = [];

    /**
     * @var string|int|null The update id the book currently stands at.
     */
    public $update_id = null;

    /**
     * @var bool Whether the book has been seeded from a snapshot.
     */
    public $ready = false;

    /**
     * @var array The events received while the snapshot was being fetched.
     */
    public $buffer = [];

    /**
     * @var int How many times the book had to resync after a gap.
     */
    public $resyncs = 0;

    /**
     * @var int How many events have been applied since the last snapshot.
     */
    public $applied = 0;

    /**
     * @var string|null Why the book is not ready, when it is not.
     */
    public $error = null;

    /**
     * @var callable|null Called after every change, with this book.
     */
    public $on_change = null;

    /**
     * @var callable|null Translates an exchange's own depth event into the
     *                    shape this book reads: bids, asks, pre_update_id
     *                    and last_update_id. Set it for an exchange that
     *                    names those fields differently, e.g. Binance's
     *                    b, a, U and u.
     */
    public $translate = null;

    /**
     * @param string $symbol The pair, e.g. 'BTCUSDT'.
     * @param \iAmirNet\FameEX\Spot $rest The client that reads the snapshot.
     */
    public function __construct(string $symbol, $rest)
    {
        $this->symbol = strtoupper($symbol);
        $this->rest = $rest;
    }

    /**
     * Registers the callback that runs after every change.
     *
     * @param callable $handler Called with this book.
     * @return $this
     */
    public function on_change(callable $handler)
    {
        $this->on_change = $handler;
        return $this;
    }

    /**
     * Takes a snapshot and seeds the book with it, then replays whatever
     * arrived while it was being fetched.
     *
     * @param int $attempts How many times a snapshot that is older than the
     *                      buffered events may be fetched again.
     * @return bool Whether the book is ready.
     */
    public function sync(int $attempts = 5): bool
    {
        $first = null;
        foreach ($this->buffer as $event) {
            $first = $this->id_of($event, 'last_update_id');
            break;
        }
        for ($attempt = 0; $attempt < max(1, $attempts); $attempt++) {
            $response = $this->rest->snapshot($this->symbol);
            if (!$response['status']) {
                $this->error = $response['message'];
                return false;
            }
            $snapshot = $this->unwrap($response['data']);
            if ($this->translate)
                $snapshot = array_merge($snapshot, (array)call_user_func($this->translate, $snapshot));
            $update_id = $this->id_of($snapshot, 'update_id');
            if ($first !== null && $update_id !== null && $this->compare($update_id, $first) <= 0)
                continue;

            $this->bids = $this->level_map(isset($snapshot['bids']) ? $snapshot['bids'] : []);
            $this->asks = $this->level_map(isset($snapshot['asks']) ? $snapshot['asks'] : (isset($snapshot['buys']) ? [] : []));
            if (empty($this->asks) && !empty($snapshot['buys']))
                $this->bids = $this->level_map($snapshot['buys']);
            $this->sort();
            $this->update_id = $update_id;
            $this->ready = true;
            $this->error = null;
            $this->applied = 0;

            $buffered = $this->buffer;
            $this->buffer = [];
            foreach ($buffered as $event)
                $this->apply($event);
            $this->changed();
            return true;
        }
        $this->error = 'The order book snapshot stayed older than the buffered events.';
        return false;
    }

    /**
     * Applies one incremental depth event.
     *
     * Before the first snapshot the event is buffered and a snapshot is
     * taken; afterwards an event the book already contains is ignored, and
     * a gap in the update ids restarts the synchronization.
     *
     * @param array $event The 'tick' object of a depth message.
     * @return bool Whether the event changed the book.
     */
    public function apply(array $event): bool
    {
        if (!$event)
            return false;
        if ($this->translate)
            $event = (array)call_user_func($this->translate, $event);
        if (!$event)
            return false;
        if (!$this->ready) {
            $this->buffer[] = $event;
            if (count($this->buffer) === 1)
                $this->sync();
            return false;
        }

        $last = $this->id_of($event, 'last_update_id');
        $previous = $this->id_of($event, 'pre_update_id');
        if ($last !== null && $this->update_id !== null && $this->compare($last, $this->update_id) < 0)
            return false;
        if ($previous !== null && $this->update_id !== null && $this->compare($previous, $this->increment($this->update_id)) > 0) {
            $this->resyncs++;
            $this->ready = false;
            $this->bids = $this->asks = [];
            $this->update_id = null;
            $this->buffer = [$event];
            $this->sync();
            return false;
        }

        foreach ((isset($event['bids']) ? $event['bids'] : []) as $level)
            $this->level($this->bids, $level);
        foreach ((isset($event['asks']) ? $event['asks'] : []) as $level)
            $this->level($this->asks, $level);
        $this->sort();
        if ($last !== null)
            $this->update_id = $last;
        $this->applied++;
        $this->changed();
        return true;
    }

    /**
     * The best bid and ask, with their quantities.
     *
     * @return array ['bid' => [price, qty]|null, 'ask' => [price, qty]|null]
     */
    public function best(): array
    {
        $bid = null;
        foreach ($this->bids as $price => $quantity) { $bid = [(string)$price, $quantity]; break; }
        $ask = null;
        foreach ($this->asks as $price => $quantity) { $ask = [(string)$price, $quantity]; break; }
        return ['bid' => $bid, 'ask' => $ask];
    }

    /**
     * The book as two lists of [price, quantity] rows, as the REST depth
     * endpoint returns them.
     *
     * @param int|null $limit How many levels per side.
     * @return array ['time' => int, 'bids' => array, 'asks' => array]
     */
    public function depth($limit = null): array
    {
        $rows = function (array $levels) use ($limit) {
            $out = [];
            foreach ($levels as $price => $quantity) {
                $out[] = [(string)$price, $quantity];
                if ($limit !== null && count($out) >= $limit)
                    break;
            }
            return $out;
        };
        return [
            'time' => (int)round(microtime(true) * 1000),
            'update_id' => $this->update_id,
            'bids' => $rows($this->bids),
            'asks' => $rows($this->asks),
        ];
    }

    /**
     * Applies one price level, removing it when its quantity is zero.
     *
     * @param array $side The side to change, by reference.
     * @param array $level A [price, quantity] row.
     * @return void
     */
    protected function level(array &$side, $level)
    {
        if (!is_array($level) || !isset($level[0]))
            return;
        $price = (string)$level[0];
        $quantity = isset($level[1]) ? (string)$level[1] : '0';
        if ((float)$quantity <= 0)
            unset($side[$price]);
        else
            $side[$price] = $quantity;
    }

    /**
     * Turns a list of [price, quantity] rows into a price => quantity map.
     *
     * @param mixed $levels The rows of one side.
     * @return array
     */
    protected function level_map($levels): array
    {
        $map = [];
        foreach (is_array($levels) ? $levels : [] as $level) {
            if (!is_array($level) || !isset($level[0]))
                continue;
            $quantity = isset($level[1]) ? (string)$level[1] : '0';
            if ((float)$quantity > 0)
                $map[(string)$level[0]] = $quantity;
        }
        return $map;
    }

    /**
     * Keeps the bids from the highest price down and the asks from the
     * lowest price up, which is the order the exchange sends them in.
     *
     * @return void
     */
    protected function sort()
    {
        uksort($this->bids, function ($a, $b) { return (float)$b <=> (float)$a; });
        uksort($this->asks, function ($a, $b) { return (float)$a <=> (float)$b; });
    }

    /**
     * Reads an update id out of a payload, whichever spelling it uses.
     *
     * @param array $payload The snapshot or the event.
     * @param string $name 'update_id', 'last_update_id' or 'pre_update_id'.
     * @return string|null The id as a string, or null when it is absent.
     */
    protected function id_of(array $payload, string $name)
    {
        $names = [$name, str_replace('_', '', $name), lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))))];
        foreach ($names as $index)
            if (isset($payload[$index]) && $payload[$index] !== '')
                return (string)$payload[$index];
        return null;
    }

    /**
     * Unwraps a snapshot that came inside a data or tick envelope.
     *
     * @param mixed $payload The response data.
     * @return array The snapshot itself.
     */
    protected function unwrap($payload): array
    {
        if (!is_array($payload))
            return [];
        foreach (['tick', 'data'] as $index)
            if (isset($payload[$index]) && is_array($payload[$index]) && (isset($payload[$index]['bids']) || isset($payload[$index]['asks'])))
                return $payload[$index];
        return $payload;
    }

    /**
     * Compares two update ids as integers of any length, since they can be
     * longer than a 32 bit int.
     *
     * @param string|int $left One id.
     * @param string|int $right The other id.
     * @return int -1, 0 or 1.
     */
    protected function compare($left, $right): int
    {
        $a = ltrim((string)$left, '0');
        $b = ltrim((string)$right, '0');
        if (strlen($a) !== strlen($b))
            return strlen($a) < strlen($b) ? -1 : 1;
        return strcmp($a, $b) <=> 0;
    }

    /**
     * Adds one to an update id, as a string, so that long ids stay exact.
     *
     * @param string|int $id The id.
     * @return string The id plus one.
     */
    protected function increment($id): string
    {
        $digits = str_split(strrev(ltrim((string)$id, '0') ?: '0'));
        $carry = 1;
        foreach ($digits as $index => $digit) {
            $sum = (int)$digit + $carry;
            $digits[$index] = (string)($sum % 10);
            $carry = intdiv($sum, 10);
            if (!$carry)
                break;
        }
        if ($carry)
            $digits[] = (string)$carry;
        return strrev(implode('', $digits));
    }

    /**
     * Runs the change callback.
     *
     * @return void
     */
    protected function changed()
    {
        if ($this->on_change)
            call_user_func($this->on_change, $this);
    }
}
