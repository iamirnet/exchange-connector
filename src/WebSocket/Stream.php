<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * The shared half of the two FameEX market streams: the connection, the
 * subscription book, the heartbeat the documentation asks for, the
 * reconnect that replays the subscriptions, and the dispatch of a decoded
 * message to the handlers. Spot and Futures only name their channels.
 */

namespace iAmirNet\Exchange\WebSocket;

use iAmirNet\Exchange\Exceptions\ExchangeException;

abstract class Stream
{
    /**
     * The endpoints of the stream; set by the two subclasses.
     */
    const URL = '';
    const URL_BACKUP = '';

    /**
     * Whether the payloads arrive gzip-compressed.
     */
    const PACKED = false;

    /**
     * @var string The url the stream connects to.
     */
    public $url = '';

    /**
     * @var string The url used after the primary one keeps failing.
     */
    public $backup = '';

    /**
     * @var Socket|null The connection.
     */
    public $socket = null;

    /**
     * @var int How often the heartbeat goes out, in seconds, whether messages
     *          are arriving or not. The documentation asks for a value under
     *          30. Zero turns it off.
     */
    public $heartbeat = 15;

    /**
     * @var bool Whether a dropped connection is reopened and the
     *           subscriptions replayed, which the FAQ recommends.
     */
    public $reconnect = true;

    /**
     * @var int How long to wait before reopening, in seconds.
     */
    public $reconnect_delay = 2;

    /**
     * @var int How many times reopening is attempted before giving up; 0 for
     *          as long as the loop runs.
     */
    public $reconnect_limit = 0;

    /**
     * @var float How long a single read waits for a frame, in seconds.
     */
    public $read_timeout = 1.0;

    /**
     * @var bool Whether the TLS peer is verified.
     */
    public $verify = true;

    /**
     * @var string|null A proxy url the connection goes through.
     */
    public $proxy = null;

    /**
     * @var array The channels that are subscribed, channel => params.
     */
    public $channels = [];

    /**
     * @var array handler name => callable.
     */
    protected $handlers = [];

    /**
     * @var float When the last message arrived, as a microtime value.
     */
    protected $seen = 0.0;

    /**
     * @var float When the last heartbeat was sent, as a microtime value.
     */
    protected $pinged = 0.0;

    /**
     * @var bool Whether the loop should keep running.
     */
    protected $running = false;

    /**
     * @var int How many times the stream has reopened.
     */
    public $reconnects = 0;

    /**
     * @param array $config Any public property of this class, by name.
     */
    public function __construct(array $config = [])
    {
        $this->url = static::URL;
        $this->backup = static::URL_BACKUP;
        foreach ($config as $index => $value)
            if (property_exists($this, $index))
                $this->{$index} = $value;
    }

    /**
     * @param array $config Any public property of this class, by name.
     * @return static
     */
    public static function init(array $config = [])
    {
        return new static($config);
    }

    /**
     * Opens the connection.
     *
     * @return $this
     * @throws ExchangeException When the connection cannot be opened.
     */
    public function connect()
    {
        try {
            $this->open($this->url);
        } catch (ExchangeException $exception) {
            // a host that does not resolve or refuses the connection is
            // what the backup endpoint is for; trying it here means the
            // first connect does not have to fail for the loop to find it
            if (!$this->backup)
                throw $exception;
            $this->on_backup();
            $this->open($this->url);
        }
        $this->seen = $this->pinged = microtime(true);
        return $this;
    }

    /**
     * Opens one endpoint.
     *
     * @param string $url The endpoint to open.
     * @return void
     * @throws ExchangeException When it cannot be opened.
     */
    protected function open(string $url)
    {
        $this->socket = new Socket($url, [
            'read_timeout' => $this->read_timeout,
            'verify' => $this->verify,
            'proxy' => $this->proxy,
        ]);
        $this->socket->connect();
    }

    /**
     * Closes the connection and stops the loop.
     *
     * @return $this
     */
    public function disconnect()
    {
        $this->running = false;
        if ($this->socket)
            $this->socket->close();
        return $this;
    }

    /**
     * Swaps the primary and the backup url.
     *
     * @return $this
     */
    public function on_backup()
    {
        if ($this->backup) {
            $url = $this->url;
            $this->url = $this->backup;
            $this->backup = $url;
        }
        return $this;
    }

