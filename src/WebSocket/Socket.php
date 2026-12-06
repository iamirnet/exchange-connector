<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * A small RFC 6455 client: handshake, masked client frames, fragmentation,
 * control frames and a read with a timeout. It speaks plain frames and
 * leaves what is inside them to the caller, so both the spot stream (JSON
 * text) and the futures stream (gzip binary) sit on top of it.
 *
 * It does not go through iAmirNet\Curl: a websocket needs to write frames
 * on a connection that stays open after the handshake, which the cURL
 * extension does not expose to PHP. Everything over HTTP in this package
 * does go through iCurl.
 */

namespace iAmirNet\Exchange\WebSocket;

use iAmirNet\Exchange\Exceptions\ExchangeException;
use iAmirNet\Exchange\Proxy;

class Socket
{
    const OP_CONTINUATION = 0x0;
    const OP_TEXT = 0x1;
    const OP_BINARY = 0x2;
    const OP_CLOSE = 0x8;
    const OP_PING = 0x9;
    const OP_PONG = 0xA;

    /**
     * @var string The url to connect to, e.g. 'wss://host/path'.
     */
    public $url;

    /**
     * @var resource|null The open connection.
     */
    public $handle = null;

    /**
     * @var int How long opening the connection may take, in seconds.
     */
    public $connect_timeout = 10;

    /**
     * @var float How long a read waits for a frame, in seconds.
     */
    public $read_timeout = 1.0;

    /**
     * @var bool Whether the TLS peer is verified. FameEX hosts have valid
     *           certificates, so leave this on unless a proxy breaks it.
     */
    public $verify = true;

    /**
     * @var array Extra headers for the handshake request.
     */
    public $headers = [];

    /**
     * @var string|null A proxy url, e.g. 'http://127.0.0.1:8080'. PHP's
     *                  stream layer only speaks HTTP CONNECT, so a socks
     *                  url is ignored here and the connection is direct.
     */
    public $proxy = null;

    /**
     * @var string|null The reason the last close or read failure gives.
     */
    public $error = null;

    /**
     * @var array The frame being assembled while a message is fragmented.
     */
    protected $partial = ['opcode' => null, 'payload' => ''];

    /**
     * @param string $url The url to connect to.
     * @param array $config Any public property of this class, by name.
     */
    public function __construct(string $url, array $config = [])
    {
        $this->url = $url;
        foreach ($config as $index => $value)
            if (property_exists($this, $index))
                $this->{$index} = $value;
    }

