<?php
/**
 * Author: Amir Hossein Jahani | iAmir.net
 * Copyright (c) 2026. Powered by iamir.net
 *
 * What every exchange connector shares, whatever it talks to: credentials,
 * the proxy, the timeouts, the clock offset, one response shape and one
 * exception. HttpConnector adds the iAmirNet\Curl transport for an exchange
 * whose API is called directly; a connector built on a vendor SDK extends
 * this class and calls the SDK from its own request method.
 */

namespace iAmirNet\Exchange;

use iAmirNet\Exchange\Exceptions\ExchangeException;

abstract class Connector
{
    /**
     * What a connector does to a request before sending it.
     */
    const AUTH_NONE = 'NONE';
    const AUTH_KEY = 'KEY';
    const AUTH_SIGNED = 'SIGNED';

    /**
     * The exchange and the section, for the response and for logs.
     */
    const EXCHANGE = '';
    const SECTION = '';

    /**
     * The exception a failed call throws when $throw is on. An exchange
     * names its own so that a caller can catch one exchange in particular.
     */
    const EXCEPTION = ExchangeException::class;

    /**
     * @var string|null The API key.
     */
    public $key = null;

    /**
     * @var string|null The API secret.
     */
    public $secret = null;

    /**
     * @var int|null The receive window in milliseconds, where the exchange
     *               supports one.
     */
    public $recv_window = null;

    /**
     * @var int How long a request may take, in seconds.
     */
    public $timeout = 20;

    /**
     * @var int How long the connection may take to open, in seconds.
     */
    public $connect_timeout = 10;

    /**
     * @var int The difference between the exchange's clock and the local one,
     *          in milliseconds, as sync() measured it.
     */
    public $offset = 0;

    /**
     * @var bool Whether a failed call throws instead of returning a response
     *           with status false.
     */
    public $throw = false;

    /**
     * @var string|null A proxy url: 'http://host:port', 'socks5://host:1080',
     *                  with credentials when the proxy needs them. It is used
     *                  by every request this connector makes.
     */
    public $proxy = null;

    /**
     * @var string The User-Agent of every request.
     */
    public $agent = 'iAmirNet/Exchange-PHP-SDK';

    /**
     * @var array Extra cURL options merged into every request.
     */
    public $options = [];

    /**
     * @var array|null The raw result of the last call, for debugging.
     */
    public $last = null;

    /**
     * @param string|null $key The API key.
     * @param string|null $secret The API secret.
     * @param array $config Any public property of the connector, by name.
     */
    public function __construct($key = null, $secret = null, array $config = [])
    {
        $this->key = $key;
        $this->secret = $secret;
        foreach ($config as $index => $value)
            if (property_exists($this, $index))
                $this->{$index} = $value;
    }

    /**
     * @param string|null $key The API key.
     * @param string|null $secret The API secret.
     * @param array $config Any public property of the connector, by name.
     * @return static
     */
    public static function init($key = null, $secret = null, array $config = [])
    {
        return new static($key, $secret, $config);
    }

    /**
     * Sets the proxy every later request goes through.
     *
     * @param string|null $proxy A proxy url, or null to stop using one.
     * @return $this
     * @throws ExchangeException When the url cannot be used as a proxy.
     */
    public function through($proxy)
    {
        if ($proxy !== null && !Proxy::valid($proxy))
            throw new ExchangeException("'{$proxy}' is not a usable proxy url.");
        $this->proxy = $proxy;
        return $this;
    }

    /**
     * The current timestamp in milliseconds, corrected by the offset sync()
     * measured.
     *
     * @return int
     */
    public function timestamp(): int
    {
        return (int)round(microtime(true) * 1000) + (int)$this->offset;
    }

    /**
     * Builds the query string of a request: the same string that is appended
     * to the url, with empty parameters dropped and booleans sent as
     * true/false rather than 1/0.
     *
     * @param array $params The query parameters.
     * @return string The query string with its leading '?', or an empty string.
     */
    public function query(array $params = []): string
    {
        $clean = static::clean($params);
        return count($clean) ? '?' . http_build_query($clean, '', '&') : '';
    }

    /**
     * Drops the parameters that were not given and makes booleans readable.
     *
     * @param array $params The parameters.
     * @return array
     */
    public static function clean(array $params): array
    {
        $clean = [];
        foreach ($params as $index => $value) {
            if ($value === null || $value === '')
                continue;
            $clean[$index] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        }
        return $clean;
    }

    /**
     * Encodes a request body, keeping slashes unescaped so that what is
     * signed is byte for byte what is sent.
     *
     * @param mixed $data An array, an object, or an already encoded string.
     * @return string
     */
    public function body($data): string
    {
        if ($data === null)
            return '';
        if (is_string($data))
            return $data;
        return (string)json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Builds the response of a call that was refused before being sent.
     *
     * @param int|string|null $code The code that describes the problem.
     * @param string $message What is missing.
     * @return array
     */
    protected function refuse($code, string $message): array
    {
        $response = Response::fail($code, $message, [
            'exchange' => static::EXCHANGE,
            'section' => static::SECTION,
            'auth_failed' => true,
        ]);
        if ($this->throw)
            throw $this->exception($response);
        return $response;
    }

    /**
     * Builds the exception of a failed response.
     *
     * @param array $response The normalized response.
     * @return ExchangeException
     */
    protected function exception(array $response): ExchangeException
    {
        $class = static::EXCEPTION;
        return $class::of($response);
    }

    /**
     * Tests the connectivity of the section.
     *
     * @return array
     */
    abstract public function ping(): array;

    /**
     * Reads the exchange's clock.
     *
     * @return array
     */
    abstract public function time(): array;

    /**
     * Measures the difference between the exchange's clock and the local one
     * and keeps it, so that every later signed request is timestamped on the
     * exchange's clock. Run it at start-up, and again after the exchange
     * complains about the timestamp.
     *
     * @return array The response of the time endpoint, with the measured
     *               offset in milliseconds added as 'offset'.
     */
    public function sync(): array
    {
        $before = round(microtime(true) * 1000);
        $response = $this->time();
        if (!$response['status'])
            return $response;
        $after = round(microtime(true) * 1000);
        $server = static::dig($response['data'], ['serverTime', 'server_time', 'timestamp', 'time', 'ts']);
        if ($server === null)
            return $response;
        $this->offset = (int)round((float)$server - ($before + ($after - $before) / 2));
        $response['offset'] = $this->offset;
        return $response;
    }

    /**
     * Reads the first of several keys that a payload actually has.
     *
     * @param mixed $payload The payload.
     * @param array $names The keys to try, in order.
     * @return mixed|null
     */
    public static function dig($payload, array $names)
    {
        if (!is_array($payload))
            return null;
        foreach ($names as $name)
            if (isset($payload[$name]))
                return $payload[$name];
        return null;
    }
}