    /**
     * Registers a handler.
     *
     * Names: 'message' for every decoded message, 'depth', 'trade', 'kline',
     * 'ticker' for the channels, 'history' for an answer to a request,
     * 'system' for the stream's own notices, 'pong' for a heartbeat answer,
     * 'open' after each connect, 'close' when the connection drops, 'error'
     * for a payload that could not be read.
     *
     * @param string $name The handler name.
     * @param callable $handler Called with the payload and this stream.
     * @return $this
     */
    public function on(string $name, callable $handler)
    {
        $this->handlers[$name][] = $handler;
        return $this;
    }

    /**
     * Calls the handlers of a name.
     *
     * @param string $name The handler name.
     * @param mixed $payload What to hand them.
     * @return void
     */
    protected function fire(string $name, $payload = null)
    {
        if (empty($this->handlers[$name]))
            return;
        foreach ($this->handlers[$name] as $handler)
            $handler($payload, $this);
    }

    /**
     * Sends a raw event to the stream.
     *
     * @param string $event 'sub', 'unsub', 'req' or 'heartbeat'.
     * @param array $params The params object of the event.
     * @return bool Whether the frame was written.
     */
    public function send(string $event, array $params = []): bool
    {
        if (!$this->socket || !$this->socket->connected())
            $this->connect();
        return $this->socket->text((string)json_encode(['event' => $event, 'params' => $params], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Subscribes to a channel and remembers it, so a reconnect replays it.
     *
     * @param string $channel The channel name.
     * @param array $params Extra params, e.g. ['cb_id' => '1'].
     * @return bool Whether the frame was written.
     */
    public function subscribe(string $channel, array $params = []): bool
    {
        $this->channels[$channel] = $params;
        return $this->send('sub', array_merge(['channel' => $channel], $params));
    }

    /**
     * Unsubscribes from a channel and forgets it.
     *
     * @param string $channel The channel name.
     * @param array $params Extra params, e.g. ['cb_id' => '1'].
     * @return bool Whether the frame was written.
     */
    public function unsubscribe(string $channel, array $params = []): bool
    {
        unset($this->channels[$channel]);
        return $this->send('unsub', array_merge(['channel' => $channel], $params));
    }

    /**
     * Asks for data once, without subscribing.
     *
     * @param string $channel The channel name.
     * @param array $params Extra params, e.g. ['pageSize' => 100].
     * @return bool Whether the frame was written.
     */
    public function request(string $channel, array $params = []): bool
    {
        return $this->send('req', array_merge(['channel' => $channel], $params));
    }

    /**
     * Sends the heartbeat of the stream.
     *
     * @return bool Whether the frame was written.
     */
    abstract public function ping(): bool;

    /**
     * Reads the channel out of a decoded message.
     *
     * @param array $message The decoded message.
     * @return string The channel name, or an empty string.
     */
    protected function channel_of(array $message): string
    {
        foreach (['channel', 'event_rep'] as $index)
            if (!empty($message[$index]) && is_string($message[$index]))
                return $message[$index];
        return '';
    }

    /**
     * Names the handler a channel belongs to.
     *
     * @param string $channel The channel name.
     * @return string|null The handler name, or null when nothing matches.
     */
    protected function kind_of(string $channel)
    {
        if ($channel === '' )
            return null;
        if ($channel === 'system')
            return 'system';
        if (strpos($channel, '_kline') !== false)
            return 'kline';
        if (strpos($channel, '_depth') !== false)
            return 'depth';
        if (strpos($channel, '_trade') !== false)
            return 'trade';
        if (strpos($channel, '_ticker') !== false)
            return 'ticker';
        return null;
    }

    /**
     * Decodes one payload into an array.
     *
     * @param string $payload The bytes of the frame.
     * @return array|string The decoded message, or the text when it is not
     *                      JSON, as the plain 'pong' answer is.
     */
    protected function decode(string $payload)
    {
        $text = static::PACKED ? Socket::inflate($payload) : $payload;
        $decoded = json_decode($text, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $text;
    }

    /**
     * Reads whatever has arrived and dispatches it, once.
     *
     * Call this from your own loop when you do not want listen() to own it,
     * for instance inside a Laravel command that also has other work.
     *
     * @param float|null $timeout How long to wait for a frame, in seconds.
     * @return int How many messages were dispatched.
     */
    public function tick($timeout = null): int
    {
        if (!$this->socket || !$this->socket->connected()) {
            if (!$this->reopen())
                return 0;
        }
        $dispatched = 0;
        $message = $this->socket->receive($timeout === null ? $this->read_timeout : $timeout);
        if ($message !== null) {
            $this->seen = microtime(true);
            if ($message['opcode'] === Socket::OP_CLOSE) {
                $this->fire('close', $this->socket->error);
                return 0;
            }
            if ($message['opcode'] === Socket::OP_PONG) {
                $this->fire('pong', $message['payload']);
                return 1;
            }
            $this->dispatch($message['payload']);
            $dispatched++;
        }
        $this->beat();
        return $dispatched;
    }

    /**
     * Dispatches one payload.
     *
     * @param string $payload The bytes of the frame.
     * @return void
     */
    protected function dispatch(string $payload)
    {
        $message = $this->decode($payload);
        if (!is_array($message)) {
            $text = trim((string)$message);
            if ($text === 'pong' || $text === '{"pong":1}')
                $this->fire('pong', $text);
            elseif ($text !== '')
                $this->fire('error', $text);
            return;
        }
        if (isset($message['pong']) || (isset($message['data']['channel']) && $message['data']['channel'] === 'pong')) {
            $this->fire('pong', $message);
            return;
        }
        if (isset($message['ping'])) {
            $this->socket->text((string)json_encode(['pong' => $message['ping']]));
            return;
        }
        $this->fire('message', $message);

        $channel = $this->channel_of($message);
        if (!empty($message['status']) && $message['status'] !== 'ok') {
            $this->fire('error', $message);
            return;
        }
        if (!empty($message['event_rep']) && $message['event_rep'] === 'rep') {
            $this->fire('history', $message);
            return;
        }
        $kind = $this->kind_of($channel);
        if ($kind)
            $this->fire($kind, $message);
    }

    /**
     * Sends the heartbeat on a fixed beat. It used to wait for the stream to
     * fall quiet, and a market stream never does: one that hears from the
     * exchange many times a second went hours without a single heartbeat.
     * FameEX never pings first, it only answers, so the client has to keep
     * sending them while the data flows.
     *
     * @return void
     */
    protected function beat()
    {
        if ($this->heartbeat <= 0)
            return;
        $now = microtime(true);
        if (($now - $this->pinged) < $this->heartbeat)
            return;
        $this->pinged = $now;
        $this->ping();
    }

    /**
     * Reopens the connection and replays the subscriptions.
     *
     * @return bool Whether the stream is connected again.
     */
    protected function reopen(): bool
    {
        if (!$this->reconnect)
            return false;
        if ($this->reconnect_limit && $this->reconnects >= $this->reconnect_limit)
            return false;
        $this->reconnects++;
        if ($this->reconnect_delay)
            sleep((int)$this->reconnect_delay);
        if ($this->reconnects > 1 && $this->backup)
            $this->on_backup();
        try {
            $this->connect();
        } catch (ExchangeException $exception) {
            $this->fire('error', $exception->getMessage());
            return false;
        }
        $this->fire('open', $this->url);
        foreach ($this->channels as $channel => $params)
            $this->send('sub', array_merge(['channel' => $channel], $params));
        return true;
    }

    /**
     * Runs the stream: connects when needed, reads, dispatches, keeps the
     * heartbeat going and reopens a dropped connection.
     *
     * @param int|null $seconds How long to run; null for as long as it can.
     * @return $this
     */
    public function listen($seconds = null)
    {
        if (!$this->socket || !$this->socket->connected()) {
            $this->connect();
            $this->fire('open', $this->url);
            foreach ($this->channels as $channel => $params)
                $this->send('sub', array_merge(['channel' => $channel], $params));
        }
        $this->running = true;
        $limit = $seconds === null ? null : microtime(true) + (float)$seconds;
        while ($this->running) {
            if ($limit !== null && microtime(true) >= $limit)
                break;
            $this->tick();
            if (!$this->socket || !$this->socket->connected()) {
                $this->fire('close', $this->socket ? $this->socket->error : null);
                if (!$this->reopen())
                    break;
            }
        }
        return $this;
    }

    /**
     * Stops the loop at the next turn.
     *
     * @return $this
     */
    public function stop()
    {
        $this->running = false;
        return $this;
    }
}