    /**
     * Opens the connection and performs the handshake.
     *
     * @return $this
     * @throws ExchangeException When the connection or the handshake fails.
     */
    public function connect()
    {
        $parts = parse_url($this->url);
        if (empty($parts['host']))
            throw new ExchangeException("The websocket url '{$this->url}' has no host.");
        $secure = !isset($parts['scheme']) || in_array(strtolower($parts['scheme']), ['wss', 'https'], true);
        $port = isset($parts['port']) ? (int)$parts['port'] : ($secure ? 443 : 80);
        $path = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $options = ['ssl' => [
            'verify_peer' => (bool)$this->verify,
            'verify_peer_name' => (bool)$this->verify,
            'SNI_enabled' => true,
            'peer_name' => $parts['host'],
        ]];
        $tunnel = Proxy::stream($this->proxy);
        if ($tunnel)
            $options['http'] = $tunnel;
        $context = stream_context_create($options);
        $address = ($tunnel ? 'tcp://' . parse_url($tunnel['proxy'], PHP_URL_HOST) . ':' . parse_url($tunnel['proxy'], PHP_URL_PORT) : (($secure ? 'ssl://' : 'tcp://') . $parts['host'] . ':' . $port));
        $handle = @stream_socket_client($address, $errno, $error, $this->connect_timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$handle)
            throw new ExchangeException("The websocket connection to {$address} failed: {$error} ({$errno}).");

        if ($tunnel) {
            $connect = 'CONNECT ' . $parts['host'] . ':' . $port . " HTTP/1.1
Host: " . $parts['host'] . ':' . $port . "
";
            if (!empty($tunnel['header']))
                $connect .= implode("
", (array)$tunnel['header']) . "
";
            @fwrite($handle, $connect . "
");
            $answer = '';
            while (!feof($handle)) {
                $line = fgets($handle, 8192);
                if ($line === false) break;
                $answer .= $line;
                if (substr($answer, -4) === "

") break;
            }
            if (strpos($answer, ' 200') === false) {
                fclose($handle);
                throw new ExchangeException('The proxy refused the tunnel: ' . trim(strtok($answer, "
")));
            }
            if ($secure && !@stream_socket_enable_crypto($handle, true, STREAM_CRYPTO_METHOD_ANY_CLIENT)) {
                fclose($handle);
                throw new ExchangeException('TLS could not be started on the proxy tunnel.');
            }
        }

        $key = base64_encode(random_bytes(16));
        $lines = [
            "GET {$path} HTTP/1.1",
            'Host: ' . $parts['host'] . ($port !== ($secure ? 443 : 80) ? ":{$port}" : ''),
            'Upgrade: websocket',
            'Connection: Upgrade',
            "Sec-WebSocket-Key: {$key}",
            'Sec-WebSocket-Version: 13',
            'User-Agent: iAmirNet/Exchange-PHP-SDK',
        ];
        foreach ($this->headers as $index => $value)
            $lines[] = "{$index}: {$value}";
        @fwrite($handle, implode("\r\n", $lines) . "\r\n\r\n");

        stream_set_timeout($handle, $this->connect_timeout);
        $response = '';
        while (!feof($handle)) {
            $line = fgets($handle, 8192);
            if ($line === false)
                break;
            $response .= $line;
            if (substr($response, -4) === "\r\n\r\n")
                break;
        }
        if (stripos($response, ' 101 ') === false) {
            fclose($handle);
            throw new ExchangeException('The websocket handshake was refused: ' . trim(strtok($response, "\r\n")));
        }
        $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (stripos($response, $expected) === false) {
            fclose($handle);
            throw new ExchangeException('The websocket handshake returned a wrong Sec-WebSocket-Accept.');
        }

        stream_set_blocking($handle, false);
        $this->handle = $handle;
        $this->partial = ['opcode' => null, 'payload' => ''];
        $this->error = null;
        return $this;
    }

    /**
     * Tells whether the connection is open.
     *
     * @return bool
     */
    public function connected(): bool
    {
        return is_resource($this->handle) && !feof($this->handle);
    }

    /**
     * Closes the connection, sending a close frame first.
     *
     * @param int $code The close code, 1000 for a normal close.
     * @param string $reason The reason to send along.
     * @return $this
     */
    public function close(int $code = 1000, string $reason = '')
    {
        if (is_resource($this->handle)) {
            @$this->frame(static::OP_CLOSE, pack('n', $code) . $reason);
            @fclose($this->handle);
        }
        $this->handle = null;
        return $this;
    }

    /**
     * Sends a text frame.
     *
     * @param string $payload The text to send.
     * @return bool Whether everything was written.
     */
    public function text(string $payload): bool
    {
        return $this->frame(static::OP_TEXT, $payload);
    }

    /**
     * Sends a frame, with the client-to-server masking RFC 6455 requires.
     *
     * @param int $opcode One of the OP_* constants.
     * @param string $payload The payload bytes.
     * @return bool Whether everything was written.
     */
    public function frame(int $opcode, string $payload = ''): bool
    {
        if (!is_resource($this->handle))
            return false;
        $length = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($length < 126)
            $header .= chr(0x80 | $length);
        elseif ($length < 65536)
            $header .= chr(0x80 | 126) . pack('n', $length);
        else
            $header .= chr(0x80 | 127) . pack('J', $length);
        $mask = random_bytes(4);
        $masked = '';
        for ($index = 0; $index < $length; $index++)
            $masked .= $payload[$index] ^ $mask[$index % 4];
        $frame = $header . $mask . $masked;

        $written = 0;
        $total = strlen($frame);
        while ($written < $total) {
            $bytes = @fwrite($this->handle, substr($frame, $written));
            if ($bytes === false || $bytes === 0) {
                $this->error = 'The websocket write failed.';
                return false;
            }
            $written += $bytes;
        }
        return true;
    }

    /**
     * Waits for one complete message.
     *
     * Control frames are handled here: a ping is answered with a pong, a
     * pong is returned as its own message so a caller can measure the
     * round trip, and a close ends the connection.
     *
     * @param float|null $timeout How long to wait, in seconds; the socket's
     *                            read_timeout when null.
     * @return array|null ['opcode' => int, 'payload' => string] or null when
     *                    nothing arrived before the timeout.
     */
    public function receive($timeout = null)
    {
        if (!$this->connected())
            return null;
        $limit = microtime(true) + ($timeout === null ? $this->read_timeout : (float)$timeout);
        while (true) {
            $left = $limit - microtime(true);
            if ($left <= 0)
                return null;
            $read = [$this->handle];
            $write = $except = null;
            $seconds = (int)$left;
            $micro = (int)(($left - $seconds) * 1000000);
            if (@stream_select($read, $write, $except, $seconds, $micro) < 1)
                continue;

            $header = $this->read(2, $limit);
            if ($header === null)
                return null;
            $first = ord($header[0]);
            $second = ord($header[1]);
            $final = (bool)($first & 0x80);
            $opcode = $first & 0x0F;
            $masked = (bool)($second & 0x80);
            $length = $second & 0x7F;
            if ($length === 126) {
                $bytes = $this->read(2, $limit);
                if ($bytes === null) return null;
                $length = unpack('n', $bytes)[1];
            } elseif ($length === 127) {
                $bytes = $this->read(8, $limit);
                if ($bytes === null) return null;
                $length = unpack('J', $bytes)[1];
            }
            $key = '';
            if ($masked) {
                $key = $this->read(4, $limit);
                if ($key === null) return null;
            }
            $payload = $length ? $this->read($length, $limit) : '';
            if ($payload === null)
                return null;
            if ($masked && $length) {
                $unmasked = '';
                for ($index = 0; $index < $length; $index++)
                    $unmasked .= $payload[$index] ^ $key[$index % 4];
                $payload = $unmasked;
            }

            if ($opcode === static::OP_PING) {
                $this->frame(static::OP_PONG, $payload);
                continue;
            }
            if ($opcode === static::OP_CLOSE) {
                $this->error = 'The server closed the websocket.';
                if (is_resource($this->handle)) @fclose($this->handle);
                $this->handle = null;
                return ['opcode' => static::OP_CLOSE, 'payload' => $payload];
            }
            if ($opcode === static::OP_PONG)
                return ['opcode' => static::OP_PONG, 'payload' => $payload];

            if ($opcode === static::OP_CONTINUATION) {
                $this->partial['payload'] .= $payload;
            } else {
                $this->partial = ['opcode' => $opcode, 'payload' => $payload];
            }
            if (!$final)
                continue;
            $message = ['opcode' => (int)$this->partial['opcode'], 'payload' => $this->partial['payload']];
            $this->partial = ['opcode' => null, 'payload' => ''];
            return $message;
        }
    }

    /**
     * Reads exactly as many bytes as asked, or gives up at the deadline.
     *
     * @param int $length How many bytes are needed.
     * @param float $limit The deadline as a microtime value.
     * @return string|null The bytes, or null when they did not all arrive.
     */
    protected function read(int $length, float $limit)
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            if (!is_resource($this->handle))
                return null;
            if (microtime(true) > $limit)
                return null;
            $chunk = @fread($this->handle, $length - strlen($buffer));
            if ($chunk === false) {
                $this->error = 'The websocket read failed.';
                return null;
            }
            if ($chunk === '') {
                if (feof($this->handle)) {
                    $this->error = 'The websocket connection was closed by the peer.';
                    return null;
                }
                $read = [$this->handle];
                $write = $except = null;
                @stream_select($read, $write, $except, 0, 50000);
                continue;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Decompresses a payload that arrived gzip-compressed, as the futures
     * stream sends everything but its heartbeat.
     *
     * @param string $payload The bytes of the frame.
     * @return string The text, or the payload itself when it was not packed.
     */
    public static function inflate(string $payload): string
    {
        if ($payload === '')
            return $payload;
        $first = ord($payload[0]);
        if ($first === 0x7B || $first === 0x5B || $first === 0x22)
            return $payload;
        foreach (['gzdecode', 'gzinflate', 'zlib_decode'] as $function) {
            if (!function_exists($function))
                continue;
            $output = @$function($payload);
            if ($output !== false && $output !== null && $output !== '')
                return $output;
        }
        return $payload;
    }
}
