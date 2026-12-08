<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * The self-check of the shared package: the response shape, the proxy, the
 * websocket framing and the order book, none of which touch the network.
 *
 *     php tests/run.php
 */

spl_autoload_register(function ($class) {
    $roots = [
        'iAmirNet\\Exchange\\' => __DIR__ . '/../src/',
        'iAmirNet\\Curl\\' => __DIR__ . '/../../curl/src/',
    ];
    foreach ($roots as $prefix => $root) {
        if (strpos($class, $prefix) !== 0)
            continue;
        $path = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (file_exists($path)) {
            require_once $path;
            return;
        }
    }
});
require_once __DIR__ . '/../src/helpers.php';

use iAmirNet\Exchange\Proxy;
use iAmirNet\Exchange\Response;
use iAmirNet\Exchange\WebSocket\OrderBook;
use iAmirNet\Exchange\WebSocket\Socket;
use iAmirNet\Exchange\WebSocket\Stream;

$checks = 0;
$check = function ($condition, $name) use (&$checks) {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAILED: {$name}" . PHP_EOL);
        exit(1);
    }
};

/**
 * A snapshot source for the order book, without the network.
 */
class SnapshotProbe
{
    public $snapshot = [];

    public function snapshot(string $symbol): array
    {
        return Response::ok($this->snapshot);
    }
}

// ---- the response shape
$response = Response::make([]);
$check(array_keys($response) === array_keys(Response::SHAPE), 'a response always carries the same keys');
$check($response['status'] === false && $response['message'] === 'The exchange request failed.', 'an empty response reads as a failure');
$ok = Response::ok(['a' => 1], ['exchange' => 'test']);
$check($ok['status'] === true && $ok['http'] === 200 && $ok['data']['a'] === 1 && $ok['exchange'] === 'test', 'a success carries its payload');
$check($ok['message'] === 'The operation was successful.', 'a success gets the default message');
$bad = Response::fail(-1022, 'Invalid signature', ['auth_failed' => true]);
$check($bad['status'] === false && $bad['code'] === -1022 && $bad['auth_failed'] === true, 'a failure carries its code');
$check(Response::make(['nonsense' => 1]) === Response::make([]), 'an unknown key is dropped');
$check(Response::is_unknown(504) && Response::is_unknown(500) && !Response::is_unknown(400), '5XX means an unknown outcome');
$check(Response::is_rate_limited(429) && Response::is_rate_limited(418), '429 and 418 are the rate limit answers');

// ---- the proxy, in the three forms the transports need
$check(Proxy::valid('http://127.0.0.1:8080') && Proxy::valid('socks5://127.0.0.1:1080'), 'a proxy url is accepted');
$check(!Proxy::valid('ftp://host:21') && !Proxy::valid(null) && !Proxy::valid('nonsense'), 'a wrong scheme or an empty value is refused');
$check(Proxy::curl('127.0.0.1:8080') === 'http://127.0.0.1:8080', 'a bare host and port is read as an HTTP proxy');
$parts = Proxy::parse('socks5://user:pass@10.0.0.1:1080');
$check($parts['scheme'] === 'socks5' && $parts['host'] === '10.0.0.1' && $parts['port'] === 1080, 'a proxy url is read into its parts');
$check($parts['user'] === 'user' && $parts['pass'] === 'pass', 'proxy credentials are read');
$check(Proxy::parse('http://127.0.0.1')['port'] === 8080, 'a proxy without a port gets the default');
$check(Proxy::curl('socks5://127.0.0.1:1080') === 'socks5://127.0.0.1:1080', 'cURL gets the url');
$check(Proxy::guzzle('http://user:pass@127.0.0.1:8080') === 'http://user:pass@127.0.0.1:8080', 'Guzzle gets the url with its credentials');
$tunnel = Proxy::stream('http://user:pass@127.0.0.1:8080');
$check($tunnel['proxy'] === 'tcp://127.0.0.1:8080' && $tunnel['request_fulluri'] === true, 'a stream gets an HTTP CONNECT tunnel');
$check(strpos($tunnel['header'][0], 'Proxy-Authorization: Basic ') === 0, 'the tunnel carries the credentials');
$check(Proxy::stream('socks5://127.0.0.1:1080') === null, 'a socks proxy cannot tunnel a stream');
$check(i_exchange_proxy('http://127.0.0.1:8080')['valid'] === true, 'the helper reads a proxy');

