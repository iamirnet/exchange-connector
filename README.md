# iAmirNet/Exchange

The shared half of the exchange connectors in this family: one response
shape, one proxy setting, one websocket client, one local order book. A
caller written against these keys works the same against every exchange.

```
composer require iamirnet/exchange-connector
```

Used by `iamirnet/fameex` and `iamirnet/binance`.

## The response

Every connector answers with the same keys, whether it called the exchange
through [iamirnet/curl](https://github.com/iamirnet/curl) or through a vendor
SDK:

```php
[
  'status'  => true,          // false on a transport failure or a non-zero return code
  'exchange' => 'binance',    // which exchange answered
  'section'  => 'spot',       // which section of it
  'http'    => 200,
  'code'    => null,          // the exchange's own return code, when it sent one
  'tag'     => null,          // e.g. 'INVALID_SIGNATURE'
  'cause'   => null,          // what the exchange's documentation says causes it
  'message' => 'The operation was successful.',
  'data'    => [...],         // the payload, as plain arrays
  'error'   => null,          // the raw error payload when status is false
  'rate_limited' => false,    // HTTP 429/418, or the exchange's own code for it
  'banned'       => false,    // HTTP 418
  'unknown'      => false,    // HTTP 504/5XX, or a code that leaves the state unknown
  'auth_failed'  => false,    // key, signature, timestamp or IP refused
  'limits'  => null,          // the rate limit counters the answer carried
  'time'    => 0.213,         // how long the call took, in seconds
  'raw'     => [...],         // the untouched transport result
]
```

`unknown` is the key to respect: it means the request may well have been
executed. Confirm the order instead of resending it.

`Response::make()`, `Response::ok()` and `Response::fail()` build it;
`i_exchange_response()` is the helper. A key that is not in the shape is
dropped, so the contract cannot drift.

## Connectors

- `Connector` holds what every connector has: the credentials, the proxy,
  the timeouts, the clock offset and `sync()`, `through()`, the response and
  the exception. It has no transport.
- `HttpConnector` adds the `iamirnet/curl` transport: hosts and the switch to
  a backup one, the cURL options, the request, and the reading of an answer.
  An exchange fills in `prepare()` (its authentication) and `normalize()`
  (its return codes). FameEX is built this way.
- A connector on a vendor SDK extends `Connector` and calls the SDK from its
  own method. Binance is built this way.

`Contracts\Market`, `Contracts\Trader` and `Contracts\Codes` are what the two
sides agree on, so one exchange can stand in for another.

## The proxy

One url, every transport:

```php
$spot = i_binance_spot($key, $secret, ['proxy' => 'socks5://user:pass@127.0.0.1:1080']);
$spot->through('http://127.0.0.1:8080');     // or set it later
$stream = i_fameex_spot_ws(['proxy' => 'http://127.0.0.1:8080']);
```

`Proxy` turns that url into what each transport wants: the url for cURL, the
url for Guzzle, and an HTTP CONNECT tunnel for the stream socket a websocket
runs on. A bare `host:port` is read as an HTTP proxy. A socks proxy cannot
tunnel a raw socket in PHP, so a websocket ignores it and connects directly;
REST still goes through it.

## Websockets

`WebSocket\Socket` is a small RFC 6455 client on a stream socket: handshake,
masked client frames, fragmentation, control frames (a server ping is
answered by itself), a read that times out, gzip for a stream that packs its
payloads, and an HTTP CONNECT tunnel when a proxy is set.

It also offers `permessage-deflate` in the handshake. Market data is text and
compresses to a fraction of its size, so where a server accepts the
extension the same data arrives in fewer packets - measured against the
Binance spot stream, about a fifth more messages through the same window.
A server that ignores the offer keeps sending plain frames, so it costs
nothing; `$socket->deflate = false` stops offering it, and
`$socket->deflated` and `$socket->extensions` say what was agreed. Both
forms of RFC 7692 context handling are honoured: the inflate context is kept
between messages unless the server answered with
`server_no_context_takeover`, in which case each message is inflated on its
own.

`WebSocket\Stream` is the loop on top: the subscription book, the heartbeat,
the reconnect that replays every subscription, and the dispatch of a decoded
message to handlers named `message`, `depth`, `trade`, `kline`, `ticker`,
`history`, `system`, `pong`, `open`, `close` and `error`. An exchange names
its channels and its heartbeat; everything else is shared.

```php
$stream->on('trade', function ($message, $stream) { });
$stream->listen();           // or listen(30), or tick() inside your own loop
```

## A local order book

`WebSocket\OrderBook` keeps a correct local book from an incremental depth
channel: it buffers the events, takes a snapshot, drops the events the
snapshot already contains, applies the rest, and resyncs whenever the update
ids show a missed event.

```php
$book->on_change(function ($book) { $best = $book->best(); });
$book->depth(20);     // the book as a REST-shaped depth payload
$book->resyncs;       // how many gaps it has recovered from
```

It reads `bids`, `asks`, `pre_update_id` and `last_update_id`. An exchange
that names those differently sets `$book->translate`, as the Binance
connector does for its `b`, `a`, `U` and `u`.

## Self-check

```
php tests/run.php
```