// ---- gzip, which the futures stream packs everything but its heartbeat in
$check(Socket::inflate('{"pong":1}') === '{"pong":1}', 'plain JSON is not inflated');
$check(Socket::inflate(gzencode('{"channel":"x"}')) === '{"channel":"x"}', 'a gzip payload is inflated');

// ---- the local order book
$rest = new SnapshotProbe();
$rest->snapshot = ['update_id' => '9164838', 'bids' => [['100', '1']], 'asks' => [['101', '2']]];
$book = new OrderBook('BTCUSDT', $rest);
$book->apply(['pre_update_id' => '9164830', 'last_update_id' => '9164837', 'bids' => [['100', '5']], 'asks' => []]);
$check($book->ready === true, 'the first event seeds the book from a snapshot');
$check($book->bids['100'] === '1', 'an event the snapshot already contains is discarded');
$book->apply(['pre_update_id' => '9164839', 'last_update_id' => '9164840', 'bids' => [['100', '3'], ['99', '7']], 'asks' => [['101', '0']]]);
$check($book->bids['100'] === '3' && $book->bids['99'] === '7', 'a later event updates the bids');
$check(!isset($book->asks['101']), 'a zero quantity removes the level');
$check($book->update_id === '9164840', 'the book keeps the last update id');
$best = $book->best();
$check($best['bid'][0] === '100' && $best['bid'][1] === '3', 'the best bid is the highest price');

$before = $book->resyncs;
$rest->snapshot = ['update_id' => '9164902', 'bids' => [['100', '1']], 'asks' => [['101', '2']]];
$book->apply(['pre_update_id' => '9164899', 'last_update_id' => '9164901', 'bids' => [], 'asks' => []]);
$check($book->resyncs === $before + 1, 'a gap in the update ids triggers a resync');
$check($book->ready === true && $book->update_id === '9164902', 'the resync leaves the book on the new snapshot');
$check($book->bids['100'] === '1', 'the resync replaces the levels with the snapshot');

// a snapshot that stays older than the buffered events leaves the book unready
$stale = new SnapshotProbe();
$stale->snapshot = ['update_id' => '10', 'bids' => [['1', '1']], 'asks' => [['2', '1']]];
$unready = new OrderBook('BTCUSDT', $stale);
$unready->apply(['pre_update_id' => '98', 'last_update_id' => '99', 'bids' => [], 'asks' => []]);
$check($unready->ready === false && $unready->error !== null, 'a snapshot older than the events is refused');

$old = $book->applied;
$book->apply(['pre_update_id' => '9164000', 'last_update_id' => '9164001', 'bids' => [['1', '1']], 'asks' => []]);
$check($book->applied === $old && !isset($book->bids['1']), 'an event older than the book is ignored');

$depth = $book->depth(1);
$check(count($depth['bids']) === 1 && $depth['update_id'] === '9164902', 'the book renders as a depth payload');

// ---- the websocket framing, over a stream in memory instead of a socket
class SocketProbe extends Socket
{
    public function attach($handle)
    {
        $this->handle = $handle;
        return $this;
    }

    public static function server_frame(int $opcode, string $payload, bool $final = true): string
    {
        $length = strlen($payload);
        $header = chr(($final ? 0x80 : 0x00) | $opcode);
        if ($length < 126) $header .= chr($length);
        elseif ($length < 65536) $header .= chr(126) . pack('n', $length);
        else $header .= chr(127) . pack('J', $length);
        return $header . $payload;
    }
}

$handle = fopen('php://temp', 'r+');
$socket = (new SocketProbe('wss://example.test/ws'))->attach($handle);
$check($socket->text('ping') === true, 'a text frame is written');
rewind($handle);
$written = stream_get_contents($handle);
$check(ord($written[0]) === 0x81, 'the frame is a final text frame');
$check((ord($written[1]) & 0x80) === 0x80, 'a client frame is masked');
$check((ord($written[1]) & 0x7F) === 4, 'the payload length is in the header');
$mask = substr($written, 2, 4);
$masked = substr($written, 6);
$unmasked = '';
for ($index = 0; $index < strlen($masked); $index++)
    $unmasked .= $masked[$index] ^ $mask[$index % 4];
$check($unmasked === 'ping', 'the masked payload unmasks to what was sent');

$handle = fopen('php://temp', 'r+');
fwrite($handle, SocketProbe::server_frame(Socket::OP_TEXT, '{"event_rep":"","channel":"system"}'));
fwrite($handle, SocketProbe::server_frame(Socket::OP_TEXT, '{"a":1}', false));
fwrite($handle, SocketProbe::server_frame(Socket::OP_CONTINUATION, '{"b":2}'));
fwrite($handle, SocketProbe::server_frame(Socket::OP_TEXT, str_repeat('x', 200)));
rewind($handle);
$socket = (new SocketProbe('wss://example.test/ws'))->attach($handle);
$first = $socket->receive(1);
$check($first && $first['payload'] === '{"event_rep":"","channel":"system"}', 'a server frame is read back');
$second = $socket->receive(1);
$check($second && $second['payload'] === '{"a":1}{"b":2}', 'a fragmented message is assembled');
$third = $socket->receive(1);
$check($third && strlen($third['payload']) === 200, 'a two byte length is read');

// ---- the split between the base connector and the HTTP one
$check(is_subclass_of('iAmirNet\Exchange\HttpConnector', 'iAmirNet\Exchange\Connector'), 'the HTTP connector builds on the base one');
$check((new ReflectionClass('iAmirNet\Exchange\Connector'))->isAbstract(), 'the base connector is abstract');
$check((new ReflectionClass('iAmirNet\Exchange\Connector'))->hasMethod('through'), 'the proxy setting lives in the base connector');
$check(!(new ReflectionClass('iAmirNet\Exchange\Connector'))->hasMethod('request'), 'the base connector carries no transport');
$check((new ReflectionClass('iAmirNet\Exchange\HttpConnector'))->hasMethod('request'), 'the HTTP connector carries the transport');

// ---- permessage-deflate, which the market streams of several exchanges accept
$socket = new Socket('wss://example.test/ws');
$check($socket->deflate === true, 'the handshake offers compression by default');
$check($socket->deflated === false && $socket->extensions === null, 'nothing is compressed before a handshake');

class DeflateProbe extends Socket
{
    public function negotiated(string $extensions, bool $reset = true)
    {
        $this->extensions = $extensions;
        $this->deflated = true;
        $this->deflate_reset = $reset;
        return $this;
    }

    public function unpack(string $payload): string
    {
        return $this->decompress($payload);
    }
}

$deflate = function (string $text) {
    $context = deflate_init(ZLIB_ENCODING_RAW);
    $packed = deflate_add($context, $text, ZLIB_SYNC_FLUSH);
    return substr($packed, 0, -4);
};

$probe = (new DeflateProbe('wss://example.test/ws'))->negotiated('permessage-deflate; server_no_context_takeover');
$payload = (string)json_encode(['e' => 'depthUpdate', 'E' => 1796592298431, 's' => 'BTCUSDT',
    'b' => array_fill(0, 20, ['46549.79000000', '0.75538000']),
    'a' => array_fill(0, 20, ['46550.11000000', '1.20011000'])]);
$packed = $deflate($payload);
$check(strlen($packed) < strlen($payload), 'a market data payload compresses');
$check($probe->unpack($packed) === $payload, 'a compressed message inflates to what was sent');
$check($probe->unpack($deflate($payload)) === $payload, 'each message inflates on its own when the server says so');

$kept = (new DeflateProbe('wss://example.test/ws'))->negotiated('permessage-deflate', false);
$context = deflate_init(ZLIB_ENCODING_RAW);
$one = substr(deflate_add($context, '{"a":1}', ZLIB_SYNC_FLUSH), 0, -4);
$two = substr(deflate_add($context, '{"a":2}', ZLIB_SYNC_FLUSH), 0, -4);
$check($kept->unpack($one) === '{"a":1}' && $kept->unpack($two) === '{"a":2}', 'a kept context inflates a stream of messages');
$check($probe->unpack('not deflate at all') === 'not deflate at all', 'a payload that is not compressed is returned as it is');

// ---- the heartbeat goes out on a beat, busy stream or not
class BeatProbe extends Stream
{
    const URL = 'wss://example.test/ws';
    const URL_BACKUP = '';
    public $pings = 0;
    public function ping(): bool { $this->pings++; return true; }
    public function beatAt(float $seen, float $pinged): int { $this->seen = $seen; $this->pinged = $pinged; $this->beat(); return $this->pings; }
}
$now = microtime(true);
$check((new BeatProbe())->beatAt($now, $now - 16) === 1, 'a heartbeat goes out on its beat while messages keep arriving');
$check((new BeatProbe())->beatAt($now - 60, $now - 5) === 0, 'no second heartbeat goes out before its beat comes round');
$check((new BeatProbe(['heartbeat' => 0]))->beatAt($now, $now - 60) === 0, 'a heartbeat of zero sends none');

echo "ok: {$checks} checks passed" . PHP_EOL;
